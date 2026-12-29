<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Runs a command with an argument array, without a shell.
 *
 * This stops shell injection from argument text, but it does not make the command safe:
 * a command can still run site PHP or WordPress code, inherit the caller's environment
 * (including root), and write large or sensitive output. Errors are redacted by the
 * caller's command/result boundary. Output is capped at 1 MiB and the whole process
 * group is stopped on timeout.
 */
final class Process
{
    private const MAX_OUTPUT_BYTES = 1048576;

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
        $command = self::withProcessGroup($command);

        $process = proc_open($command, $descriptors, $pipes, $cwd, $env === [] ? null : $env);

        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start command: ' . Redact::command($command));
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
        $truncated = false;

        while (true) {
            if ($hasStdout) {
                $chunk = stream_get_contents($pipes[1]);
                $truncated = self::append($stdout, is_string($chunk) ? $chunk : '') || $truncated;
            }

            $chunk = stream_get_contents($pipes[2]);
            $truncated = self::append($stderr, is_string($chunk) ? $chunk : '') || $truncated;

            $status = proc_get_status($process);

            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }

            if ($timeout > 0 && (microtime(true) - $start) > $timeout) {
                self::killTree($process, (int) ($status['pid'] ?? 0));

                if ($hasStdout) {
                    fclose($pipes[1]);
                }

                fclose($pipes[2]);
                proc_close($process);

                throw new \RuntimeException(
                    'Command timed out after ' . $timeout . 's: ' . Redact::command($command)
                );
            }

            usleep(50000);
        }

        if ($hasStdout) {
            $chunk = stream_get_contents($pipes[1]);
            $truncated = self::append($stdout, is_string($chunk) ? $chunk : '') || $truncated;
            fclose($pipes[1]);
        }

        $chunk = stream_get_contents($pipes[2]);
        $truncated = self::append($stderr, is_string($chunk) ? $chunk : '') || $truncated;
        fclose($pipes[2]);
        proc_close($process);

        if ($truncated) {
            $stdout .= "\n[output truncated]";
            $stderr .= "\n[output truncated]";
        }

        return new ProcessResult($exitCode, $stdout, $stderr);
    }

    private static function append(string &$buffer, string $chunk): bool
    {
        if ($chunk === '') {
            return false;
        }

        $room = self::MAX_OUTPUT_BYTES - strlen($buffer);

        if ($room <= 0) {
            return true;
        }

        if (strlen($chunk) > $room) {
            $buffer .= substr($chunk, 0, $room);

            return true;
        }

        $buffer .= $chunk;

        return false;
    }

    /** @param list<string> $command @return list<string> */
    private static function withProcessGroup(array $command): array
    {
        if (function_exists('posix_kill') && is_executable('/usr/bin/setsid')) {
            return array_merge(['/usr/bin/setsid'], $command);
        }

        return $command;
    }

    private static function killTree($process, int $pid): void
    {
        if ($pid > 0 && function_exists('posix_kill')) {
            @posix_kill(-$pid, 9);
            @posix_kill($pid, 9);
        }

        @proc_terminate($process, 9);
    }
}
