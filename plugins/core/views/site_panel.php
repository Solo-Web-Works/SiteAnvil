<?php
/** @var array<string, mixed> $site */
/** @var array{enabled: bool, data: array<string, mixed>} $core */

$data = is_array($core['data'] ?? null) ? $core['data'] : [];
$checked = $data !== [];
$version = (string) ($data['version'] ?? '');
$latest = (string) ($data['latest'] ?? '');
$update = !empty($data['update']);
?>
<h2>WordPress core</h2>
<p class="muted">Read the WordPress core version of this site and update it with WP-CLI. A core update uses the site files and the database. It works on running and stopped sites.</p>

<?php if (!$checked): ?>
<p>WordPress core has not been checked yet.</p>
<?php else: ?>
<dl class="facts">
    <div><dt>Installed</dt><dd class="mono"><?= e($version !== '' ? $version : '—') ?></dd></div>
    <div><dt>Latest</dt><dd class="mono"><?= e($latest !== '' ? $latest : '—') ?></dd></div>
    <div><dt>State</dt><dd><span class="badge <?= $update ? 'badge-creating' : 'badge-ok' ?>"><?= $update ? 'update available' : 'up to date' ?></span></dd></div>
    <div><dt>Checked</dt><dd><?= e(fmt_time((string) ($data['checked_at'] ?? ''))) ?></dd></div>
    <?php if (!empty($data['updated_at'])): ?>
    <div><dt>Last update</dt><dd><?= e(fmt_time((string) $data['updated_at'])) ?></dd></div>
    <?php endif; ?>
    <?php if (!empty($data['backup_id'])): ?>
    <div><dt>Backup before update</dt><dd>#<?= e((string) (int) $data['backup_id']) ?></dd></div>
    <?php endif; ?>
</dl>
<?php endif; ?>

<div class="actions">
    <form method="post" action="/sites/<?= e($site['slug']) ?>/plugin/core/check" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn<?= $checked ? ' btn-quiet' : '' ?>">Check for updates</button>
    </form>
    <?php if ($update): ?>
    <form method="post" action="/sites/<?= e($site['slug']) ?>/plugin/core/update" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn">Update WordPress core</button>
    </form>
    <?php endif; ?>
</div>
