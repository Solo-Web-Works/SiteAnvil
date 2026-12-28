# Third-party notices

SiteAnvil has no Composer or npm dependencies. It downloads the following third-party
programs and packages for its own use. The versions are pinned in
`src/Support/Release.php` and `install/install.sh` checks their SHA-256 sums.

| Component | Version | License | Source |
|---|---|---|---|
| WP-CLI | 3.0.1 | MIT | <https://github.com/wp-cli/wp-cli> |
| Adminer | 6.3.4 | Apache-2.0 OR GPL-2.0-only | <https://github.com/vrana/adminer> |
| WordPress | Latest release from wordpress.org (site controlled) | GPL-2.0-or-later | <https://wordpress.org/> |
| Inter font (bundled subset) | bundled | SIL Open Font License 1.1 | <https://fonts.google.com/specimen/Inter> |
| Space Grotesk font (bundled subset) | bundled | SIL Open Font License 1.1 | <https://fonts.google.com/specimen/Space+Grotesk> |
| Space Mono font (bundled subset) | bundled | SIL Open Font License 1.1 | <https://fonts.google.com/specimen/Space+Mono> |

WP-CLI and Adminer are downloaded at install time. WordPress, plugins and themes are
downloaded from wordpress.org by WP-CLI. This file lists the projects; it does not
replace their license texts.
