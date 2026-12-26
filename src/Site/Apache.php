<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Writes one vhost file per site and reloads Apache.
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
        $this->logDir($path, $log);

        $template = (string) @file_get_contents($this->template());

        if ($template === '') {
            throw new \RuntimeException('Vhost template is missing: ' . $this->template());
        }

        $body = strtr($template, [
            '{{slug}}' => $slug,
            '{{domain}}' => $domain,
            '{{path}}' => $path,
            '{{php}}' => $phpVersion,
            '{{socket}}' => (new Fpm($this->config))->socket($slug),
            '{{ssl_vhost}}' => $this->sslBlock($slug, $domain, $path, $phpVersion, $ssl),
        ]);

        $file = $this->file($slug);

        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException('Cannot create directory ' . dirname($file));
        }

        if (file_put_contents($file, $body) === false) {
            throw new \RuntimeException("Cannot write {$file}.");
        }

        $log->info("Wrote vhost {$file}");

        if ($enable) {
            $this->exec($log, [$this->bin('a2ensite'), $slug]);
        }

        $test = Process::run([$this->bin('apachectl'), 'configtest'], null, [], 60);

        if (!$test->ok()) {
            @unlink($file);

            if ($enable) {
                Process::run([$this->bin('a2dissite'), $slug], null, [], 60);
            }

            throw new \RuntimeException('Apache config test failed: ' . $test->output());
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

        if (!is_file($cert)) {
            throw new \RuntimeException("SSL certificate file is missing: {$cert}");
        }

        if (!is_file($key)) {
            throw new \RuntimeException("SSL key file is missing: {$key}");
        }

        $file = Config::root() . '/etc/apache/site-ssl.conf.tpl';
        $template = (string) @file_get_contents($file);

        if ($template === '') {
            throw new \RuntimeException('SSL vhost template is missing: ' . $file);
        }

        return strtr($template, [
            '{{slug}}' => $slug,
            '{{domain}}' => $domain,
            '{{path}}' => $path,
            '{{php}}' => $phpVersion,
            '{{socket}}' => (new Fpm($this->config))->socket($slug),
            '{{cert}}' => $cert,
            '{{key}}' => $key,
        ]);
    }

    /**
     * Make <path>/logs for the vhost log files. Apache writes the files itself,
     * so the folder must belong to the web server user.
     */
    private function logDir(string $path, Logger $log): void
    {
        $dir = rtrim($path, '/') . '/logs';

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}.");
        }

        @chown($dir, (string) $this->config->get('owner.user', 'www-data'));
        @chgrp($dir, (string) $this->config->get('owner.group', 'www-data'));
        @chmod($dir, 0775);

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
            throw new \RuntimeException('Apache config test failed: ' . $test->output());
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
        $log->info('$ ' . implode(' ', $command) . ' -> ' . $result->exitCode . ($result->ok() ? '' : ': ' . $result->output()));

        if (!$result->ok()) {
            throw new \RuntimeException('Command failed: ' . implode(' ', $command) . ' :: ' . $result->output());
        }
    }

    private function bin(string $name): string
    {
        $path = (string) $this->config->get('paths.' . $name, '/usr/sbin/' . $name);

        return $path !== '' ? $path : '/usr/sbin/' . $name;
    }
}
