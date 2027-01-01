<?php
/** @var list<array{slug: string, domain: string, status: string, enabled: bool, expires_at: string}> $rows */
?>
<h1>SSL</h1>
<p class="muted">Self-signed HTTPS for each site. Turn HTTPS on, off or renewed on the site page. The certificate is local; no certificate authority signs it.</p>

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
        <th>HTTPS</th>
        <th>Expires</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
    <tr>
        <td><a href="/sites/<?= e($row['slug']) ?>"><?= e($row['slug']) ?></a></td>
        <td><a href="https://<?= e($row['domain']) ?>" target="_blank" rel="noreferrer"><?= e($row['domain']) ?></a></td>
        <td><span class="<?= e(badge($row['status'])) ?>"><?= e($row['status']) ?></span></td>
        <td><span class="badge <?= $row['enabled'] ? 'badge-ok' : 'badge-unknown' ?>"><?= $row['enabled'] ? 'on' : 'off' ?></span></td>
        <td><?= e($row['enabled'] && $row['expires_at'] !== '' ? fmt_time($row['expires_at']) : '—') ?></td>
        <td><a class="btn btn-quiet btn-small" href="/sites/<?= e($row['slug']) ?>">Manage</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
