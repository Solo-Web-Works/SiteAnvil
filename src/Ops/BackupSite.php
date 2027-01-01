<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Backups;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Writes one backup: a tar.gz of the site files and a gzipped dump of the database.
 * Old backups are removed at the end, so the retention rule also holds without cron.
 */
final class BackupSite implements Operation
{
    private const DB_TIMEOUT = 900;
    private const FILE_TIMEOUT = 1800;

    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $slug = Rules::slug($payload['slug'] ?? null);
        $label = trim((string) ($payload['label'] ?? ''));
        $label = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $label));

        if (strlen($label) > 64) {
            $label = substr($label, 0, 64);
        }

        $pdo = Db::connect($config);
        $instance = (new Instances($pdo))->findOrFail($slug);

        $path = SitePath::resolve($config, $instance);
        $backupRoot = rtrim((string) $config->get('paths.backups'), '/');

        if ($backupRoot === '' || !str_starts_with($backupRoot, '/')) {
            throw new \RuntimeException('Configured backup directory is invalid.');
        }

        $dir = $backupRoot . '/' . $slug;

        if (is_link($dir)) {
            throw new \RuntimeException("Refusing to use symbolic link {$dir}.");
        }

        $this->makeDir($dir);

        $minFreeMb = (int) $config->get('backups.min_free_mb', 512);
        $free = @disk_free_space($dir);

        if ($minFreeMb > 0 && is_float($free) && $free < $minFreeMb * 1024 * 1024) {
            throw new \RuntimeException('Not enough free disk space for a backup.');
        }

        $backups = new Backups($pdo);

        foreach ($backups->prune($config, $log) as $gone) {
            $log->info('Pruned ' . $gone);
        }

        $limit = (int) $config->get('backups.max_per_site', 20);

        if ($limit > 0 && count($backups->forInstance((int) $instance['id'], 1000)) >= $limit) {
            throw new \RuntimeException(
                "Site '{$slug}' has the maximum number of backups ({$limit}). Wait for the retention cleanup or remove an old backup."
            );
        }

        $base = $slug . '-' . date('Ymd-His');
        $files = $dir . '/' . $base . '.tar.gz';
        $dump = $dir . '/' . $base . '.sql.gz';

        for ($n = 2; is_file($files) || is_file($dump); $n++) {
            $files = $dir . '/' . $base . '-' . $n . '.tar.gz';
            $dump = $dir . '/' . $base . '-' . $n . '.sql.gz';
        }

        $log->info("Backing up {$slug} into {$dir}");

        $this->dumpDatabase($config, $log, $path, $dir . '/.' . $base . '.sql', $dump);

        try {
            $this->packFiles($log, $path, $files);
        } catch (\Throwable $e) {
            // No row will point at this dump, so do not keep it.
            @unlink($dump);
            throw $e;
        }

        @chmod($files, 0640);
        @chmod($dump, 0640);

        $size = (int) @filesize($files) + (int) @filesize($dump);
        $id = $backups->add((int) $instance['id'], $dir, $files, $dump, $size, $label);

        $log->info("Backup #{$id} is ready: " . basename($files) . ', ' . basename($dump) . " ({$size} bytes)");

        foreach ($backups->prune($config, $log) as $gone) {
            $log->info('Pruned ' . $gone);
        }

        return [
            'backup_id' => $id,
            'slug' => $slug,
            'dir' => $dir,
            'files' => $files,
            'database' => $dump,
            'size_bytes' => $size,
        ];
    }

    private function dumpDatabase(Config $config, Logger $log, string $path, string $tmp, string $target): void
    {
        if (is_file($tmp)) {
            @unlink($tmp);
        }

        try {
            // WP-CLI runs as the site user, which cannot enter the root-only backup folder.
            // Send the dump to stdout and let root open the file inside the backup folder.
            @touch($tmp);
            @chmod($tmp, 0600);
            Wp::run($config, $log, $path, ['db', 'export', '-', '--quiet'], self::DB_TIMEOUT, $tmp);

            if (!is_file($tmp) || filesize($tmp) === 0) {
                throw new \RuntimeException('The database export wrote no file.');
            }

            $result = Process::run(['gzip', '-9', $tmp], null, [], self::DB_TIMEOUT);

            if (!$result->ok() || !is_file($tmp . '.gz')) {
                throw new \RuntimeException('gzip failed: ' . $result->output());
            }

            if (!rename($tmp . '.gz', $target)) {
                throw new \RuntimeException("Cannot move the database dump to {$target}.");
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            @unlink($tmp . '.gz');
            throw $e;
        }

        $log->info('Wrote database dump ' . basename($target));
    }

    private function packFiles(Logger $log, string $path, string $target): void
    {
        $result = Process::run(['tar', '-czf', $target, '-C', dirname($path), basename($path)], null, [], self::FILE_TIMEOUT);

        if (!$result->ok() || !is_file($target) || filesize($target) === 0) {
            @unlink($target);
            throw new \RuntimeException('tar failed: ' . $result->output());
        }

        $log->info('Wrote file archive ' . basename($target));
    }

    private function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create backup directory {$dir}.");
        }
    }
}
