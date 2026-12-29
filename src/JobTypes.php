<?php

declare(strict_types=1);

namespace SiteAnvil;

/**
 * One place for job type names, job status names and dashboard labels.
 *
 * The type keys must match the jobs.type column and Registry::ALLOWED.
 * tests/unit-security.php checks that both lists stay in step.
 */
final class JobTypes
{
    public const PING = 'ping';
    public const CREATE_SITE = 'create_site';
    public const DELETE_SITE = 'delete_site';
    public const BACKUP_SITE = 'backup_site';
    public const RESTORE_SITE = 'restore_site';
    public const PLUGIN_MANAGE = 'plugin_manage';
    public const THEME_MANAGE = 'theme_manage';
    public const SCAN_SITE = 'scan_site';
    public const SITE_STATE = 'site_state';
    public const SITE_PHP = 'site_php';
    public const MEASURE_SITE = 'measure_site';
    public const SET_PASSWORD = 'set_password';
    public const CORE_MANAGE = 'core_manage';
    public const SSL_MANAGE = 'ssl_manage';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    /** @var list<string> */
    public const ACTIVE = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    /** @var array<string, string> */
    private const LABELS = [
        self::PING => 'Ping',
        self::CREATE_SITE => 'Site created',
        self::DELETE_SITE => 'Site deleted',
        self::SITE_STATE => 'Site state changed',
        self::SITE_PHP => 'PHP settings saved',
        self::BACKUP_SITE => 'Backup finished',
        self::RESTORE_SITE => 'Site restored',
        self::MEASURE_SITE => 'Size measured',
        self::SSL_MANAGE => 'SSL certificate changed',
        self::CORE_MANAGE => 'WordPress core update',
        self::SCAN_SITE => 'Version scan',
        self::PLUGIN_MANAGE => 'Plugin action',
        self::THEME_MANAGE => 'Theme action',
        self::SET_PASSWORD => 'Control plane password change',
    ];

    /** Short label for the dashboard, with a fallback for plugin-added types. */
    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    public static function isActive(string $status): bool
    {
        return in_array($status, self::ACTIVE, true);
    }

    public static function isFinished(string $status): bool
    {
        return $status === self::STATUS_OK || $status === self::STATUS_ERROR;
    }

    /** SQL list for the queued and running statuses. */
    public static function activeSql(): string
    {
        return "('" . implode("','", self::ACTIVE) . "')";
    }
}
