<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * Database connection helper.
 */
final class Db
{
    private static ?PDO $state = null;

    public static function connect(Config $config): PDO
    {
        if (self::$state instanceof PDO) {
            return self::$state;
        }

        $socket = (string) $config->get('db.socket');
        $name = (string) $config->get('db.name');

        $dsn = "mysql:unix_socket={$socket};dbname={$name};charset=utf8mb4";

        try {
            self::$state = new PDO(
                $dsn,
                (string) $config->get('db.user'),
                (string) $config->get('db.pass'),
                self::options()
            );
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                "Cannot connect to database '{$name}' as '{$config->get('db.user')}': " . $e->getMessage(),
                0,
                $e
            );
        }

        return self::$state;
    }

    /**
     * Connection as the database root user over the unix socket.
     * MariaDB and MySQL trust the socket owner, so this works only in a root process (the worker).
     */
    public static function admin(Config $config): PDO
    {
        $socket = (string) $config->get('db.socket');
        $dsn = "mysql:unix_socket={$socket};charset=utf8mb4";

        try {
            return new PDO($dsn, 'root', '', self::options());
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                'Cannot connect as database root over ' . $socket . ': ' . $e->getMessage()
                . ' Site jobs must run as root (the siteanvil-worker service).',
                0,
                $e
            );
        }
    }

    public static function server(Config $config): PDO
    {
        $socket = (string) $config->get('db.socket');
        $dsn = "mysql:unix_socket={$socket};charset=utf8mb4";

        return new PDO(
            $dsn,
            (string) $config->get('db.user'),
            (string) $config->get('db.pass'),
            self::options()
        );
    }

    /** @return array<int, mixed> */
    private static function options(): array
    {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
    }
}
