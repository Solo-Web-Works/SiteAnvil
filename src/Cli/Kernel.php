<?php

declare(strict_types=1);

namespace SiteAnvil\Cli;

use SiteAnvil\Audit;
use SiteAnvil\Backups;
use SiteAnvil\Bulk;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Inventory;
use SiteAnvil\JobQueue;
use SiteAnvil\Migrator;
use SiteAnvil\Plugins\PluginManager;
use SiteAnvil\Site\Apache;
use SiteAnvil\Site\Fpm;
use SiteAnvil\Site\PhpSettings;
use SiteAnvil\Site\Rules;
use SiteAnvil\Site\SitePath;
use SiteAnvil\Site\Wp;
use SiteAnvil\StateBackup;
use SiteAnvil\Support\Logger;
use SiteAnvil\Web\Users;
use SiteAnvil\Worker;

final class Kernel
{
    public function __construct(private readonly Config $config) {}

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $args = array_slice($argv, 2);

        return match ($command) {
            'help', '--help', '-h' => $this->help(),
            'version', '--version', '-V' => $this->version(),
            'doctor' => (new Doctor($this->config))->run(),
            'db:migrate' => $this->migrate(),
            'job:list' => $this->jobList($args),
            'job:show' => $this->jobShow($args),
            'job:ping' => $this->jobPing(),
            'worker' => $this->worker($args),
            'site' => $this->site($args),
            'site:vhost' => $this->siteVhost($args),
            'site:php' => $this->sitePhp($args),
            'plugin:list' => $this->pluginList($args),
            'plugin:enable' => $this->pluginSetEnabled($args, true),
            'plugin:disable' => $this->pluginSetEnabled($args, false),
            'backup' => $this->backup($args),
            'restore' => $this->restore($args),
            'backups' => $this->backups($args),
            'backup:prune' => $this->backupPrune(),
            'state:backup' => $this->stateBackup(),
            'plugin' => $this->itemCommand('plugin', $args),
            'theme' => $this->itemCommand('theme', $args),
            'versions' => $this->versions($args),
            'user:create' => $this->userCreate($args),
            'user:passwd' => $this->userPasswd($args),
            'user:list' => $this->userList(),
            default => $this->pluginOrUnknown($command, $args),
        };
    }

    private function help(): int
    {
        $version = Config::VERSION;

        echo <<<TXT
        siteanvil {$version} — WordPress development control plane

        Usage: siteanvil <command> [options]

        Commands:
          doctor            Check PHP, database, wp-cli, Apache, the sudo helper and the schema.
          db:migrate        Apply pending SQL migrations.
          site:list         List the sites (same as "siteanvil site list").
          site:create NAME  Create a site and wait for the worker.
          site:delete NAME  Delete a site and wait for the worker.
          site:vhost NAME   Write the vhost again, e.g. for the new log paths. --all does every site.
          site:start NAME   Enable the vhost of a stopped site and wait. --all starts every running or stopped site.
          site:stop NAME    Disable the vhost of a running site and wait. --all stops every running or stopped site.
          site:size NAME    Measure the disk use of a site. --all does every site.
          site:php NAME     Show the PHP settings of a site. Add options to change them, or --reset for the defaults.
          plugin:list       List the control plane plugins and their state.
          plugin:enable ID  Turn a plugin on.
          plugin:disable ID Turn a plugin off.
          ssl [SITE]        Show the HTTPS state. Add enable, disable or renew and a site name to change it.
          core [SITE]       Show the WordPress core version. Add check or update and a site name to change it.
          backup NAME       Save the site files and database, then wait.
          restore NAME ID   Put a backup back. --as=other builds a new site from it.
          backups NAME      List the backups of one site.
          backup:prune      Remove backups older than the retention days.
          state:backup      Save the control plane database to the backup folder.
          plugin ACTION SITE ITEM...  Install, activate, deactivate, update or remove plugins on one site.
          theme ACTION SITE ITEM...   Install, activate or remove themes on one site.
          versions SITE...            Scan the plugins and themes of the sites and print the versions. --all does every running site.
          job:list [n]      Show the last n jobs (default 20).
          job:show ID       Show one job and the end of its log.
          job:ping          Queue a ping job. The worker runs it.
          worker            Run queued jobs. Use --once for one job, --loop to keep going.
          user:create NAME  Add a control plane login. Prints a password when you do not give one.
          user:passwd NAME  Set a new password for a login.
          user:list         List the control plane logins.
          version           Print the version.
          help              Print this text.

        Site options:
          site create blog --admin-user=keith --admin-email=me@localhost --plugin=classic-editor --no-wait
          site delete blog --keep-files --keep-db --no-wait
          site stop blog / site start blog
          site stop --all / site start --all
          site size --all
          site:php blog
          site:php blog --memory-limit=512M --max-execution-time=120 --upload-max-filesize=128M --post-max-size=128M
          site:php blog --reset

        Plugins, SSL and core updates:
          ssl                       List every site and its HTTPS state.
          ssl blog                  Show the HTTPS state of one site.
          ssl enable blog           Make a self-signed certificate and add port 443 to the vhost.
          ssl renew blog            Make a new certificate for the site.
          ssl disable blog          Remove the certificate and the port 443 vhost.
          core                      List every site and its WordPress core version.
          core blog                 Show the core version of one site.
          core check blog           Read the installed version and the latest wordpress.org version.
          core update blog          Update WordPress core and upgrade its database.
          The web pages are https://siteanvil.test/plugins, /plugins/ssl and /plugins/core
          Turn a plugin on or off at https://siteanvil.test/plugins or with plugin:enable/disable.

        Site logs:
          Each site writes logs/error.log and logs/access.log in its own folder.
          PHP errors go to error.log too, because PHP runs inside Apache.
          The web server refuses to serve the logs folder.

        Backup options:
          backup blog --label="before plugin test"
          restore blog 4
          restore blog blog-20261214-101500 --as=blog-old

        Bulk plugins and themes:
          plugin install blog classic-editor
          plugin activate blog classic-editor --no-wait
          theme install blog twentytwentyfour
          Plugin actions: install, activate, deactivate, update, remove.
          Theme actions: install, activate, remove.
          Remove deletes the plugin or theme files. An active theme is not deleted.
          For many sites at once, use the web page: https://siteanvil.test/bulk
          The Bulk page also starts or stops many sites at once (kind: site).

        Versions:
          versions blog             Scan one site and print the installed and wordpress.org versions.
          versions --all            Scan every running site.
          The web page is https://siteanvil.test/versions

        Examples:
          siteanvil doctor
          siteanvil site create blog
          siteanvil site list
          siteanvil job:show 3
          siteanvil worker --once

        TXT;

        return 0;
    }

    private function version(): int
    {
        echo 'siteanvil ' . Config::VERSION . PHP_EOL;

        return 0;
    }

    private function migrate(): int
    {
        try {
            $pdo = Db::connect($this->config);
            $applied = (new Migrator($pdo))->run();
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($applied === []) {
            echo 'Schema is up to date.' . PHP_EOL;

            return 0;
        }

        foreach ($applied as $file) {
            echo "Applied {$file}" . PHP_EOL;
        }

        return 0;
    }

    /** @param list<string> $args */
    private function userCreate(array $args): int
    {
        $name = '';
        $password = null;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--password=')) {
                $password = substr($arg, 11);
            } elseif (!str_starts_with($arg, '--') && $name === '') {
                $name = $arg;
            } else {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }
        }

        try {
            $name = Rules::username($name);
            $password = $password ?? self::password();
            self::checkPassword($password);

            $pdo = Db::connect($this->config);
            $users = new Users($pdo);

            if ($users->find($name) !== null) {
                throw new \RuntimeException("User '{$name}' already exists. Use: siteanvil user:passwd {$name}");
            }

            $users->create($name, $password);
            Audit::record($pdo, 'user.create', $name, 'ok', 'created from the CLI', 'cli', '');
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo "Created user '{$name}'." . PHP_EOL;
        echo "Password: {$password}" . PHP_EOL;
        echo 'Only the hash is stored. Change it with: siteanvil user:passwd ' . $name . PHP_EOL;

        return 0;
    }

    /** @param list<string> $args */
    private function userPasswd(array $args): int
    {
        $name = '';
        $password = null;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--password=')) {
                $password = substr($arg, 11);
            } elseif (!str_starts_with($arg, '--') && $name === '') {
                $name = $arg;
            } else {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }
        }

        try {
            $name = Rules::username($name);
            $password = $password ?? self::password();
            self::checkPassword($password);

            $pdo = Db::connect($this->config);
            $users = new Users($pdo);
            $user = $users->find($name);

            if ($user === null) {
                throw new \RuntimeException("User '{$name}' not found.");
            }

            $users->setPassword((int) $user['id'], $password);
            Audit::record($pdo, 'user.password', $name, 'ok', 'changed from the CLI', 'cli', '');
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo "New password for '{$name}': {$password}" . PHP_EOL;

        return 0;
    }

    private function userList(): int
    {
        try {
            $users = (new Users(Db::connect($this->config)))->all();
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($users === []) {
            return 0;
        }

        printf("%-20s %-20s %s\n", 'USER', 'LAST LOGIN', 'CREATED');

        foreach ($users as $user) {
            printf(
                "%-20s %-20s %s\n",
                (string) $user['username'],
                (string) ($user['last_login_at'] ?? '-'),
                (string) $user['created_at']
            );
        }

        return 0;
    }

    private static function password(): string
    {
        $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';

        for ($i = 0; $i < 20; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $out;
    }

    private static function checkPassword(string $password): void
    {
        Rules::password($password);
    }

    /** @param list<string> $args */
    private function jobList(array $args): int
    {
        $limit = isset($args[0]) && ctype_digit($args[0]) ? (int) $args[0] : 20;

        try {
            $jobs = (new JobQueue(Db::connect($this->config)))->recent($limit);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($jobs === []) {
            echo 'No jobs.' . PHP_EOL;

            return 0;
        }

        printf("%-6s %-12s %-9s %-20s %-6s %s\n", 'ID', 'TYPE', 'STATUS', 'CREATED', 'TRY', 'ERROR');

        foreach ($jobs as $job) {
            printf(
                "%-6s %-12s %-9s %-20s %-6s %s\n",
                $job['id'],
                $job['type'],
                $job['status'],
                (string) $job['created_at'],
                $job['attempts'],
                (string) ($job['error'] ?? '')
            );
        }

        return 0;
    }

    private function jobPing(): int
    {
        try {
            $id = (new JobQueue(Db::connect($this->config)))->enqueue('ping', ['message' => 'hello from the CLI']);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo "Queued job {$id}. Run: siteanvil worker --once" . PHP_EOL;

        return 0;
    }

    /** @param list<string> $args */
    private function worker(array $args): int
    {
        $once = in_array('--once', $args, true);
        $loop = in_array('--loop', $args, true);
        $sleep = 2;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--sleep=')) {
                $sleep = max(1, (int) substr($arg, 8));
            }
        }

        if (!$once && !$loop) {
            fwrite(STDERR, "siteanvil: choose --once or --loop." . PHP_EOL);

            return 2;
        }

        try {
            $lockDir = rtrim((string) $this->config->get('paths.logs'), '/');

            if (!is_dir($lockDir) && !mkdir($lockDir, 0750, true) && !is_dir($lockDir)) {
                throw new \RuntimeException('Cannot create the log directory for the worker lock.');
            }

            $lockHandle = @fopen($lockDir . '/worker.lock', 'c');

            if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
                fwrite(STDERR, 'siteanvil: another worker is already running.' . PHP_EOL);

                return 1;
            }

            @chmod($lockDir . '/worker.lock', 0640);
            $queue = new JobQueue(Db::connect($this->config));
            $recovered = $queue->recoverStale();

            if ($recovered > 0) {
                echo "Recovered {$recovered} job(s) left running by an earlier worker." . PHP_EOL;
            }

            $worker = new Worker($this->config, Db::connect($this->config));
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($once) {
            $ran = $worker->runOnce();
            echo $ran ? 'Ran one job.' . PHP_EOL : 'No queued jobs.' . PHP_EOL;

            return 0;
        }

        $worker->loop($sleep);

        return 0;
    }

    /** @param list<string> $args */
    private function site(array $args): int
    {
        $sub = $args[0] ?? 'list';
        $rest = array_slice($args, 1);

        return match ($sub) {
            'list', 'ls' => $this->siteList(),
            'create', 'add' => $this->siteCreate($rest),
            'delete', 'rm' => $this->siteDelete($rest),
            'vhost' => $this->siteVhost($rest),
            'start' => $this->siteState('start', $rest),
            'stop' => $this->siteState('stop', $rest),
            'size' => $this->siteSize($rest),
            default => $this->unknownSiteCommand($sub),
        };
    }

    private function siteList(): int
    {
        try {
            $sites = (new Instances(Db::connect($this->config)))->all();
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($sites === []) {
            echo 'No sites. Create one: siteanvil site create blog' . PHP_EOL;

            return 0;
        }

        printf("%-16s %-24s %-10s %-5s %-10s %s\n", 'SLUG', 'URL', 'STATUS', 'PHP', 'SIZE', 'ADMIN');

        foreach ($sites as $site) {
            printf(
                "%-16s %-24s %-10s %-5s %-10s %s\n",
                (string) $site['slug'],
                'http://' . $site['domain'],
                (string) $site['status'],
                (string) $site['php_version'],
                fmt_bytes((int) $site['size_bytes']),
                (string) $site['admin_user']
            );
        }

        return 0;
    }

    /** @param list<string> $args */
    private function siteCreate(array $args): int
    {
        $slug = '';
        $options = [
            'admin_user' => 'admin',
            'admin_email' => null,
            'php_version' => (string) $this->config->get('sites.php_version'),
            'plugins' => [],
            'wait' => true,
        ];

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--admin-user=')) {
                $options['admin_user'] = substr($arg, 13);
            } elseif (str_starts_with($arg, '--admin-email=')) {
                $options['admin_email'] = substr($arg, 14);
            } elseif (str_starts_with($arg, '--php=')) {
                $options['php_version'] = substr($arg, 6);
            } elseif (str_starts_with($arg, '--plugin=')) {
                $options['plugins'][] = substr($arg, 9);
            } elseif ($arg === '--no-wait') {
                $options['wait'] = false;
            } elseif (!str_starts_with($arg, '--') && $slug === '') {
                $slug = $arg;
            } else {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }
        }

        try {
            $slug = Rules::slug($slug);
            $payload = [
                'slug' => $slug,
                'admin_user' => Rules::adminUser($options['admin_user']),
                'php_version' => Rules::phpVersion($options['php_version']),
                'plugins' => Rules::plugins($options['plugins']),
            ];

            if ($options['admin_email'] !== null) {
                $payload['admin_email'] = Rules::email($options['admin_email']);
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        return $this->queueSiteJob('create_site', $payload, $options['wait'], $slug, 'http://' . $slug . '.' . $this->config->get('sites.domain_suffix'));
    }

    /** @param list<string> $args */
    private function siteDelete(array $args): int
    {
        $slug = '';
        $keepFiles = in_array('--keep-files', $args, true);
        $keepDb = in_array('--keep-db', $args, true);
        $wait = !in_array('--no-wait', $args, true);

        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--') && $slug === '') {
                $slug = $arg;
            } elseif (!str_starts_with($arg, '--')) {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }
        }

        try {
            $slug = Rules::slug($slug);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        return $this->queueSiteJob(
            'delete_site',
            ['slug' => $slug, 'keep_files' => $keepFiles, 'keep_db' => $keepDb],
            $wait,
            $slug,
            null
        );
    }

    /**
     * Write the vhost of one site, or of every site with --all, from the template.
     *
     * @param list<string> $args
     */
    private function siteVhost(array $args): int
    {
        $all = in_array('--all', $args, true);
        $slug = '';

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                continue;
            }

            if ($slug !== '') {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }

            $slug = $arg;
        }

        if (!$all && $slug === '') {
            fwrite(STDERR, 'siteanvil: give a site name, or --all for every site.' . PHP_EOL);

            return 2;
        }

        try {
            $instances = new Instances(Db::connect($this->config));

            if ($all) {
                $sites = $instances->all();
            } else {
                $site = $instances->find(Rules::slug($slug));
                $sites = $site === null ? [] : [$site];
            }

            if ($sites === []) {
                fwrite(STDERR, 'siteanvil: no such site.' . PHP_EOL);

                return 1;
            }

            $log = new Logger(rtrim((string) $this->config->get('paths.logs'), '/') . '/maintenance.log', false);
            $apache = new Apache($this->config);
            $fpm = new Fpm($this->config);
            $pdo = Db::connect($this->config);

            foreach ($sites as $item) {
                $itemSlug = (string) $item['slug'];
                $itemPath = SitePath::resolve($this->config, $item, true);
                $itemPhp = Rules::phpVersion($item['php_version']);
                $itemDomain = Rules::domain($item['domain']);
                $item['path'] = $itemPath;

                Wp::chown($this->config, $log, $itemPath);

                $pool = $fpm->install(
                    $itemSlug,
                    $itemPhp,
                    $itemPath,
                    $log,
                    PhpSettings::fromRow($item)
                );
                echo 'PHP-FPM pool written for ' . $itemSlug . ': ' . $pool . PHP_EOL;

                $apache->install(
                    $itemSlug,
                    $itemDomain,
                    $itemPath,
                    $itemPhp,
                    $log,
                    PluginManager::siteVhost($item, $pdo, $log)
                );

                echo 'Vhost written for ' . $itemSlug . ': ' . $apache->file($itemSlug) . PHP_EOL;
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        return 0;
    }

    /** @param list<string> $args */
    private function siteState(string $action, array $args): int
    {
        $all = in_array('--all', $args, true);
        $slug = '';
        $wait = !in_array('--no-wait', $args, true);

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                continue;
            }

            if ($slug !== '') {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }

            $slug = $arg;
        }

        if ($all) {
            if ($slug !== '') {
                fwrite(STDERR, "siteanvil: give a site name, or --all, not both." . PHP_EOL);

                return 2;
            }

            return $this->siteStateAll($action, $wait);
        }

        try {
            $slug = Rules::slug($slug);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        return $this->queueSiteJob('site_state', ['slug' => $slug, 'action' => $action], $wait, $slug, null);
    }

    /** Start or stop every running or stopped site as one bulk run (one job per site). */
    private function siteStateAll(string $action, bool $wait): int
    {
        try {
            $pdo = Db::connect($this->config);
            $slugs = [];

            foreach ((new Instances($pdo))->all() as $site) {
                if (in_array((string) $site['status'], ['running', 'stopped'], true)) {
                    $slugs[] = (string) $site['slug'];
                }
            }

            if ($slugs === []) {
                throw new \RuntimeException('No running or stopped sites.');
            }

            $bulk = new Bulk($pdo);
            $runId = $bulk->queue('site', $action, [], $slugs);
            $jobIds = $bulk->jobIds($runId);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo "Queued bulk run #{$runId}: {$action} " . count($slugs) . ' site(s).' . PHP_EOL;

        foreach ($jobIds as $jobId) {
            echo "Job #{$jobId}." . PHP_EOL;
        }

        if (!$wait) {
            echo 'Follow it with: siteanvil job:show ' . ($jobIds[0] ?? 0) . PHP_EOL;

            return 0;
        }

        $queue = new JobQueue($pdo);
        $status = 0;

        foreach ($jobIds as $jobId) {
            if ($this->waitForJob($queue, $jobId, 300) !== 0) {
                $status = 1;
            }
        }

        echo 'Result table: ' . rtrim((string) $this->config->get('web.base_url'), '/') . '/bulk/' . $runId . PHP_EOL;

        return $status;
    }

    /**
     * Show or change the PHP settings of one site.
     *
     * @param list<string> $args
     */
    private function sitePhp(array $args): int
    {
        $options = [
            '--memory-limit' => 'memory_limit',
            '--max-execution-time' => 'max_execution_time',
            '--upload-max-filesize' => 'upload_max_filesize',
            '--post-max-size' => 'post_max_size',
        ];
        $wait = !in_array('--no-wait', $args, true);
        $reset = in_array('--reset', $args, true);
        $slug = '';
        $changes = [];

        foreach ($args as $arg) {
            if ($arg === '--no-wait' || $arg === '--reset') {
                continue;
            }

            if (str_starts_with($arg, '--')) {
                $pos = strpos($arg, '=');
                $name = $pos === false ? $arg : substr($arg, 0, $pos);
                $value = $pos === false ? '' : substr($arg, $pos + 1);

                if (!isset($options[$name])) {
                    fwrite(STDERR, "siteanvil: unknown option '{$name}'." . PHP_EOL);

                    return 2;
                }

                $changes[$options[$name]] = $value;
                continue;
            }

            if ($slug !== '') {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }

            $slug = $arg;
        }

        if ($slug === '') {
            fwrite(STDERR, 'siteanvil: give a site name. Example: siteanvil site:php blog' . PHP_EOL);

            return 2;
        }

        if ($reset && $changes !== []) {
            fwrite(STDERR, 'siteanvil: use --reset alone, or give values.' . PHP_EOL);

            return 2;
        }

        try {
            $slug = Rules::slug($slug);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $instance = (new Instances(Db::connect($this->config)))->find($slug);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($instance === null) {
            fwrite(STDERR, "siteanvil: no such site '{$slug}'." . PHP_EOL);

            return 1;
        }

        if ($changes === [] && !$reset) {
            $this->printPhpSettings(PhpSettings::fromRow($instance));

            return 0;
        }

        if ($reset) {
            $settings = PhpSettings::defaults();
        } else {
            try {
                $settings = PhpSettings::parse(array_merge(PhpSettings::fromRow($instance), $changes));
            } catch (\RuntimeException $e) {
                fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

                return 2;
            }
        }

        $status = $this->queueSiteJob('site_php', ['slug' => $slug, 'settings' => $settings], $wait, $slug, null);

        if ($status === 0 && $wait) {
            $fresh = (new Instances(Db::connect($this->config)))->find($slug);

            if ($fresh !== null) {
                $this->printPhpSettings(PhpSettings::fromRow($fresh));
            }
        }

        return $status;
    }

    /** @param array<string, string> $settings */
    private function printPhpSettings(array $settings): void
    {
        foreach ($settings as $key => $value) {
            printf("%-20s %s\n", $key, $value);
        }
    }

    /** @param list<string> $args */
    private function pluginList(array $args): int
    {
        try {
            $pdo = Db::connect($this->config);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        $plugins = PluginManager::manifests();

        if ($plugins === []) {
            echo 'No plugins found in ' . PluginManager::dir() . PHP_EOL;

            return 0;
        }

        printf("%-8s %-8s %-5s %-8s %s\n", 'ID', 'VERSION', 'STATE', 'COMMAND', 'NAME');

        foreach ($plugins as $id => $manifest) {
            printf(
                "%-8s %-8s %-5s %-8s %s\n",
                $id,
                $manifest['version'] !== '' ? $manifest['version'] : '-',
                PluginManager::isEnabled($id, $pdo) ? 'on' : 'off',
                $manifest['command'] !== '' ? $manifest['command'] : '-',
                $manifest['name']
            );
        }

        return 0;
    }

    /** @param list<string> $args */
    private function pluginSetEnabled(array $args, bool $enabled): int
    {
        $id = strtolower(trim((string) ($args[0] ?? '')));

        if ($id === '' || str_starts_with($id, '--')) {
            fwrite(STDERR, 'siteanvil: give a plugin id. Example: siteanvil plugin:list' . PHP_EOL);

            return 2;
        }

        if (!isset(PluginManager::manifests()[$id])) {
            fwrite(STDERR, "siteanvil: plugin '{$id}' does not exist." . PHP_EOL);

            return 1;
        }

        try {
            PluginManager::setEnabled($id, $enabled, Db::connect($this->config));
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo "Plugin '{$id}' is " . ($enabled ? 'on' : 'off') . '.' . PHP_EOL;

        return 0;
    }

    /** @param list<string> $args */
    private function pluginOrUnknown(string $command, array $args): int
    {
        try {
            $code = PluginManager::cliCommand($command, $args, $this->config);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        return $code ?? $this->unknown($command);
    }

    /** @param list<string> $args */
    private function siteSize(array $args): int
    {
        $all = in_array('--all', $args, true);
        $wait = !in_array('--no-wait', $args, true);
        $slug = '';

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                continue;
            }

            if ($slug !== '') {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }

            $slug = $arg;
        }

        if (!$all && $slug === '') {
            fwrite(STDERR, 'siteanvil: give a site name, or --all for every site.' . PHP_EOL);

            return 2;
        }

        try {
            $slug = $all ? '' : Rules::slug($slug);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        $payload = $all ? ['all' => true] : ['slug' => $slug];
        $status = $this->queueSiteJob('measure_site', $payload, $wait, $all ? 'all sites' : $slug, null, 900);

        if ($status === 0 && $wait) {
            try {
                foreach ((new Instances(Db::connect($this->config)))->all() as $site) {
                    printf("%-16s %s\n", (string) $site['slug'], fmt_bytes((int) $site['size_bytes']));
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

                return 1;
            }
        }

        return $status;
    }

    private function stateBackup(): int
    {
        try {
            $config = $this->config;
            $log = new Logger(rtrim((string) $config->get('paths.logs'), '/') . '/maintenance.log', false);
            $result = StateBackup::run($config, $log);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo 'State backup: ' . $result['path'] . ' (' . fmt_bytes($result['size_bytes']) . ')' . PHP_EOL;

        foreach ($result['removed'] as $gone) {
            echo 'Removed old state backup ' . $gone . PHP_EOL;
        }

        return 0;
    }

    /** @param list<string> $args */
    private function backup(array $args): int
    {
        $slug = '';
        $label = '';
        $wait = true;

        foreach ($args as $arg) {
            if ($arg === '--no-wait') {
                $wait = false;
            } elseif (str_starts_with($arg, '--label=')) {
                $label = substr($arg, 8);
            } elseif (!str_starts_with($arg, '--') && $slug === '') {
                $slug = $arg;
            } else {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }
        }

        try {
            $slug = Rules::slug($slug);
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        return $this->queueSiteJob('backup_site', ['slug' => $slug, 'label' => $label], $wait, $slug, null, 1800);
    }

    /** @param list<string> $args */
    private function restore(array $args): int
    {
        $slug = '';
        $backup = '';
        $as = '';
        $wait = true;

        foreach ($args as $arg) {
            if ($arg === '--no-wait') {
                $wait = false;
            } elseif (str_starts_with($arg, '--as=')) {
                $as = substr($arg, 5);
            } elseif (!str_starts_with($arg, '--') && $slug === '') {
                $slug = $arg;
            } elseif (!str_starts_with($arg, '--') && $backup === '') {
                $backup = $arg;
            } else {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }
        }

        try {
            $slug = Rules::slug($slug);

            if ($backup === '') {
                throw new \RuntimeException("Give a backup: siteanvil backups {$slug} shows the ids and the files.");
            }

            $payload = ['slug' => $slug];

            if (ctype_digit($backup)) {
                $payload['backup_id'] = (int) $backup;
            } else {
                $payload['backup'] = $backup;
            }

            if ($as !== '') {
                $payload['as'] = Rules::slug($as);
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        return $this->queueSiteJob('restore_site', $payload, $wait, $slug, null, 1800);
    }

    /** @param list<string> $args */
    private function backups(array $args): int
    {
        try {
            $slug = Rules::slug($args[0] ?? '');
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $pdo = Db::connect($this->config);
            $instance = (new Instances($pdo))->find($slug);

            if ($instance === null) {
                throw new \RuntimeException("Site '{$slug}' is not managed by siteanvil.");
            }

            $rows = (new Backups($pdo))->forInstance((int) $instance['id'], 100);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($rows === []) {
            echo "No backups for {$slug}. Make one: siteanvil backup {$slug}" . PHP_EOL;

            return 0;
        }

        printf("%-5s %-20s %-20s %-10s %s\n", 'ID', 'CREATED', 'LABEL', 'SIZE', 'FILE');

        foreach ($rows as $row) {
            printf(
                "%-5s %-20s %-20s %-10s %s\n",
                (string) $row['id'],
                (string) $row['created_at'],
                (string) ($row['label'] !== '' ? $row['label'] : '-'),
                fmt_bytes((int) $row['size_bytes']),
                basename((string) $row['files_path'])
            );
        }

        return 0;
    }

    private function backupPrune(): int
    {
        try {
            $config = $this->config;
            $log = new Logger(rtrim((string) $config->get('paths.logs'), '/') . '/maintenance.log', false);
            $removed = (new Backups(Db::connect($config)))->prune($config, $log);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($removed === []) {
            echo 'No backups to remove.' . PHP_EOL;

            return 0;
        }

        foreach ($removed as $item) {
            echo 'Removed ' . $item . PHP_EOL;
        }

        return 0;
    }

    /**
     * One plugin or theme action on one site. Items run one by one; a failed item does not stop the rest.
     *
     * @param list<string> $args
     */
    private function itemCommand(string $kind, array $args): int
    {
        $wait = true;
        $pos = [];

        foreach ($args as $arg) {
            if ($arg === '--no-wait') {
                $wait = false;
            } elseif (str_starts_with($arg, '--')) {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            } else {
                $pos[] = $arg;
            }
        }

        $action = $pos[0] ?? '';
        $slug = $pos[1] ?? '';
        $items = array_slice($pos, 2);

        try {
            $action = Rules::action($kind, $action);
            $slug = Rules::slug($slug);
            $items = Rules::items($kind, $items);

            if ($items === []) {
                throw new \RuntimeException("Give at least one {$kind}: siteanvil {$kind} {$action} {$slug} <name>");
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $pdo = Db::connect($this->config);
            $runId = (new Bulk($pdo))->queue($kind, $action, $items, [$slug]);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        $jobIds = (new Bulk($pdo))->jobIds($runId);

        echo "Queued bulk run #{$runId} for '{$slug}': {$kind} {$action} " . implode(', ', $items) . PHP_EOL;

        foreach ($jobIds as $jobId) {
            echo "Job #{$jobId}." . PHP_EOL;
        }

        if (!$wait) {
            echo 'Follow it with: siteanvil job:show ' . ($jobIds[0] ?? 0) . PHP_EOL;

            return 0;
        }

        $queue = new JobQueue($pdo);
        $status = 0;

        foreach ($jobIds as $jobId) {
            if ($this->waitForJob($queue, $jobId, 1800) !== 0) {
                $status = 1;
            }
        }

        echo 'Result table: ' . rtrim((string) $this->config->get('web.base_url'), '/') . '/bulk/' . $runId . PHP_EOL;

        return $status;
    }

    /**
     * Scan the plugins and themes of the given sites (or every running site with --all),
     * wait for the jobs, and print the installed and wordpress.org versions.
     *
     * @param list<string> $args
     */
    private function versions(array $args): int
    {
        $all = in_array('--all', $args, true);
        $slugs = [];

        try {
            foreach ($args as $arg) {
                if (str_starts_with($arg, '--')) {
                    continue;
                }

                $slugs[] = Rules::slug($arg);
            }

            if (!$all && $slugs === []) {
                throw new \RuntimeException('Give a site name, or --all for every running site.');
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $pdo = Db::connect($this->config);
            $instances = new Instances($pdo);

            if ($all) {
                foreach ($instances->all() as $site) {
                    if ((string) $site['status'] === 'running') {
                        $slugs[] = (string) $site['slug'];
                    }
                }
            }

            $inventory = new Inventory($pdo);
            $jobIds = $inventory->queue($slugs);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        $queue = new JobQueue($pdo);
        $status = 0;

        foreach ($jobIds as $slug => $jobId) {
            echo "Queued version scan #{$jobId} for '{$slug}'." . PHP_EOL;

            if ($this->waitForJob($queue, $jobId, 900) !== 0) {
                $status = 1;
            }
        }

        $wanted = array_keys($jobIds);

        foreach ($inventory->grouped(false) as $group) {
            if (!in_array($group['site'], $wanted, true)) {
                continue;
            }

            echo PHP_EOL . $group['site'] . ' (scanned ' . fmt_time($group['scanned_at']) . ')' . PHP_EOL;

            foreach (['plugins' => 'PLUGIN', 'themes' => 'THEME'] as $field => $label) {
                foreach ($group[$field] as $item) {
                    printf(
                        "  %-6s %-32s %-8s %-12s %-12s %s\n",
                        $label,
                        $item['name'],
                        $item['status'],
                        $item['installed'],
                        $item['latest'] !== null && $item['latest'] !== '' ? $item['latest'] : '-',
                        $item['state']
                    );
                }
            }
        }

        return $status;
    }

    /** @param array<string, mixed> $payload */
    private function queueSiteJob(string $type, array $payload, bool $wait, string $slug, ?string $url, int $timeout = 300): int
    {
        try {
            $queue = new JobQueue(Db::connect($this->config));
            $id = $queue->enqueue($type, $payload);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        echo "Queued job {$id} ({$type}) for '{$slug}'." . PHP_EOL;

        if (!$wait) {
            echo "Follow it with: siteanvil job:show {$id}" . PHP_EOL;

            return 0;
        }

        $status = $this->waitForJob($queue, $id, $timeout);

        if ($status === 0 && $url !== null) {
            echo PHP_EOL . "Open {$url} in a browser (the hosts file points it to this server)." . PHP_EOL;
        }

        return $status;
    }

    private function waitForJob(JobQueue $queue, int $id, int $timeout = 300): int
    {
        $deadline = time() + $timeout;
        $waiting = false;

        while (time() < $deadline) {
            $job = $queue->find($id);

            if ($job === null) {
                fwrite(STDERR, "siteanvil: job {$id} vanished." . PHP_EOL);

                return 1;
            }

            $status = (string) $job['status'];

            if ($status === 'ok' || $status === 'error') {
                if ($waiting) {
                    echo PHP_EOL;
                }

                echo "Job {$id}: {$status}" . PHP_EOL;

                if ($status === 'error') {
                    echo 'Error: ' . (string) ($job['error'] ?? 'unknown') . PHP_EOL;
                }

                $logPath = (string) ($job['log_path'] ?? '');
                if ($logPath !== '' && is_file($logPath)) {
                    echo '--- ' . $logPath . ' ---' . PHP_EOL;
                    echo $this->tail($logPath, $status === 'ok' ? 12 : 25);
                }

                return $status === 'ok' ? 0 : 1;
            }

            if (!$waiting) {
                echo 'Waiting for the worker';
                $waiting = true;
            }

            echo '.';
            sleep(1);
        }

        fwrite(STDERR, PHP_EOL . "Job {$id} is still running. Check: siteanvil job:show {$id}" . PHP_EOL);

        return 1;
    }

    /** @param list<string> $args */
    private function jobShow(array $args): int
    {
        $id = isset($args[0]) && ctype_digit($args[0]) ? (int) $args[0] : 0;

        if ($id < 1) {
            fwrite(STDERR, 'siteanvil: give a job id. Example: siteanvil job:show 3' . PHP_EOL);

            return 2;
        }

        try {
            $job = (new JobQueue(Db::connect($this->config)))->find($id);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }

        if ($job === null) {
            fwrite(STDERR, "siteanvil: job {$id} not found." . PHP_EOL);

            return 1;
        }

        printf("ID:      %s\nType:    %s\nStatus:  %s\nCreated: %s\nStarted: %s\nFinished:%s\n", $job['id'], $job['type'], $job['status'], (string) $job['created_at'], (string) ($job['started_at'] ?? '-'), (string) ($job['finished_at'] ?? '-'));

        if (!empty($job['error'])) {
            echo 'Error:   ' . (string) $job['error'] . PHP_EOL;
        }

        $logPath = (string) ($job['log_path'] ?? '');
        if ($logPath !== '' && is_file($logPath)) {
            echo PHP_EOL . '--- ' . $logPath . ' ---' . PHP_EOL;
            echo $this->tail($logPath, 40);
        }

        return 0;
    }

    private function tail(string $file, int $lines): string
    {
        $all = file($file, FILE_IGNORE_NEW_LINES) ?: [];

        return implode(PHP_EOL, array_slice($all, -max(1, $lines))) . PHP_EOL;
    }

    private function unknownSiteCommand(string $sub): int
    {
        fwrite(STDERR, "siteanvil: unknown site command '{$sub}'. Use: site list, site create NAME, site delete NAME" . PHP_EOL);

        return 2;
    }

    private function unknown(string $command): int
    {
        fwrite(STDERR, "siteanvil: unknown command '{$command}'. Try: siteanvil help" . PHP_EOL);

        return 2;
    }
}
