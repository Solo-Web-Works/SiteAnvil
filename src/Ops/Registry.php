<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\JobTypes;
use SiteAnvil\Plugins\PluginManager;

/**
 * The allowlist. Only these operations can be queued for the root worker.
 * Plugins add their own operations to this list.
 */
final class Registry
{
    /** @var array<string, class-string<Operation>> */
    public const ALLOWED = [
        JobTypes::PING => Ping::class,
        JobTypes::CREATE_SITE => CreateSite::class,
        JobTypes::DELETE_SITE => DeleteSite::class,
        JobTypes::BACKUP_SITE => BackupSite::class,
        JobTypes::RESTORE_SITE => RestoreSite::class,
        JobTypes::PLUGIN_MANAGE => ManagePlugin::class,
        JobTypes::THEME_MANAGE => ManageTheme::class,
        JobTypes::SCAN_SITE => ScanSite::class,
        JobTypes::SITE_STATE => SiteState::class,
        JobTypes::SITE_PHP => SitePhp::class,
        JobTypes::MEASURE_SITE => MeasureSite::class,
        JobTypes::SET_PASSWORD => SetPassword::class,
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

    /**
     * Make the operation for a job type after the shared payload shape check.
     *
     * @param array<string, mixed> $payload
     */
    public static function make(string $name, array $payload = []): Operation
    {
        $allowed = self::all();

        if (!isset($allowed[$name])) {
            throw new \RuntimeException(
                "Unknown operation '{$name}'. Allowed: " . implode(', ', self::names())
            );
        }

        Payload::guard($name, $payload);
        $class = $allowed[$name];

        return new $class();
    }
}
