<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;

/**
 * Writes one vhost file per site and reloads Apache.
 * Every template value is validated before it goes into the root-written file.
 * Command paths come from the config, so a test can use stand-in commands.
 */
final class Apache
{
    public function __construct(private readonly Config $config) {}

    /**
     * Write the vhost, enable it (unless told not to), test the config and reload Apache.
     *
     * Extra data from plugins may add an HTTPS vhost: ['cert' => path, 'key' => path].
     *
     * @param array<string, mixed> $ssl
     * @return string The vhost file path.
     */
    public function install(
        string $slug,
        string $domain,
        string $path,
        string $phpVersion,
        Logger $log,
        array $ssl = [],
        bool $enable = true
    ): string {
        $slug = Rules::slug($slug);
        $domain = Rules::domain($domain);
        $phpVersion = Rules::phpVersion($phpVersion);
        $path = SitePath::resolve($this->config, ['slug' => $slug, 'path' => $path], true);
        $this->logDir($slug, $path, $log);

        $template = (string) @file_get_contents($this->template());

        if ($template === '') {
            throw new \RuntimeException('Vhost template is missing: ' . $this->template());
        }

        $body = strtr($template, [
            '{{slug}}' => Rules::templateValue('site name', $slug, 64),
            '{{domain}}' => Rules::templateValue('domain', $domain, 128),
            '{{path}}' => Rules::templateValue('site path', $path, 255),
            '{{php}}' => Rules::templateValue('PHP version', $phpVersion, 8),
            '{{socket}}' => Rules::templateValue('socket path', (new Fpm($this->config))->socket($slug), 255),
            '{{ssl_vhost}}' => $this->sslBlock($slug, $domain, $path, $phpVersion, $ssl),
        ]);

        $file = $this->file($slug);
        $dir = dirname($file);

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create directory ' . $dir);
        }

        $old = is_file($file) ? (string) file_get_contents($file) : null;
        $enabledLink = dirname(rtrim((string) $this->config->get('paths.apache_sites'), '/')) . '/sites-enabled/' . $slug . '.conf';
        $wasEnabled = is_link($enabledLink) || is_file($enabledLink);

        if (file_put_contents($file, $body, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write {$file}.");
        }

        $log->info("Wrote vhost {$file}");

        if ($enable) {
            $this->exec($log, [$this->bin('a2ensite'), $slug]);
        }

        $test = Process::run([$this->bin('apachectl'), 'configtest'], null, [], 60);

        if (!$test->ok()) {
            if ($old !== null) {
                @file_put_contents($file, $old, LOCK_EX);
            } else {
                @unlink($file);
            }

            if ($enable && !$wasEnabled) {
                Process::run([$this->bin('a2dissite'), $slug], null, [], 60);
            }

            throw new \RuntimeException('Apache config test failed: ' . Redact::text($test->output()));
        }

        $this->reload($log);

        return $file;
    }

    /**
     * The HTTPS vhost block for a site, or empty text when the site has no SSL.
     *
     * @param array<string, mixed> $ssl
     */
    private function sslBlock(string $slug, string $domain, string $path, string $phpVersion, array $ssl): string
    {
        $cert = (string) ($ssl['cert'] ?? '');
        $key = (string) ($ssl['key'] ?? '');

        if ($cert === '' || $key === '') {
            return '';
        }

        $cert = $this->sslPath($slug, $cert, 'SSL certificate');
        $key = $this->sslPath($slug, $key, 'SSL key');

        $file = Config::root() . '/etc/apache/site-ssl.conf.tpl';
        $template = (string) @file_get_contents($file);

        if ($template === '') {
            throw new \RuntimeException('SSL vhost template is missing: ' . $file);
        }

        return strtr($template, [
            '{{slug}}' => Rules::templateValue('site name', $slug, 64),
            '{{domain}}' => Rules::templateValue('domain', $domain, 128),
            '{{path}}' => Rules::templateValue('site path', $path, 255),
            '{{php}}' => Rules::templateValue('PHP version', $phpVersion, 8),
            '{{socket}}' => Rules::templateValue('socket path', (new Fpm($this->config))->socket($slug), 255),
            '{{cert}}' => Rules::templateValue('SSL certificate path', $cert, 255),
            '{{key}}' => Rules::templateValue('SSL key path', $key, 255),
        ]);
    }

    /** Certificates and keys must be regular files in the site's SSL directory. */
    private function sslPath(string $slug, string $path, string $label): string
    {
        $path = Rules::templateValue($label, $path);
        $base = rtrim((string) $this->config->get('ssl.dir', '/etc/siteanvil/ssl'), '/') . '/' . $slug;
        $realBase = realpath($base);

        if ($realBase === false || is_link($path)) {
            throw new \RuntimeException("{$label} is not in the site SSL folder: {$path}");
        }

        $real = realpath($path);

        if ($real === false || dirname($real) !== $realBase || !is_file($real)) {
            throw new \RuntimeException("{$label} is missing or outside the site SSL folder: {$path}");
        }

        return $path;
    }

    /**
     * Make <path>/logs for the vhost log files. Apache (www-data) writes the files,
     * so the folder belongs to the site user with group www-data.
     */
    private function logDir(string $slug, string $path, Logger $log): void
    {
        $dir = rtrim($path, '/') . '/logs';

        if (is_link($dir)) {
            throw new \RuntimeException("Refusing to use symbolic link {$dir}.");
        }

        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}.");
        }

        $user = SiteUser::enabled()
            ? SiteUser::ensure($this->config, $slug, $log)
            : (string) $this->config->get('owner.user', 'www-data');

        @chown($dir, $user);
        @chgrp($dir, (string) $this->config->get('owner.group', 'www-data'));
        @chmod($dir, 0770);

        $log->info("Log directory {$dir}");
    }

    /** Enable the vhost of a stopped site and reload Apache. */
    public function enable(string $slug, Logger $log): void
    {
        $file = $this->file($slug);

        if (!is_file($file)) {
            throw new \RuntimeException(
                "The vhost file is missing: {$file}. Write it again with: siteanvil site:vhost {$slug}"
            );
        }

        $this->exec($log, [$this->bin('a2ensite'), $slug]);

        $test = Process::run([$this->bin('apachectl'), 'configtest'], null, [], 60);

        if (!$test->ok()) {
            Process::run([$this->bin('a2dissite'), $slug], null, [], 60);
            throw new \RuntimeException('Apache config test failed: ' . Redact::text($test->output()));
        }

        $this->reload($log);
    }

    /** Disable the vhost of a site without removing its file. */
    public function disable(string $slug, Logger $log): void
    {
        $this->exec($log, [$this->bin('a2dissite'), $slug]);
        $this->reload($log);
    }

    /** Remove the vhost and reload Apache. Safe when the file is already gone. */
    public function remove(string $slug, Logger $log): bool
    {
        $file = $this->file($slug);
        $had = is_file($file);

        if ($had && !@unlink($file)) {
            throw new \RuntimeException("Cannot remove {$file}.");
        }

        Process::run([$this->bin('a2dissite'), $slug], null, [], 60);
        $this->reload($log);

        return $had;
    }

    public function file(string $slug): string
    {
        $slug = Rules::slug($slug);

        return rtrim((string) $this->config->get('paths.apache_sites'), '/') . '/' . $slug . '.conf';
    }

    public function reload(Logger $log): void
    {
        $this->exec($log, [$this->bin('apachectl'), 'graceful']);
    }

    public function template(): string
    {
        return Config::root() . '/etc/apache/site.conf.tpl';
    }

    /** @param list<string> $command */
    private function exec(Logger $log, array $command): void
    {
        $result = Process::run($command, null, [], 120);
        $log->info('$ ' . implode(' ', $command) . ' -> ' . $result->exitCode . ($result->ok() ? '' : ': ' . Redact::text($result->output())));

        if (!$result->ok()) {
            throw new \RuntimeException('Command failed: ' . implode(' ', $command) . ' :: ' . Redact::text($result->output()));
        }
    }

    private function bin(string $name): string
    {
        $path = (string) $this->config->get('paths.' . $name, '/usr/sbin/' . $name);

        return $path !== '' ? $path : '/usr/sbin/' . $name;
    }
}
