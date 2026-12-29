<?php

declare(strict_types=1);

namespace SiteAnvil;

use PDO;

/**
 * Current plugin and theme versions from wordpress.org, kept in a small cache table.
 *
 * A fresh cache row is used as it is. A stale row is looked up again. When the
 * lookup fails (no network, bad response), the old value is kept.
 */
final class Repo
{
    /** Seconds a cached version stays fresh. */
    public const TTL = 21600;
    /** Most wordpress.org network lookups one scan may make. */
    public const MAX_LOOKUPS_PER_SCAN = 20;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * Latest wordpress.org version for one plugin or theme, or null when it is not in the repo.
     * When $lookups is given, a network lookup is skipped after $maxLookups; a stale cached value is used.
     */
    public function latest(string $kind, string $name, ?int &$lookups = null, int $maxLookups = self::MAX_LOOKUPS_PER_SCAN): ?string
    {
        $kind = $kind === 'theme' ? 'theme' : 'plugin';

        $stmt = $this->pdo->prepare('SELECT version, checked_at FROM repo_versions WHERE kind = ? AND name = ?');
        $stmt->execute([$kind, $name]);
        $row = $stmt->fetch();

        $cached = null;
        $fresh = false;

        if ($row !== false) {
            $cached = $row['version'] === null ? null : (string) $row['version'];
            $checked = strtotime((string) $row['checked_at']);
            $fresh = $checked !== false && (time() - $checked) < self::TTL;
        }

        if ($fresh) {
            return $cached;
        }

        if ($lookups !== null && $lookups >= $maxLookups) {
            return $cached;
        }

        if ($lookups !== null) {
            $lookups++;
        }

        $result = $this->fetch($kind, $name);

        if (!$result['ok']) {
            return $cached;
        }

        $this->store($kind, $name, $result['version']);

        return $result['version'];
    }

    /** @return array{ok: bool, version: ?string} */
    private function fetch(string $kind, string $name): array
    {
        $base = $kind === 'theme'
            ? 'https://api.wordpress.org/themes/info/1.2/'
            : 'https://api.wordpress.org/plugins/info/1.2/';
        $action = $kind === 'theme' ? 'theme_information' : 'plugin_information';

        $url = $base . '?' . http_build_query(['action' => $action, 'request' => ['slug' => $name]]);

        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'ignore_errors' => true,
                'header' => "User-Agent: siteanvil/" . Config::VERSION . "\r\n",
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        if ($body === false) {
            return ['ok' => false, 'version' => null];
        }

        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        $code = 0;

        if (preg_match('#\s(\d{3})(?:\s|$)#', (string) ($headers[0] ?? ''), $m) === 1) {
            $code = (int) $m[1];
        }

        $json = json_decode($body, true);

        // A slug that is not in the repo comes back as {"error": "..."}.
        if (is_array($json) && array_key_exists('error', $json)) {
            return ['ok' => true, 'version' => null];
        }

        if ($code !== 200 || !is_array($json)) {
            return ['ok' => false, 'version' => null];
        }

        $version = $json['version'] ?? null;

        if (!is_string($version) || $version === '') {
            return ['ok' => false, 'version' => null];
        }

        return ['ok' => true, 'version' => $version];
    }

    private function store(string $kind, string $name, ?string $version): void
    {
        $this->pdo->prepare(
            'INSERT INTO repo_versions (kind, name, version, checked_at) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE version = VALUES(version), checked_at = NOW()'
        )->execute([$kind, $name, $version]);
    }
}
