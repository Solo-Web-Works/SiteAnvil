<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Removes passwords and other secrets from command text, error text and job results.
 * Use this at every boundary that logs or returns data.
 */
final class Redact
{
    /** Keys that must never be written to a log or returned to a caller. */
    private const SECRET_KEYS = [
        'admin_password',
        'db_pass',
        'password',
        'new_password',
        'current_password',
        'confirm_password',
        'password_hash',
        'secret',
        'token',
    ];

    /** @param list<string> $command */
    public static function command(array $command): string
    {
        $out = [];
        $maskNext = false;

        foreach ($command as $arg) {
            $arg = (string) $arg;

            if ($maskNext) {
                $out[] = '***';
                $maskNext = false;
                continue;
            }

            if (self::isSecretFlag($arg)) {
                if (str_contains($arg, '=')) {
                    $out[] = substr($arg, 0, strpos($arg, '=') + 1) . '***';
                } else {
                    $out[] = $arg;
                    $maskNext = true;
                }
                continue;
            }

            if (preg_match('/^(?:DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)$/', $arg) === 1) {
                $out[] = $arg;
                $maskNext = true;
                continue;
            }

            $out[] = self::text($arg);
        }

        return implode(' ', $out);
    }

    public static function isSecretFlag(string $arg): bool
    {
        return preg_match('/^--(?:[a-z0-9_-]*(?:password|pass)|dbpass|secret|token)(?:=|$)/i', $arg) === 1;
    }

    public static function text(string $text): string
    {
        $text = preg_replace_callback(
            '/(--(?:[a-z0-9_-]*(?:password|pass)|dbpass|secret|token)=)([^\s"\']+)/i',
            static fn (array $m): string => $m[1] . '***',
            $text
        ) ?? $text;

        $text = preg_replace('/(password\s*=\s*)[^\r\n]+/i', '$1***', $text) ?? $text;

        return $text;
    }

    /**
     * Remove secret keys from a result array and redact secret-looking string values.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function result(array $result): array
    {
        $out = [];

        foreach ($result as $key => $value) {
            if (is_string($key) && self::isSecretKey($key)) {
                continue;
            }

            if (is_array($value)) {
                $out[$key] = self::result($value);
            } elseif (is_string($value)) {
                $out[$key] = self::text($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private static function isSecretKey(string $key): bool
    {
        $key = strtolower($key);

        foreach (self::SECRET_KEYS as $secretKey) {
            if ($key === $secretKey || str_ends_with($key, '_' . $secretKey)) {
                return true;
            }
        }

        return false;
    }
}
