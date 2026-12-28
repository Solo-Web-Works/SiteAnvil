<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Ssl\Ops;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Ops\Operation;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Plugins\SitePlugins;
use SiteAnvil\Plugins\Ssl\CertStore;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Support\Logger;

/**
 * Turns self-signed HTTPS on, off or renewed for one site.
 * It writes the certificate files, rebuilds the vhost and saves the state row.
 */
final class SslManage implements Operation
{
    public function run(array $payload, Logger $log): array
    {
        $slug = Rules::slug($payload['slug'] ?? null);
        $action = is_string($payload['action'] ?? null) ? strtolower(trim((string) $payload['action'])) : '';

        if (!in_array($action, ['enable', 'disable', 'renew'], true)) {
            throw new \RuntimeException("Unknown SSL action '{$action}'. Use enable, disable or renew.");
        }

        $config = Config::load();
        $pdo = Db::connect($config);

        if (!PluginManager::isEnabled('ssl', $pdo)) {
            throw new \RuntimeException("Plugin 'ssl' is off. Turn it on in Plugins.");
        }

        $instances = new Instances($pdo);
        $instance = $instances->find($slug);

        if ($instance === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $id = (int) $instance['id'];
        $status = (string) $instance['status'];

        if ($status !== 'running' && $status !== 'stopped') {
            throw new \RuntimeException(
                "Site '{$slug}' is busy (status: {$status}). Wait for the current job to end."
            );
        }

        $domain = (string) $instance['domain'];
        $path = SitePath::resolve($config, $instance, false);
        $php = (string) $instance['php_version'];
        $plugins = new SitePlugins($pdo);
        $current = $plugins->state($id, 'ssl');
        $apache = new Apache($config);
        // A stopped site has no enabled vhost. Write the file but do not enable it.
        $enableVhost = $status === 'running';

        if ($action === 'disable') {
            if (!$current['enabled'] && !is_dir(CertStore::dir($config, $slug))) {
                $log->info("SSL is already off for {$slug}");

                return ['slug' => $slug, 'action' => 'disable', 'enabled' => false];
            }

            $log->info("Disabling SSL for {$slug}");
            CertStore::remove($config, $slug, $log);
            $plugins->set($id, 'ssl', false, null);

            try {
                $apache->install($slug, $domain, $path, $php, $log, [], $enableVhost);
            } catch (\Throwable $e) {
                // The certificate files are gone, so the site stays off HTTPS.
                // Write the plain vhost again when the failed test removed it.
                try {
                    $apache->install($slug, $domain, $path, $php, $log, [], $enableVhost);
                } catch (\Throwable $ignored) {
                    $log->warn('The vhost without SSL could not be written again: ' . $ignored->getMessage());
                }

                throw $e;
            }

            $log->info("HTTPS is off for {$slug}");

            return ['slug' => $slug, 'action' => 'disable', 'enabled' => false];
        }

        $force = $action === 'renew' || !$current['enabled'];
        $certPath = CertStore::certPath($config, $slug);
        $keyPath = CertStore::keyPath($config, $slug);
        $oldCert = null;
        $oldKey = null;

        if ($force && is_file($certPath)) {
            $oldCert = (string) file_get_contents($certPath);
            $oldKey = is_file($keyPath) ? (string) file_get_contents($keyPath) : null;
        }

        $verb = $action === 'renew' ? 'Renewing' : 'Enabling';
        $log->info("{$verb} SSL for {$slug} ({$domain})");

        try {
            $info = CertStore::ensure($config, $slug, $domain, $log, $force);
            $apache->install(
                $slug,
                $domain,
                $path,
                $php,
                $log,
                ['cert' => $info['cert'], 'key' => $info['key']],
                $enableVhost
            );
            $plugins->set($id, 'ssl', true, [
                'cert' => $info['cert'],
                'key' => $info['key'],
                'domain' => $domain,
                'issued_at' => $info['issued_at'],
                'expires_at' => $info['expires_at'],
            ]);
        } catch (\Throwable $e) {
            if ($force) {
                if ($oldCert !== null) {
                    @file_put_contents($certPath, $oldCert);
                    if ($oldKey !== null) {
                        @file_put_contents($keyPath, $oldKey);
                    }
                } else {
                    @unlink($certPath);
                    @unlink($keyPath);
                }
            }

            $plugins->set($id, 'ssl', $current['enabled'], $current['data'] === [] ? null : $current['data']);

            try {
                $old = $current['data'];
                $ssl = $current['enabled']
                    && isset($old['cert'], $old['key'])
                    && is_file((string) $old['cert'])
                    && is_file((string) $old['key'])
                    ? ['cert' => (string) $old['cert'], 'key' => (string) $old['key']]
                    : [];
                $apache->install($slug, $domain, $path, $php, $log, $ssl, $enableVhost);
            } catch (\Throwable $ignored) {
                $log->warn('The old vhost could not be written again: ' . $ignored->getMessage());
            }

            throw $e;
        }

        $log->info("HTTPS is on for {$slug} at https://{$domain} (certificate expires {$info['expires_at']})");

        return [
            'slug' => $slug,
            'action' => $action,
            'enabled' => true,
            'cert' => $info['cert'],
            'key' => $info['key'],
            'domain' => $domain,
            'issued_at' => $info['issued_at'],
            'expires_at' => $info['expires_at'],
        ];
    }
}
