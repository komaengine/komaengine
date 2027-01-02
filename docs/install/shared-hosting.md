# Flat-file (ZIP) installation reference

This page is the reference for installing the KomaEngine release ZIP on any
host. For step-by-step instructions, use the guide for your platform:

- [Plesk](plesk.md)
- [cPanel](cpanel.md)
- [Ubuntu server (VPS)](ubuntu-vps.md)

Use this page directly for other control panels (DirectAdmin, CyberPanel, a
host's own panel), and as the explanation behind each step of those guides.

## Get the package

Download the release ZIP from the
[download page](https://komaengine.com/download/) or the
[releases page](https://github.com/komaengine/komaengine/releases), and note
the SHA-256 listed next to it. It is the asset named
`komaengine-YYYYMMDD-HHMMSS.zip`; GitHub's **Source code (zip)** and **Source
code (tar.gz)** downloads are the repository's source without `vendor/` or the
built assets, and cannot be installed. Check the downloaded file on your
computer before uploading it:

| Computer | Command |
|---|---|
| macOS | `shasum -a 256 komaengine-YYYYMMDD-HHMMSS.zip` |
| Linux | `sha256sum komaengine-YYYYMMDD-HHMMSS.zip` |
| Windows (PowerShell) | `Get-FileHash .\komaengine-YYYYMMDD-HHMMSS.zip -Algorithm SHA256` |

The printed value must match the published SHA-256 exactly (Windows prints it
in capitals; that is fine). If it does not match, download the file again. To
also check the signature, follow the [supply-chain guide](../SUPPLY_CHAIN.md).

To build the package yourself instead, use a trusted machine with Git, PHP,
Composer, Node/npm, `zip`, and `unzip`. Resolve and review the exact commit
first; the builder rejects branch names, tags, abbreviations, and an omitted
source revision:

```bash
SOURCE_COMMIT="$(git rev-parse HEAD)"
printf '%s\n' "$SOURCE_COMMIT"
KOMA_SOURCE_REF="$SOURCE_COMMIT" scripts/build-flatfile.sh
```

The builder exports that immutable Git tree into temporary staging, applies the
release allowlist, installs production dependencies, builds assets, creates
`dist/komaengine-<timestamp>/` and a matching ZIP, and prints the source commit
and ZIP SHA-256. `VERSION` supplies the authoritative version, and the package
records `<VERSION>+<first-12-source-commit>`, the full commit, exact-clean source
policy, and Composer/npm lock hashes in `KOMA-BUILD-METADATA.txt`. The artifact
inspector rejects any mismatch. Working-tree edits, ignored/private plugins, and unrelated
untracked files cannot enter the package. The package intentionally contains no
`.env`, database, test manga, logs, research files, workstation symlink, or
reusable `APP_KEY`.

`tests/Release/shared-hosting-smoke.sh` proves the extracted ZIP workflow in a
disposable PHP 8.4 Docker environment: clean install, restart, database queue,
scheduler, verified pre-update backup, one migration invocation, current-code
upgrade, exact-code rollback, and content/media checks. That is machine evidence
only. It does not prove a hosting provider's control panel, ownership model,
cron limits, long-running process policy, or symlink policy.

## Host requirements

- PHP 8.3–8.5 with GD, ZIP, PDO MySQL, mbstring, intl, bcmath, and fileinfo.
  Media in a bucket also needs `curl` and `SimpleXML`
  ([Media storage](../storage.md)); the local disk does not.
- MySQL or MariaDB credentials with table DDL and normal read/write access.
  KomaEngine is tested with MariaDB 11.8 and MySQL 8.4.
- A document root that points to the package's `public/` directory.
- Writable `storage/`, all storage runtime subdirectories, and
  `bootstrap/cache/`.
- A control-panel terminal or SSH access for key generation, health checks,
  backups, upgrades, and rollback.
- A cron job that can run `php artisan schedule:run` every minute, which also
  drains `archive-imports,default`, or a process supervisor for the queue
  worker.
- Permission to create `public/storage` as a link to `storage/app/public`.
  Manga pages and covers are stored separately under protected
  `storage/app/media` and are served only through KomaEngine authorization.
- Room on the server for media, or a private S3-compatible bucket for it
  instead (optional; see [Media storage](../storage.md), which also covers
  an optional CDN).

Treat a host that cannot point the document root at `public/`, create the exact
storage link, or run the required background work as unsupported until a
provider-specific deployment has been designed and tested. Do not work around a
document-root restriction by exposing the application root.

For the maximum documented archive size, configure approximately:

```ini
memory_limit=512M
upload_max_filesize=512M
post_max_size=520M
```

Individual durable pages are limited to 20 MB; the browser staging ceiling is
25 MB per page. A host may choose lower request limits, but large archive and
bulk operations will then be unavailable. A web server or proxy in front of
PHP can have its own request limit (Nginx's `client_max_body_size`); raise it
to match, or uploads fail with HTTP 413.

## Install on any host

These are the steps every guide follows. On a control panel, the PHP processes
normally run as your own hosting account, so files you upload or create are
already writable by PHP and no ownership changes are needed.

1. **Record what you install.** Note the exact ZIP filename, SHA-256,
   KomaEngine version, PHP version, database engine and version, and the host
   or control-panel name. Verify the ZIP hash before extracting it.
2. **Create the database.** Create an empty MySQL or MariaDB database and a
   database user, and give the user all privileges on that database. The
   account must be able to create and drop tables and read and write rows.
   Note the database name, user name, password, and host (usually
   `localhost`).
3. **Choose PHP.** Select PHP 8.3, 8.4, or 8.5 for the domain, confirm the
   required extensions are enabled, and raise the limits above.
4. **Upload and extract the ZIP outside the web folder.** Put it next to the
   folder the domain serves today (`httpdocs`, `public_html`, `www`), not
   inside it. Extracting creates a `komaengine/` folder.
5. **Point the domain at `komaengine/public`.** Change the domain's document
   root in the control panel. If the panel cannot do this, see
   [Hosts that cannot change the document root](#hosts-that-cannot-change-the-document-root).
6. **Turn on HTTPS** for the domain, with an automatic redirect from HTTP.
7. **Open a terminal and find the right PHP.** Change to the `komaengine`
   folder (the one that contains `artisan`) and run `php -v`. If it shows a
   version other than the one you chose for the domain, use the full path to
   the matching PHP program in every command below; each panel guide lists the
   usual paths.
8. **Create `.env` and keep it private:**

   ```bash
   cp .env.example .env
   chmod 600 .env
   ```

9. **Fill in `.env`.** Set `APP_URL` and the database values. See
   [Settings in `.env`](#settings-in-env).
   If you edit the file in a control-panel file manager, run `chmod 600 .env`
   again afterwards.
10. **Prepare the site** with one command, before the first web request:

    ```bash
    php artisan koma:setup
    ```

    It sets `.env` to mode `0600` (creating it from `.env.example` if it is
    missing), generates `APP_KEY` only when there is no valid key, creates
    `public/storage` as a relative link to `../storage/app/public`, prepares
    protected media storage, and runs the bootstrap readiness checks. It is
    safe to rerun; it never replaces a valid key or edits other `.env` values,
    and `--json` gives machine-readable output.
11. **Read the result.** Every readiness line should be `OK` except
    `migrations`, which shows `PENDING` until the installer has run. A step
    that says `FAILED` explains what to do. If PHP may not create links on the
    host, run the `ln -s ../storage/app/public public/storage` command it
    prints. The relative link keeps working if the host shows the folder at a
    different absolute path to PHP than to your terminal.

    The individual commands still work if you prefer them:
    `php artisan key:generate --force` (only once), the `ln -s` command
    above, `php artisan koma:media:protect`, and
    `php artisan koma:doctor --mode=bootstrap`.
12. **Run the web installer.** Print the setup token, open
    `https://your-domain/install`, and enter it:

    ```bash
    php artisan koma:installer-token
    ```

    The token is derived from the site's private `APP_KEY`; do not place it in
    a URL, log, screenshot, ticket, or chat. Confirm every required check is
    ready, test the database connection, choose where media lives (the local
    disk, or a bucket as in
    [Choosing a bucket when installing](../storage.md#choosing-a-bucket-when-installing)),
    and create the first Administrator.
    The installer revokes its browser grant and writes a durable completion
    marker when setup succeeds.
13. **Check the result:**

    ```bash
    php artisan koma:doctor --mode=operational
    ```

    Every line, including `installed`, should be `OK`.
14. **Start the background jobs.** Add the cron job in
    [Queue and scheduler](#queue-and-scheduler).
15. **Test.** Sign in, publish a small test series and chapter, and read its
    pages before adding real content.

### Hosts that cannot change the document root

Do not move `index.php` into `public_html` and improvise relative paths, and do
not unpack the whole package into the web folder. Serving the application root
exposes files that must remain private, including `.env`.

Instead, use one of these:

- A **subdomain or addon domain**, which most panels let you create with any
  document root, for example `manga.example.com` serving `komaengine/public`.
- Ask the host to change the domain's document root for you.

If neither is possible, the host is not supported for the ZIP package.

## Settings in `.env`

The ZIP's `.env.example` is already set up for production. These are the
values you set or check:

| Setting | Value | Notes |
|---|---|---|
| `APP_URL` | `https://manga.example.com` | The site's public address, with `https://` and no trailing slash. The installer updates it from the address you enter. |
| `TRUSTED_PROXIES` | `203.0.113.7` | Only behind a proxy or a CDN: its addresses, with commas between them. See [A proxy or CDN in front of your site](reverse-proxy.md). |
| `APP_ENV` | `production` | Already set. |
| `APP_DEBUG` | `false` | Already set. Never `true` on a public site: error pages would show internal details. |
| `APP_KEY` | (empty) | Filled in by `php artisan key:generate --force`. Never change it on an existing site. |
| `DB_CONNECTION` | `mysql` or `mariadb` | Match the database your host provides. |
| `DB_HOST` | `localhost` | Use the host your panel shows for the database. `localhost` is right on most panels; use `127.0.0.1` only if `localhost` fails. |
| `DB_PORT` | `3306` | The standard port; change it only if your host says so. |
| `DB_DATABASE`, `DB_USERNAME` | from your panel | Panels often add your account name as a prefix, for example `acct_komaengine`. Use the full names the panel shows. |
| `DB_PASSWORD` | from your panel | Put it in double quotes if it contains spaces or `#`. |
| `SESSION_COOKIE` | (not set) | Optional. The default name, `komaengine_session`, stays the same when the installer sets the site title. |
| `SESSION_DRIVER`, `CACHE_STORE` | `file` | Already set. |
| `QUEUE_CONNECTION` | `database` | Already set. Archive imports use the database queue. |
| `DB_QUEUE_RETRY_AFTER` | `3660` | Already set. Must stay higher than the worker's 3,600-second timeout. |
| `KOMA_QUEUE_VIA_SCHEDULER` | `true` | Already set. The one cron job also runs the queue worker. Set `false` only when a separate worker runs; see [Queue and scheduler](#queue-and-scheduler). |
| `KOMA_UPDATE_CHECK` | (not set) | Optional. `false` keeps the update notice off even if an administrator turns it on under **Updates**. With it off, KomaEngine makes no update requests, not even **Check now**. |
| `FILESYSTEM_DISK` | `public` | Already set. Manga pages are stored separately in protected storage. |
| `MEDIA_DISK_DRIVER` | `local` | Written by the installer. Keep `local` when you choose a bucket in the installer or under **Settings → Media & Storage**: those store the bucket in the database. The `.env` comment about media storage names only the other way, setting `s3` and the `MEDIA_S3_*` values here; see [Who chooses](../storage.md#who-chooses). |
| `LOG_STACK`, `LOG_DAILY_DAYS` | `daily`, `14` | Already set: one log file per day under `storage/logs`, kept for 14 days. |

The installer rewrites `APP_NAME`, `APP_URL`, the database values, and a few
storage settings when it finishes. It keeps every other line and always
leaves the file at mode `0600`.

## Ubuntu Server walkthrough

The Ubuntu walkthrough that used to be here is now the
[Ubuntu server guide](ubuntu-vps.md).

## Queue and scheduler

KomaEngine needs two kinds of background work:

- **The scheduler** publishes scheduled chapters. Run it every minute.
- **A queue worker** processes archive imports on the `archive-imports` and
  `default` queues, and a media move started from
  **Settings → Media & Storage**.

On a control panel, one cron job that runs every minute does both. Replace the
folder with the full path to your `komaengine` folder and `php` with the full
path to the PHP program your panel guide names:

```cron
* * * * * cd /full/path/to/komaengine && php artisan schedule:run >/dev/null 2>&1
```

This works because the package's `.env` sets `KOMA_QUEUE_VIA_SCHEDULER=true`.
Every minute the scheduler publishes due chapters and, unless a worker is
already running, starts one in the background with a 512 MB memory limit
(the panel's PHP settings apply to the website, not to cron jobs). The worker
processes whatever is waiting, one job at a time, and then exits, so nothing
keeps running between imports. While it runs, a lock stops the next minutes
from starting a second worker; the lock is released when the worker exits and
expires after 70 minutes at most, longer than the longest import.

On a server with root access, run the worker under a process supervisor
instead and set `KOMA_QUEUE_VIA_SCHEDULER=false`. The
[Ubuntu guide](ubuntu-vps.md#8-start-the-background-jobs) sets up both as
systemd services with the packaged `scripts/install-ubuntu-services.sh`. The
worker command is:

```bash
php artisan queue:work database --queue=archive-imports,default \
  --tries=1 --timeout=3600 --sleep=3
```

Docker Compose runs its own worker service and sets the option to `false`.

### Sites installed before 1.1.0

An older `.env` has no `KOMA_QUEUE_VIA_SCHEDULER` line, which means off, and
the site has two cron jobs: the `schedule:run` job above and a separate queue
worker job:

```cron
* * * * * cd /full/path/to/komaengine && php -d memory_limit=512M artisan queue:work database --queue=archive-imports,default --tries=1 --timeout=3600 --sleep=3 --stop-when-empty >/dev/null 2>&1
```

Both keep working after an upgrade. To move to one job, add
`KOMA_QUEUE_VIA_SCHEDULER=true` to `.env` and delete the queue worker job (the
one with `queue:work`). The change applies from the next minute.

### Host limits

Some shared hosts stop cron jobs after a few minutes or limit how often they
run. Small imports still finish, but a host that stops long jobs cannot
reliably import maximum-size archives. Ask the provider whether a PHP job that
runs for up to an hour is allowed, and import smaller archives if it is not.
If the host stops a worker in the middle of an import, its lock can hold back
new imports until it expires; see
[Troubleshooting](troubleshooting.md#archive-jobs-stay-queued-or-fail).

A media move between the local disk and a bucket from
**Settings → Media & Storage** runs on the same worker, a batch of about a
minute at a time. With the worker started by the cron job, it can wait up
to a minute to start or to go on after a stop, and a host that stops long
jobs can stop a batch; **Resume** goes on from there. This way of running a
move was not exercised before 1.4.0 (see
[On shared hosting](../storage.md#on-shared-hosting)). Where the host
allows a long command over SSH, `php artisan koma:media:migrate` runs the
same move without the queue.

Adding a [watermark](../watermark.md#pages-already-on-your-site) to the pages already
on the site, or removing it, runs on the same worker in the same way. Over SSH,
`php artisan koma:watermark apply` does it without the queue.

## Update and rollback

Never overwrite the running application in place. Keep the current exact ZIP
and application directory until the replacement passes acceptance.

1. Quiesce writes, stop the queue worker and scheduler, and create an encrypted
   secret bundle as described in the [recovery contract](recovery.md). Create
   and independently verify a new backup outside the application tree:

   ```bash
   php artisan koma:site-backup:create /absolute/backups/pre-update \
     --secrets-bundle=/absolute/secrets/koma-secrets.age
   php artisan koma:site-backup:verify /absolute/backups/pre-update
   ```

2. Extract the new exact ZIP into a new sibling directory. Copy the existing
   `.env` with mode `0600`, database connection, and stable `APP_KEY`; copy or
   mount the durable `storage/` inventory according to the host's deployment
   layout. Copy any theme or plugin you added yourself to the old
   `themes/` and `plugins/` directories; the package contains only the
   built-in ones. Extensions installed into the site (from **Plugins → Add
   new** or **Upload**) live in `storage/app/extensions/`, so they come along
   with `storage/`. Recreate `public/storage` rather than copying its old link. Copy
   `public/robots.txt` from the old directory as well: the installer wrote it
   and no package contains one. Do the same with any file you added to
   `public/`, such as `ads.txt`.
3. With the site still closed to writes, run `php artisan optimize:clear`,
   `php artisan storage:link --force`, exactly one
   `php artisan migrate --force` (it also runs the migrations of enabled
   plugins), and `php artisan koma:media:protect`. Where
   the release directory is owned by root, as in the [Ubuntu guide](ubuntu-vps.md), the
   PHP user cannot replace that link and the command stops with
   `symlink(): File exists`; create the link with `sudo ln -s` as that
   guide's step 5 does, and skip `storage:link`. The
   media command copies and verifies any legacy `storage/app/public/media`
   files before removing that public directory; it is safe to rerun and
   refuses conflicting files. Run operational doctor and inspect the migration
   output before switching the document root to the new directory.
4. Sign in and sample the catalog, reader, protected media routes, queue, scheduler, and
   logs. Restart PHP from the control panel and repeat the sample before
   reopening writes.
5. If acceptance fails, stop all writers. Restore the verified pre-update
   database, complete durable storage, encrypted secrets, and the matching old
   exact ZIP into a new isolated target. Restore the original `APP_KEY`, point
   the document root at that target, recreate the storage link, and rerun doctor
   and the same samples. Reverting only code or only the database is not a
   rollback.

A Koma Archive exports one series and is not a full-site backup.

### Can this site update itself?

**Updates** in the admin answers this. When a condition fails, the page
lists it with how to fix it, whether or not a newer release is waiting; the
checks that pass open under it, and **Health** shows the same.
`php artisan koma:update:status` prints the whole list (`--json` for a
script). When every condition holds and a newer verified release is known,
an administrator can click **Update to** that version
([one-click updates](#one-click-updates)); otherwise update by hand as above.
One-click updates start with 1.3: going from 1.1.x or earlier to the newest
version is a manual update. The conditions are:

- The site runs the official release ZIP (`KOMA_RUNTIME=standard`), and no
  file the package lists in `KOMA-FILES.sha256` was changed or removed.
  `storage/`, `bootstrap/cache/`, files the package does not contain (such as
  a plugin you added), and the PHP handler block cPanel writes into
  `public/.htaccess` do not count.
- The website and the cron job run PHP as the same user. A cron job created
  in the control panel for the site does.
- Both can write the `komaengine` folder and the folder that holds it, and
  `storage/` is on the same disk as that folder.
- The website's OPcache is off or checks files for changes
  (`opcache.validate_timestamps=1`).
- PHP's sodium and zip extensions load for the website and for cron.
- The cron job ran `schedule:run` in the last 5 minutes. Cron also reports
  its PHP every 15 minutes, so a new site shows **Cron has not run** until
  it has.
- The database is SQLite, MySQL, or MariaDB.
- The disk has room for three copies of the package plus a copy of the
  database.
- No archive import is running or waiting.
- The [watermark](../watermark.md) is not being added to or removed from existing
  pages.

Before an update switches versions, KomaEngine copies the whole database into
`storage/app/updates/`, and if the update fails after it starts changing the
database, it puts that copy back. With MySQL or MariaDB it uses `mysqldump`
when cron's PHP can run it, and a built-in copier when it cannot. The copy
covers every table in the database, so if other applications keep their
tables in the same database, a rollback puts theirs back to that moment too.
Give KomaEngine a database of its own. The copy is only for rolling back; it
is not a backup, so run `koma:site-backup:create` before you update.

When a newer release is known, the list also checks that this version can
update to it in one step and that the website and cron run the PHP it needs.
**Check now** (**Check again** once it has run) fetches the signed release
manifest from komaengine.com, and the signed directory when plugins or themes
from it are installed; like the daily update check, the requests carry
nothing about the site.
`KOMA_SELF_UPDATE=false` in `.env` turns one-click updates off, and
`KOMA_UPDATE_CHECK=false` stops every update request.

### One-click updates

On **Updates**, click **Check now**, then **Update to** the new version, and
confirm. Only
an administrator can, and only while every condition above holds. Make a
backup first (`koma:site-backup:create`, kept off the server): the copy the
update keeps is not one. The page then follows the update to the end with a
progress bar, and stays usable for you during maintenance (your browser gets
the maintenance bypass cookie when you click). If the site does not answer
for a moment while it switches versions, the page says so and keeps checking;
when an update to a new version ends, it loads again by itself on that
version. You can cancel until the switch starts. When
the update ends, a notice at the top of **Updates** says how, with the reason
if it rolled back, until you dismiss it. **Update history** lists the last
ten, each with its steps.

A one-click update follows the same steps as the manual update above, run by
cron one phase a minute, each in a fresh PHP process. `php artisan
koma:update:status` shows the phase and each step the updater recorded in
its journal, `storage/app/updates/state.json` (renamed to `last.json` when the
update ends).

1. **Stage** (the site keeps running): the updater checks the conditions
   above and the signed manifest again, downloads the release ZIP and checks
   it against the signed SHA-256, unpacks it beside the site as
   `komaengine.next-<version>`, and checks every file against that folder's
   `KOMA-FILES.sha256`. `php artisan koma:update:run --cancel` deletes it
   again.
2. **Switch** (next minute): the site goes into maintenance. The updater
   copies the database into `storage/app/updates/<id>/`, copies `.env` and
   your own files (anything the package does not list, such as
   `public/robots.txt`, `.user.ini`, or a plugin you added) into the new
   folder, adds cPanel's PHP handler lines to its `public/.htaccess`, and
   moves `storage/` and an SQLite database inside the site into it. It then
   renames `komaengine` to `komaengine.previous-<old version>` and the new
   folder to `komaengine`. If anything fails before that last rename, it
   puts everything back and leaves maintenance.
3. **Finish** (next minute, in the new version): `optimize:clear`,
   `storage:link --force`, one `migrate --force`, `koma:media:protect`, and
   the operational doctor. When they pass, maintenance ends.

The site is in maintenance from the switch until the finish passes, usually
two or three minutes.

If the finish fails, the update rolls back by itself: it restores the
database copy if migrations had started, moves `storage/` and the database
back, renames the new version to `komaengine.failed-<version>` and the
previous one to `komaengine` again, and the old version leaves maintenance
on its next run. The journal and `koma:update:status` say what failed.

If a run is cut off part-way (the host kills it, the server restarts), the
next cron run carries on from the last step in the journal; a run still
holding the update lock after 30 minutes counts as stuck. A step that stops
two runs is not tried a third time: the switch is undone, or the update rolls
back. If the new version cannot start at all, `php artisan` itself rolls the
update back on its third try, before it loads anything else.

#### Automatic patch updates

Under **Updates**, once update checks are on and every condition holds,
**Turn on automatic patch updates** lets the site install patch releases of
its own version by itself: with 1.3.0 installed, 1.3.1 but never 1.4.0 or
2.0.0. At 03:00 in the site's time zone (**Settings → General → Timezone**),
if the daily update check has verified a newer patch and the site can update
itself, it starts the same update an administrator starts on **Updates**,
with the same checks and rollback. It makes no request of its own until then.

Each version is tried once. If that update does not finish, the version is
not tried again by itself; starting it on **Updates** tries it once more. The dashboard
says how each automatic update ended until you dismiss it, and the
administration email gets a message whenever one is set, even with the Mail
setting for updates off. Turning update checks off turns automatic patch
updates off too, and `KOMA_SELF_UPDATE=false` stops them.

The previous version and the database copy are kept for rolling back: 14
days, or until a later update succeeds if that is later, so the newest
previous version always stays. A daily task then deletes them, and failed
versions the same way. They are not a backup: run `koma:site-backup:create`
and keep a copy off the server before you update. If an update stops
part-way and does not carry on, see
[Finish or undo an update by hand](recovery.md#finish-or-undo-an-update-by-hand).

## Real control-panel acceptance checklist

Use a fresh site or disposable subdomain with the intended provider. Do not
paste `.env`, credentials, `APP_KEY`, cookies, or secret-bundle contents into
the evidence.

- [ ] Record host/control-panel, PHP and database versions, exact KomaEngine
  build ID, ZIP SHA-256, tester, and UTC start time.
- [ ] Upload/extract the ZIP; set the domain root to `public/`; secure `.env` as
  `0600`; generate one unique key; create the storage link; prepare protected
  media storage.
- [ ] Generate `koma:installer-token` on the server; open `/install` over HTTPS;
  enter the token; confirm every required preflight row is `OK`; pass the
  database probe; create the first Administrator; run operational doctor.
- [ ] Sign in; publish one small chapter; confirm catalog, reader, and sampled
  media work after a control-panel PHP restart.
- [ ] Configure the real provider worker/cron and one-minute scheduler; prove an
  archive job is drained once and a scheduled chapter publishes once.
- [ ] Stop writers; create and verify a full-site backup outside the app host or
  primary account; retain the old exact ZIP and encrypted secret bundle.
- [ ] Upgrade from that backup using a new sibling directory and one migration
  invocation; repeat login/content/media/worker/scheduler/restart checks.
- [ ] Perform a full rollback into a new isolated target using the old exact
  ZIP, database, storage, and stable key; repeat the checks and record result,
  UTC finish time, sanitized logs/screenshots, and any provider limitation.

Passing this checklist is the real-host human gate. Docker or a developer shell
cannot clear it.
