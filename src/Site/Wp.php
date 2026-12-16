<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Runs wp-cli in a site directory and gives the site files to the web user.
 * Secrets are masked in the log. Shared by every site operation so they cannot drift.
 */
final class Wp
{
    /** @param list<string> $args */
    public static function run(Config $config, Logger $log, string $path, array $args, int $timeout = 300): void
    {
        self::output($config, $log, $path, $args, $timeout);
    }

    /**
     * Run wp-cli and return its standard output. Throws on a non-zero exit.
     *
     * @param list<string> $args
     */
    public static function output(Config $config, Logger $log, string $path, array $args, int $timeout = 300): string
    {
        $wp = (string) $config->get('paths.wp_cli');
        $command = array_merge([$wp], $args);

        $log->info('$ wp ' . self::display($args));

        $result = Process::run($command, $path, [], $timeout);

        if (!$result->ok()) {
            $label = implode(' ', array_slice($args, 0, 2));

            throw new \RuntimeException(
                'wp ' . $label . ' failed (exit ' . $result->exitCode . '): ' . $result->output()
            );
        }

        return $result->stdout;
    }

    public static function chown(Config $config, Logger $log, string $path): void
    {
        $user = (string) $config->get('owner.user');
        $group = (string) $config->get('owner.group');

        $result = Process::run(['chown', '-R', $user . ':' . $group, $path], null, [], 300);

        if (!$result->ok()) {
            throw new \RuntimeException('chown failed: ' . $result->output());
        }

        $log->info("Gave {$path} to {$user}:{$group}");
    }

    /** @param list<string> $args */
    private static function display(array $args): string
    {
        $out = [];
        $isPasswordSet = ($args[0] ?? '') === 'config'
            && ($args[1] ?? '') === 'set'
            && strtoupper((string) ($args[2] ?? '')) === 'DB_PASSWORD';

        foreach ($args as $i => $arg) {
            if ($isPasswordSet && $i === 3) {
                $out[] = '***';
                continue;
            }

            $out[] = self::mask($arg);
        }

        return implode(' ', $out);
    }

    private static function mask(string $arg): string
    {
        foreach (['--dbpass=', '--admin_password='] as $prefix) {
            if (str_starts_with($arg, $prefix)) {
                return $prefix . '***';
            }
        }

        return $arg;
    }
}
