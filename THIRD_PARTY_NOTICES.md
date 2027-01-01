# Third-party notices

SiteAnvil has no Composer or npm dependencies. It uses the following third-party
programs and packages. The versions are pinned in `src/Support/Release.php` and
`install/install.sh` checks their SHA-256 sums. The machine-readable list is in
`SBOM.spdx.json`.

| Component | Version | License | License text | Source |
|---|---|---|---|---|
| WP-CLI | 3.0.1 | MIT | [licenses/WP-CLI-MIT.txt](licenses/WP-CLI-MIT.txt) | <https://github.com/wp-cli/wp-cli> |
| Adminer | 6.3.4 | Apache-2.0 OR GPL-2.0-only | [licenses/Apache-2.0.txt](licenses/Apache-2.0.txt), [licenses/GPL-2.0.txt](licenses/GPL-2.0.txt) | <https://github.com/vrana/adminer> |
| WordPress | Latest release from wordpress.org (site controlled) | GPL-2.0-or-later | [licenses/GPL-2.0.txt](licenses/GPL-2.0.txt) | <https://wordpress.org/> |
| Inter font (bundled subset) | bundled (`public/assets/fonts/inter-latin.woff2`) | SIL Open Font License 1.1 | [licenses/Inter-OFL.txt](licenses/Inter-OFL.txt) | <https://fonts.google.com/specimen/Inter> |
| Space Grotesk font (bundled subset) | bundled (`public/assets/fonts/space-grotesk-latin.woff2`) | SIL Open Font License 1.1 | [licenses/SpaceGrotesk-OFL.txt](licenses/SpaceGrotesk-OFL.txt) | <https://fonts.google.com/specimen/Space+Grotesk> |
| Space Mono font (bundled subset) | bundled (`public/assets/fonts/space-mono-latin.woff2`) | SIL Open Font License 1.1 | [licenses/SpaceMono-OFL.txt](licenses/SpaceMono-OFL.txt) | <https://fonts.google.com/specimen/Space+Mono> |

WP-CLI and Adminer are downloaded at install time and verified against the pinned
SHA-256 sums. WordPress, plugins and themes are downloaded from wordpress.org by
WP-CLI and are not bundled with SiteAnvil. The bundled font files are subsets with
their license and copyright notices in the files above.

The installer also uses OS packages from the distribution (PHP extensions, PHP-FPM,
Apache modules, MariaDB, `tar`, `gzip`, `openssl`, `curl` or `wget`). These packages
are not pinned by SiteAnvil; the distribution supplies their versions and licenses.
The release build and rollback steps are in `README.md`.
