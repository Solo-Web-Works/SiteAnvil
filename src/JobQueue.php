<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * The job table is the only link between the web app and the worker.
 */
final class JobQueue
{
    public function __construct(private readonly PDO $pdo) {}

    /** @param array<string, mixed> $payload */
    public function enqueue(string $type, array $payload = [], ?int $instanceId = null): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO jobs (type, payload, instance_id, status) VALUES (?, ?, ?, 'queued')"
        );
        $stmt->execute([
            $type,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $instanceId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        $this->pdo->beginTransaction();

        try {
            $row = $this->pdo->query(
                "SELECT * FROM jobs WHERE status = 'queued' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED"
            )->fetch();

            if ($row === false) {
                $this->pdo->commit();

                return null;
            }

            $this->pdo->prepare(
                "UPDATE jobs SET status = 'running', started_at = NOW(), attempts = attempts + 1 WHERE id = ?"
            )->execute([$row['id']]);

            $this->pdo->commit();

            $row['status'] = 'running';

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
            "UPDATE jobs SET status = 'ok', exit_code = 0, log_path = ?, finished_at = NOW() WHERE id = ?"
        )->execute([$logPath, $id]);
    }

    public function fail(int $id, string $message, ?string $logPath): void
    {
        // mbstring is optional here, so truncate without it when it is absent.
        $short = function_exists('mb_substr') ? mb_substr($message, 0, 2000) : substr($message, 0, 2000);

        $this->pdo->prepare(
            "UPDATE jobs SET status = 'error', exit_code = 1, error = ?, log_path = ?, finished_at = NOW() WHERE id = ?"
        )->execute([$short, $logPath, $id]);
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
                    SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS failed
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
            "SELECT COUNT(*) FROM jobs WHERE status IN ('queued','running')"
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
            "SELECT 1 FROM jobs
             WHERE type = 'create_site' AND status IN ('queued','running')
             AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.slug')) = ?
             LIMIT 1"
        );
        $stmt->execute([$slug]);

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
