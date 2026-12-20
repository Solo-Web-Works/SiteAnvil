<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Runs a command with an argument array. No shell is used, so shell injection is not possible.
 */
final class Process
{
    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @param string|null $stdoutFile Send standard output to this file instead of memory.
     */
    public static function run(array $command, ?string $cwd = null, array $env = [], int $timeout = 600, ?string $stdoutFile = null): ProcessResult
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => $stdoutFile !== null ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $start = microtime(true);

        $process = proc_open($command, $descriptors, $pipes, $cwd, $env === [] ? null : $env);

        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start command: ' . implode(' ', $command));
        }

        fclose($pipes[0]);
        $hasStdout = isset($pipes[1]) && is_resource($pipes[1]);

        if ($hasStdout) {
            stream_set_blocking($pipes[1], false);
        }

        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $exitCode = -1;

        while (true) {
            if ($hasStdout) {
                $stdout .= (string) stream_get_contents($pipes[1]);
            }

            $stderr .= (string) stream_get_contents($pipes[2]);

            $status = proc_get_status($process);

            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }

            if ($timeout > 0 && (microtime(true) - $start) > $timeout) {
                proc_terminate($process, 9);

                if ($hasStdout) {
                    fclose($pipes[1]);
                }

                fclose($pipes[2]);
                proc_close($process);

                throw new \RuntimeException(
                    'Command timed out after ' . $timeout . 's: ' . implode(' ', $command)
                );
            }

            usleep(50000);
        }

        if ($hasStdout) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }

        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($process);

        return new ProcessResult($exitCode, $stdout, $stderr);
    }
}
