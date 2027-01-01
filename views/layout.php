<?php
/** @var string $view */
/** @var string $title */
/** @var string|null $currentUser */
/** @var list<array<string, mixed>> $navSites */
/** @var int $navSiteCount */
/** @var bool $navSslEnabled */
/** @var string $serverHost */
/** @var string $serverPhp */
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) ? '/' . trim($path, '/') : '/';
$path = $path === '//' ? '/' : $path;

$current = static function (string $href, string $prefix = '') use ($path): string {
    if ($href === '/') {
        return ($path === '/' || str_starts_with($path, '/sites')) ? ' aria-current="page"' : '';
    }

    if ($path === $href || ($prefix !== '' && str_starts_with($path, $prefix))) {
        return ' aria-current="page"';
    }

    return '';
};
?>
<!doctype html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> — SiteAnvil</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" href="/assets/icon.png">
    <link rel="apple-touch-icon" href="/assets/apple-touch-icon.png">
    <link rel="stylesheet" href="/assets/app.css">
    <script src="/assets/theme.js"></script>
    <?php if (!empty($polling)): ?>
    <script src="/assets/app.js" defer></script>
    <?php endif; ?>
</head>
<body>
<?php if ($currentUser === null): ?>
<div class="auth-shell">
    <header class="auth-top">
        <a class="brand" href="/login"><img class="brand-mark" src="/assets/icon.png" alt="" width="28" height="28"><span class="brand-text">SiteAnvil</span></a>
        <label class="theme">
            <span class="theme-label">Theme</span>
            <select data-theme-pick>
                <option value="system">System</option>
                <option value="light">Light</option>
                <option value="dark">Dark</option>
            </select>
        </label>
    </header>
    <main class="auth-page">
    <?php foreach ($flashes as $flash): ?>
        <p class="flash flash-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></p>
    <?php endforeach; ?>
    <?php $__view = str_starts_with($view, '/') ? $view : __DIR__ . '/' . $view . '.php'; require $__view; ?>
    </main>
</div>
<?php else: ?>
<div class="shell">
    <aside class="sidebar">
        <a class="brand" href="/">
            <img class="brand-mark" src="/assets/icon.png" alt="" width="28" height="28">
            <span class="brand-text">SiteAnvil<small>control plane</small></span>
        </a>

        <nav class="nav" aria-label="Main">
            <a href="/"<?= $current('/') ?>>Sites<?php if ($navSiteCount > 0): ?> <span class="nav-count"><?= e((string) $navSiteCount) ?></span><?php endif; ?></a>
            <a href="/databases"<?= $current('/databases') ?>>Databases</a>
            <?php if ($navSslEnabled): ?>
            <a href="/plugins/ssl"<?= $current('/plugins/ssl') ?>>SSL</a>
            <?php endif; ?>
            <a href="/plugins"<?= $current('/plugins', '/plugins') ?>>Plugins</a>
            <a href="/versions"<?= $current('/versions') ?>>Versions</a>
            <a href="/bulk"<?= $current('/bulk', '/bulk') ?>>Bulk actions</a>
            <a href="/jobs"<?= $current('/jobs', '/jobs') ?>>Jobs</a>
            <a href="/account"<?= $current('/account') ?>>Account</a>
        </nav>

        <?php if ($navSites !== []): ?>
        <div class="side-sites">
            <p class="side-label">Development sites</p>
            <ul>
                <?php foreach ($navSites as $navSite): ?>
                <?php
                    $status = (string) ($navSite['status'] ?? 'unknown');
                    $dot = in_array($status, ['running', 'stopped', 'error'], true) ? $status : 'busy';
                ?>
                <li>
                    <a href="/sites/<?= e((string) $navSite['slug']) ?>"<?= $path === '/sites/' . (string) $navSite['slug'] ? ' aria-current="page"' : '' ?>>
                        <span class="dot dot-<?= e($dot) ?>" aria-hidden="true"></span>
                        <span class="side-site-name"><?= e((string) $navSite['slug']) ?></span>
                        <span class="side-site-status"><?= e($status) ?></span>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <div class="side-foot">
            <span class="dot dot-running" aria-hidden="true"></span>
            <span>
                SiteAnvil <?= e($version) ?>
                <small><?= e($serverHost) ?> · PHP <?= e($serverPhp) ?></small>
            </span>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <div class="topbar-title">
                <strong>Development sites</strong>
                <span class="server-meta"><?= e($serverHost) ?> · Apache · PHP <?= e($serverPhp) ?></span>
            </div>
            <div class="topbar-tools">
                <nav class="quicknav" aria-label="Quick links">
                    <a href="/"<?= $current('/') ?>>Sites</a>
                    <a href="/databases"<?= $current('/databases') ?>>Databases</a>
                    <a href="/jobs"<?= $current('/jobs', '/jobs') ?>>Jobs</a>
                </nav>
                <a class="btn btn-small" href="/sites/new">New site</a>
                <label class="theme">
                    <span class="theme-label">Theme</span>
                    <select data-theme-pick>
                        <option value="system">System</option>
                        <option value="light">Light</option>
                        <option value="dark">Dark</option>
                    </select>
                </label>
                <form method="post" action="/logout" class="signout">
                    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
                    <span class="who"><?= e($currentUser) ?></span>
                    <button type="submit" class="link">Sign out</button>
                </form>
            </div>
        </header>

        <main class="page">
        <?php foreach ($flashes as $flash): ?>
            <p class="flash flash-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></p>
        <?php endforeach; ?>
        <?php $__view = str_starts_with($view, '/') ? $view : __DIR__ . '/' . $view . '.php'; require $__view; ?>
        </main>

        <footer class="foot">SiteAnvil <?= e($version) ?> · job logs in <?= e($logDir) ?>/jobs</footer>
    </div>
</div>
<?php endif; ?>
</body>
</html>
