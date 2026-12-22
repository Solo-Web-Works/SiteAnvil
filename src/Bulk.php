<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;
use SiteAnvil\Site\Rules;

/**
 * Bulk plugin and theme runs.
 *
 * A run queues one job per selected site and writes one result row per site and item.
 * The site operation fills in the result rows; the run page reads them back.
 */
final class Bulk
{
    public const MAX_ITEMS = 20;
    public const MAX_SITES = 50;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Queue one job per site and the matching result rows. Returns the run id.
     *
     * @param list<string> $items
     * @param list<string> $siteSlugs
     */
    public function queue(string $kind, string $action, array $items, array $siteSlugs): int
    {
        $kind = Rules::bulkKind($kind);
        $action = Rules::action($kind, $action);
        $isSite = $kind === 'site';
        $items = $isSite ? [] : Rules::items($kind, $items);

        if (!$isSite && $items === []) {
            throw new \RuntimeException('Give at least one ' . $kind . ' name.');
        }

        if (count($items) > self::MAX_ITEMS) {
            throw new \RuntimeException('Use at most ' . self::MAX_ITEMS . ' ' . $kind . 's in one run.');
        }

        $slugs = [];
        foreach ($siteSlugs as $value) {
            $slugs[] = Rules::slug($value);
        }
        $slugs = array_values(array_unique($slugs));

        if ($slugs === []) {
            throw new \RuntimeException('Choose at least one site.');
        }

        if (count($slugs) > self::MAX_SITES) {
            throw new \RuntimeException('Choose at most ' . self::MAX_SITES . ' sites in one run.');
        }

        $instances = new Instances($this->pdo);
        $sites = [];

        foreach ($slugs as $slug) {
            $site = $instances->find($slug);

            if ($site === null) {
                throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
            }

            $status = (string) $site['status'];

            if ($isSite) {
                if ($status !== 'running' && $status !== 'stopped') {
                    throw new \RuntimeException(
                        "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end."
                    );
                }
            } elseif ($status !== 'running') {
                throw new \RuntimeException(
                    "Site '{$slug}' is not running (status: {$status})."
                );
            }

            $sites[] = $site;
        }

        $type = match ($kind) {
            'site' => 'site_state',
            'theme' => 'theme_manage',
            default => 'plugin_manage',
        };
        $storedItems = $isSite ? $slugs : $items;
        $queue = new JobQueue($this->pdo);

        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare('INSERT INTO bulk_runs (kind, action, items) VALUES (?, ?, ?)')->execute([
                $kind,
                $action,
                json_encode($storedItems, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $runId = (int) $this->pdo->lastInsertId();

            $result = $this->pdo->prepare(
                "INSERT INTO bulk_results (run_id, instance_id, site_slug, job_id, item, status)
                 VALUES (?, ?, ?, ?, ?, 'queued')"
            );

            foreach ($sites as $site) {
                $slug = (string) $site['slug'];
                $payload = [
                    'slug' => $slug,
                    'run_id' => $runId,
                    'action' => $action,
                ];

                if (!$isSite) {
                    $payload['items'] = $items;
                }

                $jobId = $queue->enqueue($type, $payload, (int) $site['id']);

                // A site start/stop run has one row per site, and the item is the site itself.
                foreach ($isSite ? [$slug] : $items as $item) {
                    $result->execute([$runId, (int) $site['id'], $slug, $jobId, $item]);
                }
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }

        return $runId;
    }

    /** @return array<string, mixed>|null */
    public function findRun(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM bulk_runs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function recentRuns(int $limit = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*,
                    (SELECT COUNT(*) FROM bulk_results x WHERE x.run_id = r.id) AS total,
                    (SELECT COUNT(*) FROM bulk_results x WHERE x.run_id = r.id AND x.status = \'ok\') AS ok,
                    (SELECT COUNT(*) FROM bulk_results x WHERE x.run_id = r.id AND x.status = \'error\') AS bad
             FROM bulk_runs r ORDER BY r.id DESC LIMIT ?'
        );
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /** @return list<int> */
    public function jobIds(int $runId): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT job_id FROM bulk_results WHERE run_id = ? ORDER BY job_id');
        $stmt->execute([$runId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Rows grouped per site, in the order the sites were queued.
     * Each item has its own status and error text.
     *
     * @return list<array{site: string, job_id: int, job_status: string, job_error: ?string, items: list<array{item: string, status: string, error: ?string}>}>
     */
    public function grouped(int $runId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT br.site_slug, br.item, br.status, br.error, br.job_id,
                    j.status AS job_status, j.error AS job_error
             FROM bulk_results br
             LEFT JOIN jobs j ON j.id = br.job_id
             WHERE br.run_id = ?
             ORDER BY br.id'
        );
        $stmt->execute([$runId]);

        $sites = [];

        foreach ($stmt->fetchAll() as $row) {
            $slug = (string) $row['site_slug'];

            if (!isset($sites[$slug])) {
                $sites[$slug] = [
                    'site' => $slug,
                    'job_id' => (int) $row['job_id'],
                    'job_status' => $row['job_status'] === null ? 'unknown' : (string) $row['job_status'],
                    'job_error' => $row['job_error'] === null ? null : (string) $row['job_error'],
                    'items' => [],
                ];
            }

            $sites[$slug]['items'][] = [
                'item' => (string) $row['item'],
                'status' => (string) $row['status'],
                'error' => $row['error'] === null ? null : (string) $row['error'],
            ];
        }

        return array_values($sites);
    }

    /** Write one item result. Called by the site operation while its job runs. */
    public function setOutcome(int $runId, string $siteSlug, string $item, string $status, ?string $error): void
    {
        $this->pdo->prepare(
            'UPDATE bulk_results SET status = ?, error = ? WHERE run_id = ? AND site_slug = ? AND item = ?'
        )->execute([$status, $error, $runId, $siteSlug, $item]);
    }

    /** True when every site job of the run has finished. */
    public function isFinished(int $runId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM bulk_results br
             LEFT JOIN jobs j ON j.id = br.job_id
             WHERE br.run_id = ? AND (j.id IS NULL OR j.status IN ('queued','running'))"
        );
        $stmt->execute([$runId]);

        return (int) $stmt->fetchColumn() === 0;
    }
}
