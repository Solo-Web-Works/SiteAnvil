<?php

declare(strict_types=1);

namespace SiteAnvil\Web;

use PDO;
use SiteAnvil\Audit;
use SiteAnvil\Backups;
use SiteAnvil\Bulk;
use SiteAnvil\Config;
use SiteAnvil\Instances;
use SiteAnvil\Inventory;
use SiteAnvil\JobQueue;
use SiteAnvil\JobTypes;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Plugins\SitePlugins;
use SiteAnvil\Site\Domain;
use SiteAnvil\Site\PhpSettings;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\Samba;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Support\LogTail;

/**
 * The control plane web app. It runs as www-data, reads the state database and
 * writes job rows. It never touches Apache, MariaDB or the file system itself.
 */
final class App
{
    private const MAX_LOGIN_FAILS = 5;
    private const LOGIN_LOCK_SECONDS = 300;
    private const MAX_POST_BYTES = 65536;
    private const DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly Session $session
    ) {}

    public function handle(): void
    {
        $this->securityHeaders();
        Audit::context($this->session->userName() ?? 'anonymous', $this->clientIp());

        try {
            $this->dispatch();
        } catch (\RuntimeException $e) {
            $this->render('notfound', [
                'title' => 'Action not queued',
                'errorTitle' => 'Action not queued',
                'errorMessage' => $e->getMessage(),
            ], 503);
        }
    }

    /**
     * Route table for every app path.
     *
     * Each row has: pattern (anchored regex), get and post (handler method names,
     * or null), redirect (path used when a request has no handler; {1}, {2} and
     * so on are replaced with the regex groups), back (target for a failed CSRF
     * check when it differs from redirect), auth (a signed-in user is needed),
     * csrf (a POST needs a valid CSRF token), csrfFail (login, logout or page) and
     * page (an anonymous user may return to this path after sign-in).
     *
     * tests/unit-security.php checks the table: every POST route needs CSRF and
     * every route pattern is anchored.
     *
     * @return list<array{pattern: string, get: ?string, post: ?string, redirect: string, back: string, auth: bool, csrf: bool, csrfFail: string, page: bool}>
     */
    public static function routeTable(): array
    {
        $slug = '[a-z][a-z0-9-]{0,30}[a-z0-9]';
        $plugin = '[a-z][a-z0-9-]{0,63}';
        $action = '[a-z][a-z0-9-]{0,31}';

        return [
            ['pattern' => '#^/login$#', 'get' => 'loginForm', 'post' => 'loginPost',
                'redirect' => '/', 'back' => '', 'auth' => false, 'csrf' => true, 'csrfFail' => 'login', 'page' => false],
            ['pattern' => '#^/logout$#', 'get' => null, 'post' => 'logout',
                'redirect' => '/', 'back' => '', 'auth' => false, 'csrf' => true, 'csrfFail' => 'logout', 'page' => false],
            ['pattern' => '#^/$#', 'get' => 'dashboard', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => false],
            ['pattern' => '#^/account/password$#', 'get' => null, 'post' => 'accountPassword',
                'redirect' => '/account', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => '#^/account$#', 'get' => 'account', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => '#^/sites$#', 'get' => null, 'post' => 'siteCreate',
                'redirect' => '/', 'back' => '/sites/new', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => '#^/sites/new$#', 'get' => 'siteNew', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => '#^/bulk$#', 'get' => 'bulkForm', 'post' => 'bulkSubmit',
                'redirect' => '/bulk', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => true],
            ['pattern' => '#^/bulk/(\\d+)\\.json$#', 'get' => 'bulkJson', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => false],
            ['pattern' => '#^/versions$#', 'get' => 'versions', 'post' => 'versionsSubmit',
                'redirect' => '/versions', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => true],
            ['pattern' => '#^/versions\\.json$#', 'get' => 'versionsJson', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => false],
            ['pattern' => '#^/databases$#', 'get' => 'databases', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => '#^/plugins$#', 'get' => 'plugins', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => "#^/plugins/({$plugin})/(enable|disable)$#", 'get' => null, 'post' => 'pluginToggle',
                'redirect' => '/plugins', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/plugins/({$plugin})$#", 'get' => 'pluginShow', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => "#^/sites/({$slug})/plugin/({$plugin})/({$action})$#", 'get' => null, 'post' => 'sitePluginAction',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => '#^/bulk/(\\d+)$#', 'get' => 'bulkShow', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => "#^/sites/({$slug})/delete$#", 'get' => null, 'post' => 'siteDelete',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/sites/({$slug})/backup$#", 'get' => null, 'post' => 'siteBackup',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/sites/({$slug})/restore$#", 'get' => null, 'post' => 'siteRestore',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/sites/({$slug})/(start|stop)$#", 'get' => null, 'post' => 'siteState',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/sites/({$slug})/size$#", 'get' => null, 'post' => 'siteSize',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/sites/({$slug})/php$#", 'get' => null, 'post' => 'sitePhp',
                'redirect' => '/sites/{1}', 'back' => '', 'auth' => true, 'csrf' => true, 'csrfFail' => 'page', 'page' => false],
            ['pattern' => "#^/sites/({$slug})$#", 'get' => 'siteShow', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => '#^/jobs$#', 'get' => 'jobList', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
            ['pattern' => '#^/jobs/(\\d+)\\.json$#', 'get' => 'jobJson', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => false],
            ['pattern' => '#^/jobs/(\\d+)$#', 'get' => 'jobShow', 'post' => null,
                'redirect' => '', 'back' => '', 'auth' => true, 'csrf' => false, 'csrfFail' => '', 'page' => true],
        ];
    }

    private function dispatch(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = $this->path();

        if ($method === 'POST' && $this->postTooLarge()) {
            $this->render('notfound', [
                'title' => 'Request too large',
                'errorTitle' => 'Request too large',
                'errorMessage' => 'The form data is too large. Send less text and try again.',
            ], 413);
            return;
        }

        foreach (self::routeTable() as $route) {
            if (preg_match($route['pattern'], $path, $match) !== 1) {
                continue;
            }

            if ($route['auth'] && $this->currentUserId() === null) {
                if (str_ends_with($path, '.json')) {
                    $this->json(['error' => 'unauthorized'], 401);

                    return;
                }

                // Save only real pages. A missing file, such as /favicon.ico, must
                // not become the page to open after sign-in.
                if ($route['page']) {
                    $this->session->set('intended', $path);
                }

                $this->redirect('/login');
                return;
            }

            $args = [];

            for ($i = 1; $i < count($match); $i++) {
                $args[] = ctype_digit($match[$i]) ? (int) $match[$i] : $match[$i];
            }

            if ($method === 'POST' && $route['post'] !== null) {
                if ($route['csrf'] && !$this->session->checkCsrf($_POST['_token'] ?? null)) {
                    $this->csrfFailed($route, $match);
                    return;
                }

                $handler = $route['post'];
                $this->$handler(...$args);
                return;
            }

            if ($route['get'] !== null) {
                $handler = $route['get'];
                $this->$handler(...$args);
                return;
            }

            if ($route['redirect'] !== '') {
                $this->redirect($this->routePath($route['redirect'], $match));
                return;
            }

            break;
        }

        $this->notFound();
    }

    /**
     * @param array{redirect: string, back: string, csrfFail: string} $route
     * @param array<int, string> $match
     */
    private function csrfFailed(array $route, array $match): void
    {
        if ($route['csrfFail'] === 'login') {
            $this->loginForm('Your session expired. Try again.', 400);
            return;
        }

        $this->session->flash('Your session expired. Try again.', 'error');

        if ($route['csrfFail'] === 'logout') {
            $this->redirect('/');
            return;
        }

        $target = $route['back'] !== '' ? $route['back'] : $route['redirect'];
        $this->redirect($this->routePath($target, $match));
    }

    /**
     * Fill {1}, {2} and so on in a redirect target with regex match groups.
     *
     * @param array<int, string> $match
     */
    private function routePath(string $target, array $match): string
    {
        return (string) preg_replace_callback(
            '/\{(\d+)\}/',
            static fn (array $hit): string => $match[(int) $hit[1]] ?? '',
            $target
        );
    }

    private function securityHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        header("Content-Security-Policy: default-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
    }

    private function postTooLarge(): bool
    {
        $rawLength = $_SERVER['CONTENT_LENGTH'] ?? null;

        if (is_string($rawLength) && ctype_digit($rawLength)) {
            return (int) $rawLength > self::MAX_POST_BYTES;
        }

        // Chunked or missing Content-Length: read the body with a hard cap.
        $input = fopen('php://input', 'rb');

        if ($input === false) {
            return true;
        }

        try {
            $read = stream_get_contents($input, self::MAX_POST_BYTES + 1);

            return is_string($read) && strlen($read) > self::MAX_POST_BYTES;
        } finally {
            fclose($input);
        }
    }

    private function path(): string
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        $path = '/' . trim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private function redirect(string $to, int $status = 303): void
    {
        header('Location: ' . $to, true, $status);
    }

    /** True for app pages that can be opened after sign-in. */
    private function isPage(string $path): bool
    {
        foreach (self::routeTable() as $route) {
            if ($route['page'] && preg_match($route['pattern'], $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /* ---------------------------------------------------------------- login */

    private function loginForm(string $error = '', int $status = 200): void
    {
        if ($this->currentUserId() !== null) {
            $this->redirect('/');
            return;
        }

        $users = new Users($this->pdo);

        $this->render('login', [
            'title' => 'Sign in',
            'error' => $error,
            'hasUsers' => $users->count() > 0,
        ], $status);
    }

    private function loginPost(): void
    {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $lock = $this->loginLock($username, 'login');

        if ($lock !== null) {
            Audit::record('auth.login', $username, 'blocked', 'too many tries');
            $this->loginForm($lock, 429);
            return;
        }

        $users = new Users($this->pdo);
        $user = $username === '' ? null : $users->find($username);
        $hash = $user !== null ? (string) $user['password_hash'] : self::DUMMY_HASH;
        $verified = password_verify($password, $hash);

        if ($user === null || !$verified) {
            $this->recordFailure($username, 'login');
            Audit::record('auth.login', $username, 'error', 'wrong user name or password');
            $this->loginForm('Wrong user name or password.', 401);
            return;
        }

        $this->clearFailures($username, 'login');
        $users->touchLogin((int) $user['id']);
        $this->session->login(
            (int) $user['id'],
            (string) $user['username'],
            (int) ($user['session_version'] ?? 0)
        );
        Audit::context((string) $user['username'], $this->clientIp());
        Audit::record('auth.login', (string) $user['username'], 'ok', 'signed in');
        $this->session->flash('Signed in as ' . $user['username'] . '.', 'ok');

        $intended = $this->session->get('intended');
        $this->session->forget('intended');

        $this->redirect(is_string($intended) && str_starts_with($intended, '/') ? $intended : '/');
    }

    private function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        return substr($ip, 0, 45);
    }

    private function throttleKey(string $username, string $scope): string
    {
        return substr($scope . ':' . strtolower(trim($username)), 0, 128);
    }

    private function loginLock(string $username, string $scope = 'login'): ?string
    {
        $key = $this->throttleKey($username, $scope);

        try {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM login_attempts
                 WHERE username = ? AND ip = ? AND attempted_at >= (NOW() - INTERVAL 300 SECOND)'
            );
            $stmt->execute([$key, $this->clientIp()]);
            $fails = (int) $stmt->fetchColumn();

            if ($fails < self::MAX_LOGIN_FAILS) {
                return null;
            }

            return 'Too many tries. Wait about 5 minute(s).';
        } catch (\Throwable) {
            return $this->sessionLock($scope);
        }
    }

    private function recordFailure(string $username, string $scope): void
    {
        $key = $this->throttleKey($username, $scope);

        try {
            $this->pdo->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')
                ->execute([$key, $this->clientIp()]);

            return;
        } catch (\Throwable) {
            // Fall back to the session when the migration is not applied yet.
        }

        $sessionKey = $scope === 'login' ? 'login_fails' : $scope . '_fails';
        $fails = (int) $this->session->get($sessionKey, 0) + 1;

        if ($fails <= 1) {
            $this->session->set($sessionKey . '_at', time());
        }

        $this->session->set($sessionKey, $fails);
    }

    private function clearFailures(string $username, string $scope): void
    {
        $key = $this->throttleKey($username, $scope);

        try {
            $this->pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND ip = ?')
                ->execute([$key, $this->clientIp()]);
        } catch (\Throwable) {
            // Ignore: the session counter below is also cleared.
        }

        $sessionKey = $scope === 'login' ? 'login_fails' : $scope . '_fails';
        $this->session->forget($sessionKey);
        $this->session->forget($sessionKey . '_at');
    }

    private function sessionLock(string $scope): ?string
    {
        $sessionKey = $scope === 'login' ? 'login_fails' : $scope . '_fails';
        $fails = (int) $this->session->get($sessionKey, 0);
        $since = (int) $this->session->get($sessionKey . '_at', 0);

        if ($fails < self::MAX_LOGIN_FAILS || $since === 0) {
            return null;
        }

        $elapsed = time() - $since;

        if ($elapsed >= self::LOGIN_LOCK_SECONDS) {
            $this->session->forget($sessionKey);
            $this->session->forget($sessionKey . '_at');

            return null;
        }

        return 'Too many tries. Wait about ' . (int) ceil((self::LOGIN_LOCK_SECONDS - $elapsed) / 60) . ' minute(s).';
    }

    private function logout(): void
    {
        Audit::record('auth.logout', $this->session->userName() ?? 'anonymous', 'ok', 'signed out');
        $this->session->logout();
        header('Location: /login', true, 303);
    }

    private function currentUserId(): ?int
    {
        $id = $this->session->userId();

        if ($id === null) {
            return null;
        }

        if ($this->session->expired()) {
            Audit::record('auth.session_expired', $this->session->userName() ?? '', 'ok', 'session expired');
            $this->session->logout();

            return null;
        }

        $user = (new Users($this->pdo))->findById($id);

        if ($user === null || (int) ($user['session_version'] ?? 0) !== $this->session->sessionVersion()) {
            if ($user !== null) {
                Audit::record('auth.session_revoked', (string) $user['username'], 'ok', 'password changed');
            }
            $this->session->logout();

            return null;
        }

        $this->session->touch();

        return $id;
    }

    /* -------------------------------------------------------------- account */

    private function account(): void
    {
        $this->renderAccount();
    }

    /** @param list<string> $errors */
    private function renderAccount(array $errors = [], int $status = 200): void
    {
        $this->render('account', [
            'title' => 'Account',
            'username' => (string) $this->session->userName(),
            'errors' => $errors,
        ], $status);
    }

    private function accountPassword(): void
    {
        $id = $this->currentUserId();
        $user = $id === null ? null : (new Users($this->pdo))->findById($id);

        if ($user === null) {
            $this->session->flash('Your user is gone. Sign in again.', 'error');
            $this->redirect('/login');
            return;
        }

        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        $errors = [];
        $lock = $this->loginLock((string) $user['username'], 'account');

        if ($lock !== null) {
            $this->renderAccount([$lock], 429);
            return;
        }

        if (!password_verify($current, (string) $user['password_hash'])) {
            $errors[] = 'The current password is wrong.';
            $this->recordFailure((string) $user['username'], 'account');
        }

        try {
            $new = Rules::password($new);
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        if ($errors === [] && $new !== $confirm) {
            $errors[] = 'The two new passwords are not the same.';
        }

        if ($errors === [] && hash_equals($current, $new)) {
            $errors[] = 'The new password is the same as the current password.';
        }

        if ($errors !== []) {
            $this->renderAccount($errors, 422);
            return;
        }

        $this->clearFailures((string) $user['username'], 'account');
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $expires = time() + 300;
        $message = (int) $user['id'] . '|' . (string) $user['username'] . '|' . $hash . '|' . $expires;
        $signature = hash_hmac('sha256', $message, $this->config->secret());

                try {
            $jobId = (new JobQueue($this->pdo))->enqueue(JobTypes::SET_PASSWORD, [
                'user_id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'password_hash' => $hash,
                'expires_at' => $expires,
                'signature' => $signature,

            ]);
            Audit::record('auth.password_change', (string) $user['username'], 'queued', 'job #' . $jobId);
        } catch (\Throwable $e) {
            $this->renderAccount(['The password change could not be queued. Try again.'], 500);
            return;
        }

        $this->session->flash('Password change is queued. Use the new password after the worker runs.', 'ok');
        $this->redirect('/account');
    }

    /* ---------------------------------------------------------------- sites */

    private function dashboard(): void
    {
        $sites = (new Instances($this->pdo))->all();
        $queue = new JobQueue($this->pdo);
        $jobs = $queue->recent(10);
        $activity = $queue->activity(30);

        $today = date('Y-m-d');
        $running = 0;
        $newSitesToday = 0;
        $databases = 0;
        $newDbsToday = 0;
        $sslCount = 0;
        $sslOn = PluginManager::get('ssl') !== null && PluginManager::isEnabled('ssl', $this->pdo);
        $sitePlugins = new SitePlugins($this->pdo);

        foreach ($sites as $site) {
            $createdToday = substr((string) ($site['created_at'] ?? ''), 0, 10) === $today;

            if ((string) $site['status'] === Instances::STATUS_RUNNING) {
                $running++;
            }

            if ($createdToday) {
                $newSitesToday++;
            }

            if ((string) ($site['db_name'] ?? '') !== '') {
                $databases++;

                if ($createdToday) {
                    $newDbsToday++;
                }
            }

            if ($sslOn && $sitePlugins->state((int) $site['id'], 'ssl')['enabled']) {
                $sslCount++;
            }
        }

        $this->render('dashboard', [
            'title' => 'Sites',
            'sites' => $sites,
            'jobs' => $jobs,
            'activity' => $activity,
            'stats' => [
                'running' => $running,
                'newSitesToday' => $newSitesToday,
                'databases' => $databases,
                'newDbsToday' => $newDbsToday,
                'ssl' => $sslCount,
                'sslOn' => $sslOn,
            ],
        ]);
    }

    private function siteNew(): void
    {
        $this->render('site_form', [
            'title' => 'New site',
            'errors' => [],
            'values' => [
                'slug' => '',
                'admin_user' => 'admin',
                'admin_email' => '',
                'plugins' => '',
                'php_version' => (string) $this->config->get('sites.php_version'),
            ],
            'suffix' => Domain::suffix($this->config),
        ]);
    }

    private function siteCreate(): void
    {
        $values = [
            'slug' => trim((string) ($_POST['slug'] ?? '')),
            'admin_user' => trim((string) ($_POST['admin_user'] ?? 'admin')),
            'admin_email' => trim((string) ($_POST['admin_email'] ?? '')),
            'plugins' => trim((string) ($_POST['plugins'] ?? '')),
            'php_version' => trim((string) ($_POST['php_version'] ?? $this->config->get('sites.php_version'))),
        ];

        $errors = [];
        $slug = '';
        $adminUser = 'admin';
        $email = null;
        $php = (string) $this->config->get('sites.php_version');
        $plugins = [];

        try {
            $slug = Rules::slug($values['slug']);
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        try {
            $adminUser = Rules::adminUser($values['admin_user']);
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        if ($values['admin_email'] !== '') {
            try {
                $email = Rules::email($values['admin_email']);
            } catch (\RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }

        try {
            $php = Rules::phpVersion($values['php_version']);
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        try {
            $plugins = Rules::plugins($this->splitList($values['plugins']));
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        if ($slug !== '') {
            $queue = new JobQueue($this->pdo);

            if ((new Instances($this->pdo))->find($slug) !== null) {
                $errors[] = "A site named '{$slug}' already exists.";
            } elseif ($queue->hasPendingCreate($slug)) {
                $errors[] = "A create job for '{$slug}' is already queued or running.";
            }
        }

        if ($errors !== []) {
            $this->render('site_form', [
                'title' => 'New site',
                'errors' => $errors,
                'values' => $values,
                'suffix' => Domain::suffix($this->config),
            ], 422);

            return;
        }

        $payload = [
            'slug' => $slug,
            'admin_user' => $adminUser,
            'php_version' => $php,
            'plugins' => $plugins,
        ];

        if ($email !== null) {
            $payload['admin_email'] = $email;
        }

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::CREATE_SITE, $payload);
        $this->session->flash("Create job #{$id} is queued for '{$slug}'. The worker starts it in a moment.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function siteShow(string $slug): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->notFound();

            return;
        }

        $logBase = SitePath::logDir($this->config, $site);
        $samba = null;

        try {
            $samba = [
                'path' => Samba::unc($this->config, $slug),
                'uri' => Samba::uri($this->config, $slug),
            ];
        } catch (\Throwable) {
            // A bad samba.host or samba.share shows a hint on the page.
        }

        $this->render('site_show', [
            'title' => (string) $site['slug'],
            'site' => $site,
            'samba' => $samba,
            'backups' => (new Backups($this->pdo))->forInstance((int) $site['id'], 30),
            'jobs' => (new JobQueue($this->pdo))->forInstance((int) $site['id'], 10),
            'errorLog' => $logBase === '' ? '' : LogTail::read($logBase . '/error.log', $logBase, 80),
            'accessLog' => $logBase === '' ? '' : LogTail::read($logBase . '/access.log', $logBase, 80),
            'phpSettings' => PhpSettings::fromRow($site),
            'pluginPanels' => PluginManager::sitePanels($site, $this->pdo),
        ]);
    }

    /* ------------------------------------------------------------ databases */

    /** The databases page of the database plugin, reachable from the navigation. */
    private function databases(): void
    {
        if (!PluginManager::isEnabled('database', $this->pdo)) {
            $this->session->flash("Plugin 'database' is off. Turn it on first.", 'error');
            $this->redirect('/plugins');
            return;
        }

        $plugin = PluginManager::get('database');

        if ($plugin === null) {
            $this->notFound();
            return;
        }

        try {
            $page = $plugin->webPage((new Instances($this->pdo))->all(), $this->pdo);
        } catch (\Throwable $e) {
            error_log('siteanvil: plugin database page failed: ' . $e->getMessage());
            $this->session->flash("Plugin 'database' page failed to load.", 'error');
            $this->redirect('/plugins');
            return;
        }

        if ($page === null) {
            $this->notFound();
            return;
        }

        $data = is_array($page['data'] ?? null) ? $page['data'] : [];
        $data['title'] = (string) ($page['title'] ?? 'Site databases');
        $this->render((string) $page['template'], $data);
    }

    /* -------------------------------------------------------------- plugins */

    private function plugins(): void
    {
        $rows = [];

        foreach (PluginManager::manifests() as $id => $manifest) {
            $manifest['enabled'] = PluginManager::isEnabled($id, $this->pdo);
            $rows[] = $manifest;
        }

        $this->render('plugins', [
            'title' => 'Plugins',
            'plugins' => $rows,
        ]);
    }

    private function pluginToggle(string $id, string $action): void
    {
        $enable = $action === 'enable';

        if (!isset(PluginManager::manifests()[$id])) {
            $this->session->flash("Plugin '{$id}' does not exist.", 'error');
            $this->redirect('/plugins');
            return;
        }

        PluginManager::setEnabled($id, $enable, $this->pdo);
        Audit::record($enable ? 'plugin.enable' : 'plugin.disable', $id, 'ok');
        $this->session->flash("Plugin '{$id}' is " . ($enable ? 'on' : 'off') . '.', 'ok');
        $this->redirect('/plugins');
    }

    private function pluginShow(string $id): void
    {
        $manifest = PluginManager::manifests()[$id] ?? null;
        $plugin = PluginManager::get($id);

        if ($manifest === null || $plugin === null || empty($manifest['page'])) {
            $this->notFound();
            return;
        }

        if (!PluginManager::isEnabled($id, $this->pdo)) {
            $this->session->flash("Plugin '{$id}' is off. Turn it on first.", 'error');
            $this->redirect('/plugins');
            return;
        }

        $sites = (new Instances($this->pdo))->all();

        try {
            $page = $plugin->webPage($sites, $this->pdo);
        } catch (\Throwable $e) {
            error_log("siteanvil: plugin {$id} page failed: " . $e->getMessage());
            $this->session->flash("Plugin '{$id}' page failed to load.", 'error');
            $this->redirect('/plugins');
            return;
        }

        if ($page === null) {
            $this->notFound();
            return;
        }

        $data = is_array($page['data'] ?? null) ? $page['data'] : [];
        $data['title'] = (string) ($page['title'] ?? $manifest['name']);
        $this->render((string) $page['template'], $data);
    }

    private function sitePluginAction(string $slug, string $pluginId, string $action): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        try {
            $result = PluginManager::siteAction($pluginId, $action, $site, $_POST, $this->pdo);
        } catch (\RuntimeException $e) {
            $this->session->flash($e->getMessage(), 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $job = (string) ($result['job'] ?? '');
        $payload = is_array($result['payload'] ?? null) ? $result['payload'] : [];

        if ($job === '') {
            $this->session->flash('The plugin did not name a job.', 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $id = (new JobQueue($this->pdo))->enqueue($job, $payload, (int) $site['id']);
        $verb = (string) ($result['verb'] ?? ucfirst($action));
        $this->session->flash("{$verb} job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function sitePhp(string $slug): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        $status = (string) $site['status'];

        if ($status !== Instances::STATUS_RUNNING && $status !== Instances::STATUS_STOPPED) {
            $this->session->flash("Site '{$slug}' is busy (status: {$status}). Wait for the current job to end.", 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        try {
            $settings = PhpSettings::parse([
                'memory_limit' => $_POST['memory_limit'] ?? '',
                'max_execution_time' => $_POST['max_execution_time'] ?? '',
                'upload_max_filesize' => $_POST['upload_max_filesize'] ?? '',
                'post_max_size' => $_POST['post_max_size'] ?? '',
            ]);
        } catch (\RuntimeException $e) {
            $this->session->flash($e->getMessage(), 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::SITE_PHP, [
            'slug' => $slug,
            'settings' => $settings,
        ], (int) $site['id']);

        $this->session->flash("PHP settings job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function siteState(string $slug, string $action): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        $status = (string) $site['status'];

        if ($status !== Instances::STATUS_RUNNING && $status !== Instances::STATUS_STOPPED) {
            $this->session->flash("Site '{$slug}' is busy (status: {$status}). Wait for the current job to end.", 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        if ($action === 'stop' && $status === Instances::STATUS_STOPPED) {
            $this->session->flash("Site '{$slug}' is already stopped.", 'ok');
            $this->redirect('/sites/' . $slug);
            return;
        }

        if ($action === 'start' && $status === Instances::STATUS_RUNNING) {
            $this->session->flash("Site '{$slug}' is already running.", 'ok');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::SITE_STATE, [
            'slug' => $slug,
            'action' => $action,
        ], (int) $site['id']);

        $verb = $action === 'start' ? 'Start' : 'Stop';
        $this->session->flash("{$verb} job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function siteSize(string $slug): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::MEASURE_SITE, ['slug' => $slug], (int) $site['id']);

        $this->session->flash("Size job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function siteDelete(string $slug): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        if (($_POST['confirm'] ?? '') !== 'yes') {
            $this->session->flash('Tick the confirm box to delete a site.', 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $keepFiles = !empty($_POST['keep_files']);
        $keepDb = !empty($_POST['keep_db']);

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::DELETE_SITE, [
            'slug' => $slug,
            'keep_files' => $keepFiles,
            'keep_db' => $keepDb,
        ]);

        $this->session->flash("Delete job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function siteBackup(string $slug): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::BACKUP_SITE, ['slug' => $slug], (int) $site['id']);

        $this->session->flash("Backup job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    private function siteRestore(string $slug): void
    {
        $site = (new Instances($this->pdo))->find($slug);

        if ($site === null) {
            $this->session->flash("Site '{$slug}' does not exist.", 'error');
            $this->redirect('/');
            return;
        }

        if (($_POST['confirm'] ?? '') !== 'yes') {
            $this->session->flash('Tick the confirm box to restore a backup.', 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $backupId = (int) ($_POST['backup_id'] ?? 0);
        $backup = $backupId > 0 ? (new Backups($this->pdo))->find($backupId) : null;

        if ($backup === null || (int) $backup['instance_id'] !== (int) $site['id']) {
            $this->session->flash('That backup does not belong to this site.', 'error');
            $this->redirect('/sites/' . $slug);
            return;
        }

        $as = trim((string) ($_POST['as'] ?? ''));
        $payload = ['slug' => $slug, 'backup_id' => $backupId];

        if ($as !== '') {
            try {
                $as = Rules::slug($as);
            } catch (\RuntimeException $e) {
                $this->session->flash($e->getMessage(), 'error');
                $this->redirect('/sites/' . $slug);
                return;
            }

            if ($as !== $slug) {
                if ((new Instances($this->pdo))->find($as) !== null) {
                    $this->session->flash("A site named '{$as}' already exists.", 'error');
                    $this->redirect('/sites/' . $slug);
                    return;
                }

                $payload['as'] = $as;
            }
        }

        $id = (new JobQueue($this->pdo))->enqueue(JobTypes::RESTORE_SITE, $payload, (int) $site['id']);

        $this->session->flash("Restore job #{$id} is queued for '{$slug}'.", 'ok');
        $this->redirect('/jobs/' . $id);
    }

    /* ----------------------------------------------------------------- bulk */

    /**
     * @param list<string> $errors
     * @param array{kind: string, action: string, items: string, sites: list<string>} $values
     */
    private function bulkForm(array $errors = [], array $values = [], int $status = 200): void
    {
        $allSites = (new Instances($this->pdo))->all();
        $sites = array_values(array_filter(
            $allSites,
            static fn (array $site): bool => (string) $site['status'] === Instances::STATUS_RUNNING
        ));
        $stateSites = array_values(array_filter(
            $allSites,
            static fn (array $site): bool => in_array((string) $site['status'], [Instances::STATUS_RUNNING, Instances::STATUS_STOPPED], true)
        ));

        if ($values === []) {
            $values = ['kind' => 'plugin', 'action' => 'install', 'items' => '', 'sites' => []];
        }

        $this->render('bulk_form', [
            'title' => 'Bulk actions',
            'sites' => $sites,
            'stateSites' => $stateSites,
            'errors' => $errors,
            'values' => $values,
            'runs' => (new Bulk($this->pdo))->recentRuns(10),
        ], $status);
    }

    private function bulkSubmit(): void
    {
        $values = [
            'kind' => trim((string) ($_POST['kind'] ?? 'plugin')),
            'action' => trim((string) ($_POST['action'] ?? '')),
            'items' => trim((string) ($_POST['items'] ?? '')),
            'sites' => array_values(array_filter((array) ($_POST['sites'] ?? []), 'is_string')),
        ];

        $errors = [];
        $kind = 'plugin';
        $action = '';
        $items = [];
        $sites = [];

        try {
            $kind = Rules::bulkKind($values['kind']);
        } catch (\RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        if ($errors === []) {
            try {
                $action = Rules::action($kind, $values['action']);
            } catch (\RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }

        if ($errors === [] && $kind !== 'site') {
            try {
                $items = Rules::items($kind, $this->splitList($values['items']));

                if ($items === []) {
                    $errors[] = 'Give at least one ' . $kind . ' name.';
                } elseif (count($items) > Bulk::MAX_ITEMS) {
                    $errors[] = 'Use at most ' . Bulk::MAX_ITEMS . ' ' . $kind . 's in one run.';
                }
            } catch (\RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }

        if ($values['sites'] === []) {
            $errors[] = 'Choose at least one site.';
        } elseif (count($values['sites']) > Bulk::MAX_SITES) {
            $errors[] = 'Choose at most ' . Bulk::MAX_SITES . ' sites in one run.';
        } else {
            $instances = new Instances($this->pdo);

            foreach (array_values(array_unique($values['sites'])) as $slug) {
                $site = $instances->find($slug);

                if ($site === null) {
                    $errors[] = "Site '{$slug}' does not exist.";
                    continue;
                }

                $status = (string) $site['status'];

                if ($kind === 'site') {
                    if ($status !== Instances::STATUS_RUNNING && $status !== Instances::STATUS_STOPPED) {
                        $errors[] = "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end.";
                        continue;
                    }
                } elseif ($status !== Instances::STATUS_RUNNING) {
                    $errors[] = "Site '{$slug}' is not running (status: {$status}).";
                    continue;
                }

                $sites[] = $slug;
            }
        }

        if ($errors !== []) {
            $this->bulkForm($errors, $values, 422);
            return;
        }

        try {
            $runId = (new Bulk($this->pdo))->queue($kind, $action, $items, $sites);
        } catch (\RuntimeException $e) {
            $this->bulkForm([$e->getMessage()], $values, 422);
            return;
        }

        $count = count($sites);
        $this->session->flash("Bulk run #{$runId} is queued: {$count} job(s), one per site.", 'ok');
        $this->redirect('/bulk/' . $runId);
    }

    private function bulkShow(int $id): void
    {
        $bulk = new Bulk($this->pdo);
        $run = $bulk->findRun($id);

        if ($run === null) {
            $this->notFound();
            return;
        }

        $items = json_decode((string) $run['items'], true);
        $items = is_array($items) ? array_values(array_map('strval', $items)) : [];

        $this->render('bulk_show', [
            'title' => 'Bulk run #' . $id,
            'run' => $run,
            'items' => $items,
            'groups' => $bulk->grouped($id),
            'polling' => !$bulk->isFinished($id),
        ]);
    }

    private function bulkJson(int $id): void
    {
        $bulk = new Bulk($this->pdo);

        if ($bulk->findRun($id) === null) {
            $this->json(['error' => 'not found'], 404);
            return;
        }

        $this->json([
            'id' => $id,
            'finished' => $bulk->isFinished($id),
        ]);
    }

    /* ------------------------------------------------------------- versions */

    private function versions(): void
    {
        $inventory = new Inventory($this->pdo);
        $sites = array_values(array_filter(
            (new Instances($this->pdo))->all(),
            static fn (array $site): bool => (string) $site['status'] === Instances::STATUS_RUNNING
        ));

        $onlyUpdates = ($_GET['updates'] ?? '') === '1';
        $all = $inventory->byItem(false);
        $items = $onlyUpdates ? $inventory->byItem(true) : $all;

        $scannedSites = [];
        $plugins = 0;
        $themes = 0;
        $updates = 0;

        foreach ($all as $item) {
            if ($item['kind'] === 'theme') {
                $themes++;
            } else {
                $plugins++;
            }

            foreach ($item['sites'] as $row) {
                $scannedSites[$row['site']] = true;

                if ($row['update']) {
                    $updates++;
                }
            }
        }

        $coreActive = $this->coreActive();
        $coreRows = [];
        $coreUpdates = 0;

        if ($coreActive) {
            $sitePlugins = new SitePlugins($this->pdo);

            foreach ((new Instances($this->pdo))->all() as $site) {
                $data = $sitePlugins->state((int) $site['id'], 'core')['data'];
                $checked = $data !== [];
                $update = !empty($data['update']);

                if ($onlyUpdates && !$update) {
                    continue;
                }

                if ($update) {
                    $coreUpdates++;
                }

                $coreRows[] = [
                    'slug' => (string) $site['slug'],
                    'checked' => $checked,
                    'version' => (string) ($data['version'] ?? ''),
                    'latest' => (string) ($data['latest'] ?? ''),
                    'update' => $update,
                    'checked_at' => (string) ($data['checked_at'] ?? ''),
                ];
            }
        }

        $this->render('versions', [
            'title' => 'Plugin and theme versions',
            'sites' => $sites,
            'items' => $items,
            'onlyUpdates' => $onlyUpdates,
            'coreActive' => $coreActive,
            'coreRows' => $coreRows,
            'polling' => $inventory->hasPending() || ($coreActive && $inventory->hasPendingCore()),
            'counts' => [
                'sites' => count($scannedSites),
                'plugins' => $plugins,
                'themes' => $themes,
                'updates' => $updates,
                'coreUpdates' => $coreUpdates,
            ],
        ]);
    }

    private function versionsSubmit(): void
    {
        $selected = array_values(array_filter((array) ($_POST['sites'] ?? []), 'is_string'));

        if ($selected === []) {
            $this->session->flash('Choose at least one site to scan.', 'error');
            $this->redirect('/versions');
            return;
        }

        try {
            $ids = (new Inventory($this->pdo))->queue($selected);
        } catch (\RuntimeException $e) {
            $this->session->flash($e->getMessage(), 'error');
            $this->redirect('/versions');
            return;
        }

        if ($this->coreActive()) {
            $instances = new Instances($this->pdo);
            $queue = new JobQueue($this->pdo);

            foreach (array_keys($ids) as $slug) {
                $site = $instances->find($slug);

                if ($site !== null) {
                    $queue->enqueue(JobTypes::CORE_MANAGE, ['slug' => $slug, 'action' => 'check'], (int) $site['id']);
                }
            }
        }

        $this->session->flash('Version scan queued for ' . count($ids) . ' site(s).', 'ok');
        $this->redirect('/versions');
    }

    private function versionsJson(): void
    {
        $inventory = new Inventory($this->pdo);

        $this->json([
            'finished' => !$inventory->hasPending() && !($this->coreActive() && $inventory->hasPendingCore()),
        ]);
    }

    /** True when the core plugin is installed and on. */
    private function coreActive(): bool
    {
        return PluginManager::isEnabled('core', $this->pdo) && PluginManager::get('core') !== null;
    }

    /* ----------------------------------------------------------------- jobs */

    private function jobList(): void
    {
        $this->render('jobs', [
            'title' => 'Jobs',
            'jobs' => (new JobQueue($this->pdo))->recent(50),
        ]);
    }

    private function jobShow(int $id): void
    {
        $job = (new JobQueue($this->pdo))->find($id);

        if ($job === null) {
            $this->notFound();

            return;
        }

        $instance = null;
        if (!empty($job['instance_id'])) {
            $instance = (new Instances($this->pdo))->findById((int) $job['instance_id']);
        }

        $status = (string) $job['status'];

        $this->render('job_show', [
            'title' => 'Job #' . $id,
            'job' => $job,
            'instance' => $instance,
            'log' => $this->jobLog($job),
            'polling' => JobTypes::isActive($status),
        ]);
    }

    private function jobJson(int $id): void
    {
        $job = (new JobQueue($this->pdo))->find($id);

        if ($job === null) {
            $this->json(['error' => 'not found'], 404);

            return;
        }

        $status = (string) $job['status'];

        $this->json([
            'id' => (int) $job['id'],
            'type' => (string) $job['type'],
            'status' => $status,
            'finished' => JobTypes::isFinished($status),
            'error' => $job['error'],
            'log' => $this->jobLog($job),
        ]);
    }

    /** @param array<string, mixed> $job */
    private function jobLog(array $job): string
    {
        $path = isset($job['log_path']) ? (string) $job['log_path'] : '';

        // log_path is only set when the job ends. Read the expected file while it runs.
        if ($path === '' && isset($job['id'])) {
            $path = $this->logDir() . '/jobs/' . (int) $job['id'] . '.log';
        }

        return LogTail::read($path, $this->logDir() . '/jobs', 300);
    }

    private function logDir(): string
    {
        return rtrim((string) $this->config->get('paths.logs'), '/');
    }

    /* --------------------------------------------------------------- output */

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data = [], int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');

        $data['view'] = $view;
        $data['flashes'] = $this->session->takeFlashes();
        $data['currentUser'] = $this->session->userName();
        $data['csrf'] = $this->session->csrf();
        $data['version'] = Config::VERSION;
        $data['logDir'] = $this->logDir();
        $data['navSites'] = [];
        $data['navSiteCount'] = 0;
        $data['navSslEnabled'] = false;
        $data['serverHost'] = gethostname() ?: 'server';
        $data['serverPhp'] = (string) $this->config->get('sites.php_version');

        if ($data['currentUser'] !== null) {
            try {
                $navSites = (new Instances($this->pdo))->all();
                $data['navSites'] = $navSites;
                $data['navSiteCount'] = count($navSites);
                $data['navSslEnabled'] = PluginManager::get('ssl') !== null
                    && PluginManager::isEnabled('ssl', $this->pdo);
            } catch (\Throwable) {
                // The page still renders when the navigation data cannot be read.
            }
        }

        extract($data, EXTR_SKIP);

        require Config::root() . '/views/layout.php';
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function notFound(): void
    {
        $this->render('notfound', ['title' => 'Not found'], 404);
    }

    /** @return list<string> */
    private function splitList(string $text): array
    {
        $parts = preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : array_values($parts);
    }
}
