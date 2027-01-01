<?php

declare(strict_types=1);

namespace SiteAnvil\Support;

/**
 * Pinned third-party releases. install/install.sh downloads these exact files,
 * Wp and the Adminer wrapper verify the hash before executing or loading them,
 * and doctor reports a mismatch as a failure.
 */
final class Release
{
    public const WP_CLI_VERSION = '3.0.1';
    public const WP_CLI_SHA256 = '9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161';
    public const WP_CLI_URL = 'https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar';

    public const ADMINER_VERSION = '6.3.4';
    public const ADMINER_SHA256 = '97c850d110c9b3207ccdea5f83c6314f2e4faacff2607e9d9d143ac89a826b70';
    public const ADMINER_URL = 'https://github.com/vrana/adminer/releases/download/v6.3.4/adminer-6.3.4.php';

    public static function sha256Matches(string $file, string $expected): bool
    {
        if ($expected === '' || !is_file($file) || !is_readable($file)) {
            return false;
        }

        $actual = @hash_file('sha256', $file);

        return is_string($actual) && hash_equals(strtolower($expected), strtolower($actual));
    }
}
