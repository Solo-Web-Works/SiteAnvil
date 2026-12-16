<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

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

        if ($json === false || file_put_contents($path . '/.siteanvil.json', $json . "\n") === false) {
            throw new \RuntimeException('Cannot write .siteanvil.json.');
        }
    }
}
