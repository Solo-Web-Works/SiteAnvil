<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use SiteAnvil\Support\Logger;

/**
 * Smoke test operation. It only writes a log line, so it is safe to run anywhere.
 */
final class Ping implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $message = isset($payload['message']) && is_string($payload['message']) ? $payload['message'] : 'ping';
        $log->info('Ping received: ' . $message);

        return [
            'pong' => true,
            'message' => $message,
            'at' => date('c'),
            'user' => function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '',
        ];
    }
}
