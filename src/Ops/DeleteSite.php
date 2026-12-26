<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Database;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\Hosts;
use SiteAnvil\Site\Rules;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Removes one site: vhost, hosts line, database and files.
 * "keep_db" and "keep_files" leave data behind on purpose.
 */
final class DeleteSite implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $slug = Rules::slug($payload['slug'] ?? null);
        $keepFiles = !empty($payload['keep_files']);
        $keepDb = !empty($payload['keep_db']);

        $pdo = Db::connect($config);
        $instances = new Instances($pdo);
        $instance = $instances->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $id = (int) $instance['id'];
        $path = (string) $instance['path'];
        $dbName = (string) $instance['db_name'];
        $webroot = rtrim((string) $config->get('paths.webroot'), '/') . '/';

        if (!str_starts_with($path, $webroot)) {
            throw new \RuntimeException("Refusing to delete {$path}: it is not under {$webroot}.");
        }

        $instances->setStatus($id, 'deleting');
        $log->info("Deleting site {$slug} ({$path}, database {$dbName})");

        (new Apache($config))->remove($slug, $log);
        PluginManager::siteDeleted($config, $pdo, $instance, $log);

        try {
            (new Fpm($config))->remove($slug, (string) $instance['php_version'], $log);
        } catch (\Throwable $e) {
            $log->warn('PHP-FPM pool not removed: ' . $e->getMessage());
        }

        (new Hosts((string) $config->get('paths.hosts')))->remove($slug);

        if ($keepDb) {
            $log->warn("Kept database {$dbName} on request");
        } else {
            Database::drop(Db::admin($config), $dbName, $log);
        }

        if ($keepFiles) {
            $log->warn("Kept files in {$path} on request");
        } else {
            $this->removeFiles($log, $path);
        }

        $instances->delete($id);
        $log->info("Site {$slug} removed from the state database");

        return [
            'slug' => $slug,
            'removed' => true,
            'kept_files' => $keepFiles,
            'kept_db' => $keepDb,
        ];
    }

    private function removeFiles(Logger $log, string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $result = Process::run(['rm', '-rf', '--', $path], null, [], 300);

        if (!$result->ok()) {
            throw new \RuntimeException('Cannot remove files: ' . $result->output());
        }

        $log->info("Removed {$path}");
    }
}
