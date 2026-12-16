<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Support\Logger;

/**
 * Entry point of /usr/sbin/siteanvil-apply, the one command allowed in the sudoers file.
 *
 * Reads one JSON object from stdin: {"op": "ping", "payload": {...}}.
 * Refuses everything that is not root and not in the allowlist.
 */
final class Apply
{
    public static function main(): int
    {
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            fwrite(STDERR, "siteanvil-apply must run as root.\n");

            return 1;
        }

        $raw = stream_get_contents(STDIN);
        if ($raw === false || trim($raw) === '') {
            fwrite(STDERR, "siteanvil-apply: empty stdin. Send {\"op\": ..., \"payload\": {...}}.\n");

            return 2;
        }

        try {
            $request = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            fwrite(STDERR, 'siteanvil-apply: invalid JSON: ' . $e->getMessage() . "\n");

            return 2;
        }

        if (!is_array($request) || !isset($request['op']) || !is_string($request['op'])) {
            fwrite(STDERR, "siteanvil-apply: missing string field \"op\".\n");

            return 2;
        }

        $payload = $request['payload'] ?? [];
        if (!is_array($payload)) {
            fwrite(STDERR, "siteanvil-apply: \"payload\" must be an object.\n");

            return 2;
        }

        $opName = $request['op'];
        $logDir = getenv('SITEANVIL_LOGS') ?: '/var/log/siteanvil';
        $log = new Logger($logDir . '/apply.log');

        try {
            $result = Registry::make($opName)->run($payload, $log);
            fwrite(STDOUT, json_encode(['ok' => true, 'op' => $opName, 'result' => $result], JSON_UNESCAPED_SLASHES) . "\n");

            return 0;
        } catch (\Throwable $e) {
            $log->error("op {$opName} failed: " . $e->getMessage());
            fwrite(STDOUT, json_encode(['ok' => false, 'op' => $opName, 'error' => $e->getMessage()]) . "\n");

            return 1;
        }
    }
}
