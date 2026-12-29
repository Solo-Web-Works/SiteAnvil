<?php

declare(strict_types=1);

/*
 * Copy this file to /etc/siteanvil/config.php (preferred) or config/config.php (local).
 * install/install.sh does the copy and fills in the database password.
 *
 * All other keys use the defaults in src/Config.php (Config::DEFAULTS).
 * Add a key here only when you want to change its default.
 */

return [
    'db' => [
        'pass' => '__DB_PASS__',
    ],

    'app' => [
        'secret' => '__APP_SECRET__',
    ],
];
