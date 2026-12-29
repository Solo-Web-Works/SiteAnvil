<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Inventory;
use SiteAnvil\Repo;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Size;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;

/**
 * Reads the plugins and themes of one site and stores them with the current
 * wordpress.org version. A failed wordpress.org lookup does not fail the scan:
 * the installed list is still saved, with an empty latest version.
 */
final class ScanSite implements Operation
{
    private const TIMEOUT = 300;

    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $slug = Rules::slug($payload['slug'] ?? null);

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

        $log->info("Version scan on {$slug}");

        $repo = new Repo($pdo);
        $items = [];
        $lookups = 0;
        $budgetWarned = false;

        foreach (['plugin', 'theme'] as $kind) {
            $raw = Wp::output(
                $config,
                $log,
                $path,
                [$kind, 'list', '--fields=name,title,status,version', '--format=json', '--skip-update-check', '--skip-plugins', '--skip-themes'],
                self::TIMEOUT
            );

            $decoded = json_decode(trim($raw), true);

            if (!is_array($decoded)) {
                throw new \RuntimeException("wp {$kind} list did not return JSON.");
            }

            foreach ($decoded as $row) {
                if (!is_array($row) || !isset($row['name']) || !is_string($row['name']) || trim($row['name']) === '') {
                    continue;
                }

                $name = strtolower(trim($row['name']));
                $installed = isset($row['version']) && is_string($row['version']) ? $row['version'] : '';
                $latest = null;

                try {
                    $latest = $repo->latest($kind, $name, $lookups);

                    if (!$budgetWarned && $lookups >= Repo::MAX_LOOKUPS_PER_SCAN) {
                        $budgetWarned = true;
                        $log->warn('wordpress.org lookup limit reached; later items keep their cached version.');
                    }
                } catch (\Throwable $e) {
                    $log->warn("wordpress.org lookup failed for {$kind} {$name}: " . $e->getMessage());
                }

                $items[] = [
                    'kind' => $kind,
                    'name' => $name,
                    'title' => isset($row['title']) && is_string($row['title']) ? $row['title'] : '',
                    'status' => isset($row['status']) && is_string($row['status']) ? $row['status'] : '',
                    'version' => $installed,
                    'latest' => $latest,
                    'update' => Inventory::state($installed, $latest) === 'update',
                ];
            }
        }

        (new Inventory($pdo))->replace((int) $instance['id'], $slug, $items);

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

        $log->info('Stored ' . count($items) . " item(s) for {$slug}");

        return [
            'slug' => $slug,
            'items' => count($items),
        ];
    }
}
