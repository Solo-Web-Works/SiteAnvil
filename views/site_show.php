<?php
/** @var array<string, mixed> $site */
/** @var list<array<string, mixed>> $backups */
/** @var list<array<string, mixed>> $jobs */
?>
<h1>
    <span class="mono"><?= e($site['slug']) ?></span>
    <span class="<?= e(badge((string) $site['status'])) ?>"><?= e($site['status']) ?></span>
</h1>

<p class="actions">
    <a class="btn" href="http://<?= e($site['domain']) ?>" target="_blank" rel="noreferrer">Open site</a>
    <a class="btn btn-quiet" href="http://<?= e($site['domain']) ?>/wp-admin/" target="_blank" rel="noreferrer">WordPress admin</a>
</p>

<dl class="facts">
    <div><dt>URL</dt><dd>http://<?= e($site['domain']) ?></dd></div>
    <div><dt>PHP</dt><dd><?= e($site['php_version']) ?></dd></div>
    <div><dt>Admin user</dt><dd><?= e($site['admin_user']) ?></dd></div>
    <div><dt>Admin email</dt><dd><?= e($site['admin_email']) ?></dd></div>
    <div><dt>Files</dt><dd class="mono"><?= e($site['path']) ?></dd></div>
    <div><dt>Samba share</dt><dd class="mono"><?= e('\\<server>\web\\' . $site['slug']) ?></dd></div>
    <div><dt>Database</dt><dd class="mono"><?= e($site['db_name']) ?></dd></div>
    <div><dt>DB user</dt><dd class="mono"><?= e($site['db_user']) ?></dd></div>
    <div><dt>Size</dt><dd><?= e(fmt_bytes((int) $site['size_bytes'])) ?></dd></div>
    <div><dt>Created</dt><dd><?= e(fmt_time((string) $site['created_at'])) ?></dd></div>
</dl>

<h2>Backups</h2>

<form method="post" action="/sites/<?= e($site['slug']) ?>/backup" class="actions">
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
    <button type="submit" class="btn">Back up now</button>
</form>

<?php if ($backups === []): ?>
<p class="muted">No backups yet. A backup holds the site files and the database.</p>
<?php else: ?>
<table class="grid">
    <thead>
    <tr>
        <th>ID</th>
        <th>When</th>
        <th>Label</th>
        <th>Size</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($backups as $backup): ?>
    <tr>
        <td>#<?= e($backup['id']) ?></td>
        <td><?= e(fmt_time((string) $backup['created_at'])) ?></td>
        <td><?= e((string) $backup['label'] !== '' ? $backup['label'] : '—') ?></td>
        <td><?= e(fmt_bytes((int) $backup['size_bytes'])) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<h3>Restore a backup</h3>
<form method="post" action="/sites/<?= e($site['slug']) ?>/restore" class="form">
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
    <label>Backup
        <select name="backup_id">
            <?php foreach ($backups as $backup): ?>
            <option value="<?= e($backup['id']) ?>">
                #<?= e($backup['id']) ?> · <?= e(fmt_time((string) $backup['created_at'])) ?><?= $backup['label'] !== '' ? ' · ' . e((string) $backup['label']) : '' ?>
            </option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>New site name (optional)
        <input type="text" name="as" value="" placeholder="copy-of-<?= e($site['slug']) ?>" pattern="[a-z][a-z0-9-]*">
    </label>
    <p class="muted">Leave the name empty to overwrite this site. A new name builds a second site from the backup.</p>
    <label class="check"><input type="checkbox" name="confirm" value="yes" required> I know this overwrites files and database of <?= e($site['slug']) ?></label>
    <button type="submit" class="btn btn-danger">Restore</button>
</form>
<?php endif; ?>

<details class="danger">
    <summary>Delete this site</summary>
    <form method="post" action="/sites/<?= e($site['slug']) ?>/delete" class="form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <label class="check"><input type="checkbox" name="keep_files" value="1"> Keep the files in <?= e($site['path']) ?></label>
        <label class="check"><input type="checkbox" name="keep_db" value="1"> Keep the database <?= e($site['db_name']) ?></label>
        <label class="check"><input type="checkbox" name="confirm" value="yes" required> I know this removes the vhost and the hosts entry</label>
        <button type="submit" class="btn btn-danger">Delete <?= e($site['slug']) ?></button>
    </form>
</details>

<h2>Jobs for this site</h2>
<?php require __DIR__ . '/_jobs_table.php'; ?>
