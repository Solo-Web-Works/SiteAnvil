<?php
/** @var list<array<string, mixed>> $sites */
/** @var list<array{kind: string, name: string, title: string, sites: list<array<string, mixed>>}> $items */
/** @var bool $onlyUpdates */
/** @var bool $coreActive */
/** @var list<array{slug: string, checked: bool, version: string, latest: string, update: bool, checked_at: string}> $coreRows */
/** @var bool $polling */
/** @var array{sites: int, plugins: int, themes: int, updates: int, coreUpdates: int} $counts */

$stateBadge = static function (array $row): string {
    if ($row['state'] === 'update') {
        return '<span class="badge badge-queued">update available</span>';
    }

    if ($row['state'] === 'current') {
        return '<span class="badge badge-ok">up to date</span>';
    }

    if ($row['state'] === 'newer') {
        return '<span class="badge badge-unknown">newer than repo</span>';
    }

    return '<span class="badge badge-unknown">not in repo</span>';
};

$table = static function (string $heading, string $kind) use ($items, $stateBadge): void {
    $rows = array_values(array_filter(
        $items,
        static fn (array $item): bool => $item['kind'] === $kind
    ));

    if ($rows === []) {
        return;
    }
    ?>
    <h2><?= e($heading) ?></h2>
    <div class="scroll">
    <table class="grid">
        <thead>
        <tr>
            <th>Site</th>
            <th>Status</th>
            <th>Installed</th>
            <th>Latest on wordpress.org</th>
            <th>State</th>
            <th>Scanned</th>
        </tr>
        </thead>
        <?php foreach ($rows as $item): ?>
        <tbody>
        <tr class="item-head">
            <th colspan="6">
                <span class="mono"><?= e($item['name']) ?></span>
                <?php if ($item['title'] !== '' && strcasecmp((string) $item['title'], (string) $item['name']) !== 0): ?>
                <span class="muted"> — <?= e($item['title']) ?></span>
                <?php endif; ?>
            </th>
        </tr>
        <?php foreach ($item['sites'] as $row): ?>
        <tr>
            <td><a href="/sites/<?= e($row['site']) ?>"><?= e($row['site']) ?></a></td>
            <td><?= e($row['status']) ?></td>
            <td class="mono"><?= e($row['installed'] !== '' ? $row['installed'] : '—') ?></td>
            <td class="mono"><?= e($row['latest'] !== null && $row['latest'] !== '' ? $row['latest'] : '—') ?></td>
            <td><?= $stateBadge($row) ?></td>
            <td><?= e(fmt_time($row['scanned_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <?php endforeach; ?>
    </table>
    </div>
    <?php
};
?>
<h1>Plugin and theme versions</h1>
<p class="muted">Scan the sites to see each plugin and theme with the installed version and the current version on wordpress.org. Use <a href="/bulk">Bulk</a> to update them.</p>

<?php if ($sites === []): ?>
<div class="empty">
    <p>No running sites. Create a site first.</p>
    <p><a class="btn" href="/sites/new">New site</a></p>
</div>
<?php else: ?>
<form method="post" action="/versions" class="card form">
    <h2>Scan sites</h2>
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
    <fieldset>
        <legend>Sites to scan</legend>
        <?php foreach ($sites as $site): ?>
        <label class="check">
            <input type="checkbox" name="sites[]" value="<?= e($site['slug']) ?>" checked>
            <?= e($site['slug']) ?>
        </label>
        <?php endforeach; ?>
    </fieldset>
    <button type="submit" class="btn">Scan versions</button>
    <span class="hint">One job per site. The scan reads the installed list with WP-CLI and asks wordpress.org for the current version.<?php if ($coreActive): ?> It also checks the WordPress core version.<?php endif; ?></span>
</form>
<?php endif; ?>

<?php if ($polling): ?>
<p class="muted" id="poll-note">A scan is queued or running. This page reloads when it finishes.</p>
<div data-poll-url="/versions.json" data-poll-ms="2000"></div>
<?php endif; ?>

<?php if ($coreActive): ?>
<h2>WordPress core</h2>
<p class="muted">The WordPress core version of each site. The core plugin checks it when you scan. To update the core, open the site page.</p>
<?php if ($coreRows === []): ?>
<p class="muted"><?= $onlyUpdates ? 'No WordPress core updates found.' : 'No sites yet.' ?></p>
<?php else: ?>
<div class="scroll">
<table class="grid">
    <thead>
    <tr>
        <th>Site</th>
        <th>Installed</th>
        <th>Latest</th>
        <th>State</th>
        <th>Checked</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($coreRows as $row): ?>
    <tr>
        <td><a href="/sites/<?= e($row['slug']) ?>"><?= e($row['slug']) ?></a></td>
        <td class="mono"><?= e($row['checked'] && $row['version'] !== '' ? $row['version'] : '—') ?></td>
        <td class="mono"><?= e($row['checked'] && $row['latest'] !== '' ? $row['latest'] : '—') ?></td>
        <td>
            <?php if (!$row['checked']): ?>
            <span class="badge badge-unknown">not checked</span>
            <?php elseif ($row['update']): ?>
            <span class="badge badge-queued">update available</span>
            <?php else: ?>
            <span class="badge badge-ok">up to date</span>
            <?php endif; ?>
        </td>
        <td><?= e($row['checked'] && $row['checked_at'] !== '' ? fmt_time($row['checked_at']) : '—') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($items === []): ?>
<div class="empty">
    <?php if ($onlyUpdates && $counts['sites'] > 0): ?>
    <p>No updates found.</p>
    <p><a class="btn btn-quiet" href="/versions">Show all items</a></p>
    <?php else: ?>
    <p>No stored versions yet. Pick the sites above and scan them.</p>
    <?php endif; ?>
</div>
<?php else: ?>
<p class="actions">
    <span class="muted"><?= e((string) $counts['sites']) ?> site(s) scanned, <?= e((string) $counts['plugins']) ?> plugin(s), <?= e((string) $counts['themes']) ?> theme(s), <?= e((string) $counts['updates']) ?> update(s) available<?php if ($coreActive): ?>, <?= e((string) $counts['coreUpdates']) ?> core update(s) available<?php endif; ?>.</span>
    <?php if ($onlyUpdates): ?>
    <a class="btn btn-quiet" href="/versions">Show all items</a>
    <?php else: ?>
    <a class="btn btn-quiet" href="/versions?updates=1">Show only updates</a>
    <?php endif; ?>
</p>

<?php $table('Plugins', 'plugin'); ?>
<?php $table('Themes', 'theme'); ?>
<?php endif; ?>
