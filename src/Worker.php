<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;
use SiteAnvil\Ops\Registry;
use SiteAnvil\Support\Logger;

/**
 * Takes one queued job and runs it. Started by systemd as root (M0: also runnable as a dev user).
 */
final class Worker
{
    public function __construct(private readonly Config $config, private readonly PDO $pdo) {}

    /** @return bool True when a job was run. */
    public function runOnce(): bool
    {
        $queue = new JobQueue($this->pdo);
        $job = $queue->claim();

        if ($job === null) {
            return false;
        }

        $id = (int) $job['id'];
        $type = (string) $job['type'];
        $log = new Logger($this->logDir() . '/' . $id . '.log');

        $log->info("Job {$id} start: {$type}");

        try {
            $payload = json_decode((string) $job['payload'], true);
            if (!is_array($payload)) {
                throw new \RuntimeException('Job payload is not a JSON object.');
            }

            $result = Registry::make($type)->run($payload, $log);
            $log->info('Job result: ' . json_encode($result, JSON_UNESCAPED_SLASHES));
            $queue->finish($id, $log->path());

            return true;
        } catch (\Throwable $e) {
            $log->error($e->getMessage());
            $queue->fail($id, $e->getMessage(), $log->path());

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

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create log directory {$dir}.");
        }

        return $dir;
    }
}
