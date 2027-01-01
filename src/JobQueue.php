<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * The job table is the only link between the web app and the worker.
 *
 * Enqueue is bounded: the queue has a global cap and a per-site cap, and an
 * identical queued or running job is returned instead of added again.
 */
final class JobQueue
{
    public const MAX_QUEUED_GLOBAL = 200;
    public const MAX_PENDING_SITE = 10;

    public function __construct(private readonly PDO $pdo) {}

    /** @param array<string, mixed> $payload */
    public function enqueue(string $type, array $payload = [], ?int $instanceId = null): int
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        // One pending copy of the same action for the same site is enough.
        if ($instanceId !== null) {
            $dup = $this->pdo->prepare(
                "SELECT id FROM jobs WHERE type = ? AND instance_id = ? AND payload = ?
                 AND status IN " . JobTypes::activeSql() . ' ORDER BY id LIMIT 1'
            );
            $dup->execute([$type, $instanceId, $json]);
        } else {
            $dup = $this->pdo->prepare(
                "SELECT id FROM jobs WHERE type = ? AND instance_id IS NULL AND payload = ?
                 AND status IN " . JobTypes::activeSql() . ' ORDER BY id LIMIT 1'
            );
            $dup->execute([$type, $json]);
        }

        $existing = $dup->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }

        $queued = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM jobs WHERE status = '" . JobTypes::STATUS_QUEUED . "'"
        )->fetchColumn();
        if ($queued >= self::MAX_QUEUED_GLOBAL) {
            throw new \RuntimeException('The job queue is full. Wait for some jobs to end.');
        }

        if ($instanceId !== null) {
            $pending = $this->pdo->prepare(
                'SELECT COUNT(*) FROM jobs WHERE instance_id = ? AND status IN ' . JobTypes::activeSql()
            );
            $pending->execute([$instanceId]);
            if ((int) $pending->fetchColumn() >= self::MAX_PENDING_SITE) {
                throw new \RuntimeException('This site has too many jobs waiting. Wait for some jobs to end.');
            }
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO jobs (type, payload, instance_id, status) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$type, $json, $instanceId, JobTypes::STATUS_QUEUED]);
        $id = (int) $this->pdo->lastInsertId();
        $slug = isset($payload['slug']) && is_string($payload['slug']) ? ':' . $payload['slug'] : '';
        Audit::record('job.enqueue', $type . $slug, JobTypes::STATUS_QUEUED, 'job #' . $id);

        return $id;
    }

    /**
     * Mark jobs left in 'running' by an earlier worker as errors. The worker
     * holds one machine lock, so a new worker start means no other worker runs.
     */
    public function recoverStale(): int
    {
        $ids = $this->pdo->query(
            "SELECT id FROM jobs WHERE status = '" . JobTypes::STATUS_RUNNING . "'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $count = 0;
        $update = $this->pdo->prepare(
            'UPDATE jobs SET status = ?, exit_code = 1, error = ?, finished_at = NOW() WHERE id = ? AND status = ?'
        );
        $message = 'The worker restarted while this job was running. Check the site, then queue the action again.';

        foreach ($ids as $id) {
            $update->execute([JobTypes::STATUS_ERROR, $message, (int) $id, JobTypes::STATUS_RUNNING]);
            if ($update->rowCount() > 0) {
                $count++;
                Audit::record('job.stale', 'job #' . (int) $id, JobTypes::STATUS_ERROR, $message);
            }
        }

        return $count;
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        $this->pdo->beginTransaction();

        try {
            $row = $this->pdo->query(
                "SELECT * FROM jobs WHERE status = '" . JobTypes::STATUS_QUEUED . "' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED"
            )->fetch();

            if ($row === false) {
                $this->pdo->commit();

                return null;
            }

            $this->pdo->prepare(
                'UPDATE jobs SET status = ?, started_at = NOW(), attempts = attempts + 1 WHERE id = ?'
            )->execute([JobTypes::STATUS_RUNNING, $row['id']]);

            $this->pdo->commit();

            $row['status'] = JobTypes::STATUS_RUNNING;

            return $row;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function finish(int $id, ?string $logPath): void
    {
        $this->pdo->prepare(
            'UPDATE jobs SET status = ?, exit_code = 0, log_path = ?, finished_at = NOW() WHERE id = ?'
        )->execute([JobTypes::STATUS_OK, $logPath, $id]);
    }

    public function fail(int $id, string $message, ?string $logPath): void
    {
        // mbstring is optional here, so truncate without it when it is absent.
        $short = function_exists('mb_substr') ? mb_substr($message, 0, 2000) : substr($message, 0, 2000);

        $this->pdo->prepare(
            'UPDATE jobs SET status = ?, exit_code = 1, error = ?, log_path = ?, finished_at = NOW() WHERE id = ?'
        )->execute([JobTypes::STATUS_ERROR, $short, $logPath, $id]);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 20): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /**
     * Job counts for each of the last days, plus totals for the dashboard.
     *
     * @return array{days: list<array{date: string, count: int}>, total: int, failed: int, active: int}
     */
    public function activity(int $days = 30): array
    {
        $days = max(7, min(90, $days));
        $stmt = $this->pdo->prepare(
            "SELECT DATE(created_at) AS day, COUNT(*) AS total,
                    SUM(CASE WHEN status = '" . JobTypes::STATUS_ERROR . "' THEN 1 ELSE 0 END) AS failed
             FROM jobs
             WHERE created_at >= ?
             GROUP BY DATE(created_at)"
        );
        $stmt->execute([date('Y-m-d 00:00:00', (int) strtotime('-' . ($days - 1) . ' days'))]);
        $counts = [];
        $failed = 0;

        foreach ($stmt->fetchAll() as $row) {
            $counts[(string) $row['day']] = (int) $row['total'];
            $failed += (int) $row['failed'];
        }

        $points = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $date = date('Y-m-d', strtotime("-{$i} days"));
            $points[] = ['date' => $date, 'count' => $counts[$date] ?? 0];
        }

        $active = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM jobs WHERE status IN ' . JobTypes::activeSql()
        )->fetchColumn();

        return [
            'days' => $points,
            'total' => array_sum(array_column($points, 'count')),
            'failed' => $failed,
            'active' => $active,
        ];
    }

    /** True when a create job for this slug is still queued or running. */
    public function hasPendingCreate(string $slug): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM jobs WHERE type = ? AND status IN ' . JobTypes::activeSql()
            . " AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.slug')) = ? LIMIT 1"
        );
        $stmt->execute([JobTypes::CREATE_SITE, $slug]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return list<array<string, mixed>> */
    public function forInstance(int $instanceId, int $limit = 10): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs WHERE instance_id = ? ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $instanceId, PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}
