<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;
use SiteAnvil\Support\Release;

/**
 * Runs wp-cli in a site directory as the unprivileged per-site user, and gives the
 * site files to that user (group: the web server group). Secrets are redacted from logs.
 */
final class Wp
{
    /** @param list<string> $args */
    public static function run(Config $config, Logger $log, string $path, array $args, int $timeout = 300, ?string $stdoutFile = null): void
    {
        self::output($config, $log, $path, $args, $timeout, $stdoutFile);
    }

    /**
     * Run wp-cli and return its standard output. Throws on a non-zero exit.
     * When $stdoutFile is set, the root process opens that file and the child writes to it.
     *
     * @param list<string> $args
     */
    public static function output(Config $config, Logger $log, string $path, array $args, int $timeout = 300, ?string $stdoutFile = null): string
    {
        $wp = (string) $config->get('paths.wp_cli');
        $expected = (string) $config->get('paths.wp_cli_sha256', Release::WP_CLI_SHA256);

        if (!Release::sha256Matches($wp, $expected)) {
            throw new \RuntimeException(
                'WP-CLI does not match the pinned release ' . Release::WP_CLI_VERSION
                . '. Run: sudo bash install/install.sh'
            );
        }

        $command = array_merge([$wp], $args);
        $env = [];
        $slug = basename(rtrim($path, '/'));

        try {
            $slug = Rules::slug($slug);
        } catch (\Throwable) {
            throw new \RuntimeException('WP-CLI path is not a valid site directory.');
        }

        if (SiteUser::enabled()) {
            $user = SiteUser::ensure($config, $slug, $log);
            $command = array_merge(SiteUser::prefix($user), $command);
            $env = [
                'PATH' => (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
                'HOME' => $path,
                'TMPDIR' => sys_get_temp_dir(),
                'LANG' => 'C.UTF-8',
                'LC_ALL' => 'C.UTF-8',
            ];
        }

        $log->info('$ wp ' . Redact::command($args));

        $result = Process::run($command, $path, $env, $timeout, $stdoutFile);

        if (!$result->ok()) {
            $label = implode(' ', array_slice($args, 0, 2));

            throw new \RuntimeException(
                'wp ' . $label . ' failed (exit ' . $result->exitCode . '): ' . Redact::text($result->output())
            );
        }

        return $result->stdout;
    }

    public static function chown(Config $config, ?Logger $log, string $path): void
    {
        $slug = basename(rtrim($path, '/'));

        try {
            $slug = Rules::slug($slug);
        } catch (\Throwable) {
            throw new \RuntimeException('Cannot set the owner of a path that is not a site directory.');
        }

        $user = SiteUser::enabled()
            ? SiteUser::ensure($config, $slug, $log)
            : (string) $config->get('owner.user');
        $group = (string) $config->get('owner.group');

        $result = Process::run(['chown', '-R', $user . ':' . $group, $path], null, [], 300);

        if (!$result->ok()) {
            throw new \RuntimeException('chown failed: ' . Redact::text($result->output()));
        }

        $mode = Process::run(['chmod', '-R', 'g+rwX,o-rwx', $path], null, [], 300);

        if (!$mode->ok()) {
            throw new \RuntimeException('chmod failed: ' . Redact::text($mode->output()));
        }

        $log?->info("Gave {$path} to {$user}:{$group}");
    }

    /** @param list<string> $args */
    private static function display(array $args): string
    {
        return Redact::command($args);
    }
}
