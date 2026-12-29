<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Retention;

/**
 * The backups table: one row per backup, made of a file archive and a database dump.
 */
final class Backups
{
    public function __construct(private readonly PDO $pdo) {}

    public function add(int $instanceId, string $dir, string $filesPath, string $dbPath, int $sizeBytes, string $label = ''): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO backups (instance_id, path, files_path, db_path, size_bytes, label)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$instanceId, $dir, $filesPath, $dbPath, $sizeBytes, $label]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function forInstance(int $instanceId, int $limit = 30): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM backups WHERE instance_id = ? ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $instanceId, PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM backups WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** Find one backup of a site by its archive name, with or without ".tar.gz". */
    public function forFile(int $instanceId, string $name): ?array
    {
        $wanted = basename($name);

        if (!str_ends_with($wanted, '.tar.gz')) {
            $wanted .= '.tar.gz';
        }

        foreach ($this->forInstance($instanceId, 500) as $row) {
            if (basename((string) $row['files_path']) === $wanted) {
                return $row;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->pdo->query('SELECT * FROM backups ORDER BY id')->fetchAll();
    }

    /**
     * Remove backups that are older than the retention days, and rows whose files are gone.
     *
     * @return list<string> What was removed, for the log.
     */
    public function prune(Config $config, Logger $log): array
    {
        $cutoff = Retention::cutoff($config);
        $removed = [];

        foreach ($this->all() as $row) {
            $created = strtotime((string) ($row['created_at'] ?? ''));
            $expired = $created === false || $created < $cutoff;
            $missing = !is_file((string) $row['files_path']) || !is_file((string) $row['db_path']);

            if (!$expired && !$missing) {
                continue;
            }

            $slug = $this->slugForInstance((int) $row['instance_id']);

            if ($slug === null) {
                $log->warn('Backup #' . $row['id'] . ' has no site; row kept for inspection.');
                continue;
            }

            $this->removeRow($config, $slug, $row, $removed, $log);
        }

        return $removed;
    }

    public function remove(int $id): void
    {
        $this->pdo->prepare('DELETE FROM backups WHERE id = ?')->execute([$id]);
    }

    private function slugForInstance(int $instanceId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT slug FROM instances WHERE id = ?');
        $stmt->execute([$instanceId]);
        $slug = $stmt->fetchColumn();

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * Remove one expired backup row, but only inside the validated per-site backup folder.
     *
     * @param array<string, mixed> $row
     * @param list<string> $removed
     */
    private function removeRow(Config $config, string $slug, array $row, array &$removed, Logger $log): void
    {
        $root = rtrim((string) $config->get('paths.backups'), '/');
        $expectedDir = $root . '/' . $slug;

        foreach (['files_path', 'db_path'] as $key) {
            $file = (string) ($row[$key] ?? '');

            if ($file === '') {
                continue;
            }

            if (!SitePath::isFileInside($file, $expectedDir, false)) {
                $log->warn("Refusing to remove backup path outside {$expectedDir}: {$file}. The row is kept.");

                return;
            }

            if (is_file($file) && !@unlink($file)) {
                $log->warn("Cannot remove {$file}. The backup row is kept.");

                return;
            }
        }

        $dir = (string) ($row['path'] ?? '');

        if ($dir === $expectedDir && is_dir($dir) && !is_link($dir) && !(new \FilesystemIterator($dir))->valid()) {
            @rmdir($dir);
        }

        $this->remove((int) $row['id']);
        $removed[] = 'backup #' . $row['id'] . ' (' . basename((string) $row['files_path']) . ')';
    }
}
