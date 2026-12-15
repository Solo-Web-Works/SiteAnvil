<?php
/** @var array<string, mixed> $run */
/** @var list<string> $items */
/** @var list<array{site: string, job_id: int, job_status: string, job_error: ?string, items: list<array{item: string, status: string, error: ?string}>}> $groups */
/** @var bool $polling */
?>
<h1>
    Bulk run #<?= e($run['id']) ?>
    <span class="badge badge-unknown"><?= e($run['kind']) ?></span>
    <span class="badge badge-unknown"><?= e($run['action']) ?></span>
</h1>

<p class="actions">
    <a class="btn btn-quiet" href="/bulk">Back to bulk</a>
</p>

<dl class="facts">
    <div><dt>Kind</dt><dd><?= e($run['kind']) ?></dd></div>
    <div><dt>Action</dt><dd><?= e($run['action']) ?></dd></div>
    <div><dt>Items</dt><dd class="mono"><?= e(implode(', ', $items)) ?></dd></div>
    <div><dt>Sites</dt><dd><?= e(count($groups)) ?></dd></div>
    <div><dt>Created</dt><dd><?= e(fmt_time((string) $run['created_at'])) ?></dd></div>
</dl>

<h2>Result table</h2>
<?php if ($polling): ?>
<p class="muted" id="poll-note">This page updates on its own while jobs run.</p>
<div data-poll-url="/bulk/<?= e($run['id']) ?>.json" data-poll-ms="2000"></div>
<?php endif; ?>

<div class="scroll">
<table class="grid">
    <thead>
    <tr>
        <th>Site</th>
        <th>Job</th>
        <?php foreach ($items as $item): ?>
        <th class="mono"><?= e($item) ?></th>
        <?php endforeach; ?>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($groups as $group): ?>
    <?php
    $byItem = [];
    foreach ($group['items'] as $row) {
        $byItem[$row['item']] = $row;
    }
    $jobDone = $group['job_status'] === 'ok' || $group['job_status'] === 'error';
    ?>
    <tr>
        <td><a href="/sites/<?= e($group['site']) ?>"><?= e($group['site']) ?></a></td>
        <td>
            <a href="/jobs/<?= e($group['job_id']) ?>">#<?= e($group['job_id']) ?></a>
            <span class="<?= e(badge($group['job_status'])) ?>"><?= e($group['job_status']) ?></span>
            <?php if ($group['job_error'] !== null && $group['job_error'] !== ''): ?>
            <div class="err"><?= e($group['job_error']) ?></div>
            <?php endif; ?>
        </td>
        <?php foreach ($items as $item): ?>
        <?php $row = $byItem[$item] ?? null; ?>
        <td>
            <?php if ($row === null): ?>
            <span class="muted">—</span>
            <?php elseif ($row['status'] === 'queued' && $jobDone): ?>
            <span class="badge badge-unknown">not run</span>
            <?php else: ?>
            <span class="<?= e(badge($row['status'])) ?>"><?= e($row['status']) ?></span>
            <?php if ($row['error'] !== null && $row['error'] !== ''): ?>
            <div class="err"><?= e($row['error']) ?></div>
            <?php endif; ?>
            <?php endif; ?>
        </td>
        <?php endforeach; ?>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
