<?php

declare(strict_types=1);

namespace SiteAnvil\Plugins;

/**
 * Shared argument parsing and error output for plugin CLI commands.
 */
final class PluginCli
{
    public static function error(string $message, int $code = 2): int
    {
        fwrite(STDERR, 'siteanvil: ' . $message . PHP_EOL);

        return $code;
    }

    /**
     * Parse "--no-wait", an action from $actions and an optional site slug.
     * Throws InvalidArgumentException with the user-facing message on bad input.
     *
     * @param list<string> $args
     * @param list<string> $actions
     * @return array{action: string, slug: string, no_wait: bool}
     */
    public static function parse(array $args, array $actions, string $label, string $example): array
    {
        $noWait = in_array('--no-wait', $args, true);
        $pos = [];

        foreach ($args as $arg) {
            if ($arg === '--no-wait') {
                continue;
            }

            if (str_starts_with($arg, '--')) {
                throw new \InvalidArgumentException("unknown option '{$arg}'.");
            }

            $pos[] = $arg;
        }

        $action = '';
        $slug = '';

        if (count($pos) === 2) {
            $action = $pos[0];
            $slug = $pos[1];
        } elseif (count($pos) === 1) {
            if (in_array($pos[0], $actions, true)) {
                $action = $pos[0];
            } else {
                $slug = $pos[0];
            }
        } elseif (count($pos) > 2) {
            throw new \InvalidArgumentException('too many arguments.');
        }

        if ($action !== '' && !in_array($action, $actions, true)) {
            throw new \InvalidArgumentException(
                "unknown {$label} action '{$action}'. Use " . self::joinActions($actions) . '.'
            );
        }

        if ($action !== '' && $slug === '') {
            throw new \InvalidArgumentException("give a site name. Example: siteanvil {$example}");
        }

        return ['action' => $action, 'slug' => $slug, 'no_wait' => $noWait];
    }

    /**
     * Parse a command that takes only an optional site slug.
     *
     * @param list<string> $args
     */
    public static function singleSlug(array $args): string
    {
        $slug = '';

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                throw new \InvalidArgumentException("unknown option '{$arg}'.");
            }

            if ($slug !== '') {
                throw new \InvalidArgumentException("unexpected argument '{$arg}'.");
            }

            $slug = $arg;
        }

        return $slug;
    }

    /** @param list<string> $actions */
    private static function joinActions(array $actions): string
    {
        if (count($actions) < 2) {
            return implode('', $actions);
        }

        $last = array_pop($actions);

        return implode(', ', $actions) . ' or ' . $last;
    }
}
