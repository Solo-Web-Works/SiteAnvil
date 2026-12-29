<?php

declare(strict_types=1);

/*
 * Copy this file to /etc/siteanvil/config.php (preferred) or config/config.php (local).
 * install/install.sh does the copy and fills in the database password.
 */

return [
    'db' => [
        'socket' => '/run/mysqld/mysqld.sock',
        'name' => 'siteanvil',
        'user' => 'siteanvil',
        'pass' => '__DB_PASS__',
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
        'wp_cli_sha256' => '9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161',
    ],

    'web' => [
        'base_url' => 'https://siteanvil.test',
    ],

    'owner' => [
        'user' => 'www-data',
        'group' => 'www-data',
    ],

    'sites' => [
        'domain_suffix' => 'test',
        'php_version' => '8.5',
    ],

    'backups' => [
        'retention_days' => 7,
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
        'secret' => '__APP_SECRET__',
    ],
];
