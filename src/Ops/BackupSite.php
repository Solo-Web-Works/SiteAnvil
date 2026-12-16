<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Backups;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Rules;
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

        if (strlen($label) > 64) {
            $label = substr($label, 0, 64);
        }

        $pdo = Db::connect($config);
        $instance = (new Instances($pdo))->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $webroot = rtrim((string) $config->get('paths.webroot'), '/');
        $path = (string) $instance['path'];

        if (!is_dir($path)) {
            throw new \RuntimeException("Site directory {$path} is missing.");
        }

        $dir = rtrim((string) $config->get('paths.backups'), '/') . '/' . $slug;
        $this->makeDir($dir);

        $base = $slug . '-' . date('Ymd-His');
        $files = $dir . '/' . $base . '.tar.gz';
        $dump = $dir . '/' . $base . '.sql.gz';

        for ($n = 2; is_file($files) || is_file($dump); $n++) {
            $files = $dir . '/' . $base . '-' . $n . '.tar.gz';
            $dump = $dir . '/' . $base . '-' . $n . '.sql.gz';
        }

        $log->info("Backing up {$slug} into {$dir}");

        $this->dumpDatabase($config, $log, $path, $dir . '/.' . $base . '.sql', $dump);
        $this->packFiles($log, $webroot, $slug, $files);

        @chmod($files, 0640);
        @chmod($dump, 0640);

        $size = (int) @filesize($files) + (int) @filesize($dump);
        $backups = new Backups($pdo);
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

        Wp::run($config, $log, $path, ['db', 'export', $tmp, '--allow-root', '--quiet'], self::DB_TIMEOUT);

        if (!is_file($tmp) || filesize($tmp) === 0) {
            throw new \RuntimeException('The database export wrote no file.');
        }

        $result = Process::run(['gzip', '-9', $tmp], null, [], self::DB_TIMEOUT);

        if (!$result->ok() || !is_file($tmp . '.gz')) {
            @unlink($tmp);
            throw new \RuntimeException('gzip failed: ' . $result->output());
        }

        if (!rename($tmp . '.gz', $target)) {
            throw new \RuntimeException("Cannot move the database dump to {$target}.");
        }

        $log->info('Wrote database dump ' . basename($target));
    }

    private function packFiles(Logger $log, string $webroot, string $slug, string $target): void
    {
        $result = Process::run(['tar', '-czf', $target, '-C', $webroot, $slug], null, [], self::FILE_TIMEOUT);

        if (!$result->ok() || !is_file($target) || filesize($target) === 0) {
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
