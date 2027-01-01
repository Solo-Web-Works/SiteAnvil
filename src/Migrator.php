<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * Applies the SQL files in sql/ in name order, once each.
 */
final class Migrator
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return list<string> */
    public function pending(): array
    {
        // The web user can read the schema table but cannot create it.
        if (!$this->tableExists()) {
            $this->ensureTable();
        }

        $done = $this->applied();

        $pending = [];
        foreach ($this->files() as $file) {
            $version = basename($file);
            if (!in_array($version, $done, true)) {
                $pending[] = $version;
            }
        }

        return $pending;
    }

    /** @return list<string> Applied file names. */
    public function run(): array
    {
        $this->ensureTable();
        $applied = [];

        foreach ($this->pending() as $version) {
            $sql = (string) file_get_contents($this->dir() . '/' . $version);

            foreach ($this->split($sql) as $statement) {
                $this->pdo->exec($statement);
            }

            $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
            $applied[] = $version;
        }

        return $applied;
    }

    /** @return list<string> */
    public function files(): array
    {
        $files = glob($this->dir() . '/*.sql') ?: [];
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function applied(): array
    {
        return $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function dir(): string
    {
        return Config::root() . '/sql';
    }

    private function tableExists(): bool
    {
        try {
            // MariaDB does not accept a bound parameter in SHOW TABLES LIKE.
            $stmt = $this->pdo->query("SHOW TABLES LIKE 'schema_migrations'");

            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(128) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * Split a SQL file into statements. The project SQL has no semicolon inside a string.
     * Comment lines are removed first, so a leading comment cannot swallow a statement.
     *
     * @return list<string>
     */
    private function split(string $sql): array
    {
        $lines = preg_split('/\R/', $sql) ?: [];
        $code = [];
        foreach ($lines as $line) {
            if (str_starts_with(ltrim($line), '--')) {
                continue;
            }
            $code[] = $line;
        }

        $parts = preg_split('/;\s*(?:\R|$)/', implode("\n", $code)) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }
}
