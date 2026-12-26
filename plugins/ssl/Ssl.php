<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Ssl;

use PDO;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\JobQueue;
use SiteAnvil\Plugins\BasePlugin;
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
        return ['ssl_manage' => SslManage::class];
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

        $status = (string) ($site['status'] ?? '');

        if ($status !== 'running' && $status !== 'stopped') {
            throw new \RuntimeException(
                "Site '{$site['slug']}' is busy (status: {$status}). Wait for the current job to end."
            );
        }

        $verb = match ($action) {
            'enable' => 'Enable HTTPS',
            'disable' => 'Disable HTTPS',
            default => 'Renew certificate',
        };

        return [
            'job' => 'ssl_manage',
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
        $noWait = in_array('--no-wait', $args, true);
        $pos = [];

        foreach ($args as $arg) {
            if ($arg === '--no-wait') {
                continue;
            }

            if (str_starts_with($arg, '--')) {
                fwrite(STDERR, "siteanvil: unknown option '{$arg}'." . PHP_EOL);

                return 2;
            }

            $pos[] = $arg;
        }

        $action = '';
        $slug = '';

        if (count($pos) === 2) {
            $action = $pos[0];
            $slug = $pos[1];
        } elseif (count($pos) === 1) {
            if (in_array($pos[0], self::ACTIONS, true)) {
                $action = $pos[0];
            } else {
                $slug = $pos[0];
            }
        } elseif (count($pos) > 2) {
            fwrite(STDERR, 'siteanvil: too many arguments.' . PHP_EOL);

            return 2;
        }

        if ($action !== '' && !in_array($action, self::ACTIONS, true)) {
            fwrite(STDERR, "siteanvil: unknown SSL action '{$action}'. Use enable, disable or renew." . PHP_EOL);

            return 2;
        }

        if ($action !== '' && $slug === '') {
            fwrite(STDERR, 'siteanvil: give a site name. Example: siteanvil ssl enable blog' . PHP_EOL);

            return 2;
        }

        try {
            if ($slug !== '') {
                $slug = Rules::slug($slug);
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $pdo = Db::connect($config);
            $instances = new Instances($pdo);
            $plugins = new SitePlugins($pdo);

            if ($action === '') {
                if ($slug !== '') {
                    $site = $instances->find($slug);

                    if ($site === null) {
                        fwrite(STDERR, "siteanvil: no such site '{$slug}'." . PHP_EOL);

                        return 1;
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
                fwrite(STDERR, "siteanvil: no such site '{$slug}'." . PHP_EOL);

                return 1;
            }

            $status = (string) $site['status'];

            if ($status !== 'running' && $status !== 'stopped') {
                fwrite(STDERR, "siteanvil: Site '{$slug}' is busy (status: {$status}). Wait for the current job to end." . PHP_EOL);

                return 1;
            }

            $queue = new JobQueue($pdo);
            $jobId = $queue->enqueue('ssl_manage', ['slug' => $slug, 'action' => $action], (int) $site['id']);
            echo "Queued job {$jobId} (ssl_manage) for '{$slug}'." . PHP_EOL;

            if ($noWait) {
                echo "Follow it with: siteanvil job:show {$jobId}" . PHP_EOL;

                return 0;
            }

            $code = $this->wait($queue, $jobId, 300);

            if ($code === 0) {
                $this->printSite($site, (new SitePlugins($pdo))->state((int) $site['id'], 'ssl'));
            }

            return $code;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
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

    private function wait(JobQueue $queue, int $id, int $timeout): int
    {
        $deadline = time() + $timeout;
        $waiting = false;

        while (time() < $deadline) {
            $job = $queue->find($id);

            if ($job === null) {
                fwrite(STDERR, "siteanvil: job {$id} vanished." . PHP_EOL);

                return 1;
            }

            $status = (string) $job['status'];

            if ($status === 'ok' || $status === 'error') {
                if ($waiting) {
                    echo PHP_EOL;
                }

                echo "Job {$id}: {$status}" . PHP_EOL;

                if ($status === 'error') {
                    echo 'Error: ' . (string) ($job['error'] ?? 'unknown') . PHP_EOL;
                }

                $logPath = (string) ($job['log_path'] ?? '');

                if ($logPath !== '' && is_file($logPath)) {
                    $all = file($logPath, FILE_IGNORE_NEW_LINES) ?: [];
                    echo '--- ' . $logPath . ' ---' . PHP_EOL;
                    echo implode(PHP_EOL, array_slice($all, -($status === 'ok' ? 12 : 25))) . PHP_EOL;
                }

                return $status === 'ok' ? 0 : 1;
            }

            if (!$waiting) {
                echo 'Waiting for the worker';
                $waiting = true;
            }

            echo '.';
            sleep(1);
        }

        fwrite(STDERR, PHP_EOL . "Job {$id} is still running. Check: siteanvil job:show {$id}" . PHP_EOL);

        return 1;
    }
}
