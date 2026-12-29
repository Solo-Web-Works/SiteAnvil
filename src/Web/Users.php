<?php

declare(strict_types=1);

namespace SiteAnvil\Web;

use PDO;

/**
 * The admin users of the control plane. One or more rows, role is always 'admin' in v1.
 */
final class Users
{
    public function __construct(private readonly PDO $pdo) {}

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    /** @return array<string, mixed>|null */
    public function find(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->pdo->query(
            'SELECT id, username, role, last_login_at, created_at FROM users ORDER BY username'
        )->fetchAll();
    }

    public function create(string $username, string $password): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO users (username, password_hash, role) VALUES (?, ?, 'admin')"
        );
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);

        return (int) $this->pdo->lastInsertId();
    }

    public function setPassword(int $id, string $password): void
    {
        $this->setPasswordHash($id, password_hash($password, PASSWORD_DEFAULT));
    }

    /** Store an already hashed password and end all open sessions. */
    public function setPasswordHash(int $id, string $hash): void
    {
        $this->pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
            ->execute([$hash, $id]);
    }

    public function touchLogin(int $id): void
    {
        $this->pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$id]);
    }
}
