<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * Reads and writes the instance rows in the state database.
 */
final class Instances
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<string, mixed>|null */
    public function find(string $slug): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM instances WHERE slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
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
            "INSERT INTO instances (slug, domain, path, php_version, db_name, db_user, db_pass, admin_user, admin_email, status)
             VALUES (:slug, :domain, :path, :php_version, :db_name, :db_user, :db_pass, :admin_user, :admin_email, 'creating')"
        );

        $stmt->execute($data);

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
            "UPDATE instances SET status = 'running', admin_user = ?, admin_email = ?, size_bytes = COALESCE(?, size_bytes) WHERE id = ?"
        );
        $stmt->execute([$adminUser, $adminEmail, $sizeBytes, $id]);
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
