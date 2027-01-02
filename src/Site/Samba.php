<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;

/**
 * Builds the Samba path and link of a site folder.
 *
 * The host name and share name come from samba.host and samba.share, so a
 * server can show the path clients really use.
 */
final class Samba
{
    public static function host(Config $config): string
    {
        $host = strtolower(trim((string) $config->get('samba.host', 'siteanvil.local')));

        if ($host === '') {
            $host = 'siteanvil.local';
        }

        if (strlen($host) > 253) {
            throw new \RuntimeException('Invalid samba.host in the config.');
        }

        foreach (explode('.', $host) as $label) {
            if ($label === '' || strlen($label) > 63
                || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
                throw new \RuntimeException('Invalid samba.host in the config. Use a host name or IPv4 address.');
            }
        }

        return $host;
    }

    public static function share(Config $config): string
    {
        $share = trim((string) $config->get('samba.share', 'web'));

        if ($share === '' || strlen($share) > 64
            || $share === '.' || $share === '..'
            || preg_match('/[\/\\\\\x00-\x1f\x7f]/', $share) === 1) {
            throw new \RuntimeException('Invalid samba.share in the config. Use one share name.');
        }

        return $share;
    }

    public static function unc(Config $config, string $slug): string
    {
        return '\\\\' . self::host($config) . '\\' . self::share($config) . '\\' . Rules::slug($slug);
    }

    public static function uri(Config $config, string $slug): string
    {
        return 'smb://' . self::host($config) . '/' . rawurlencode(self::share($config)) . '/' . rawurlencode(Rules::slug($slug));
    }
}
