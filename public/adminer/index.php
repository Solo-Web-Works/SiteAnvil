<?php

declare(strict_types=1);

/*
 * Adminer wrapper for SiteAnvil.
 *
 * The browser must have a SiteAnvil login. Opening a site database requires a POST
 * from the Databases page with the control-plane CSRF token. Adminer itself is
 * not reachable without this wrapper.
 */

use SiteAnvil\Audit;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Support\Release;
use SiteAnvil\Web\Session;
use SiteAnvil\Web\Users;

$root = dirname(__DIR__, 2);

require $root . '/src/autoload.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Pragma: no-cache');

$session = Session::start();
$userId = $session->userId();

if ($userId === null) {
    session_write_close();
    header('Location: /login', true, 303);
    exit;
}

$adminerFile = $root . '/vendor/adminer/adminer-' . Release::ADMINER_VERSION . '.php';

/** Stop with a short message page. No paths and no secrets go to the browser. */
$fail = static function (int $status, string $heading, string $message): never {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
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
    session_write_close();
    $fail(500, 'SiteAnvil cannot start', 'The control plane cannot read its config file or reach its database.');
}

$userRow = (new Users($pdo))->findById($userId);

if ($userRow === null
    || $session->expired()
    || (int) ($userRow['session_version'] ?? 0) !== $session->sessionVersion()) {
    $session->logout();
    header('Location: /login', true, 303);
    exit;
}

$session->touch();

if (!PluginManager::isEnabled('database', $pdo)) {
    session_write_close();
    header('Location: /plugins', true, 303);
    exit;
}

$adminerHash = is_file($adminerFile) ? @hash_file('sha256', $adminerFile) : false;

if (!is_string($adminerHash) || !hash_equals(Release::ADMINER_SHA256, $adminerHash)) {
    session_write_close();
    $fail(
        503,
        'Adminer is not installed or failed the checksum check',
        'Run sudo bash install/install.sh on the server, then reload this page.'
    );
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$isFile = isset($_GET['file']);

if ($isFile) {
    $file = is_string($_GET['file'] ?? null) ? $_GET['file'] : '';

    if (str_contains($file, '..')
        || preg_match('#^[A-Za-z0-9_./-]+\.(css|js|png|gif|svg|ico|woff2?|ttf|eot)$#i', $file) !== 1) {
        session_write_close();
                    $fail(400, 'Bad file request', 'That Adminer asset name is not allowed.');
    }
}

$siteSlug = '';
$csrfOk = false;

if ($method === 'POST' && isset($_POST['site'])) {
    if (!$session->checkCsrf($_POST['_token'] ?? null)) {
        session_write_close();
        $fail(400, 'Your session expired', 'Reload the Databases page and try again.');
    }

    $siteSlug = is_string($_POST['site']) ? trim($_POST['site']) : '';
    $csrfOk = true;
} elseif (is_string($_GET['site'] ?? null)) {
    $siteSlug = trim($_GET['site']);
}

$hasLogin = isset($_GET['username']);
$autoLogin = $csrfOk && $siteSlug !== '';

// Close the control-plane session before Adminer uses its own session.
session_write_close();

if (!$isFile) {
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    session_name('adminer_sid');
    $adminerCookie = $_COOKIE['adminer_sid'] ?? '';

    if (is_string($adminerCookie) && preg_match('/^[A-Za-z0-9,-]{22,128}$/', $adminerCookie) === 1) {
        session_id($adminerCookie);
    } else {
        session_id('');
    }

    $sessionPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/adminer/'), PHP_URL_PATH);
    $sessionPath = is_string($sessionPath) ? rtrim($sessionPath, '/') . '/' : '/adminer/';
    session_cache_limiter('');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $sessionPath,
        'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
    $adminerSession = !empty($_SESSION['siteanvil_site']);

    if ($siteSlug === '') {
        if (!$adminerSession) {
            session_write_close();

            // Adminer sends its own navigation requests without our site parameter.
            // Without the session mark set at auto-login they are not allowed.
            if ($hasLogin || isset($_GET['server'])) {
                $fail(403, 'Open Adminer from the Databases page', 'Use the Open in Adminer button so the request carries a CSRF token.');
            }

            header('Location: /databases', true, 303);
            exit;
        }
    } else {
        if (preg_match('/^[a-z][a-z0-9-]{0,30}[a-z0-9]$/', $siteSlug) !== 1) {
            session_write_close();
            $fail(404, 'Site not found', 'That site name is not valid.');
        }

        $site = (new Instances($pdo))->find($siteSlug);

        if ($site === null) {
            session_write_close();
            $fail(404, 'Site not found', 'That site is not managed by SiteAnvil.');
        }

        if (!$autoLogin && !$adminerSession) {
            session_write_close();
            $fail(403, 'Open Adminer from the Databases page', 'Use the Open in Adminer button so the request carries a CSRF token.');
        }

        if ($autoLogin) {
            $actor = (string) $userRow['username'];
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $throttleKey = 'adminer:' . strtolower($actor);
            $recent = 0;

            try {
                $stmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM login_attempts
                     WHERE username = ? AND ip = ? AND attempted_at >= (NOW() - INTERVAL 300 SECOND)'
                );
                $stmt->execute([$throttleKey, $ip]);
                $recent = (int) $stmt->fetchColumn();
            } catch (\Throwable) {
                $recent = 0;
            }

            if ($recent >= 30) {
                session_write_close();
                Audit::record('adminer.open', $siteSlug, 'blocked', 'too many opens', $actor, $ip);
                $fail(429, 'Too many tries', 'Wait about 5 minute(s), then open Adminer again.');
            }

            try {
                $pdo->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')->execute([$throttleKey, $ip]);
                $pdo->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 300 SECOND)');
            } catch (\Throwable) {
                // The open still works when the throttle table is missing.
            }

            Audit::record('adminer.open', $siteSlug, 'ok', 'auto-login', $actor, $ip);
            $_POST['auth'] = [
                'driver' => 'server',
                'server' => 'localhost',
                'username' => (string) $site['db_user'],
                'password' => (string) $site['db_pass'],
                'db' => (string) $site['db_name'],
            ];
        }
    }

    if ($autoLogin) {
        // New automatic sign-in: clear old Adminer session data, rotate the ID,
        // mark the session for follow-up requests and set the CSRF token Adminer 6
        // checks on a login POST. SiteAnvil already checked its own CSRF token
        // before it set $_POST['auth'].
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['siteanvil_site'] = $siteSlug;
        $tokenSeed = bin2hex(random_bytes(16));
        $_SESSION['token'] = $tokenSeed;
        $tokenKey = bin2hex(random_bytes(16));
        $_POST['token'] = bin2hex($tokenKey ^ $tokenSeed) . ':' . $tokenKey;
    }

    session_write_close();
}

if (!isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
    $_SERVER['HTTP_SEC_FETCH_SITE'] = '';
}

require $adminerFile;
