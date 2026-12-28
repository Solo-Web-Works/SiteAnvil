<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;

/**
 * Writes one PHP-FPM pool per site. Each pool runs as the site's own Linux user.
 * The socket stays owned by the web server user so Apache can reach it, but other
 * site users cannot connect to it.
 */
final class Fpm
{
    public function __construct(private readonly Config $config) {}

    /** Socket path of a site pool. Apache sends the PHP requests here. */
    public function socket(string $slug): string
    {
        $slug = Rules::slug($slug);

        return rtrim((string) $this->config->get('fpm.run_dir', '/run/php'), '/') . '/siteanvil-' . $slug . '.sock';
    }

    /** Pool file path for a site and a PHP version. */
    public function poolFile(string $slug, string $phpVersion): string
    {
        $slug = Rules::slug($slug);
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
     * An existing pool file is restored if the config test fails.
     *
     * @param array<string, mixed> $settings Per-site PHP settings. Missing keys use the defaults.
     * @return string The pool file path.
     */
    public function install(string $slug, string $phpVersion, string $path, Logger $log, array $settings = []): string
    {
        $settings = PhpSettings::parse($settings);
        $version = Rules::phpVersion($phpVersion);
        $slug = Rules::slug($slug);
        $path = SitePath::resolve($this->config, ['slug' => $slug, 'path' => $path], true);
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

        $siteUser = SiteUser::enabled()
            ? SiteUser::ensure($this->config, $slug, $log)
            : (string) $this->config->get('owner.user', 'www-data');
        $siteGroup = SiteUser::enabled()
            ? $siteUser
            : (string) $this->config->get('owner.group', 'www-data');
        $socketOwner = (string) $this->config->get('owner.user', 'www-data');
        $socketGroup = (string) $this->config->get('owner.group', 'www-data');

        $body = strtr($template, [
            '{{slug}}' => Rules::templateValue('site name', $slug, 64),
            '{{php}}' => Rules::templateValue('PHP version', $version, 8),
            '{{user}}' => Rules::templateValue('site user', $siteUser, 64),
            '{{group}}' => Rules::templateValue('site group', $siteGroup, 64),
            '{{socket_owner}}' => Rules::templateValue('socket owner', $socketOwner, 64),
            '{{socket_group}}' => Rules::templateValue('socket group', $socketGroup, 64),
            '{{socket}}' => Rules::templateValue('socket path', $this->socket($slug), 255),
            '{{path}}' => Rules::templateValue('site path', $path, 255),
            '{{max_children}}' => (string) max(1, (int) $this->config->get('fpm.max_children', 5)),
            '{{memory_limit}}' => Rules::templateValue('memory_limit', $settings['memory_limit'], 16),
            '{{max_execution_time}}' => Rules::templateValue('max_execution_time', $settings['max_execution_time'], 16),
            '{{upload_max_filesize}}' => Rules::templateValue('upload_max_filesize', $settings['upload_max_filesize'], 16),
            '{{post_max_size}}' => Rules::templateValue('post_max_size', $settings['post_max_size'], 16),
        ]);

        $file = $this->poolFile($slug, $version);
        $old = is_file($file) ? (string) file_get_contents($file) : null;

        if (file_put_contents($file, $body, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write {$file}.");
        }

        @chmod($file, 0644);
        $log->info("Wrote PHP-FPM pool {$file}");

        $test = Process::run([$bin, '-t'], null, [], 60);

        if (!$test->ok()) {
            if ($old !== null) {
                @file_put_contents($file, $old, LOCK_EX);
                @chmod($file, 0644);
            } else {
                @unlink($file);
            }

            $log->error('PHP-FPM config test failed: ' . Redact::text($test->output()));
            try {
                $this->reload($version, $log);
            } catch (\Throwable $ignored) {
                // The pool file is back to its old state (or removed).
            }
            throw new \RuntimeException('PHP-FPM config test failed: ' . Redact::text($test->output()));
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
            $log->warn('PHP-FPM was not reloaded: ' . Redact::text($e->getMessage()));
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
        $log->info('$ ' . implode(' ', $command) . ' -> ' . $result->exitCode . ($result->ok() ? '' : ': ' . Redact::text($result->output())));

        if (!$result->ok()) {
            throw new \RuntimeException(
                "Could not reload PHP-FPM ({$service}): " . Redact::text($result->output())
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
