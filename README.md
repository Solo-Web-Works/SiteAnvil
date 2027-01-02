# SiteAnvil

A local control plane for WordPress instances on one Ubuntu server. It creates, lists and removes sites, and it takes backups.

Status: **M10 (database plugin) plus mDNS site names, a configurable Samba share path and security hardening**. Login, dashboard, new-site form, job pages with live log, delete with confirm, an account password page, a light/dark/system theme, backups with restore, bulk plugin and theme actions, a plugin and theme version list, site start and stop (one site or many at once), one PHP-FPM pool and one Linux user per site, per-site PHP settings, site log files and disk use on the site page, a modular plugin system, a self-signed SSL plugin, a WordPress core update plugin, a site database page that opens Adminer, mDNS `.local` names through Avahi, and a daily backup of the control plane database work over the same job queue as the CLI. The control plane uses HTTPS. Site vhosts ignore `.htaccess`. WP-CLI and Adminer are pinned. WordPress core and plugin downloads are checksum-verified. See `CHANGELOG.md` for the security patches.

## What works now

- **Web UI** at <https://siteanvil.local> (also <https://siteanvil.test>):
  - One admin login, session cookie, CSRF token on every form.
  - Dashboard with all sites and the recent jobs.
  - New-site form: name, admin user, admin email, PHP version, plugins.
  - Job page: state, error text, log tail, and it updates on its own while the job runs.
  - Site page: URL, paths, a Samba share path with **Copy path** and **Open share**, database, disk use, a **PHP settings** form (memory limit, max execution time, upload size, post size), a **WordPress core** panel (Check for updates, Update WordPress core), an **SSL (HTTPS)** panel (Enable HTTPS, Renew certificate, Disable HTTPS), the last 80 lines of `logs/error.log` and `logs/access.log`, job history, **Start site** / **Stop site**, **Refresh size**, and delete with a confirm box and the keep options.
  - Plugins page (**Plugins**): every control plane plugin with its version, state and a **Turn on** / **Turn off** button. A plugin that is on can show a panel on each site page. The SSL plugin also has an overview page at `/plugins/ssl`, the Core updates plugin has one at `/plugins/core`, and the Databases plugin adds the **Databases** page in the navigation at `/databases` with each site database and an **Open in Adminer** button that sends a POST with a CSRF token.
  - Backups: **Back up now**, the backup list, and a restore form. Restore can overwrite the site or build a new site from the backup.
  - Bulk page (**Bulk**): pick sites and plugins (install, activate, deactivate, update, remove), themes (install, activate, remove), or **Start or stop sites**. Each site gets one job. The run page shows a table with one row per site and one column per item (for start/stop runs, one State column), and it updates while the jobs run. A failed item does not stop the other items; the job shows an error at the end.
  - Versions page (**Versions**): scan selected sites (one job per site). It stores every plugin and theme with the installed version, the status, and the current version on wordpress.org, and shows a table per kind: Plugins and Themes. Each plugin or theme is a group with its name and title, and the sites that have it are listed under it with status, installed, latest, state (update available, up to date, newer than repo, or not in repo) and scan time. When the Core updates plugin is on, the page also shows a **WordPress core** table and each scan checks the core version of the site too. **Show only updates** filters the tables. The wordpress.org versions are cached for 6 hours in `repo_versions`. A site that was never scanned shows no rows until you scan it.
  - Account page: change your own password (current password, new password twice, 12 characters or more).
  - Layout: a left sidebar with the main pages and the development site list, a top bar with the server short info and quick links, and card panels for the dashboard. The default theme is Dark; System and Light are also in the theme picker. The choice is saved in the browser.
- `siteanvil site create <slug>` — makes the database and user, unpacks WordPress, writes `wp-config.php`, installs WordPress, sets permalinks, installs optional plugins, writes the vhost and the hosts line. New sites use `<slug>.local` and are published over mDNS. It waits for the worker and prints the job log. The WordPress admin password is generated and is not written to the job log or job result. To set one, use WP-CLI on the server as the site user (for example `sudo -u sa-<name>-<hash> wp user update admin --user_pass=... --path=/var/www/html/<slug>`). A failed create rolls itself back.
- `siteanvil site list` and `siteanvil site delete <slug>` — delete also takes `--keep-files` and `--keep-db`.
- `siteanvil site:vhost <slug>` (or `--all`) — writes the PHP-FPM pool and the vhost from the templates again, tests them, and reloads PHP-FPM and Apache. Use it after a template change or after an upgrade.
- `siteanvil site stop <slug>` and `siteanvil site start <slug>` — disable or enable the vhost. The files and the database stay in place. A stopped site has the status `stopped`. Add `--all` to stop or start every running or stopped site as one bulk run (one job per site, result page at `/bulk/<id>`).
- `siteanvil site:php <slug>` — show the PHP settings of one site. Add `--memory-limit=`, `--max-execution-time=`, `--upload-max-filesize=` and `--post-max-size=` to change them, or `--reset` to put the defaults back.
- `siteanvil plugin:list`, `siteanvil plugin:enable <id>`, `siteanvil plugin:disable <id>` — list the control plane plugins and turn one on or off.
- `siteanvil ssl` / `siteanvil ssl <slug>` — show the HTTPS state of every site or of one site. Add `enable`, `disable` or `renew` and a site name to change it. Example: `siteanvil ssl enable blog`.
- `siteanvil core` / `siteanvil core <slug>` — show the WordPress core version of every site or of one site. Add `check` or `update` and a site name to change it. Example: `siteanvil core update blog`.
- `siteanvil database` / `siteanvil database <slug>` — show the database of every site or of one site: name, database user, table count, size and the Databases page address.
- `siteanvil site size <slug>` (or `--all`) — measure the disk use of the site folder and store it on the site row. Create, restore, plugin/theme runs and version scans also update the size.
- `siteanvil state:backup` — write a gzipped dump of the control plane database into `/var/backups/siteanvil/state/`. Old state backups are removed with the same retention days. The installer adds a daily cron entry at 03:47.
- `siteanvil backup <slug>` — writes a `tar.gz` of the site files and a `gz` of the database into `/var/backups/siteanvil/<slug>/`, then prints the backup id. `--label=` adds a name.
- `siteanvil backups <slug>` — the backups of one site: id, time, label, size, file.
- `siteanvil restore <slug> <id|file>` — puts a backup back. Without `--as` it overwrites the site; `--as=<new>` builds a new site from the backup and rewrites the old URL to the new one. An in-place restore makes a safety backup first.
- `siteanvil backup:prune` — removes backups older than the retention days. The backup job also does this, and a daily cron runs it.
- `siteanvil plugin install|activate|deactivate|update|remove <site> <plugin...>` — runs one plugin action on one site, item by item, and waits for the result. It prints the run id and the result table address (`https://siteanvil.local/bulk/<id>`). Add `--no-wait` to skip the wait.
- `siteanvil theme install|activate|remove <site> <theme...>` — the same for themes. Removal deletes the files. An active theme is not deleted.
- `siteanvil versions <site...>` (or `--all`) — scan the plugins and themes of the sites and print a table with the installed version, the latest wordpress.org version and the state. It waits for the scan jobs. The web page is <https://siteanvil.local/versions>.
- `siteanvil job:list` and `siteanvil job:show <id>` — the queue and one job with the end of its log.
- `siteanvil user:create <name>`, `siteanvil user:passwd <name>`, `siteanvil user:list` — control plane logins. Without `--password=` they make a random 20-character password and print it.
- `siteanvil doctor` — checks PHP extensions, the pinned WP-CLI checksum and version, Apache, PHP-FPM, the control-plane TLS key, that `www-data` can read the config and reach the state database, the state database, MariaDB root socket authentication and a live root login with no password, site tools, schema and pending migrations, the Adminer checksum, config/log/backup permissions, the worker unit user, the mDNS publisher service, the release record, and that the old sudo helper and rule are gone. Run it as root for all checks. As `www-data` it gives a limited view: root-only checks show warnings and the exit code stays 0 when nothing failed.
- `siteanvil db:migrate` — applies `sql/*.sql` once each.
- `install/install.sh` — installs the code, the PHP zip extension, Avahi (`avahi-daemon` and `avahi-utils`), the database and its limited web login, the worker service, the mDNS publisher service, the admin login, the `siteanvil.local` and `siteanvil.test` vhost names, the hosts lines, the daily state backup, the daily backup cleanup, and the per-site pools. It removes the old sudo helper and rule if they exist. It runs `doctor` at the end and exits 1 when a check fails.

## Install

The install script needs root. Run it once, then check the result. If the source folder still has the old name, rename it first with `mv ~/wp-dev ~/siteanvil`.

First install the server packages. SiteAnvil uses the Apache PHP module, PHP 8.5 and MariaDB 11.8 from Ubuntu 26.04 LTS:

```bash
sudo apt-get update
sudo apt-get install -y apache2 mariadb-server php8.5 libapache2-mod-php8.5 php8.5-mysql php8.5-mbstring php8.5-xml
```

The installer adds the PHP zip extension, `php8.5-fpm`, `avahi-daemon` and `avahi-utils`, enables the Apache modules, and installs the pinned WP-CLI and Adminer files.

```bash
cd ~/siteanvil
sudo bash install/install.sh
sudo -u www-data php /srv/siteanvil/bin/siteanvil doctor   # optional: web user limited view
php bin/siteanvil doctor                                   # uses config/config.php
```

The install script also installs `php-fpm` for the server PHP version, enables the Apache `proxy`, `proxy_fcgi`, `ssl`, `headers` and `rewrite` modules, turns off the global `phpX.Y-fpm.conf` Apache handler so the control plane stays on mod_php, and writes the PHP-FPM pool and the vhost of every existing site. It installs pinned WP-CLI 3.0.1 and Adminer 6.3.4 with SHA-256 checks, writes a self-signed control-plane certificate for `siteanvil.local` and `siteanvil.test` in `/etc/siteanvil/tls/`, starts Avahi and the `siteanvil-mdns` service, and copies only runtime files from the source tree. The first install prints the control plane password for the user `admin`. It is not shown again. To set a new one, sign in, open **Account**, and change it there. Without a browser:

```bash
sudo /srv/siteanvil/bin/siteanvil user:passwd admin
```

After install:

- Control plane: <https://siteanvil.local> (also <https://siteanvil.test>)
- Worker log: `/var/log/siteanvil/worker.log`
- mDNS log: `/var/log/siteanvil/mdns.log`
- Job logs: `/var/log/siteanvil/jobs/<id>.log`

The control-plane certificate is self-signed. Your browser shows a warning; accept it for local development. HTTP on port 80 redirects to HTTPS. Existing configs that used the old `http://siteanvil.test` or `https://siteanvil.test` URL are updated to `https://siteanvil.local` by the installer.

The install script is safe to run again. Run it after every code change, because it copies the code to `/srv/siteanvil`.

### Release builds and rollback

Make a release from a clean git commit with a tag that matches `Config::VERSION` (for example `v0.12.0-m10`). The build refuses a dirty tree, an untagged commit or a tag that does not match the version. It copies only runtime files and writes a version record, a tarball and a SHA-256 manifest:

```bash
git tag v0.12.0-m10
bash install/build-release.sh --out dist
(cd dist && sha256sum -c SHA256SUMS)
```

The output is `dist/siteanvil-<version>.tar.gz` and `dist/SHA256SUMS`. The tarball has a top folder with the same name and includes `RELEASE` (version, commit, tag, dirty=no, commit time), the license texts and `SBOM.spdx.json`. It does not include `.git`, tests, notes, local config or a vendor folder. CI builds and stores the same files for each `v*` tag; it does not sign them.

To install a release, extract the tarball and run the installer from its top folder:

```bash
tar -xzf siteanvil-0.12.0-m10.tar.gz
cd siteanvil-0.12.0-m10
sudo bash install/install.sh
```

The installer records `version`, `commit`, `tag` and `dirty` in `/srv/siteanvil/RELEASE`. When there is no `.git` folder, it copies these values from the release `RELEASE` file.

To roll back the code, extract the previous release tarball and run its installer again. SQL migrations run only forward: the installer does not undo a migration. Restore a state backup from `/var/backups/siteanvil/state/` if a migration changed data that the old code cannot read.

### Supported and tested versions

- Control plane: PHP 8.1 or newer, with the `pdo_mysql` and `zip` extensions; `mbstring` is recommended.
- New sites: PHP 8.5 by default; `sites.php_version` changes the default, and each site keeps its own PHP version.
- Tested development environment: Ubuntu 26.04.1 LTS, PHP 8.5.4, Apache 2.4.66, MariaDB 11.8.6.
- OS packages are not pinned. The installer installs the distribution versions of PHP extensions, PHP-FPM, Apache modules, MariaDB, `tar`, `gzip`, `openssl` and `curl` or `wget`.
- Third-party tools and their license texts are listed in `THIRD_PARTY_NOTICES.md`, `licenses/` and `SBOM.spdx.json`. Run `php tests/license-check.php` to check them.

### Upgrade from WP Dev

If the server ran the earlier name, WP Dev, run the installer once from the project folder. It stops the old worker and removes the old sudo rule, cron job, helper and `wpdev.test` vhost. It copies `/etc/wpdev/config.php`, the old logs and backups to the new paths, and copies the `wpdev` state database into `siteanvil`. The old database, `/srv/wpdev` and `/etc/wpdev` stay in place as a backup. The `/etc/hosts` lines for the sites get the new `# siteanvil:<slug>` marker. Check `https://siteanvil.local` (or `https://siteanvil.test`) after the upgrade. On a computer that uses this control plane from afar, replace `wpdev.test` with `siteanvil.local` in its hosts file, or use the mDNS name.

### PHP-FPM pools

Each site runs PHP in its own PHP-FPM pool, not in mod_php. This gives each site its own worker processes, its own socket and its own error log, and it lets each site use its own PHP version.

- Pool file: `/etc/php/<version>/fpm/pool.d/siteanvil-<slug>.conf`
- Socket: `/run/php/siteanvil-<slug>.sock`
- Each site has its own Linux user and group: `sa-<slug19>-<sha256prefix8>`. The pool runs as that user, and WP-CLI jobs run as that user through `setpriv`. The socket owner stays `www-data` so Apache can connect.
- Site files are owned by the site user with group `www-data` and mode `g+rwX,o-rwx`. Other sites and other local users cannot read them.
- The vhost sends `.php` requests to that socket with `SetHandler "proxy:unix:...|fcgi://localhost"`.
- `pm.max_children` defaults to 5 (config `fpm.max_children`).
- PHP errors from the site go to `<site>/logs/error.log`, the same file as before.

The control plane vhost still runs on mod_php, so it keeps working without a pool. The control vhost sets the mod_php handler explicitly, and the installer turns off the global `phpX.Y-fpm.conf` handler. Each site vhost sets its own PHP-FPM socket. Creating a site needs PHP-FPM for the requested PHP version. If `php-fpm` is missing for a version, the create job fails with a clear message and rolls back.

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

### Plugins

SiteAnvil has a small plugin system. A plugin is one folder in `plugins/` with a manifest (`plugin.json`) and one PHP class. The manifest names the plugin id, its display name, its CLI command and its class:

```
plugins/ssl/plugin.json
plugins/ssl/Ssl.php          class SiteAnvil\Plugins\Ssl\Ssl
plugins/ssl/Ops/SslManage.php
plugins/ssl/views/
```

A plugin can add:

- worker operations to the allowlist (`ssl_manage` from the SSL plugin, `core_manage` from the Core updates plugin),
- a panel on every site page (`sitePanel`),
- web actions for one site (`siteAction`),
- data for the site Apache vhost (`vhostData`, for example the certificate paths),
- cleanup when a site is deleted (`siteDeleted`),
- its own CLI command (`cli`),
- its own web page at `/plugins/<id>` (`webPage`),
- extra `doctor` checks (`doctorChecks`).

The tables `plugins` and `site_plugins` (migration `007_plugins.sql`) hold the on/off state of each plugin and the per-site state of a plugin. A plugin is on by default. Turn it off on the **Plugins** page or with `siteanvil plugin:disable <id>`. A disabled plugin is hidden from the site pages and its CLI command and operations are refused. Existing vhosts and certificate files stay in place.

### SSL plugin

The first plugin is **SSL**. It gives each site a self-signed certificate for its `.test` domain and adds a port 443 virtual host to the site vhost. HTTP on port 80 keeps working, so the WordPress URL does not change.

- Certificate folder: `/etc/siteanvil/ssl/<slug>/cert.pem` and `key.pem` (mode 0700 folder, 0600 key).
- The site vhost gets a second `<VirtualHost *:443>` block with `SSLEngine on`, the certificate and key, the same `logs/` deny rule and the same PHP-FPM socket.
- Enable, renew and disable are `ssl_manage` jobs. They work on running and stopped sites. A stopped site gets the new vhost file, but it is not enabled until you start the site.
- The certificate names the site domain as both the subject (`CN`) and a subject alternative name (`DNS`). It is valid for `ssl.days` days (default 825).
- `site:vhost` and `site start` write the same HTTPS block again while SSL is on for the site.
- Delete a site removes its certificate folder.
- The installer enables the Apache `ssl` module and creates `/etc/siteanvil/ssl`.

```bash
sudo /srv/siteanvil/bin/siteanvil ssl --all      # state of every site
sudo /srv/siteanvil/bin/siteanvil ssl blog
sudo /srv/siteanvil/bin/siteanvil ssl enable blog
sudo /srv/siteanvil/bin/siteanvil ssl renew blog
sudo /srv/siteanvil/bin/siteanvil ssl disable blog
```

Browsers warn about a self-signed certificate. Accept the warning for local development. The certificate is not signed by a public authority.

### Core updates plugin

The second plugin is **Core updates**. It reads the WordPress core version of a site with WP-CLI and updates the core to the latest release.

- **Check for updates** runs `wp core version` and `wp core check-update`. The installed version, the latest version and the check time are stored in the `site_plugins` row of the site.
- **Update WordPress core** runs `wp core update`, checks the core checksums, and then runs `wp core update-db`. It stores the new version and the update time. If the database upgrade fails, the job shows a warning; the new core files stay in place.
- Both actions work on running and stopped sites. They need the site files and the database.
- The site page has a **WordPress core** panel. `/plugins/core` lists every site with its version and update state. A site that was never checked shows `not checked`.
- The CLI command is `siteanvil core`.

```bash
sudo /srv/siteanvil/bin/siteanvil core
sudo /srv/siteanvil/bin/siteanvil core blog
sudo /srv/siteanvil/bin/siteanvil core check blog
sudo /srv/siteanvil/bin/siteanvil core update blog
```

### Databases plugin

The third plugin is **Databases**. It shows the database of each site: name, database user, table count and size. Each site has an **Open in Adminer** button that sends a POST with a CSRF token and signs in to that site's database in a new tab.

- Page: `/databases`, in the top navigation. The plugin also has the page at `/plugins/database`.
- Adminer 6.3.4 is one PHP file: `/srv/siteanvil/vendor/adminer/adminer-6.3.4.php`. `install/install.sh` downloads it and checks its SHA-256 sum. The old AdminerEvo folder is removed.
- The control plane runs on `mod_php`, so Adminer uses `/etc/php/<version>/apache2/php.ini`. The vhost allows request bodies up to 512 MB for `/adminer/` imports and keeps the 64 KB limit for all other control-plane POSTs. Restart Apache after a `php.ini` change. Managed sites use their PHP-FPM pools, where `php_admin_value` overrides `php.ini`; change those values on the site page or with `siteanvil site:php`.
- The wrapper at `/adminer/` needs a SiteAnvil login. Opening a site database needs a POST from the Databases page with the control-plane CSRF token. Auto-login sets a mark in the Adminer session; Adminer follow-up pages need that mark. A GET with `?site=` or `?username=` and no Adminer session is refused. The wrapper checks that the SiteAnvil user still exists and that the Adminer file matches the pinned SHA-256 before Adminer starts.
- Adminer 6.3.4 includes the fix for the pre-auth PostgreSQL RCE (GHSA-ppcf-545x-q33p). AdminerEvo 4.8.4 was the last release of the old fork and has no future fixes.
- The page and the wrapper work only while the Databases plugin is on. Turn it off in **Plugins** or with `siteanvil plugin:disable database`.
- The CLI command is `siteanvil database`. `siteanvil database blog` shows one site and the Databases page address.
- `siteanvil doctor` checks that the Adminer file is present and matches the pinned SHA-256.

```bash
sudo /srv/siteanvil/bin/siteanvil database
sudo /srv/siteanvil/bin/siteanvil database blog
```

### Site logs

Each site writes two log files in its own folder:

- `/var/www/html/<slug>/logs/error.log` — Apache errors, and PHP errors and warnings.
- `/var/www/html/<slug>/logs/access.log` — one line per request.

PHP runs in the site PHP-FPM pool. Its error messages go to `error.log` too, through the pool setting.

The `logs` folder is inside the web root. The vhost refuses every request for it, so a browser cannot read the logs.

A site that was made before this change still writes to `/var/log/apache2/<slug>_error.log`. Run this command once to move every site to the new paths:

```bash
sudo /srv/siteanvil/bin/siteanvil site:vhost --all
```

### Browse from another machine

New sites use `<slug>.local`, and the dashboard uses `siteanvil.local`. Avahi (`avahi-daemon`) and the `siteanvil-mdns` service publish these names on the local network, so other machines on the same network need no hosts file edits. macOS, Windows 10 and newer, and Linux with Avahi resolve `.local` names this way.

The install also writes `127.0.0.1 siteanvil.local`, `127.0.0.1 siteanvil.test` and one `127.0.0.1 <slug>.local` line per site into the **server's** hosts file. Those lines keep local access working and give a manual fallback.

Use `https://siteanvil.local` for the control plane and `http://<slug>.local` for a site. The control plane uses a self-signed certificate, so accept the browser warning on each computer.

**When multicast does not reach a client** (routed VLANs, VPNs, guest Wi-Fi, or clients without mDNS), use one of these fallbacks:

- Add the names to the computer's hosts file with the server's address:

  ```
  192.0.2.10 siteanvil.local blog.local
  ```

- Put the names in your local DNS server. Unicast DNS does not use `.local` because RFC 6762 reserves `.local` for mDNS. Set `'mdns' => ['enabled' => false]` in `/etc/siteanvil/config.php` and run `sudo systemctl restart siteanvil-mdns` to use `.test` for new sites, then add one wildcard record and the dashboard record to the client network's DNS zone:

  ```
  *.test          A 192.0.2.10
  siteanvil.test  A 192.0.2.10
  ```

  For dnsmasq, one line does this: `address=/.test/192.0.2.10`. In BIND, add `*.test. IN A 192.0.2.10` and `siteanvil.test. IN A 192.0.2.10` to the `test` zone. On Windows DNS, create a `test` forward zone and add those two A records. Existing `.local` sites need hosts lines or multicast forwarding; they do not use this DNS fallback.

- For a routed VLAN or VPN where mDNS is allowed, forward multicast UDP 5353 between the client network and the server network and allow UDP 5353 on the server firewall. Avahi can act as a reflector on a router or Linux host (`enable-reflector=yes` in `/etc/avahi/avahi-daemon.conf`). VPN links often block multicast: use hosts lines or the `.test` wildcard DNS above when they do. Test from the client with `avahi-resolve -4 -n blog.local` (Linux) or `dscacheutil -q host -a name blog.local` (macOS). Windows 10 and newer resolve `.local` through mDNS when the network profile and firewall allow it.

If a firewall is active on the server, allow UDP port 5353 for local clients. mDNS is link-local and does not cross routers by default. Limit access with a firewall or VPN. Do not open the control plane to the internet.

If another machine on the network already uses a site name, Avahi rejects the publish. The mDNS service logs the conflict in `/var/log/siteanvil/mdns.log` and tries again every 30 seconds. Change the site name or stop the other host. A deleted or stopped site loses its mDNS name within one check interval (5 seconds by default). Failed creates roll back before the site becomes running, and a server restart starts `siteanvil-mdns` again from the saved site list. Restore-as-new picks the current new-site suffix and rewrites the WordPress URL and Apache host name.

### Edit over Samba

The site page shows the share path `\\<samba.host>\<samba.share>\<slug>`, a **Copy path** button and an **Open share** link (`smb://...`). **Open share** works in macOS Finder and many Linux file managers; Windows browsers may not open `smb://` links, so use **Copy path** and paste the `\\...` path into File Explorer. Set `samba.host` and `samba.share` in `/etc/siteanvil/config.php`:

```php
'samba' => [
    'host' => 'siteanvil.local',
    'share' => 'web',
],
```

The share root must be `paths.webroot` (`/var/www/html`). Site files belong to the site user `sa-<slug19>-<hash8>` and the group `www-data`; folders use mode `0770` and files use mode `0660`. This example `/etc/samba/smb.conf` keeps both the site user and Samba workstation users able to edit the same files:

```ini
[global]
    workgroup = WORKGROUP
    netbios name = SITEANVIL
    server string = SiteAnvil web root

[web]
    path = /var/www/html
    browseable = yes
    read only = no
    valid users = @www-data
    force group = www-data
    inherit owner = yes
    create mask = 0660
    directory mask = 0770
```

Setup on the server:

```bash
sudo apt-get install -y samba
sudo smbpasswd -a keith          # use the workstation login name
sudo usermod -aG www-data keith  # sign out and back in on the workstation after this
sudo testparm -s
sudo systemctl enable --now smbd
```

`samba.host` must match the name clients use. With Avahi it can be `siteanvil.local`; the Samba host name in `[global]` is separate. Open Samba ports 137, 138, 139 and 445 to local clients only, never to the internet.

**Read/write test from a fresh workstation**

1. Open the share: `\\siteanvil.local\web\blog` (Windows), Finder **Go > Connect to Server** `smb://siteanvil.local/web/blog` (macOS), or `smbclient //siteanvil.local/web -U keith` (Linux).
2. Create and write a file from the workstation:
   - Windows PowerShell: `Set-Content \\siteanvil.local\web\blog\samba-write-test.txt 'from windows'`
   - macOS/Linux shell: `printf 'from workstation\n' > /Volumes/blog/samba-write-test.txt`
   - Linux `smbclient`: `smbclient //siteanvil.local/web -U keith -c 'cd blog; put samba-write-test.txt'`
3. Read it back and edit it from the workstation and from the server as the site user, for example `sudo -u sa-<slug19>-<hash8> sh -c 'echo linux-edit >> /var/www/html/blog/samba-write-test.txt'`. Both writes must succeed. Check `stat -c '%U:%G %a'` on the server: the owner is the site user, the group is `www-data`, and the mode is `660`.
4. Confirm Linux-created build files stay editable: create a file as the site user (the way a build task writes), for example `sudo -u sa-<slug19>-<hash8> sh -c 'echo built > /var/www/html/blog/build-test.txt'`, then open, edit and save it from the workstation. `inherit owner = yes` gives Samba-created files the site folder owner, and the group-write mode gives the Samba user in `www-data` write access.
5. Remove the test files when done. If a write fails with permission denied, check that the workstation login is in `www-data` (sign out and in after `usermod`) and that the site folder and files are `sa-...:www-data` with modes `0770` and `0660`. Do not use guest access or mode `0777`.

## Use

### Web UI

Open <https://siteanvil.local>, sign in, then use **New site**. The form writes a job; the job page shows the log and updates while the worker runs. To remove a site, open it, open **Delete this site**, tick the confirm box and submit.

**Account** changes your control plane password. **Theme** in the top bar picks Dark, Light or System; Dark is the default and System follows the operating system.

### Command line

`/etc/siteanvil/config.php` holds the state database password. It is readable by root and by `www-data` only, so run the installed CLI with sudo:

```bash
sudo /srv/siteanvil/bin/siteanvil site create blog   # waits for the worker; admin password is not logged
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

After an update from an older version, run `sudo bash install/install.sh` again. It applies new SQL migrations from `sql/` and restarts the worker.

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

Tracked tests need no root and no public network. They start a private MariaDB in `/tmp`:

- `tests/unit-security.php` — unit checks for `Rules`, `SitePath`, `Redact`, `Hosts`, `Domain`, `Mdns`, `Samba`, `Release` pins, session limits, the route table, atomic writes, config defaults, shared site guards, job type and status constants, the payload guard, the audit file, shared helpers and plugin manifest checks.
- `tests/license-check.php` — checks third-party notices, license texts, bundled font hashes, the SPDX SBOM and the release build script.
- `tests/security-regression.sh` — CLI and worker flows: root login probe, path checks, queue, backup and plugin boundaries.
- `tests/web-security.sh` — web checks with `php -S`: sign-in, headers, CSRF on POST routes, throttle, account change, Adminer gate and audit lines.
- `sudo bash tests/root-isolation.sh` — optional host checks that need root.

The project has no Composer dependency. `src/autoload.php` maps the `SiteAnvil\` namespace and loads the view helpers. CI (`.github/workflows/ci.yml`) runs PHP syntax, shell syntax, ShellCheck, a secret scan, the license/SBOM check and the three suites. A `v*` tag also builds the release tarball and checksum manifest.

## Configuration

`src/Config.php` `DEFAULTS` is the only source of defaults. `config/config.example.php` sets only the required `db.pass` and `app.secret` values; every other key uses the built-in default. The real file is `/etc/siteanvil/config.php` (written by install) or `config/config.php` (local, git-ignored). An env var `SITEANVIL_CONFIG` can point to another file. The unused `settings` table is dropped by migration `012_drop_settings.sql`; configuration lives only in the config file.

| Key | Meaning | Default |
|---|---|---|
| `db.socket` | MariaDB socket | `/run/mysqld/mysqld.sock` |
| `db.name`, `db.user`, `db.pass` | State database for the control plane | `siteanvil` |
| `paths.webroot` | Site files. Must be the Samba share root | `/var/www/html` |
| `paths.logs` | Job logs | `/var/log/siteanvil` |
| `paths.backups` | Backups, 7-day retention | `/var/backups/siteanvil` |
| `backups.retention_days` | Days a backup is kept | `7` |
| `backups.max_per_site` | Most backup rows one site can have | `20` |
| `backups.min_free_mb` | Free disk space a backup needs (MB); `0` turns the check off | `512` |
| `paths.wp_cli` | WP-CLI binary | `/usr/local/bin/wp` |
| `paths.wp_cli_sha256` | Required SHA-256 of the WP-CLI binary | pinned WP-CLI 3.0.1 hash |
| `web.base_url` | Control-plane URL used in CLI messages. The mDNS dashboard name comes from this host when it ends in `.local`. | `https://siteanvil.local` |
| `paths.apache_sites` | Apache vhost directory | `/etc/apache2/sites-available` |
| `paths.apachectl`, `paths.a2ensite`, `paths.a2dissite` | Apache tools | `/usr/sbin/...` |
| `paths.hosts` | Hosts file for the dashboard and per-site lines | `/etc/hosts` |
| `owner.user`, `owner.group` | Fallback owner when not root (local tests); in production the per-site `sa-...` user owns site files and `www-data` is the group | `www-data` |
| `sites.domain_suffix`, `sites.php_version` | URL suffix when mDNS is off, and PHP version | `test`, `8.5` |
| `mdns.enabled` | Publish `.local` names with Avahi and use `mdns.suffix` for new sites | `true` |
| `mdns.suffix` | URL suffix for new sites while mDNS is on; must be `local` or end in `.local` | `local` |
| `mdns.publish` | Avahi publish command | `/usr/bin/avahi-publish` |
| `mdns.ip` | Command that names the server's local IPv4 address | `/usr/sbin/ip` |
| `mdns.interval` | Seconds between mDNS publish checks (1 to 60) | `5` |
| `samba.host` | Samba host name in the site share path and `smb://` link | `siteanvil.local` |
| `samba.share` | Samba share name for `paths.webroot` | `web` |
| `fpm.etc` | PHP config root; pool files go in `<etc>/<version>/fpm/pool.d/` | `/etc/php` |
| `fpm.run_dir` | Socket folder; one socket per site | `/run/php` |
| `fpm.bin` | PHP-FPM binary prefix (the version is added) | `/usr/sbin/php-fpm` |
| `fpm.systemctl`, `fpm.service` | How PHP-FPM is reloaded | `/usr/bin/systemctl`, `php%s-fpm` |
| `fpm.max_children` | Worker processes per site pool | `5` |
| `paths.apache_mods` | Apache enabled-module folder (`doctor` checks `ssl.load`) | `/etc/apache2/mods-enabled` |
| `ssl.dir` | Certificate folders, one per site | `/etc/siteanvil/ssl` |
| `ssl.days` | Days a self-signed certificate is valid | `825` |
| `ssl.openssl` | openssl binary | `/usr/bin/openssl` |
| `app.secret` | HMAC key for signed jobs such as password changes; installer writes a random value | random fallback |

## Decisions from the plan

- PHP, no framework, served by the existing Apache.
- The web app never gets root. It writes a job. The root worker runs it.
- The web app never gets root and there is no sudo helper. The root worker takes jobs from the database and checks the operation allowlist.
- Each site runs as its own Linux user. The control plane user `www-data` is in the site group only for Apache access and backups.
- The control plane needs PHP 8.1 or newer; `doctor` checks this. New sites default to PHP 8.5, and `php_version` is stored per site.
- New sites use `<slug>.local` through Avahi mDNS, plus one `/etc/hosts` line for local access. Set `mdns.enabled` to `false` to use `<slug>.test` and the hosts file model.
- The Samba host name and share name are config values (`samba.host`, `samba.share`), not placeholders. Each site page builds the share path and open link from them.
- One admin login, stored in the state database.
- Backups in `/var/backups/siteanvil`, kept 7 days.

## Layout

```
bin/siteanvil              CLI entry
src/                   classes (Config, Db, JobQueue, Worker, Ops, Cli, Web, Support)
views/                 HTML templates for the control plane
public/                web document root (index.php, adminer/, assets)
vendor/                downloaded Adminer file (ignored by git; installed by install.sh)
sql/                   migrations
config/                config template and local config
etc/apache/            vhost templates
etc/php-fpm/           pool template
systemd/               worker and mDNS publisher units
plugins/               control plane plugins (one folder each)
tests/                 security, license and integration tests
install/install.sh     installer
install/build-release.sh  clean-tag release build and checksum manifest
licenses/              third-party license texts
SBOM.spdx.json         SPDX software bill of materials
CHANGELOG.md           file-by-file change log
```

## Security notes

- Each site runs as its own Linux user (`sa-<slug19>-<hash8>`), and WP-CLI jobs use `setpriv` to drop root. No operation uses `wp --allow-root`. File ownership is site user:`www-data` with mode `g+rwX,o-rwx`.
- The control plane user `www-data` is the group owner of site files and logs, and can read `/etc/siteanvil/config.php` (`/etc/siteanvil` is `root:www-data` mode `0750`; the config file is mode `0640`). Site users cannot read the config, the control-plane sessions or another site's files.
- The state database web login has limited grants: it can read state, insert jobs and bulk rows, toggle plugins, update `last_login_at`, and manage `login_attempts`. It cannot write users, instances, backups, job rows, audit records or the schema. The root worker uses the MariaDB root socket login. `doctor` fails if MariaDB root is not `unix_socket` and also tries a real root login with no password as a non-root user.
- An append-only audit file (`paths.logs/audit.log`, `root:www-data` mode `0660`) records sign-in success, failure and block, logout, session expiry or revocation, password change, plugin on/off, job enqueue and job result, user create/password from the CLI, and Adminer open. Each record is one JSON line; the web app and the root worker append with a file lock. The file is outside the state database, so a state-database writer cannot edit it. Migration `013_drop_audit_table.sql` drops the old `audit_log` table.
- A session ends after 30 minutes without a request or after 8 hours in total. A password change increases the user `session_version`, so other open sessions must sign in again.
- The WordPress admin password is generated and is not written to the job log or job result. Set one with WP-CLI as the site user.
- Site database passwords are in the state database and in `wp-config.php`, not in `.siteanvil.json`. Secrets are removed from logged commands, errors and job results.
- Job logs are `root:www-data` mode `0640` in a `0750` folder. The worker log and the mDNS log are root-only (`0600`). Backups and state backups are root-only (`0700`). State backup temp files are created inside the root-only backup folder.
- Every POST needs a session with a CSRF token; the session uses strict mode, the cookie is `HttpOnly` and `SameSite=Lax`, and the CSRF token rotates at sign-in. Responses block framing, inline script, base changes and objects, and carry `Cache-Control: no-store`. `App::routeTable()` is the one route list: it sets the login, CSRF and post-login return rules. A unit test fails if a new POST route skips CSRF.
- Sign-in and account-password checks are rate limited per user name and IP in `login_attempts` (5 failures in 5 minutes). Unknown user names still run a dummy password check. Opening Adminer auto-login is limited to 30 opens per user and IP in 5 minutes.
- The job queue has 200 queued jobs overall and 10 pending jobs per site. An identical pending job returns the existing job id instead of adding a new row. When the worker starts, jobs left in `running` by an earlier worker become errors with a clear message.
- A backup stops when the site already has `backups.max_per_site` rows or when free disk space is under `backups.min_free_mb`. A version scan makes at most 20 wordpress.org lookups; later items keep their cached version.
- Account password changes become a signed `set_password` job. The web login cannot write `users.password_hash`. Use the new password after the worker runs. Sessions that are already open stay open, so sign out on a shared computer.
- Every control-plane POST request except `/adminer/` imports is limited to 64 KB at Apache. Larger requests get a 413 error. The control vhost sets the mod_php handler explicitly and the installer turns off the global `phpX.Y-fpm.conf` handler, so the control plane uses `/etc/php/<version>/apache2/php.ini` and its session settings. For `/adminer/`, Apache and the vhost's PHP settings allow request bodies, uploads and POST data up to 512 MB (`LimitRequestBody`, `upload_max_filesize`, `post_max_size`). Adminer runs in the control plane, not in the site PHP-FPM pool, so the per-site PHP settings do not change its import limit.
- Site route names use the same bounds as `Rules::slug`: 2 to 32 characters, start with a letter, and end with a letter or digit. Other names return 404.
- SSL certificates are self-signed and stored in `/etc/siteanvil/ssl` (root-only). They protect nothing against a hostile network. Do not treat them as production HTTPS.
- Site logs shown on the site page come from `<site>/logs/` only, up to the last 80 lines. `LogTail` and `SitePath` reject symlinked log paths, and the vhost refuses dotfiles and the logs folder.
- A state backup holds the control plane database, including site database passwords, job history and user password hashes. `/var/backups/siteanvil` is root-only.
- The theme choice is only in the browser (local storage). It is not part of the login.
- A backup holds the site files, including `wp-config.php` with its database password. `/var/backups/siteanvil` is root-only. Do not copy backups to a shared place as they are.
- Restore checks archive member paths, rejects links and special files, extracts with `--no-same-owner --no-same-permissions`, then checks the tree for symlinks. Backup prune refuses paths outside `backups/<slug>`.
- Adminer 6.3.4 runs as the site user with the site database login. It opens only after a SiteAnvil sign-in, only while the Databases plugin is on, and only through a POST from the Databases page with a CSRF token. Auto-login sets a mark in the Adminer session; Adminer follow-up requests need that mark, and `?username=` alone is refused. Asset requests use an allowlist. The file is verified by SHA-256 on every install, on every wrapper request, and in `doctor`.
- A broken plugin hook (site panel, web page, vhost data or doctor check) is logged as a warning and skipped. It does not stop the rest of the page, the vhost build or the doctor run. Plugin manifests and classes are read once per process; restart the worker after a plugin change. A plugin folder with no `plugins` row is off until you turn it on. `doctor` warns about a missing or invalid `plugin.json`.
- WP-CLI is pinned to 3.0.1. Its SHA-256 is checked in `doctor` and before every WP-CLI run. The installer replaces a missing or mismatched binary with the pinned release. WordPress core and plugin downloads are checked with `wp core verify-checksums` and `wp plugin verify-checksums` before use. WP-CLI 3.0.1 has no theme checksum command, so theme files are not checksum-verified; review a theme before you install it.
- Site vhosts use `AllowOverride None` with fixed WordPress rewrite rules. A site `.htaccess` cannot set handlers, `Options`, or redirects. Run `sudo /srv/siteanvil/bin/siteanvil site:vhost --all` after upgrading an existing install.
- The control plane serves HTTPS with a local self-signed certificate, sends HSTS, and uses `Secure` cookies. HTTP redirects to HTTPS. The certificate is not signed by a public authority. Use it only on a local network or through a VPN.
- The installer copies only runtime files (`bin`, `src`, `views`, `public`, `plugins`, `sql`, `etc`, `systemd`, `install`, `licenses`, docs, the SBOM and the config example). It removes stale dev files and old AdminerEvo files, and records the version, commit, tag and dirty flag in `/srv/siteanvil/RELEASE`. Release tarballs come only from a clean tagged commit and include a SHA-256 manifest.
- The PHP built-in server (local tests only) serves only known static files under `public/assets/` and `/favicon.ico`.
- Do not expose the control plane (`siteanvil.local` or `siteanvil.test`) to the internet. It uses a self-signed certificate and one password, with no second factor.

## Tests

Tracked tests do not need root or the public network. They start a private MariaDB in `/tmp`. `.github/workflows/ci.yml` runs the PHP syntax checks, shell syntax checks, ShellCheck, a secret scan, the license and SBOM check, and all three suites on each push and pull request. A `v*` tag also builds and stores the release tarball with `SHA256SUMS`.

```bash
php tests/unit-security.php
php tests/license-check.php
bash tests/security-regression.sh
bash tests/web-security.sh
sudo bash tests/root-isolation.sh   # optional, root-only host checks
```

## M5 done

Hardening and docs: input checks with clear messages, a 64 KB limit on POST bodies, length limits in the new-site form, README and `siteanvil doctor` hints, and a daily backup of the control plane database (`siteanvil state:backup`).

## M6 done

- **Bulk start and stop**: the Bulk page has a **Start or stop sites** form. It makes one `site_state` job per site and a result page with one row per site. `siteanvil site start --all` and `siteanvil site stop --all` do the same from the command line. Migration `005_bulk_site_state.sql` adds the `site` bulk kind.
- **PHP-FPM pool per site**: each site has a pool file in `/etc/php/<version>/fpm/pool.d/` and a socket in `/run/php/`. The vhost sends PHP requests to the pool. Create, restore as a new site, start and `site:vhost` write the pool; delete removes it; a failed create or restore removes it in the rollback. `doctor` checks PHP-FPM.

## M7 done

- **Per-site PHP settings**: each site has its own `memory_limit`, `max_execution_time`, `upload_max_filesize` and `post_max_size` (migration `006_php_settings.sql`). The site page has a **PHP settings** form, and the CLI has `siteanvil site:php`. A change is a `site_php` job: it validates the values, saves them, writes the site pool and reloads PHP-FPM. A failed write puts the old values back. These values apply to the site's PHP-FPM pool only. Adminer runs in the control plane, so database imports use the control-plane limit (512 MB).

## M8 done

- **Plugin system**: plugins live in `plugins/<id>/` with a `plugin.json` manifest and one class. `src/Plugins/PluginManager.php` finds them, adds their worker operations to `src/Ops/Registry.php`, joins their site page panels, vhost data, site delete cleanup, CLI commands, web pages and doctor checks. Migration `007_plugins.sql` adds `plugins` (on/off state) and `site_plugins` (per-site enabled flag and JSON data). The **Plugins** page lists every plugin and turns it on or off. The CLI has `plugin:list`, `plugin:enable` and `plugin:disable`.
- **SSL plugin**: the first plugin. It makes one self-signed certificate per site with `openssl`, writes a port 443 `<VirtualHost>` into the site vhost, and stores the certificate paths and dates in `site_plugins`. The site page has an **SSL (HTTPS)** panel, `/plugins/ssl` has an overview, and the CLI has `siteanvil ssl`. The worker operation `ssl_manage` handles enable, renew and disable with rollback on a failed vhost write. Delete removes the certificate folder. `install.sh` enables Apache `ssl` and creates `/etc/siteanvil/ssl`.

## M9 done

- **Core updates plugin**: the second plugin, in `plugins/core/`. It reads the WordPress core version of a site with `wp core version` and `wp core check-update`, stores the installed version, latest version, update flag and check time in `site_plugins`, and updates the core with `wp core update` and `wp core update-db`. Before an update it makes a backup with the label `before core update`; if the backup fails, the update stops. The site page has a **WordPress core** panel, `/plugins/core` has an overview, and the CLI has `siteanvil core [check|update] [SITE]`. When the plugin is on, the Versions page also shows the WordPress core version of each site and a scan checks the core version too. The worker operation `core_manage` checks and updates a running or stopped site, gives the files back to the web user and updates the site size. Version `0.11.0-m9`. Tests: `.tmp/test-m9.sh` and more checks in `.tmp/test-m2.sh`.

## M10 done

- **Databases plugin**: the third plugin, in `plugins/database/`. It shows each site database with name, user, table count and size, and a link to open the database in Adminer. The page is `/databases`, in the top navigation. The CLI command is `siteanvil database [SITE]`.
- **Adminer**: `public/adminer/index.php` wraps Adminer 6.3.4 (a single PHP file in `vendor/adminer/`, installed by `install.sh` with a SHA-256 check on every install). The wrapper needs a SiteAnvil login and a POST with a CSRF token from the Databases page. It checks the SiteAnvil user, uses strict session mode and rotates the Adminer session ID. The plugin must be on. `doctor` checks the Adminer file hash.
- Version `0.12.0-m10`. Tests: `tests/unit-security.php`, `tests/security-regression.sh`, `tests/web-security.sh`, and `sudo bash tests/root-isolation.sh` on a host.

Next ideas: per-site backup download, bulk core updates across sites.
