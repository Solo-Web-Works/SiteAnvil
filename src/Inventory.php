<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;
use SiteAnvil\Site\Rules;

/**
 * Stored plugin and theme lists for each site ("versions").
 *
 * A scan queues one `scan_site` job per site. The scan job replaces the rows of
 * that site in `site_items`; the versions page reads them back.
 */
final class Inventory
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * Queue one scan job per site. Returns the job ids keyed by site slug.
     *
     * @param list<string> $siteSlugs
     * @return array<string, int>
     */
    public function queue(array $siteSlugs): array
    {
        $slugs = [];

        foreach ($siteSlugs as $value) {
            $slugs[] = Rules::slug($value);
        }

        $slugs = array_values(array_unique($slugs));

        if ($slugs === []) {
            throw new \RuntimeException('Choose at least one site.');
        }

        if (count($slugs) > Bulk::MAX_SITES) {
            throw new \RuntimeException('Choose at most ' . Bulk::MAX_SITES . ' sites in one scan.');
        }

        $instances = new Instances($this->pdo);
        $sites = [];

        foreach ($slugs as $slug) {
            $site = $instances->find($slug);

            if ($site === null) {
                throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
            }

            if ((string) $site['status'] !== 'running') {
                throw new \RuntimeException(
                    "Site '{$slug}' is not running (status: " . (string) $site['status'] . ').'
                );
            }

            $sites[] = $site;
        }

        $queue = new JobQueue($this->pdo);
        $ids = [];

        foreach ($sites as $site) {
            $slug = (string) $site['slug'];
            $ids[$slug] = $queue->enqueue('scan_site', ['slug' => $slug], (int) $site['id']);
        }

        return $ids;
    }

    /**
     * Replace the stored items of one site. Called by the scan job.
     *
     * @param list<array{kind: string, name: string, title: string, status: string, version: string, latest: ?string, update: bool}> $items
     */
    public function replace(int $instanceId, string $slug, array $items): void
    {
        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare('DELETE FROM site_items WHERE instance_id = ?')->execute([$instanceId]);

            $insert = $this->pdo->prepare(
                'INSERT INTO site_items
                    (instance_id, site_slug, kind, name, title, status, installed_version, latest_version, update_available, scanned_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
            );

            foreach ($items as $item) {
                $insert->execute([
                    $instanceId,
                    $slug,
                    $item['kind'],
                    $item['name'],
                    $item['title'],
                    $item['status'],
                    $item['version'],
                    $item['latest'],
                    $item['update'] ? 1 : 0,
                ]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Stored items grouped per site, in site order. Empty sites are not included.
     * With $onlyUpdates, only rows with an update are kept.
     *
     * @return list<array{site: string, scanned_at: ?string, plugins: list<array<string, mixed>>, themes: list<array<string, mixed>>, updates: int}>
     */
    public function grouped(bool $onlyUpdates = false): array
    {
        $sql = "SELECT si.*, i.slug AS site
                FROM site_items si
                JOIN instances i ON i.id = si.instance_id";

        if ($onlyUpdates) {
            $sql .= ' WHERE si.update_available = 1';
        }

        $sql .= " ORDER BY i.slug, FIELD(si.kind, 'plugin', 'theme'), si.name";

        $sites = [];

        foreach ($this->pdo->query($sql)->fetchAll() as $row) {
            $slug = (string) $row['site'];

            if (!isset($sites[$slug])) {
                $sites[$slug] = [
                    'site' => $slug,
                    'scanned_at' => null,
                    'plugins' => [],
                    'themes' => [],
                    'updates' => 0,
                ];
            }

            $installed = (string) $row['installed_version'];
            $latest = $row['latest_version'] === null ? null : (string) $row['latest_version'];
            $scannedAt = (string) $row['scanned_at'];

            $item = [
                'kind' => (string) $row['kind'],
                'name' => (string) $row['name'],
                'title' => (string) $row['title'],
                'status' => (string) $row['status'],
                'installed' => $installed,
                'latest' => $latest,
                'update' => (bool) $row['update_available'],
                'state' => self::state($installed, $latest),
                'scanned_at' => $scannedAt,
            ];

            $sites[$slug][$item['kind'] === 'theme' ? 'themes' : 'plugins'][] = $item;

            if ($item['update']) {
                $sites[$slug]['updates']++;
            }

            if ($sites[$slug]['scanned_at'] === null || $scannedAt > $sites[$slug]['scanned_at']) {
                $sites[$slug]['scanned_at'] = $scannedAt;
            }
        }

        return array_values($sites);
    }

    /**
     * Stored items grouped per plugin or theme, in kind and item name order.
     * Under each item is the list of sites that have it, in site order.
     * With $onlyUpdates, only rows with an update are kept.
     *
     * @return list<array{kind: string, name: string, title: string, sites: list<array<string, mixed>>}>
     */
    public function byItem(bool $onlyUpdates = false): array
    {
        $sql = "SELECT si.*, i.slug AS site
                FROM site_items si
                JOIN instances i ON i.id = si.instance_id";

        if ($onlyUpdates) {
            $sql .= ' WHERE si.update_available = 1';
        }

        $sql .= " ORDER BY FIELD(si.kind, 'plugin', 'theme'), si.name, i.slug";

        $items = [];

        foreach ($this->pdo->query($sql)->fetchAll() as $row) {
            $kind = (string) $row['kind'];
            $name = (string) $row['name'];
            $key = $kind . ':' . $name;

            if (!isset($items[$key])) {
                $items[$key] = [
                    'kind' => $kind,
                    'name' => $name,
                    'title' => '',
                    'sites' => [],
                ];
            }

            $title = (string) $row['title'];
            if ($items[$key]['title'] === '' && $title !== '') {
                $items[$key]['title'] = $title;
            }

            $installed = (string) $row['installed_version'];
            $latest = $row['latest_version'] === null ? null : (string) $row['latest_version'];

            $items[$key]['sites'][] = [
                'site' => (string) $row['site'],
                'status' => (string) $row['status'],
                'installed' => $installed,
                'latest' => $latest,
                'update' => (bool) $row['update_available'],
                'state' => self::state($installed, $latest),
                'scanned_at' => (string) $row['scanned_at'],
            ];
        }

        return array_values($items);
    }

    /** Compare the installed version with the latest wordpress.org version. */
    public static function state(string $installed, ?string $latest): string
    {
        if ($latest === null || $latest === '') {
            return 'unknown';
        }

        if ($installed === '' || version_compare($latest, $installed, '>')) {
            return 'update';
        }

        if (version_compare($latest, $installed, '=')) {
            return 'current';
        }

        return 'newer';
    }

    /** True while any scan job is queued or running. */
    public function hasPending(): bool
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM jobs WHERE type = 'scan_site' AND status IN ('queued','running')"
        )->fetchColumn() > 0;
    }

    /** True while any WordPress core check job is queued or running. */
    public function hasPendingCore(): bool
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM jobs
             WHERE type = 'core_manage' AND status IN ('queued','running')
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action')) = 'check'"
        )->fetchColumn() > 0;
    }
}
