<?php

declare(strict_types=1);

/*
 * Checks for third-party notices, license texts and the SPDX SBOM.
 * No database, no network, no root.
 * Run: php tests/license-check.php
 */

use SiteAnvil\Config;
use SiteAnvil\Support\Release;

require dirname(__DIR__) . '/src/autoload.php';

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        echo "ok   {$name}\n";
    } else {
        $failed++;
        echo "FAIL {$name}\n";
    }
}

function readText(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

$notices = readText($root . '/THIRD_PARTY_NOTICES.md');
$sbomText = readText($root . '/SBOM.spdx.json');
$installer = readText($root . '/install/install.sh');
$buildScript = readText($root . '/install/build-release.sh');

check('third-party notices file exists', $notices !== '');
check('SBOM file exists', $sbomText !== '');
check('release build script exists', $buildScript !== '');
check('release build script writes a checksum manifest', str_contains($buildScript, 'SHA256SUMS'));
check('release build script refuses dirty trees', str_contains($buildScript, 'status --porcelain') && str_contains($buildScript, 'uncommitted changes'));
check('release build script requires a tag', str_contains($buildScript, '--exact-match') && str_contains($buildScript, 'HEAD has no tag'));

$licenseFiles = [
    'licenses/WP-CLI-MIT.txt' => 'Permission is hereby granted, free of charge',
    'licenses/Apache-2.0.txt' => 'Apache License',
    'licenses/GPL-2.0.txt' => 'GNU GENERAL PUBLIC LICENSE',
    'licenses/Inter-OFL.txt' => 'SIL Open Font License',
    'licenses/SpaceGrotesk-OFL.txt' => 'SIL Open Font License',
    'licenses/SpaceMono-OFL.txt' => 'SIL Open Font License',
];

foreach ($licenseFiles as $file => $needle) {
    $text = readText($root . '/' . $file);
    check("license text exists: {$file}", strlen($text) > 500);
    check("license text has the expected terms: {$file}", str_contains($text, $needle));
    check("notices link to {$file}", str_contains($notices, $file));
}

foreach (['Inter-OFL.txt', 'SpaceGrotesk-OFL.txt', 'SpaceMono-OFL.txt'] as $file) {
    check("font license has a copyright line: {$file}", str_starts_with(readText($root . '/licenses/' . $file), 'Copyright '));
}

check('notices list the pinned WP-CLI version', str_contains($notices, Release::WP_CLI_VERSION));
check('notices list the pinned Adminer version', str_contains($notices, Release::ADMINER_VERSION));
check('notices point to the SBOM', str_contains($notices, 'SBOM.spdx.json'));
check('notices note that WordPress is not bundled', str_contains($notices, 'not bundled'));
check('notices note that OS packages are not pinned', str_contains($notices, 'not pinned'));

$sbom = json_decode($sbomText, true);
check('SBOM is valid JSON', is_array($sbom));
check('SBOM uses SPDX 2.3', is_array($sbom) && ($sbom['spdxVersion'] ?? '') === 'SPDX-2.3');
check('SBOM has a document namespace', is_array($sbom) && str_starts_with((string) ($sbom['documentNamespace'] ?? ''), 'https://'));

$packages = [];
foreach ((is_array($sbom) && is_array($sbom['packages'] ?? null)) ? $sbom['packages'] : [] as $package) {
    if (is_array($package) && isset($package['name'])) {
        $packages[(string) $package['name']] = $package;
    }
}

check('SBOM lists the application package', isset($packages['siteanvil']) && ($packages['siteanvil']['versionInfo'] ?? '') === Config::VERSION);

$wp = $packages['wp-cli'] ?? [];
check('SBOM lists WP-CLI with the pinned version', ($wp['versionInfo'] ?? '') === Release::WP_CLI_VERSION);
check('SBOM lists the WP-CLI download URL', ($wp['downloadLocation'] ?? '') === Release::WP_CLI_URL);
check('SBOM lists the WP-CLI SHA-256', ($wp['checksums'][0]['checksumValue'] ?? '') === Release::WP_CLI_SHA256);
check('SBOM lists the WP-CLI license', str_contains((string) ($wp['licenseDeclared'] ?? ''), 'MIT'));

$adminer = $packages['adminer'] ?? [];
check('SBOM lists Adminer with the pinned version', ($adminer['versionInfo'] ?? '') === Release::ADMINER_VERSION);
check('SBOM lists the Adminer download URL', ($adminer['downloadLocation'] ?? '') === Release::ADMINER_URL);
check('SBOM lists the Adminer SHA-256', ($adminer['checksums'][0]['checksumValue'] ?? '') === Release::ADMINER_SHA256);
check('SBOM lists the Adminer license', str_contains((string) ($adminer['licenseDeclared'] ?? ''), 'Apache-2.0') && str_contains((string) ($adminer['licenseDeclared'] ?? ''), 'GPL-2.0-only'));

$wordpress = $packages['wordpress'] ?? [];
check('SBOM lists WordPress', ($wordpress['downloadLocation'] ?? '') === 'https://wordpress.org/');
check('SBOM lists the WordPress license', ($wordpress['licenseDeclared'] ?? '') === 'GPL-2.0-or-later');

$fontPackages = [
    'Inter font (bundled subset)' => 'public/assets/fonts/inter-latin.woff2',
    'Space Grotesk font (bundled subset)' => 'public/assets/fonts/space-grotesk-latin.woff2',
    'Space Mono font (bundled subset)' => 'public/assets/fonts/space-mono-latin.woff2',
];
$fontFiles = glob($root . '/public/assets/fonts/*.woff2') ?: [];
check('all bundled font files are covered by the SBOM', count($fontFiles) === count($fontPackages));

foreach ($fontPackages as $name => $relative) {
    $package = $packages[$name] ?? [];
    $actual = is_file($root . '/' . $relative) ? hash_file('sha256', $root . '/' . $relative) : '';
    check("SBOM lists font file: {$relative}", ($package['packageFileName'] ?? '') === $relative);
    check("SBOM checksum matches font file: {$relative}", is_string($actual) && ($package['checksums'][0]['checksumValue'] ?? '') === $actual);
    check("SBOM lists the OFL license for {$name}", ($package['licenseDeclared'] ?? '') === 'OFL-1.1');
    check("notices list font: {$relative}", str_contains($notices, basename($relative)));
}

$relationships = (is_array($sbom) && is_array($sbom['relationships'] ?? null)) ? $sbom['relationships'] : [];
$described = false;
foreach ($relationships as $relationship) {
    if (is_array($relationship)
        && ($relationship['spdxElementId'] ?? '') === 'SPDXRef-DOCUMENT'
        && ($relationship['relationshipType'] ?? '') === 'DESCRIBES'
        && ($relationship['relatedSpdxElement'] ?? '') === 'SPDXRef-Package-siteanvil') {
        $described = true;
    }
}
check('SBOM document describes the application package', $described);

check('installer copies the license folder', str_contains($installer, 'install licenses') && str_contains($installer, 'install|licenses|config'));
check('installer copies the SBOM file', str_contains($installer, 'SBOM.spdx.json'));
check('installer records the release tag', str_contains($installer, 'tag=%s'));

echo "\npassed {$passed}, failed {$failed}\n";
exit($failed === 0 ? 0 : 1);
