<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Writes a file through a temporary file in the same folder, then renames it into place.
 * A failed write never leaves a half-written target file. A symbolic link at the target
 * is replaced, and the file behind the link is not touched.
 */
final class AtomicFile
{
    public static function write(string $path, string $contents, int $mode = 0644): void
    {
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory {$dir}.");
        }

        if (is_dir($path)) {
            throw new \RuntimeException("Cannot write {$path}: it is a directory.");
        }

        $tmp = $dir . '/.' . basename($path) . '.tmp-' . bin2hex(random_bytes(6));
        $oldUmask = umask(0077);
        $written = @file_put_contents($tmp, $contents, LOCK_EX);
        umask($oldUmask);

        if ($written === false) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write {$path}.");
        }

        @chmod($tmp, $mode);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot move the new file into place: {$path}.");
        }

        @chmod($path, $mode);
    }

    /** Put old contents back, or remove the file when there was no old file. */
    public static function restore(string $path, ?string $old, int $mode = 0644): void
    {
        if ($old === null) {
            @unlink($path);

            return;
        }

        try {
            self::write($path, $old, $mode);
        } catch (\Throwable) {
            // The caller is already handling the first error.
        }
    }
}
