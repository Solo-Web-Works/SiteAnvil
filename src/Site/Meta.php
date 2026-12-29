<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Support\AtomicFile;

/**
 * Writes the small .siteanvil.json file in each site root. It holds no secrets.
 */
final class Meta
{
    public static function write(string $slug, string $domain, string $php, string $dbName, string $path): void
    {
        $meta = [
            'managed_by' => 'siteanvil',
            'slug' => $slug,
            'domain' => $domain,
            'php_version' => $php,
            'db_name' => $dbName,
            'created_at' => date('c'),
        ];

        $json = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $file = rtrim($path, '/') . '/.siteanvil.json';

        if (is_dir($file)) {
            throw new \RuntimeException('Cannot write .siteanvil.json: it is a directory.');
        }

        if ($json === false) {
            throw new \RuntimeException('Cannot write .siteanvil.json.');
        }

        // A rename replaces a symbolic link at the target and does not follow it.
        AtomicFile::write($file, $json . "\n", 0660);
    }
}
