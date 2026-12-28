<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\PhpSettings;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Support\Logger;

/**
 * Saves the PHP settings of one site and writes them into its PHP-FPM pool.
 */
final class SitePhp implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $slug = Rules::slug($payload['slug'] ?? null);
        $config = Config::load();
        $pdo = Db::connect($config);
        $instances = new Instances($pdo);
        $instance = $instances->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $status = (string) $instance['status'];

        if ($status !== 'running' && $status !== 'stopped') {
            throw new \RuntimeException(
                "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end."
            );
        }

        $input = $payload['settings'] ?? null;

        if (!is_array($input)) {
            throw new \RuntimeException('Missing PHP settings.');
        }

        $unknown = array_diff(array_keys($input), array_keys(PhpSettings::DEFAULTS));

        if ($unknown !== []) {
            throw new \RuntimeException('Unknown PHP setting: ' . implode(', ', $unknown) . '.');
        }

        $path = SitePath::resolve($config, $instance, false);
        $current = PhpSettings::fromRow($instance);
        $settings = PhpSettings::parse(array_merge($current, $input));
        $id = (int) $instance['id'];

        $instances->setPhpSettings($id, PhpSettings::toJson($settings));

        $summary = [];

        foreach ($settings as $key => $value) {
            $summary[] = $key . '=' . $value;
        }

        $log->info("PHP settings for {$slug}: " . implode(', ', $summary));

        try {
            (new Fpm($config))->install(
                $slug,
                (string) $instance['php_version'],
                $path,
                $log,
                $settings
            );
        } catch (\Throwable $e) {
            // Put the old values back, so the state row and the pool file agree again.
            $instances->setPhpSettings($id, PhpSettings::toJson($current));

            try {
                (new Fpm($config))->install(
                    $slug,
                    (string) $instance['php_version'],
                    $path,
                    $log,
                    $current
                );
            } catch (\Throwable $ignored) {
                $log->warn('The old PHP-FPM pool could not be written again: ' . $ignored->getMessage());
            }

            throw $e;
        }

        return ['slug' => $slug, 'settings' => $settings];
    }
}
