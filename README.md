# SiteAnvil

A local control plane for WordPress instances on one Ubuntu server. It creates, lists and removes sites, and it takes backups.

Status: **M7 (per-site PHP settings)**. Login, dashboard, new-site form, job pages with live log, delete with confirm, an account password page, a light/dark/system theme, backups with restore, bulk plugin and theme actions, a plugin and theme version list, site start and stop (one site or many at once), one PHP-FPM pool per site, per-site PHP settings, site log files and disk use on the site page, and a daily backup of the control plane database work over the same job queue as the CLI.

## What works now

- **Web UI** at <http://siteanvil.test>:
  - One admin login, session cookie, CSRF token on every form.
  - Dashboard with all sites and the recent jobs.
  - New-site form: name, admin user, admin email, PHP version, plugins.
  - Job page: state, error text, log tail, and it updates on its own while the job runs.
  - Site page: URL, paths, database, disk use, a **PHP settings** form (memory limit, max execution time, upload size, post size), the last 80 lines of `logs/error.log` and `logs/access.log`, job history, **Start site** / **Stop site**, **Refresh size**, and delete with a confirm box and the keep options.
  - Backups: **Back up now**, the backup list, and a restore form. Restore can overwrite the site or build a new site from the backup.
  - Bulk page (**Bulk**): pick sites and plugins (install, activate, deactivate, update, remove), themes (install, activate, remove), or **Start or stop sites**. Each site gets one job. The run page shows a table with one row per site and one column per item (for start/stop runs, one State column), and it updates while the jobs run. A failed item does not stop the other items; the job shows an error at the end.
  - Versions page (**Versions**): scan selected sites (one job per site). It stores every plugin and theme with the installed version, the status, and the current version on wordpress.org, and shows a table per kind: Plugins and Themes. Each plugin or theme is a group with its name and title, and the sites that have it are listed under it with status, installed, latest, state (update available, up to date, newer than repo, or not in repo) and scan time. **Show only updates** filters the table. The wordpress.org versions are cached for 6 hours in `repo_versions`. A site that was never scanned shows no rows until you scan it.
  - Account page: change your own password (current password, new password twice, 12 characters or more).
  - Theme: System, Light or Dark. System is the default and follows the operating system. The choice is saved in the browser.
- `siteanvil site create <slug>` — makes the database and user, unpacks WordPress, writes `wp-config.php`, installs WordPress, sets permalinks, installs optional plugins, writes the vhost and the hosts line. It waits for the worker and prints the admin password. A failed create rolls itself back.
- `siteanvil site list` and `siteanvil site delete <slug>` — delete also takes `--keep-files` and `--keep-db`.
- `siteanvil site:vhost <slug>` (or `--all`) — writes the PHP-FPM pool and the vhost from the templates again, tests them, and reloads PHP-FPM and Apache. Use it after a template change or after an upgrade.
- `siteanvil site stop <slug>` and `siteanvil site start <slug>` — disable or enable the vhost. The files and the database stay in place. A stopped site has the status `stopped`. Add `--all` to stop or start every running or stopped site as one bulk run (one job per site, result page at `/bulk/<id>`).
- `siteanvil site:php <slug>` — show the PHP settings of one site. Add `--memory-limit=`, `--max-execution-time=`, `--upload-max-filesize=` and `--post-max-size=` to change them, or `--reset` to put the defaults back.
- `siteanvil site size <slug>` (or `--all`) — measure the disk use of the site folder and store it on the site row. Create, restore, plugin/theme runs and version scans also update the size.
- `siteanvil state:backup` — write a gzipped dump of the control plane database into `/var/backups/siteanvil/state/`. Old state backups are removed with the same retention days. The installer adds a daily cron entry at 03:47.
- `siteanvil backup <slug>` — writes a `tar.gz` of the site files and a `gz` of the database into `/var/backups/siteanvil/<slug>/`, then prints the backup id. `--label=` adds a name.
- `siteanvil backups <slug>` — the backups of one site: id, time, label, size, file.
- `siteanvil restore <slug> <id|file>` — puts a backup back. Without `--as` it overwrites the site; `--as=<new>` builds a new site from the backup and rewrites the old URL to the new one. An in-place restore makes a safety backup first.
- `siteanvil backup:prune` — removes backups older than the retention days. The backup job also does this, and a daily cron runs it.
- `siteanvil plugin install|activate|deactivate|update|remove <site> <plugin...>` — runs one plugin action on one site, item by item, and waits for the result. It prints the run id and the result table address (`http://siteanvil.test/bulk/<id>`). Add `--no-wait` to skip the wait.
- `siteanvil theme install|activate|remove <site> <theme...>` — the same for themes. Removal deletes the files. An active theme is not deleted.
- `siteanvil versions <site...>` (or `--all`) — scan the plugins and themes of the sites and print a table with the installed version, the latest wordpress.org version and the state. It waits for the scan jobs. The web page is <http://siteanvil.test/versions>.
- `siteanvil job:list` and `siteanvil job:show <id>` — the queue and one job with the end of its log.
- `siteanvil user:create <name>`, `siteanvil user:passwd <name>`, `siteanvil user:list` — control plane logins. Without `--password=` they make a random 20-character password and print it.
- `siteanvil doctor` — checks PHP, the zip and mbstring extensions, wp-cli, Apache, the database, the site tools, the sudo helper and the schema.
- `siteanvil db:migrate` — applies `sql/*.sql` once each.
- `/usr/sbin/siteanvil-apply` — the one command that may run as root. It reads one JSON object from stdin, permits only operations in `src/Ops/Registry.php`, and writes `/var/log/siteanvil/apply.log`.
- `install/install.sh` — installs the code, the PHP zip extension, the database, the sudoers rule, the worker service, the admin login, the `siteanvil.test` vhost, the hosts line, the daily state backup and the daily backup cleanup.

## Install

The install script needs root. Run it once, then check the result. If the source folder still has the old name, rename it first with `mv ~/wp-dev ~/siteanvil`.

```bash
cd ~/siteanvil
sudo bash install/install.sh
sudo -u www-data php /srv/siteanvil/bin/siteanvil doctor   # optional: web user view
php bin/siteanvil doctor                                   # uses config/config.php
```

The install script also installs `php-fpm` for the server PHP version, enables the Apache `proxy` and `proxy_fcgi` modules, and writes the PHP-FPM pool and the vhost of every existing site. The first install prints the control plane password for the user `admin`. It is not shown again. To set a new one, sign in, open **Account**, and change it there. Without a browser:

```bash
sudo /srv/siteanvil/bin/siteanvil user:passwd admin
```

After install:

- Control plane: <http://siteanvil.test>
- Worker log: `/var/log/siteanvil/worker.log`
- Job logs: `/var/log/siteanvil/jobs/<id>.log`

The install script is safe to run again. Run it after every code change, because it copies the code to `/srv/siteanvil`.

### Upgrade from WP Dev

If the server ran the earlier name, WP Dev, run the installer once from the project folder. It stops the old worker and removes the old sudo rule, cron job, helper and `wpdev.test` vhost. It copies `/etc/wpdev/config.php`, the old logs and backups to the new paths, and copies the `wpdev` state database into `siteanvil`. The old database, `/srv/wpdev` and `/etc/wpdev` stay in place as a backup. The `/etc/hosts` lines for the sites get the new `# siteanvil:<slug>` marker. Check `http://siteanvil.test` after the upgrade. On a computer that uses this control plane from afar, replace `wpdev.test` with `siteanvil.test` in its hosts file.

### PHP-FPM pools

Each site runs PHP in its own PHP-FPM pool, not in mod_php. This gives each site its own worker processes, its own socket and its own error log, and it lets each site use its own PHP version.

- Pool file: `/etc/php/<version>/fpm/pool.d/siteanvil-<slug>.conf`
- Socket: `/run/php/siteanvil-<slug>.sock`
- The vhost sends `.php` requests to that socket with `SetHandler "proxy:unix:...|fcgi://localhost"`.
- `pm.max_children` defaults to 5 (config `fpm.max_children`).
- PHP errors from the site go to `<site>/logs/error.log`, the same file as before.

The control plane `siteanvil.test` still runs on mod_php, so it keeps working without a pool. Creating a site needs PHP-FPM for the requested PHP version. If `php-fpm` is missing for a version, the create job fails with a clear message and rolls back.

To move existing sites to their own pools, run the installer again or:

```bash
sudo /srv/siteanvil/bin/siteanvil site:vhost --all
sudo systemctl reload-or-restart php8.5-fpm
```

### Per-site PHP settings

Each site has four PHP values of its own, stored in its state row (`instances.php_settings`) and written into its PHP-FPM pool as `php_admin_value` lines:

| Setting | Default | Allowed |
|---|---|---|
| `memory_limit` | `256M` | 32M to 4096M |
| `max_execution_time` | `30` | 5 to 3600 seconds |
| `upload_max_filesize` | `64M` | 1M to 2048M |
| `post_max_size` | `64M` | 1M to 2048M, at least `upload_max_filesize` |

Sizes need a unit: `K`, `M` or `G`. Change them on the site page in the **PHP settings** form, or with the CLI:

```bash
sudo /srv/siteanvil/bin/siteanvil site:php blog
sudo /srv/siteanvil/bin/siteanvil site:php blog --memory-limit=512M --max-execution-time=120 --upload-max-filesize=128M --post-max-size=128M
sudo /srv/siteanvil/bin/siteanvil site:php blog --reset
```

A change is a `site_php` job. It saves the values, writes the pool file, tests it with `php-fpm -t` and reloads PHP-FPM. It works on running and stopped sites. `site:vhost` and `site start` write the same saved values, so a vhost rewrite does not lose them.

### Site logs

Each site writes two log files in its own folder:

- `/var/www/html/<slug>/logs/error.log` — Apache errors, and PHP errors and warnings.
- `/var/www/html/<slug>/logs/access.log` — one line per request.

PHP runs inside Apache. So the PHP messages go to `error.log` too, in the same file as the Apache messages.

The `logs` folder is inside the web root. The vhost refuses every request for it, so a browser cannot read the logs.

A site that was made before this change still writes to `/var/log/apache2/<slug>_error.log`. Run this command once to move every site to the new paths:

```bash
sudo /srv/siteanvil/bin/siteanvil site:vhost --all
```

### Browse from another machine

The install writes `127.0.0.1 siteanvil.test` and one line per site into the **server's** hosts file. If you browse from your own computer, add the same names to your computer's hosts file, with the server's address:

```
192.0.2.10 siteanvil.test blog.test
```

## Use

### Web UI

Open <http://siteanvil.test>, sign in, then use **New site**. The form writes a job; the job page shows the log and updates while the worker runs. To remove a site, open it, open **Delete this site**, tick the confirm box and submit.

**Account** changes your control plane password. **Theme** in the top bar picks System, Light or Dark; System follows the operating system.

### Command line

`/etc/siteanvil/config.php` holds the state database password. It is readable by root and by `www-data` only, so run the installed CLI with sudo:

```bash
sudo /srv/siteanvil/bin/siteanvil site create blog   # waits for the worker, prints the admin password
sudo /srv/siteanvil/bin/siteanvil site list
sudo /srv/siteanvil/bin/siteanvil site create shop --plugin=classic-editor --admin-email=me@example.com
sudo /srv/siteanvil/bin/siteanvil site delete shop --keep-db   # keep the database, remove files and vhost
sudo /srv/siteanvil/bin/siteanvil job:show 3
```

```bash
sudo /srv/siteanvil/bin/siteanvil backup blog --label='before plugin test'
sudo /srv/siteanvil/bin/siteanvil backups blog
sudo /srv/siteanvil/bin/siteanvil restore blog 3          # overwrite blog from backup #3
sudo /srv/siteanvil/bin/siteanvil restore blog 3 --as=blog-old
sudo /srv/siteanvil/bin/siteanvil backup:prune           # the cron does this each night
```

```bash
sudo /srv/siteanvil/bin/siteanvil plugin install blog classic-editor
sudo /srv/siteanvil/bin/siteanvil plugin activate blog classic-editor
sudo /srv/siteanvil/bin/siteanvil theme install blog twentytwentyfour
sudo /srv/siteanvil/bin/siteanvil versions --all
```

After an update from an older version, run `sudo bash install/install.sh` again. It applies the new SQL migration (`004_versions.sql`) and restarts the worker.

A create, delete, backup, restore or plugin/theme action needs the worker. It runs as a service, so this works by itself. If the service is off, start it: `sudo systemctl start siteanvil-worker`.

While you work on the code in this repo, use `php bin/siteanvil` with `config/config.php`.

## Development

```bash
php -l src/Ops/CreateSite.php  # syntax check
php bin/siteanvil doctor          # uses config/config.php
php bin/siteanvil job:ping
php bin/siteanvil worker --once
php bin/siteanvil job:list
```

Five throwaway tests need no root and no network:

- `.tmp/test-m1.sh` — site create and delete with a private MariaDB, a fake `wp` and stub Apache commands.
- `.tmp/test-m2.sh` — the web UI with a private MariaDB and `php -S`. It covers login guards, CSRF, the new-site form, job JSON polling, the site page, delete options, the backup and restore forms, the bulk pages (plugins, themes and start/stop sites), the account password form, the theme markup and the 404 pages.
- `.tmp/test-m3.sh` — backup, restore in place, restore as a new site and pruning against a private MariaDB and the fake `wp`.
- `.tmp/test-m4.sh` — bulk plugin and theme runs: one job per site across three sites, per-item ok and error rows, a partial failure, the CLI commands, bad input and bad job payloads. It also checks the version scan: stored installed and latest versions, update flags, the wordpress.org cache, the state compare, the updates filter and the `versions` CLI.
- `.tmp/test-m5.sh` — site start and stop (one site and `--all`), PHP-FPM pool files and vhost handlers, wrong PHP version rolled back, size measurement, the 20-item limit, and the state database backup with pruning.

The project has no Composer dependency. `src/autoload.php` maps the `SiteAnvil\` namespace and loads the view helpers.

## Configuration

`config/config.example.php` has the defaults. The real file is `/etc/siteanvil/config.php` (written by install) or `config/config.php` (local, git-ignored). An env var `SITEANVIL_CONFIG` can point to another file.

| Key | Meaning | Default |
|---|---|---|
| `db.socket` | MariaDB socket | `/run/mysqld/mysqld.sock` |
| `db.name`, `db.user`, `db.pass` | State database for the control plane | `siteanvil` |
| `paths.webroot` | Site files. Must be the Samba share root | `/var/www/html` |
| `paths.logs` | Job logs | `/var/log/siteanvil` |
| `paths.backups` | Backups, 7-day retention | `/var/backups/siteanvil` |
| `backups.retention_days` | Days a backup is kept | `7` |
| `paths.wp_cli` | WP-CLI binary | `/usr/local/bin/wp` |
| `paths.apache_sites` | Apache vhost directory | `/etc/apache2/sites-available` |
| `paths.apachectl`, `paths.a2ensite`, `paths.a2dissite` | Apache tools | `/usr/sbin/...` |
| `paths.hosts` | Hosts file for the per-site lines | `/etc/hosts` |
| `owner.user`, `owner.group` | Owner of site files | `www-data` |
| `sites.domain_suffix`, `sites.php_version` | URL suffix and PHP version | `test`, `8.5` |
| `fpm.etc` | PHP config root; pool files go in `<etc>/<version>/fpm/pool.d/` | `/etc/php` |
| `fpm.run_dir` | Socket folder; one socket per site | `/run/php` |
| `fpm.bin` | PHP-FPM binary prefix (the version is added) | `/usr/sbin/php-fpm` |
| `fpm.systemctl`, `fpm.service` | How PHP-FPM is reloaded | `/usr/bin/systemctl`, `php%s-fpm` |
| `fpm.max_children` | Worker processes per site pool | `5` |

## Decisions from the plan

- PHP, no framework, served by the existing Apache.
- The web app never gets root. It writes a job. The root worker runs it.
- `/etc/sudoers.d/siteanvil` allows only `/usr/sbin/siteanvil-apply`, without a password.
- PHP 8.5 only in v1, but `php_version` is stored per site.
- Sites use `<slug>.test` and one `/etc/hosts` line each.
- One admin login, stored in the state database.
- Backups in `/var/backups/siteanvil`, kept 7 days.

## Layout

```
bin/siteanvil              CLI entry
bin/siteanvil-apply        privileged helper entry
src/                   classes (Config, Db, JobQueue, Worker, Ops, Cli, Web, Support)
views/                 HTML templates for the control plane
public/                web document root (index.php, assets)
sql/                   migrations
config/                config template and local config
etc/apache/            vhost templates
etc/sudoers.d/         sudoers rule
systemd/               worker unit
install/install.sh     installer
```

## Security notes

- Every job ends with `chown -R www-data:www-data` on the site path, because the Samba share forces that owner.
- The WordPress admin password is printed once and is in the job log (`/var/log/siteanvil/jobs/<id>.log`, root-only). Change it in wp-admin if that matters.
- Site database passwords are in the state database and in `wp-config.php`, not in `.siteanvil.json`.
- The helper re-checks the operation name and validates every argument. No shell string is passed to `sh -c`.
- The control plane code is root-owned and read-only to `www-data`. `/etc/siteanvil/config.php` is `root:www-data` mode `0640`, so the web app can read its database login.
- Every POST needs a session with a CSRF token; the cookie is `HttpOnly` and `SameSite=Lax`. Responses block framing and inline script.
- A password change takes effect on the next sign-in. Sessions that are already open stay open, so sign out on a shared computer.
- Every POST request is limited to 64 KB. Larger requests get a 413 error.
- Site logs shown on the site page come from `<site>/logs/` only, up to the last 80 lines. The web server refuses browser requests for that folder.
- A state backup holds the control plane database, including site database passwords, job history and user password hashes. `/var/backups/siteanvil` is root-only.
- The theme choice is only in the browser (local storage). It is not part of the login.
- A backup holds the site files, including `wp-config.php` with its database password. `/var/backups/siteanvil` is root-only. Do not copy backups to a shared place as they are.
- A restore overwrites the site files and the database. In place, the worker writes a safety backup first and the job log names it. A restore does not sign WordPress users out unless the backup has other salts.
- Each site runs as the same `www-data` user as the control plane. A hostile plugin can therefore read the state database and any site file. Limit the plugins you install.
- Do not expose `siteanvil.test` to the internet. There is no SSL and no second factor.

## M5 done

Hardening and docs: input checks with clear messages, a 64 KB limit on POST bodies, length limits in the new-site form, README and `siteanvil doctor` hints, and a daily backup of the control plane database (`siteanvil state:backup`).

## M6 done

- **Bulk start and stop**: the Bulk page has a **Start or stop sites** form. It makes one `site_state` job per site and a result page with one row per site. `siteanvil site start --all` and `siteanvil site stop --all` do the same from the command line. Migration `005_bulk_site_state.sql` adds the `site` bulk kind.
- **PHP-FPM pool per site**: each site has a pool file in `/etc/php/<version>/fpm/pool.d/` and a socket in `/run/php/`. The vhost sends PHP requests to the pool. Create, restore as a new site, start and `site:vhost` write the pool; delete removes it; a failed create or restore removes it in the rollback. `doctor` checks PHP-FPM.

## M7 done

- **Per-site PHP settings**: each site has its own `memory_limit`, `max_execution_time`, `upload_max_filesize` and `post_max_size` (migration `006_php_settings.sql`). The site page has a **PHP settings** form, and the CLI has `siteanvil site:php`. A change is a `site_php` job: it validates the values, saves them, writes the site pool and reloads PHP-FPM. A failed write puts the old values back.

Next ideas: optional SSL.
