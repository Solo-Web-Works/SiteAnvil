<?php

declare(strict_types=1);

/*
 * Unit checks for security helpers. No database, no network, no root.
 * Run: php tests/unit-security.php
 */

use SiteAnvil\Config;
use SiteAnvil\Site\Hosts;
use SiteAnvil\Site\Meta;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\SiteUser;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;
use SiteAnvil\Support\Release;
use SiteAnvil\Web\Session;

require dirname(__DIR__) . '/src/autoload.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        echo "ok   {$name}\n";
    } else {
        $failed++;
        echo "FAIL {$name}\n";
    }
}

function throws(callable $fn): bool
{
    try {
        $fn();
    } catch (\Throwable) {
        return true;
    }

    return false;
}

/** @param list<string> $paths */
function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        removeTree($path . '/' . $item);
    }

    @rmdir($path);
}

$tmp = '/tmp/siteanvil-unit-' . getmypid();
removeTree($tmp);
mkdir($tmp . '/www/blog/logs', 0750, true);
mkdir($tmp . '/www/blog-old', 0750, true);
$config = new Config([
    'paths' => ['webroot' => $tmp . '/www'],
    'owner' => ['user' => 'www-data', 'group' => 'www-data'],
    'app' => ['secret' => 'unit-test-secret'],
]);

try {
    // Rules: slug, PHP version, domain and template values.
    foreach (['blog', 'ab', 'a-b', 'site-1', str_repeat('a', 32)] as $slug) {
        check("slug accepted: {$slug}", Rules::slug($slug) === $slug);
    }
    foreach (['', 'a', 'A', '-a', 'a-', 'a_b', 'a/b', 'a..b', str_repeat('a', 33)] as $slug) {
        check('slug rejected: ' . $slug, throws(static fn () => Rules::slug($slug)));
    }

    foreach (['8.5', '8.3', '7.4'] as $version) {
        check("PHP version accepted: {$version}", Rules::phpVersion($version) === $version);
    }
    foreach (["8.5\nuser=root", '8.5;evil', '8.5 ', str_repeat('8', 20)] as $version) {
        check('PHP version rejected: ' . addcslashes($version, "\n"), throws(static fn () => Rules::phpVersion($version)));
    }

    foreach (['blog.test', 'a-b.example.com'] as $domain) {
        check("domain accepted: {$domain}", Rules::domain($domain) === $domain);
    }
    foreach (["blog.test\nRequire all granted", '-bad.test', 'bad..test', 'blog.test;x', ''] as $domain) {
        check('domain rejected: ' . addcslashes($domain, "\n"), throws(static fn () => Rules::domain($domain)));
    }

    check('template value accepted', Rules::templateValue('x', '8.5') === '8.5');
    foreach (["a\nb", 'a"b', "a'b", "a\0b"] as $value) {
        check('template value rejected: ' . addcslashes($value, "\n\0"), throws(static fn () => Rules::templateValue('x', $value)));
    }

    // Redact: commands, result arrays and error text.
    $cmd = Redact::command(['wp', 'config', 'create', '--dbname=wp_blog', '--dbpass=TOPSECRET', '--dbuser=wp_blog']);
    check('redact hides --dbpass= in command', !str_contains($cmd, 'TOPSECRET') && str_contains($cmd, '--dbpass=***'));
    $cmd2 = Redact::command(['wp', 'config', 'set', 'DB_PASSWORD', 'TOPSECRET']);
    check('redact hides DB_PASSWORD value in command', !str_contains($cmd2, 'TOPSECRET') && str_contains($cmd2, '***'));

    $result = Redact::result([
        'slug' => 'blog',
        'admin_password' => 'TOPSECRET',
        'db_pass' => 'TOPSECRET',
        'nested' => ['password_hash' => 'HASH', 'note' => '--secret=TOPSECRET'],
    ]);
    $encoded = json_encode($result);
    check('redact removes secret keys from result', is_string($encoded) && !str_contains($encoded, 'TOPSECRET') && !str_contains($encoded, 'HASH'));
    check('redact masks secret flags in text', !str_contains(Redact::text('failed --dbpass=TOPSECRET now'), 'TOPSECRET'));
    check('redact masks password assignments', !str_contains(Redact::text("password = TOPSECRET\n"), 'TOPSECRET'));

    // Per-site user names.
    $name = SiteUser::name('blog');
    check('site user name format', preg_match('/^sa-[a-z0-9-]{1,19}-[a-f0-9]{8}$/', $name) === 1);
    check('site user name fits 32 chars', strlen($name) <= 32);
    check('site user name stable', SiteUser::name('blog') === $name);
    check('site user name differs by slug', SiteUser::name('blog') !== SiteUser::name('blog-old'));
    $long = SiteUser::name(str_repeat('a', 32));
    check('long slug site user fits 32 chars', strlen($long) <= 32 && str_starts_with($long, 'sa-'));

    // Config secret.
    check('config secret comes from app.secret', $config->secret() === 'unit-test-secret');
    $fallback = new Config(['db' => ['pass' => 'dbpass']], '/tmp/x.php');
    check('config secret fallback is non-empty', $fallback->secret() !== '');

    // Site path containment.
    check('site path resolves', SitePath::resolve($config, ['slug' => 'blog', 'path' => $tmp . '/www/blog']) === $tmp . '/www/blog');
    check('site path missing is allowed when not required', SitePath::resolve($config, ['slug' => 'missing'], false) === $tmp . '/www/missing');
    check('site path missing is rejected when required', throws(static fn () => SitePath::resolve($config, ['slug' => 'missing'])));
    check('stored path mismatch is rejected', throws(static fn () => SitePath::resolve($config, ['slug' => 'blog', 'path' => $tmp . '/www/blog-old'])));
    check('stored path traversal is rejected', throws(static fn () => SitePath::resolve($config, ['slug' => 'blog', 'path' => $tmp . '/www/blog/../blog-old'])));

    symlink($tmp . '/www/blog-old', $tmp . '/www/link');
    check('site path symlink is rejected', throws(static fn () => SitePath::resolve($config, ['slug' => 'link'])));
    check('create path symlink is rejected', throws(static fn () => SitePath::forCreate($config, 'link')));

    symlink($tmp . '/www/blog-old', $tmp . '/www/blog/logs-link');
    check('logDir rejects a symlinked logs folder', SitePath::logDir($config, ['slug' => 'blog', 'path' => $tmp . '/www/blog']) === $tmp . '/www/blog/logs');
    check('logDir rejects a symlinked site', SitePath::logDir($config, ['slug' => 'link']) === '');
    unlink($tmp . '/www/blog/logs-link');
    symlink($tmp . '/www/blog-old', $tmp . '/www/blog/logs2');
    rename($tmp . '/www/blog/logs', $tmp . '/www/blog/logs-real');
    symlink($tmp . '/www/blog-old', $tmp . '/www/blog/logs');
    check('logDir returns empty for symlink logs', SitePath::logDir($config, ['slug' => 'blog', 'path' => $tmp . '/www/blog']) === '');
    unlink($tmp . '/www/blog/logs');
    rename($tmp . '/www/blog/logs-real', $tmp . '/www/blog/logs');

    file_put_contents($tmp . '/www/blog/a.txt', 'x');
    symlink($tmp . '/www/blog/a.txt', $tmp . '/www/blog/a-link.txt');
    check('isFileInside accepts a real file', SitePath::isFileInside($tmp . '/www/blog/a.txt', $tmp . '/www/blog'));
    check('isFileInside rejects a symlink', !SitePath::isFileInside($tmp . '/www/blog/a-link.txt', $tmp . '/www/blog'));
    check('isFileInside rejects a file outside', !SitePath::isFileInside($tmp . '/www/blog/../blog-old/a.txt', $tmp . '/www/blog', false));
    check('isFileInside rejects an outside path', !SitePath::isFileInside($tmp . '/www/outside.txt', $tmp . '/www/blog', false));
    mkdir($tmp . '/www/blog/tree');
    symlink('/etc/passwd', $tmp . '/www/blog/tree/passwd');
    check('assertTreeSafe rejects a symlink', throws(static fn () => SitePath::assertTreeSafe($tmp . '/www/blog/tree')));
    unlink($tmp . '/www/blog/tree/passwd');

    // Meta write must not follow a symlink.
    $victim = $tmp . '/victim.txt';
    file_put_contents($victim, 'keep');
    symlink($victim, $tmp . '/www/blog/.siteanvil.json');
    Meta::write('blog', 'blog.test', '8.5', 'wp_blog', $tmp . '/www/blog');
    check('Meta does not write through a symlink', file_get_contents($victim) === 'keep');
    check('Meta replaces the symlink with a real file', !is_link($tmp . '/www/blog/.siteanvil.json') && is_file($tmp . '/www/blog/.siteanvil.json'));
    @chmod($tmp . '/www/blog/.siteanvil.json', 0660);

    // Hosts marker boundary and lock.
    $hostsFile = $tmp . '/hosts';
    file_put_contents($hostsFile, "127.0.0.1 localhost\n");
    $hosts = new Hosts($hostsFile);
    check('hosts add blog', $hosts->add('blog.test', 'blog'));
    check('hosts add blog-old', $hosts->add('old.test', 'blog-old'));
    check('hosts remove blog', $hosts->remove('blog'));
    $hostsText = (string) file_get_contents($hostsFile);
    check('hosts keeps blog-old line', str_contains($hostsText, 'old.test # siteanvil:blog-old'));
    check('hosts removes only blog line', !str_contains($hostsText, 'blog.test # siteanvil:blog') && substr_count($hostsText, 'siteanvil:blog') === 1);
    check('hosts has old domain', $hosts->has('old.test'));
    check('hosts does not have removed domain', !$hosts->has('blog.test'));

    // Process output cap and timeout redaction.
    $big = Process::run(['/usr/bin/php', '-r', 'echo str_repeat("x", 2000000);'], null, [], 30);
    check('Process caps output', strlen($big->stdout) <= 1048576 + 32 && str_contains($big->stdout, '[output truncated]'));
    $timeoutMessage = '';
    try {
        Process::run(['/bin/sh', '-c', 'sleep 5', '--dbpass=TIMEOUTSECRET'], null, [], 1);
    } catch (\Throwable $e) {
        $timeoutMessage = $e->getMessage();
    }
    check('Process timeout names the timeout', str_contains($timeoutMessage, 'timed out'));
    check('Process timeout redacts secrets', $timeoutMessage !== '' && !str_contains($timeoutMessage, 'TIMEOUTSECRET'));

    // Logger permissions.
    $log = new Logger($tmp . '/logs/job.log', false);
    $log->info('hello');
    check('Logger directory mode is 0750', (fileperms($tmp . '/logs') & 0777) === 0750);
    check('Logger file mode is 0640', (fileperms($tmp . '/logs/job.log') & 0777) === 0640);
    unset($log);

    // Pinned third-party releases.
    check('WP-CLI pin has a sha256', preg_match('/^[a-f0-9]{64}$/', Release::WP_CLI_SHA256) === 1);
    check('WP-CLI URL matches the pinned version', str_contains(Release::WP_CLI_URL, '/v' . Release::WP_CLI_VERSION . '/'));
    check('Adminer pin has a sha256', preg_match('/^[a-f0-9]{64}$/', Release::ADMINER_SHA256) === 1);
    check('Adminer URL matches the pinned version', str_contains(Release::ADMINER_URL, '/v' . Release::ADMINER_VERSION . '/'));
    $pinFile = $tmp . '/pin.bin';
    file_put_contents($pinFile, 'pin');
    check('Release sha256Matches accepts the matching hash', Release::sha256Matches($pinFile, (string) hash_file('sha256', $pinFile)));
    check('Release sha256Matches rejects a wrong hash', !Release::sha256Matches($pinFile, str_repeat('0', 64)));

    // WP-CLI must match the pinned hash before it runs.
    $fakeWp = $tmp . '/fake-wp';
    file_put_contents($fakeWp, "#!/bin/sh\nexit 0\n");
    chmod($fakeWp, 0755);
    $badWpConfig = new Config([
        'paths' => ['wp_cli' => $fakeWp, 'wp_cli_sha256' => str_repeat('a', 64)],
        'owner' => ['user' => 'www-data', 'group' => 'www-data'],
    ]);
    $wpLog = new Logger($tmp . '/wplog/job.log', false);
    check('Wp rejects a checksum mismatch', throws(static fn () => Wp::run($badWpConfig, $wpLog, $tmp . '/www/blog', ['core', 'version'])));
    unset($wpLog);

    // Vhost templates ignore .htaccess overrides and keep fixed rewrite rules.
    $siteTemplate = (string) file_get_contents(dirname(__DIR__) . '/etc/apache/site.conf.tpl');
    $sslTemplate = (string) file_get_contents(dirname(__DIR__) . '/etc/apache/site-ssl.conf.tpl');
    check('site vhost ignores .htaccess', str_contains($siteTemplate, 'AllowOverride None') && !str_contains($siteTemplate, 'AllowOverride All'));
    check('site HTTPS vhost ignores .htaccess', str_contains($sslTemplate, 'AllowOverride None') && !str_contains($sslTemplate, 'AllowOverride All'));
    check('site vhost has fixed permalink rewrite', str_contains($siteTemplate, 'RewriteRule . /index.php [L]'));
    $controlTemplate = (string) file_get_contents(dirname(__DIR__) . '/etc/apache/siteanvil.test.conf');
    check('control vhost redirects HTTP to HTTPS', str_contains($controlTemplate, 'Redirect permanent / https://siteanvil.test/'));
    check('control vhost uses TLS and HSTS', str_contains($controlTemplate, 'SSLEngine on') && str_contains($controlTemplate, 'Strict-Transport-Security'));
    check('control vhost limits POST bodies to 64 KB', str_contains($controlTemplate, 'LimitRequestBody 65536'));
    check('control vhost allows larger Adminer imports', preg_match('#<Directory /srv/siteanvil/public/adminer>\s+LimitRequestBody 536870912#', $controlTemplate) === 1);
    $installer = (string) file_get_contents(dirname(__DIR__) . '/install/install.sh');
    check('installer copies the runtime whitelist only', str_contains($installer, 'for item in bin src views public plugins sql etc systemd install licenses; do') && !str_contains($installer, 'rsync'));
    check('installer uses the shared release pins', str_contains($installer, 'src/Support/Release.php') && str_contains($installer, 'vendor/adminer'));
    check('installer creates the control-plane certificate', str_contains($installer, 'subjectAltName=DNS:siteanvil.test'));

    // Session idle and absolute time limits.
    $now = 1_000_000;
    check('Session allows an active session', !Session::timedOut($now - 60, $now - 60, $now));
    check('Session ends after the idle limit', Session::timedOut($now - 100, $now - Session::IDLE_SECONDS - 1, $now));
    check('Session ends after the absolute limit', Session::timedOut($now - Session::ABSOLUTE_SECONDS - 1, $now - 1, $now));

    // Backup limits have safe defaults.
    $defaults = new Config([]);
    check('backup max per site default is positive', (int) $defaults->get('backups.max_per_site') > 0);
    check('backup free space default is positive', (int) $defaults->get('backups.min_free_mb') > 0);
    check('scan lookup budget is bounded', \SiteAnvil\Repo::MAX_LOOKUPS_PER_SCAN > 0 && \SiteAnvil\Repo::MAX_LOOKUPS_PER_SCAN <= 50);
    check('audit migration exists', is_file(dirname(__DIR__) . '/sql/010_audit_log.sql'));
    check('session version migration exists', is_file(dirname(__DIR__) . '/sql/011_session_version.sql'));
    $installerGrant = (string) file_get_contents(dirname(__DIR__) . '/install/install.sh');
    check('installer grants audit insert to the web user', str_contains($installerGrant, 'GRANT INSERT ON siteanvil.audit_log'));

    // Config example keeps the same keys as the defaults.
    $example = require dirname(__DIR__) . '/config/config.example.php';
    $configDefaults = new Config([]);
    $drift = [];

    foreach (['db', 'paths', 'web', 'owner', 'sites', 'backups', 'fpm', 'ssl', 'app'] as $section) {
        $values = is_array($example[$section] ?? null) ? $example[$section] : [];
        $defaultsSection = is_array($configDefaults->get($section)) ? $configDefaults->get($section) : [];

        foreach (array_keys($values) as $key) {
            if ($configDefaults->get($section . '.' . $key, '__missing__') === '__missing__') {
                $drift[] = $section . '.' . $key;
            }
        }

        foreach (array_keys($defaultsSection) as $key) {
            if (!array_key_exists($key, $values)) {
                $drift[] = $section . '.' . $key;
            }
        }
    }

    check('config example keys match the defaults', $drift === []);

    // A broken plugin hook must not stop doctor checks.
    $brokenDir = dirname(__DIR__) . '/plugins/zzboundary';
    removeTree($brokenDir);
    mkdir($brokenDir, 0750, true);
    file_put_contents(
        $brokenDir . '/plugin.json',
        '{"id":"zzboundary","name":"Boundary Test","class":"SiteAnvil\\\\Plugins\\\\Zzboundary\\\\Boundary"}'
    );
    file_put_contents(
        $brokenDir . '/Boundary.php',
        "<?php\ndeclare(strict_types=1);\nnamespace SiteAnvil\\Plugins\\Zzboundary;\n"
            . "use SiteAnvil\\Config;\nuse SiteAnvil\\Plugins\\BasePlugin;\n"
            . "final class Boundary extends BasePlugin { public function doctorChecks(Config \$config): array { throw new \\RuntimeException('broken hook'); } }\n"
    );
    \SiteAnvil\Plugins\PluginManager::reset();
    try {
        $rows = \SiteAnvil\Plugins\PluginManager::doctorChecks(new Config([]));
    } finally {
        removeTree($brokenDir);
        \SiteAnvil\Plugins\PluginManager::reset();
    }
    $brokenRow = null;
    foreach ($rows as $row) {
        if (($row[0] ?? '') === 'plugin zzboundary') {
            $brokenRow = $row;
        }
    }
    check('broken plugin doctor hook becomes a warning row', is_array($brokenRow) && ($brokenRow[1] ?? '') === 'warn' && str_contains((string) ($brokenRow[2] ?? ''), 'broken hook'));

    // A plugin folder with a bad manifest is reported by doctor.
    $badDir = dirname(__DIR__) . '/plugins/zzbadmanifest';
    removeTree($badDir);
    mkdir($badDir, 0750, true);
    file_put_contents($badDir . '/plugin.json', '{bad json');
    \SiteAnvil\Plugins\PluginManager::reset();
    try {
        $rows = \SiteAnvil\Plugins\PluginManager::doctorChecks(new Config([]));
    } finally {
        removeTree($badDir);
        \SiteAnvil\Plugins\PluginManager::reset();
    }
    $problemFound = false;
    foreach ($rows as $row) {
        if (($row[1] ?? '') === 'warn' && str_contains((string) ($row[2] ?? ''), 'zzbadmanifest')) {
            $problemFound = true;
        }
    }
    check('invalid plugin manifest is a doctor warning', $problemFound);

    // Route table: every POST handler needs CSRF and a failure target, and every
    // pattern is anchored. isPage() uses the page flag from the same table.
    $routes = \SiteAnvil\Web\App::routeTable();
    $badRoutes = [];
    $postRouteCount = 0;

    foreach ($routes as $route) {
        if (!str_starts_with($route['pattern'], '#^') || !str_ends_with($route['pattern'], '$#')) {
            $badRoutes[] = 'pattern ' . $route['pattern'];
        }

        if ($route['post'] === null) {
            continue;
        }

        $postRouteCount++;

        if (!$route['csrf']) {
            $badRoutes[] = 'csrf ' . $route['post'];
        }

        if ($route['csrfFail'] === 'page' && $route['redirect'] === '' && $route['back'] === '') {
            $badRoutes[] = 'target ' . $route['post'];
        }
    }

    check('route table lists the POST handlers', $postRouteCount >= 12);
    check('every POST route requires CSRF and has a failure target', $badRoutes === []);
    check('unused settings table is dropped by a migration', is_file(dirname(__DIR__) . '/sql/012_drop_settings.sql'));
    check('unused Db::server() is removed', !method_exists(\SiteAnvil\Db::class, 'server'));

    // Adminer pins come from Release.
    require_once dirname(__DIR__) . '/plugins/database/Database.php';
    check('Adminer hash constant matches Release', \SiteAnvil\Plugins\Database\Database::ADMINER_SHA256 === Release::ADMINER_SHA256);
    check('Adminer version constant matches Release', \SiteAnvil\Plugins\Database\Database::ADMINER_VERSION === Release::ADMINER_VERSION);
    check('Adminer plugin points at vendor/adminer', str_contains(\SiteAnvil\Plugins\Database\Database::adminerFile(), '/vendor/adminer/adminer-' . Release::ADMINER_VERSION . '.php'));
} finally {
    removeTree($tmp);
    removeTree(dirname(__DIR__) . '/plugins/zzboundary');
}

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
