<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * Reads and writes the instance rows in the state database.
 */
final class Instances
{
    public const STATUS_CREATING = 'creating';
    public const STATUS_RUNNING = 'running';
    public const STATUS_STOPPED = 'stopped';
    public const STATUS_ERROR = 'error';
    public const STATUS_DELETING = 'deleting';

    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string, mixed>|null */
    public function find(string $slug): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM instances WHERE slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Find one site or fail with the shared "not managed" message.
     *
     * @return array<string, mixed>
     */
    public function findOrFail(string $slug): array
    {
        $site = $this->find($slug);

        if ($site === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        return $site;
    }

    /**
     * Accept only sites that are not in another state change (running or stopped).
     *
     * @param array<string, mixed> $instance
     */
    public static function assertIdle(array $instance): void
    {
        $status = (string) ($instance['status'] ?? '');

        if ($status !== self::STATUS_RUNNING && $status !== self::STATUS_STOPPED) {
            $slug = (string) ($instance['slug'] ?? '');

            throw new \RuntimeException(
                "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end."
            );
        }
    }

    /**
     * Accept only running sites (bulk items and scans need a live site).
     *
     * @param array<string, mixed> $instance
     */
    public static function assertRunning(array $instance): void
    {
        $status = (string) ($instance['status'] ?? '');

        if ($status !== self::STATUS_RUNNING) {
            $slug = (string) ($instance['slug'] ?? '');

            throw new \RuntimeException("Site '{$slug}' is not running (status: {$status}).");
        }
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM instances WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->pdo->query('SELECT * FROM instances ORDER BY slug')->fetchAll();
    }

    /**
     * @param array{slug: string, domain: string, path: string, php_version: string, db_name: string, db_user: string, db_pass: string, admin_user: string, admin_email: string} $data
     */
    public function insert(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO instances (slug, domain, path, php_version, db_name, db_user, db_pass, admin_user, admin_email, status)
             VALUES (:slug, :domain, :path, :php_version, :db_name, :db_user, :db_pass, :admin_user, :admin_email, :status)'
        );

        $stmt->execute($data + ['status' => self::STATUS_CREATING]);

        return (int) $this->pdo->lastInsertId();
    }

    public function setStatus(int $id, string $status, ?string $notes = null): void
    {
        $stmt = $this->pdo->prepare('UPDATE instances SET status = ?, notes = COALESCE(?, notes) WHERE id = ?');
        $stmt->execute([$status, $notes, $id]);
    }

    public function markRunning(int $id, string $adminUser, string $adminEmail, ?int $sizeBytes = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE instances SET status = ?, admin_user = ?, admin_email = ?, size_bytes = COALESCE(?, size_bytes) WHERE id = ?'
        );
        $stmt->execute([self::STATUS_RUNNING, $adminUser, $adminEmail, $sizeBytes, $id]);
    }

    public function setSize(int $id, int $bytes): void
    {
        $this->pdo->prepare('UPDATE instances SET size_bytes = ? WHERE id = ?')->execute([max(0, $bytes), $id]);
    }

    public function setPhpSettings(int $id, string $json): void
    {
        $this->pdo->prepare('UPDATE instances SET php_settings = ? WHERE id = ?')->execute([$json, $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM instances WHERE id = ?')->execute([$id]);
    }
}
