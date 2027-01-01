<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

/**
 * Input checks for site names and the values built from them.
 * Every check throws a RuntimeException with a message fit for the log or the CLI.
 */
final class Rules
{
    /** Names that would clash with the control plane or a mail host. */
    private const RESERVED = ['siteanvil', 'www', 'mail', 'smtp', 'admin', 'localhost', 'test', 'dev'];

    public static function slug(mixed $value): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 32) {
            throw new \RuntimeException('Missing site name. Use a name like "blog".');
        }

        $slug = strtolower(trim($value));

        if (!preg_match('/^[a-z][a-z0-9-]{0,30}[a-z0-9]$/', $slug)) {
            throw new \RuntimeException(
                "Invalid site name '{$value}'. Use 2 to 32 characters: a-z, 0-9 and '-', starting with a letter and not ending with '-'."
            );
        }

        if (str_contains($slug, '--')) {
            throw new \RuntimeException("Invalid site name '{$value}'. Do not use '--'.");
        }

        if (in_array($slug, self::RESERVED, true)) {
            throw new \RuntimeException("The name '{$slug}' is reserved. Choose another name.");
        }

        return $slug;
    }

    public static function dbName(string $slug): string
    {
        return substr('wp_' . str_replace('-', '_', $slug), 0, 64);
    }

    public static function phpVersion(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 5 || !preg_match('/^\d{1,2}\.\d{1,2}$/', $value)) {
            throw new \RuntimeException('Invalid PHP version. Use a value like 8.5.');
        }

        return $value;
    }

    /** Site domain: lower-case DNS labels with at least one dot. */
    public static function domain(mixed $value): string
    {
        $domain = is_string($value) ? strtolower(trim($value)) : '';

        if ($domain === '' || strlen($domain) > 128
            || preg_match('/^(?=.{4,128}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $domain) !== 1) {
            throw new \RuntimeException("Invalid domain '{$domain}'.");
        }

        return $domain;
    }

    /**
     * A value that goes straight into a root-written Apache or PHP-FPM template.
     * Reject control characters, whitespace, quotes, backslashes and comment markers.
     */
    public static function templateValue(string $label, mixed $value, int $max = 255): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > $max
            || preg_match('/[\x00-\x1f\x7f"\'\\\\#\s]/', $value) === 1) {
            throw new \RuntimeException("Invalid {$label}.");
        }

        return $value;
    }

    public static function adminUser(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9._-]{1,60}$/', $value)) {
            throw new \RuntimeException('Invalid admin user. Use letters, digits, dot, dash or underscore.');
        }

        return $value;
    }

    public static function email(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 190 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('Invalid admin email address.');
        }

        return $value;
    }

    /** Site start or stop action. */
    public static function siteAction(mixed $value): string
    {
        $action = is_string($value) ? strtolower(trim($value)) : '';

        if ($action !== 'start' && $action !== 'stop') {
            throw new \RuntimeException("Unknown site action. Use 'start' or 'stop'.");
        }

        return $action;
    }

    /** Control plane login name. */
    public static function username(mixed $value): string
    {
        $name = is_string($value) ? strtolower(trim($value)) : '';

        if (!preg_match('/^[a-z][a-z0-9._-]{2,31}$/', $name)) {
            throw new \RuntimeException(
                'Invalid user name. Use 3 to 32 characters: a-z, 0-9, dot, dash or underscore, starting with a letter.'
            );
        }

        return $name;
    }

    /** Control plane password: at least 12 characters. */
    public static function password(mixed $value): string
    {
        if (!is_string($value) || strlen($value) < 12) {
            throw new \RuntimeException('Use a password with at least 12 characters.');
        }

        if (strlen($value) > 200) {
            throw new \RuntimeException('Use a password with at most 200 characters.');
        }

        return $value;
    }

    /**
     * Plugin slugs are free text from wordpress.org, but they must not look like a CLI flag.
     *
     * @return list<string>
     */
    public static function plugins(mixed $value): array
    {
        return self::items('plugin', $value);
    }

    /** Bulk item kind: plugin or theme. */
    public static function kind(mixed $value): string
    {
        $kind = is_string($value) ? strtolower(trim($value)) : '';

        if ($kind !== 'plugin' && $kind !== 'theme') {
            throw new \RuntimeException("Unknown item kind. Use 'plugin' or 'theme'.");
        }

        return $kind;
    }

    public const PLUGIN_ACTIONS = ['install', 'activate', 'deactivate', 'update', 'remove'];
    public const THEME_ACTIONS = ['install', 'activate', 'remove'];

    /** WP-CLI verb for a bulk action. Removal uses the WP-CLI delete command. */
    public static function wpAction(string $action): string
    {
        return $action === 'remove' ? 'delete' : $action;
    }

    /** Bulk run kind: plugin, theme or site (start/stop). */
    public static function bulkKind(mixed $value): string
    {
        $kind = is_string($value) ? strtolower(trim($value)) : '';

        if (!in_array($kind, ['plugin', 'theme', 'site'], true)) {
            throw new \RuntimeException("Unknown bulk kind. Use 'plugin', 'theme' or 'site'.");
        }

        return $kind;
    }

    /** Allowed actions for a plugin, theme or site bulk run. */
    public static function action(string $kind, mixed $value): string
    {
        $allowed = match ($kind) {
            'theme' => self::THEME_ACTIONS,
            'site' => ['start', 'stop'],
            default => self::PLUGIN_ACTIONS,
        };
        $action = is_string($value) ? strtolower(trim($value)) : '';

        if (!in_array($action, $allowed, true)) {
            throw new \RuntimeException(
                ucfirst($kind) . " action must be one of: " . implode(', ', $allowed) . '.'
            );
        }

        return $action;
    }

    /**
     * Plugin or theme slugs from wordpress.org. They must not look like a CLI flag.
     *
     * @return list<string>
     */
    public static function items(string $kind, mixed $value): array
    {
        $label = $kind === 'theme' ? 'theme' : 'plugin';
        $example = $kind === 'theme' ? 'twentytwentyfour' : 'classic-editor';

        if ($value === null || $value === []) {
            return [];
        }

        $list = is_array($value) ? $value : [$value];
        $out = [];

        foreach ($list as $item) {
            if (!is_string($item) || !preg_match('/^[a-z0-9][a-z0-9-_.]{0,99}$/i', trim($item))) {
                throw new \RuntimeException(
                    'Invalid ' . $label . ' name. Use a wordpress.org ' . $label . ' slug like "' . $example . '".'
                );
            }
            $out[] = strtolower(trim($item));
        }

        $out = array_values(array_unique($out));

        if (count($out) > 20) {
            throw new \RuntimeException('Use at most 20 ' . $label . 's at once.');
        }

        return $out;
    }
}
