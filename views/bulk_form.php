<?php
/** @var list<array<string, mixed>> $sites */
/** @var list<array<string, mixed>> $stateSites */
/** @var list<string> $errors */
/** @var array{kind: string, action: string, items: string, sites: list<string>} $values */
/** @var list<array<string, mixed>> $runs */

$selected = $values['sites'];
$pluginActions = ['install' => 'Install', 'activate' => 'Activate', 'deactivate' => 'Deactivate', 'update' => 'Update', 'remove' => 'Remove'];
$themeActions = ['install' => 'Install', 'activate' => 'Activate', 'remove' => 'Remove'];
$siteActions = ['start' => 'Start', 'stop' => 'Stop'];

$siteBoxes = static function (array $sites, array $selected, bool $showStatus = false): void {
    ?>
    <fieldset>
        <legend>Sites</legend>
        <?php foreach ($sites as $site): ?>
        <label class="check">
            <input type="checkbox" name="sites[]" value="<?= e($site['slug']) ?>"<?= in_array((string) $site['slug'], $selected, true) ? ' checked' : '' ?>>
            <?= e($site['slug']) ?><?php if ($showStatus): ?> <span class="muted">(<?= e($site['status']) ?>)</span><?php endif; ?>
        </label>
        <?php endforeach; ?>
    </fieldset>
    <?php
};
?>
<h1>Bulk actions</h1>
<p class="muted">Pick the sites and the action. The system makes one job per site. The result page shows one row per site and one column per item. Use <a href="/versions">Versions</a> to see the installed version of every plugin and theme on each site and the current version on wordpress.org.</p>

<?php if ($errors !== []): ?>
<ul class="errors">
    <?php foreach ($errors as $error): ?>
    <li><?= e($error) ?></li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<?php if ($sites === [] && $stateSites === []): ?>
<div class="empty">
    <p>No running sites. Create a site first.</p>
    <p><a class="btn" href="/sites/new">New site</a></p>
</div>
<?php else: ?>
<div class="bulk-forms">
    <?php if ($stateSites !== []): ?>
    <form method="post" action="/bulk" class="card form">
        <h2>Start or stop sites</h2>
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="kind" value="site">

        <label>Action
            <select name="action" required>
                <?php foreach ($siteActions as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $values['kind'] === 'site' && $values['action'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <p class="muted">A stop disables the vhost. The files and the database stay in place. A start enables the vhost again.</p>

        <?php $siteBoxes($stateSites, $selected, true); ?>

        <button type="submit" class="btn">Run site action</button>
    </form>
    <?php endif; ?>

    <?php if ($sites !== []): ?>
    <form method="post" action="/bulk" class="card form">
        <h2>Plugins</h2>
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="kind" value="plugin">

        <label>Action
            <select name="action" required>
                <?php foreach ($pluginActions as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $values['kind'] === 'plugin' && $values['action'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>Plugins
            <textarea name="items" rows="3" placeholder="classic-editor"><?= $values['kind'] === 'plugin' ? e($values['items']) : '' ?></textarea>
            <span class="hint">One wordpress.org plugin slug per line, or split by commas.</span>
        </label>

        <?php $siteBoxes($sites, $selected); ?>

        <button type="submit" class="btn">Run plugin action</button>
    </form>

    <form method="post" action="/bulk" class="card form">
        <h2>Themes</h2>
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="kind" value="theme">

        <label>Action
            <select name="action" required>
                <?php foreach ($themeActions as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $values['kind'] === 'theme' && $values['action'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>Themes
            <textarea name="items" rows="3" placeholder="twentytwentyfour"><?= $values['kind'] === 'theme' ? e($values['items']) : '' ?></textarea>
            <span class="hint">One wordpress.org theme slug per line, or split by commas.</span>
        </label>

        <?php $siteBoxes($sites, $selected); ?>

        <button type="submit" class="btn">Run theme action</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<h2>Recent bulk runs</h2>
<?php if ($runs === []): ?>
<p class="muted">No bulk runs yet.</p>
<?php else: ?>
<table class="grid">
    <thead>
    <tr>
        <th>Run</th>
        <th>When</th>
        <th>Kind</th>
        <th>Action</th>
        <th>Items</th>
        <th>OK</th>
        <th>Failed</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($runs as $run): ?>
    <tr>
        <td><a href="/bulk/<?= e($run['id']) ?>">#<?= e($run['id']) ?></a></td>
        <td><?= e(fmt_time((string) $run['created_at'])) ?></td>
        <td><?= e($run['kind']) ?></td>
        <td><?= e($run['action']) ?></td>
        <td><?= e((string) $run['total']) ?></td>
        <td><?= e((string) $run['ok']) ?></td>
        <td class="err"><?= e((string) $run['bad']) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
