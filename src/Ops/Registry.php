<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

/**
 * The allowlist. Only these operations can be queued and only these can run through siteanvil-apply.
 */
final class Registry
{
    /** @var array<string, class-string<Operation>> */
    public const ALLOWED = [
        'ping' => Ping::class,
        'create_site' => CreateSite::class,
        'delete_site' => DeleteSite::class,
        'backup_site' => BackupSite::class,
        'restore_site' => RestoreSite::class,
        'plugin_manage' => ManagePlugin::class,
        'theme_manage' => ManageTheme::class,
        'scan_site' => ScanSite::class,
        'site_state' => SiteState::class,
        'site_php' => SitePhp::class,
        'measure_site' => MeasureSite::class,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALLOWED);
    }

    public static function make(string $name): Operation
    {
        if (!isset(self::ALLOWED[$name])) {
            throw new \RuntimeException(
                "Unknown operation '{$name}'. Allowed: " . implode(', ', self::names())
            );
        }

        $class = self::ALLOWED[$name];

        return new $class();
    }
}
