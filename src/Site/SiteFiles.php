<?php

declare(strict_types=1);

namespace SiteAnvil\Site;

use SiteAnvil\Config;
use SiteAnvil\Support\Logger;

/**
 * Ownership rule for site folders.
 *
 * After a root step writes inside a site folder (mkdir, archive unpack, metadata
 * file), the operation calls SiteFiles::handBack(). WP-CLI steps run as the site
 * user and do not change ownership, so they need no hand-back.
 */
final class SiteFiles
{
    /**
     * Give the site folder back to the site user and the web server group.
     * With $fatal false, a failure is only a warning in the job log.
     */
    public static function handBack(Config $config, Logger $log, string $path, bool $fatal = false): void
    {
        try {
            Wp::chown($config, $log, $path);
        } catch (\Throwable $e) {
            if ($fatal) {
                throw $e;
            }

            $log->warn('Could not give the site files to the site user: ' . $e->getMessage());
        }
    }
}
