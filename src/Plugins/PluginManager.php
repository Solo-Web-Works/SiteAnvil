<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins;

use PDO;
use SiteAnvil\Config;
use SiteAnvil\Support\Logger;

/**
 * Finds the plugins in plugins/, loads them and joins their hooks to the app.
 *
 * Each plugin folder holds a plugin.json manifest and one PHP class:
 *   plugins/<id>/plugin.json
 *   plugins/<id>/<Class>.php   (namespace SiteAnvil\Plugins\<Id>)
 *
 * A folder with no row in the plugins table is off until an admin turns it on.
 * Manifests and plugin instances are cached for the life of the process. Restart
 * the worker after a plugin change, or call reset() in a long-lived process.
 */
final class PluginManager
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $manifests = null;

    /** @var array<string, PluginInterface> */
    private static array $instances = [];

    public static function dir(): string
    {
        return Config::root() . '/plugins';
    }

    /**
     * Read the plugin manifests. The key is the plugin id.
     *
     * @return array<string, array{id: string, name: string, description: string, version: string, command: string, class: string, dir: string, page: bool}>
     */
    public static function manifests(): array
    {
        if (self::$manifests !== null) {
            return self::$manifests;
        }

        $out = [];

        foreach (glob(self::dir() . '/*/plugin.json') ?: [] as $file) {
            $dir = dirname($file);
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;

            if (!is_array($data)) {
                continue;
            }

            $id = strtolower(trim((string) ($data['id'] ?? '')));
            $class = ltrim((string) ($data['class'] ?? ''), '\\');

            if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/', $id) || basename($dir) !== $id || $class === '') {
                continue;
            }

            $out[$id] = [
                'id' => $id,
                'name' => (string) ($data['name'] ?? $id),
                'description' => (string) ($data['description'] ?? ''),
                'version' => (string) ($data['version'] ?? ''),
                'command' => (string) ($data['command'] ?? ''),
                'class' => $class,
                'dir' => $dir,
                'page' => !empty($data['page']),
            ];
        }

        ksort($out);

        return self::$manifests = $out;
    }

    /** Clear the in-process manifest and plugin cache after a plugin change. */
    public static function reset(): void
    {
        self::$manifests = null;
        self::$instances = [];
    }

    /**
     * Folder names in plugins/ that have a missing or invalid manifest and are
     * therefore skipped by manifests().
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $out = [];
        $manifests = self::manifests();

        foreach (glob(self::dir() . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $name = basename($folder);

            if (isset($manifests[$name])) {
                continue;
            }

            $file = $folder . '/plugin.json';

            if (!is_file($file)) {
                $out[] = "{$name}: plugin.json is missing";
                continue;
            }

            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;

            if (!is_array($data)) {
                $out[] = "{$name}: plugin.json is not valid JSON";
                continue;
            }

            $id = strtolower(trim((string) ($data['id'] ?? '')));
            $class = ltrim((string) ($data['class'] ?? ''), '\\');

            if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/', $id) || $name !== $id) {
                $out[] = "{$name}: plugin id does not match the folder name";
                continue;
            }

            if ($class === '') {
                $out[] = "{$name}: class is missing";
                continue;
            }

            $out[] = "{$name}: manifest was skipped";
        }

        return $out;
    }

    public static function get(string $id): ?PluginInterface
    {
        if (isset(self::$instances[$id])) {
            return self::$instances[$id];
        }

        $manifest = self::manifests()[$id] ?? null;

        if ($manifest === null) {
            return null;
        }

        $class = $manifest['class'];

        if (!class_exists($class)) {
            return null;
        }

        $plugin = new $class();

        if (!$plugin instanceof PluginInterface) {
            return null;
        }

        return self::$instances[$id] = $plugin;
    }

    public static function isEnabled(string $id, PDO $pdo): bool
    {
        $stmt = $pdo->prepare('SELECT enabled FROM plugins WHERE plugin = ?');
        $stmt->execute([$id]);
        $value = $stmt->fetchColumn();

        // Fail closed: a folder dropped into plugins/ is off until it is enabled.
        return $value === false ? false : (int) $value === 1;
    }

    public static function setEnabled(string $id, bool $enabled, PDO $pdo): void
    {
        $pdo->prepare(
            'INSERT INTO plugins (plugin, enabled) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)'
        )->execute([$id, $enabled ? 1 : 0]);
    }

    /**
     * Every worker operation the plugins add, keyed by operation name.
     *
     * @return array<string, class-string<\SiteAnvil\Ops\Operation>>
     */
    public static function operations(): array
    {
        $out = [];

        foreach (array_keys(self::manifests()) as $id) {
            $plugin = self::get($id);

            if ($plugin === null) {
                continue;
            }

            foreach ($plugin->operations() as $name => $class) {
                if (is_string($name) && is_string($class) && !isset($out[$name])) {
                    $out[$name] = $class;
                }
            }
        }

        return $out;
    }

    /**
     * Panels from enabled plugins for one site page.
     *
     * @param array<string, mixed> $site
     * @return list<array{id: string, title: string, template: string, data: array<string, mixed>}>
     */
    public static function sitePanels(array $site, PDO $pdo): array
    {
        $out = [];

        foreach (self::manifests() as $id => $manifest) {
            if (!self::isEnabled($id, $pdo)) {
                continue;
            }

            $plugin = self::get($id);

            if ($plugin === null) {
                continue;
            }

            try {
                $panel = $plugin->sitePanel($site, $pdo);
            } catch (\Throwable $e) {
                error_log("siteanvil: plugin {$id} panel failed: " . $e->getMessage());
                continue;
            }

            if ($panel === null) {
                continue;
            }

            $out[] = [
                'id' => $id,
                'title' => (string) ($panel['title'] ?? $manifest['name']),
                'template' => (string) ($panel['template'] ?? ''),
                'data' => is_array($panel['data'] ?? null) ? $panel['data'] : [],
            ];
        }

        return $out;
    }

    /**
     * Extra vhost data from enabled plugins, merged in plugin order.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    public static function siteVhost(array $site, PDO $pdo, ?Logger $log = null): array
    {
        $out = [];

        foreach (self::manifests() as $id => $manifest) {
            if (!self::isEnabled($id, $pdo)) {
                continue;
            }

            $plugin = self::get($id);

            if ($plugin === null) {
                continue;
            }

            try {
                $data = $plugin->vhostData($site, $pdo);
            } catch (\Throwable $e) {
                $message = "Plugin {$id} vhost data failed: " . $e->getMessage();
                if ($log !== null) {
                    $log->warn($message);
                } else {
                    error_log('siteanvil: ' . $message);
                }
                continue;
            }

            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $out[$key] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * Run one plugin web action for a site.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $post
     * @return array{job: string, payload: array<string, mixed>, verb: string}
     */
    public static function siteAction(string $id, string $action, array $site, array $post, PDO $pdo): array
    {
        $plugin = self::get($id);

        if ($plugin === null) {
            throw new \RuntimeException("Plugin '{$id}' does not exist.");
        }

        if (!self::isEnabled($id, $pdo)) {
            throw new \RuntimeException("Plugin '{$id}' is off. Turn it on in Plugins.");
        }

        return $plugin->siteAction($action, $site, $post, $pdo);
    }

    /**
     * Let every plugin remove what it keeps for a deleted site.
     *
     * @param array<string, mixed> $site
     */
    public static function siteDeleted(Config $config, PDO $pdo, array $site, Logger $log): void
    {
        foreach (self::manifests() as $id => $manifest) {
            if (!self::isEnabled($id, $pdo)) {
                continue;
            }

            $plugin = self::get($id);

            if ($plugin === null) {
                continue;
            }

            try {
                $plugin->siteDeleted($config, $pdo, $site, $log);
            } catch (\Throwable $e) {
                $log->warn("Plugin {$id} cleanup failed: " . $e->getMessage());
            }
        }
    }

    /**
     * Run a plugin CLI command. Returns null when no plugin owns the command.
     *
     * @param list<string> $args
     */
    public static function cliCommand(string $command, array $args, Config $config): ?int
    {
        foreach (self::manifests() as $id => $manifest) {
            if ($manifest['command'] === '' || $manifest['command'] !== $command) {
                continue;
            }

            $plugin = self::get($id);

            if ($plugin === null) {
                fwrite(STDERR, "siteanvil: plugin '{$id}' is broken (class not found)." . PHP_EOL);

                return 1;
            }

            $pdo = \SiteAnvil\Db::connect($config);

            if (!self::isEnabled($id, $pdo)) {
                fwrite(STDERR, "siteanvil: plugin '{$id}' is off. Turn it on: siteanvil plugin:enable {$id}" . PHP_EOL);

                return 1;
            }

            return $plugin->cli($args, $config);
        }

        return null;
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function doctorChecks(Config $config): array
    {
        $rows = [];
        $manifests = self::manifests();
        $dir = self::dir();

        if (!is_dir($dir)) {
            $rows[] = ['plugins', 'fail', "folder missing: {$dir}"];
        } else {
            $rows[] = ['plugins', 'ok', $manifests === [] ? 'none found' : implode(', ', array_keys($manifests))];
        }

        foreach (self::problems() as $problem) {
            $rows[] = ['plugins', 'warn', $problem];
        }

        foreach ($manifests as $id => $manifest) {
            $plugin = self::get($id);

            if ($plugin === null) {
                $rows[] = ['plugin ' . $id, 'fail', 'class not found: ' . $manifest['class']];
                continue;
            }

            try {
                $checks = $plugin->doctorChecks($config);
            } catch (\Throwable $e) {
                $rows[] = ['plugin ' . $id, 'warn', 'check failed: ' . $e->getMessage()];
                continue;
            }

            foreach ($checks as $row) {
                if (is_array($row) && count($row) >= 3) {
                    $rows[] = [(string) $row[0], (string) $row[1], (string) $row[2]];
                }
            }
        }

        return $rows;
    }
}
