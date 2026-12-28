<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Core\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Ops\BackupSite;
use SiteAnvil\Ops\Operation;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Plugins\SitePlugins;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Size;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;

/**
 * Checks or updates the WordPress core of one site with WP-CLI.
 * The result is stored in the site_plugins row of the core plugin.
 */
final class CoreManage implements Operation
{
    private const TIMEOUT = 900;

    public function run(array $payload, Logger $log): array
    {
        $slug = Rules::slug($payload['slug'] ?? null);
        $action = is_string($payload['action'] ?? null) ? strtolower(trim((string) $payload['action'])) : '';

        if (!in_array($action, ['check', 'update'], true)) {
            throw new \RuntimeException("Unknown core action '{$action}'. Use check or update.");
        }

        $config = Config::load();
        $pdo = Db::connect($config);

        if (!PluginManager::isEnabled('core', $pdo)) {
            throw new \RuntimeException("Plugin 'core' is off. Turn it on in Plugins.");
        }

        $instances = new Instances($pdo);
        $instance = $instances->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $status = (string) $instance['status'];

        if ($status !== 'running' && $status !== 'stopped') {
            throw new \RuntimeException(
                "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end."
            );
        }

        $path = SitePath::resolve($config, $instance);

        $id = (int) $instance['id'];
        $plugins = new SitePlugins($pdo);
        $current = $plugins->state($id, 'core')['data'];

        if ($action === 'check') {
            $log->info("Checking WordPress core on {$slug}");
            $info = self::inspect($config, $log, $path);
            $plugins->set($id, 'core', true, [
                'version' => $info['version'],
                'latest' => $info['latest'],
                'update' => $info['update'],
                'checked_at' => date('Y-m-d H:i:s'),
                'updated_at' => (string) ($current['updated_at'] ?? ''),
                'previous' => (string) ($current['previous'] ?? ''),
                'backup_id' => (int) ($current['backup_id'] ?? 0),
            ]);

            $state = $info['update']
                ? "update available ({$info['latest']})"
                : 'up to date';
            $log->info("WordPress {$info['version']} on {$slug}: {$state}");

            return [
                'slug' => $slug,
                'action' => 'check',
                'version' => $info['version'],
                'latest' => $info['latest'],
                'update' => $info['update'],
            ];
        }

        $old = (string) ($current['version'] ?? '');

        $log->info('Making a backup before the core update');

        try {
            $backup = (new BackupSite())->run(['slug' => $slug, 'label' => 'before core update'], $log);
        } catch (\Throwable $e) {
            throw new \RuntimeException('The core update stopped because the backup failed: ' . $e->getMessage(), 0, $e);
        }

        $backupId = (int) ($backup['backup_id'] ?? 0);
        $log->info("Updating WordPress core on {$slug}" . ($old !== '' ? " (from {$old})" : '') . " after backup #{$backupId}");

        try {
            Wp::run($config, $log, $path, ['core', 'update', '--skip-plugins', '--skip-themes'], self::TIMEOUT);
            Wp::run($config, $log, $path, ['core', 'verify-checksums', '--skip-plugins', '--skip-themes'], self::TIMEOUT);
            $version = self::version($config, $log, $path);
            $now = date('Y-m-d H:i:s');

            $plugins->set($id, 'core', true, [
                'version' => $version,
                'latest' => $version,
                'update' => false,
                'checked_at' => $now,
                'updated_at' => $now,
                'previous' => $old,
                'backup_id' => $backupId,
            ]);

            try {
                Wp::run($config, $log, $path, ['core', 'update-db', '--skip-plugins', '--skip-themes'], self::TIMEOUT);
            } catch (\Throwable $e) {
                $log->warn('Core files are updated, but the database upgrade failed: ' . $e->getMessage());
            }
        } finally {
            try {
                Wp::chown($config, $log, $path);
            } catch (\Throwable $e) {
                $log->warn('Could not give the site files to the web user: ' . $e->getMessage());
            }

            try {
                Size::refresh(new Instances($pdo), $instance, $log, true);
            } catch (\Throwable $e) {
                $log->warn('Could not measure the site size: ' . $e->getMessage());
            }
        }

        $log->info(
            "WordPress core on {$slug} is now {$version}"
            . ($old !== '' && $old !== $version ? " (was {$old})" : '')
        );

        return [
            'slug' => $slug,
            'action' => 'update',
            'version' => $version,
            'previous' => $old,
            'backup_id' => $backupId,
            'updated' => true,
        ];
    }

    /** @return array{version: string, latest: string, update: bool} */
    private static function inspect(Config $config, Logger $log, string $path): array
    {
        $version = self::version($config, $log, $path);
        $raw = trim(Wp::output(
            $config,
            $log,
            $path,
            ['core', 'check-update', '--format=json', '--skip-plugins', '--skip-themes'],
            180
        ));

        $latest = $version;
        $update = false;

        if ($raw !== '' && $raw !== '[]') {
            $decoded = json_decode($raw, true);

            if (!is_array($decoded)) {
                throw new \RuntimeException('wp core check-update did not return JSON.');
            }

            foreach ($decoded as $row) {
                if (!is_array($row) || !isset($row['version']) || !is_string($row['version'])) {
                    continue;
                }

                $candidate = trim($row['version']);

                if ($candidate !== '' && version_compare($candidate, $latest, '>')) {
                    $latest = $candidate;
                    $update = true;
                }
            }
        }

        return ['version' => $version, 'latest' => $latest, 'update' => $update];
    }

    private static function version(Config $config, Logger $log, string $path): string
    {
        $raw = trim(Wp::output($config, $log, $path, ['core', 'version', '--skip-plugins', '--skip-themes'], 120));
        $line = trim(explode("\n", $raw)[0] ?? '');

        if ($line === '' || preg_match('/^[0-9][0-9A-Za-z.\-]*$/', $line) !== 1) {
            throw new \RuntimeException('Could not read the WordPress core version.');
        }

        return $line;
    }
}
