<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

use SiteAnvil\Config;

/**
 * One retention rule for site backups and state backups.
 *
 * Both pruners compare the same Unix-time cutoff. A database row uses the
 * timestamp from its created_at column; a state backup file uses filemtime().
 */
final class Retention
{
    public const DEFAULT_DAYS = 7;

    public static function days(Config $config): int
    {
        $days = (int) $config->get('backups.retention_days', self::DEFAULT_DAYS);

        return $days > 0 ? $days : self::DEFAULT_DAYS;
    }

    public static function cutoff(Config $config): int
    {
        return time() - self::days($config) * 86400;
    }
}
