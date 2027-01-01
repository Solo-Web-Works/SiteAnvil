<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Simple line logger that writes to a file and to stdout.
 */
final class Logger
{
    /** @var resource|null */
    private $handle;

    public function __construct(private readonly string $path, private readonly bool $echo = true)
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create log directory {$dir}.");
        }

        $handle = fopen($path, 'ab');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open log file {$path}.");
        }

        @chmod($path, 0640);

        // Take the folder group, so a log written by the root worker stays readable
        // by the control-plane web user (root:www-data 0640) when the folder says so.
        $group = @filegroup($dir);

        if ($group !== false) {
            @chgrp($path, $group);
        }

        $this->handle = $handle;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function info(string $message): void
    {
        $this->write('INFO', $message);
    }

    public function warn(string $message): void
    {
        $this->write('WARN', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    private function write(string $level, string $message): void
    {
        $line = sprintf('[%s] %-5s %s', date('Y-m-d H:i:s'), $level, $message) . PHP_EOL;

        if ($this->handle !== null) {
            fwrite($this->handle, $line);
            fflush($this->handle);
        }

        if ($this->echo) {
            fwrite(STDOUT, $line);
        }
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
