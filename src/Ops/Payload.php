<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

/**
 * Central shape check for every job payload before the worker starts an operation.
 *
 * This check stops oversized or malformed payloads in one place. Operation rules
 * (slug, action, item list, settings) still run inside Rules and the operation.
 */
final class Payload
{
    public const MAX_BYTES = 16384;
    public const MAX_ITEMS = 200;
    public const MAX_STRING = 1024;

    /** @param array<string, mixed> $payload */
    public static function guard(string $type, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);

        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException("Job payload for {$type} is too large.");
        }

        foreach ($payload as $key => $value) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1) {
                throw new \RuntimeException("Job payload for {$type} has an invalid key.");
            }

            self::value($type, $key, $value, 0);
        }
    }

    private static function value(string $type, string $key, mixed $value, int $depth): void
    {
        if (is_string($value)) {
            if (strlen($value) > self::MAX_STRING) {
                throw new \RuntimeException("Job payload field '{$key}' for {$type} is too long.");
            }

            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new \RuntimeException("Job payload field '{$key}' for {$type} contains control characters.");
            }

            return;
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return;
        }

        if (!is_array($value) || $depth >= 2) {
            throw new \RuntimeException("Job payload field '{$key}' for {$type} must contain plain values.");
        }

        if (count($value) > self::MAX_ITEMS) {
            throw new \RuntimeException("Job payload field '{$key}' for {$type} has too many values.");
        }

        foreach ($value as $subKey => $subValue) {
            if (is_string($subKey) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $subKey) !== 1) {
                throw new \RuntimeException("Job payload field '{$key}' for {$type} has an invalid key.");
            }

            self::value($type, $key, $subValue, $depth + 1);
        }
    }
}
