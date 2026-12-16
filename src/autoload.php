<?php

declare(strict_types=1);

/*
 * Autoloader and helpers. No Composer on purpose: the server has none.
 */

require __DIR__ . '/Web/helpers.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'SiteAnvil\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';

    if (is_file($file)) {
        require $file;
    }
});
