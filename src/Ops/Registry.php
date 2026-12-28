<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Plugins\PluginManager;

/**
 * The allowlist. Only these operations can be queued for the root worker.
 * Plugins add their own operations to this list.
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
        'set_password' => SetPassword::class,
    ];

    /** @return array<string, class-string<Operation>> */
    public static function all(): array
    {
        return self::ALLOWED + PluginManager::operations();
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    public static function make(string $name): Operation
    {
        $allowed = self::all();

        if (!isset($allowed[$name])) {
            throw new \RuntimeException(
                "Unknown operation '{$name}'. Allowed: " . implode(', ', self::names())
            );
        }

        $class = $allowed[$name];

        return new $class();
    }
}
