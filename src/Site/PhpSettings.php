<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

/**
 * Per-site PHP settings. The values go into the site's PHP-FPM pool as php_admin_value lines.
 */
final class PhpSettings
{
    public const DEFAULTS = [
        'memory_limit' => '256M',
        'max_execution_time' => '30',
        'upload_max_filesize' => '64M',
        'post_max_size' => '64M',
    ];

    /** Size limits in megabytes: the first value is the minimum, the second the maximum. */
    private const SIZE_LIMITS = [
        'memory_limit' => [32, 4096],
        'upload_max_filesize' => [1, 2048],
        'post_max_size' => [1, 2048],
    ];

    /** @return array<string, string> */
    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    /**
     * Check the settings and fill in defaults for missing keys.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public static function parse(array $input): array
    {
        $out = self::DEFAULTS;

        foreach (array_keys(self::DEFAULTS) as $key) {
            if (array_key_exists($key, $input)) {
                $out[$key] = self::value($key, $input[$key]);
            }
        }

        if (self::megabytes($out['post_max_size']) < self::megabytes($out['upload_max_filesize'])) {
            throw new \RuntimeException(
                'post_max_size (' . $out['post_max_size'] . ') must be at least upload_max_filesize (' . $out['upload_max_filesize'] . ').'
            );
        }

        return $out;
    }

    /**
     * Saved settings of an instance row, or the defaults when the row has none.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    public static function fromRow(array $row): array
    {
        $raw = $row['php_settings'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        if (!is_array($decoded)) {
            return self::DEFAULTS;
        }

        try {
            return self::parse($decoded);
        } catch (\Throwable $e) {
            return self::DEFAULTS;
        }
    }

    /** @param array<string, string> $settings */
    public static function toJson(array $settings): string
    {
        return (string) json_encode(self::parse($settings), JSON_UNESCAPED_SLASHES);
    }

    private static function value(string $key, mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new \RuntimeException("Invalid {$key}. Use a number with a unit, for example 256M.");
        }

        $text = strtoupper(trim((string) $value));

        if ($key === 'max_execution_time') {
            if (!preg_match('/^\d{1,4}$/', $text) || (int) $text < 5 || (int) $text > 3600) {
                throw new \RuntimeException('max_execution_time must be a whole number of seconds from 5 to 3600.');
            }

            return (string) (int) $text;
        }

        if (!preg_match('/^(\d{1,5})([KMG])$/', $text, $m)) {
            throw new \RuntimeException("Invalid {$key}. Use a number with a unit, for example 256M, 1G.");
        }

        $mb = self::megabytes($m[1] . $m[2]);
        [$min, $max] = self::SIZE_LIMITS[$key];

        if ($mb < $min || $mb > $max) {
            throw new \RuntimeException("{$key} must be from {$min}M to {$max}M. Example: 256M.");
        }

        return $m[1] . $m[2];
    }

    private static function megabytes(string $size): int
    {
        $unit = substr($size, -1);
        $number = (int) substr($size, 0, -1);

        return match ($unit) {
            'G' => $number * 1024,
            'K' => (int) floor($number / 1024),
            default => $number,
        };
    }
}
