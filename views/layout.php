<?php /** @var string $view */ ?>
<!doctype html>
<html lang="en" data-theme="system">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> — SiteAnvil</title>
    <link rel="stylesheet" href="/assets/app.css">
    <script src="/assets/theme.js"></script>
    <?php if (!empty($polling)): ?>
    <script src="/assets/app.js" defer></script>
    <?php endif; ?>
</head>
<body>
<header class="topbar">
    <a class="brand" href="/">SiteAnvil</a>
    <?php if ($currentUser !== null): ?>
    <nav class="nav">
        <a href="/">Sites</a>
        <a href="/bulk">Bulk</a>
        <a href="/versions">Versions</a>
        <a href="/databases">Databases</a>
        <a href="/plugins">Plugins</a>
        <a href="/jobs">Jobs</a>
        <a href="/account">Account</a>
        <a class="btn btn-small" href="/sites/new">New site</a>
    </nav>
    <?php else: ?>
    <span class="grow"></span>
    <?php endif; ?>
    <label class="theme">
        <span class="theme-label">Theme</span>
        <select data-theme-pick>
            <option value="system">System</option>
            <option value="light">Light</option>
            <option value="dark">Dark</option>
        </select>
    </label>
    <?php if ($currentUser !== null): ?>
    <form method="post" action="/logout" class="signout">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <span class="who"><?= e($currentUser) ?></span>
        <button type="submit" class="link">Sign out</button>
    </form>
    <?php endif; ?>
</header>

<main class="page">
<?php foreach ($flashes as $flash): ?>
    <p class="flash flash-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></p>
<?php endforeach; ?>
<?php $__view = str_starts_with($view, '/') ? $view : __DIR__ . '/' . $view . '.php'; require $__view; ?>
</main>

<footer class="foot">SiteAnvil <?= e($version) ?> · job logs in <?= e($logDir) ?>/jobs</footer>
</body>
</html>
