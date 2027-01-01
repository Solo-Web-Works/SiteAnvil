<?php

declare(strict_types=1);

/*
 * Autoloader and helpers. No Composer on purpose: the server has none.
 */

if (defined('SITEANVIL_AUTOLOADED')) {
    return;
}

define('SITEANVIL_AUTOLOADED', true);

require __DIR__ . '/Web/helpers.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'SiteAnvil\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $parts = explode('/', $relative);

    // Plugin classes live in plugins/<id>/. For example SiteAnvil\Plugins\Ssl\Ssl -> plugins/ssl/Ssl.php.
    if (($parts[0] ?? '') === 'Plugins' && count($parts) >= 3) {
        $plugin = strtolower($parts[1]);
        $file = dirname(__DIR__) . '/plugins/' . $plugin . '/' . implode('/', array_slice($parts, 2)) . '.php';
    } else {
        $file = __DIR__ . '/' . $relative . '.php';
    }

    if (is_file($file)) {
        require $file;
    }
});
