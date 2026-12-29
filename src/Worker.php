<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;
use SiteAnvil\Ops\Registry;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Redact;

/**
 * Takes one queued job and runs it. Started by systemd as root.
 * Secrets are removed from the logged result and error text.
 */
final class Worker
{
    public function __construct(private readonly Config $config, private readonly PDO $pdo) {}

    /** @return bool True when a job was run. */
    public function runOnce(): bool
    {
        Audit::context('worker', '');
        $queue = new JobQueue($this->pdo);
        $job = $queue->claim();

        if ($job === null) {
            return false;
        }

        $id = (int) $job['id'];
        $type = (string) $job['type'];
        $log = null;
        $target = $type;

        try {
            $log = new Logger($this->logDir() . '/' . $id . '.log');
            $log->info("Job {$id} start: {$type}");

            $payload = json_decode((string) $job['payload'], true);
            if (!is_array($payload)) {
                throw new \RuntimeException('Job payload is not a JSON object.');
            }

            if (isset($payload['slug']) && is_string($payload['slug'])) {
                $target .= ':' . $payload['slug'];
            }

            $result = Registry::make($type, $payload)->run($payload, $log);
            $safe = Redact::result($result);
            $log->info('Job result: ' . json_encode($safe, JSON_UNESCAPED_SLASHES));
            $queue->finish($id, $log->path());
            Audit::record('job.ok', $target, JobTypes::STATUS_OK, 'job #' . $id);

            return true;
        } catch (\Throwable $e) {
            $message = Redact::text($e->getMessage());

            if ($log !== null) {
                $log->error($message);
            }

            $queue->fail($id, $message, $log?->path());
            Audit::record('job.error', $target, JobTypes::STATUS_ERROR, $message);

            return true;
        }
    }

    public function loop(int $sleepSeconds = 2): void
    {
        $sleepSeconds = max(1, $sleepSeconds);

        while (true) {
            if (!$this->runOnce()) {
                sleep($sleepSeconds);
            }
        }
    }

    private function logDir(): string
    {
        $dir = (string) $this->config->get('paths.logs') . '/jobs';

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create log directory {$dir}.");
        }

        return $dir;
    }
}
