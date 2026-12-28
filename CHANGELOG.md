# Changelog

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
