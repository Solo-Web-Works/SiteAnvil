<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins;

use PDO;
use SiteAnvil\Config;
use SiteAnvil\Support\Logger;

/**
 * Default plugin methods. A plugin overrides only what it needs.
 */
abstract class BasePlugin implements PluginInterface
{
    public function operations(): array
    {
        return [];
    }

    public function sitePanel(array $site, PDO $pdo): ?array
    {
        return null;
    }

    public function siteAction(string $action, array $site, array $post, PDO $pdo): array
    {
        throw new \RuntimeException('This plugin has no web actions.');
    }

    public function vhostData(array $site, PDO $pdo): array
    {
        return [];
    }

    public function siteDeleted(Config $config, PDO $pdo, array $site, Logger $log): void
    {
        // Most plugins keep no per-site files.
    }

    public function webPage(array $sites, PDO $pdo): ?array
    {
        return null;
    }

    public function cli(array $args, Config $config): int
    {
        fwrite(STDERR, 'siteanvil: this plugin has no command.' . PHP_EOL);

        return 2;
    }

    public function doctorChecks(Config $config): array
    {
        return [];
    }
}
