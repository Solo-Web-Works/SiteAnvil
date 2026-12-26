<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins;

use PDO;
use SiteAnvil\Config;
use SiteAnvil\Ops\Operation;
use SiteAnvil\Support\Logger;

/**
 * A control plane plugin. Drop a folder with a plugin.json and a class in plugins/ to add one.
 */
interface PluginInterface
{
    /**
     * Worker operations this plugin adds to the allowlist.
     *
     * @return array<string, class-string<Operation>>
     */
    public function operations(): array;

    /**
     * The panel shown on a site page, or null when the plugin has no panel.
     *
     * @param array<string, mixed> $site
     * @return array{title: string, template: string, data: array<string, mixed>}|null
     */
    public function sitePanel(array $site, PDO $pdo): ?array;

    /**
     * Handle a web action for one site: /sites/<slug>/plugin/<id>/<action>.
     * Return the job to queue, its payload and the verb for the flash text.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $post
     * @return array{job: string, payload: array<string, mixed>, verb: string}
     */
    public function siteAction(string $action, array $site, array $post, PDO $pdo): array;

    /**
     * Extra data for the Apache vhost of a site. For example cert and key for HTTPS.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    public function vhostData(array $site, PDO $pdo): array;

    /**
     * Remove the data of a site that is being deleted.
     *
     * @param array<string, mixed> $site
     */
    public function siteDeleted(Config $config, PDO $pdo, array $site, Logger $log): void;

    /**
     * The plugin page at /plugins/<id>, or null when the plugin has none.
     *
     * @param list<array<string, mixed>> $sites
     * @return array{title: string, template: string, data: array<string, mixed>}|null
     */
    public function webPage(array $sites, PDO $pdo): ?array;

    /**
     * Run the plugin command from the CLI. Return an exit code.
     *
     * @param list<string> $args
     */
    public function cli(array $args, Config $config): int;

    /**
     * Extra doctor rows, each [name, status (ok|warn|fail), detail].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function doctorChecks(Config $config): array;
}
