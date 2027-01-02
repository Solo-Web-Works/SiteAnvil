<?php

declare(strict_types=1);

namespace SiteAnvil;

use SiteAnvil\Support\Release;
use SiteAnvil\Support\Retention;

/**
 * Loads and reads the configuration file.
 *
 * Search order: SITEANVIL_CONFIG env var, /etc/siteanvil/config.php, <project>/config/config.php.
 */
final class Config
{
    public const VERSION = '0.12.0-m10';

    private const DEFAULTS = [
        'db' => [
            'socket' => '/run/mysqld/mysqld.sock',
            'name' => 'siteanvil',
            'user' => 'siteanvil',
            'pass' => '',
        ],
        'paths' => [
            'webroot' => '/var/www/html',
            'logs' => '/var/log/siteanvil',
            'backups' => '/var/backups/siteanvil',
            'apache_sites' => '/etc/apache2/sites-available',
            'apachectl' => '/usr/sbin/apache2ctl',
            'a2ensite' => '/usr/sbin/a2ensite',
            'a2dissite' => '/usr/sbin/a2dissite',
            'apache_mods' => '/etc/apache2/mods-enabled',
            'hosts' => '/etc/hosts',
            'wp_cli' => '/usr/local/bin/wp',
            'wp_cli_sha256' => Release::WP_CLI_SHA256,
        ],
        'web' => [
            'base_url' => 'https://siteanvil.local',
        ],
        'owner' => [
            'user' => 'www-data',
            'group' => 'www-data',
        ],
        'sites' => [
            'domain_suffix' => 'test',
            'php_version' => '8.5',
        ],
        'mdns' => [
            'enabled' => true,
            'suffix' => 'local',
            'publish' => '/usr/bin/avahi-publish',
            'ip' => '/usr/sbin/ip',
            'interval' => 5,
        ],
        'samba' => [
            'host' => 'siteanvil.local',
            'share' => 'web',
        ],
        'backups' => [
            'retention_days' => Retention::DEFAULT_DAYS,
            'max_per_site' => 20,
            'min_free_mb' => 512,
        ],
        'fpm' => [
            'etc' => '/etc/php',
            'run_dir' => '/run/php',
            'bin' => '/usr/sbin/php-fpm',
            'systemctl' => '/usr/bin/systemctl',
            'service' => 'php%s-fpm',
            'max_children' => 5,
        ],
        'ssl' => [
            'dir' => '/etc/siteanvil/ssl',
            'days' => 825,
            'openssl' => '/usr/bin/openssl',
        ],
        'app' => [
            'secret' => '',
        ],
    ];

    /** @var array<string, mixed> */
    private array $data;

    /** @param array<string, mixed> $data */
    public function __construct(array $data, private readonly string $source = '(array)')
    {
        $this->data = self::merge(self::DEFAULTS, $data);
        Audit::configure(rtrim((string) $this->get('paths.logs'), '/') . '/audit.log');
    }

    public static function load(?string $path = null): self
    {
        $candidates = [];

        if ($path !== null && $path !== '') {
            $candidates[] = $path;
        } elseif (getenv('SITEANVIL_CONFIG')) {
            $candidates[] = (string) getenv('SITEANVIL_CONFIG');
        }

        $candidates[] = '/etc/siteanvil/config.php';
        $candidates[] = self::root() . '/config/config.php';

        foreach ($candidates as $file) {
            if (!is_file($file)) {
                continue;
            }

            if (!is_readable($file)) {
                throw new \RuntimeException("Cannot read {$file} (permission denied). Run this command with sudo.");
            }

            /** @var mixed $loaded */
            $loaded = require $file;
            if (!is_array($loaded)) {
                throw new \RuntimeException("Config file {$file} did not return an array.");
            }

            return new self($loaded, $file);
        }

        throw new \RuntimeException(
            'No config file found. Looked in: ' . implode(', ', $candidates) . '. Copy config/config.example.php.'
        );
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }

        return $node;
    }

    public function source(): string
    {
        return $this->source;
    }

    /**
     * Shared secret for signed web-to-worker requests.
     * install/install.sh writes a random value into app.secret. Older configs and
     * development configs fall back to a value derived from the database password
     * or the config source, so no feature breaks before the config is updated.
     */
    public function secret(): string
    {
        $secret = (string) $this->get('app.secret', '');

        if ($secret !== '' && $secret !== '__APP_SECRET__') {
            return $secret;
        }

        $dbPass = (string) $this->get('db.pass', '');

        if ($dbPass !== '') {
            return hash('sha256', 'siteanvil-config|' . $dbPass);
        }

        return hash('sha256', 'siteanvil-dev|' . $this->source . '|' . self::VERSION);
    }

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = self::merge($base[$key], $value);
                continue;
            }
            $base[$key] = $value;
        }

        return $base;
    }
}
