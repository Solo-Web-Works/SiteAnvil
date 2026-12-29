<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/** Small text helpers shared by operations and logs. */
final class Text
{
    /** Collapse white space and cut a long message to one short line. */
    public static function shorten(string $message, int $max = 400): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
        $max = max(1, $max);

        return strlen($message) > $max ? substr($message, 0, $max) . '...' : $message;
    }
}
