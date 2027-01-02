<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Db;
use SiteAnvil\Instances;
use SiteAnvil\Support\Process;
use SiteAnvil\Support\Redact;

/**
 * Publishes the dashboard and the .local site names over mDNS with Avahi.
 *
 * The siteanvil-mdns service runs serve(). It reads the state database every
 * few seconds and keeps one avahi-publish process per name. Each child gets the
 * server's current LAN address. A name stops when the site is stopped or
 * deleted, and comes back after a restart.
 */
final class Mdns
{
    /** @var array<string, array{proc: resource, pipes: array<int, resource>, address: string}> */
    private array $children = [];

    /** @var array<string, float> */
    private array $retryAt = [];

    private string $lastProblem = '';

    private float $lastProblemAt = 0.0;

    public function __construct(private readonly Config $config) {}

    public function enabled(): bool
    {
        return (bool) $this->config->get('mdns.enabled', true);
    }

    /**
     * Names this server should publish now.
     *
     * The dashboard host comes from web.base_url when it ends in .local, or
     * from siteanvil plus mdns.suffix. Sites must be running and have a .local
     * domain. The server's own <hostname>.local is already published by
     * avahi-daemon, so it is left out.
     *
     * @param list<array<string, mixed>> $sites
     * @return list<string>
     */
    public function names(array $sites): array
    {
        $names = [];
        $control = $this->controlHost();

        if ($control !== '') {
            $names[$control] = true;
        }

        foreach ($sites as $site) {
            if ((string) ($site['status'] ?? '') !== Instances::STATUS_RUNNING) {
                continue;
            }

            $domain = strtolower(trim((string) ($site['domain'] ?? '')));

            if (!str_ends_with($domain, '.local')) {
                continue;
            }

            try {
                $domain = Rules::domain($domain);
            } catch (\Throwable) {
                continue;
            }

            $names[$domain] = true;
        }

        $own = $this->ownHostName();

        if ($own !== '') {
            unset($names[$own]);
        }

        $list = array_keys($names);
        sort($list);

        return $list;
    }

    /**
     * Command to publish one name at one address.
     *
     * @return list<string>
     */
    public function command(string $name, string $address): array
    {
        $name = Rules::domain($name);

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) === false) {
            throw new \RuntimeException('Invalid mDNS address.');
        }

        $publish = (string) $this->config->get('mdns.publish', '/usr/bin/avahi-publish');

        if ($publish === '') {
            $publish = '/usr/bin/avahi-publish';
        }

        return [$publish, '-a', '-R', $name, $address];
    }

    /** The server's current IPv4 address, or empty text when it is unknown. */
    public function address(): string
    {
        $ip = (string) $this->config->get('mdns.ip', '/usr/sbin/ip');

        if ($ip === '' || !is_executable($ip)) {
            foreach (['/usr/sbin/ip', '/sbin/ip', '/usr/bin/ip', '/bin/ip'] as $candidate) {
                if (is_executable($candidate)) {
                    $ip = $candidate;
                    break;
                }
            }
        }

        if ($ip === '' || !is_executable($ip)) {
            return '';
        }

        try {
            $result = Process::run([$ip, '-4', 'route', 'get', '1.1.1.1'], null, [], 10);
        } catch (\Throwable) {
            return '';
        }

        if ($result->ok()
            && preg_match('/\bsrc\s+(\d{1,3}(?:\.\d{1,3}){3})\b/', $result->stdout, $match) === 1
            && filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $match[1];
        }

        return '';
    }

    /** Run until the service is stopped. */
    public function serve(): int
    {
        if (!$this->enabled()) {
            fwrite(STDOUT, 'mDNS publishing is off (mdns.enabled is false).' . PHP_EOL);

            return 0;
        }

        $interval = max(1, min(60, (int) $this->config->get('mdns.interval', 5)));
        $this->log('mDNS publisher started.');

        while (true) {
            try {
                $this->tick();
            } catch (\Throwable $e) {
                $this->problem('Publisher error: ' . $e->getMessage());
            }

            sleep($interval);
        }
    }

    /**
     * Make the running publishers match the wanted names and address.
     *
     * @param list<string> $names
     */
    public function reconcile(array $names, string $address): void
    {
        if ($address === '') {
            $this->stopAll();
            $this->problem('No local IPv4 address found. mDNS names are not published.');

            return;
        }

        $this->reapDead();

        $wanted = [];
        foreach ($names as $name) {
            try {
                $name = Rules::domain((string) $name);
            } catch (\Throwable) {
                continue;
            }

            if (str_ends_with($name, '.local')) {
                $wanted[$name] = true;
            }
        }

        foreach ($this->children as $name => $child) {
            if (!isset($wanted[$name]) || $child['address'] !== $address) {
                $this->stop($name);
            }
        }

        foreach (array_keys($wanted) as $name) {
            if (isset($this->children[$name])) {
                continue;
            }

            if (($this->retryAt[$name] ?? 0.0) > microtime(true)) {
                continue;
            }

            $this->start($name, $address);
        }
    }

    public function stopAll(): void
    {
        foreach (array_keys($this->children) as $name) {
            $this->stop($name);
        }
    }

    public function __destruct()
    {
        $this->stopAll();
    }

    private function tick(): void
    {
        try {
            $sites = (new Instances(Db::connect($this->config)))->all();
        } catch (\Throwable $e) {
            $this->problem('Cannot read sites: ' . $e->getMessage());

            return;
        }

        $this->reconcile($this->names($sites), $this->address());
    }

    private function controlHost(): string
    {
        $host = parse_url((string) $this->config->get('web.base_url', ''), PHP_URL_HOST);

        if (is_string($host)) {
            $host = strtolower(trim($host));

            if (str_ends_with($host, '.local')) {
                try {
                    return Rules::domain($host);
                } catch (\Throwable) {
                    // Fall through to the built-in dashboard name.
                }
            }
        }

        try {
            $suffix = Domain::suffix($this->config);

            if ($suffix === 'local' || str_ends_with($suffix, '.local')) {
                return Rules::domain('siteanvil.' . $suffix);
            }
        } catch (\Throwable) {
            // No usable dashboard name.
        }

        return '';
    }

    private function ownHostName(): string
    {
        $host = gethostname();

        if (!is_string($host) || $host === '') {
            return '';
        }

        $short = strtolower((string) strtok($host, '.'));

        if ($short === '') {
            return '';
        }

        try {
            return Rules::domain($short . '.local');
        } catch (\Throwable) {
            return '';
        }
    }

    private function start(string $name, string $address): void
    {
        try {
            $command = $this->command($name, $address);
        } catch (\Throwable $e) {
            $this->problem($e->getMessage());
            $this->retryAt[$name] = microtime(true) + 30;

            return;
        }

        if (!is_executable($command[0])) {
            $this->problem('mDNS tool not found: ' . $command[0] . '; install avahi-daemon and avahi-utils.');
            $this->retryAt[$name] = microtime(true) + 60;

            return;
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $proc = @proc_open($command, $descriptors, $pipes);

        if (!is_resource($proc)) {
            $this->problem('Could not start the mDNS publisher for ' . $name . '.');
            $this->retryAt[$name] = microtime(true) + 30;

            return;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $this->children[$name] = ['proc' => $proc, 'pipes' => $pipes, 'address' => $address];
        $this->retryAt[$name] = 0.0;
        $this->log("Publishing {$name} as {$address}");
    }

    private function stop(string $name): void
    {
        $child = $this->children[$name] ?? null;

        if ($child === null) {
            return;
        }

        unset($this->children[$name]);

        foreach ($child['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        @proc_terminate($child['proc']);
        @proc_close($child['proc']);
        $this->log("Stopped publishing {$name}");
    }

    private function reapDead(): void
    {
        foreach ($this->children as $name => $child) {
            $status = proc_get_status($child['proc']);

            if ($status !== false && $status['running']) {
                continue;
            }

            $output = '';
            foreach ([1, 2] as $index) {
                if (isset($child['pipes'][$index]) && is_resource($child['pipes'][$index])) {
                    $chunk = stream_get_contents($child['pipes'][$index]);
                    if (is_string($chunk) && trim($chunk) !== '') {
                        $output .= ' ' . trim($chunk);
                    }
                }
            }

            foreach ($child['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }

            $code = $status === false ? -1 : (int) $status['exitcode'];
            @proc_close($child['proc']);
            unset($this->children[$name]);
            $this->retryAt[$name] = microtime(true) + 30;
            $detail = $output === '' ? '' : ': ' . Redact::text(substr(trim($output), 0, 400));
            $conflict = $output !== '' && preg_match('/collision|already|in use|exists/i', $output) === 1;

            if ($conflict) {
                $this->log("mDNS name {$name} conflicts with another host or service{$detail}. It will be tried again.");
            } else {
                $this->log("Publisher for {$name} stopped (exit {$code}){$detail}. It will be tried again.");
            }
        }
    }

    private function log(string $message): void
    {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL);
    }

    private function problem(string $message): void
    {
        $message = Redact::text($message);

        if ($message === $this->lastProblem && (microtime(true) - $this->lastProblemAt) < 60) {
            return;
        }

        $this->lastProblem = $message;
        $this->lastProblemAt = microtime(true);
        $this->log($message);
    }
}
