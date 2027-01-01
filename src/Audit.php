<?php

declare(strict_types=1);

namespace SiteAnvil;

/**
 * Append-only audit trail in a file outside the state database.
 *
 * Each record is one JSON line in paths.logs/audit.log. The file is root-owned
 * and group-writable by the web server (`root:www-data 0660`), so the web app
 * and the root worker can append but a state-database writer cannot edit or
 * delete rows. A failed audit write never stops the action itself.
 */
final class Audit
{
    private static string $actor = 'system';
    private static string $ip = '';
    private static string $path = '';

    /** Set the audit file for this process. Config calls it on every load. */
    public static function configure(string $path): void
    {
        self::$path = $path;
    }

    /** Set the current actor and source IP for later records in this request. */
    public static function context(string $actor, string $ip): void
    {
        self::$actor = self::clean($actor, 128) ?: 'system';
        self::$ip = self::clean($ip, 45);
    }

    public static function record(
        string $action,
        string $target = '',
        string $result = 'ok',
        string $detail = '',
        ?string $actor = null,
        ?string $ip = null
    ): void {
        if (self::$path === '') {
            return;
        }

        try {
            $row = [
                'time' => date('c'),
                'actor' => self::clean($actor ?? self::$actor, 128) ?: 'system',
                'ip' => self::clean($ip ?? self::$ip, 45),
                'action' => self::clean($action, 64),
                'target' => self::clean($target, 191),
                'result' => self::clean($result, 16),
                'detail' => self::clean($detail, 255),
            ];
            $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $dir = dirname(self::$path);

            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }

            $existed = is_file(self::$path);
            $handle = @fopen(self::$path, 'ab');

            if ($handle === false) {
                return;
            }

            try {
                if (flock($handle, LOCK_EX)) {
                    fwrite($handle, $line);
                    fflush($handle);
                    flock($handle, LOCK_UN);
                }
            } finally {
                fclose($handle);
            }

            if (!$existed) {
                @chmod(self::$path, 0640);
            }
        } catch (\Throwable) {
            // The audit trail must not break the action or hide its real result.
        }
    }

    private static function clean(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '';

        return substr(trim($value), 0, $max);
    }
}
