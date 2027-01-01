<?php

declare(strict_types=1);

/*
 * Small view helpers. Loaded for both the web app and the CLI (harmless there).
 */

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_bytes(int|float $bytes): string
{
    $bytes = (float) $bytes;

    if ($bytes < 1024) {
        return (int) $bytes . ' B';
    }

    foreach (['KB', 'MB', 'GB', 'TB'] as $unit) {
        $bytes /= 1024;

        if ($bytes < 1024) {
            return number_format($bytes, 1) . ' ' . $unit;
        }
    }

    return number_format($bytes, 1) . ' PB';
}

function fmt_time(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    $time = strtotime($value);

    return $time === false ? $value : date('Y-m-d H:i', $time);
}

function badge(string $status): string
{
    $known = ['running', 'creating', 'deleting', 'queued', 'ok', 'error', 'stopped'];

    $status = strtolower(trim($status));

    return 'badge badge-' . (in_array($status, $known, true) ? $status : 'unknown');
}
