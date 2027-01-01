<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;

/**
 * One unprivileged Linux user per site. WP-CLI and PHP-FPM for a site run as this user,
 * never as root and never as the control-plane web user.
 *
 * When the process is not root (development and tests), the configured owner is used.
 */
final class SiteUser
{
    public static function enabled(): bool
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return false;
        }

        if (self::setpriv() === null) {
            return false;
        }

        foreach (['useradd', 'id', 'userdel'] as $tool) {
            if (self::binary($tool) === null) {
                return false;
            }
        }

        return true;
    }

    /** Stable Linux user name for a site slug. Always fits the 32-character limit. */
    public static function name(string $slug): string
    {
        $slug = Rules::slug($slug);
        $suffix = substr(hash('sha256', $slug), 0, 8);
        $head = substr($slug, 0, 19);

        return 'sa-' . $head . '-' . $suffix;
    }

    /** Create the site user and group when this process is root. Returns the user name. */
    public static function ensure(Config $config, string $slug, ?Logger $log = null): string
    {
        if (!self::enabled()) {
            return (string) $config->get('owner.user', 'www-data');
        }

        $name = self::name($slug);
        $id = Process::run([(string) self::binary('id'), '-u', $name], null, [], 30);

        if ($id->ok()) {
            return $name;
        }

        $add = Process::run(
            [
                (string) self::binary('useradd'),
                '--system',
                '--user-group',
                '--home-dir', '/nonexistent',
                '--shell', '/usr/sbin/nologin',
                $name,
            ],
            null,
            [],
            60
        );

        if (!$add->ok()) {
            $check = Process::run([(string) self::binary('id'), '-u', $name], null, [], 30);

            if (!$check->ok()) {
                throw new \RuntimeException(
                    "Cannot create site user {$name}: " . Redact::text($add->output())
                );
            }
        }

        $log?->info("Created site user {$name}");

        return $name;
    }

    public static function remove(string $slug, ?Logger $log = null): void
    {
        if (!self::enabled()) {
            return;
        }

        $name = self::name($slug);
        $result = Process::run([(string) self::binary('userdel'), $name], null, [], 60);

        if ($result->ok()) {
            $log?->info("Removed site user {$name}");

            return;
        }

        $log?->warn('Could not remove site user ' . $name . ': ' . Redact::text($result->output()));
    }

    /** Prefix that makes a command run as the site user, with no extra groups. */
    public static function prefix(string $user): array
    {
        $setpriv = self::setpriv();

        if ($setpriv === null) {
            throw new \RuntimeException('setpriv is required to run site commands as an unprivileged user.');
        }

        if (function_exists('posix_getpwnam')) {
            $info = posix_getpwnam($user);

            if (is_array($info) && isset($info['uid'], $info['gid'])) {
                return [
                    $setpriv,
                    '--reuid=' . (string) $info['uid'],
                    '--regid=' . (string) $info['gid'],
                    '--clear-groups',
                    '--',
                ];
            }
        }

        return [$setpriv, '--reuid=' . $user, '--regid=' . $user, '--init-groups', '--'];
    }

    public static function group(): string
    {
        return 'www-data';
    }

    private static function setpriv(): ?string
    {
        foreach (['/usr/bin/setpriv', '/bin/setpriv'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    private static function binary(string $name): ?string
    {
        foreach (['/usr/bin/', '/bin/', '/usr/sbin/', '/sbin/'] as $dir) {
            if (is_executable($dir . $name)) {
                return $dir . $name;
            }
        }

        return null;
    }
}
