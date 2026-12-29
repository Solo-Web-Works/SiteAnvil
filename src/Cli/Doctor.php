<?php

declare(strict_types=1);

namespace SiteAnvil\Cli;

use SiteAnvil\Config;
use SiteAnvil\Site\SiteUser;
use SiteAnvil\Support\Release;

/**
 * Health check used before and after install.
 */
final class Doctor
{
    private const OK = 'ok';
    private const WARN = 'warn';
    private const FAIL = 'fail';

    public function __construct(private readonly Config $config) {}

    public function run(): int
    {
        $rows = $this->checks();

        foreach ($rows as [$name, $status, $detail]) {
            printf("%-6s %-28s %s\n", strtoupper($status), $name, $detail);
        }

        $fails = count(array_filter($rows, static fn (array $r): bool => $r[1] === self::FAIL));
        $warns = count(array_filter($rows, static fn (array $r): bool => $r[1] === self::WARN));

        printf("\n%d failed, %d warnings, %d checks.\n", $fails, $warns, count($rows));

        if ($fails > 0) {
            echo PHP_EOL . 'Fix the failed checks above, then run doctor again.' . PHP_EOL;
            echo 'Common fixes: sudo apt install php-zip php-mbstring; sudo bash install/install.sh;' . PHP_EOL;
            echo '  sudo /srv/siteanvil/bin/siteanvil db:migrate' . PHP_EOL;
        }

        return $fails > 0 ? 1 : 0;
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function checks(): array
    {
        $rows = [];

        $rows[] = $this->row(
            'php version',
            version_compare(PHP_VERSION, '8.1', '>=') ? self::OK : self::FAIL,
            PHP_VERSION
        );

        $rows[] = $this->row(
            'pdo_mysql extension',
            extension_loaded('pdo_mysql') ? self::OK : self::FAIL,
            extension_loaded('pdo_mysql') ? 'loaded' : 'install php-mysql'
        );

        $rows[] = $this->row(
            'zip extension',
            extension_loaded('zip') ? self::OK : self::FAIL,
            extension_loaded('zip') ? 'loaded' : 'needed by wp-cli to unpack WordPress (apt install php-zip)'
        );

        $rows[] = $this->row(
            'mbstring extension',
            extension_loaded('mbstring') ? self::OK : self::WARN,
            extension_loaded('mbstring') ? 'loaded' : 'optional; WordPress recommends it (apt install php-mbstring)'
        );

        $rows[] = $this->row('config file', self::OK, $this->config->source());

        $rows[] = $this->row('config sections', $this->missingSections() === []
            ? self::OK
            : self::FAIL, implode(', ', $this->missingSections()) ?: 'db, paths, web, owner, sites, backups');

        $rows[] = $this->controlPlaneAccessCheck();

        $socket = (string) $this->config->get('db.socket');
        $rows[] = $this->row('mysql socket', file_exists($socket) ? self::OK : self::FAIL, $socket);

        $wp = (string) $this->config->get('paths.wp_cli');
        $wpExpected = (string) $this->config->get('paths.wp_cli_sha256', Release::WP_CLI_SHA256);

        if (!is_file($wp) || !is_executable($wp)) {
            $rows[] = $this->row('wp-cli', self::FAIL, "not executable: {$wp}; run: sudo bash install/install.sh");
        } elseif (!Release::sha256Matches($wp, $wpExpected)) {
            $rows[] = $this->row(
                'wp-cli checksum',
                self::FAIL,
                'does not match pinned WP-CLI ' . Release::WP_CLI_VERSION . '; run: sudo bash install/install.sh'
            );
        } else {
            $wpCommand = [$wp, '--version'];
            $wrapError = '';

            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                try {
                    // WP-CLI must not run as root. Check it as the web user.
                    $wpCommand = array_merge(SiteUser::prefix('www-data'), $wpCommand);
                } catch (\Throwable $e) {
                    $wrapError = $e->getMessage();
                }
            }

            if ($wrapError !== '') {
                $rows[] = $this->row('wp-cli', self::FAIL, 'cannot drop root for the version check: ' . $wrapError);
            } else {
                $result = $this->runSafe($wpCommand);
                $rows[] = $this->row(
                    'wp-cli',
                    $result->ok() ? self::OK : self::FAIL,
                    $result->ok() ? 'WP-CLI ' . Release::WP_CLI_VERSION . ' checksum and version ok' : 'version check failed: ' . $result->output()
                );
            }
        }

        $rows[] = $this->row(
            'apache2ctl',
            is_executable('/usr/sbin/apache2ctl') ? self::OK : self::FAIL,
            '/usr/sbin/apache2ctl'
        );

        $phpVersion = (string) $this->config->get('sites.php_version', '8.5');
        $fpmBin = (string) $this->config->get('fpm.bin', '/usr/sbin/php-fpm') . $phpVersion;
        $poolDir = rtrim((string) $this->config->get('fpm.etc', '/etc/php'), '/') . '/' . $phpVersion . '/fpm/pool.d';
        $fpmOk = is_executable($fpmBin) && is_dir($poolDir);

        $rows[] = $this->row(
            'php-fpm',
            $fpmOk ? self::OK : self::FAIL,
            $fpmOk ? "PHP {$phpVersion}: {$fpmBin}, pools in {$poolDir}" : "not installed for PHP {$phpVersion}; sudo apt install php{$phpVersion}-fpm"
        );

        $rows[] = $this->row(
            'web root',
            is_dir((string) $this->config->get('paths.webroot')) ? self::OK : self::FAIL,
            (string) $this->config->get('paths.webroot')
        );

        $tlsCert = '/etc/siteanvil/tls/cert.pem';
        $tlsKey = '/etc/siteanvil/tls/key.pem';
        $tlsKeyPrivate = is_file($tlsKey) && ((fileperms($tlsKey) & 0077) === 0);
        $rows[] = $this->row(
            'control TLS',
            is_file($tlsCert) && is_file($tlsKey) && $tlsKeyPrivate ? self::OK : self::FAIL,
            is_file($tlsCert) && is_file($tlsKey)
                ? ($tlsKeyPrivate ? $tlsCert : 'key file is readable by group or others')
                : 'missing control-plane certificate; run: sudo bash install/install.sh'
        );

        $rows[] = $this->row(
            'log directory',
            is_dir((string) $this->config->get('paths.logs')) ? self::OK : self::WARN,
            (string) $this->config->get('paths.logs')
        );

        $rows[] = $this->row(
            'backup directory',
            is_dir((string) $this->config->get('paths.backups')) ? self::OK : self::WARN,
            (string) $this->config->get('paths.backups')
        );

        $stateDir = rtrim((string) $this->config->get('paths.backups'), '/') . '/state';
        $latestState = glob($stateDir . '/siteanvil-*.sql.gz') ?: [];
        rsort($latestState);
        $rows[] = $this->row(
            'state backups',
            $latestState === [] ? self::WARN : self::OK,
            $latestState === [] ? 'none yet; run: siteanvil state:backup' : basename($latestState[0])
        );

        $missingTools = [];
        foreach (['tar', 'gzip'] as $tool) {
            if (!is_executable('/usr/bin/' . $tool) && !is_executable('/bin/' . $tool)) {
                $missingTools[] = $tool;
            }
        }
        $rows[] = $this->row(
            'backup tools',
            $missingTools === [] ? self::OK : self::FAIL,
            $missingTools === [] ? 'tar and gzip' : 'missing: ' . implode(', ', $missingTools)
        );

        $helperPresent = is_executable('/usr/sbin/siteanvil-apply');
        $rows[] = $this->row(
            'sudo helper',
            $helperPresent ? self::FAIL : self::OK,
            $helperPresent ? 'remove the unused helper: sudo rm -f /usr/sbin/siteanvil-apply' : 'not installed'
        );

        $sudoersPresent = is_file('/etc/sudoers.d/siteanvil');
        $rows[] = $this->row(
            'sudoers rule',
            $sudoersPresent ? self::FAIL : self::OK,
            $sudoersPresent ? 'remove the unused rule: sudo rm -f /etc/sudoers.d/siteanvil' : 'not installed'
        );

        $missing = [];
        foreach (['apachectl', 'a2ensite', 'a2dissite'] as $tool) {
            $path = (string) $this->config->get('paths.' . $tool);
            if (!is_executable($path)) {
                $missing[] = $path;
            }
        }
        $hosts = (string) $this->config->get('paths.hosts');
        if (!is_writable($hosts)) {
            $missing[] = $hosts . ' (not writable)';
        }
        $rows[] = $this->row('site tooling', $missing === [] ? self::OK : self::FAIL, $missing === [] ? 'apachectl, a2ensite, a2dissite, hosts writable' : implode(', ', $missing));

        $rows[] = $this->row(
            'running as root',
            function_exists('posix_geteuid') && posix_geteuid() === 0 ? self::OK : self::WARN,
            function_exists('posix_geteuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'unknown') : 'unknown'
        );

        $rows[] = $this->databaseCheck();
        $rows[] = $this->databaseAdminCheck();
        $rows[] = $this->databaseRootAuthCheck();
        $rows[] = $this->schemaCheck();

        foreach (\SiteAnvil\Plugins\PluginManager::doctorChecks($this->config) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** The control plane runs as www-data. Check its config read and database login. */
    private function controlPlaneAccessCheck(): array
    {
        $source = $this->config->source();

        if (!str_starts_with($source, '/etc/siteanvil/')) {
            return $this->row(
                'control config access',
                is_readable($source) ? self::OK : self::FAIL,
                is_readable($source) ? $source : "not readable: {$source}"
            );
        }

        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return $this->row(
                'control config access',
                is_readable($source) ? self::OK : self::FAIL,
                is_readable($source) ? "readable: {$source}" : "not readable: {$source}"
            );
        }

        $autoload = dirname(__DIR__) . '/autoload.php';
        $code = 'require $argv[1]; $c = SiteAnvil\\Config::load($argv[2]); SiteAnvil\\Db::connect($c)->query(\'SELECT 1\');';

        try {
            $command = array_merge(
                SiteUser::prefix('www-data'),
                [PHP_BINARY, '-r', $code, $autoload, $source]
            );
            $result = $this->runSafe($command);
            $ok = $result->ok();
        } catch (\Throwable) {
            $ok = false;
        }

        return $this->row(
            'control config access',
            $ok ? self::OK : self::FAIL,
            $ok
                ? 'www-data can read the config and reach the database'
                : 'www-data cannot read the config or reach the database; run: sudo bash install/install.sh'
        );
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function databaseCheck(): array
    {
        try {
            $pdo = \SiteAnvil\Db::connect($this->config);
            $version = $pdo->query('SELECT VERSION()')->fetchColumn();

            return $this->row('state database', self::OK, "{$this->config->get('db.name')} on {$version}");
        } catch (\Throwable $e) {
            return $this->row('state database', self::FAIL, $e->getMessage());
        }
    }

    /** Site jobs create databases and users, so the worker needs a root database login. */
    private function databaseAdminCheck(): array
    {
        try {
            $pdo = \SiteAnvil\Db::admin($this->config);
            $pdo->query('SELECT 1');

            return $this->row('database admin', self::OK, 'root over the unix socket');
        } catch (\Throwable $e) {
            return $this->row('database admin', self::FAIL, $e->getMessage());
        }
    }

    /**
     * MariaDB root must not accept a password login. Only the unix socket login is safe.
     * This checks the stored authentication plugin and then tries a real login with no
     * password as a non-root user.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function databaseRootAuthCheck(): array
    {
        try {
            $pdo = \SiteAnvil\Db::admin($this->config);
            $rows = $pdo->query(
                "SELECT user, host, plugin FROM mysql.user WHERE user = 'root' AND host IN ('localhost', '127.0.0.1', '::1')"
            )->fetchAll();

            if ($rows === []) {
                return $this->row('database root auth', self::WARN, 'no root rows found in mysql.user');
            }

            foreach ($rows as $row) {
                $plugin = (string) ($row['plugin'] ?? '');

                if ($plugin !== 'unix_socket' && $plugin !== 'auth_socket') {
                    return $this->row(
                        'database root auth',
                        self::FAIL,
                        'root@' . (string) $row['host'] . " uses {$plugin}; set root to unix_socket authentication"
                    );
                }
            }
        } catch (\Throwable $e) {
            return $this->row('database root auth', self::WARN, 'cannot check mysql.user: ' . $e->getMessage());
        }

        [$accepted, $detail] = self::probeRootLogin($this->config);

        if ($accepted === true) {
            return $this->row(
                'database root auth',
                self::FAIL,
                'root accepts a login with no password from a non-root user; set root to unix_socket authentication'
            );
        }

        if ($accepted === null) {
            return $this->row('database root auth', self::WARN, 'root uses socket authentication; ' . $detail);
        }

        return $this->row('database root auth', self::OK, 'root uses socket authentication and refuses a login with no password');
    }

    /**
     * Try to log in to MariaDB as root with no password as a non-root user.
     * Returns [accepted, detail]. accepted is null when the test cannot run.
     *
     * @return array{0: bool|null, 1: string}
     */
    public static function probeRootLogin(Config $config): array
    {
        $client = null;
        foreach (['/usr/bin/mariadb', '/usr/bin/mysql', '/usr/local/bin/mariadb', '/usr/local/bin/mysql'] as $path) {
            if (is_executable($path)) {
                $client = $path;
                break;
            }
        }

        if ($client === null) {
            return [null, 'no mysql client found for the login test'];
        }

        $command = [
            $client,
            '--protocol=socket',
            '--socket=' . (string) $config->get('db.socket'),
            '-u', 'root',
            '--connect-timeout=3',
            '-e', 'SELECT 1',
        ];

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            try {
                $command = array_merge(SiteUser::prefix('www-data'), $command);
            } catch (\Throwable $e) {
                return [null, 'cannot drop root for the login test: ' . $e->getMessage()];
            }
        }

        try {
            $result = \SiteAnvil\Support\Process::run($command, null, [], 15);
        } catch (\Throwable $e) {
            return [null, 'login test failed to start: ' . $e->getMessage()];
        }

        if ($result->ok()) {
            return [true, 'root accepts a login with no password'];
        }

        $output = trim($result->output());

        if (preg_match('/Access denied/i', $output) === 1) {
            return [false, 'login refused'];
        }

        return [null, 'login test could not connect: ' . ($output !== '' ? $output : 'no output')];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function schemaCheck(): array
    {
        try {
            $pending = (new \SiteAnvil\Migrator(\SiteAnvil\Db::connect($this->config)))->pending();

            if ($pending !== []) {
                return $this->row('schema', self::FAIL, 'pending: ' . implode(', ', $pending));
            }

            return $this->row('schema', self::OK, 'up to date');
        } catch (\Throwable $e) {
            return $this->row('schema', self::FAIL, $e->getMessage());
        }
    }

    /** @return list<string> */
    private function missingSections(): array
    {
        $missing = [];
        foreach (['db', 'paths', 'web', 'owner', 'sites', 'backups'] as $section) {
            if (!is_array($this->config->get($section))) {
                $missing[] = $section;
            }
        }

        return $missing;
    }

    /**
     * @param list<string> $command
     */
    private function runSafe(array $command): \SiteAnvil\Support\ProcessResult
    {
        try {
            return \SiteAnvil\Support\Process::run($command, null, [], 30);
        } catch (\Throwable $e) {
            return new \SiteAnvil\Support\ProcessResult(1, '', $e->getMessage());
        }
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function row(string $name, string $status, string $detail): array
    {
        return [$name, $status, $detail];
    }
}
