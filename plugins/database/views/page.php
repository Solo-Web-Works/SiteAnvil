<?php
/** @var list<array{slug: string, domain: string, status: string, db_name: string, db_user: string, available: bool, tables: int, size_bytes: int}> $rows */
/** @var bool $adminerReady */
?>
<h1>Site databases</h1>
<p class="muted">Each site has its own database. The table count and size come from the database server. Use AdminerEvo to browse and edit the tables and rows.</p>
<p class="muted">The <strong>Open in AdminerEvo</strong> button opens a new tab and signs in to that site's database. Changes there go straight to the site database.</p>

<?php if (!$adminerReady): ?>
<p class="flash flash-error">AdminerEvo is not installed. Run <span class="mono">sudo bash install/install.sh</span> on the server, then reload this page.</p>
<?php endif; ?>

<?php if ($rows === []): ?>
<div class="empty">
    <p>No sites yet.</p>
    <p><a class="btn" href="/sites/new">New site</a></p>
</div>
<?php else: ?>
<div class="scroll">
<table class="grid">
    <thead>
    <tr>
        <th>Site</th>
        <th>Database</th>
        <th>DB user</th>
        <th>Tables</th>
        <th>Size</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
    <tr>
        <td><a href="/sites/<?= e($row['slug']) ?>"><?= e($row['slug']) ?></a></td>
        <td class="mono"><?= e($row['db_name']) ?></td>
        <td class="mono"><?= e($row['db_user']) ?></td>
        <td><?= e($row['available'] ? (string) (int) $row['tables'] : '—') ?></td>
        <td><?= e($row['available'] ? fmt_bytes((int) $row['size_bytes']) : '—') ?></td>
        <td>
            <?php if ($adminerReady): ?>
            <form method="post" action="/adminer/" target="_blank" rel="noreferrer" class="inline">
                <input type="hidden" name="_token" value="<?= e($csrf ?? '') ?>">
                <input type="hidden" name="site" value="<?= e($row['slug']) ?>">
                <button class="btn btn-small" type="submit">Open in AdminerEvo</button>
            </form>
            <?php else: ?>
            <span class="badge badge-unknown">AdminerEvo missing</span>
            <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
