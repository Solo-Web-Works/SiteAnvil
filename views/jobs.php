<?php /** @var list<array<string, mixed>> $jobs */ ?>
<h1>Jobs</h1>
<p class="muted">The worker takes queued jobs in order. Logs are kept in <?= e($logDir) ?>/jobs.</p>
<?php require __DIR__ . '/_jobs_table.php'; ?>
