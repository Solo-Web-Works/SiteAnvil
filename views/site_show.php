<?php
/** @var array<string, mixed> $site */
/** @var list<array<string, mixed>> $backups */
/** @var list<array<string, mixed>> $jobs */
/** @var string $errorLog */
/** @var string $accessLog */
/** @var array<string, string> $phpSettings */
/** @var array{path: string, uri: string}|null $samba */
/** @var list<array{id: string, title: string, template: string, data: array<string, mixed>}> $pluginPanels */
?>
<h1>
    <span class="mono"><?= e($site['slug']) ?></span>
    <span class="<?= e(badge((string) $site['status'])) ?>"><?= e($site['status']) ?></span>
</h1>

<p class="actions">
    <a class="btn" href="http://<?= e($site['domain']) ?>" target="_blank" rel="noreferrer">Open site</a>
    <a class="btn btn-quiet" href="http://<?= e($site['domain']) ?>/wp-admin/" target="_blank" rel="noreferrer">WordPress admin</a>
    <?php if ($site['status'] === 'running'): ?>
    <form method="post" action="/sites/<?= e($site['slug']) ?>/stop" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn btn-quiet">Stop site</button>
    </form>
    <?php elseif ($site['status'] === 'stopped'): ?>
    <form method="post" action="/sites/<?= e($site['slug']) ?>/start" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn">Start site</button>
    </form>
    <?php endif; ?>
    <form method="post" action="/sites/<?= e($site['slug']) ?>/size" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn btn-quiet">Refresh size</button>
    </form>
</p>

<dl class="facts">
    <div><dt>URL</dt><dd>http://<?= e($site['domain']) ?></dd></div>
    <div><dt>PHP</dt><dd><?= e($site['php_version']) ?></dd></div>
    <div><dt>Admin user</dt><dd><?= e($site['admin_user']) ?></dd></div>
    <div><dt>Admin email</dt><dd><?= e($site['admin_email']) ?></dd></div>
    <div><dt>Files</dt><dd class="mono"><?= e($site['path']) ?></dd></div>
    <div><dt>Samba share</dt><dd>
        <?php if ($samba !== null): ?>
        <span class="share-path">
            <input type="text" class="copy-path mono" value="<?= e($samba['path']) ?>" readonly aria-label="Samba share path">
            <button type="button" class="btn btn-small btn-quiet" data-copy-text="<?= e($samba['path']) ?>">Copy path</button>
            <a class="btn btn-small btn-quiet" href="<?= e($samba['uri']) ?>">Open share</a>
        </span>
        <?php else: ?>
        <span class="muted">Set samba.host and samba.share in the config.</span>
        <?php endif; ?>
    </dd></div>
    <div><dt>Database</dt><dd class="mono"><?= e($site['db_name']) ?></dd></div>
    <div><dt>DB user</dt><dd class="mono"><?= e($site['db_user']) ?></dd></div>
    <div><dt>Size</dt><dd><?= e(fmt_bytes((int) $site['size_bytes'])) ?></dd></div>
    <div><dt>Created</dt><dd><?= e(fmt_time((string) $site['created_at'])) ?></dd></div>
</dl>

<p class="muted">The WordPress admin password is not stored or shown. To set one, use WP-CLI as the site user. See README, "site create".</p>

<h2>PHP settings</h2>
<p class="muted">These values apply to this site only. Saving queues a job; PHP-FPM reloads in a moment.</p>
<form method="post" action="/sites/<?= e($site['slug']) ?>/php" class="form">
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
    <label>memory_limit
        <input type="text" name="memory_limit" value="<?= e($phpSettings['memory_limit']) ?>" maxlength="8" pattern="\d+[KMGkmg]" required>
    </label>
    <label>max_execution_time (seconds)
        <input type="text" name="max_execution_time" value="<?= e($phpSettings['max_execution_time']) ?>" maxlength="4" pattern="\d{1,4}" required>
    </label>
    <label>upload_max_filesize
        <input type="text" name="upload_max_filesize" value="<?= e($phpSettings['upload_max_filesize']) ?>" maxlength="8" pattern="\d+[KMGkmg]" required>
    </label>
    <label>post_max_size
        <input type="text" name="post_max_size" value="<?= e($phpSettings['post_max_size']) ?>" maxlength="8" pattern="\d+[KMGkmg]" required>
    </label>
    <p class="muted">Use a number with a unit: K, M or G. Example: 256M. post_max_size must be at least upload_max_filesize. Defaults: 256M, 30 seconds, 64M, 64M. These values apply to the site. Adminer database imports use the control-plane limit (512 MB).</p>
    <button type="submit" class="btn">Save PHP settings</button>
</form>

<?php foreach ($pluginPanels as $panel): ?>
<?php
    $__panel = $panel;
    (static function (array $__panel, array $__site, string $__csrf): void {
        $site = $__site;
        $csrf = $__csrf;
        extract($__panel['data'], EXTR_SKIP);
        require $__panel['template'];
    })($__panel, $site, $csrf);
?>
<?php endforeach; ?>

<h2>Logs</h2>
<p class="muted">Files in <span class="mono"><?= e($site['path']) ?>/logs/</span>. The last 80 lines are shown. The web server refuses requests for this folder.</p>

<h3>Error log</h3>
<?php if ($errorLog === ''): ?>
<p class="muted">No entries yet, or the file is missing.</p>
<?php else: ?>
<pre class="log"><?= e($errorLog) ?></pre>
<?php endif; ?>

<h3>Access log</h3>
<?php if ($accessLog === ''): ?>
<p class="muted">No entries yet, or the file is missing.</p>
<?php else: ?>
<pre class="log"><?= e($accessLog) ?></pre>
<?php endif; ?>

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
