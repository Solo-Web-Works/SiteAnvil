<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Instances;
use SiteAnvil\Support\Logger;

/**
 * Measures the disk use of a site folder and stores it on the instance row.
 */
final class Size
{
    /** Total bytes of the regular files under a path. Symbolic links are not followed. */
    public static function bytes(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }

        $total = 0;

        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $path,
                    \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO
                ),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            /** @var \SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->isLink() || !$file->isFile()) {
                    continue;
                }

                $total += (int) $file->getSize();
            }
        } catch (\Throwable $e) {
            // Return the size of what could be read.
        }

        return $total;
    }

    /**
     * Measure one site and store the result.
     *
     * @param array<string, mixed> $instance
     */
    public static function refresh(Instances $instances, array $instance, Logger $log, bool $quiet = false): int
    {
        $slug = (string) $instance['slug'];
        $bytes = self::bytes((string) $instance['path']);

        $instances->setSize((int) $instance['id'], $bytes);

        if (!$quiet) {
            $log->info("Disk use of {$slug}: {$bytes} bytes");
        }

        return $bytes;
    }
}
