<?php
/** @var list<array{slug: string, domain: string, status: string, checked: bool, version: string, latest: string, update: bool, checked_at: string, updated_at: string}> $rows */
?>
<h1>WordPress core</h1>
<p class="muted">The WordPress core version of each site. Open a site page to check for updates and to update the core. A core update runs with WP-CLI and upgrades the database too.</p>

<?php if ($rows === []): ?>
<div class="empty">
    <p>No sites yet.</p>
    <p><a class="btn" href="/sites/new">New site</a></p>
</div>
<?php else: ?>
<table class="grid">
    <thead>
    <tr>
        <th>Site</th>
        <th>Domain</th>
        <th>Status</th>
        <th>WordPress</th>
        <th>Latest</th>
        <th>State</th>
        <th>Checked</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
    <tr>
        <td><a href="/sites/<?= e($row['slug']) ?>"><?= e($row['slug']) ?></a></td>
        <td><?= e($row['domain']) ?></td>
        <td><span class="<?= e(badge($row['status'])) ?>"><?= e($row['status']) ?></span></td>
        <td class="mono"><?= e($row['checked'] && $row['version'] !== '' ? $row['version'] : '—') ?></td>
        <td class="mono"><?= e($row['checked'] && $row['latest'] !== '' ? $row['latest'] : '—') ?></td>
        <td>
            <?php if (!$row['checked']): ?>
            <span class="badge badge-unknown">not checked</span>
            <?php elseif ($row['update']): ?>
            <span class="badge badge-creating">update available</span>
            <?php else: ?>
            <span class="badge badge-ok">up to date</span>
            <?php endif; ?>
        </td>
        <td><?= e($row['checked'] && $row['checked_at'] !== '' ? fmt_time($row['checked_at']) : '—') ?></td>
        <td><a class="btn btn-quiet btn-small" href="/sites/<?= e($row['slug']) ?>">Manage</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
