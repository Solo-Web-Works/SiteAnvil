<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

/**
 * Adds and removes the one /etc/hosts line that each site needs.
 * Each managed line ends with the marker "# siteanvil:<slug>" so removal never touches other lines.
 * All changes take an exclusive lock on the hosts file.
 */
final class Hosts
{
    public function __construct(private readonly string $file = '/etc/hosts') {}

    public function add(string $domain, string $slug): bool
    {
        $domain = Rules::domain($domain);
        $slug = Rules::slug($slug);

        return $this->mutate(function (array $lines) use ($domain, $slug): array {
            foreach ($lines as $line) {
                if (preg_match('/^\s*\S+\s+' . preg_quote($domain, '/') . '(\s|$)/', $line) === 1) {
                    return [$lines, false];
                }
            }

            $lines[] = "127.0.0.1 {$domain} # siteanvil:{$slug}";

            return [$lines, true];
        });
    }

    public function remove(string $slug): bool
    {
        $slug = Rules::slug($slug);
        $marker = '# siteanvil:' . $slug;

        return $this->mutate(function (array $lines) use ($marker): array {
            $pattern = '/(?:^|\s)' . preg_quote($marker, '/') . '\s*$/';
            $kept = [];

            foreach ($lines as $line) {
                if (preg_match($pattern, $line) === 1) {
                    continue;
                }
                $kept[] = $line;
            }

            return [$kept, count($kept) !== count($lines)];
        });
    }

    public function has(string $domain): bool
    {
        $domain = Rules::domain($domain);

        foreach ($this->lines() as $line) {
            if (preg_match('/^\s*\S+\s+' . preg_quote($domain, '/') . '(\s|$)/', $line) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function lines(): array
    {
        if (!is_file($this->file)) {
            throw new \RuntimeException("Hosts file {$this->file} does not exist.");
        }

        $raw = (string) file_get_contents($this->file);
        $lines = preg_split('/\R/', $raw) ?: [];

        return array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
    }

    /**
     * Read, change and write the file under one exclusive lock.
     *
     * @param callable(list<string>): array{0: list<string>, 1: bool} $fn
     */
    private function mutate(callable $fn): bool
    {
        $handle = @fopen($this->file, 'c+');

        if ($handle === false) {
            throw new \RuntimeException("Hosts file {$this->file} does not exist or cannot be opened.");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException("Cannot lock the hosts file {$this->file}.");
            }

            $raw = stream_get_contents($handle);
            $lines = preg_split('/\R/', (string) $raw) ?: [];
            $lines = array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
            [$lines, $changed] = $fn($lines);

            if ($changed) {
                $body = implode(PHP_EOL, $lines) . PHP_EOL;
                rewind($handle);
                ftruncate($handle, 0);

                if (fwrite($handle, $body) === false) {
                    throw new \RuntimeException("Cannot write the hosts file {$this->file}.");
                }

                fflush($handle);
            }

            return $changed;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
