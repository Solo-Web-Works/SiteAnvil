<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Ssl;

use PDO;
use SiteAnvil\Cli\JobWaiter;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\JobQueue;
use SiteAnvil\JobTypes;
use SiteAnvil\Plugins\BasePlugin;
use SiteAnvil\Plugins\PluginCli;
use SiteAnvil\Plugins\SitePlugins;
use SiteAnvil\Plugins\Ssl\Ops\SslManage;
use SiteAnvil\Site\Rules;
use SiteAnvil\Support\Logger;

/**
 * SSL plugin: self-signed HTTPS per site.
 */
final class Ssl extends BasePlugin
{
    public const ACTIONS = ['enable', 'disable', 'renew'];

    public function operations(): array
    {
        return [JobTypes::SSL_MANAGE => SslManage::class];
    }

    public function sitePanel(array $site, PDO $pdo): ?array
    {
        $state = (new SitePlugins($pdo))->state((int) ($site['id'] ?? 0), 'ssl');

        return [
            'title' => 'SSL (HTTPS)',
            'template' => __DIR__ . '/views/site_panel.php',
            'data' => ['ssl' => $state],
        ];
    }

    public function siteAction(string $action, array $site, array $post, PDO $pdo): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \RuntimeException('Unknown SSL action. Use enable, disable or renew.');
        }

        Instances::assertIdle($site);

        $verb = match ($action) {
            'enable' => 'Enable HTTPS',
            'disable' => 'Disable HTTPS',
            default => 'Renew certificate',
        };

        return [
            'job' => JobTypes::SSL_MANAGE,
            'payload' => ['slug' => (string) $site['slug'], 'action' => $action],
            'verb' => $verb,
        ];
    }

    public function vhostData(array $site, PDO $pdo): array
    {
        $state = (new SitePlugins($pdo))->state((int) ($site['id'] ?? 0), 'ssl');

        if (!$state['enabled']) {
            return [];
        }

        $cert = (string) ($state['data']['cert'] ?? '');
        $key = (string) ($state['data']['key'] ?? '');

        if ($cert === '' || $key === '' || !is_file($cert) || !is_file($key)) {
            return [];
        }

        return ['cert' => $cert, 'key' => $key];
    }

    public function siteDeleted(Config $config, PDO $pdo, array $site, Logger $log): void
    {
        (new SitePlugins($pdo))->deleteForInstance((int) ($site['id'] ?? 0));
        CertStore::remove($config, (string) ($site['slug'] ?? ''), $log);
    }

    public function webPage(array $sites, PDO $pdo): ?array
    {
        $plugins = new SitePlugins($pdo);
        $rows = [];

        foreach ($sites as $site) {
            $state = $plugins->state((int) $site['id'], 'ssl');

            $rows[] = [
                'slug' => (string) $site['slug'],
                'domain' => (string) $site['domain'],
                'status' => (string) $site['status'],
                'enabled' => $state['enabled'],
                'expires_at' => (string) ($state['data']['expires_at'] ?? ''),
            ];
        }

        return [
            'title' => 'SSL',
            'template' => __DIR__ . '/views/page.php',
            'data' => ['rows' => $rows],
        ];
    }

    public function cli(array $args, Config $config): int
    {
        try {
            $parsed = PluginCli::parse($args, self::ACTIONS, 'SSL', 'ssl enable blog');
        } catch (\InvalidArgumentException $e) {
            return PluginCli::error($e->getMessage());
        }

        $action = $parsed['action'];
        $slug = $parsed['slug'];
        $noWait = $parsed['no_wait'];

        try {
            if ($slug !== '') {
                $slug = Rules::slug($slug);
            }
        } catch (\RuntimeException $e) {
            return PluginCli::error($e->getMessage());
        }

        try {
            $pdo = Db::connect($config);
            $instances = new Instances($pdo);
            $plugins = new SitePlugins($pdo);

            if ($action === '') {
                if ($slug !== '') {
                    $site = $instances->find($slug);

                    if ($site === null) {
                        return PluginCli::error("no such site '{$slug}'.", 1);
                    }

                    $this->printSite($site, $plugins->state((int) $site['id'], 'ssl'));

                    return 0;
                }

                $sites = $instances->all();

                if ($sites === []) {
                    echo 'No sites.' . PHP_EOL;

                    return 0;
                }

                $this->printList($sites, $plugins);

                return 0;
            }

            $site = $instances->find($slug);

            if ($site === null) {
                return PluginCli::error("no such site '{$slug}'.", 1);
            }

            Instances::assertIdle($site);

            $queue = new JobQueue($pdo);
            $jobId = $queue->enqueue(JobTypes::SSL_MANAGE, ['slug' => $slug, 'action' => $action], (int) $site['id']);
            echo "Queued job {$jobId} (ssl_manage) for '{$slug}'." . PHP_EOL;

            if ($noWait) {
                echo "Follow it with: siteanvil job:show {$jobId}" . PHP_EOL;

                return 0;
            }

            $code = JobWaiter::wait($queue, $jobId, 300);

            if ($code === 0) {
                $this->printSite($site, (new SitePlugins($pdo))->state((int) $site['id'], 'ssl'));
            }

            return $code;
        } catch (\Throwable $e) {
            return PluginCli::error($e->getMessage(), 1);
        }
    }

    public function doctorChecks(Config $config): array
    {
        $rows = [];
        $openssl = (string) $config->get('ssl.openssl', '/usr/bin/openssl');
        $rows[] = [
            'openssl',
            is_executable($openssl) ? 'ok' : 'fail',
            is_executable($openssl) ? $openssl : "not found: {$openssl} (sudo apt install openssl)",
        ];

        $mods = rtrim((string) $config->get('paths.apache_mods', '/etc/apache2/mods-enabled'), '/');
        $modOk = is_file($mods . '/ssl.load');
        $rows[] = [
            'apache ssl module',
            $modOk ? 'ok' : 'fail',
            $modOk ? 'mod_ssl is enabled' : 'not enabled; run: sudo a2enmod ssl && sudo systemctl restart apache2',
        ];

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $sites
     */
    private function printList(array $sites, SitePlugins $plugins): void
    {
        printf("%-16s %-24s %-4s %s\n", 'SLUG', 'DOMAIN', 'SSL', 'EXPIRES');

        foreach ($sites as $site) {
            $state = $plugins->state((int) $site['id'], 'ssl');
            $expires = (string) ($state['data']['expires_at'] ?? '');
            printf(
                "%-16s %-24s %-4s %s\n",
                (string) $site['slug'],
                (string) $site['domain'],
                $state['enabled'] ? 'on' : 'off',
                $state['enabled'] && $expires !== '' ? $expires : '-'
            );
        }
    }

    /** @param array<string, mixed> $site @param array{enabled: bool, data: array<string, mixed>} $state */
    private function printSite(array $site, array $state): void
    {
        $data = $state['data'];

        printf("Site:        %s\n", (string) $site['slug']);
        printf("Domain:      %s\n", (string) $site['domain']);
        printf("HTTPS:       %s\n", $state['enabled'] ? 'on' : 'off');

        if ($state['enabled']) {
            printf("Certificate: %s\n", (string) ($data['cert'] ?? ''));
            printf("Key:         %s\n", (string) ($data['key'] ?? ''));
            printf("Issued:      %s\n", (string) ($data['issued_at'] ?? ''));
            printf("Expires:     %s\n", (string) ($data['expires_at'] ?? ''));
        }
    }

}
