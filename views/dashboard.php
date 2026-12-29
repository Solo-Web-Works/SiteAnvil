<?php
/** @var list<array<string, mixed>> $sites */
/** @var list<array<string, mixed>> $jobs */
/** @var array{days: list<array{date: string, count: int}>, total: int, failed: int, active: int} $activity */
/** @var array{running: int, newSitesToday: int, databases: int, newDbsToday: int, ssl: int, sslOn: bool} $stats */

$points = [];
$counts = array_map(static fn (array $day): int => (int) $day['count'], $activity['days']);
$max = max(1, $counts === [] ? 1 : max($counts));
$width = 520.0;
$height = 190.0;
$pad = 10.0;
$step = count($counts) > 1 ? ($width - 2 * $pad) / (count($counts) - 1) : 0.0;

foreach ($counts as $i => $count) {
    $x = $pad + $i * $step;
    $y = $height - $pad - ($count / $max) * ($height - 2 * $pad);
    $points[] = [round($x, 1), round($y, 1)];
}

$line = '';

foreach ($points as $i => $point) {
    $line .= ($i === 0 ? 'M' : ' L') . $point[0] . ' ' . $point[1];
}

$area = $points === [] ? '' : $line . ' L' . ($width - $pad) . ' ' . ($height - $pad) . ' L' . $pad . ' ' . ($height - $pad) . ' Z';

$activityLabels = [
    'create_site' => 'Site created',
    'delete_site' => 'Site deleted',
    'site_state' => 'Site state changed',
    'site_php' => 'PHP settings saved',
    'backup_site' => 'Backup finished',
    'restore_site' => 'Site restored',
    'measure_site' => 'Size measured',
    'ssl_manage' => 'SSL certificate changed',
    'core_manage' => 'WordPress core update',
    'scan_site' => 'Version scan',
    'plugin_manage' => 'Plugin action',
    'theme_manage' => 'Theme action',
    'set_password' => 'Control plane password change',
];
?>
<h1>Development sites</h1>

<div class="stats">
    <article class="stat-card">
        <p class="stat-label">Sites running</p>
        <p class="stat-value"><?= e((string) $stats['running']) ?> <span class="stat-note"><?= $stats['newSitesToday'] > 0 ? '+' . e((string) $stats['newSitesToday']) . ' today' : 'of ' . e((string) count($sites)) . ' total' ?></span></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Databases</p>
        <p class="stat-value"><?= e((string) $stats['databases']) ?> <span class="stat-note"><?= $stats['newDbsToday'] > 0 ? '+' . e((string) $stats['newDbsToday']) . ' today' : 'each site has one' ?></span></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">SSL certificates</p>
        <p class="stat-value"><?= e((string) $stats['ssl']) ?> <span class="stat-note"><?= $stats['sslOn'] ? 'HTTPS on' : 'SSL plugin off' ?></span></p>
    </article>
</div>

<div class="dash-grid">
    <section class="card chart-card">
        <div class="card-head">
            <h2>Job activity</h2>
            <span class="muted">Last 30 days</span>
        </div>
        <div class="chart-wrap">
            <svg class="chart" viewBox="0 0 520 190" role="img" aria-label="Jobs per day over the last 30 days">
                <defs>
                    <linearGradient id="chart-fill" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="var(--molten-orange)" stop-opacity=".45"/>
                        <stop offset="100%" stop-color="var(--molten-orange)" stop-opacity="0"/>
                    </linearGradient>
                </defs>
                <?php for ($g = 0; $g < 4; $g++): ?>
                <line class="chart-grid" x1="<?= e((string) $pad) ?>" x2="<?= e((string) ($width - $pad)) ?>" y1="<?= e((string) ($pad + $g * (($height - 2 * $pad) / 3))) ?>" y2="<?= e((string) ($pad + $g * (($height - 2 * $pad) / 3))) ?>"/>
                <?php endfor; ?>
                <?php if ($points !== []): ?>
                <path class="chart-area" d="<?= e($area) ?>" fill="url(#chart-fill)"/>
                <path class="chart-line" d="<?= e($line) ?>"/>
                <?php endif; ?>
            </svg>
        </div>
        <dl class="chart-stats">
            <div><dt>Jobs (30 days)</dt><dd><?= e((string) $activity['total']) ?></dd></div>
            <div><dt>Running or queued</dt><dd><?= e((string) $activity['active']) ?></dd></div>
            <div><dt>Failed jobs</dt><dd><?= e((string) $activity['failed']) ?></dd></div>
        </dl>
    </section>

    <section class="card activity-card">
        <div class="card-head">
            <h2>Recent activity</h2>
            <a class="card-link" href="/jobs">All jobs</a>
        </div>
        <?php if ($jobs === []): ?>
        <p class="muted">No jobs yet.</p>
        <?php else: ?>
        <ul class="activity-list">
            <?php foreach ($jobs as $job): ?>
            <?php
                $type = (string) $job['type'];
                $payload = json_decode((string) ($job['payload'] ?? ''), true);
                $slug = is_array($payload) ? (string) ($payload['slug'] ?? '') : '';
                $label = $activityLabels[$type] ?? ucfirst(str_replace('_', ' ', $type));
                $status = (string) $job['status'];
            ?>
            <li>
                <a href="/jobs/<?= e($job['id']) ?>" class="activity-item">
                    <span class="activity-main">
                        <span class="activity-title"><?= e($label) ?><?= $slug !== '' ? ' for ' . e($slug) : '' ?></span>
                        <span class="activity-meta">#<?= e($job['id']) ?> · <?= e(fmt_time((string) $job['created_at'])) ?></span>
                    </span>
                    <span class="<?= e(badge($status)) ?>"><?= e($status) ?></span>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</div>

<h2>All sites</h2>

<?php if ($sites === []): ?>
<div class="empty">
    <p>No sites yet.</p>
    <p><a class="btn" href="/sites/new">Create your first site</a></p>
</div>
<?php else: ?>
<div class="scroll">
<table class="grid">
    <thead>
    <tr>
        <th>Name</th>
        <th>URL</th>
        <th>Status</th>
        <th>PHP</th>
        <th>Admin</th>
        <th>Size</th>
        <th>Created</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($sites as $site): ?>
    <tr>
        <td><a href="/sites/<?= e($site['slug']) ?>"><?= e($site['slug']) ?></a></td>
        <td><a href="http://<?= e($site['domain']) ?>" target="_blank" rel="noreferrer"><?= e($site['domain']) ?></a></td>
        <td><span class="<?= e(badge((string) $site['status'])) ?>"><?= e($site['status']) ?></span></td>
        <td><?= e($site['php_version']) ?></td>
        <td><?= e($site['admin_user']) ?></td>
        <td><?= e(fmt_bytes((int) $site['size_bytes'])) ?></td>
        <td><?= e(fmt_time((string) $site['created_at'])) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
