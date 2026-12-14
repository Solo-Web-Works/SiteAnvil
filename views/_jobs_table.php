<?php /** @var list<array<string, mixed>> $jobs */ ?>
<?php if ($jobs === []): ?>
<p class="muted">No jobs yet.</p>
<?php else: ?>
<table class="grid">
    <thead>
    <tr>
        <th>ID</th>
        <th>Type</th>
        <th>Status</th>
        <th>Created</th>
        <th>Finished</th>
        <th>Error</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($jobs as $job): ?>
    <tr>
        <td><a href="/jobs/<?= e($job['id']) ?>">#<?= e($job['id']) ?></a></td>
        <td><?= e($job['type']) ?></td>
        <td><span class="<?= e(badge((string) $job['status'])) ?>"><?= e($job['status']) ?></span></td>
        <td><?= e(fmt_time((string) $job['created_at'])) ?></td>
        <td><?= e(fmt_time(isset($job['finished_at']) ? (string) $job['finished_at'] : null)) ?></td>
        <td class="err"><?= e((string) ($job['error'] ?? '')) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
