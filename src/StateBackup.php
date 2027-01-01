<?php

declare(strict_types=1);

namespace SiteAnvil;

use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Retention;

/**
 * Saves the control plane database (the state database) to a gzipped dump.
 * Old state backups are removed with the same retention days as site backups.
 */
final class StateBackup
{
    /** @return array{path: string, size_bytes: int, removed: list<string>} */
    public static function run(Config $config, Logger $log): array
    {
        $dir = rtrim((string) $config->get('paths.backups'), '/') . '/state';

        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create state backup directory {$dir}.");
        }

        // Two cron or manual runs must not pick the same file name and overwrite each other.
        $lockFile = $dir . '/.state-backup.lock';
        $lock = @fopen($lockFile, 'c');

        if ($lock === false) {
            throw new \RuntimeException("Cannot open state backup lock {$lockFile}.");
        }

        @chmod($lockFile, 0600);

        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new \RuntimeException('Cannot lock the state backup folder.');
        }

        try {
            return self::runLocked($config, $log, $dir);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{path: string, size_bytes: int, removed: list<string>} */
    private static function runLocked(Config $config, Logger $log, string $dir): array
    {
        $bin = self::dumpBinary();

        if ($bin === null) {
            throw new \RuntimeException('mariadb-dump or mysqldump was not found.');
        }

        $base = 'siteanvil-' . date('Ymd-His');
        $target = $dir . '/' . $base . '.sql.gz';

        for ($n = 2; is_file($target); $n++) {
            $target = $dir . '/' . $base . '-' . $n . '.sql.gz';
        }

        // Keep the plaintext dump and login file inside a root-only directory in the backup root.
        $tmpDir = $dir . '/.tmp-' . bin2hex(random_bytes(8));

        $oldUmask = umask(0077);
        $made = mkdir($tmpDir, 0700);
        umask($oldUmask);

        if (!$made && !is_dir($tmpDir)) {
            throw new \RuntimeException('Cannot create the temporary state backup directory.');
        }

        @chmod($tmpDir, 0700);
        $tmp = $tmpDir . '/dump.sql';
        $defaults = $tmpDir . '/client.cnf';
        $dbName = (string) $config->get('db.name');

        $login = "[client]\n"
            . 'user=' . (string) $config->get('db.user') . "\n"
            . 'password=' . (string) $config->get('db.pass') . "\n"
            . 'socket=' . (string) $config->get('db.socket') . "\n";

        $old = umask(0077);
        $written = file_put_contents($defaults, $login) !== false;
        $pre = touch($tmp);
        umask($old);

        if (!$written || !$pre) {
            @unlink($defaults);
            @unlink($tmp);
            @rmdir($tmpDir);
            throw new \RuntimeException('Cannot write the temporary database login file.');
        }

        @chmod($defaults, 0600);
        @chmod($tmp, 0600);
        $log->info("Dumping the state database {$dbName}");

        try {
            // The client requires the defaults file to be the first option.
            $result = Process::run(
                [
                    $bin,
                    '--defaults-extra-file=' . $defaults,
                    '--single-transaction',
                    '--skip-lock-tables',
                    '--routines',
                    $dbName,
                ],
                null,
                [],
                600,
                $tmp
            );

            if (!$result->ok()) {
                throw new \RuntimeException('Database dump failed: ' . trim($result->output()));
            }

            if (!is_file($tmp) || filesize($tmp) === 0) {
                throw new \RuntimeException('The database dump wrote no file.');
            }

            $gz = Process::run(['gzip', '-9', $tmp], null, [], 600);

            if (!$gz->ok() || !is_file($tmp . '.gz')) {
                throw new \RuntimeException('gzip failed: ' . $gz->output());
            }

            if (!rename($tmp . '.gz', $target)) {
                throw new \RuntimeException("Cannot move the dump to {$target}.");
            }

            @chmod($target, 0640);
        } finally {
            @unlink($defaults);
            @unlink($tmp);
            @unlink($tmp . '.gz');
            @rmdir($tmpDir);
        }

        $size = (int) filesize($target);
        $log->info('State backup ready: ' . basename($target) . " ({$size} bytes)");

        $removed = self::prune($config, $dir, $log);

        return ['path' => $target, 'size_bytes' => $size, 'removed' => $removed];
    }

    /** Remove state backups older than the retention days. */
    public static function prune(Config $config, string $dir, Logger $log): array
    {
        $cutoff = Retention::cutoff($config);
        $removed = [];

        foreach (glob($dir . '/siteanvil-*.sql.gz') ?: [] as $file) {
            if (!is_file($file) || (int) @filemtime($file) >= $cutoff) {
                continue;
            }

            if (@unlink($file)) {
                $removed[] = basename($file);
                $log->info('Pruned state backup ' . basename($file));
            }
        }

        return $removed;
    }

    private static function dumpBinary(): ?string
    {
        foreach (['/usr/bin/mariadb-dump', '/usr/bin/mysqldump', '/bin/mariadb-dump', '/bin/mysqldump'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
