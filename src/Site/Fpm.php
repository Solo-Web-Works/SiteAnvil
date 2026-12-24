<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Writes one PHP-FPM pool per site, so each site has its own worker process,
 * its own socket, its own error log and its own PHP version.
 */
final class Fpm
{
    public function __construct(private readonly Config $config) {}

    /** Socket path of a site pool. Apache sends the PHP requests here. */
    public function socket(string $slug): string
    {
        return rtrim((string) $this->config->get('fpm.run_dir', '/run/php'), '/') . '/siteanvil-' . $slug . '.sock';
    }

    /** Pool file path for a site and a PHP version. */
    public function poolFile(string $slug, string $phpVersion): string
    {
        $version = Rules::phpVersion($phpVersion);

        return rtrim((string) $this->config->get('fpm.etc', '/etc/php'), '/')
            . '/' . $version . '/fpm/pool.d/siteanvil-' . $slug . '.conf';
    }

    public function poolDir(string $phpVersion): string
    {
        $version = Rules::phpVersion($phpVersion);

        return rtrim((string) $this->config->get('fpm.etc', '/etc/php'), '/') . '/' . $version . '/fpm/pool.d';
    }

    /**
     * Write the pool file, test the PHP-FPM config and reload PHP-FPM.
     * An existing pool file is written again, so this is safe to call on start or after a template change.
     *
     * @param array<string, mixed> $settings Per-site PHP settings. Missing keys use the defaults.
     * @return string The pool file path.
     */
    public function install(string $slug, string $phpVersion, string $path, Logger $log, array $settings = []): string
    {
        $settings = PhpSettings::parse($settings);
        $version = Rules::phpVersion($phpVersion);
        $bin = $this->bin($version);
        $dir = $this->poolDir($version);

        if (!is_dir($dir)) {
            throw new \RuntimeException(
                "PHP-FPM for PHP {$version} is not installed (no {$dir}). Install it: sudo apt install php{$version}-fpm"
            );
        }

        if (!is_executable($bin)) {
            throw new \RuntimeException(
                "PHP-FPM for PHP {$version} is not installed (no {$bin}). Install it: sudo apt install php{$version}-fpm"
            );
        }

        $template = (string) @file_get_contents($this->template());

        if ($template === '') {
            throw new \RuntimeException('PHP-FPM pool template is missing: ' . $this->template());
        }

        $body = strtr($template, [
            '{{slug}}' => $slug,
            '{{php}}' => $version,
            '{{user}}' => (string) $this->config->get('owner.user', 'www-data'),
            '{{group}}' => (string) $this->config->get('owner.group', 'www-data'),
            '{{socket}}' => $this->socket($slug),
            '{{path}}' => rtrim($path, '/'),
            '{{max_children}}' => (string) max(1, (int) $this->config->get('fpm.max_children', 5)),
            '{{memory_limit}}' => $settings['memory_limit'],
            '{{max_execution_time}}' => $settings['max_execution_time'],
            '{{upload_max_filesize}}' => $settings['upload_max_filesize'],
            '{{post_max_size}}' => $settings['post_max_size'],
        ]);

        $file = $this->poolFile($slug, $version);

        if (file_put_contents($file, $body) === false) {
            throw new \RuntimeException("Cannot write {$file}.");
        }

        @chmod($file, 0644);
        $log->info("Wrote PHP-FPM pool {$file}");

        $test = Process::run([$bin, '-t'], null, [], 60);

        if (!$test->ok()) {
            @unlink($file);
            $log->error('PHP-FPM config test failed: ' . $test->output());
            $this->reload($version, $log);
            throw new \RuntimeException('PHP-FPM config test failed: ' . $test->output());
        }

        $this->reload($version, $log);

        return $file;
    }

    /**
     * Remove the pool file of a site and reload PHP-FPM.
     * A missing file or missing PHP-FPM is not an error: the site is being deleted.
     */
    public function remove(string $slug, string $phpVersion, Logger $log): bool
    {
        $version = Rules::phpVersion($phpVersion);
        $file = $this->poolFile($slug, $version);

        if (!is_file($file)) {
            return false;
        }

        if (!@unlink($file)) {
            throw new \RuntimeException("Cannot remove {$file}.");
        }

        $log->info("Removed PHP-FPM pool {$file}");

        try {
            $this->reload($version, $log);
        } catch (\Throwable $e) {
            $log->warn('PHP-FPM was not reloaded: ' . $e->getMessage());
        }

        return true;
    }

    public function template(): string
    {
        return Config::root() . '/etc/php-fpm/pool.conf.tpl';
    }

    private function reload(string $version, Logger $log): void
    {
        $systemctl = (string) $this->config->get('fpm.systemctl', '/usr/bin/systemctl');
        $service = sprintf((string) $this->config->get('fpm.service', 'php%s-fpm'), $version);
        $command = [$systemctl, 'reload-or-restart', $service];

        $result = Process::run($command, null, [], 120);
        $log->info('$ ' . implode(' ', $command) . ' -> ' . $result->exitCode . ($result->ok() ? '' : ': ' . $result->output()));

        if (!$result->ok()) {
            throw new \RuntimeException(
                "Could not reload PHP-FPM ({$service}): " . $result->output()
                . " Is php{$version}-fpm installed? sudo apt install php{$version}-fpm"
            );
        }
    }

    /** PHP-FPM binary, for example /usr/sbin/php-fpm8.5. */
    private function bin(string $version): string
    {
        return (string) $this->config->get('fpm.bin', '/usr/sbin/php-fpm') . $version;
    }
}
