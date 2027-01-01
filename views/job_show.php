<?php
/** @var array<string, mixed> $job */
/** @var array<string, mixed>|null $instance */
/** @var string $log */
/** @var bool $polling */
?>
<h1>
    Job #<?= e($job['id']) ?>
    <span class="<?= e(badge((string) $job['status'])) ?>" data-job-status><?= e($job['status']) ?></span>
</h1>

<?php if (!empty($job['error'])): ?>
<p class="flash flash-error"><?= e($job['error']) ?></p>
<?php endif; ?>

<dl class="facts">
    <div><dt>Type</dt><dd><?= e($job['type']) ?></dd></div>
    <div><dt>Created</dt><dd><?= e(fmt_time((string) $job['created_at'])) ?></dd></div>
    <div><dt>Started</dt><dd><?= e(fmt_time(isset($job['started_at']) ? (string) $job['started_at'] : null)) ?></dd></div>
    <div><dt>Finished</dt><dd><?= e(fmt_time(isset($job['finished_at']) ? (string) $job['finished_at'] : null)) ?></dd></div>
    <div><dt>Tries</dt><dd><?= e($job['attempts']) ?></dd></div>
    <?php if ($instance !== null): ?>
    <div><dt>Site</dt><dd><a href="/sites/<?= e($instance['slug']) ?>"><?= e($instance['slug']) ?></a></dd></div>
    <?php endif; ?>
</dl>

<h2>Log</h2>
<?php if ($polling): ?>
<p class="muted" id="poll-note">This page updates on its own while the job runs.</p>
<?php endif; ?>

<div class="job-panel"
    <?php if ($polling): ?>data-poll-url="/jobs/<?= e($job['id']) ?>.json" data-poll-ms="2000"<?php endif; ?>>
    <pre class="log" data-job-log><?= $log !== '' ? e($log) : '(no log lines yet)' ?></pre>
</div>
