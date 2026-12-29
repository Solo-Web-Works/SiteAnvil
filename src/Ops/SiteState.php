<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use PDO;
use SiteAnvil\Bulk;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\PhpSettings;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Size;
use SiteAnvil\Support\Logger;

/**
 * Stops a site by disabling its vhost, or starts it again by enabling the vhost.
 * The site files and the database stay in place.
 */
final class SiteState implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $slug = Rules::slug($payload['slug'] ?? null);
        $runId = isset($payload['run_id']) && is_numeric($payload['run_id']) ? (int) $payload['run_id'] : 0;
        $config = Config::load();
        $pdo = Db::connect($config);

        try {
            $result = $this->apply($config, $pdo, $slug, $payload, $log);
        } catch (\Throwable $e) {
            if ($runId > 0) {
                try {
                    (new Bulk($pdo))->setOutcome($runId, $slug, $slug, 'error', self::shorten($e->getMessage()));
                } catch (\Throwable $ignored) {
                    // The job error still shows on the bulk run page.
                }
            }

            throw $e;
        }

        if ($runId > 0) {
            (new Bulk($pdo))->setOutcome($runId, $slug, $slug, 'ok', null);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function apply(Config $config, PDO $pdo, string $slug, array $payload, Logger $log): array
    {
        $action = Rules::siteAction($payload['action'] ?? null);

        $instances = new Instances($pdo);
        $instance = $instances->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $id = (int) $instance['id'];
        $status = (string) $instance['status'];

        if ($status !== 'running' && $status !== 'stopped') {
            throw new \RuntimeException(
                "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end."
            );
        }

        $apache = new Apache($config);

        if ($action === 'stop') {
            if ($status === 'stopped') {
                $log->info("Site {$slug} is already stopped");

                return ['slug' => $slug, 'action' => 'stop', 'status' => 'stopped'];
            }

            $log->info("Stopping site {$slug}: disable the vhost");
            $apache->disable($slug, $log);
            $instances->setStatus($id, 'stopped');
            $log->info("Site {$slug} is stopped. The files and the database are still there.");

            return ['slug' => $slug, 'action' => 'stop', 'status' => 'stopped'];
        }

        $path = SitePath::resolve($config, $instance, false);

        if ($status === 'running' && is_file($apache->file($slug))) {
            $log->info("Site {$slug} is already running");
        } else {
            if (!is_dir($path)) {
                throw new \RuntimeException("Site directory {$path} is missing.");
            }

            $log->info("Starting site {$slug}");

            // Make sure the site has its PHP-FPM pool. A site made before the pool change gets one here.
            (new Fpm($config))->install(
                $slug,
                (string) $instance['php_version'],
                $path,
                $log,
                PhpSettings::fromRow($instance)
            );

            if (is_file($apache->file($slug))) {
                $apache->enable($slug, $log);
            } else {
                // The vhost file was removed. Write it again from the template,
                // with the SSL vhost when a plugin has HTTPS on for this site.
                $apache->install(
                    $slug,
                    (string) $instance['domain'],
                    $path,
                    (string) $instance['php_version'],
                    $log,
                    PluginManager::siteVhost($instance, $pdo, $log)
                );
            }

            $instances->setStatus($id, 'running');
        }

        try {
            Size::refresh($instances, $instance, $log, true);
        } catch (\Throwable $e) {
            $log->warn('Could not measure the site size: ' . $e->getMessage());
        }

        $log->info("Site {$slug} is running at http://" . (string) $instance['domain']);

        return ['slug' => $slug, 'action' => 'start', 'status' => 'running'];
    }

    private static function shorten(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);

        return strlen($message) > 400 ? substr($message, 0, 400) . '...' : $message;
    }
}
