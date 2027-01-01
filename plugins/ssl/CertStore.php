<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Ssl;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;

/**
 * Makes, reads and removes the self-signed certificate files of one site.
 * Files live in <ssl.dir>/<slug>/cert.pem and key.pem.
 */
final class CertStore
{
    public static function dir(Config $config, string $slug): string
    {
        return rtrim((string) $config->get('ssl.dir', '/etc/siteanvil/ssl'), '/') . '/' . $slug;
    }

    public static function certPath(Config $config, string $slug): string
    {
        return self::dir($config, $slug) . '/cert.pem';
    }

    public static function keyPath(Config $config, string $slug): string
    {
        return self::dir($config, $slug) . '/key.pem';
    }

    /**
     * Make a self-signed certificate, or reuse the files that are there.
     *
     * @return array{cert: string, key: string, issued_at: string, expires_at: string}
     */
    public static function ensure(Config $config, string $slug, string $domain, Logger $log, bool $force = false): array
    {
        $dir = self::dir($config, $slug);
        $cert = self::certPath($config, $slug);
        $key = self::keyPath($config, $slug);

        if (!$force && is_file($cert) && is_file($key)) {
            $info = self::info($config, $cert, $key);

            if ($info !== null) {
                $log->info("Reusing SSL certificate {$cert}");

                return $info;
            }
        }

        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create SSL directory {$dir}.");
        }

        @chmod($dir, 0700);

        $openssl = (string) $config->get('ssl.openssl', '/usr/bin/openssl');

        if (!is_executable($openssl)) {
            throw new \RuntimeException("openssl is missing: {$openssl}");
        }

        $days = max(1, (int) $config->get('ssl.days', 825));
        $token = bin2hex(random_bytes(6));
        $tmpCert = $dir . '/.cert-' . $token . '.pem';
        $tmpKey = $dir . '/.key-' . $token . '.pem';
        $command = [
            $openssl, 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-sha256',
            '-days', (string) $days,
            '-keyout', $tmpKey,
            '-out', $tmpCert,
            '-subj', '/CN=' . $domain,
            '-addext', 'subjectAltName=DNS:' . $domain,
        ];

        $result = Process::run($command, null, [], 60);

        if (!$result->ok() || !is_file($tmpCert) || !is_file($tmpKey)) {
            @unlink($tmpCert);
            @unlink($tmpKey);
            throw new \RuntimeException('Could not create the SSL certificate: ' . $result->output());
        }

        @chmod($tmpKey, 0600);
        @chmod($tmpCert, 0644);

        // Move the new files into place only after openssl has made both of them.
        if (!@rename($tmpKey, $key) || !@rename($tmpCert, $cert)) {
            @unlink($tmpCert);
            @unlink($tmpKey);
            throw new \RuntimeException("Cannot save the SSL files in {$dir}.");
        }

        $issued = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + $days * 86400);
        $log->info("Created SSL certificate for {$domain} (expires {$expires})");

        return ['cert' => $cert, 'key' => $key, 'issued_at' => $issued, 'expires_at' => $expires];
    }

    public static function remove(Config $config, string $slug, Logger $log): void
    {
        $dir = self::dir($config, $slug);

        if (!is_dir($dir)) {
            return;
        }

        $result = Process::run(['rm', '-rf', '--', $dir], null, [], 60);

        if ($result->ok()) {
            $log->info("Removed SSL files in {$dir}");
        } else {
            $log->warn('Could not remove SSL files: ' . $result->output());
        }
    }

    /** @return array{cert: string, key: string, issued_at: string, expires_at: string}|null */
    private static function info(Config $config, string $cert, string $key): ?array
    {
        $openssl = (string) $config->get('ssl.openssl', '/usr/bin/openssl');
        $result = Process::run([$openssl, 'x509', '-in', $cert, '-noout', '-startdate', '-enddate'], null, [], 30);

        if (!$result->ok()) {
            return null;
        }

        $issued = null;
        $expires = null;

        foreach (preg_split('/\R/', $result->output()) ?: [] as $line) {
            if (str_starts_with($line, 'notBefore=')) {
                $issued = strtotime(substr($line, 10));
            } elseif (str_starts_with($line, 'notAfter=')) {
                $expires = strtotime(substr($line, 9));
            }
        }

        if ($issued === null || $expires === null || $issued === false || $expires === false) {
            return null;
        }

        return [
            'cert' => $cert,
            'key' => $key,
            'issued_at' => date('Y-m-d H:i:s', $issued),
            'expires_at' => date('Y-m-d H:i:s', $expires),
        ];
    }
}
