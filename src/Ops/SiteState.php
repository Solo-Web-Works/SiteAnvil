<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Rules;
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
        $config = Config::load();
        $slug = Rules::slug($payload['slug'] ?? null);
        $action = Rules::siteAction($payload['action'] ?? null);

        $pdo = Db::connect($config);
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

        $path = (string) $instance['path'];

        if ($status === 'running' && is_file($apache->file($slug))) {
            $log->info("Site {$slug} is already running");
        } else {
            if (!is_dir($path)) {
                throw new \RuntimeException("Site directory {$path} is missing.");
            }

            $log->info("Starting site {$slug}");

            if (is_file($apache->file($slug))) {
                $apache->enable($slug, $log);
            } else {
                // The vhost file was removed. Write it again from the template.
                $apache->install($slug, (string) $instance['domain'], $path, (string) $instance['php_version'], $log);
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
}
