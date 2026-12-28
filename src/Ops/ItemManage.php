<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Bulk;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Size;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;

/**
 * Runs one plugin or theme action for one site, item by item.
 *
 * Each item gets its own wp-cli call and its own result row. One failed item
 * does not stop the other items. The job fails at the end if any item failed.
 */
abstract class ItemManage implements Operation
{
    private const TIMEOUT = 900;

    /** 'plugin' or 'theme' */
    abstract protected function kind(): string;

    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $kind = $this->kind();
        $slug = Rules::slug($payload['slug'] ?? null);
        $action = Rules::action($kind, $payload['action'] ?? null);
        $wpAction = Rules::wpAction($action);
        $items = Rules::items($kind, $payload['items'] ?? []);
        $runId = isset($payload['run_id']) && is_numeric($payload['run_id']) ? (int) $payload['run_id'] : 0;

        if ($items === []) {
            throw new \RuntimeException("No {$kind} names in the job.");
        }

        $pdo = Db::connect($config);
        $instance = (new Instances($pdo))->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        if ((string) $instance['status'] !== 'running') {
            throw new \RuntimeException(
                "Site '{$slug}' is not running (status: " . (string) $instance['status'] . ').'
            );
        }

        $path = SitePath::resolve($config, $instance);

        $log->info(ucfirst($kind) . " run #{$runId} on {$slug}: {$action} " . implode(', ', $items));

        $bulk = new Bulk($pdo);
        $ok = [];
        $failed = [];

        foreach ($items as $item) {
            try {
                Wp::run($config, $log, $path, [$kind, $wpAction, $item, '--quiet'], self::TIMEOUT);

                // WP-CLI checks plugin checksums against wordpress.org. It has no
                // verify-checksums command for themes, so only plugins are checked here.
                if ($kind === 'plugin' && ($action === 'install' || $action === 'update')) {
                    Wp::run($config, $log, $path, ['plugin', 'verify-checksums', $item], self::TIMEOUT);
                }

                $ok[] = $item;
                $bulk->setOutcome($runId, $slug, $item, 'ok', null);
                $log->info("{$kind} {$item}: {$action} ok");
            } catch (\Throwable $e) {
                $message = self::shorten($e->getMessage());
                $failed[$item] = $message;
                $bulk->setOutcome($runId, $slug, $item, 'error', $message);
                $log->error("{$kind} {$item}: {$action} failed: {$message}");
            }
        }

        // Keep the site files readable for the web server group and closed to other users.
        try {
            Wp::chown($config, $log, $path);
        } catch (\Throwable $e) {
            $log->warn('Could not give the site files to the web user: ' . $e->getMessage());
        }

        try {
            Size::refresh(new Instances($pdo), $instance, $log, true);
        } catch (\Throwable $e) {
            $log->warn('Could not measure the site size: ' . $e->getMessage());
        }

        if ($failed !== []) {
            $parts = [];
            foreach ($failed as $item => $message) {
                $parts[] = $item . ' (' . $message . ')';
            }

            throw new \RuntimeException(
                count($failed) . ' of ' . count($items) . " {$kind}(s) failed on {$slug}: " . implode('; ', $parts)
            );
        }

        return [
            'slug' => $slug,
            'kind' => $kind,
            'action' => $action,
            'ok' => $ok,
            'failed' => [],
            'run_id' => $runId,
        ];
    }

    private static function shorten(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);

        return strlen($message) > 400 ? substr($message, 0, 400) . '...' : $message;
    }
}
