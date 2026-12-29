<?php

declare(strict_types=1);

namespace SiteAnvil\Cli;

use SiteAnvil\JobQueue;
use SiteAnvil\JobTypes;

/**
 * Waits for one job to end and prints its status and the end of its log.
 * The main CLI and plugin commands all use this class, so every command waits the same way.
 */
final class JobWaiter
{
    public static function wait(JobQueue $queue, int $id, int $timeout = 300): int
    {
        $deadline = time() + $timeout;
        $waiting = false;

        while (time() < $deadline) {
            $job = $queue->find($id);

            if ($job === null) {
                fwrite(STDERR, "siteanvil: job {$id} vanished." . PHP_EOL);

                return 1;
            }

            $status = (string) $job['status'];

            if (JobTypes::isFinished($status)) {
                if ($waiting) {
                    echo PHP_EOL;
                }

                echo "Job {$id}: {$status}" . PHP_EOL;

                if ($status === JobTypes::STATUS_ERROR) {
                    echo 'Error: ' . (string) ($job['error'] ?? 'unknown') . PHP_EOL;
                }

                $logPath = (string) ($job['log_path'] ?? '');
                if ($logPath !== '' && is_file($logPath)) {
                    echo '--- ' . $logPath . ' ---' . PHP_EOL;
                    echo self::tail($logPath, $status === JobTypes::STATUS_OK ? 12 : 25);
                }

                return $status === JobTypes::STATUS_OK ? 0 : 1;
            }

            if (!$waiting) {
                echo 'Waiting for the worker';
                $waiting = true;
            }

            echo '.';
            sleep(1);
        }

        fwrite(STDERR, PHP_EOL . "Job {$id} is still running. Check: siteanvil job:show {$id}" . PHP_EOL);

        return 1;
    }

    /** Last lines of a log file, with a trailing newline. */
    public static function tail(string $file, int $lines): string
    {
        $all = file($file, FILE_IGNORE_NEW_LINES) ?: [];

        return implode(PHP_EOL, array_slice($all, -max(1, $lines))) . PHP_EOL;
    }
}
