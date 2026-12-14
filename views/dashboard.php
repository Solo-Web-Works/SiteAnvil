<?php /** @var list<array<string, mixed>> $sites */ ?>
<h1>Sites</h1>

<?php if ($sites === []): ?>
<div class="empty">
    <p>No sites yet.</p>
    <p><a class="btn" href="/sites/new">Create your first site</a></p>
</div>
<?php else: ?>
<table class="grid">
    <thead>
    <tr>
        <th>Name</th>
        <th>URL</th>
        <th>Status</th>
        <th>PHP</th>
        <th>Admin</th>
        <th>Size</th>
        <th>Created</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($sites as $site): ?>
    <tr>
        <td><a href="/sites/<?= e($site['slug']) ?>"><?= e($site['slug']) ?></a></td>
        <td><a href="http://<?= e($site['domain']) ?>" target="_blank" rel="noreferrer"><?= e($site['domain']) ?></a></td>
        <td><span class="<?= e(badge((string) $site['status'])) ?>"><?= e($site['status']) ?></span></td>
        <td><?= e($site['php_version']) ?></td>
        <td><?= e($site['admin_user']) ?></td>
        <td><?= e(fmt_bytes((int) $site['size_bytes'])) ?></td>
        <td><?= e(fmt_time((string) $site['created_at'])) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h2>Recent jobs</h2>
<?php require __DIR__ . '/_jobs_table.php'; ?>
