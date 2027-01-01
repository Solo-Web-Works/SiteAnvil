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

                $rows[] = $this->row(
            'config sections',
            $this->missingSections() === []
                ? self::OK
                : self::FAIL, implode(', ', $this->missingSections()) ?: 'db, paths, web, owner, sites, backups');

        $rows[] = $this->releaseCheck();
        $rows[] = $this->configPermissionsCheck();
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
        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

        if (!$isRoot && !is_file($tlsCert) && is_dir('/etc/siteanvil/tls')) {
            // The TLS folder is root-only, so the web user cannot inspect the key.
            $rows[] = $this->row('control TLS', self::WARN, 'limited view: /etc/siteanvil/tls is root-only; run as root to check');
        } else {
            $tlsKeyPrivate = is_file($tlsKey) && ((fileperms($tlsKey) & 0077) === 0);
            $rows[] = $this->row(
                'control TLS',
                is_file($tlsCert) && is_file($tlsKey) && $tlsKeyPrivate ? self::OK : self::FAIL,
                is_file($tlsCert) && is_file($tlsKey)
                    ? ($tlsKeyPrivate ? $tlsCert : 'key file is readable by group or others')
                    : 'missing control-plane certificate; run: sudo bash install/install.sh'
            );
        }

        $rows[] = $this->row(
            'log directory',
            is_dir((string) $this->config->get('paths.logs')) ? self::OK : self::WARN,
            (string) $this->config->get('paths.logs')
        );
        $rows[] = $this->logPermissionsCheck();

        $rows[] = $this->row(
            'backup directory',
            is_dir((string) $this->config->get('paths.backups')) ? self::OK : self::WARN,
            (string) $this->config->get('paths.backups')
        );
        $rows[] = $this->backupPermissionsCheck();

        $stateDir = rtrim((string) $this->config->get('paths.backups'), '/') . '/state';

        if (!$isRoot && !is_readable($stateDir)) {
            $rows[] = $this->row('state backups', self::WARN, 'limited view: backup folder is root-only; run as root to check');
        } else {
            $latestState = glob($stateDir . '/siteanvil-*.sql.gz') ?: [];
            rsort($latestState);
            $rows[] = $this->row(
                'state backups',
                $latestState === [] ? self::WARN : self::OK,
                $latestState === [] ? 'none yet; run: siteanvil state:backup' : basename($latestState[0])
            );
        }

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
        if ($isRoot) {
            if (!is_writable($hosts)) {
                $missing[] = $hosts . ' (not writable)';
            }
            $rows[] = $this->row('site tooling', $missing === [] ? self::OK : self::FAIL, $missing === [] ? 'apachectl, a2ensite, a2dissite, hosts writable' : implode(', ', $missing));
        } elseif ($missing !== []) {
            $rows[] = $this->row('site tooling', self::FAIL, implode(', ', $missing));
        } else {
            $rows[] = $this->row('site tooling', self::WARN, 'limited view: tools found; hosts write check needs root');
        }

        $rows[] = $this->row(
            'running as root',
            function_exists('posix_geteuid') && posix_geteuid() === 0 ? self::OK : self::WARN,
            function_exists('posix_geteuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'unknown') : 'unknown'
        );
        $rows[] = $this->workerServiceCheck();
        $rows[] = $this->mdnsCheck();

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
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            return $this->row('database admin', self::WARN, 'limited view: root database login is checked as root');
        }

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
        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

        if (!$isRoot) {
            [$accepted] = self::probeRootLogin($this->config);

            if ($accepted === true) {
                return $this->row(
                    'database root auth',
                    self::FAIL,
                    'root accepts a login with no password from a non-root user; set root to unix_socket authentication'
                );
            }

            return $this->row('database root auth', self::WARN, 'limited view: run doctor as root to check root authentication');
        }

        try {
            $pdo = \SiteAnvil\Db::admin($this->config);
            $rows = $pdo->query(
                "SELECT Host AS host, User AS user, plugin, authentication_string FROM mysql.user"
                . " WHERE User = 'root' AND Host IN ('localhost', '127.0.0.1', '::1')"
            )->fetchAll();

            if ($rows === []) {
                return $this->row('database root auth', self::WARN, 'no root rows found in mysql.user');
            }

            foreach ($rows as $row) {
                $plugin = (string) ($row['plugin'] ?? '');
                $auth = (string) ($row['authentication_string'] ?? '');
                $socketAuth = $plugin === 'unix_socket' || $plugin === 'auth_socket';
                // MariaDB on Ubuntu 26.04 keeps unix_socket in auth_or and marks the
                // native password as the word "invalid". The login probe below checks it.
                $disabledPassword = $plugin === 'mysql_native_password' && $auth === 'invalid';

                if (!$socketAuth && !$disabledPassword) {
                    return $this->row(
                        'database root auth',
                        self::FAIL,
                        'root@' . (string) ($row['host'] ?? 'localhost') . " uses {$plugin}; set root to unix_socket authentication"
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

    /** Show the installed release record and check it matches the running code. */
    private function releaseCheck(): array
    {
        $file = Config::root() . '/RELEASE';

        if (!is_file($file)) {
            return $this->row('release', self::WARN, 'no RELEASE file (development tree)');
        }

        $data = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $pos = strpos($line, '=');
            if ($pos !== false) {
                $data[substr($line, 0, $pos)] = substr($line, $pos + 1);
            }
        }

        $version = trim((string) ($data['version'] ?? ''));
        $commit = trim((string) ($data['commit'] ?? 'unknown'));
        $tag = trim((string) ($data['tag'] ?? 'none'));
        $dirty = trim((string) ($data['dirty'] ?? 'unknown'));

        if ($version === '') {
            return $this->row('release', self::FAIL, "cannot read version from {$file}; run: sudo bash install/install.sh");
        }

        if ($version !== Config::VERSION) {
            return $this->row(
                'release',
                self::FAIL,
                "installed code is {$version} but source is " . Config::VERSION . '; run: sudo bash install/install.sh'
            );
        }

        return $this->row(
            'release',
            $dirty === 'yes' ? self::WARN : self::OK,
            "version {$version} commit {$commit} tag {$tag} dirty={$dirty}"
        );
    }

    /** Check the control-plane config and state database password modes. */
    private function configPermissionsCheck(): array
    {
        $source = $this->config->source();

        if (!str_starts_with($source, '/etc/siteanvil/')) {
            return $this->row('config permissions', self::WARN, 'not an installed config: ' . $source);
        }

        $bad = [];
        $dir = '/etc/siteanvil';

        if (is_dir($dir)) {
            $mode = (int) (@fileperms($dir) & 0777);
            if (($mode & 0007) !== 0 || ($mode & 0020) !== 0 || @fileowner($dir) !== 0) {
                $bad[] = sprintf('%s mode %04o (root-owned, no world access or group write)', $dir, $mode);
            }
        }

        foreach ([$source, '/etc/siteanvil/db.pass'] as $path) {
            if (!is_file($path)) {
                if ($path === $source) {
                    $bad[] = "{$path} missing";
                }
                continue;
            }

            $mode = (int) (@fileperms($path) & 0777);
            if (@fileowner($path) !== 0 || ($mode & 0027) !== 0 || $mode > 0640) {
                $bad[] = sprintf('%s mode %04o (root-owned, 0640 or stricter)', $path, $mode);
            }
        }

        return $this->row(
            'config permissions',
            $bad === [] ? self::OK : self::FAIL,
            $bad === [] ? 'config and db.pass are root-only (0640 or stricter)' : implode('; ', $bad)
        );
    }

    /** Check that logs and job logs cannot be read or changed by other users. */
    private function logPermissionsCheck(): array
    {
        $root = rtrim((string) $this->config->get('paths.logs'), '/');

        if (!is_dir($root)) {
            return $this->row('log permissions', self::WARN, "log directory missing: {$root}");
        }

        $bad = [];
        $dirs = [$root, $root . '/jobs'];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $mode = (int) (@fileperms($dir) & 0777);
            if (($mode & 0007) !== 0 || ($mode & 0020) !== 0 || @fileowner($dir) !== 0) {
                $bad[] = sprintf('%s mode %04o (root-owned, no world access or group write)', $dir, $mode);
            }
        }

        foreach (['worker.log', 'mdns.log'] as $serviceLog) {
            $path = $root . '/' . $serviceLog;
            if (is_file($path)) {
                $mode = (int) (@fileperms($path) & 0777);
                if (($mode & 0077) !== 0 || @fileowner($path) !== 0) {
                    $bad[] = sprintf('%s mode %04o (root-only)', $path, $mode);
                }
            }
        }

        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $listable = is_readable($root) && is_readable($root . '/jobs');

        foreach (glob($root . '/jobs/*.log') ?: [] as $file) {
            $mode = (int) (@fileperms($file) & 0777);
            if (($mode & 0007) !== 0 || ($mode & 0020) !== 0 || @fileowner($file) !== 0) {
                $bad[] = sprintf('%s mode %04o (root-owned, no world access or group write)', $file, $mode);
            }
        }

        if ($bad === [] && !$isRoot && !$listable) {
            return $this->row('log permissions', self::WARN, 'limited view: folder modes ok; file checks need root');
        }

        return $this->row(
            'log permissions',
            $bad === [] ? self::OK : self::FAIL,
            $bad === [] ? 'log folders and files are root-only' : implode('; ', $bad)
        );
    }

    /** Check that backup folders and backup files stay root-only. */
    private function backupPermissionsCheck(): array
    {
        $root = rtrim((string) $this->config->get('paths.backups'), '/');

        if (!is_dir($root)) {
            return $this->row('backup permissions', self::WARN, "backup directory missing: {$root}");
        }

        $bad = [];
        $dirs = [$root, $root . '/state'];

        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $dirs[] = $dir;
        }

        foreach (array_unique($dirs) as $dir) {
            if (!is_dir($dir) || is_link($dir)) {
                continue;
            }
            $mode = (int) (@fileperms($dir) & 0777);
            if (($mode & 0007) !== 0 || ($mode & 0020) !== 0 || @fileowner($dir) !== 0) {
                $bad[] = sprintf('%s mode %04o (root-owned, no world access or group write)', $dir, $mode);
            }
        }

        $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

        if ($bad === [] && !$isRoot && !is_readable($root)) {
            return $this->row('backup permissions', self::WARN, 'limited view: backup folder is root-only; file checks need root');
        }

        $files = array_merge(glob($root . '/state/*.sql.gz') ?: [], glob($root . '/*/*.tar.gz') ?: [], glob($root . '/*/*.sql.gz') ?: []);

        foreach (array_unique($files) as $file) {
            $mode = (int) (@fileperms($file) & 0777);
            if (($mode & 0007) !== 0 || ($mode & 0020) !== 0 || @fileowner($file) !== 0) {
                $bad[] = sprintf('%s mode %04o (root-owned, no world access or group write)', $file, $mode);
            }
        }

        return $this->row(
            'backup permissions',
            $bad === [] ? self::OK : self::FAIL,
            $bad === [] ? 'backup folders are root-only' : implode('; ', $bad)
        );
    }

    /** The worker unit must run as root, because site jobs need root steps. */
    private function workerServiceCheck(): array
    {
        $unit = '/etc/systemd/system/siteanvil-worker.service';

        if (!is_file($unit)) {
            return $this->row('worker service', self::WARN, 'not installed');
        }

        $text = (string) @file_get_contents($unit);

        if (preg_match('/^\s*User\s*=\s*(.+)$/m', $text, $match) === 1) {
            $user = trim($match[1]);
            if ($user !== '' && $user !== 'root') {
                return $this->row('worker service', self::FAIL, "worker unit runs as {$user}; set User=root and restart the service");
            }
        }

        return $this->row('worker service', self::OK, 'worker unit runs as root');
    }

    /** mDNS publishing needs avahi-publish, avahi-daemon and the SiteAnvil publisher service. */
    private function mdnsCheck(): array
    {
        if (!$this->config->get('mdns.enabled', true)) {
            return $this->row('mDNS publish', self::OK, 'disabled in config');
        }

        $publish = (string) $this->config->get('mdns.publish', '/usr/bin/avahi-publish');

        if ($publish === '' || !is_executable($publish)) {
            return $this->row(
                'mDNS publish',
                self::WARN,
                'avahi-publish missing; run: sudo apt install avahi-daemon avahi-utils && sudo bash install/install.sh'
            );
        }

        $systemctl = (string) $this->config->get('fpm.systemctl', '/usr/bin/systemctl');
        $avahi = $this->serviceActive($systemctl, 'avahi-daemon.service');
        $publisher = $this->serviceActive($systemctl, 'siteanvil-mdns.service');

        if (!$avahi || !$publisher) {
            $down = [];
            if (!$avahi) {
                $down[] = 'avahi-daemon';
            }
            if (!$publisher) {
                $down[] = 'siteanvil-mdns';
            }

            return $this->row(
                'mDNS publish',
                self::WARN,
                'not active: ' . implode(', ', $down) . '; run: sudo systemctl enable --now avahi-daemon siteanvil-mdns'
            );
        }

        return $this->row('mDNS publish', self::OK, 'avahi-daemon and siteanvil-mdns are active');
    }

    private function serviceActive(string $systemctl, string $service): bool
    {
        try {
            return \SiteAnvil\Support\Process::run([$systemctl, 'is-active', '--quiet', $service], null, [], 10)->ok();
        } catch (\Throwable) {
            return false;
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
