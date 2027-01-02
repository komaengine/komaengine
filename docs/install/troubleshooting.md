# Installation and operations troubleshooting

Start with the machine-readable readiness checks:

```bash
php artisan koma:doctor --mode=bootstrap --json
php artisan koma:doctor --mode=operational --json
```

Bootstrap mode checks the key, local media driver, database, migrations,
runtime paths, cache, storage link, and absence of the legacy public manga
directory. Before the web installer has run, an empty database shows
`migrations PENDING` (JSON: `"pending": ["migrations"]`), which counts as
ready. Operational mode also requires the terminal installer marker.

Once the site is installed, administrators can open **Health** in the admin
menu instead. It runs the same operational checks, with a fix and a link to
this page for each one that fails, and also shows when the scheduler last ran
and the queue worker last finished a job, waiting and failed jobs, the PHP
limits against the recommended values, free disk space, the release, and the
cron command for the site. Nothing on the page changes the site. **Official
build** says **Yes** only when the package's `KOMA-BUILD-METADATA.txt`
describes a clean exact-commit build of the running version. The page cannot
check signatures or whether files were changed afterwards, so use
[Verify a release](../SUPPLY_CHAIN.md#verify-a-release) for that.

## Common hosting problems

Find the message or symptom you see. For the step-by-step guides, see
[Installing KomaEngine](README.md).

| What you see | Usual cause | What to do |
|---|---|---|
| `KomaEngine cannot start: vendor/autoload.php is missing.`, or `Failed opening required '.../vendor/autoload.php'` | The folder came from GitHub's **Source code** download or a Git checkout. Neither includes `vendor/` or the built assets. | Download the release ZIP, `komaengine-YYYYMMDD-HHMMSS.zip`, from the [download page](https://komaengine.com/download/) and install it instead. To work on KomaEngine's own code, follow [Local development](local.md). |
| On an Ubuntu server, the site stops answering after a reboot, `apache2.service` is failed, or Nginx logs `bind() to 0.0.0.0:80 failed (98: Address already in use)` | Apache is installed next to Nginx, and the two compete for port 80. Ubuntu's `php` package pulls Apache in; earlier versions of the [Ubuntu guide](ubuntu-vps.md) installed it. | Remove Apache, then restart Nginx: `sudo apt purge apache2 apache2-bin apache2-data apache2-utils libapache2-mod-php8.3`, then `sudo systemctl reset-failed` and `sudo systemctl restart nginx`. PHP and PHP-FPM stay installed. |
| Your old site, a host placeholder page, or a file listing instead of KomaEngine | The domain still serves `httpdocs` or `public_html`. | Set the domain's document root to `komaengine/public` in the control panel. |
| The installer's **Web document root** check is not ready | Same as above, or the root points at `komaengine` instead of `komaengine/public`. | Point it at `komaengine/public` exactly. See [Wrong document root](#wrong-document-root). |
| `Composer detected issues in your platform: Your Composer dependencies require a PHP version ">= 8.3.0"` | The domain, or the terminal, uses an older PHP. | Choose PHP 8.3, 8.4, or 8.5 for the domain in the panel. In the terminal, run commands with the full path to the newer PHP; your panel guide lists it. |
| `php -v` in the terminal shows a different version from the panel | Panels keep several PHP versions; plain `php` is often the server's default. | Use the full path to the PHP version you chose for the domain in every command and cron job. |
| `No application encryption key has been specified.` | `.env` is missing, or `APP_KEY` is empty. | Run `php artisan key:generate --force` once in the `komaengine` folder. |
| The installer says `.env` `mode 0644 is unsafe` (or another mode) | A file manager or upload changed the file's permissions. | Run `chmod 600 .env` in the `komaengine` folder and reload the page. |
| Every page except the home page is `404 Not Found` | The web server is not passing requests to `index.php`. On Apache and LiteSpeed, `public/.htaccess` must be allowed; on Nginx, the site needs a `try_files` rule. | On Plesk, see the Plesk guide's note on Nginx-only hosting. Elsewhere, ask the host to allow `.htaccess` overrides (`AllowOverride All`). |
| `SQLSTATE[HY000] [1045] Access denied for user` | Wrong database user name or password. | Copy the full names from the panel, including any `account_` prefix. Re-type the password, and quote it in `.env` if it contains `#` or spaces. |
| `SQLSTATE[HY000] [2002] No such file or directory` | `DB_HOST=localhost` uses a socket that PHP cannot find. | Set `DB_HOST=127.0.0.1` and try again. |
| `SQLSTATE[HY000] [2002] Connection refused` or a timeout | Wrong database host or port. | Use the host and port the panel shows for the database. |
| `ln: failed to create symbolic link 'public/storage': File exists` | The link is already there. | Fine if `php artisan koma:doctor --mode=bootstrap` shows `storage_link OK`. Otherwise see [Permissions and storage link](#permissions-and-storage-link). |
| `Request Entity Too Large` (HTTP 413) when uploading | A web-server limit is lower than PHP's. | See [Upload failures](#upload-failures). |
| Scheduled chapters never publish, or archive imports stay queued | The cron job is not running, or uses the wrong path or PHP. | Check the cron job against [Queue and scheduler](shared-hosting.md#queue-and-scheduler). Run its command once by hand in the terminal to see its error. |

## Pages without styles, or visitors locked out together

On a site behind an HTTPS proxy, pages without styles and buttons that do nothing mean
that KomaEngine does not know about the proxy. So does an account that nobody can sign
in to after someone else typed wrong passwords. Name the proxy:
[A proxy or CDN in front of your site](reverse-proxy.md).

## Installer setup token

Before the first browser setup, run `php artisan koma:installer-token` as the
application user and enter that value on `/install`. The token is derived from
the site's private `APP_KEY`; do not put it in a URL or support log. An invalid
key prevents token generation. After installation, the command refuses to
print a token and the durable marker blocks stale browser sessions.

## Application key

`app_key: false` means `APP_KEY` is missing or invalid. On a flat-file install,
`php artisan koma:setup` writes one into `.env` only when there is no valid key.
Elsewhere, generate one unique key with `php artisan key:generate --show`,
store it in the correct environment, and restart the PHP/container processes. Never generate a replacement for an
existing site unless you accept losing sessions and encrypted values.

## Database or migrations

- Verify the selected PDO extension (`pdo_sqlite` or `pdo_mysql`).
- Verify host, port, database, username, and password without pasting secrets
  into logs or support messages.
- The installer account must create/drop a probe table and perform normal
  reads/writes.
- In Docker, inspect `docker compose --env-file <file> logs migrate db`.
- A failed migration or role seed does not write `installed_at`; correct the
  cause and retry the installer.
- A plugin whose database update fails when you enable it stays disabled, and
  **Admin → Plugins** shows the error under it. Correct the cause (often a
  newer plugin version) and enable it again; it carries on from the update
  that failed.
- **Database tables** failing in doctor or **System → Health** after you
  copied in a plugin update means that plugin's migrations have not run. Run
  `php artisan migrate --force` once, or disable and enable the plugin.
- On MySQL or MariaDB, a backup that stops with "requires every base table to
  use InnoDB" names the tables to convert. Convert them
  (`ALTER TABLE <name> ENGINE=InnoDB`) after taking a database dump of your
  own, or ask the plugin's author.

## Permissions and storage link

The PHP user needs create/read/delete access in `storage/` and
`bootstrap/cache/`. `public/storage` must be a symlink whose resolved target is
exactly `storage/app/public`. Move an occupying file/directory out of the way;
do not link the entire private `storage/app` tree.

The installer reports the first runtime path that fails its create/read/delete
probe. Fix ownership for the control-panel PHP user rather than applying `0777`.
The deployable `.env` must be a regular readable/writable file with mode `0600`;
an existing looser mode is rejected and every installer update rewrites it as
`0600`.

## Wrong document root

`Web document root: must point to the package public/ directory` means the
server-reported document root does not resolve exactly to KomaEngine's
`public/`. Change the domain/subdomain document root in the hosting panel. Do
not copy `index.php` into `public_html`, expose the application root, or edit
framework-relative paths as a shortcut. If the provider cannot select the
`public/` directory, the generic shared-host package is not supported there.

If `Public storage link` fails, confirm that `public/storage` is either absent
or the exact link to `storage/app/public`. An ordinary directory, wrong link,
or host-wide symlink prohibition must be resolved before installation.

If `legacy_public_media_absent` fails, stop writers and run
`php artisan koma:media:protect`. It verifies copies before removing the old
public directory and refuses a conflicting destination; never resolve a
conflict by deleting either copy without comparing it to a verified backup.

## Upload failures

HTTP 413 or an upload that never reaches KomaEngine usually means the proxy or
PHP request limit is too low. Align the web server, proxy, `upload_max_filesize`,
and `post_max_size`. KomaEngine then enforces its own decoded-image, 20 MB page,
25 MB temporary page, and 500 MB archive limits. Corrupt, animated, oversized,
or falsely named images are rejected intentionally.

## Media in a bucket

When images answer 503, uploads fail, or the Docker stack is unhealthy on a
site whose media is in a bucket, run the operational doctor:

```bash
php artisan koma:doctor --mode=operational
```

Its `Media storage` line names the bucket, and a failed check gives a code
and what to fix; the [storage guide](../storage.md#checking-the-bucket)
explains each code. A failure at the `write` step with a key that may
write can be a bucket that refuses the upload's `private` ACL (see
[What was tested](../storage.md#what-was-tested)). Pages that show as
unavailable after `MEDIA_DISK_DRIVER` was changed by hand were not moved:
change it back, then move them as in
[Switching an existing site](../storage.md#switching-an-existing-site). A
move from Settings that waits for the queue worker needs the worker or
the cron job in [Queue and scheduler](shared-hosting.md#queue-and-scheduler).

## Archive jobs stay queued or fail

Run a worker on `archive-imports,default`; keep its 3,600-second timeout lower
than the 3,660-second database reservation lease. Docker includes this worker.

On a control panel with one cron job, the scheduler starts the worker. Check
that `.env` has `KOMA_QUEUE_VIA_SCHEDULER=true` and that
`php artisan schedule:list` shows a `queue:work` entry. If the host stopped a
worker in the middle of an import, its lock can keep new workers from starting
for up to 70 minutes. When no import is running, remove the lock at once:

```bash
php artisan schedule:clear-cache
```
The admin archive screen can retry an owned failed import while its retained
source exists, or discard a terminal source. Do not run two manual retries for
the same import; jobs also carry an import-scoped overlap lock.

On the documented Ubuntu/systemd deployment, reinstall or verify the generated
units and inspect the worker log:

```bash
cd /srv/komaengine/current
sudo ./scripts/install-ubuntu-services.sh \
  --app-root=/srv/komaengine/current
sudo systemctl --no-pager --full status komaengine-queue.service
sudo journalctl -u komaengine-queue.service -n 100 --no-pager
```

The installer is idempotent and refuses to overwrite a unit whose contents
differ. Review an intentional local customization before deciding whether to
rerun it with `--force`; forced replacement keeps a timestamped backup.

## Scheduled chapters do not publish

Run `php artisan schedule:list`, then ensure `schedule:run` executes every
minute or the Docker `scheduler` service is healthy. On Ubuntu, also inspect
`komaengine-scheduler.timer` and `komaengine-scheduler.service` with
`systemctl status` and `journalctl`. Publication times follow the site's time zone
(**Settings → General → Timezone**).

A chapter that [waits for an editor](../team-review.md) is not published, even when
the time its uploader asked for passes. Editors find it under **Series & Chapters →
Review Queue**.

## Every chapter is closed

When every chapter, free ones too, says "This chapter cannot be opened right
now. Please try again later.", an enabled plugin that guards chapter access
(Premium Chapters, Members-only, or one of your own) did not load. KomaEngine
cannot tell which chapters it restricts, so it closes them all rather than
opening a paid one. **Admin → Plugins** names the plugin:

- **Under "Not loaded":** KomaEngine could not use its folder, for the reason
  shown. "The plugin manifest could not be found." means the folder is
  missing: put it back, or install the plugin again from **Plugins → Add
  new**; it is still enabled. On Docker, a plugin copied in by hand must be
  in every container (app, worker, and scheduler).
- **"Failed during …: every chapter is closed":** the plugin stopped with the
  error shown there, and the site's log has the details. Fix or update the
  plugin.

Chapters open by the plugin's rules again on the first request after the
cause is fixed. **Disable** also opens them, but to everyone: paid and
members-only chapters are then free to read.

When only some chapters say this, the plugin loaded but failed while deciding
those chapters; **Plugins** shows "Failed during chapter access" with the
error.

## Archive staging residue

Archive imports and exports and extension installs remove their own staging
workspace. One that was killed outright (out of memory, host reboot,
`kill -9`) cannot, and leaves a UUID-named directory under
`storage/app/archive-import-temp/`, `storage/app/archive-temp/`, or
`storage/app/extension-staging/`. A one-click update keeps its download and
database copy in `storage/app/updates/<id>/` instead; this command does not
touch them.

```bash
php artisan koma:archive-temp:clean            # preview; changes nothing
php artisan koma:archive-temp:clean --force    # delete what the preview listed
```

In Docker, run it in the app container as `www-data`, as for `koma:doctor`.
The command only considers UUID-named directories directly inside those
directories that nothing has touched for `--older-than-days` (default 7,
minimum 1). It leaves every import workspace alone while an archive import is
running or when it cannot tell, refuses symbolic links and unexpected contents,
and checks each workspace again immediately before deleting it. It never looks at retained
source archives under `storage/app/private/`; discard those from the import
screen. It is not scheduled: run it when disk usage or the preview says so.

## One-click update stopped or rolled back

Run `php artisan koma:update:status`. It prints the update's phase, the last
error, and its latest journal steps; `storage/app/updates/state.json` holds
the whole journal while the update is under way, and `last.json` beside it
once it has ended. Find the last step below; `resumed` lines only say that a
run carried on after the one before it stopped.

- **`failed` after `checked`, `downloaded`, `extracting`, `extracted`, or
  `verified`:** staging stopped and removed what it unpacked; the site was
  never touched. The error says why: the site stopped being eligible (fix the
  condition **Updates** shows), the manifest or download did not verify
  (check again later; do not work around it), or a folder named
  `komaengine.next-<version>` already exists beside the site (move it away).
  Then start the update again.
- **`failed` after a switch step (`checked_again` to `switched`):** the
  switch was undone: the site, `storage/`, and the database are back where
  they were, the staged folder is removed, and maintenance is off. A
  `komaengine.previous-<version>` folder that already exists stops the switch
  before anything changes; move it elsewhere first.
- **`rolled_back`, then `reported`:** the new version failed to finish, the
  database copy was restored if migrations had started, and the previous
  version runs again. The failed version is kept as
  `komaengine.failed-<version>`; its `storage/logs/` stays with the site, so
  read the site's own log for the migration or doctor error.
- **`rolled_back_by_guard`, then `reported`:** the new version could not
  start at all (the error says why, often a PHP fatal error), so `php
  artisan` rolled it back on its third try. Nothing had touched the
  database. The new version is kept as `komaengine.failed-<version>`.
- **`rolled_back` but not `reported`:** the old version reports on its next
  cron run. If cron does not run, see
  [Scheduled chapters do not publish](#scheduled-chapters-do-not-publish).
- **`failed` or `rolled_back` with "The update stopped twice at …":** two
  runs in a row were cut off at that step (often a host's time or memory
  limit for cron jobs), so the updater undid the switch or rolled back
  instead of trying a third time. Raise the limit, or update by hand.
- **The phase is still `switching`, `finishing`, or `rolling_back` a few
  minutes later:** the next cron run carries on from the last step by itself.
  If the phase does not move, the last step is `rollback_stopped`, or the
  site folder is missing, the site stays in maintenance: follow
  [Finish or undo an update by hand](recovery.md#finish-or-undo-an-update-by-hand).
- **An automatic patch update did not happen:** it runs at 03:00 in the
  site's time zone and only when update checks are on, every condition on
  **Updates** passes, the daily check has found a newer *patch* release (a
  minor or major one waits for an administrator), and that version was not
  already tried automatically. The site's log has one line from each night's
  run saying which of these stopped it.
- **A `storage.recreated-<time>` folder:** while a cut-off update had
  `storage/` in the other folder, something wrote a new `storage/` in the
  site (a log line or a page view). The updater set it aside so the real one
  could come back; read its log, then delete it.

## Logs

- Flat-file packages: one file per day, `storage/logs/laravel-YYYY-MM-DD.log`.
  Files older than `LOG_DAILY_DAYS` (14) are removed. That limits age, not
  bytes, so an error storm can still fill a disk; watch `storage/logs`.
- A `.env` that says `LOG_STACK=single`, including one copied from an older
  package or a local checkout, writes a single `storage/logs/laravel.log` that
  never rotates. Set `LOG_STACK=daily` and `LOG_DAILY_DAYS=14` in production.
- Docker: `docker compose --env-file <file> logs app worker scheduler migrate`.
  Each container retains a bounded, rotated tail; see [Docker](docker.md).

Installer UI messages use stable public error codes and intentionally omit raw
credentials and internal paths. Use the server log to correlate the underlying
exception. See [recovery](recovery.md) before changing or restoring data.

For shared-host updates, never run rollback against a database already migrated
by newer code. Restore the verified pre-update database, durable storage,
encrypted secrets/stable `APP_KEY`, and exact matching old package together in
a new isolated target.
