<?php
/** @var array<string, mixed> $site */
/** @var array{enabled: bool, data: array<string, mixed>} $ssl */

$enabled = !empty($ssl['enabled']);
$data = is_array($ssl['data'] ?? null) ? $ssl['data'] : [];
$domain = (string) $site['domain'];
?>
<h2>SSL (HTTPS)</h2>
<p class="muted">A self-signed certificate for <span class="mono"><?= e($domain) ?></span>. Browsers show a warning for self-signed certificates. HTTP keeps working too.</p>

<?php if ($enabled): ?>
<dl class="facts">
    <div><dt>State</dt><dd><span class="badge badge-ok">HTTPS on</span></dd></div>
    <div><dt>URL</dt><dd><a href="https://<?= e($domain) ?>" target="_blank" rel="noreferrer">https://<?= e($domain) ?></a></dd></div>
    <div><dt>Issued</dt><dd><?= e(fmt_time((string) ($data['issued_at'] ?? ''))) ?></dd></div>
    <div><dt>Expires</dt><dd><?= e(fmt_time((string) ($data['expires_at'] ?? ''))) ?></dd></div>
    <div><dt>Certificate</dt><dd class="mono"><?= e((string) ($data['cert'] ?? '')) ?></dd></div>
</dl>
<div class="actions">
    <form method="post" action="/sites/<?= e($site['slug']) ?>/plugin/ssl/renew" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn btn-quiet">Renew certificate</button>
    </form>
    <form method="post" action="/sites/<?= e($site['slug']) ?>/plugin/ssl/disable" class="inline-form">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button type="submit" class="btn btn-danger">Disable HTTPS</button>
    </form>
</div>
<?php else: ?>
<p>HTTPS is off.</p>
<form method="post" action="/sites/<?= e($site['slug']) ?>/plugin/ssl/enable" class="actions">
    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
    <button type="submit" class="btn">Enable HTTPS</button>
</form>
<?php endif; ?>
