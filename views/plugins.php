<?php
/** @var list<array{id: string, name: string, description: string, version: string, command: string, page: bool, enabled: bool}> $plugins */
?>
<h1>Plugins</h1>
<p class="muted">Plugins add tools to SiteAnvil. A plugin that is on can show a panel on each site page. Turn a plugin off to hide it. Existing site settings stay in place.</p>

<?php if ($plugins === []): ?>
<div class="empty">
    <p>No plugins found. Add a folder with a plugin.json to the plugins directory.</p>
</div>
<?php else: ?>
<table class="grid">
    <thead>
    <tr>
        <th>Plugin</th>
        <th>Description</th>
        <th>Version</th>
        <th>State</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($plugins as $plugin): ?>
    <tr>
        <td>
            <span class="mono"><?= e($plugin['id']) ?></span>
            <?php if ($plugin['name'] !== ''): ?> — <?= e($plugin['name']) ?><?php endif; ?>
            <?php if ($plugin['command'] !== ''): ?><div class="hint">CLI: <span class="mono">siteanvil <?= e($plugin['command']) ?></span></div><?php endif; ?>
        </td>
        <td><?= e($plugin['description']) ?></td>
        <td><?= e($plugin['version'] !== '' ? $plugin['version'] : '—') ?></td>
        <td><span class="badge <?= $plugin['enabled'] ? 'badge-ok' : 'badge-unknown' ?>"><?= $plugin['enabled'] ? 'on' : 'off' ?></span></td>
        <td>
            <div class="actions">
                <?php if ($plugin['page'] && $plugin['enabled']): ?>
                <a class="btn btn-quiet btn-small" href="/plugins/<?= e($plugin['id']) ?>">Open</a>
                <?php endif; ?>
                <form method="post" action="/plugins/<?= e($plugin['id']) ?>/<?= $plugin['enabled'] ? 'disable' : 'enable' ?>" class="inline-form">
                    <input type="hidden" name="_token" value="<?= e($csrf) ?>">
                    <button type="submit" class="btn btn-small<?= $plugin['enabled'] ? ' btn-quiet' : '' ?>"><?= $plugin['enabled'] ? 'Turn off' : 'Turn on' ?></button>
                </form>
            </div>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
