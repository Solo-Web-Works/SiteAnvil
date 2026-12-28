<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins\Database;

use PDO;
use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Plugins\BasePlugin;
use SiteAnvil\Site\Rules;

/**
 * Database plugin: show the database of each site and open it in AdminerEvo.
 */
final class Database extends BasePlugin
{
    public const ADMINER_VERSION = '4.8.4';
    public const ADMINER_PATH = '/vendor/adminerevo/adminer-4.8.4.php';
    public const ADMINER_SHA256 = 'e9a9bc2cc2ac46d6d92f008de9379d2b21a3764a5f8956ed68456e190814b149';

    public static function adminerFile(): string
    {
        return Config::root() . self::ADMINER_PATH;
    }

    public function webPage(array $sites, PDO $pdo): ?array
    {
        $config = $this->config();
        $rows = [];

        foreach ($sites as $site) {
            $info = $this->info($config, $site);

            $rows[] = [
                'slug' => (string) $site['slug'],
                'domain' => (string) $site['domain'],
                'status' => (string) $site['status'],
                'db_name' => $info['db_name'],
                'db_user' => $info['db_user'],
                'available' => $info['available'],
                'tables' => $info['tables'],
                'size_bytes' => $info['size_bytes'],
            ];
        }

        return [
            'title' => 'Site databases',
            'template' => __DIR__ . '/views/page.php',
            'data' => [
                'rows' => $rows,
                'adminerReady' => is_file(self::adminerFile()),
            ],
        ];
    }

    public function cli(array $args, Config $config): int
    {
        $slug = '';

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                fwrite(STDERR, "siteanvil: unknown option '{$arg}'." . PHP_EOL);

                return 2;
            }

            if ($slug !== '') {
                fwrite(STDERR, "siteanvil: unexpected argument '{$arg}'." . PHP_EOL);

                return 2;
            }

            $slug = $arg;
        }

        try {
            if ($slug !== '') {
                $slug = Rules::slug($slug);
            }
        } catch (\RuntimeException $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $instances = new Instances(Db::connect($config));

            if ($slug !== '') {
                $site = $instances->find($slug);

                if ($site === null) {
                    fwrite(STDERR, "siteanvil: no such site '{$slug}'." . PHP_EOL);

                    return 1;
                }

                $this->printSite($site, $this->info($config, $site), $config);

                return 0;
            }

            $sites = $instances->all();

            if ($sites === []) {
                echo 'No sites.' . PHP_EOL;

                return 0;
            }

            $this->printList($sites, $config);

            return 0;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'siteanvil: ' . $e->getMessage() . PHP_EOL);

            return 1;
        }
    }

    public function doctorChecks(Config $config): array
    {
        $file = self::adminerFile();
        $ok = is_file($file);
        $hash = $ok ? hash_file('sha256', $file) : false;
        $hashOk = is_string($hash) && hash_equals(self::ADMINER_SHA256, $hash);

        if (!$ok) {
            return [[
                'AdminerEvo',
                'warn',
                'not installed; run: sudo bash install/install.sh',
            ]];
        }

        return [[
            'AdminerEvo',
            $hashOk ? 'ok' : 'fail',
            $hashOk ? $file : 'checksum mismatch; run: sudo bash install/install.sh',
        ]];
    }

    private function config(): Config
    {
        return Config::load(getenv('SITEANVIL_CONFIG') ?: null);
    }

    /**
     * Read the name, user, table count and size of one site database.
     * The web app connects with the site database login, not as root.
     *
     * @param array<string, mixed> $site
     * @return array{db_name: string, db_user: string, db_host: string, available: bool, tables: int, size_bytes: int, detail: string}
     */
    private function info(Config $config, array $site): array
    {
        $dbName = (string) $site['db_name'];
        $dbUser = (string) $site['db_user'];
        $info = [
            'db_name' => $dbName,
            'db_user' => $dbUser,
            'db_host' => 'localhost',
            'available' => false,
            'tables' => 0,
            'size_bytes' => 0,
            'detail' => '',
        ];

        $socket = (string) $config->get('db.socket');

        try {
            $pdo = new PDO(
                "mysql:unix_socket={$socket};dbname={$dbName};charset=utf8mb4",
                $dbUser,
                (string) $site['db_pass'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) AS tables_count, COALESCE(SUM(data_length + index_length), 0) AS size_bytes
                 FROM information_schema.tables
                 WHERE table_schema = ?'
            );
            $stmt->execute([$dbName]);
            $row = $stmt->fetch();

            $info['available'] = true;
            $info['tables'] = (int) ($row['tables_count'] ?? 0);
            $info['size_bytes'] = (int) ($row['size_bytes'] ?? 0);
        } catch (\Throwable $e) {
            $info['detail'] = $e->getMessage();
        }

        return $info;
    }

    private function adminerUrl(Config $config, string $slug): string
    {
        // AdminerEvo auto-login needs the control-plane CSRF token, which the web page supplies.
        return rtrim((string) $config->get('web.base_url'), '/') . '/databases';
    }

    /** @param list<array<string, mixed>> $sites */
    private function printList(array $sites, Config $config): void
    {
        printf("%-16s %-24s %-24s %-8s %-10s %s\n", 'SLUG', 'DATABASE', 'USER', 'TABLES', 'SIZE', 'ADMINER');

        foreach ($sites as $site) {
            $info = $this->info($config, $site);
            printf(
                "%-16s %-24s %-24s %-8s %-10s %s\n",
                (string) $site['slug'],
                $info['db_name'],
                $info['db_user'],
                $info['available'] ? (string) $info['tables'] : '-',
                $info['available'] ? fmt_bytes($info['size_bytes']) : '-',
                $this->adminerUrl($config, (string) $site['slug'])
            );
        }
    }

    /**
     * @param array<string, mixed> $site
     * @param array{db_name: string, db_user: string, db_host: string, available: bool, tables: int, size_bytes: int, detail: string} $info
     */
    private function printSite(array $site, array $info, Config $config): void
    {
        printf("Site:        %s\n", (string) $site['slug']);
        printf("Database:    %s\n", $info['db_name']);
        printf("DB user:     %s\n", $info['db_user']);
        printf("DB host:     %s\n", $info['db_host']);
        printf("Tables:      %s\n", $info['available'] ? (string) $info['tables'] : 'not available');
        printf("Size:        %s\n", $info['available'] ? fmt_bytes($info['size_bytes']) : 'not available');
        printf("AdminerEvo:  %s\n", $this->adminerUrl($config, (string) $site['slug']));

        if (!is_file(self::adminerFile())) {
            echo 'AdminerEvo is not installed. Run: sudo bash install/install.sh' . PHP_EOL;
        }
    }
}
