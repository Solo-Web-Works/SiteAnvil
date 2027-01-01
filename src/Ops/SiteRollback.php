<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Database;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\Hosts;
use SiteAnvil\Site\SiteUser;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;

/**
 * Best-effort removal of a half-made site after a failed create or restore-as-new.
 *
 * Share this helper between operations instead of copying the step list. Each
 * step catches its own failure and logs a warning; this never throws.
 */
final class SiteRollback
{
    public static function run(
        Config $config,
        Logger $log,
        Instances $instances,
        int $id,
        string $slug,
        string $path,
        string $dbName,
        string $php = ''
    ): void {
        $log->warn("Rolling back site {$slug}");

        try {
            (new Apache($config))->remove($slug, $log);
        } catch (\Throwable $e) {
            $log->warn('Rollback: vhost not removed: ' . Redact::text($e->getMessage()));
        }

        if ($php !== '') {
            try {
                (new Fpm($config))->remove($slug, $php, $log);
            } catch (\Throwable $e) {
                $log->warn('Rollback: PHP-FPM pool not removed: ' . Redact::text($e->getMessage()));
            }
        }

        try {
            (new Hosts((string) $config->get('paths.hosts')))->remove($slug);
        } catch (\Throwable $e) {
            $log->warn('Rollback: hosts line not removed: ' . Redact::text($e->getMessage()));
        }

        if (is_dir($path) && !is_link($path)) {
            $result = Process::run(['rm', '-rf', '--', $path], null, [], 300);

            if ($result->ok()) {
                $log->info("Rollback: removed {$path}");
            } else {
                $log->warn('Rollback: files not removed: ' . Redact::text($result->output()));
            }
        }

        SiteUser::remove($slug, $log);

        try {
            Database::drop(Db::admin($config), $dbName, $log);
        } catch (\Throwable $e) {
            $log->warn('Rollback: database not dropped: ' . Redact::text($e->getMessage()));
        }

        try {
            $instances->delete($id);
        } catch (\Throwable $e) {
            $log->warn('Rollback: instance row not deleted: ' . Redact::text($e->getMessage()));
        }
    }
}
