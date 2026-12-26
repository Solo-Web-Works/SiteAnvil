<?php

declare(strict_types=1);

/*
 * AdminerEvo wrapper for SiteAnvil.
 *
 * The browser must have a SiteAnvil login. With ?site=<slug> the wrapper reads
 * the site database login from the state database and signs in to AdminerEvo.
 * AdminerEvo itself is not reachable without this wrapper.
 */

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Web\Session;

$root = dirname(__DIR__, 2);

require $root . '/src/autoload.php';

$session = Session::start();
$userId = $session->userId();
// AdminerEvo starts a session of its own (adminer_sid), so close ours first.
session_write_close();

if ($userId === null) {
    header('Location: /login', true, 303);
    exit;
}

$adminerFile = $root . '/vendor/adminerevo/adminer-4.8.4.php';

/** Stop with a short message page. No paths and no secrets go to the browser. */
$fail = static function (int $status, string $heading, string $message): never {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>SiteAnvil — ' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</title>'
        . '<h1>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h1>'
        . '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p><a href="/databases">Back to Databases</a></p></html>';
    exit;
};

try {
    $config = Config::load(getenv('SITEANVIL_CONFIG') ?: null);
    $pdo = Db::connect($config);
} catch (\Throwable $e) {
    error_log('siteanvil adminer: ' . $e->getMessage());
    $fail(500, 'SiteAnvil cannot start', 'The control plane cannot read its config file or reach its database.');
}

if (!PluginManager::isEnabled('database', $pdo)) {
    header('Location: /plugins', true, 303);
    exit;
}

if (!is_file($adminerFile)) {
    $fail(
        503,
        'AdminerEvo is not installed',
        'Run sudo bash install/install.sh on the server, then reload this page.'
    );
}

$siteSlug = is_string($_GET['site'] ?? null) ? $_GET['site'] : '';
$hasLogin = isset($_GET['username']);
$isFile = isset($_GET['file']);

// AdminerEvo asks for its CSS, JavaScript and images with ?file=....
// Let those requests through to its own file handler. It runs before its session code.
if (!$isFile) {
    if ($siteSlug === '') {
        if (!$hasLogin) {
            header('Location: /databases', true, 303);
            exit;
        }
    } elseif (!$hasLogin) {
        // First hit from the Databases page: sign in to this site's database.
        if (preg_match('/^[a-z0-9-]{1,64}$/', $siteSlug) !== 1) {
            $fail(404, 'Site not found', 'That site name is not valid.');
        }

        $site = (new Instances($pdo))->find($siteSlug);

        if ($site === null) {
            $fail(404, 'Site not found', 'That site is not managed by SiteAnvil.');
        }

        $_POST['auth'] = [
            'driver' => 'server',
            'server' => 'localhost',
            'username' => (string) $site['db_user'],
            'password' => (string) $site['db_pass'],
            'db' => (string) $site['db_name'],
        ];
    }

    // AdminerEvo uses its own PHP session (adminer_sid). PHP keeps SID defined after
    // our session, so AdminerEvo would not start one. Start it here instead.
    $_SESSION = [];
    $sessionPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/adminer/'), PHP_URL_PATH);
    $sessionPath = is_string($sessionPath) ? rtrim($sessionPath, '/') . '/' : '/adminer/';
    session_name('adminer_sid');
    $incoming = $_COOKIE['adminer_sid'] ?? '';
    if (is_string($incoming) && preg_match('/^[A-Za-z0-9,-]{1,128}$/', $incoming) === 1) {
        session_id($incoming);
    } else {
        session_id('');
    }
    session_cache_limiter('');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $sessionPath,
        'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require $adminerFile;
