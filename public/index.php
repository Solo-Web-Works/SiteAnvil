<?php

declare(strict_types=1);

/*
 * Front controller for the control plane at https://siteanvil.local.
 * Every request goes here (see FallbackResource in the vhost).
 */

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Web\App;
use SiteAnvil\Web\Session;

require dirname(__DIR__) . '/src/autoload.php';

// PHP built-in server (local test only): serve only known static assets under public/assets/.
if (PHP_SAPI === 'cli-server') {
    $requested = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $requested = is_string($requested) ? rawurldecode($requested) : '/';

    // Apache serves /adminer/ from its folder index. Do the same on the built-in server.
    if (($requested === '/adminer' || str_starts_with($requested, '/adminer/')) && is_file(__DIR__ . '/adminer/index.php')) {
        require __DIR__ . '/adminer/index.php';
        exit;
    }

    $assets = realpath(__DIR__ . '/assets');
    $file = ($requested === '/favicon.ico') ? __DIR__ . '/favicon.ico' : realpath(__DIR__ . $requested);

    if ($assets !== false && is_string($file) && $file !== false
        && str_starts_with($file, $assets . DIRECTORY_SEPARATOR)
        && is_file($file)
        && preg_match('/\.(css|js|png|jpe?g|gif|svg|ico|webp|woff2?)$/i', $file) === 1) {
        return false;
    }

    if ($requested === '/favicon.ico' && is_file(__DIR__ . '/favicon.ico')) {
        return false;
    }
}

try {
    $config = Config::load(getenv('SITEANVIL_CONFIG') ?: null);
    $pdo = Db::connect($config);

    (new App($config, $pdo, Session::start()))->handle();
} catch (Throwable $e) {
    // Keep the message short: no paths, no database credentials in the browser.
    error_log('siteanvil web: ' . $e->getMessage());

    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');

    echo '<!doctype html><html lang="en"><meta charset="utf-8">'
        . '<title>SiteAnvil</title>'
        . '<h1>SiteAnvil cannot start</h1>'
        . '<p>The control plane cannot read its config file or reach its database.</p>'
        . '<p>On the server run: <code>sudo /srv/siteanvil/bin/siteanvil doctor</code>.</p>'
        . '</html>';
}
