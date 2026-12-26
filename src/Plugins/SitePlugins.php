<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins;

use PDO;

/**
 * Per-site state of a plugin: the enabled flag and a small JSON data block.
 */
final class SitePlugins
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * The state of one plugin on one site. Missing rows mean off with no data.
     *
     * @return array{enabled: bool, data: array<string, mixed>}
     */
    public function state(int $instanceId, string $plugin): array
    {
        $stmt = $this->pdo->prepare('SELECT enabled, data FROM site_plugins WHERE instance_id = ? AND plugin = ?');
        $stmt->execute([$instanceId, $plugin]);
        $row = $stmt->fetch();

        if ($row === false) {
            return ['enabled' => false, 'data' => []];
        }

        return [
            'enabled' => (int) $row['enabled'] === 1,
            'data' => self::decode($row['data'] ?? null),
        ];
    }

    /** Save the state of one plugin on one site. */
    public function set(int $instanceId, string $plugin, bool $enabled, ?array $data): void
    {
        $json = $data === null || $data === [] ? null : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->pdo->prepare(
            'INSERT INTO site_plugins (instance_id, plugin, enabled, data)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), data = VALUES(data)'
        )->execute([$instanceId, $plugin, $enabled ? 1 : 0, $json]);
    }

    /** Remove every plugin row of a site. Used when the site is deleted. */
    public function deleteForInstance(int $instanceId): void
    {
        $this->pdo->prepare('DELETE FROM site_plugins WHERE instance_id = ?')->execute([$instanceId]);
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
