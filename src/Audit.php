<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * Append-only audit trail in the state database.
 *
 * The web database login can only INSERT rows, so the web app cannot change or
 * remove an audit row. A failed audit write never stops the action itself.
 */
final class Audit
{
    private static string $actor = 'system';
    private static string $ip = '';

    /** Set the current actor and source IP for later records in this request. */
    public static function context(string $actor, string $ip): void
    {
        self::$actor = self::clean($actor, 128) ?: 'system';
        self::$ip = self::clean($ip, 45);
    }

    public static function record(
        PDO $pdo,
        string $action,
        string $target = '',
        string $result = 'ok',
        string $detail = '',
        ?string $actor = null,
        ?string $ip = null
    ): void {
        try {
            $pdo->prepare(
                'INSERT INTO audit_log (actor, ip, action, target, result, detail) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                self::clean($actor ?? self::$actor, 128) ?: 'system',
                self::clean($ip ?? self::$ip, 45),
                self::clean($action, 64),
                self::clean($target, 191),
                self::clean($result, 16),
                self::clean($detail, 255),
            ]);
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
