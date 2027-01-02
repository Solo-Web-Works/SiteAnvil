<?php

declare(strict_types=1);

/*
 * Unit checks for security helpers. No database, no network, no root.
 * Run: php tests/unit-security.php
 */

use SiteAnvil\Config;
use SiteAnvil\Instances;
use SiteAnvil\JobTypes;
use SiteAnvil\Ops\Payload;
use SiteAnvil\Ops\Registry;
use SiteAnvil\Ops\SiteRollback;
use SiteAnvil\Plugins\PluginCli;
use SiteAnvil\Site\Domain;
use SiteAnvil\Site\Hosts;
use SiteAnvil\Site\Mdns;
use SiteAnvil\Site\Meta;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\Samba;
use SiteAnvil\Site\SiteFiles;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\SiteUser;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\AtomicFile;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;
use SiteAnvil\Support\Release;
use SiteAnvil\Support\Retention;
use SiteAnvil\Support\Text;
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

    // mDNS: new sites use .local, mDNS off falls back to .test, names and command.
    $mdnsConfig = new Config([
        'web' => ['base_url' => 'https://dash.local'],
        'mdns' => ['publish' => $tmp . '/fake-publish', 'ip' => $tmp . '/fake-ip', 'interval' => 1],
        'sites' => ['domain_suffix' => 'test'],
    ]);
    check('new site domain uses the mDNS .local suffix by default', Domain::for($mdnsConfig, 'blog') === 'blog.local');
    check('new site domain uses .test when mDNS is off', Domain::for(new Config(['mdns' => ['enabled' => false]]), 'blog') === 'blog.test');
    check('custom mDNS suffix is accepted', Domain::for(new Config(['mdns' => ['suffix' => 'dev.local']]), 'blog') === 'blog.dev.local');
    check('mDNS suffix outside .local is rejected', throws(static fn () => Domain::suffix(new Config(['mdns' => ['suffix' => 'example.com']]))));

    $mdns = new Mdns($mdnsConfig);
    $names = $mdns->names([
        ['domain' => 'shop.local', 'status' => 'running'],
        ['domain' => 'blog.local', 'status' => 'running'],
        ['domain' => 'stopped.local', 'status' => 'stopped'],
        ['domain' => 'old.test', 'status' => 'running'],
        ['domain' => "bad\n.local", 'status' => 'running'],
    ]);
    check('mDNS names cover the dashboard and running .local sites only', $names === ['blog.local', 'dash.local', 'shop.local']);
    check(
        'mDNS command publishes the name without a reverse entry',
        $mdns->command('blog.local', '192.0.2.10') === [$tmp . '/fake-publish', '-a', '-R', 'blog.local', '192.0.2.10']
    );
    check('mDNS command rejects a bad address', throws(static fn () => $mdns->command('blog.local', 'not-an-ip')));

    $fakeIp = $tmp . '/fake-ip';
    file_put_contents($fakeIp, "#!/bin/sh\necho '1.1.1.1 via 192.0.2.1 dev eth0 src 192.0.2.10 uid 0'\n");
    chmod($fakeIp, 0755);
    check('mDNS address reads the default-route source', $mdns->address() === '192.0.2.10');

    $sambaDefault = new Config([]);
    check('Samba path defaults to siteanvil.local/web/<slug>', Samba::unc($sambaDefault, 'blog') === '\\\\siteanvil.local\\web\\blog');
    check('Samba open link uses the smb scheme', Samba::uri($sambaDefault, 'blog') === 'smb://siteanvil.local/web/blog');
    $sambaCustom = new Config(['samba' => ['host' => 'files.example', 'share' => 'sites']]);
    check(
        'Samba host and share are configurable',
        Samba::unc($sambaCustom, 'shop') === '\\\\files.example\\sites\\shop'
            && Samba::uri($sambaCustom, 'shop') === 'smb://files.example/sites/shop'
    );
    check(
        'Samba share link encodes spaces',
        Samba::uri(new Config(['samba' => ['share' => 'web sites']]), 'blog') === 'smb://siteanvil.local/web%20sites/blog'
    );
    check('Samba rejects a bad host', throws(static fn () => Samba::host(new Config(['samba' => ['host' => 'bad host']]))));
    check('Samba rejects a share with a slash', throws(static fn () => Samba::share(new Config(['samba' => ['share' => 'web/x']]))));

    $pubLog = $tmp . '/pub.log';
    $fakePublish = $tmp . '/fake-publish';
    $publisher = "#!/bin/sh\n"
        . "LOG='{$pubLog}'\n"
        . "echo \"start \$*\" >> \"\$LOG\"\n"
        . "trap 'echo \"stop \$*\" >> \"\$LOG\"; exit 0' TERM\n"
        . "while :; do sleep 0.1; done\n";
    file_put_contents($fakePublish, $publisher);
    chmod($fakePublish, 0755);
    $waitPub = static function (callable $done) use ($pubLog): string {
        $text = '';
        for ($i = 0; $i < 60; $i++) {
            $text = is_file($pubLog) ? (string) file_get_contents($pubLog) : '';
            if ($done($text)) {
                break;
            }
            usleep(50000);
        }
        return $text;
    };
    $mdns->reconcile(['blog.local', 'dash.local'], '192.0.2.10');
    $logText = $waitPub(static fn (string $text): bool => substr_count($text, 'start ') >= 2);
    check(
        'mDNS reconcile starts one publisher per name with the same address',
        str_contains($logText, 'start -a -R blog.local 192.0.2.10')
            && str_contains($logText, 'start -a -R dash.local 192.0.2.10')
    );
    $mdns->reconcile(['blog.local'], '192.0.2.10');
    $logText = $waitPub(static fn (string $text): bool => str_contains($text, 'stop -a -R dash.local 192.0.2.10'));
    check('mDNS reconcile stops a removed site name', str_contains($logText, 'stop -a -R dash.local 192.0.2.10'));
    $mdns->stopAll();
    $mdnsRestart = new Mdns($mdnsConfig);
    $mdnsRestart->reconcile(['blog.local', 'dash.local'], '192.0.2.10');
    $logText = $waitPub(static fn (string $text): bool => substr_count($text, 'start ') >= 4);
    check('mDNS reconcile starts names again after a restart', substr_count($logText, 'start ') >= 4);
    $mdnsRestart->stopAll();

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
    check('control vhost redirects the .local name to HTTPS', str_contains($controlTemplate, 'Redirect permanent / https://siteanvil.local/'));
    check(
        'control vhost serves the .local dashboard name and keeps .test',
        str_contains($controlTemplate, 'ServerName siteanvil.local') && str_contains($controlTemplate, 'ServerAlias siteanvil.test')
    );
    check('control vhost uses TLS and HSTS', str_contains($controlTemplate, 'SSLEngine on') && str_contains($controlTemplate, 'Strict-Transport-Security'));
    check('control vhost limits POST bodies to 64 KB', str_contains($controlTemplate, 'LimitRequestBody 65536'));
    check(
        'control vhost keeps the control plane on mod_php',
        str_contains($controlTemplate, '<FilesMatch \.php$>')
            && str_contains($controlTemplate, 'SetHandler application/x-httpd-php')
    );
    check('control vhost allows larger Adminer imports', preg_match('#<Directory /srv/siteanvil/public/adminer>\s+LimitRequestBody 536870912#', $controlTemplate) === 1);
    check(
        'control vhost sets Adminer PHP upload and POST limits to 512M',
        str_contains($controlTemplate, 'php_admin_value upload_max_filesize 512M')
            && str_contains($controlTemplate, 'php_admin_value post_max_size 512M')
    );
    $installer = (string) file_get_contents(dirname(__DIR__) . '/install/install.sh');
    check(
        'installer turns off the global PHP-FPM Apache handler',
        str_contains($installer, 'a2disconf "php${PHP_VER}-fpm"')
    );
    check('installer copies the runtime whitelist only', str_contains($installer, 'for item in bin src views public plugins sql etc systemd install licenses; do') && !str_contains($installer, 'rsync'));
    check('installer uses the shared release pins', str_contains($installer, 'src/Support/Release.php') && str_contains($installer, 'vendor/adminer'));
    check(
        'installer creates the control-plane certificate for both names',
        str_contains($installer, 'subjectAltName=DNS:siteanvil.local,DNS:siteanvil.test')
    );
    check(
        'installer installs and starts the mDNS publisher',
        str_contains($installer, 'avahi-daemon avahi-utils') && str_contains($installer, 'siteanvil-mdns.service')
    );
    check('installer adds the .local dashboard hosts line', str_contains($installer, '127.0.0.1 siteanvil.local # siteanvil'));
    check(
        'installer makes the service logs root-only',
        str_contains($installer, 'for service_log in worker.log mdns.log; do')
            && str_contains($installer, 'chmod 0600 "$LOG_DIR/$service_log"')
    );
    $mdnsUnit = (string) @file_get_contents(dirname(__DIR__) . '/systemd/siteanvil-mdns.service');
    check('mDNS service runs the mdns command as root', str_contains($mdnsUnit, 'siteanvil mdns') && str_contains($mdnsUnit, 'User=root'));
    check(
        'mDNS service starts on boot and restarts after failure',
        str_contains($mdnsUnit, 'WantedBy=multi-user.target') && str_contains($mdnsUnit, 'Restart=on-failure')
    );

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
    check('audit table is dropped by a migration', is_file(dirname(__DIR__) . '/sql/013_drop_audit_table.sql'));
    check('session version migration exists', is_file(dirname(__DIR__) . '/sql/011_session_version.sql'));
    $installerGrant = (string) file_get_contents(dirname(__DIR__) . '/install/install.sh');
    check('installer no longer grants audit rows to the web database user', !str_contains($installerGrant, 'GRANT INSERT ON siteanvil.audit_log'));
    check(
        'installer creates the audit log file for appends by root and the web user',
        str_contains($installerGrant, 'touch "$LOG_DIR/audit.log"')
            && str_contains($installerGrant, 'chown root:www-data "$LOG_DIR/audit.log"')
            && str_contains($installerGrant, 'chmod 0660 "$LOG_DIR/audit.log"')
    );
    $auditSource = (string) file_get_contents(dirname(__DIR__) . '/src/Audit.php');
    check(
        'Audit writes locked JSON lines, not database rows',
        !str_contains($auditSource, 'INSERT INTO audit_log')
            && str_contains($auditSource, 'json_encode(')
            && str_contains($auditSource, 'flock(')
    );
    new Config(['paths' => ['logs' => $tmp . '/audit-logs']]);
    \SiteAnvil\Audit::context('tester', '127.0.0.1');
    \SiteAnvil\Audit::record('unit.check', 'target', 'ok', "line one\nline two");
    $auditRows = is_file($tmp . '/audit-logs/audit.log') ? file($tmp . '/audit-logs/audit.log', FILE_IGNORE_NEW_LINES) : [];
    $auditRow = $auditRows === [] ? [] : json_decode((string) $auditRows[0], true);
    check(
        'Audit appends one JSON line with actor, ip, action, target, result and detail',
        is_array($auditRow)
            && ($auditRow['actor'] ?? '') === 'tester'
            && ($auditRow['ip'] ?? '') === '127.0.0.1'
            && ($auditRow['action'] ?? '') === 'unit.check'
            && ($auditRow['target'] ?? '') === 'target'
            && ($auditRow['result'] ?? '') === 'ok'
            && ($auditRow['detail'] ?? '') === 'line one line two'
    );

    // Config example sets only the required values; all other keys come from Config::DEFAULTS.
    $example = require dirname(__DIR__) . '/config/config.example.php';
    $configDefaults = new Config([]);
    $drift = [];

    foreach ($example as $section => $values) {
        if (!is_array($values) || !is_array($configDefaults->get($section, null))) {
            $drift[] = (string) $section;
            continue;
        }

        foreach (array_keys($values) as $key) {
            if ($configDefaults->get($section . '.' . $key, '__missing__') === '__missing__') {
                $drift[] = $section . '.' . $key;
            }
        }
    }

    check('config example sets only keys that have defaults', $drift === []);
    check(
        'config example has only the two placeholders',
        array_keys($example) === ['db', 'app']
            && array_keys($example['db'] ?? []) === ['pass']
            && array_keys($example['app'] ?? []) === ['secret']
    );
    $merged = new Config($example);
    check(
        'config example keeps the built-in defaults',
        $merged->get('paths.webroot') === '/var/www/html' && $merged->get('sites.php_version') === '8.5'
    );

    // AtomicFile replaces a file or a symlink in one move and sets its mode.
    $atomicDir = $tmp . '/atomic';
    mkdir($atomicDir, 0750, true);
    $atomicTarget = $atomicDir . '/target.txt';
    file_put_contents($atomicTarget, 'keep');
    $atomicLink = $atomicDir . '/link.txt';
    symlink($atomicTarget, $atomicLink);
    AtomicFile::write($atomicLink, 'new-value', 0600);
    check(
        'AtomicFile replaces the link and keeps the target',
        is_file($atomicLink) && !is_link($atomicLink)
            && file_get_contents($atomicLink) === 'new-value'
            && file_get_contents($atomicTarget) === 'keep'
    );
    check('AtomicFile sets the requested mode', (fileperms($atomicLink) & 0777) === 0600);
    $atomicPlain = $atomicDir . '/plain.conf';
    AtomicFile::write($atomicPlain, "first\n", 0640);
    AtomicFile::write($atomicPlain, "second\n", 0640);
    check(
        'AtomicFile replaces the whole file',
        file_get_contents($atomicPlain) === "second\n" && (fileperms($atomicPlain) & 0777) === 0640
    );
    check('AtomicFile leaves no temporary files', glob($atomicDir . '/.*.tmp-*') === []);
    AtomicFile::restore($atomicPlain, null, 0640);
    check('AtomicFile restore removes a new file', !file_exists($atomicPlain));
    AtomicFile::write($atomicPlain, 'keep-old', 0640);
    AtomicFile::restore($atomicPlain, 'old', 0640);
    check('AtomicFile restore puts old contents back', file_get_contents($atomicPlain) === 'old');

    // Shared site guards replace repeated messages in operations and plugins.
    check('idle site accepted as running', !throws(static fn () => Instances::assertIdle(['slug' => 'blog', 'status' => 'running'])));
    check('idle site accepted as stopped', !throws(static fn () => Instances::assertIdle(['slug' => 'blog', 'status' => 'stopped'])));
    $busyMessage = '';
    try {
        Instances::assertIdle(['slug' => 'blog', 'status' => 'creating']);
    } catch (\RuntimeException $e) {
        $busyMessage = $e->getMessage();
    }
    check('busy site is refused with the shared message', $busyMessage === "Site 'blog' is busy (status: creating). Wait for the current job to end.");
    $notRunningMessage = '';
    try {
        Instances::assertRunning(['slug' => 'blog', 'status' => 'stopped']);
    } catch (\RuntimeException $e) {
        $notRunningMessage = $e->getMessage();
    }
    check('stopped site is refused for running-only work', $notRunningMessage === "Site 'blog' is not running (status: stopped).");
    check('Instances has the shared site finder', method_exists(Instances::class, 'findOrFail'));

    $opsRepeats = [];
    foreach (glob(dirname(__DIR__) . '/src/Ops/*.php') ?: [] as $opFile) {
        $opSource = (string) file_get_contents($opFile);
        if (str_contains($opSource, 'is not managed by siteanvil') || str_contains($opSource, 'is busy (status:')) {
            $opsRepeats[] = basename($opFile);
        }
    }
    check('operations use the shared site guards', $opsRepeats === []);

    // Shared job waiter and atomic write helpers replace local copies.
    $coreSource = (string) file_get_contents(dirname(__DIR__) . '/plugins/core/Core.php');
    $sslSource = (string) file_get_contents(dirname(__DIR__) . '/plugins/ssl/Ssl.php');
    $kernelSource = (string) file_get_contents(dirname(__DIR__) . '/src/Cli/Kernel.php');
    check(
        'CLI and plugins use the shared job waiter',
        str_contains($coreSource, 'JobWaiter::wait') && str_contains($sslSource, 'JobWaiter::wait')
            && str_contains($kernelSource, 'JobWaiter::wait')
            && !str_contains($kernelSource, 'function waitForJob')
            && !str_contains($coreSource, 'function wait(') && !str_contains($sslSource, 'function wait(')
    );
    $apacheSource = (string) file_get_contents(dirname(__DIR__) . '/src/Site/Apache.php');
    $fpmSource = (string) file_get_contents(dirname(__DIR__) . '/src/Site/Fpm.php');
    $metaSource = (string) file_get_contents(dirname(__DIR__) . '/src/Site/Meta.php');
    check(
        'vhost, pool and metadata writes are atomic',
        str_contains($apacheSource, 'AtomicFile::write') && str_contains($apacheSource, 'AtomicFile::restore')
            && str_contains($fpmSource, 'AtomicFile::write') && str_contains($fpmSource, 'AtomicFile::restore')
            && str_contains($metaSource, 'AtomicFile::write')
    );
    $restoreSource = (string) file_get_contents(dirname(__DIR__) . '/src/Ops/RestoreSite.php');
    $backupSource = (string) file_get_contents(dirname(__DIR__) . '/src/Ops/BackupSite.php');
    $processSource = (string) file_get_contents(dirname(__DIR__) . '/src/Support/Process.php');
    check(
        'restore unpacks into a private folder, not beside the backup',
        str_contains($restoreSource, "'gzip', '-dc'") && !str_contains($restoreSource, "'-dkf'")
    );
    check(
        'backup removes files after a failed step',
        str_contains($backupSource, '@unlink($dump);') && str_contains($backupSource, '@unlink($target);')
    );
    check(
        'Process docs describe the real limits',
        !str_contains($processSource, 'shell injection is not possible')
            && str_contains($processSource, 'does not make the command safe')
    );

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
    $adminerSource = (string) file_get_contents(dirname(__DIR__) . '/public/adminer/index.php');
    check(
        'Adminer open is rate limited by user and IP',
        str_contains($adminerSource, 'login_attempts')
            && str_contains($adminerSource, 'too many opens')
            && str_contains($adminerSource, '$recent >= 30')
    );

    // Job type and status constants share one source with the allowlist and labels.
    $coreTypes = [
        JobTypes::PING, JobTypes::CREATE_SITE, JobTypes::DELETE_SITE, JobTypes::BACKUP_SITE,
        JobTypes::RESTORE_SITE, JobTypes::PLUGIN_MANAGE, JobTypes::THEME_MANAGE, JobTypes::SCAN_SITE,
        JobTypes::SITE_STATE, JobTypes::SITE_PHP, JobTypes::MEASURE_SITE, JobTypes::SET_PASSWORD,
    ];
    $registryKeys = array_keys(Registry::ALLOWED);
    sort($coreTypes);
    sort($registryKeys);
    check('job type constants match the operation allowlist', $coreTypes === $registryKeys);
    check(
        'job labels cover core and plugin types',
        JobTypes::label(JobTypes::CREATE_SITE) === 'Site created'
            && JobTypes::label(JobTypes::CORE_MANAGE) === 'WordPress core update'
            && JobTypes::label(JobTypes::SSL_MANAGE) === 'SSL certificate changed'
    );
    check(
        'job status helpers use the central statuses',
        JobTypes::isActive('queued') && JobTypes::isActive('running') && !JobTypes::isActive('ok')
            && JobTypes::isFinished('ok') && JobTypes::isFinished('error') && !JobTypes::isFinished('running')
    );
    check(
        'dashboard view uses the central job labels',
        str_contains((string) file_get_contents(dirname(__DIR__) . '/views/dashboard.php'), 'JobTypes::label')
    );

    // The shared payload guard runs in Registry::make before any operation.
    check(
        'payload guard accepts a normal operation payload',
        !throws(static fn () => Payload::guard(JobTypes::CREATE_SITE, ['slug' => 'blog', 'plugins' => ['akismet'], 'admin_user' => 'admin']))
    );
    check(
        'payload guard rejects control characters',
        throws(static fn () => Payload::guard(JobTypes::CREATE_SITE, ['slug' => "blog\nuser"]))
    );
    check(
        'payload guard rejects a long string',
        throws(static fn () => Payload::guard(JobTypes::PING, ['message' => str_repeat('a', 2000)]))
    );
    check(
        'payload guard rejects deep nesting',
        throws(static fn () => Payload::guard(JobTypes::PING, ['message' => [['a' => ['b' => 'c']]]]))
    );
    check(
        'Registry::make runs the shared payload guard',
        throws(static fn () => Registry::make(JobTypes::PING, ['message' => "bad\n"]))
    );

    // One rollback helper and one ownership rule for operations and plugins.
    $createSource = (string) file_get_contents(dirname(__DIR__) . '/src/Ops/CreateSite.php');
    $restoreSourceAll = (string) file_get_contents(dirname(__DIR__) . '/src/Ops/RestoreSite.php');
    check(
        'create and restore share one rollback helper',
        !str_contains($createSource, 'function rollback(')
            && !str_contains($restoreSourceAll, 'function rollback(')
            && str_contains($createSource, 'SiteRollback::run(')
            && str_contains($restoreSourceAll, 'SiteRollback::run(')
            && method_exists(SiteRollback::class, 'run')
    );
    check(
        'site create refuses a name or hosts collision before work starts',
        str_contains($createSource, 'already exists. Delete it first')
            && str_contains($createSource, '$hosts->has($domain)')
    );
    check(
        'restore as new uses the mDNS suffix and rewrites the old URL',
        str_contains($restoreSourceAll, '$domain = Domain::for($config, $asSlug)')
            && str_contains($restoreSourceAll, 'replaceDomain($config, $log, $path, (string) $source[\'domain\'], $domain)')
    );
    $chownRepeats = [];
    $opFiles = array_merge(glob(dirname(__DIR__) . '/src/Ops/*.php') ?: [], glob(dirname(__DIR__) . '/plugins/*/Ops/*.php') ?: []);
    foreach ($opFiles as $opFile) {
        if (str_contains((string) file_get_contents($opFile), 'Wp::chown(')) {
            $chownRepeats[] = basename($opFile);
        }
    }
    check('operations do not call Wp::chown directly', $chownRepeats === [] && method_exists(SiteFiles::class, 'handBack'));

    // Shared text shortener and retention cutoff.
    check(
        'Text::shorten collapses space and cuts long text',
        Text::shorten("a\n  b") === 'a b' && Text::shorten('abcdef', 3) === 'abc...'
    );
    check(
        'operations share the text shortener',
        !str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Ops/SiteState.php'), 'function shorten(')
            && !str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Ops/ItemManage.php'), 'function shorten(')
    );
    $retentionConfig = new Config(['backups' => ['retention_days' => 3]]);
    check('Retention uses the configured days', Retention::days($retentionConfig) === 3);
    check('Retention falls back to the default for a bad value', Retention::days(new Config(['backups' => ['retention_days' => 0]])) === Retention::DEFAULT_DAYS);
    check('Retention cutoff is in Unix time', abs((time() - Retention::cutoff($retentionConfig)) - 3 * 86400) <= 2);
    check(
        'site and state pruners share one cutoff',
        str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Backups.php'), 'Retention::cutoff($config)')
            && str_contains((string) file_get_contents(dirname(__DIR__) . '/src/StateBackup.php'), 'Retention::cutoff($config)')
    );

    // Shared plugin CLI parser and Inventory row mapping.
    check(
        'plugin CLI parser handles an action, site and no-wait flag',
        PluginCli::parse(['--no-wait', 'enable', 'blog'], ['enable', 'disable'], 'SSL', 'ssl enable blog')
            === ['action' => 'enable', 'slug' => 'blog', 'no_wait' => true]
    );
    check(
        'plugin CLI parser rejects a bad action, option and extra argument',
        throws(static fn () => PluginCli::parse(['bogus', 'blog'], ['enable'], 'SSL', 'ssl enable blog'))
            && throws(static fn () => PluginCli::parse(['--bad'], ['enable'], 'SSL', 'ssl enable blog'))
            && throws(static fn () => PluginCli::parse(['a', 'b', 'c'], ['enable'], 'SSL', 'ssl enable blog'))
    );
    check(
        'plugin CLI single slug parser rejects extra input',
        PluginCli::singleSlug(['blog']) === 'blog' && throws(static fn () => PluginCli::singleSlug(['a', 'b']))
    );
    check(
        'plugins share the CLI parser',
        str_contains((string) file_get_contents(dirname(__DIR__) . '/plugins/core/Core.php'), 'PluginCli::parse(')
            && str_contains((string) file_get_contents(dirname(__DIR__) . '/plugins/ssl/Ssl.php'), 'PluginCli::parse(')
            && str_contains((string) file_get_contents(dirname(__DIR__) . '/plugins/database/Database.php'), 'PluginCli::singleSlug(')
    );
    check(
        'Inventory has one row mapping helper',
        substr_count((string) file_get_contents(dirname(__DIR__) . '/src/Inventory.php'), 'self::rowValues($row)') === 2
    );
} finally {
    removeTree($tmp);
    removeTree(dirname(__DIR__) . '/plugins/zzboundary');
}

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
