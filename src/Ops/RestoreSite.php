<?php

declare(strict_types=1);

namespace SiteAnvil\Ops;

use PDO;
use SiteAnvil\Backups;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Database;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\Hosts;
use SiteAnvil\Site\Meta;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\SiteUser;
use SiteAnvil\Site\Size;
use SiteAnvil\Site\Wp;
use SiteAnvil\Support\Logger;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;

/**
 * Puts a backup back on the same site, or builds a new site from it when "as" is set.
 * An in-place restore makes a safety backup first, because it overwrites files and data.
 * Archives are checked for traversal, links and special files before root tar runs.
 */
final class RestoreSite implements Operation
{
    private const TIMEOUT = 1800;

    public function run(array $payload, Logger $log): array
    {
        $config = Config::load();
        $slug = Rules::slug($payload['slug'] ?? null);
        $as = $payload['as'] ?? null;
        $asSlug = is_string($as) && trim($as) !== '' ? Rules::slug($as) : '';

        $pdo = Db::connect($config);
        $instances = new Instances($pdo);
        $source = $instances->find($slug);

        if ($source === null) {
            throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
        }

        $backup = $this->backupRow(new Backups($pdo), (int) $source['id'], $payload);
        $backup = $this->validateBackupFiles($config, $slug, $backup);

        if ($asSlug === '' || $asSlug === $slug) {
            return $this->inPlace($config, $log, $instances, $backup, $source);
        }

        return $this->asNew($config, $log, $pdo, $instances, $backup, $source, $asSlug);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function backupRow(Backups $backups, int $instanceId, array $payload): array
    {
        $id = isset($payload['backup_id']) ? (int) $payload['backup_id'] : 0;
        $name = isset($payload['backup']) && is_string($payload['backup']) ? $payload['backup'] : '';
        $row = $id > 0 ? $backups->find($id) : ($name !== '' ? $backups->forFile($instanceId, $name) : null);

        if ($row === null) {
            throw new \RuntimeException('Backup not found. List the backups with: siteanvil backups ' . (string) ($payload['slug'] ?? ''));
        }

        if ((int) $row['instance_id'] !== $instanceId) {
            throw new \RuntimeException('That backup belongs to another site.');
        }

        return $row;
    }

    /**
     * Both backup files must be regular files inside the site's own backup folder.
     *
     * @param array<string, mixed> $backup
     * @return array<string, mixed>
     */
    private function validateBackupFiles(Config $config, string $slug, array $backup): array
    {
        $root = rtrim((string) $config->get('paths.backups'), '/');
        $dir = $root . '/' . $slug;

        foreach (['files_path', 'db_path'] as $key) {
            $file = (string) ($backup[$key] ?? '');

            if (!SitePath::isFileInside($file, $dir, true)) {
                throw new \RuntimeException("Refusing backup path outside the site backup folder: {$file}");
            }
        }

        return $backup;
    }

    /**
     * @param array<string, mixed> $backup
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function inPlace(Config $config, Logger $log, Instances $instances, array $backup, array $source): array
    {
        $slug = (string) $source['slug'];
        $id = (int) $source['id'];
        $path = SitePath::resolve($config, $source, false);
        $webroot = dirname($path);
        $instances->setStatus($id, 'creating');

        try {
            $log->info("Restoring {$slug} from backup #{$backup['id']} (" . basename((string) $backup['files_path']) . ')');
            $log->info('Making a safety backup of the current state first');

            $safety = (new BackupSite())->run(['slug' => $slug, 'label' => 'before restore'], $log);
            $log->info('Safety backup #' . $safety['backup_id'] . ' is ready');

            $this->clearDir($log, $path);
            $this->extract($log, (string) $backup['files_path'], $webroot, null, $slug, $path);

            if (!is_dir($path)) {
                throw new \RuntimeException("Extracting the backup did not create {$path}.");
            }

            SitePath::assertTreeSafe($path);
            $this->writeConfig($config, $log, $path, (string) $source['db_name'], (string) $source['db_user'], (string) $source['db_pass']);
            $this->importDatabase($config, $log, $path, (string) $backup['db_path']);
            Wp::chown($config, $log, $path);

            $instances->setStatus($id, 'running');
        } catch (\Throwable $e) {
            $instances->setStatus($id, 'error', 'Restore failed: ' . Redact::text($e->getMessage()));
            throw $e;
        }

        $fresh = $instances->findById($id);
        $source = $fresh ?? $source;
        $source['path'] = $path;

        try {
            Size::refresh($instances, $source, $log, true);
        } catch (\Throwable $e) {
            $log->warn('Could not measure the site size: ' . Redact::text($e->getMessage()));
        }

        $log->info("Site {$slug} is back from backup #{$backup['id']}");

        return [
            'restored' => $slug,
            'as' => $slug,
            'backup_id' => (int) $backup['id'],
            'safety_backup_id' => (int) $safety['backup_id'],
        ];
    }

    /**
     * @param array<string, mixed> $backup
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function asNew(Config $config, Logger $log, PDO $pdo, Instances $instances, array $backup, array $source, string $asSlug): array
    {
        $domain = $asSlug . '.' . (string) $config->get('sites.domain_suffix');
        $path = SitePath::forCreate($config, $asSlug);
        $php = Rules::phpVersion($source['php_version']);
        $dbName = Rules::dbName($asSlug);
        $dbPass = bin2hex(random_bytes(16));
        $adminUser = (string) $source['admin_user'];
        $adminEmail = (string) $source['admin_email'];
        $hosts = new Hosts((string) $config->get('paths.hosts'));
        $sourceSlug = (string) $source['slug'];

        if ($instances->find($asSlug) !== null) {
            throw new \RuntimeException("Site '{$asSlug}' already exists. Choose another name.");
        }

        if (is_dir($path) && (new \FilesystemIterator($path))->valid()) {
            throw new \RuntimeException("Directory {$path} is not empty. Move it away first.");
        }

        if ($hosts->has($domain)) {
            throw new \RuntimeException("/etc/hosts already has an entry for {$domain}.");
        }

        $id = $instances->insert([
            'slug' => $asSlug,
            'domain' => $domain,
            'path' => $path,
            'php_version' => $php,
            'db_name' => $dbName,
            'db_user' => $dbName,
            'db_pass' => $dbPass,
            'admin_user' => $adminUser,
            'admin_email' => $adminEmail,
        ]);

        $log->info("Building site {$asSlug} from backup #{$backup['id']} of {$sourceSlug}");

        try {
            SiteUser::ensure($config, $asSlug, $log);
            Database::create(Db::admin($config), $dbName, $dbPass, $log);
            $this->makeDir($path);
            $this->extract($log, (string) $backup['files_path'], $path, 1, $sourceSlug, $path);
            SitePath::assertTreeSafe($path);
            $this->writeConfig($config, $log, $path, $dbName, $dbName, $dbPass);
            $this->importDatabase($config, $log, $path, (string) $backup['db_path']);
            $this->replaceDomain($config, $log, $path, (string) $source['domain'], $domain);
            Meta::write($asSlug, $domain, $php, $dbName, $path);
            Wp::chown($config, $log, $path);

            (new Fpm($config))->install($asSlug, $php, $path, $log);
            (new Apache($config))->install($asSlug, $domain, $path, $php, $log);

            if (!$hosts->add($domain, $asSlug)) {
                throw new \RuntimeException("Could not add {$domain} to the hosts file.");
            }

            $instances->markRunning($id, $adminUser, $adminEmail, Size::bytes($path));
        } catch (\Throwable $e) {
            $log->error("Restore as {$asSlug} failed: " . Redact::text($e->getMessage()));
            $this->rollback($config, $log, $instances, $id, $asSlug, $path, $dbName, $php);
            throw $e;
        }

        $log->info("Site {$asSlug} is ready at http://{$domain} (admin user {$adminUser})");

        return [
            'restored' => $sourceSlug,
            'as' => $asSlug,
            'domain' => $domain,
            'url' => 'http://' . $domain,
            'backup_id' => (int) $backup['id'],
        ];
    }

    private function clearDir(Logger $log, string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException("Refusing to clear symbolic link {$path}.");
        }

        if (is_dir($path)) {
            $result = Process::run(['rm', '-rf', '--', $path], null, [], 600);

            if (!$result->ok()) {
                throw new \RuntimeException('Cannot clear ' . $path . ': ' . Redact::text($result->output()));
            }
        }

        $this->makeDir($path);
        $log->info("Cleared {$path}");
    }

    private function makeDir(string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException("Refusing to create symbolic link {$path}.");
        }

        if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
            throw new \RuntimeException("Cannot create {$path}.");
        }
    }

    /**
     * Check archive members, then unpack the archive with safe ownership and permission flags.
     * A strip of 1 drops the old site directory from the paths.
     */
    private function extract(Logger $log, string $archive, string $target, ?int $strip, string $expectedTop, string $checkDir): void
    {
        $this->assertArchiveSafe($log, $archive, $expectedTop);
        $this->makeDir($target);

        $command = ['tar', '-xzf', $archive, '-C', $target, '--no-same-owner', '--no-same-permissions'];

        if ($strip !== null) {
            $command[] = '--strip-components=' . $strip;
        }

        $log->info('$ tar -xzf ' . basename($archive) . ' -C ' . $target);
        $result = Process::run($command, null, [], self::TIMEOUT);

        if (!$result->ok()) {
            throw new \RuntimeException('tar failed: ' . Redact::text($result->output()));
        }

        SitePath::assertTreeSafe($checkDir);
    }

    private function assertArchiveSafe(Logger $log, string $archive, string $expectedTop): void
    {
        $names = Process::run(['tar', '-tzf', $archive], null, [], 120);

        if (!$names->ok()) {
            throw new \RuntimeException('Cannot read the archive: ' . Redact::text($names->output()));
        }

        $lines = preg_split('/\R/', trim($names->stdout)) ?: [];
        $seen = 0;

        foreach ($lines as $name) {
            if ($name === '') {
                continue;
            }

            $seen++;

            if (str_starts_with($name, '/') || str_contains($name, '\\')
                || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
                || preg_match('#(^|/)\.\.(/|$)#', $name) === 1) {
                throw new \RuntimeException('The archive contains an unsafe member name.');
            }

            $top = explode('/', rtrim($name, '/'))[0] ?? '';

            if ($top !== $expectedTop) {
                throw new \RuntimeException('The archive contains a member outside the site folder.');
            }
        }

        if ($seen === 0) {
            throw new \RuntimeException('The archive is empty.');
        }

        $verbose = Process::run(['tar', '-tvzf', $archive], null, [], 120);

        if (!$verbose->ok()) {
            throw new \RuntimeException('Cannot inspect the archive: ' . Redact::text($verbose->output()));
        }

        foreach (preg_split('/\R/', $verbose->stdout) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if (preg_match('/^[lhbcps]/', $line) === 1 || str_contains($line, ' link to ') || str_contains($line, ' -> ')) {
                throw new \RuntimeException('The archive contains a symbolic link, hard link or special file.');
            }
        }
    }

    private function writeConfig(Config $config, Logger $log, string $path, string $dbName, string $dbUser, string $dbPass): void
    {
        $host = 'localhost:' . (string) $config->get('db.socket');
        $configFile = $path . '/wp-config.php';

        if (is_link($configFile)) {
            throw new \RuntimeException('wp-config.php is a symbolic link. Refusing to run it.');
        }

        if (!is_file($configFile)) {
            Wp::run($config, $log, $path, [
                'config', 'create',
                '--dbname=' . $dbName,
                '--dbuser=' . $dbUser,
                '--dbpass=' . $dbPass,
                '--dbhost=' . $host,
                '--skip-check',
                '--quiet',
            ]);

            return;
        }

        foreach (['DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASSWORD' => $dbPass, 'DB_HOST' => $host] as $name => $value) {
            Wp::run($config, $log, $path, ['config', 'set', $name, $value, '--quiet']);
        }

        $log->info("Pointed wp-config.php at database {$dbName}");
    }

    private function importDatabase(Config $config, Logger $log, string $path, string $dump): void
    {
        $sql = $dump;

        if (str_ends_with($dump, '.gz')) {
            $result = Process::run(['gzip', '-dkf', $dump], null, [], self::TIMEOUT);

            if (!$result->ok()) {
                throw new \RuntimeException('gunzip failed: ' . Redact::text($result->output()));
            }

            $sql = substr($dump, 0, -3);
        }

        try {
            Wp::run($config, $log, $path, ['db', 'import', $sql, '--quiet'], self::TIMEOUT);
        } finally {
            if ($sql !== $dump) {
                @unlink($sql);
            }
        }

        $log->info('Imported the database dump');
    }

    private function replaceDomain(Config $config, Logger $log, string $path, string $oldDomain, string $newDomain): void
    {
        $from = 'http://' . $oldDomain;
        $to = 'http://' . $newDomain;

        $log->info("Replacing {$from} with {$to} in the database");

        Wp::run($config, $log, $path, [
            'search-replace', $from, $to, '--all-tables', '--quiet',
        ], self::TIMEOUT);
    }

    /** Best effort: log every failed step, never throw. */
    private function rollback(
        Config $config,
        Logger $log,
        Instances $instances,
        int $id,
        string $slug,
        string $path,
        string $dbName,
        string $php = ''
    ): void {
        $log->warn("Rolling back site {$slug}");

        try {
            (new Apache($config))->remove($slug, $log);
        } catch (\Throwable $e) {
            $log->warn('Rollback: vhost not removed: ' . Redact::text($e->getMessage()));
        }

        if ($php !== '') {
            try {
                (new Fpm($config))->remove($slug, $php, $log);
            } catch (\Throwable $e) {
                $log->warn('Rollback: PHP-FPM pool not removed: ' . Redact::text($e->getMessage()));
            }
        }

        try {
            (new Hosts((string) $config->get('paths.hosts')))->remove($slug);
        } catch (\Throwable $e) {
            $log->warn('Rollback: hosts line not removed: ' . Redact::text($e->getMessage()));
        }

        if (is_dir($path) && !is_link($path)) {
            $result = Process::run(['rm', '-rf', '--', $path], null, [], 300);

            if ($result->ok()) {
                $log->info("Rollback: removed {$path}");
            } else {
                $log->warn('Rollback: files not removed: ' . Redact::text($result->output()));
            }
        }

        SiteUser::remove($slug, $log);

        try {
            Database::drop(Db::admin($config), $dbName, $log);
        } catch (\Throwable $e) {
            $log->warn('Rollback: database not dropped: ' . Redact::text($e->getMessage()));
        }

        try {
            $instances->delete($id);
        } catch (\Throwable $e) {
            $log->warn('Rollback: instance row not deleted: ' . Redact::text($e->getMessage()));
        }
    }
}
