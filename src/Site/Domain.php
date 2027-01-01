<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;

/**
 * Picks the domain suffix for a new site.
 *
 * With mDNS on (the default), new sites use mdns.suffix (local) so other
 * machines on the network resolve them without a hosts file. With mDNS off,
 * new sites use sites.domain_suffix (test) and the hosts file model.
 */
final class Domain
{
    public static function suffix(Config $config): string
    {
        $mdns = (bool) $config->get('mdns.enabled', true);
        $key = $mdns ? 'mdns.suffix' : 'sites.domain_suffix';
        $fallback = $mdns ? 'local' : 'test';
        $suffix = strtolower((string) $config->get($key, $fallback));

        if ($suffix === '' || Rules::domain('site.' . $suffix) !== 'site.' . $suffix) {
            throw new \RuntimeException("Invalid {$key} in the config.");
        }

        if ($mdns && $suffix !== 'local' && !str_ends_with($suffix, '.local')) {
            throw new \RuntimeException('mdns.suffix must be local or end with .local.');
        }

        return $suffix;
    }

    public static function for(Config $config, string $slug): string
    {
        return Rules::domain($slug . '.' . self::suffix($config));
    }
}
