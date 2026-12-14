<?php

declare(strict_types=1);

/*
 * Front controller for the control plane at http://wpdev.test.
 * Every request goes here (see FallbackResource in the vhost).
 */

use Wpdev\Config;
use Wpdev\Db;
use Wpdev\Web\App;
use Wpdev\Web\Session;

require dirname(__DIR__) . '/src/autoload.php';

// PHP built-in server (local test only): let it serve real files such as the CSS.
if (PHP_SAPI === 'cli-server') {
    $requested = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $file = __DIR__ . (is_string($requested) ? $requested : '/');

    if (is_file($file) && basename($file) !== 'index.php') {
        return false;
    }
}

try {
    $config = Config::load(getenv('WPD_DEV_CONFIG') ?: null);
    $pdo = Db::connect($config);

    (new App($config, $pdo, Session::start()))->handle();
} catch (Throwable $e) {
    // Keep the message short: no paths, no database credentials in the browser.
    error_log('wpdev web: ' . $e->getMessage());

    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');

    echo '<!doctype html><html lang="en"><meta charset="utf-8">'
        . '<title>WP Dev</title>'
        . '<h1>WP Dev cannot start</h1>'
        . '<p>The control plane cannot read its config file or reach its database.</p>'
        . '<p>On the server run: <code>sudo /srv/wpdev/bin/wpdev doctor</code>.</p>'
        . '</html>';
}
