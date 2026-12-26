<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Core;

use PDO;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\JobQueue;
use SiteAnvil\Plugins\BasePlugin;
use SiteAnvil\Plugins\Core\Ops\CoreManage;
use SiteAnvil\Plugins\SitePlugins;
use SiteAnvil\Site\Rules;

/**
 * Core update plugin: read and update the WordPress core of each site.
 */
final class Core extends BasePlugin
{
    public const ACTIONS = ['check', 'update'];

    public function operations(): array
    {
        return ['core_manage' => CoreManage::class];
    }

    public function sitePanel(array $site, PDO $pdo): ?array
    {
        $state = (new SitePlugins($pdo))->state((int) ($site['id'] ?? 0), 'core');

        return [
            'title' => 'WordPress core',
            'template' => __DIR__ . '/views/site_panel.php',
            'data' => ['core' => $state],
        ];
    }

    public function siteAction(string $action, array $site, array $post, PDO $pdo): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \RuntimeException('Unknown core action. Use check or update.');
        }

        $status = (string) ($site['status'] ?? '');

        if ($status !== 'running' && $status !== 'stopped') {
            throw new \RuntimeException(
                "Site '{$site['slug']}' is busy (status: {$status}). Wait for the current job to end."
            );
        }

        $verb = $action === 'update' ? 'Update WordPress core' : 'Check WordPress core';

        return [
            'job' => 'core_manage',
            'payload' => ['slug' => (string) $site['slug'], 'action' => $action],
            'verb' => $verb,
        ];
    }

    public function webPage(array $sites, PDO $pdo): ?array
    {
        $plugins = new SitePlugins($pdo);
        $rows = [];

        foreach ($sites as $site) {
            $state = $plugins->state((int) $site['id'], 'core');
            $data = $state['data'];

            $rows[] = [
                'slug' => (string) $site['slug'],
                'domain' => (string) $site['domain'],
                'status' => (string) $site['status'],
                'checked' => $data !== [],
                'version' => (string) ($data['version'] ?? ''),
                'latest' => (string) ($data['latest'] ?? ''),
                'update' => !empty($data['update']),
                'checked_at' => (string) ($data['checked_at'] ?? ''),
                'updated_at' => (string) ($data['updated_at'] ?? ''),
            ];
        }

        return [
            'title' => 'WordPress core',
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
            fwrite(STDERR, "siteanvil: unknown core action '{$action}'. Use check or update." . PHP_EOL);

            return 2;
        }

        if ($action !== '' && $slug === '') {
            fwrite(STDERR, 'siteanvil: give a site name. Example: siteanvil core check blog' . PHP_EOL);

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

                    $this->printSite($site, $plugins->state((int) $site['id'], 'core'));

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
            $jobId = $queue->enqueue('core_manage', ['slug' => $slug, 'action' => $action], (int) $site['id']);
            echo "Queued job {$jobId} (core_manage) for '{$slug}'." . PHP_EOL;

            if ($noWait) {
                echo "Follow it with: siteanvil job:show {$jobId}" . PHP_EOL;

                return 0;
            }

            $code = $this->wait($queue, $jobId, 600);

            if ($code === 0) {
                $this->printSite($site, (new SitePlugins($pdo))->state((int) $site['id'], 'core'));
            }

            return $code;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }
    }

    /**
     * @param list<array<string, mixed>> $sites
     */
    private function printList(array $sites, SitePlugins $plugins): void
    {
        printf("%-16s %-12s %-12s %-16s %s\n", 'SLUG', 'VERSION', 'LATEST', 'STATE', 'CHECKED');

        foreach ($sites as $site) {
            $data = $plugins->state((int) $site['id'], 'core')['data'];
            $checked = $data !== [];
            printf(
                "%-16s %-12s %-12s %-16s %s\n",
                (string) $site['slug'],
                (string) ($data['version'] ?? '-'),
                (string) ($data['latest'] ?? '-'),
                !$checked ? 'not checked' : (!empty($data['update']) ? 'update' : 'current'),
                $checked ? (string) ($data['checked_at'] ?? '-') : '-'
            );
        }
    }

    /** @param array<string, mixed> $site @param array{enabled: bool, data: array<string, mixed>} $state */
    private function printSite(array $site, array $state): void
    {
        $data = $state['data'];
        $checked = $data !== [];

        printf("Site:        %s\n", (string) $site['slug']);
        printf("Domain:      %s\n", (string) $site['domain']);
        printf("WordPress:   %s\n", $checked ? (string) ($data['version'] ?? '-') : 'not checked');
        printf("Latest:      %s\n", $checked ? (string) ($data['latest'] ?? '-') : '-');
        printf("State:       %s\n", !$checked ? 'not checked' : (!empty($data['update']) ? 'update available' : 'up to date'));

        if ($checked) {
            printf("Checked:     %s\n", (string) ($data['checked_at'] ?? '-'));

            if (!empty($data['updated_at'])) {
                printf("Last update: %s\n", (string) $data['updated_at']);
            }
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
