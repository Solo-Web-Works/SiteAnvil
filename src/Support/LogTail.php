<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Reads the end of a job log, but only from the job log directory.
 */
final class LogTail
{
    public static function read(?string $path, string $baseDir, int $lines = 200): string
    {
        if ($path === null || $path === '' || is_link($path) || is_link($baseDir)) {
            return '';
        }

        $real = realpath($path);
        $base = realpath($baseDir);

        if ($real === false || $base === false) {
            return '';
        }

        if (!str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return '';
        }

        if (!is_readable($real)) {
            return '';
        }

        $all = @file($real, FILE_IGNORE_NEW_LINES);

        if ($all === false) {
            return '';
        }

        return implode("\n", array_slice($all, -max(1, $lines)));
    }
}
