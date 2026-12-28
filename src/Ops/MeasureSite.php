<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Size;
use SiteAnvil\Support\Logger;

/**
 * Measures the disk use of one site, or of every site when "all" is set.
 */
final class MeasureSite implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $instances = new Instances(Db::connect($config));
        $all = !empty($payload['all']) && empty($payload['slug']);

        if ($all) {
            $sites = $instances->all();
        } else {
            $slug = Rules::slug($payload['slug'] ?? null);
            $site = $instances->find($slug);

            if ($site === null) {
                throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
            }

            $sites = [$site];
        }

        if ($sites === []) {
            throw new \RuntimeException('No sites to measure.');
        }

        $sizes = [];

        foreach ($sites as $site) {
            $slug = (string) $site['slug'];

            try {
                $path = SitePath::resolve($config, $site, false);
            } catch (\Throwable $e) {
                $log->warn("Site directory for {$slug} is unsafe; size set to 0");
                $instances->setSize((int) $site['id'], 0);
                $sizes[$slug] = 0;
                continue;
            }

            if (!is_dir($path)) {
                $log->warn("Site directory {$path} is missing; size set to 0");
                $instances->setSize((int) $site['id'], 0);
                $sizes[$slug] = 0;
                continue;
            }

            $site['path'] = $path;
            $sizes[$slug] = Size::refresh($instances, $site, $log);
        }

        return ['sites' => $sizes];
    }
}
