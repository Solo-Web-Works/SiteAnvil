<?php

declare(strict_types=1);

namespace SiteAnvil\Cli;

use SiteAnvil\Config;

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

        $socket = (string) $this->config->get('db.socket');
        $rows[] = $this->row('mysql socket', file_exists($socket) ? self::OK : self::FAIL, $socket);

        $wp = (string) $this->config->get('paths.wp_cli');
        if (is_file($wp) && is_executable($wp)) {
            $result = $this->runSafe([$wp, '--version', '--allow-root']);
            $rows[] = $this->row('wp-cli', $result->ok() ? self::OK : self::WARN, $result->ok() ? $result->output() : $result->output());
        } else {
            $rows[] = $this->row('wp-cli', self::FAIL, "not executable: {$wp}");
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

        $rows[] = $this->row(
            'sudo helper',
            is_executable('/usr/sbin/siteanvil-apply') ? self::OK : self::FAIL,
            '/usr/sbin/siteanvil-apply'
        );

        $rows[] = $this->row(
            'sudoers rule',
            is_file('/etc/sudoers.d/siteanvil') ? self::OK : self::FAIL,
            '/etc/sudoers.d/siteanvil'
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
        $rows[] = $this->schemaCheck();

        foreach (\SiteAnvil\Plugins\PluginManager::doctorChecks($this->config) as $row) {
            $rows[] = $row;
        }

        return $rows;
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
