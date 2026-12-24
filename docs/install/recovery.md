# Backup and recovery contract

This document locks the inventory and consistency rules for full-site
backup/restore tooling. The versioned on-disk contract is
[`koma-site-backup-v1`](../koma-site-backup-v1.md). SQLite/MySQL/MariaDB
capture/verification and guarded SQLite/MySQL/MariaDB restore into isolated
targets are implemented, but this is not a claim that automated recovery is
complete.

## Required backup inventory

A recoverable site backup must contain all of the following from one named
release and one consistent capture window:

1. A transactionally consistent SQLite file or MySQL/MariaDB logical/physical
   database backup, including migration and settings tables and every
   plugin's tables.
2. Protected manga media from `storage/app/media/`, or on a bucket site
   every object under the media prefix, with paths, sizes, and
   cryptographic hashes. The v1 archive retains its historical logical
   `storage/public/media/` name for compatibility, but restores those files
   into protected storage: the new site's `storage/app/media/`, or an empty
   bucket prefix (see [below](#restoring-media-into-a-bucket)).
3. Required private retained inputs under `storage/app/private/`, including
   archive sources still expected to be retryable.
4. The exact KomaEngine release identity, `composer.lock`, enabled plugin/theme
   code and manifests, and any operator-owned theme/plugin assets.
5. The environment/secret set, especially `APP_KEY`, database credentials,
   mail credentials, and deployment-specific configuration. Secrets must be
   encrypted separately from public artifacts.
6. A versioned inventory manifest recording capture time, database
   engine/version, application/release identity, file hashes, and backup-tool
   result.

Caches, sessions, logs, temporary import workspaces, `vendor/`, and compiled
assets may be omitted only when the documented restore process recreates them
from the exact release. Retained archive sources are not temporary when the UI
promises that they can be retried.

## Consistency rules

- Quiesce writes for the capture: enter maintenance/read-only mode and stop
  queue workers and the scheduler before coupling the database and filesystem
  snapshots.
- Do not copy a live SQLite file with an ordinary file copy. Use SQLite's
  online backup mechanism or stop every writer first.
- For MySQL/MariaDB, use a transactionally consistent dump/snapshot appropriate
  to the table engine, then capture media within the same quiesced window.
- A backup is incomplete until its manifest and hashes verify from separate
  storage. A command exit code alone is insufficient.
- Keep at least one recovery copy outside the application host and its primary
  storage account.

## Backup-format and command boundary

The v1 format is a self-verifying directory, not a Koma Archive or a monolithic
ZIP. It captures a consistent database artifact, protected media, retryable
private inputs, `composer.lock`, enabled extension code/manifests/assets, release
identity, an operator-supplied encrypted secret bundle, and a complete streamed
size/SHA-256 inventory. The precise layout, schema, command contract, and
security rules are in [`koma-site-backup-v1.md`](../koma-site-backup-v1.md).

The backup command creates into a sibling staging directory, validates all
artifacts, then atomically publishes the final backup. The restore command
likewise stages filesystem inventory into a sibling, validates the complete
backup before writing, then atomically publishes only a new isolated target. It
rejects existing, unsafe, in-project, active configured, backup-contained, and
symlinked targets. MySQL/MariaDB additionally use a mode-0600, option-allowlisted
target client file, a named empty target database, and a declared source/target
endpoint comparison before importing the logical dump. Imports force binary
mode, disable local infile, and should use an account limited to the empty
target database. Verify and default restore
inspection are non-mutating; restore requires explicit `--force` and never runs
migrations.

## Restore order and acceptance

1. Restore the exact application/plugin/theme release and stable secrets.
   The restore puts every plugin and theme the restoring release does not
   bundle into `storage/app/extensions/` itself. Copy any plugin you added
   to the old release's `plugins/` yourself from the backup's
   `release/extensions/plugins/<slug>` into the matching release's
   `plugins/`, or leave it in the installed folder; a restored database
   expects the same plugin versions. A missing plugin is disabled when the
   site first boots, except one that guards chapter access, such as Premium
   Chapters: that one stays enabled, and every chapter is closed until its
   folder is back. A database from before 1.4.1 does not record which plugins
   guard access, so there a missing one is disabled too and its paid or
   members-only chapters open to everyone: check that its folder is in place
   before the site starts.
2. Restore the database and media/private inventories without running new
   migrations against an older backup.
3. Restore ownership/permissions and the exact `public/storage` link.
4. Clear/rebuild disposable caches and compiled assets.
5. Set the restored site's media storage to the restore's media target
   before it first starts: `MEDIA_DISK_DRIVER=local` for the default
   target, or `MEDIA_DISK_DRIVER=s3` and the target prefix's `MEDIA_S3_*`
   values for a bucket target (`KOMA_MEDIA_*` under Docker). The restore
   report says which. A copy whose environment leaves storage to Settings
   may instead get the target prefix's values under
   **Settings → Media & Storage** once it starts: the restore removed the
   source's Settings bucket values and secret, and set `media_disk` to the
   target, so until then its media check fails rather than reaching the
   source's bucket. Never start a copy with the source site's bucket
   values: its marker check refuses that prefix, and the copy's media
   would be unavailable.
6. Start the matching release's web, worker, and scheduler services. Run any
   upgrade migrations only as a separate reviewed action after recovery is
   healthy; omit the Compose migration service during restore.
7. Require operational doctor success, administrator authentication, catalog
   access, a reader response, sampled media hash/HTTP checks, queue execution,
   and scheduler execution before reopening writes.

Rollback means restoring the matching pre-upgrade code, database, media, and
secret set. Replacing only code or only the database is not a valid rollback.

## Restoring media into a bucket

By default a restore copies the backup's media into the new site's
`storage/app/media/`, whether the backup came from a local site or a bucket
site, and removes any bucket binding and Settings bucket values from the
restored database. To put the
media into a bucket instead, create a new, empty prefix (in the same or
another bucket) and a credentials file for it:

```dotenv
# Restore target for the copy
MEDIA_S3_BUCKET=example-manga-media
MEDIA_S3_REGION=auto
MEDIA_S3_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
MEDIA_S3_ACCESS_KEY_ID=<access key id>
MEDIA_S3_SECRET_ACCESS_KEY=<secret access key>
MEDIA_S3_PATH_STYLE=false
MEDIA_S3_PREFIX=manga-restored
```

The file takes only `MEDIA_S3_*` lines (and `MEDIA_DISK_DRIVER=s3`, which
may be left out), `#` comments, and blank lines, with the meanings in
[the storage guide](../storage.md#settings). It must be an absolute path,
mode 0600, owned by the user running the restore, and not a symbolic link,
as for `--database-credentials`. Then inspect and restore:

```text
koma:site-backup:restore <backup> --target-root=<new-root> --media-target=bucket --media-credentials=<absolute-file>
koma:site-backup:restore <backup> --target-root=<new-root> --media-target=bucket --media-credentials=<absolute-file> --force
```

The inspection lists the prefix and refuses one that holds any file,
including a marker, and the restoring site's own bucket and prefix (or a
folder that holds it or sits inside it). With `--force`, the restore uploads
each media file straight from the verified backup, reads it back and
compares its SHA-256 before the next, then writes a new marker to the
prefix and records the same binding in the restored database. The
credentials file's contents never enter output, logs, the restored target,
or the backup; output names the bucket only by its endpoint host, bucket,
region, and prefix. Each object may take up to 5 minutes to upload or read
back. Reading back downloads every object again, so at a provider that
charges for downloads (egress) a bucket restore costs about as much as the
backup did, plus the upload requests.

The restored database's binding names only the new prefix, so the copy can
never use the source site's prefix, and a copy started against the source
prefix is refused by the media check. Give the restored site the same
`MEDIA_S3_*` values as the credentials file before it first starts (step 5
of the restore order above), or enter them under
**Settings → Media & Storage**, where the check accepts that prefix
because its marker names the copy.

## When a restore is interrupted

The backup is never modified, so every recovery below starts from it again.

- **Before the database import starts:** nothing was published and the staging
  copy is removed. Correct the reported problem and run the restore again.
- **During or after a MySQL/MariaDB import, before publication:** the command
  says whether the target database may be partly populated or was fully
  restored. Either way no site was published and that database has no matching
  files. Do not reuse or hand-edit it, and never point a retry at the active
  database. Provision a new empty database and run the restore again; a retry
  against the populated one is refused before anything is written.
- **Killed outright:** the restore cannot remove its own
  `.<target>.restore-staging-<id>` directory beside the target. The next
  inspection or restore reports it and stops. It is a private copy of backup
  content, so confirm no restore is still running, remove it yourself, and
  provision a new empty database if one was being loaded.

- **While or after media is uploaded to a bucket target:** the command says
  how many media files were uploaded and checked, and that the prefix is
  partly written. Nothing was published. Do not reuse that prefix: a retry
  against it is refused because it holds files. Use a new, empty prefix,
  and remove the partial one with the provider's tools when convenient.

There is no resume: an interrupted restore is always repeated in full from the
verified backup into a new target and, for MySQL/MariaDB, a new empty database
(and, for a bucket media target, a new empty prefix).
SQLite restores publish the database with the rest of the filesystem in one
atomic step and have no partly loaded state.

## Finish or undo an update by hand

A one-click update ([how it works](shared-hosting.md#one-click-updates))
undoes or rolls back by itself when a step fails, carries on from its journal
when a run is cut off, and `php artisan` rolls back a new version that cannot
start. Use this only when none of that can happen: the phase in `php artisan
koma:update:status` stays `switching`, `finishing`, or `rolling_back` for more
than a few cron runs, the last step is `rollback_stopped`, or the site folder
itself is missing (the server stopped between the two renames, so cron cannot
start in it). The site stays in maintenance until you finish.

In the commands below, `site` is the application folder (`komaengine` in the
guides), `site.next-<new>`, `site.previous-<old>`, and `site.failed-<new>`
the folders beside it, and `<id>` the update id that `koma:update:status`
prints. Stop cron first, so the updater does not run while you work, and
keep the journal: copy `storage/app/updates/state.json` somewhere safe. The
journal moves with `storage/`: if `site` has no `storage/app/updates/`, it is
in `site.next-<new>/storage/` or `site.previous-<old>/storage/`.

**Read the journal.** Each step is written before it runs, so the last step
listed is the one that may be half done; skip `resumed` lines, which only say
that a run carried on after the one before it stopped. Look for `storage/`
and, with SQLite, `database/database.sqlite` (with any `-wal` and `-shm`
files):

| Last step | Where things are | To undo | To finish |
| --- | --- | --- | --- |
| `switching` to `carried` | Everything in `site`; maybe a database copy in `storage/app/updates/<id>/` | Delete `site.next-<new>`; `php artisan up` | Undo, then start the update again |
| `moving_storage`, `storage_moved` | `storage/` in `site` or in `site.next-<new>` | Move `storage/` back into `site`, then as above | Undo first |
| `moving_database`, `database_moved` | The SQLite files in `site` or `site.next-<new>` | Move them back into `site/database/`, then as above | Undo first |
| `renaming_site`, `renaming_new` | `site` is missing, or holds the new version | Rename `site` to `site.next-<new>` if it holds the new version, then `site.previous-<old>` to `site`; then as above | Rename `site.next-<new>` to `site` if `site` is missing; then as for `switched` |
| `switched`, `finishing` to `checking` | The new version in `site` with `storage/` and the database | As for `rolling_back` below | From `site`: `php artisan optimize:clear`, `storage:link --force`, `migrate --force`, `koma:media:protect`, `koma:doctor --mode=operational`, then `php artisan up` |
| `rolling_back` to `renaming_previous`, `rollback_stopped` | Partly moved back | Finish the rollback: restore the database copy if `migrating` is in the journal, move `storage/` and the database into `site.previous-<old>`, rename `site` to `site.failed-<new>` and `site.previous-<old>` to `site`, then `php artisan optimize:clear` and `php artisan up` | — |

**Restore the database copy.** `storage/app/updates/<id>/snapshot.json`
names the file and its SHA-256; check it first with `sha256sum`.

- SQLite: with the site in maintenance and nothing running, copy
  `database.sqlite` from that folder over the site's database file and delete
  the database's `-wal` and `-shm` files.
- MySQL or MariaDB: the copy is `database.sql`. Drop every table, view, and
  trigger in the site's database (or recreate the database empty), then load
  it with `mariadb --defaults-extra-file=<client.cnf> <database> <
  database.sql`. A copy made by the built-in dumper starts with its own
  `DELIMITER` line, which the client understands.

A `storage.recreated-<time>` folder in either tree is one the updater set
aside: something wrote a new `storage/` in the site while the real one was
away. It holds only what was written then (usually a log); it is not the
site's storage.

**Afterwards**, rename `storage/app/updates/state.json` to `last.json` in the
same folder, which keeps it as the record of the last update, and delete
`boot-guard.json` there if it exists: while `state.json` exists, no new update
can start and the updater keeps trying to carry this one on. Then start cron
again. The `previous`, `failed`, and snapshot folders can be deleted once the
site works; otherwise a daily task deletes them after 14 days, or once a
later update succeeds if that is later, and keeps the newest previous
version.

## Koma Archive boundary

Koma Archive v2 is the default portable series export/import; v1 remains a
first-production compatibility option. Portable archives intentionally exclude
accounts, roles, site settings, credentials, comments, reports, plugins,
themes, and deployment state. It is not a full-site disaster-recovery backup.

## What KomaEngine provides

The [operations recommendations](../OPERATIONS_RECOVERY_POLICY.md) suggest a
backup frequency, how many copies to keep, an off-host receiver, key custody,
and recovery and data-loss goals. KomaEngine does not schedule or enforce any
of them.

SQLite, MySQL, and MariaDB `koma:site-backup:create` and
`koma:site-backup:verify` create and independently verify the v1 directory in
an operator-selected path. SQLite uses an online snapshot; MySQL and MariaDB
require InnoDB tables, plugin tables included, and use a transactionally
consistent logical dump with a temporary, non-logged credentials file. A
backup refused for another engine names each table to convert.

SQLite `koma:site-backup:restore --target-root=<new-isolated-root>` only
inspects by default, and restores only with `--force`, into a verified new
staging target with the database, durable storage, release inventory,
encrypted bundle, empty cache and views, and a checked storage link. MySQL and
MariaDB restore uses a separate, empty database through a non-logged
credentials file, and rejects a target that matches the active source. On a
bucket site, `koma:site-backup:create` downloads every media object into the
same v1 layout and checks it against the media the database names; a
restore puts media into the new root or an empty bucket prefix.

Before the first release these commands passed destructive drills in
disposable Docker environments: a temporary SQLite site and a temporary Compose
MariaDB site were each backed up, damaged, restored into new targets, and
checked for the doctor, administrator sign-in, catalog and reader, media,
private inputs, queue, scheduler, and restart. Upgrade and rollback from an
earlier pre-release build, and the shared-hosting update and rollback path,
were proven the same way, and one real cross-machine drill restored a small
MariaDB site from a separate Ubuntu server. That site was a few hundred
kilobytes with no manga media, so there is no production-scale recovery timing.
For 1.4, sites with media in a bucket passed the same kind of destructive
drill on SQLite and MariaDB against a throwaway S3-compatible test server,
including a restore killed during its upload and a backup checked by the
1.3.1 release's verifier; the
[operations recommendations](../OPERATIONS_RECOVERY_POLICY.md#what-has-been-tested)
give the timings.

KomaEngine is not a disaster-recovery service: it supplies verified backup and
restore commands, and the operator supplies the schedule, the off-host copy,
and the tested recovery.
