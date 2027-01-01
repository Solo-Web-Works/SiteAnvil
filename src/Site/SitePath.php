<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;

/**
 * Computes and checks the filesystem path of a site.
 * Never trust instances.path from the state database: recompute it from the web root
 * and the validated slug, then reject symlinks, "..", and stored-path mismatches.
 */
final class SitePath
{
    public static function webroot(Config $config): string
    {
        $root = rtrim((string) $config->get('paths.webroot'), '/');

        if ($root === '' || !str_starts_with($root, '/')) {
            throw new \RuntimeException('Configured web root is invalid.');
        }

        return $root;
    }

    /** Path for a site that is about to be created. */
    public static function forCreate(Config $config, string $slug): string
    {
        $slug = Rules::slug($slug);
        $root = self::webroot($config);
        $path = $root . '/' . $slug;

        if (is_link($path)) {
            throw new \RuntimeException("Refusing to use symbolic link {$path}.");
        }

        if (file_exists($path) && !is_dir($path)) {
            throw new \RuntimeException("Path {$path} exists and is not a directory.");
        }

        return $path;
    }

    /**
     * Resolve the operational path of one instance row.
     *
     * @param array<string, mixed> $instance
     */
    public static function resolve(Config $config, array $instance, bool $mustExist = true): string
    {
        $slug = Rules::slug($instance['slug'] ?? null);
        $root = self::webroot($config);
        $rawExpected = $root . '/' . $slug;
        $stored = rtrim((string) ($instance['path'] ?? ''), '/');
        $realRoot = realpath($root);
        $path = $realRoot === false ? $rawExpected : $realRoot . '/' . $slug;

        if ($stored !== '' && $stored !== $rawExpected && $stored !== $path) {
            throw new \RuntimeException(
                "Site '{$slug}' has an unsafe path in the state database. Refusing to continue."
            );
        }

        if (is_link($path)) {
            throw new \RuntimeException("Site '{$slug}' path is a symbolic link. Refusing to continue.");
        }

        if (file_exists($path)) {
            if (!is_dir($path)) {
                throw new \RuntimeException("Site directory {$path} is not a directory.");
            }

            $real = realpath($path);

            if ($real === false || $real !== $path) {
                throw new \RuntimeException("Site '{$slug}' path does not resolve safely. Refusing to continue.");
            }

            if ($realRoot === false || dirname($real) !== $realRoot) {
                throw new \RuntimeException("Site '{$slug}' is not an immediate child of the web root.");
            }
        } elseif ($mustExist) {
            throw new \RuntimeException("Site directory {$path} is missing.");
        }

        return $path;
    }

    /** The real logs folder of a site, or an empty string when it is missing or a symlink. */
    public static function logDir(Config $config, array $instance): string
    {
        try {
            $site = self::resolve($config, $instance, true);
        } catch (\Throwable) {
            return '';
        }

        $logs = $site . '/logs';

        if (is_link($logs) || !is_dir($logs)) {
            return '';
        }

        $real = realpath($logs);

        if ($real === false || dirname($real) !== $site) {
            return '';
        }

        return $real;
    }

    /** Check that a path equals the expected site path without requiring it to exist. */
    public static function matches(Config $config, string $slug, string $path): string
    {
        $slug = Rules::slug($slug);
        $root = self::webroot($config);
        $rawExpected = $root . '/' . $slug;
        $realRoot = realpath($root);
        $expected = $realRoot === false ? $rawExpected : $realRoot . '/' . $slug;
        $path = rtrim($path, '/');

        if ($path !== $rawExpected && $path !== $expected) {
            throw new \RuntimeException("Path {$path} does not match the site '{$slug}'.");
        }

        if (is_link($expected)) {
            throw new \RuntimeException("Site '{$slug}' path is a symbolic link. Refusing to continue.");
        }

        return $expected;
    }

    /** True when a real path is a regular file inside the validated base directory. */
    public static function isFileInside(string $file, string $base, bool $mustExist = true): bool
    {
        if ($file === '' || str_contains($file, "\0") || is_link($file)) {
            return false;
        }

        $realBase = realpath($base);

        if ($realBase === false || !is_dir($realBase)) {
            return false;
        }

        $real = realpath($file);

        if ($real === false) {
            if ($mustExist || preg_match('#(^|/)\.\.(/|$)#', $file) === 1) {
                return false;
            }

            return str_starts_with($file, rtrim($base, '/') . '/');
        }

        return is_file($real) && str_starts_with($real, $realBase . DIRECTORY_SEPARATOR);
    }

    /** Reject symlinks and special files anywhere in an extracted tree. */
    public static function assertTreeSafe(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        if (is_link($dir)) {
            throw new \RuntimeException("Refusing to use symbolic link {$dir}.");
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new \RuntimeException('The archive contains a symbolic link: ' . $file->getFilename());
            }

            if (!$file->isFile() && !$file->isDir()) {
                throw new \RuntimeException('The archive contains a special file: ' . $file->getFilename());
            }
        }
    }
}
