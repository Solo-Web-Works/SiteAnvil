# Changelog

## 2027-01-01 — Feature: configurable Samba share path and reach-from-anywhere docs

Site pages no longer show a `<server>` placeholder for the Samba share. The host name and share name come from config, the path has a **Copy path** button and an **Open share** (`smb://`) link. The README now covers wildcard DNS and multicast forwarding for routed VLANs and VPNs, plus Samba setup, permissions, a fresh-workstation read/write test and Linux-created build files. The mDNS daemon now logs a clear conflict message and keeps retrying.

| File | Change |
|---|---|
| `src/Config.php` | Adds `samba.host` (`siteanvil.local`) and `samba.share` (`web`) defaults. |
| `src/Site/Samba.php` | New helper that validates the host and share and builds `\\host\share\slug` and `smb://host/share/slug`. |
| `src/Web/App.php`, `views/site_show.php`, `views/layout.php` | Passes the Samba path and link to the site page, shows a read-only path with copy and open actions, and loads `app.js` on every page. |
| `public/assets/app.js`, `public/assets/app.css` | Adds the copy button with a clipboard fallback and selects the path when copy is blocked. |
| `src/Site/Mdns.php` | Logs name conflicts with a clear message and retries every 30 seconds. |
| `tests/unit-security.php`, `tests/web-security.sh` | Cover Samba config defaults and validation, path/link output, mDNS stop/restart after deletion or restart, collision guards, restore-as-new domain rewrite and site page HTML. |
| `README.md` | Documents wildcard DNS, routed VLAN/VPN multicast notes, conflict/restart behavior, Samba setup, permissions and a fresh-workstation read/write test. |

### Tests

`php tests/unit-security.php` (185 passed), `php tests/license-check.php` (63 passed), `bash tests/security-regression.sh` (103 passed), `bash tests/web-security.sh` (73 passed).

## 2027-01-01 — Fix: service logs root-only after install

`doctor` failed with `log permissions /var/log/siteanvil/worker.log mode 0644 (root-only)` after an install. Systemd opens the `StandardOutput=append` log files itself, so `UMask=0077` on the unit did not make the new files root-only. The installer now creates `worker.log` and `mdns.log` with mode `0600` and owner `root:root`, and fixes an existing file's mode on rerun. `doctor` checks the mDNS log too.

| File | Change |
|---|---|
| `install/install.sh` | Creates `worker.log` and `mdns.log` as `root:root` mode `0600` before the services start, and resets the mode on rerun. |
| `src/Cli/Doctor.php` | Checks `mdns.log` as well as `worker.log` for root-only mode. |
| `README.md` | Corrects the security note: job logs are `0640`; worker and mDNS logs are `0600`. |
| `tests/unit-security.php` | Checks the installer log-mode step. |

## 2027-01-01 — Feature: mDNS site names with Avahi

New sites now use `<slug>.local` and the dashboard answers on `siteanvil.local`, so workstations on the same local network open them without hosts file edits. Avahi (`avahi-daemon`) publishes the names, and a new `siteanvil-mdns` service keeps one `avahi-publish -a -R` process per running site plus the dashboard, each with the server's current LAN IPv4 address. `.test` stays available for manual hosts-file setups: set `mdns.enabled` to `false` and new sites use `sites.domain_suffix` (`test`) as before. Existing sites keep their stored domain.

| File | Change |
|---|---|
| `src/Site/Domain.php` | Picks the suffix for new sites: `mdns.suffix` (`local`) when mDNS is on, `sites.domain_suffix` (`test`) when off. Validates the suffix; mDNS suffixes must be `local` or end in `.local`. |
| `src/Site/Mdns.php` | Avahi publisher. Publishes the dashboard host and every running `.local` site on the current IPv4 address (`ip -4 route get 1.1.1.1`), stops names for stopped or deleted sites, retries after Avahi restarts or name collisions, and skips the server's own `<hostname>.local`. |
| `src/Config.php` | Adds the `mdns` section (`enabled`, `suffix`, `publish`, `ip`, `interval`). Changes the default `web.base_url` to `https://siteanvil.local`. |
| `src/Ops/CreateSite.php`, `src/Ops/RestoreSite.php`, `src/Cli/Kernel.php`, `src/Web/App.php` | Use `Domain::for()` for new site domains and the new-site form hint; add the `siteanvil mdns` command and update CLI URLs and the create message. |
| `src/Cli/Doctor.php` | Adds the `mDNS publish` check: Avahi command present, `avahi-daemon` and `siteanvil-mdns` active; reports `disabled in config` when off. |
| `systemd/siteanvil-mdns.service` | New root service that runs `siteanvil mdns` and logs to `/var/log/siteanvil/mdns.log`. |
| `install/install.sh` | Installs and starts `avahi-daemon` and `avahi-utils`, installs and starts the `siteanvil-mdns` service, adds the `siteanvil.local` hosts line, updates configs that use the old `.test` dashboard URL, and makes the control certificate cover `siteanvil.local` and `siteanvil.test` (regenerates an old certificate without the `.local` name). |
| `etc/apache/siteanvil.test.conf` | Adds the `siteanvil.local` HTTP-to-HTTPS redirect and serves both `siteanvil.local` and `siteanvil.test` on port 443. |
| `tests/unit-security.php`, `tests/security-regression.sh` | Cover domain selection and fallback, mDNS name filtering and command building, address parsing, publisher start with a fake Avahi command, the new vhost/certificate/unit/installer checks, and `.local` create/delete hosts lines. |
| `README.md` | Documents mDNS names, manual hosts and `.test` fallbacks, required UDP port 5353, the new configuration keys and the installer changes. |

### Tests

`php tests/unit-security.php` (173 passed), `php tests/license-check.php` (63 passed), `bash tests/security-regression.sh` (103 passed), `bash tests/web-security.sh` (69 passed). All changed PHP files pass `php -l`; `install/install.sh` and `tests/security-regression.sh` pass `bash -n`. Not verified here: real Avahi labels, browser resolution on Windows/macOS/Linux, and a fresh VM install.

## 2027-01-01 — Release: v0.12.0-m10 tagged, official D-08 passed

Created tag `v0.12.0-m10` on commit `6b251e5` and built the official release tarball `dist/siteanvil-0.12.0-m10.tar.gz` with SHA-256 `45149cb3dbede6994364a0d4053948691817b4fe93eb835f740d625d610e8eff`. Two clean builds gave the same SHA-256.

- Clean install from the tagged tarball on a fresh Ubuntu 26.04.1 VM exited 0. `/srv/siteanvil/RELEASE` recorded `version=0.12.0-m10`, `commit=6b251e5...`, `tag=v0.12.0-m10`, `dirty=no`.
- Doctor passed with 0 failed, 0 warnings and 34 checks after the first state backup.
- All 135 runtime file checksums matched the tarball; the only extra installed file was the pinned Adminer download.
- Services were active and enabled; HTTPS responded and HTTP redirected to HTTPS.
- The tag is local until pushed. `notes/audit-results.md` records the full D-08 result.

## 2026-12-31 — Fix: deployment smoke tests on a clean VM

Ran the release-gate deployment smoke tests (D-01 to D-06 and D-08) on a clean Ubuntu 26.04.1 VM with Apache 2.4, PHP 8.5 mod_php and MariaDB 11.8. The tests found these issues:

- Site backup failed when the site user could not write into the root-only backup folder. `siteanvil backup blog` ran `wp db export <file>` in `/var/backups/siteanvil/<slug>`, which is `0700 root:root`, so MariaDB returned `Permission denied`.
- `doctor` failed on MariaDB 11.8 with `Undefined array key "host"` and rejected the Ubuntu default root login (`mysql_native_password` with `authentication_string='invalid'` plus `unix_socket` in `auth_or`).
- `doctor` as `www-data` tried a root database login and a schema `CREATE`, and reported false failures for root-only hosts and backup paths.
- Concurrent `state:backup` runs could pick the same file name and overwrite each other.
- `install/install.sh` hid doctor failures with `|| true`.
- `tests/web-security.sh` failed in a clean clone without ignored `vendor/adminer` (the missing Adminer file returns `503`, not `403`).

| File | Change |
|---|---|
| `src/Site/Wp.php` | `run()` and `output()` accept an optional stdout file and pass it to `Process::run()`. |
| `src/Ops/BackupSite.php` | Creates the `0600` database dump temp file as root, then runs `wp db export - --quiet` with stdout redirected to that file. The site user no longer writes into the backup folder. |
| `src/Cli/Doctor.php` | Reads `Host AS host`; accepts a disabled native root password (`authentication_string='invalid'`) only as a socket login and still runs the live no-password root probe; adds release, config permission, log permission, backup permission and worker unit checks; missing Adminer is a fail row; non-root runs show limited-view warnings and do not fail on root-only checks. |
| `src/Migrator.php` | Uses a plain `SHOW TABLES LIKE 'schema_migrations'` because MariaDB rejects a bound parameter there. The web user no longer falls through to `CREATE` and gets a false schema failure. |
| `src/StateBackup.php` | Takes an exclusive `flock` on the state backup folder; keeps the unique suffix check. |
| `install/install.sh` | Exits 1 with a clear message when doctor reports a failed check. |
| `plugins/database/Database.php` | Missing Adminer is a fail check, not a warning. |
| `tests/fixtures/fake-wp` | Writes `wp db export -` to stdout so the backup path is covered by `tests/security-regression.sh`. |
| `tests/web-security.sh` | The no-Adminer branch expects `503` so the suite passes offline in a clean clone. |
| `README.md` | Adds the Ubuntu 26.04 prerequisite package command and updates the doctor and installer notes. |
| `notes/audit-results.md` | Records the D-01 to D-06 and D-08 results and the remaining release-tag blocker. |

### Deployment smoke test results

- **D-01 pass:** fresh install from a clean tagged release tarball on a clean Ubuntu 26.04 VM. Doctor 0 failed, 0 warnings after the first state backup. Login, create site `smoke` (WordPress HTTP 200, 12 tables, vhost, pool, socket, hosts line, `--admin_password=***` in the job log, no password in the job result), and delete cleanup all passed.
- **D-02 pass:** installer rerun preserved users, two sites, SSL state, custom PHP settings, jobs, hosts and admin login. Backup creation passed after the fix. A second rerun was a no-op and kept the backup.
- **D-03 pass:** installed tree whitelist, no world permissions, config/log/backup/TLS/unit modes, pinned WP-CLI and Adminer hashes, RELEASE record and version display passed.
- **D-04 pass:** services active and enabled after boot; worker restarts after `kill -9`; a second worker exits 1 with `another worker is already running`.
- **D-05 pass:** tampered/missing WP-CLI and Adminer, pending migration, wrong PHP-FPM version, missing Apache tool, openssl, tar/gzip, pdo_mysql/zip/mbstring, unwritable hosts, passwordless MariaDB root, insecure config/log/backup modes, non-root worker unit and doctor output secret checks all produced the expected rows and exit codes. `www-data` doctor exits 0 with limited-view warnings; root gives the full checks. The installer exited 1 when doctor failed.
- **D-06 pass:** cron-like `env -i` state backup and prune worked; old state and site backups were removed and fresh ones kept; concurrent state backups made two distinct valid gzip files with no overwrite; no temp folders or secrets were left.
- **D-07 not run:** no old WP Dev install exists (non-blocking).
- **D-08 dry run passed; official tag blocked:** all tracked PHP files pass `php -l`; shell scripts pass `bash -n` and ShellCheck 0 warnings; license 63, unit 159, security-regression 101 and web-security 69 checks pass (54 in a clean clone without ignored vendor). A temporary clean clone with tag `v0.12.0-m10` built twice with the same SHA-256, excluded `.git`, `.tmp`, `notes`, `tests`, `vendor` and local config, and installed cleanly; `/srv/siteanvil/RELEASE` showed `tag=v0.12.0-m10 dirty=no` and doctor listed the release with 0 failed, 0 warnings. The real repository still has no tag and these fixes are uncommitted.

### Tests

`php tests/unit-security.php` (159 passed), `php tests/license-check.php` (63 passed), `bash tests/security-regression.sh` (101 passed), `bash tests/web-security.sh` (69 passed with Adminer, 54 passed in a clean clone), `sudo bash tests/root-isolation.sh` (5 passed on the VM), and the D-01 to D-06 checks above on the VM.

## 2026-12-30 — Fix: Adminer import used the 8 MB PHP-FPM default

On a host with the distro `php8.5-fpm.conf` Apache config enabled, its global `SetHandler` took over the control plane. The config tests for `mod_php8.c`, but PHP 8.5 loads `php_module`, so the test passed and the control plane ran in the default PHP-FPM pool. Adminer then used `/etc/php/8.5/fpm/php.ini` (`post_max_size = 8M`), not the control-plane mod_php config or the site's 64M pool. A 17 MB import failed with `POST Content-Length ... exceeds the limit of 8388608 bytes`.

| File | Change |
|---|---|
| `etc/apache/siteanvil.test.conf` | Sets the mod_php handler explicitly for the control plane. Sets `upload_max_filesize` and `post_max_size` to 512M for `/adminer/`, matching `LimitRequestBody`. |
| `install/install.sh` | Turns off the global `phpX.Y-fpm.conf` Apache config so site vhosts use their own sockets and the control plane stays on mod_php. |
| `views/site_show.php` | Notes that the site PHP settings do not set the Adminer import limit. |
| `tests/unit-security.php` | Checks the explicit mod_php handler, the Adminer PHP limits, and the installer `a2disconf`. |
| `README.md` | Notes that Adminer uses the control-plane limit, not the per-site PHP settings, and documents the handler fix. |
| `notes/audit-results.md` | Updates the unit test count to 159. |

### Tests

`php tests/unit-security.php` (159 passed), `php tests/license-check.php` (63 passed), `bash tests/security-regression.sh` (101 passed), `bash tests/web-security.sh` (69 passed).

## 2026-12-29 — Fix: Job log viewer showed no lines

The job page log stayed empty on the host. The web app only read the log after the job set `log_path` (at job end), and the root worker created job log files as `root:root` mode `0640`, so `www-data` could not read them. The WordPress admin password is not written to job logs or results by design (finding H-03); the site page now says how to set one.

| File | Change |
|---|---|
| `src/Web/App.php` | `jobLog()` falls back to `logs/jobs/<id>.log` while a job runs and `log_path` is still empty. |
| `src/Support/Logger.php` | Gives a new log file the group of its folder, so job logs written by the root worker are `root:www-data` mode `0640`. |
| `install/install.sh` | Sets existing job log files to `root:www-data` mode `0640` on a rerun. |
| `views/site_show.php` | Notes that the WordPress admin password is not stored or shown, and points to the README steps to set one. |
| `tests/web-security.sh` | Checks that a running job JSON response includes log lines before the job ends. |

### Tests

`php tests/unit-security.php`, `php tests/license-check.php`, `bash tests/security-regression.sh`, `bash tests/web-security.sh`.

## 2026-12-29 — Maintainability stage 8 (remaining partial fixes)

This stage closes the partial findings from `notes/audit-results.md`: N-08 (audit log outside the state database), N-09 (Adminer open rate limit), R-02 (central payload guard), R-04 (one chown rule), R-06 (central job type and status constants), R-09 (one rollback helper) and R-10 (shared shortener, plugin CLI parser, inventory mapping and retention cutoff). R-05 and S3-08 stay partial by design (plugin manifest cache and auto-discovery). No new runtime dependency was added.

### Added files

| File | Change |
|---|---|
| `src/Audit.php` | Rewritten: appends one JSON line per record to `paths.logs/audit.log` with `flock()` and mode `0640`/`0660`; no database writes. `record()` no longer takes a PDO. |
| `src/JobTypes.php` | Central job type names, job status names, active/finished helpers and dashboard labels. |
| `src/Ops/Payload.php` | Central job payload shape guard: key names, string size, control characters, nesting, item count and total size. |
| `src/Ops/SiteRollback.php` | One best-effort rollback helper for a failed site create or restore-as-new. |
| `src/Site/SiteFiles.php` | One ownership rule (`handBack()`) for site folders after a root step. |
| `src/Support/Text.php` | Shared one-line text shortener. |
| `src/Support/Retention.php` | Shared retention days and Unix-time cutoff for site and state backups. |
| `src/Plugins/PluginCli.php` | Shared plugin CLI argument parser and error output. |
| `sql/013_drop_audit_table.sql` | Drops the old `audit_log` state-database table. |

### Changed files

| File | Change |
|---|---|
| `src/Config.php` | Points `Audit` at `paths.logs/audit.log` on load; uses `Retention::DEFAULT_DAYS`. |
| `src/JobQueue.php`, `src/Worker.php`, `src/Inventory.php`, `src/Bulk.php`, `views/dashboard.php` | Use `JobTypes` constants and the central label helper. `JobQueue` binds job statuses as parameters. `Worker` calls `Registry::make($type, $payload)` so the payload guard runs. |
| `src/Ops/Registry.php` | Uses `JobTypes` keys and runs `Payload::guard()` before making an operation. |
| `src/Web/App.php`, `src/Cli/Kernel.php`, `src/Cli/JobWaiter.php`, `public/adminer/index.php` | Use `JobTypes` type and status constants, the new `Audit::record()` signature, and `Instances` status constants where applicable. Adminer auto-login is limited to 30 opens per user and IP in 5 minutes. |
| `src/Instances.php` | Adds instance status constants and binds the status in insert/start queries. |
| `src/Ops/CreateSite.php`, `src/Ops/RestoreSite.php` | Use `SiteRollback::run()` and `SiteFiles::handBack()`; duplicate rollback methods removed. |
| `src/Ops/ItemManage.php`, `src/Ops/ScanSite.php`, `src/Ops/SiteState.php`, `plugins/core/Ops/CoreManage.php` | Use `SiteFiles::handBack()` and `Text::shorten()`. |
| `src/Backups.php`, `src/StateBackup.php` | Use `Retention::cutoff()`; site backups compare the row timestamp in Unix time, the same as state backup files. |
| `src/Inventory.php` | One `rowValues()` mapping for both grouped views; `JobTypes` in pending queries. |
| `plugins/core/Core.php`, `plugins/ssl/Ssl.php`, `plugins/database/Database.php` | Use `PluginCli` for arguments and error output; core and SSL use `JobTypes` names. |
| `install/install.sh` | Creates `audit.log` as `root:www-data` mode `0660` without truncating it on rerun; removes the `audit_log` INSERT grant. |
| `tests/unit-security.php` | 27 new checks: audit file format and installer settings, Adminer throttle, job constants, payload guard, shared rollback/ownership helpers, text shortener, retention cutoff, plugin CLI parser and inventory mapping; updated audit checks. |
| `tests/security-regression.sh`, `tests/web-security.sh` | Audit checks read JSON lines from the log file; regression checks the `audit_log` table is gone and the file mode. |
| `README.md` | Documents the audit file, the Adminer open limit and the updated test descriptions. |
| `notes/audit-results.md` | Updates N-08, N-09, R-02, R-04, R-06, R-09, R-10 and the test counts. |

### Tests

`php tests/unit-security.php` (156 passed), `php tests/license-check.php` (63 passed), `bash tests/security-regression.sh` (101 passed), `bash tests/web-security.sh` (68 passed).

## 2026-12-29 — Maintainability stage 7 (atomic writes, cleanup, shared helpers)

This stage closes the remaining maintainability items from `notes/audit-results.md`: R-07 (one source of config defaults), R-09 (atomic config writes and failure cleanup), parts of R-10 (shared site guards and job waiter) and R-02 (shared site entry guards), plus the last stale comment. No new runtime dependency was added.

### Added files

| File | Change |
|---|---|
| `src/Support/AtomicFile.php` | Writes a file through a temporary file in the same folder, then renames it into place. Sets the file mode and replaces a symbolic link without following it. `restore()` puts the old file back or removes a new file when a config test fails. |
| `src/Cli/JobWaiter.php` | One job wait loop (status, error and log tail) shared by the CLI and plugin commands. |

### Changed files

| File | Change |
|---|---|
| `src/Instances.php` | Adds `findOrFail()`, `assertIdle()` and `assertRunning()` with the shared site error messages. |
| `src/Ops/DeleteSite.php`, `MeasureSite.php`, `RestoreSite.php`, `SiteState.php`, `SitePhp.php`, `ScanSite.php`, `ItemManage.php`, `BackupSite.php` | Use the shared site finder and status guards. |
| `src/Bulk.php`, `src/Inventory.php`, `plugins/core/Core.php`, `plugins/core/Ops/CoreManage.php`, `plugins/ssl/Ssl.php`, `plugins/ssl/Ops/SslManage.php` | Use the shared site finder, status guards and job waiter. |
| `src/Cli/Kernel.php` | Uses `JobWaiter` for waiting and log tails; uses `findOrFail()` for backup lists. |
| `src/Ops/RestoreSite.php` | Unpacks the database dump into a private temporary folder beside the backup, gives the copy to the site user, and removes it in `finally`. The shared `.sql.gz` file is never changed. |
| `src/Ops/BackupSite.php` | Removes partial dump, gzip and tar files when a step fails, and removes the dump if packing fails, so no orphan file is left. |
| `src/Site/Apache.php`, `src/Site/Fpm.php`, `src/Site/Meta.php` | Use `AtomicFile` for vhost, pool and metadata writes and for config-test rollback. |
| `plugins/ssl/CertStore.php` | Creates the certificate and key in temporary files, sets their modes, then renames them into place. A failed run keeps the old certificate. |
| `plugins/ssl/Ops/SslManage.php` | Restores the old certificate and key through `AtomicFile` with their original modes (0644 and 0600). |
| `config/config.example.php` | Keeps only the `db.pass` and `app.secret` placeholders. All other keys come from `Config::DEFAULTS`. |
| `src/Support/Process.php` | Corrects the class comment: no shell is used, but commands can still run site code, inherit the caller environment and produce sensitive output. |
| `tests/unit-security.php` | Adds 19 checks: atomic writes and symlink replacement, shared site guards, shared job waiter, restore/backup cleanup, config defaults and Process docs. |
| `README.md` | Documents the single config default source. |
| `notes/audit-results.md` | Updates the fix status for R-07, R-09, R-10, R-02 and the stale comments, and the test counts. |

### Tests

```bash
php tests/unit-security.php
php tests/license-check.php
bash tests/security-regression.sh
bash tests/web-security.sh
```

## 2026-12-29 — Fix: Adminer database import limit

Adminer runs in the control plane. The control-plane vhost limited every request body to 64 KB (`LimitRequestBody 65536`), so database imports through Adminer failed even after changing `php.ini`. Adminer also runs on `mod_php` and reads `/etc/php/<version>/apache2/php.ini`, not the PHP-FPM file. Managed sites use their own PHP-FPM pools, where `php_admin_value` overrides `php.ini`; change those values on the site page or with `siteanvil site:php`.

| File | Change |
|---|---|
| `etc/apache/siteanvil.test.conf` | Adds a `/srv/siteanvil/public/adminer` directory block with `LimitRequestBody 536870912` (512 MB). Other control-plane requests keep `LimitRequestBody 65536`. |
| `tests/unit-security.php` | Checks the 64 KB default limit and the separate Adminer upload limit. |
| `README.md` | Documents the Adminer upload limit, the control-plane `mod_php` config file and the per-site PHP-FPM override. |

## 2026-12-29 — Fix: New site link in the layout

Commit `3aa9a0b` replaced `views/layout.php` and dropped the **New site** link from the navigation. The dashboard only showed a create button when there were no sites. The link is back in the top bar and is visible on every signed-in page.

| File | Change |
|---|---|
| `views/layout.php` | Adds a **New site** button to the top bar quick links, linking to `/sites/new`. |
| `tests/web-security.sh` | Checks that the dashboard has the `/sites/new` link. |

## 2026-12-29 — Security stage 6 (release build, CI checks, license texts and SBOM)

This stage closes the remaining supply-chain release items from `notes/audit-results.md`: S3-04 (clean-tag release build, checksum manifest, version record, rollback docs), S3-05 (ShellCheck, license/SBOM check and a release artifact job in CI) and S3-06 (license texts, SPDX SBOM and supported versions). No new third-party runtime dependency was added. CI uses the pinned `actions/upload-artifact` action.

### Added files

| File | Change |
|---|---|
| `install/build-release.sh` | Builds `siteanvil-<version>.tar.gz` and `SHA256SUMS` from a clean tagged commit. Refuses a dirty tree, an untagged commit or a tag that does not match `Config::VERSION`; copies only runtime files; writes a `RELEASE` record; uses the commit time for a stable archive. |
| `tests/license-check.php` | Checks third-party notices, license texts, font hashes, the SPDX SBOM, pinned versions and the release build script. |
| `licenses/` | Full license texts for WP-CLI (MIT), Apache-2.0, GPL-2.0, and the Inter, Space Grotesk and Space Mono fonts (OFL 1.1). |
| `SBOM.spdx.json` | SPDX 2.3 software bill of materials with packages, versions, licenses, sources and checksums. |

### Changed files

| File | Change |
|---|---|
| `install/install.sh` | Copies `licenses/` and `SBOM.spdx.json`. Records the release tag in `/srv/siteanvil/RELEASE` and, for a release tarball with no `.git`, reads `commit`, `tag` and `dirty` from the release `RELEASE` file. |
| `.github/workflows/ci.yml` | Adds ShellCheck, the license/SBOM check, and a `release` job for `v*` tags that builds the tarball and uploads it with `SHA256SUMS` (action pinned by full commit SHA). |
| `THIRD_PARTY_NOTICES.md` | Links each license text, names the bundled font files, points to the SBOM and notes that WordPress and OS packages are not bundled or pinned. |
| `README.md` | Documents release builds, checksum verification, install from a tarball, rollback, supported and tested versions, license checks, CI and the new layout entries. |
| `tests/security-regression.sh` | Adds release build gate checks (untagged, tag mismatch, clean tag, tarball content, checksum, dirty tree) and fixes two ShellCheck warnings. |
| `tests/web-security.sh` | Fixes one ShellCheck warning. |
| `.gitignore` | Ignores `dist/`. |

### Tests

```bash
php tests/unit-security.php
php tests/license-check.php
bash tests/security-regression.sh
bash tests/web-security.sh
```

## 2026-12-29 — Security stage 5 (route table, config cleanup, plugin manifest checks)

This stage moves the Stage 4 maintainability work forward: R-01 (route and CSRF table), R-05/S3-08 (plugin manifest checks and cache notes) and part of R-07 (removed the unused `settings` table and `Db::server()`, aligned docs). The owner accepted the network bind risk (H-06/S-13) and the plugin/theme allowlist risk (S3-02); no `Require local` rule or allowlist was added. No new third-party dependency was added.

### Added files

| File | Change |
|---|---|
| `sql/012_drop_settings.sql` | Drops the unused `settings` table. Configuration lives only in the config file. |

### Changed files

| File | Change |
|---|---|
| `src/Web/App.php` | Adds `App::routeTable()` with one row per path. `dispatch()` enforces login, CSRF and redirects in one place. Handlers no longer repeat CSRF checks (14 copies removed). `isPage()` uses the table. |
| `src/Plugins/PluginManager.php` | Adds `problems()` (missing or invalid plugin manifest) and `reset()` to clear the process cache. `doctor` warns for a skipped plugin folder. Documents the per-process cache and default-off rule. |
| `src/Db.php` | Removes the unused `Db::server()` method. |
| `tests/unit-security.php` | Adds checks for the route table (every POST route needs CSRF and a failure target, every pattern is anchored), an invalid plugin manifest warning, migration `012` and removal of `Db::server()`. |
| `tests/security-regression.sh` | Fixes the `eqq` typo to `eq`, so three checks run instead of failing silently. |
| `tests/web-security.sh` | Adds checks that site backup, site delete and version scan POSTs without CSRF queue no job. |
| `README.md` | Documents the route table, plugin manifest checks and cache rule, config defaults source, dropped `settings` table, current PHP version support and tracked tests. |

### Tests

```bash
php tests/unit-security.php
bash tests/security-regression.sh
bash tests/web-security.sh
```

## 2026-12-29 — Security stage 4 (root login probe, Adminer follow-up gate, plugin hook isolation, route name bounds)

This stage closes the remaining small security gaps from `notes/audit-results.md` and starts the Stage 4 maintainability fixes: M-04/U-09 (live MariaDB root login test), N-10 (Adminer follow-up gate), plugin hook failure boundaries and R-08 (route name bounds). No new third-party dependency was added.

### Changed files

| File | Change |
|---|---|
| `src/Cli/Doctor.php` | Adds `probeRootLogin()`. It tries a real MariaDB root login with no password as a non-root user (`www-data` when run as root). `doctor` now fails if root accepts the login and warns when the test cannot run. |
| `public/adminer/index.php` | Marks the Adminer session at auto-login and allows follow-up requests only with that session mark. `?username=` and `?server=` no longer grant access without it. Site names use the same bounds as `Rules::slug`. |
| `src/Plugins/PluginManager.php` | A broken plugin panel, vhost hook or doctor check is logged as a warning and skipped instead of stopping the whole page, vhost build or doctor run. `siteVhost()` takes an optional logger. |
| `src/Web/App.php` | Site route patterns and `isPage()` use the same name bounds as `Rules::slug` (2–32 characters, start with a letter, end with a letter or digit). A broken plugin web page shows an error message and returns to the Plugins page. |
| `src/Cli/Kernel.php`, `src/Ops/SiteState.php` | Pass the logger to `PluginManager::siteVhost()`. |
| `tests/unit-security.php` | Adds checks for config example/default key drift and for a broken plugin doctor hook becoming a warning row. |
| `tests/security-regression.sh` | Adds a check that `Doctor::probeRootLogin()` detects a root login with no password. |
| `tests/web-security.sh` | Adds checks for long and one-character site route names, and for an Adminer follow-up request without an Adminer session. |
| `README.md` | Documents the live root login test, the Adminer follow-up session mark, plugin hook isolation and route name bounds. |

### Tests

```bash
php tests/unit-security.php
bash tests/security-regression.sh
bash tests/web-security.sh
```

## 2026-12-28 — Security stage 3 (worker recovery, limits, audit trail, session expiry)

This stage fixes the remaining worker concurrency, abuse-limit, audit-trail and session findings from `notes/audit-results.md`: N-04 (stale job recovery), N-08, N-09 and the rest of M-01. No new third-party dependency was added.

### Added files

| File | Change |
|---|---|
| `sql/010_audit_log.sql` | Append-only `audit_log` table for sign-in, account, plugin, job and Adminer events. |
| `sql/011_session_version.sql` | Adds `users.session_version`, increased by every password change. |
| `src/Audit.php` | Writes audit rows with actor, IP, action, target, result and short detail. An audit failure never stops the action. |

### Changed files

| File | Change |
|---|---|
| `src/JobQueue.php` | Caps queued jobs (200 overall, 10 per site), returns the existing job for an identical pending job, writes job enqueue audit rows and adds `recoverStale()` for jobs left in `running`. |
| `src/Worker.php` | Records `job.ok` and `job.error` audit rows with the job type and slug. |
| `src/Cli/Kernel.php` | Runs `recoverStale()` after the worker lock is taken; records `user.create` and `user.password` audit rows. |
| `src/Web/App.php` | Sets the audit actor/IP, records sign-in, logout, password change and plugin toggle events, ends expired sessions, rejects sessions with an old `session_version`, and shows a short 503 page when the queue is full. |
| `src/Web/Session.php` | Adds a 30-minute idle limit, an 8-hour absolute limit and the user session version. |
| `src/Web/Users.php` | `setPasswordHash()` increases `session_version` and ends open sessions. |
| `public/adminer/index.php` | Rejects expired or revoked sessions and records `adminer.open`. |
| `src/Ops/BackupSite.php` | Checks `backups.min_free_mb` and `backups.max_per_site` before a backup; prunes old rows first. |
| `src/Ops/ScanSite.php`, `src/Repo.php` | Caps wordpress.org lookups per scan at 20; later items keep their cached version. |
| `src/Config.php`, `config/config.example.php` | Adds `backups.max_per_site` (20) and `backups.min_free_mb` (512). |
| `install/install.sh` | Grants INSERT on `siteanvil.audit_log` to the limited web database login. |
| `views/dashboard.php` | Fixes the stale job labels (`plugin_manage`, `theme_manage`) and adds `set_password`. |
| `tests/unit-security.php` | Adds session timeout, backup limit, scan budget and migration/grant checks. |
| `tests/security-regression.sh` | Adds queue dedup/cap, stale recovery, backup quota, audit rows and session-version checks. |
| `tests/web-security.sh` | Adds audit checks for sign-in, password change, plugin toggle, logout and Adminer; checks that a password change ends old sessions. |
| `README.md` | Documents audit log, session limits, queue caps, backup quota, disk check and scan lookup limit. |

### Tests

```bash
php tests/unit-security.php
bash tests/security-regression.sh
bash tests/web-security.sh
```

## 2026-12-28 — Security stage 2 (host boundary, supply chain, release controls)

This stage fixes the remaining network, vhost, dependency and release controls from `notes/audit-results.md`: H-06, N-07, S3-01 to S3-06 and the related Adminer findings. No new third-party dependency was added. Existing tools (`openssl`, `sha256sum`, `curl`/`wget`, PHP hash functions) are used.

### Added files

| File | Change |
|---|---|
| `src/Support/Release.php` | One source for the pinned WP-CLI 3.0.1 and Adminer 6.3.4 versions, URLs and SHA-256 sums, plus the hash check helper. |
| `THIRD_PARTY_NOTICES.md` | License and source list for WP-CLI, Adminer, WordPress and the bundled fonts. |
| `.github/workflows/ci.yml` | CI with pinned checkout action, read-only token, PHP and shell syntax checks, a secret scan and the three tracked test suites. |

### Changed files

| File | Change |
|---|---|
| `install/install.sh` | Copies only runtime files and removes stale dev files and old AdminerEvo files; installs and verifies pinned WP-CLI 3.0.1; installs and verifies Adminer 6.3.4; generates a self-signed control-plane certificate in `/etc/siteanvil/tls/`; enables `mod_rewrite`; updates old config URLs to HTTPS; records the version and commit in `/srv/siteanvil/RELEASE`. Keeps `/etc/siteanvil` as `root:www-data` mode `0750` so `www-data` can open the config file. |
| `etc/apache/siteanvil.test.conf` | Control plane listens on HTTPS with a self-signed certificate and HSTS. HTTP redirects to HTTPS. |
| `etc/apache/site.conf.tpl`, `etc/apache/site-ssl.conf.tpl` | Replaces `AllowOverride All` with `AllowOverride None` and adds fixed WordPress rewrite rules in the vhost. |
| `src/Site/Wp.php` | Checks the WP-CLI SHA-256 before every run and refuses a mismatch; `chown()` accepts an optional logger for the root-only test. |
| `src/Ops/CreateSite.php` | Verifies WordPress core checksums after download; installs, verifies and only then activates optional plugins. |
| `src/Ops/ItemManage.php` | Verifies plugin checksums after install and update actions. WP-CLI 3.0.1 has no theme checksum command, so themes are not changed by this check. |
| `plugins/core/Ops/CoreManage.php` | Verifies WordPress core checksums after a core update. |
| `plugins/database/Database.php` | Uses the `Release` pins and the `vendor/adminer` path; reports the file as Adminer. |
| `plugins/database/plugin.json`, `plugins/database/views/page.php` | Rename the editor from AdminerEvo to Adminer. |
| `public/adminer/index.php` | Loads Adminer 6.3.4 from `vendor/adminer`, verifies its SHA-256 on each request, and sets the Adminer login CSRF token during the SiteAnvil POST+CSRF auto-login. |
| `public/index.php` | Updates the front-controller comment to HTTPS. |
| `src/Cli/Doctor.php` | Fails on a WP-CLI checksum or version mismatch; adds a control-plane TLS key check and checks the `www-data` config read and database login path. |
| `src/Cli/Kernel.php` | Updates help URLs to HTTPS. |
| `src/Config.php`, `config/config.example.php` | Defaults to `https://siteanvil.test` and adds `paths.wp_cli_sha256`. |
| `tests/unit-security.php` | Adds checks for release pins, WP-CLI hash refusal, vhost lockdown, control-plane TLS and Adminer path/version. |
| `tests/security-regression.sh` | Adds vhost override/rewrite checks, core/plugin checksum verification checks, a checksum failure check, and the new Adminer path/hash. |
| `tests/web-security.sh` | Uses the Adminer 6.3.4 path and tests the updated login flow. |
| `tests/fixtures/fake-wp` | Supports a checksum failure marker for tests. |
| `tests/root-isolation.sh` | Uses the `rootcheck` site folder so the matching site user is removed at the end, and calls `chown()` with an optional logger. |
| `README.md` | Documents HTTPS, vhost lockdown, pinned WP-CLI, Adminer 6.3.4, checksum checks, runtime whitelist, CI and install records. |

### Tests

```bash
php tests/unit-security.php
bash tests/security-regression.sh
bash tests/web-security.sh
```

## 2026-12-27 — Security patch (approved audit findings C-01 to C-03 and related fixes)

This patch starts with the critical findings in `notes/audit-results.md` and also fixes parts of the High, Medium, Low, N-series and release-gate findings that depend on the same code. No new third-party dependency was added. Existing tools (`setpriv`, `useradd`, `userdel`, `sha256sum`, `openssl`, PHP `posix`) were used.

### Added files

| File | Change |
|---|---|
| `src/Site/SiteUser.php` | Per-site Linux user name (`sa-<slug19>-<sha256prefix8>`), create/remove helpers and `setpriv` prefix. Falls back to the configured owner for non-root development and tests. |
| `src/Site/SitePath.php` | Recomputes site paths from the web root and slug, rejects stored-path mismatches, traversal and symlinks, checks log dirs and file containment, scans restored trees. |
| `src/Support/Redact.php` | Redacts password/secret flags, text and result keys before logging or returning job data. |
| `src/Ops/SetPassword.php` | Signed, short-lived password-hash job for the web-to-worker boundary. |
| `sql/008_auth_throttle.sql` | `login_attempts` table for per-user/IP sign-in and password-change throttling. |
| `sql/009_plugin_defaults.sql` | Turns core, SSL and database plugins on for existing installs now that a missing plugin row means off. |
| `tests/unit-security.php` | Unit tests for Rules, Redact, SiteUser, SitePath, Meta, Hosts, Process, Logger and Adminer hash. |
| `tests/security-regression.sh` | Private-MariaDB integration tests for isolation flags, secret redaction, path/template checks, backup prune, restore archive checks, hosts markers, state backup and plugin defaults. |
| `tests/web-security.sh` | Web tests for JSON 401/no-store, CSP, CSRF, login throttle, signed password change, Adminer POST+CSRF and deleted-user invalidation. |
| `tests/root-isolation.sh` | Optional root-only host checks for per-site users and file permissions. |
| `tests/fixtures/fake-wp` | Stand-in WP-CLI for tests. |
| `CHANGELOG.md` | This file. |

### Changed files

| File | Change |
|---|---|
| `README.md` | Documents per-site users, permissions, limited state DB login, queued password change, Adminer POST+CSRF flow, removed sudo helper, `app.secret`, tests and changed behavior. |
| `config/config.example.php` | Adds `app.secret` placeholder. |
| `etc/apache/site.conf.tpl` | Denies dotfiles. |
| `etc/apache/site-ssl.conf.tpl` | Denies dotfiles. |
| `etc/apache/siteanvil.test.conf` | Adds `LimitRequestBody 65536` and control-plane session save path/strict mode. |
| `etc/php-fpm/pool.conf.tpl` | Uses configured socket owner/group. |
| `install/install.sh` | Adds `umask 077`, runtime file whitelist/excludes, root:www-data 0750/0640 modes, root-only backups, control-plane session dir, Adminer hash check on every install with HTTPS-only download, DB password charset check, limited web DB grants, helper/sudoers removal, `app.secret` generation. |
| `systemd/siteanvil-worker.service` | Adds `UMask=0077` and `PrivateTmp=yes`. |
| `src/Config.php` | Adds `app.secret`, `secret()` with fallback. |
| `src/Db.php` | Root worker/CLI uses the MariaDB root socket connection; web keeps limited login. |
| `src/Worker.php` | Creates the logger inside the error path, redacts result/error text, uses 0750 log dir. |
| `src/Cli/Kernel.php` | Adds worker singleton lock, resolves site path and chowns as site user in `site:vhost`, validates domain/PHP version. |
| `src/Cli/Doctor.php` | Fails when old sudo helper/sudoers exist, checks MariaDB root socket auth, runs WP-CLI version check as `www-data` when root. |
| `src/Web/App.php` | DB-backed login/account throttle with dummy password verify, JSON 401, no-store/Pragma/CSP additions, chunked/missing POST size check, site log dir via `SitePath`, queued signed account password change. |
| `src/Web/Session.php` | Strict mode, cookies only, CSRF rotation at sign-in. |
| `src/Web/Users.php` | Adds `setPasswordHash()` for the worker job. |
| `src/Plugins/PluginManager.php` | Fail-closed `isEnabled`, only enabled plugins run delete cleanup. |
| `src/Site/Wp.php` | Runs WP-CLI as the site user with `setpriv` (no `--allow-root`), redacts command errors, chowns site user:www-data with `g+rwX,o-rwx`. |
| `src/Site/Fpm.php` | Validates inputs, uses site user/group, keeps socket owner www-data, restores old pool on test failure. |
| `src/Site/Apache.php` | Validates domain/path/PHP version, cert/key containment, log dir permissions, restores old vhost on test failure, redacts errors. |
| `src/Site/Rules.php` | Bounds slug/PHP version, adds domain and template-value validation. |
| `src/Site/Hosts.php` | Locked read-modify-write, marker boundary regex, domain validation. |
| `src/Site/Meta.php` | Removes symlink before write, mode 0660. |
| `src/Support/Process.php` | 1 MiB output cap, setsid process group, group kill on timeout, redacted errors. |
| `src/Support/Logger.php` | Directory 0750, file 0640. |
| `src/Support/LogTail.php` | Rejects symlink path/base. |
| `src/Ops/Registry.php` | Registers `set_password`; removes helper comment. |
| `src/Ops/CreateSite.php` | Uses SitePath/SiteUser, chowns before WP-CLI, removes all `--allow-root`, removes admin password from job result, removes site user on rollback. |
| `src/Ops/DeleteSite.php` | Validates site path, removes site user. |
| `src/Ops/BackupSite.php` | Validates site path, checks backup root symlink, removes `--allow-root`, strips control chars from label. |
| `src/Ops/RestoreSite.php` | Rewritten containment: backup path checks, archive member/link/special-file validation, safe extract flags, post-extract tree check, symlink-safe wp-config, no `--allow-root`, site user cleanup. |
| `src/Ops/ScanSite.php` | Path validation and skip flags. |
| `src/Ops/ItemManage.php` | Path validation, no `--allow-root`. |
| `src/Ops/MeasureSite.php` | Path validation. |
| `src/Ops/SiteState.php` | Path validation. |
| `src/Ops/SitePhp.php` | Path validation and resolved path passed. |
| `src/Backups.php` | Prune refuses paths outside `backups/<slug>` before unlink/rmdir. |
| `src/StateBackup.php` | Root-only temp dir inside state backup dir, 0600 dump/client files, cleanup, state dir 0700. |
| `plugins/core/Ops/CoreManage.php` | Path validation, no `--allow-root`, `--skip-plugins --skip-themes`. |
| `plugins/ssl/Ops/SslManage.php` | Path validation. |
| `plugins/database/Database.php` | Adminer SHA-256 doctor check; CLI prints Databases page address. |
| `plugins/database/views/page.php` | Adminer button is a POST form with `_token` and `site`. |
| `public/adminer/index.php` | Revalidates SiteAnvil user, strict/no-store/CSP headers, POST+CSRF auto-login, file allowlist, Adminer session isolation and rotation, follow-up gating. |
| `public/index.php` | PHP built-in server serves only known static assets under `public/assets/` and `/favicon.ico`. |

### Deleted files

| File | Reason |
|---|---|
| `bin/siteanvil-apply` | Removed the unused privileged helper (M-02). |
| `src/Ops/Apply.php` | Helper operation entry removed with the helper. |
| `etc/sudoers.d/siteanvil` | Sudo rule no longer needed (M-02). |

### Tests

```bash
php tests/unit-security.php
bash tests/security-regression.sh
bash tests/web-security.sh
sudo bash tests/root-isolation.sh   # optional host check
```

The previous untracked `.tmp/test-m2.sh` still expects immediate password change and the old Adminer GET login; those two behaviors changed on purpose. `.tmp/test-m4.sh` still expects `--allow-root` in WP-CLI calls, which the patch removes on purpose. `.tmp/test-m9.sh` expects `--allow-root` in the recorded WP-CLI call text.
