<?php

declare(strict_types=1);

namespace SiteAnvil\Web;

/**
 * Session state for the control plane: login, CSRF token and flash messages.
 */
final class Session
{
    /** Minutes without a request before the session ends. */
    public const IDLE_SECONDS = 1800;
    /** Hours after sign-in before the session ends. */
    public const ABSOLUTE_SECONDS = 28800;

    public static function start(): self
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            session_name('siteanvil_session');
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }

        return new self();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function userId(): ?int
    {
        $id = $_SESSION['user_id'] ?? null;

        if (is_int($id)) {
            return $id;
        }

        return is_numeric($id) ? (int) $id : null;
    }

    public function userName(): ?string
    {
        $name = $_SESSION['username'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    public function login(int $id, string $name, int $version = 0): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $id;
        $_SESSION['username'] = $name;
        $_SESSION['session_version'] = $version;
        $_SESSION['login_at'] = time();
        $_SESSION['last_seen'] = time();
        // Rotate the CSRF token on every new sign-in.
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    /** Version of the user record at sign-in. A password change increases it. */
    public function sessionVersion(): int
    {
        $value = $_SESSION['session_version'] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    public function touch(): void
    {
        $_SESSION['last_seen'] = time();
    }

    /** True when the session passed the idle time or absolute time. */
    public function expired(?int $now = null): bool
    {
        $login = $_SESSION['login_at'] ?? null;
        $seen = $_SESSION['last_seen'] ?? null;

        if (!is_numeric($login) || !is_numeric($seen)) {
            // A session made before this check must sign in again.
            return $this->userId() !== null;
        }

        return self::timedOut((int) $login, (int) $seen, $now);
    }

    public static function timedOut(int $loginAt, int $lastSeen, ?int $now = null): bool
    {
        $now ??= time();

        return ($now - $lastSeen) > self::IDLE_SECONDS || ($now - $loginAt) > self::ABSOLUTE_SECONDS;
    }

    public function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => 'Lax',
            ]);
        }

        session_destroy();
    }

    public function csrf(): string
    {
        $token = $_SESSION['csrf'] ?? null;

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $_SESSION['csrf'] = $token;
        }

        return $token;
    }

    public function checkCsrf(mixed $token): bool
    {
        $known = $_SESSION['csrf'] ?? null;

        return is_string($token) && is_string($known) && $known !== '' && hash_equals($known, $token);
    }

    public function flash(string $message, string $type = 'ok'): void
    {
        if (!isset($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
            $_SESSION['flash'] = [];
        }

        $_SESSION['flash'][] = ['message' => $message, 'type' => $type];
    }

    /** @return list<array{message: string, type: string}> */
    public function takeFlashes(): array
    {
        $items = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);

        if (!is_array($items)) {
            return [];
        }

        $out = [];

        foreach ($items as $item) {
            if (is_array($item) && isset($item['message'])) {
                $out[] = [
                    'message' => (string) $item['message'],
                    'type' => (string) ($item['type'] ?? 'ok'),
                ];
            }
        }

        return $out;
    }
}
