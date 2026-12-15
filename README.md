# WP Dev

A local control plane for WordPress instances on one Ubuntu server. It creates, lists and removes sites, and it takes backups.

Status: **M4 (bulk plugins and themes)**. Login, dashboard, new-site form, job pages with live log, delete with confirm, an account password page, a light/dark/system theme, backups with restore, bulk plugin and theme actions, and a plugin and theme version list work over the same job queue as the CLI.

## What works now

- **Web UI** at <http://wpdev.test>:
  - One admin login, session cookie, CSRF token on every form.
  - Dashboard with all sites and the recent jobs.
  - New-site form: name, admin user, admin email, PHP version, plugins.
  - Job page: state, error text, log tail, and it updates on its own while the job runs.
  - Site page: URL, paths, database, job history, delete with a confirm box and the keep options.
  - Backups: **Back up now**, the backup list, and a restore form. Restore can overwrite the site or build a new site from the backup.
  - Bulk page (**Bulk**): pick sites and plugins (install, activate, deactivate, update, remove) or themes (install, activate, remove). Each site gets one job. The run page shows a table with one row per site and one column per item, and it updates while the jobs run. A failed item does not stop the other items; the job shows an error at the end.
  - Versions page (**Versions**): scan selected sites (one job per site). It stores every plugin and theme with the installed version, the status, and the current version on wordpress.org, and shows a table per kind: Plugins and Themes. Each plugin or theme is a group with its name and title, and the sites that have it are listed under it with status, installed, latest, state (update available, up to date, newer than repo, or not in repo) and scan time. **Show only updates** filters the table. The wordpress.org versions are cached for 6 hours in `repo_versions`. A site that was never scanned shows no rows until you scan it.
  - Account page: change your own password (current password, new password twice, 12 characters or more).
  - Theme: System, Light or Dark. System is the default and follows the operating system. The choice is saved in the browser.
- `wpdev site create <slug>` — makes the database and user, unpacks WordPress, writes `wp-config.php`, installs WordPress, sets permalinks, installs optional plugins, writes the vhost and the hosts line. It waits for the worker and prints the admin password. A failed create rolls itself back.
- `wpdev site list` and `wpdev site delete <slug>` — delete also takes `--keep-files` and `--keep-db`.
- `wpdev site:vhost <slug>` (or `--all`) — writes the vhost from the template again and reloads Apache. Use it after a template change.
- `wpdev backup <slug>` — writes a `tar.gz` of the site files and a `gz` of the database into `/var/backups/wpdev/<slug>/`, then prints the backup id. `--label=` adds a name.
- `wpdev backups <slug>` — the backups of one site: id, time, label, size, file.
- `wpdev restore <slug> <id|file>` — puts a backup back. Without `--as` it overwrites the site; `--as=<new>` builds a new site from the backup and rewrites the old URL to the new one. An in-place restore makes a safety backup first.
- `wpdev backup:prune` — removes backups older than the retention days. The backup job also does this, and a daily cron runs it.
- `wpdev plugin install|activate|deactivate|update|remove <site> <plugin...>` — runs one plugin action on one site, item by item, and waits for the result. It prints the run id and the result table address (`http://wpdev.test/bulk/<id>`). Add `--no-wait` to skip the wait.
- `wpdev theme install|activate|remove <site> <theme...>` — the same for themes. Removal deletes the files. An active theme is not deleted.
- `wpdev versions <site...>` (or `--all`) — scan the plugins and themes of the sites and print a table with the installed version, the latest wordpress.org version and the state. It waits for the scan jobs. The web page is <http://wpdev.test/versions>.
- `wpdev job:list` and `wpdev job:show <id>` — the queue and one job with the end of its log.
- `wpdev user:create <name>`, `wpdev user:passwd <name>`, `wpdev user:list` — control plane logins. Without `--password=` they make a random 20-character password and print it.
- `wpdev doctor` — checks PHP, the zip and mbstring extensions, wp-cli, Apache, the database, the site tools, the sudo helper and the schema.
- `wpdev db:migrate` — applies `sql/*.sql` once each.
- `/usr/sbin/wpdev-apply` — the one command that may run as root. It reads one JSON object from stdin, permits only operations in `src/Ops/Registry.php`, and writes `/var/log/wpdev/apply.log`.
- `install/install.sh` — installs the code, the PHP zip extension, the database, the sudoers rule, the worker service, the admin login, the `wpdev.test` vhost, the hosts line and the daily backup cleanup.

## Install

The install script needs root. Run it once, then check the result.

```bash
cd ~/wp-dev
sudo bash install/install.sh
sudo -u www-data php /srv/wpdev/bin/wpdev doctor   # optional: web user view
php bin/wpdev doctor                               # uses config/config.php
```

The first install prints the control plane password for the user `admin`. It is not shown again. To set a new one, sign in, open **Account**, and change it there. Without a browser:

```bash
sudo /srv/wpdev/bin/wpdev user:passwd admin
```

After install:

- Control plane: <http://wpdev.test>
- Worker log: `/var/log/wpdev/worker.log`
- Job logs: `/var/log/wpdev/jobs/<id>.log`

The install script is safe to run again. Run it after every code change, because it copies the code to `/srv/wpdev`.

### Site logs

Each site writes two log files in its own folder:

- `/var/www/html/<slug>/logs/error.log` — Apache errors, and PHP errors and warnings.
- `/var/www/html/<slug>/logs/access.log` — one line per request.

PHP runs inside Apache. So the PHP messages go to `error.log` too, in the same file as the Apache messages.

The `logs` folder is inside the web root. The vhost refuses every request for it, so a browser cannot read the logs.

A site that was made before this change still writes to `/var/log/apache2/<slug>_error.log`. Run this command once to move every site to the new paths:

```bash
sudo /srv/wpdev/bin/wpdev site:vhost --all
```

### Browse from another machine

The install writes `127.0.0.1 wpdev.test` and one line per site into the **server's** hosts file. If you browse from your own computer, add the same names to your computer's hosts file, with the server's address:

```
192.0.2.10 wpdev.test blog.test
```

## Use

### Web UI

Open <http://wpdev.test>, sign in, then use **New site**. The form writes a job; the job page shows the log and updates while the worker runs. To remove a site, open it, open **Delete this site**, tick the confirm box and submit.

**Account** changes your control plane password. **Theme** in the top bar picks System, Light or Dark; System follows the operating system.

### Command line

`/etc/wpdev/config.php` holds the state database password. It is readable by root and by `www-data` only, so run the installed CLI with sudo:

```bash
sudo /srv/wpdev/bin/wpdev site create blog   # waits for the worker, prints the admin password
sudo /srv/wpdev/bin/wpdev site list
sudo /srv/wpdev/bin/wpdev site create shop --plugin=classic-editor --admin-email=me@example.com
sudo /srv/wpdev/bin/wpdev site delete shop --keep-db   # keep the database, remove files and vhost
sudo /srv/wpdev/bin/wpdev job:show 3
```

```bash
sudo /srv/wpdev/bin/wpdev backup blog --label='before plugin test'
sudo /srv/wpdev/bin/wpdev backups blog
sudo /srv/wpdev/bin/wpdev restore blog 3          # overwrite blog from backup #3
sudo /srv/wpdev/bin/wpdev restore blog 3 --as=blog-old
sudo /srv/wpdev/bin/wpdev backup:prune           # the cron does this each night
```

```bash
sudo /srv/wpdev/bin/wpdev plugin install blog classic-editor
sudo /srv/wpdev/bin/wpdev plugin activate blog classic-editor
sudo /srv/wpdev/bin/wpdev theme install blog twentytwentyfour
sudo /srv/wpdev/bin/wpdev versions --all
```

After an update from an older version, run `sudo bash install/install.sh` again. It applies the new SQL migration (`004_versions.sql`) and restarts the worker.

A create, delete, backup, restore or plugin/theme action needs the worker. It runs as a service, so this works by itself. If the service is off, start it: `sudo systemctl start wpdev-worker`.

While you work on the code in this repo, use `php bin/wpdev` with `config/config.php`.

## Development

```bash
php -l src/Ops/CreateSite.php  # syntax check
php bin/wpdev doctor          # uses config/config.php
php bin/wpdev job:ping
php bin/wpdev worker --once
php bin/wpdev job:list
```

Four throwaway tests need no root and no network:

- `.tmp/test-m1.sh` — site create and delete with a private MariaDB, a fake `wp` and stub Apache commands.
- `.tmp/test-m2.sh` — the web UI with a private MariaDB and `php -S`. It covers login guards, CSRF, the new-site form, job JSON polling, the site page, delete options, the backup and restore forms, the account password form, the theme markup and the 404 pages.
- `.tmp/test-m3.sh` — backup, restore in place, restore as a new site and pruning against a private MariaDB and the fake `wp`.
- `.tmp/test-m4.sh` — bulk plugin and theme runs: one job per site across three sites, per-item ok and error rows, a partial failure, the CLI commands, bad input and bad job payloads. It also checks the version scan: stored installed and latest versions, update flags, the wordpress.org cache, the state compare, the updates filter and the `versions` CLI.

The project has no Composer dependency. `src/autoload.php` maps the `Wpdev\` namespace and loads the view helpers.

## Configuration

`config/config.example.php` has the defaults. The real file is `/etc/wpdev/config.php` (written by install) or `config/config.php` (local, git-ignored). An env var `WPD_DEV_CONFIG` can point to another file.

| Key | Meaning | Default |
|---|---|---|
| `db.socket` | MariaDB socket | `/run/mysqld/mysqld.sock` |
| `db.name`, `db.user`, `db.pass` | State database for the control plane | `wpdev` |
| `paths.webroot` | Site files. Must be the Samba share root | `/var/www/html` |
| `paths.logs` | Job logs | `/var/log/wpdev` |
| `paths.backups` | Backups, 7-day retention | `/var/backups/wpdev` |
| `backups.retention_days` | Days a backup is kept | `7` |
| `paths.wp_cli` | WP-CLI binary | `/usr/local/bin/wp` |
| `paths.apache_sites` | Apache vhost directory | `/etc/apache2/sites-available` |
| `paths.apachectl`, `paths.a2ensite`, `paths.a2dissite` | Apache tools | `/usr/sbin/...` |
| `paths.hosts` | Hosts file for the per-site lines | `/etc/hosts` |
| `owner.user`, `owner.group` | Owner of site files | `www-data` |
| `sites.domain_suffix`, `sites.php_version` | URL suffix and PHP version | `test`, `8.5` |

## Decisions from the plan

- PHP, no framework, served by the existing Apache.
- The web app never gets root. It writes a job. The root worker runs it.
- `/etc/sudoers.d/wpdev` allows only `/usr/sbin/wpdev-apply`, without a password.
- PHP 8.5 only in v1, but `php_version` is stored per site.
- Sites use `<slug>.test` and one `/etc/hosts` line each.
- One admin login, stored in the state database.
- Backups in `/var/backups/wpdev`, kept 7 days.

## Layout

```
bin/wpdev              CLI entry
bin/wpdev-apply        privileged helper entry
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
- The WordPress admin password is printed once and is in the job log (`/var/log/wpdev/jobs/<id>.log`, root-only). Change it in wp-admin if that matters.
- Site database passwords are in the state database and in `wp-config.php`, not in `.wpdev.json`.
- The helper re-checks the operation name and validates every argument. No shell string is passed to `sh -c`.
- The control plane code is root-owned and read-only to `www-data`. `/etc/wpdev/config.php` is `root:www-data` mode `0640`, so the web app can read its database login.
- Every POST needs a session with a CSRF token; the cookie is `HttpOnly` and `SameSite=Lax`. Responses block framing and inline script.
- A password change takes effect on the next sign-in. Sessions that are already open stay open, so sign out on a shared computer.
- The theme choice is only in the browser (local storage). It is not part of the login.
- A backup holds the site files, including `wp-config.php` with its database password. `/var/backups/wpdev` is root-only. Do not copy backups to a shared place as they are.
- A restore overwrites the site files and the database. In place, the worker writes a safety backup first and the job log names it. A restore does not sign WordPress users out unless the backup has other salts.
- Each site runs as the same `www-data` user as the control plane. A hostile plugin can therefore read the state database and any site file. Limit the plugins you install.
- Do not expose `wpdev.test` to the internet. There is no SSL and no second factor.

## Next: M5

Hardening and docs: input checks with clear messages, form size limits, README and `wpdev doctor` hints, and a backup of the control plane database.
