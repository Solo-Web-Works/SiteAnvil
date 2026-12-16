<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

/**
 * Adds and removes the one /etc/hosts line that each site needs.
 * Each managed line ends with the marker "# siteanvil:<slug>" so removal never touches other lines.
 */
final class Hosts
{
    public function __construct(private readonly string $file = '/etc/hosts') {}

    public function add(string $domain, string $slug): bool
    {
        $lines = $this->lines();

        foreach ($lines as $line) {
            if (preg_match('/^\s*\S+\s+' . preg_quote($domain, '/') . '(\s|$)/', $line) === 1) {
                return false;
            }
        }

        $lines[] = "127.0.0.1 {$domain} # siteanvil:{$slug}";
        $this->write($lines);

        return true;
    }

    public function remove(string $slug): bool
    {
        $lines = $this->lines();
        $marker = '# siteanvil:' . $slug;
        $kept = [];

        foreach ($lines as $line) {
            if (str_contains($line, $marker)) {
                continue;
            }
            $kept[] = $line;
        }

        if (count($kept) === count($lines)) {
            return false;
        }

        $this->write($kept);

        return true;
    }

    public function has(string $domain): bool
    {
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

    /** @param list<string> $lines */
    private function write(array $lines): void
    {
        $body = implode(PHP_EOL, $lines) . PHP_EOL;

        if (file_put_contents($this->file, $body, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write the hosts file {$this->file}.");
        }
    }
}
