<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Database;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\Hosts;
use SiteAnvil\Site\Meta;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\Size;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Creates one WordPress site: database, files, wp-config.php, install, vhost and hosts line.
 *
 * Any failure rolls the whole site back, so a half-made site never stays behind.
 */
final class CreateSite implements Operation
{
    private const WP_TIMEOUT = 900;

    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $slug = Rules::slug($payload['slug'] ?? null);

        $webroot = rtrim((string) $config->get('paths.webroot'), '/');
        $suffix = (string) $config->get('sites.domain_suffix');
        $domain = $slug . '.' . $suffix;
        $path = $webroot . '/' . $slug;
        $php = Rules::phpVersion($payload['php_version'] ?? $config->get('sites.php_version'));
        $dbName = Rules::dbName($slug);
        $dbPass = bin2hex(random_bytes(16));
        $adminUser = Rules::adminUser($payload['admin_user'] ?? 'admin');
        $adminEmail = Rules::email($payload['admin_email'] ?? ('admin@' . $domain));
        $adminPass = bin2hex(random_bytes(9));
        $plugins = Rules::plugins($payload['plugins'] ?? []);
        $title = ucfirst($slug) . ' (dev)';

        $pdo = Db::connect($config);
        $instances = new Instances($pdo);
        $hosts = new Hosts((string) $config->get('paths.hosts'));
        $apache = new Apache($config);

        if ($instances->find($slug) !== null) {
            throw new \RuntimeException("Site '{$slug}' already exists. Delete it first or choose another name.");
        }

        if (is_dir($path) && (new \FilesystemIterator($path))->valid()) {
            throw new \RuntimeException("Directory {$path} is not empty. Move it away first.");
        }

        if ($hosts->has($domain)) {
            throw new \RuntimeException("/etc/hosts already has an entry for {$domain}.");
        }

        $id = $instances->insert([
            'slug' => $slug,
            'domain' => $domain,
            'path' => $path,
            'php_version' => $php,
            'db_name' => $dbName,
            'db_user' => $dbName,
            'db_pass' => $dbPass,
            'admin_user' => $adminUser,
            'admin_email' => $adminEmail,
        ]);

        $log->info("Creating site {$slug}: domain {$domain}, path {$path}, database {$dbName}, PHP {$php}");

        try {
            $admin = Db::admin($config);

            Database::create($admin, $dbName, $dbPass, $log);
            $this->makeDirectory($log, $path);

            Wp::run($config, $log, $path, ['core', 'download', '--allow-root', '--quiet'], self::WP_TIMEOUT);
            Wp::run($config, $log, $path, [
                'config', 'create',
                '--dbname=' . $dbName,
                '--dbuser=' . $dbName,
                '--dbpass=' . $dbPass,
                '--dbhost=localhost:' . (string) $config->get('db.socket'),
                '--skip-check',
                '--allow-root',
                '--quiet',
            ]);
            Wp::run($config, $log, $path, [
                'core', 'install',
                '--url=http://' . $domain,
                '--title=' . $title,
                '--admin_user=' . $adminUser,
                '--admin_password=' . $adminPass,
                '--admin_email=' . $adminEmail,
                '--skip-email',
                '--allow-root',
                '--quiet',
            ], self::WP_TIMEOUT);
            Wp::run($config, $log, $path, ['rewrite', 'structure', '/%postname%/', '--hard', '--allow-root', '--quiet']);

            $pluginResult = $this->installPlugins($config, $log, $path, $plugins);

            Meta::write($slug, $domain, $php, $dbName, $path);
            Wp::chown($config, $log, $path);
            (new Fpm($config))->install($slug, $php, $path, $log);
            $apache->install($slug, $domain, $path, $php, $log);

            if (!$hosts->add($domain, $slug)) {
                throw new \RuntimeException("Could not add {$domain} to the hosts file.");
            }

            $size = Size::bytes($path);
            $instances->markRunning($id, $adminUser, $adminEmail, $size);
            $log->info("Site size: {$size} bytes");
        } catch (\Throwable $e) {
            $log->error("Create failed for {$slug}: " . $e->getMessage());
            $this->rollback($config, $log, $instances, $id, $slug, $path, $dbName, $php);
            throw $e;
        }

        $log->info("Site {$slug} is ready at http://{$domain} (admin user {$adminUser})");

        return [
            'slug' => $slug,
            'domain' => $domain,
            'url' => 'http://' . $domain,
            'path' => $path,
            'php_version' => $php,
            'db_name' => $dbName,
            'db_user' => $dbName,
            'admin_user' => $adminUser,
            'admin_email' => $adminEmail,
            'admin_password' => $adminPass,
            'plugins' => $pluginResult['ok'],
            'plugins_failed' => $pluginResult['failed'],
        ];
    }

    private function makeDirectory(Logger $log, string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0755, true) && !is_dir($path)) {
            throw new \RuntimeException("Cannot create {$path}.");
        }

        $log->info("Created directory {$path}");
    }

    /**
     * Install the optional plugins. A bad slug is a warning, not a reason to remove the site.
     *
     * @param list<string> $plugins
     * @return array{ok: list<string>, failed: list<string>}
     */
    private function installPlugins(Config $config, Logger $log, string $path, array $plugins): array
    {
        $ok = [];
        $failed = [];

        foreach ($plugins as $plugin) {
            try {
                Wp::run($config, $log, $path, ['plugin', 'install', $plugin, '--activate', '--allow-root', '--quiet'], self::WP_TIMEOUT);
                $ok[] = $plugin;
            } catch (\Throwable $e) {
                $log->warn("Plugin {$plugin} did not install: " . $e->getMessage());
                $failed[] = $plugin;
            }
        }

        return ['ok' => $ok, 'failed' => $failed];
    }

    /** Best effort: log every failed step, never throw. */
    private function rollback(
        Config $config,
        Logger $log,
        Instances $instances,
        int $id,
        string $slug,
        string $path,
        string $dbName,
        string $php = ''
    ): void {
        $log->warn("Rolling back site {$slug}");

        try {
            (new Apache($config))->remove($slug, $log);
        } catch (\Throwable $e) {
            $log->warn('Rollback: vhost not removed: ' . $e->getMessage());
        }

        if ($php !== '') {
            try {
                (new Fpm($config))->remove($slug, $php, $log);
            } catch (\Throwable $e) {
                $log->warn('Rollback: PHP-FPM pool not removed: ' . $e->getMessage());
            }
        }

        try {
            (new Hosts((string) $config->get('paths.hosts')))->remove($slug);
        } catch (\Throwable $e) {
            $log->warn('Rollback: hosts line not removed: ' . $e->getMessage());
        }

        if (is_dir($path)) {
            $result = Process::run(['rm', '-rf', '--', $path], null, [], 120);
            if (!$result->ok()) {
                $log->warn('Rollback: files not removed: ' . $result->output());
            } else {
                $log->info("Rollback: removed {$path}");
            }
        }

        try {
            Database::drop(Db::admin($config), $dbName, $log);
        } catch (\Throwable $e) {
            $log->warn('Rollback: database not dropped: ' . $e->getMessage());
        }

        try {
            $instances->delete($id);
        } catch (\Throwable $e) {
            $log->warn('Rollback: instance row not deleted: ' . $e->getMessage());
        }
    }
}
