<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use PDO;
use SiteAnvil\Support\Logger;

/**
 * Creates and drops one site database and its user. The PDO handle must be the root login.
 */
final class Database
{
    public static function create(PDO $admin, string $dbName, string $dbPass, Logger $log): void
    {
        self::checkName($dbName);

        $user = $admin->quote($dbName);
        $pass = $admin->quote($dbPass);

        $admin->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $admin->exec("CREATE USER IF NOT EXISTS {$user}@'localhost' IDENTIFIED BY {$pass}");
        $admin->exec("ALTER USER {$user}@'localhost' IDENTIFIED BY {$pass}");
        $admin->exec("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO {$user}@'localhost'");
        $admin->exec('FLUSH PRIVILEGES');

        $log->info("Created database {$dbName} and user {$dbName}@localhost");
    }

    public static function drop(PDO $admin, string $dbName, Logger $log): void
    {
        self::checkName($dbName);

        $user = $admin->quote($dbName);

        $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $admin->exec("DROP USER IF EXISTS {$user}@'localhost'");
        $admin->exec('FLUSH PRIVILEGES');

        $log->info("Dropped database {$dbName} and its user");
    }

    /** The name goes inside backticks, so accept only what Rules::dbName can make. */
    private static function checkName(string $dbName): void
    {
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $dbName)) {
            throw new \RuntimeException("Refusing database name '{$dbName}'.");
        }
    }
}
