# Media storage

KomaEngine keeps manga pages, covers and their thumbnails, and the uploaded
logo and site icon on the **media disk**. By default that is a private
folder on the server, `storage/app/media`, and a site that keeps it there
needs nothing from this page. From 1.4, the media disk can instead be a
**private bucket** at Amazon S3 or an S3-compatible provider, in an account
of your own. A bucket is optional, and it is part of the MIT Community
Edition: KomaEngine still runs on your server, still serves every image
itself, and uses no service run by KomaEngine.

The project tested bucket storage against one S3-compatible test server
only, not against Amazon S3 or any other provider; read
[What was tested](#what-was-tested) before you choose one.

This page covers choosing a bucket, in the web installer, in
**Settings → Media & Storage**, or from the server environment, and moving
an existing site's media into a bucket or back, from Settings or with
`php artisan koma:media:migrate` (see
[Switching an existing site](#switching-an-existing-site)).

1. [How bucket media works](#how-bucket-media-works)
2. [Before you start](#before-you-start)
3. [Choosing a bucket in the admin](#choosing-a-bucket-in-the-admin) or
   [when installing](#choosing-a-bucket-when-installing), or in the
   environment: [Settings](#settings) and [Docker](#docker)
4. [Providers](#providers), and [what was tested](#what-was-tested)
5. [Checking the bucket](#checking-the-bucket): `koma:doctor`, Health, and
   what each failure means
6. [Costs and time](#costs-and-time): requests and downloads, and what the
   project measured
7. [Backups](#backups)
8. [Switching an existing site](#switching-an-existing-site): moving media
   both ways, the pause on media changes, pruning the old copy, and
   recovering from an interrupted move
9. [A CDN in front of media](#a-cdn-in-front-of-media): what may be
   cached, how to set up the CDN, and what can stay cached
10. [Privacy](#privacy) and [limits](#limits)

## How bucket media works

- **Readers never see the bucket.** Every page, cover, and branding image is
  still served by KomaEngine at the same addresses. KomaEngine reads the
  object from the bucket and streams it to the reader, after the same
  checks as before: paid chapters, members-only and private series, and
  mature-content gates decide exactly as they do on local storage. The
  bucket can, and must, stay private. A CDN, if you set one, also fetches
  from KomaEngine, never from the bucket
  ([A CDN in front of media](#a-cdn-in-front-of-media)).
- Because every image passes through your server, it costs server bandwidth
  and, at providers that charge for it, bucket egress to your server (see
  [Costs and time](#costs-and-time)).
- Everything else stays on the server: the database, `.env`, sessions,
  cache, logs, installed plugins and themes, imports in progress, and
  full-site backups.
- KomaEngine keeps everything under one folder of the bucket, the **prefix**
  (`MEDIA_S3_PREFIX`). Give each site a prefix of its own.

## Before you start

1. **Create a private bucket.** Turn on the provider's "block public access"
   setting, or leave the bucket private. A public bucket would hand paid and
   private pages to anyone who guesses a file name; `koma:doctor` warns if it
   can read a file without a key.
2. **Create an access key for KomaEngine alone**, limited to this bucket (or
   to its prefix). It needs:

   | Permission | On | Used for |
   | --- | --- | --- |
   | `s3:GetObject` | the bucket's objects | reading media |
   | `s3:PutObject` | the bucket's objects | uploads |
   | `s3:DeleteObject` | the bucket's objects | deleting chapters, series, and old covers |
   | `s3:ListBucket` | the bucket | the reader's page list and the checks |

   `s3:ListBucket` matters even though it looks optional. Without it, the
   provider answers a request for a missing file with **403 Forbidden**
   instead of **404 Not Found**, so KomaEngine cannot tell "this page was
   deleted" from "the bucket refused", and a missing image answers **503**
   instead of 404. `koma:doctor` fails with `denied_list` when the key may not
   list.

   Here is an Amazon S3 policy for a bucket named `example-manga-media`
   (replace the name; other providers have their own key permission screens):

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [
       {
         "Effect": "Allow",
         "Action": ["s3:ListBucket"],
         "Resource": "arn:aws:s3:::example-manga-media"
       },
       {
         "Effect": "Allow",
         "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
         "Resource": "arn:aws:s3:::example-manga-media/*"
       }
     ]
   }
   ```

3. **Check the server's clock.** Signed requests fail when the clock is more
   than a few minutes off. Most servers set it from a time server (NTP).
4. On a non-Docker install, the PHP `curl` and `SimpleXML` extensions must be
   enabled. Docker images already have them. Only a bucket needs them: the
   local disk works without them, and the installer lists them as optional
   and leaves the bucket choice disabled while one is missing.

## Choosing a bucket in the admin

On a site whose server environment sets no bucket (see
[Who chooses](#who-chooses)), an administrator chooses one under
**Settings → Media & Storage**, in the **Storage** panel:

1. Pick the **Provider**. While media is on the local disk and no bucket is
   saved, it reads **Disabled (local storage)**, and the fields, buttons, and
   **Move media** card described below appear once you pick one. The choice
   only fills in hints: the endpoint's form, `auto` as R2's region, and
   path-style addressing for MinIO. Every value stays editable, and every
   provider uses the same driver.
2. Enter the **Endpoint** (empty for Amazon S3), **Region**, **Bucket**,
   **Prefix**, **Access key ID**, and **Secret access key**, with the
   meanings in the [table below](#settings) and the values in
   [Providers](#providers).
3. **Test connection** checks the values as typed, before they are saved:
   it writes, reads, lists, and deletes a small file under the prefix's
   `.koma/` folder, then says what the prefix holds (nothing yet, this
   site's media, another copy of the site's, or files KomaEngine did not
   put there). It shows only KomaEngine's own messages, never the
   provider's answer. Each administrator may run six storage checks a
   minute (tests, switches, and checked saves together).
4. **Save** stores the values. Saving never moves media or switches
   storage.
5. On a site with **no media yet** (no page, cover, logo, site icon, or
   watermark logo, and nothing in `storage/app/media`), **Switch to the
   bucket** checks the saved values, marks the prefix as this site's
   (`.koma/site.json`), keeps media in the bucket from then on, and asks the
   queue workers to restart so none keeps the old storage. **Switch to the local disk** goes back the
   same way while the bucket holds nothing but `.koma/`. A site with media
   shows the **Move media** card instead, which moves it and then switches
   (see [Moving from Settings](#moving-from-settings)).

While media is in the bucket, new bucket values are saved only when they
pass the check and reach this site's own prefix, such as a new access key
for the same bucket; anything else would move the site away from its
media, so it is refused. During an unfinished `koma:media:migrate`, the
values cannot change at all.

### Choosing a bucket when installing

The web installer's **Where should pages live?** step offers the same
choice, so a new site can start on a bucket:

1. Choose **S3-compatible bucket** instead of **Local disk**.
2. Fill in the same fields as the Storage panel. The secret is kept on the
   server for the rest of the install, encrypted with `APP_KEY`, and the
   field is emptied once you leave it; leave it empty to keep that secret.
3. **Test connection** runs the same checks, and the prefix must be empty
   (or hold only this install's own marker from an earlier attempt).
   **Continue** stays disabled until a test passes with the values shown;
   changing any value, the secret included, needs a new test. Tests count
   against six storage checks a minute for each visitor.

**Install Koma Engine** checks the bucket once more before writing
anything, stores the values as **Save** would (`media_disk` is `s3`), marks
the prefix as this site's, and asks the queue workers to restart. `.env`
keeps `MEDIA_DISK_DRIVER=local`: the bucket is a Settings choice, so it
can be changed later under **Settings → Media & Storage**.

The installer offers the bucket only when the server can use one: when
the server environment chooses media storage (see
[Who chooses](#who-chooses)), the step shows that choice read-only, and
without the PHP `curl` or `SimpleXML` extension the bucket is disabled
with the missing one named. Neither affects the local disk.

### The secret and APP_KEY

The secret access key is stored in the database encrypted with the site's
`APP_KEY`, as the SMTP password is. A saved secret is never sent back to
the browser: its field shows a row of dots, which saving leaves untouched,
and emptying the field clears it. A site whose `APP_KEY` changes (a new
key, or the database moved to another server by hand) cannot decrypt it:
`koma:doctor` and Health say `Secret access key cannot be decrypted with
this site's APP_KEY; enter it again`, and uploads and images fail until it
is entered again in Settings. A full-site restore never keeps the source's
bucket values at all (see [Backups](#backups)).

### Addresses KomaEngine contacts

Settings make the server connect to an address an administrator types, so
an endpoint typed there:

- starts with `https://`; `http://` only when the server environment sets
  `MEDIA_S3_ALLOW_HTTP=true`, for a test server on a private network;
- is only the provider's address, with no user name, password, path,
  query, or fragment;
- is not `localhost` or an IP address outside the public internet:
  loopback, private, link-local (such as the cloud metadata address
  `169.254.169.254`, or `fd00:ec2::254`), unspecified, or reserved, IPv6
  forms of them included, and not a number written as an address in
  another form (such as `2130706433`).

A bucket name follows S3's rules (3 to 63 lowercase letters, digits, dots,
and hyphens, starting and ending with a letter or digit), and the prefix
may not start with `/` or contain `..`.

Before each check connects (Test connection, the switch, a checked save,
`koma:doctor`, Health, and the start of `koma:media:migrate`), KomaEngine
looks up the host name the request goes to, refuses it (`address_refused`)
if any address it leads to is loopback, link-local (cloud metadata
included), unspecified, multicast, or reserved, and then connects only to
the addresses it checked. A host name may lead to a private network
address, such as a MinIO server on the same network. Uploads and image
requests between checks follow the host name as the server's resolver
answers it, and Health's check runs at most five minutes apart. An endpoint
set in the server environment is the server owner's choice and is not held
to these rules.

### Who chooses

The **server environment** chooses media storage when it sets
`MEDIA_DISK_DRIVER` to anything but `local`, or sets any of
`MEDIA_S3_BUCKET`, `MEDIA_S3_REGION`, `MEDIA_S3_ENDPOINT`,
`MEDIA_S3_ACCESS_KEY_ID`, `MEDIA_S3_SECRET_ACCESS_KEY`, or
`MEDIA_S3_PREFIX` (Docker sets `MEDIA_S3_PATH_STYLE` and
`MEDIA_S3_ALLOW_HTTP` to `false` for every site, so those two alone do not
count). The Storage panel then shows the environment's bucket read-only
(where it is, and only whether the key and secret are set) with
**Test connection** for it, and offers no switch. Otherwise **Settings**
choose: the `media_disk` setting (`local`, or `s3` when the installer or
the Storage panel chose a bucket) and the bucket values above.

So there are two ways to put media in a bucket, and either is enough. The
comment in a flat-file install's `.env` (from the package's `.env.example`)
names only the environment's way, `MEDIA_DISK_DRIVER=s3`; the installer and
**Settings → Media & Storage** are the other, and they leave
`MEDIA_DISK_DRIVER=local` and no `MEDIA_S3_*` value in `.env`. On a site
whose bucket Settings chose, leave those lines as they are.

If a site whose media Settings moved into a bucket later gets `MEDIA_S3_*`
values in its environment while `MEDIA_DISK_DRIVER` stays `local`, the
environment takes over and selects the local disk, where that media is
not. `koma:doctor` then fails `media_driver` with
`settings_bucket_ignored`: set `MEDIA_DISK_DRIVER=s3` with that bucket's
values, or remove the `MEDIA_S3_*` values so Settings choose again.

## Settings

In the server environment, bucket storage is configured with these values:
`.env` on a non-Docker install, the Docker env file under Docker. The admin
shows where the bucket is, read-only, and never the key or the secret; they
are never displayed or logged.

| Variable | Value |
| --- | --- |
| `MEDIA_DISK_DRIVER` | `local` (the default) or `s3` |
| `MEDIA_S3_BUCKET` | The bucket's name |
| `MEDIA_S3_REGION` | The bucket's region, such as `us-east-1`; `auto` for Cloudflare R2 |
| `MEDIA_S3_ENDPOINT` | The provider's `https://` address. Leave it empty for Amazon S3 |
| `MEDIA_S3_ACCESS_KEY_ID` | The access key's ID |
| `MEDIA_S3_SECRET_ACCESS_KEY` | The access key's secret |
| `MEDIA_S3_PATH_STYLE` | `true` for providers that need the bucket in the path (MinIO, some others); otherwise `false` |
| `MEDIA_S3_PREFIX` | Optional folder inside the bucket, such as `komaengine` or `sites/manga`. Empty uses the whole bucket |
| `MEDIA_S3_ALLOW_HTTP` | `false`. Set `true` only to reach a test server over `http://` on a private network |

For example, in `.env`:

```dotenv
MEDIA_DISK_DRIVER=s3
MEDIA_S3_BUCKET=example-manga-media
MEDIA_S3_REGION=auto
MEDIA_S3_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
MEDIA_S3_ACCESS_KEY_ID=<access key id>
MEDIA_S3_SECRET_ACCESS_KEY=<secret access key>
MEDIA_S3_PATH_STYLE=false
MEDIA_S3_PREFIX=manga
```

After changing `.env` on a non-Docker install, clear the cached
configuration if you use one (`php artisan config:clear`, or
`php artisan config:cache` again), then run `php artisan koma:doctor`.

KomaEngine uses only these values for media. It never reads `AWS_*`
variables, `~/.aws` files, or a cloud server's metadata address for them.

A value KomaEngine cannot use (for example a missing secret, or an `http://`
endpoint without `MEDIA_S3_ALLOW_HTTP=true`) does not stop the site.
Uploads and images fail until it is fixed, and `koma:doctor` names the
variable.

### Docker

The Compose file passes these from your Docker env file, each with a
`KOMA_` in front:

```dotenv
KOMA_MEDIA_DISK_DRIVER=s3
KOMA_MEDIA_S3_BUCKET=example-manga-media
KOMA_MEDIA_S3_REGION=us-east-1
KOMA_MEDIA_S3_ENDPOINT=
KOMA_MEDIA_S3_ACCESS_KEY_ID=<access key id>
KOMA_MEDIA_S3_SECRET_ACCESS_KEY=<secret access key>
KOMA_MEDIA_S3_PATH_STYLE=false
KOMA_MEDIA_S3_PREFIX=manga
KOMA_MEDIA_S3_ALLOW_HTTP=false
```

Keep the key and secret in that env file only, then run
`docker compose --env-file <your env file> up -d --wait`. The web container's
healthcheck includes the bucket check, so the stack is reported unhealthy
while the bucket cannot be reached (see [docs/install/docker.md](install/docker.md)).

## Providers

Every provider below uses the same driver; only the values differ. The
**Provider** choice in Settings and in the installer only fills in the
hints in this table, and every value stays editable. Replace everything in
angle brackets.

| Provider | `MEDIA_S3_ENDPOINT` | `MEDIA_S3_REGION` | `MEDIA_S3_PATH_STYLE` |
| --- | --- | --- | --- |
| Amazon S3 | empty | the bucket's region, such as `eu-west-1` | `false` |
| Cloudflare R2 | `https://<account-id>.r2.cloudflarestorage.com` | `auto` | `false` |
| Backblaze B2 | `https://s3.<region>.backblazeb2.com` | the region in that address, such as `us-west-004` | `false` |
| MinIO or another S3-compatible server | its address, such as `https://minio.example.net` | the server's region, often `us-east-1` | `true` |

### What was tested

Before 1.4.0, the project tested bucket storage against one S3-compatible
server only: **versitygw**, a test server that ran in a throwaway container
on the same machine as KomaEngine. Amazon S3, Cloudflare R2, Backblaze B2,
and MinIO are configuration presets. None of them was tried: they are
expected to work, not known to. So:

- run **Test connection** (or `koma:doctor`) before you move any media; it
  writes, reads, lists, and deletes a file the way KomaEngine will;
- keep the old copy after a move until you have checked the site, and
  only then [prune it](#pruning-the-old-copy);
- if a provider refuses something, the check names the step that failed.
  Please report it.

Two choices are worth checking with your provider first:

- **Access settings (ACLs).** Every upload asks for a `private` access
  setting (the `x-amz-acl: private` header). A provider or bucket setting
  that refuses uploads carrying any ACL would refuse them all. That is a
  risk to check, not a known failure: an Amazon S3 bucket whose Object
  Ownership is **Bucket owner enforced** (ACLs disabled, which Amazon S3
  uses for new buckets unless you change it) may refuse them, and whether
  Amazon S3, Cloudflare R2, or Backblaze B2 accept a `private` ACL was not
  tried. Test connection and `koma:doctor` write their test file the same
  way, so such a refusal fails the check at its write step (`denied_write`,
  or `unexpected` with the step `write`) before any media is stored.
  1.4.0 has no setting that leaves the ACL out.
- **Checksums.** Recent versions of the AWS SDK add a checksum to every
  upload and check one on every download, which some S3-compatible servers
  have refused. KomaEngine sends and checks checksums only where Amazon S3
  requires them. That choice was not tried against Amazon S3, R2, B2, or
  MinIO either.

## Checking the bucket

Run:

```bash
php artisan koma:doctor --mode=operational
```

(under Docker, `docker compose --env-file <your env file> exec app gosu www-data php artisan koma:doctor --mode=operational`).

On a bucket site, the doctor's `media_driver` check:

1. writes a small file under `.koma/` in the prefix, reads it back, asks
   for it once **without** a key (a public bucket gives a warning), lists
   `.koma/`, and deletes the file;
2. checks the prefix's **marker**, `.koma/site.json`. The first successful
   check of an empty prefix writes it with a random ID that is also kept in
   the site's database. From then on, a prefix whose marker names another
   ID fails, so a restored or staging copy of the site that points at the
   live prefix cannot write over or delete the live site's media. A prefix
   that already holds other files but no marker is not claimed.

The doctor prints a line such as `Media storage: Bucket "example-manga-media"
at Amazon S3, region us-east-1, prefix "manga"` and, when the check fails,
what to fix. **System Health** shows the same line and fix, from a check at
most five minutes old.

The container healthcheck (`koma:doctor --mode=bootstrap`) only reads the
marker. Until the prefix has one, it reuses the last full check for up to
five minutes, so after fixing a failing bucket, run the operational doctor
above to check again at once.

| Code | Meaning and fix |
| --- | --- |
| `not_configured` | A `MEDIA_S3_` value is missing or unusable; the doctor names it (on a site whose storage Settings choose, the Storage panel's field). |
| `unsupported_driver` | `MEDIA_DISK_DRIVER` is not `local` or `s3`. |
| `unreachable` | No connection. Check `MEDIA_S3_ENDPOINT` and `MEDIA_S3_REGION`, and that the server can reach the provider (firewall, DNS). |
| `tls` | The endpoint's TLS certificate could not be verified. Check the endpoint is the provider's `https://` address. |
| `auth` | The provider rejected the key. Check the key ID, the secret, and the region. |
| `no_bucket` | No bucket with that name at that address. Check the name, region, and endpoint, and create the bucket first. |
| `denied_write`, `denied_read`, `denied_list`, `denied_delete` | The key lacks `s3:PutObject`, `s3:GetObject`, `s3:ListBucket`, or `s3:DeleteObject` (see [Before you start](#before-you-start)). A key that may not delete leaves its small `.koma/probe-…` file behind; delete it once the policy is fixed. A `denied_write` with a key that may write can also be a bucket that refuses ACLs (see [What was tested](#what-was-tested)). |
| `clock_skew` | The server's clock is wrong. Set it from a time server (NTP). |
| `marker_mismatch` | The prefix belongs to another copy of the site. Give this site its own `MEDIA_S3_PREFIX`. |
| `foreign_objects` | The prefix already holds files KomaEngine did not put there. Use an empty prefix. |
| `unexpected` | The provider answered a step in a way KomaEngine did not expect. The doctor names the step; check the provider's status. At the `write` step on a bucket that works with other tools, the provider may be refusing the upload's `private` ACL (see [What was tested](#what-was-tested)). |
| `address_refused` | The endpoint typed in Settings leads to a loopback, link-local (cloud metadata), unspecified, or reserved address, so nothing was sent (see [Addresses KomaEngine contacts](#addresses-komaengine-contacts)). |
| `settings_bucket_ignored` | Settings keep media in a bucket, but `MEDIA_S3_*` values in the environment took the choice and `MEDIA_DISK_DRIVER=local` selects the local disk (see [Who chooses](#who-chooses)). |
| `public_read` (warning) | Anyone can read the bucket's files without a key. Make the bucket private. |

Each bucket request waits up to 5 seconds to connect and 15 seconds to
finish, and is tried twice; the checks try once. A connection too slow to
upload a large page within 15 seconds makes that upload fail. When the
bucket does not answer, an image request answers **503** without asking
again, and the server log gets a line `Media storage did not answer, so a media file was
not sent.` with the file's key and the provider's error code, never the
endpoint, a key, or a secret.

## Costs and time

A bucket turns reads from the server's disk into requests and downloads
over the network. Before you switch, look up your provider's prices for
storage, requests, and downloads (egress): some charge for every gigabyte
downloaded and some do not, and a server in the provider's own region may
pay less.

### Serving images

Every image a reader loads comes from the bucket through your server (see
[How bucket media works](#how-bucket-media-works)):

- each image costs three bucket requests (two small ones for its size and
  date, then the download), and the whole image is downloaded from the
  bucket to your server, which then sends it on. A request that asks only
  for the headers (`HEAD`) costs the two small ones;
- each view of a chapter's reader page lists that chapter's folder once.

For example, a chapter of 40 pages of 500 KB that is read 1,000 times
downloads about 20 GB from the bucket and makes about 121,000 requests.
A [CDN](#a-cdn-in-front-of-media) saves most of that for media anyone may
see: it asks your site for an image only when it has no fresh copy (it
keeps each one up to an hour), not once per reader. Paid, members-only,
private, and age-gated media always comes from your server.

The checks add a little: under Docker the healthcheck reads the prefix's
marker every 10 seconds (about 8,640 small downloads a day), and
**System → Health** runs the full check (write, read, read without a key,
list, delete) when it is opened and its last check is more than five
minutes old. `koma:doctor --mode=operational` runs it every time.

### Backups, restores, and moves

- A full-site backup downloads every object once.
- A restore into a bucket uploads every object and downloads it once to
  check it.
- A move to a bucket uploads every file once and downloads it twice; a
  move back to local downloads every file once (see
  [Time and downloads](#time-and-downloads-egress)).

Each of these works through the files one at a time.

### What the project measured

These are the only timings the project has. They ran against the
versitygw test server on the same Docker host as KomaEngine, so there was
no network between them and no download charge. They show that KomaEngine
itself is not the slow part; they are **not** what to expect over the
internet.

| Run | Media | Time |
| --- | --- | --- |
| Full-site backup of a bucket site (SQLite) | 1,004 files, 1.05 GB | 22 seconds |
| Restore of that backup into a new, empty prefix (upload and read-back) | the same | 34 seconds |
| Restore of that backup with local media | the same | 23 seconds |
| Move from Settings, local disk to bucket | 20,033 files, 270 MB | about 50 seconds |
| Move from Settings, bucket to local disk | the same | about 30 seconds |

Over the internet, two things set the time:

- **Bandwidth.** Each pass over the media takes its size divided by the
  bandwidth between your server and the provider. At 100 Mbit/s (about
  12 MB/s), one pass over 1 GB takes about a minute and a half, so a move
  of 1 GB to a bucket (one upload, two downloads) takes at least four
  minutes.
- **Requests.** A move or restore makes a few requests per file, one after
  another, so with many small files the time each request takes adds up
  whatever the bandwidth. If each takes 50 ms, three requests for each of
  20,000 files take about 50 minutes.

**Plan a move** in Settings copies a few sample files between your server
and the provider and times them, so its estimate includes both; trust it
over these examples.

### On shared hosting

A move from Settings runs on the queue worker. Where the one cron job also
starts the worker (`KOMA_QUEUE_VIA_SCHEDULER=true`, the flat-file
default), a worker starts at most once a minute and stops when nothing is
queued, so a move can wait up to a minute to start or to go on after a
stop, and a host that stops long cron jobs can stop a batch (**Resume**
goes on from there). This way of running a move was **not exercised**
before 1.4.0: the move from Settings was tested with the Docker worker
only. If your host lets you run a long command over SSH,
`php artisan koma:media:migrate` runs the same move without the queue.

## Backups

A full-site backup (`koma:site-backup:create`) of a bucket site downloads
every object under the site's prefix into the backup's
`storage/public/media/` folder, the same `koma-site-backup-v1` layout a
local site uses, so it verifies and restores like any other backup. The
prefix's own `.koma/` folder is left out, and the backup records nothing
about the bucket: no endpoint, bucket name, prefix, key, or secret.

- **Size and time.** The backup's folder needs room for all of the
  site's media, about the size of the prefix. Every object is downloaded
  once for each backup, so a provider that charges for downloads (egress)
  bills for each one. Each object may take up to 5 minutes to copy;
  a slower one fails the backup.
- **Fails closed.** Nothing is published, and maintenance mode ends, when
  the bucket cannot be listed or an object cannot be read, when an object
  changes while it is copied, or when an object's name is not a plain
  relative path (segments of letters, digits, `.`, `_`, and `-`, separated
  by `/`). Rename or remove such an object and back up again.
- **Checked against the database.** Before it publishes, the backup checks
  that every page, its original if it has a watermark, and every cover, cover
  thumbnail, logo, site icon, and watermark logo the database names is among
  the copied objects. A missing one fails the backup, with a
  count and the first five names. This check runs only on bucket sites: a
  local site's backup is unchanged from 1.3 and copies whatever is in
  `storage/app/media` without comparing it with the database.
- **The bucket is only read.** A backup never writes to or deletes from the
  bucket. Provider-side protection (versioning or replication) is still
  worth having for the time between backups.
- **Not during a media move.** While `koma:media:migrate` has media changes
  paused, a backup refuses to start, because the site may switch storage
  in the middle of it. Finish or abort the move first.

A restore puts the media into the new site's `storage/app/media` by
default, whatever the source was, and removes the source's bucket binding,
and any bucket values and secret saved in its Settings, from the restored
database; the copy's `media_disk` setting says `local`. With `--media-target=bucket` and
`--media-credentials=<file>` it uploads the media into a new, empty prefix
instead, checks each object by reading it back, and gives that prefix and
the restored database a new marker of their own; the restored database's
`media_disk` says `s3` and holds none of the source's Settings bucket
values, so the copy fails its media check until its own bucket is set,
in its environment or in its Settings. The restore refuses a
prefix that already holds any file (so it cannot write into the source
site's prefix, wherever it runs) and this site's own bucket and prefix. See
[the restore guide](install/recovery.md#restoring-media-into-a-bucket).
Reading every upload back downloads the whole media set once more, so a
provider that charges for downloads bills for that too. To practise a
restore on a bucket site, follow
[running a recovery drill](OPERATIONS_RECOVERY_POLICY.md#running-a-recovery-drill).

A one-click update leaves bucket media alone: the copy it keeps to roll
back is of the database only, and the update never copies, moves, or
deletes objects. Back up first as on any site; the Updates page says that
the backup downloads the bucket media.

## Switching an existing site

A move copies every media file of a working site between
`storage/app/media` and a bucket prefix, in either direction, while readers
keep reading. It copies each file, reads the copy back and compares its
SHA-256, pauses media changes for a short last pass, checks every copy
again, and only then lets the site switch. The old copy stays until you
remove it. An administrator runs it from **Settings → Media & Storage**
([Moving from Settings](#moving-from-settings)), or from the server's
command line with `php artisan koma:media:migrate`; both run the same
steps and keep the same progress, so a move started in one can be
followed, resumed, or cancelled in the other.

Setting `MEDIA_DISK_DRIVER` on its own does not move anything: a site
switched without the command shows its pages and covers as unavailable
(nothing is deleted; switching back brings them back).

### Before you move

- **Back up the site** (`koma:site-backup:create`). Backups refuse to run
  during the move itself.
- **The target must be empty or already this site's.** A bucket prefix
  needs no files, or only this site's own (from an earlier move or an
  aborted one, marked by its `.koma/site.json`); a prefix with another
  site's marker or unknown files is refused. `storage/app/media` must be
  empty unless an earlier move left this site's files there.
- **Preview it:** **Plan a move** in Settings, or
  `php artisan koma:media:migrate --to=bucket --dry-run` (or `--to=local`),
  lists both sides, the number of files and bytes, how many files the
  database names (and how many of them are missing already), and about how
  much will be downloaded from the bucket. Neither moves anything.

### Time and downloads (egress)

The move streams one file at a time, so memory stays flat whatever the
file size; time is roughly the media's size divided by the bandwidth
between the server and the provider, plus a request or two per file.

- **Local to bucket** uploads every file once and downloads it twice: once
  right after the copy, to compare its hash, and once more in the final
  check. Count about twice the media's size in downloads.
- **Bucket to local** downloads every file once. The local copy is hashed
  again from the disk, not downloaded again.

At a provider that charges for downloads (Amazon S3, among others), that
is what the move costs; the plan and the dry run show the estimate. For
what the project measured, and what to expect over the internet, see
[Costs and time](#costs-and-time).

### Moving from Settings

On a site with media, **Settings → Media & Storage** shows a **Move media**
card in the Storage panel; while **Provider** reads **Disabled (local
storage)**, pick a provider to see it. The move runs on the queue worker, a
batch of about a minute at a time, so it needs a running worker: the Docker
`worker` service, the scheduler's worker on shared hosting
(`KOMA_QUEUE_VIA_SCHEDULER`), or the worker service from your install
guide. A site that runs queued work inside the web request
(`QUEUE_CONNECTION=sync`) cannot move from Settings; the card names the
command to run instead.

1. **Plan a move to the bucket** (or **to the local disk**) checks both
   sides as the dry run does, and shows the files, bytes, bucket downloads,
   and about how long the move takes, timed from a sample of up to five
   files that it copies to the target's `.koma/` folder and removes again.
   It also asks the queue worker to answer; when none does, the card says
   to start the queue worker first. Planning moves nothing.
2. **Start the move** marks the target as this site's and queues the
   first batch. The card follows each step (copy, pause changes, last
   changes, verify, switch), with the files copied so far and, from the
   last pass on, how long media changes have been paused. You can leave
   the page; the move goes on.
3. On a site whose storage Settings choose, the move switches by itself
   once every copy is verified, asks the queue workers to restart, and
   opens media changes again. On a site whose storage comes from the
   environment, the card stops at **verified, media changes paused** and
   names the variable to change, as the command does; change it, restart
   KomaEngine, and choose **Finish**.

If a batch stops (a provider error, a worker that was stopped or
restarted, a crash), the card shows the reason and **Resume**, which goes
on from where it stopped. When the card sees no progress for three minutes
it says the queue worker may have stopped. **Cancel the move**, any time
before the switch, opens media changes again and leaves media where it
was; while a batch is working, it stops after that batch.

Every admin page shows a banner while media changes are paused, and
**System → Health** shows the move's step, what is running it, and the
pause's age.

### Moving into a bucket

On a site whose media storage Settings choose (see
[Who chooses](#who-chooses)): save and test the bucket under
**Settings → Media & Storage**, then use the **Move media** card there, or
run `php artisan koma:media:migrate --to=bucket`. Once every copy is verified
it switches `media_disk` itself, asks the queue workers to restart, and
opens media changes again in the same run, with nothing to change in the
environment. `--to=local` moves back the same way.

On a site whose media storage comes from the server environment:

1. Add the `MEDIA_S3_*` values for the bucket (see [Settings](#settings))
   while `MEDIA_DISK_DRIVER` is still `local`, and restart KomaEngine so
   the command sees them. The site keeps using local storage.
2. Run `php artisan koma:media:migrate --to=bucket`. It checks the bucket
   as `koma:doctor` would, copies everything, pauses media changes, copies
   what changed meanwhile, checks every copy, and stops:

   ```text
   Every file is copied to Bucket "example-manga-media" at Amazon S3, region us-east-1, prefix "manga", and every copy is verified.
   Media changes stay paused until the switch is finished. Readers are not affected.
   ```

3. Set `MEDIA_DISK_DRIVER=s3` (Docker: `KOMA_MEDIA_DISK_DRIVER=s3` in your
   Docker env file), keep the `MEDIA_S3_*` values, and restart KomaEngine
   (Docker: `docker compose --env-file <your env file> up -d --wait`; if
   you cache the configuration, run `php artisan config:cache` again).
4. Run `php artisan koma:media:migrate --finish`. It checks that the site
   now uses the bucket, asks the queue workers to restart, and opens media
   changes again.

### Moving back to local storage

The same steps with `--to=local`: run the command, set
`MEDIA_DISK_DRIVER=local` (keep the `MEDIA_S3_*` values until you have
pruned the bucket), restart, and run `--finish`. Files are written as
`koma:media:protect` writes them: folders `0700`, files `0600`, each to a
temporary name first and then renamed, and never through a symbolic link.

### While media changes are paused

From the last pass until `--finish` (or `--abort`), every upload,
replacement, deletion, cover, logo, site icon, and watermark logo change is
refused:

- the admin says "Media changes are paused while media moves to new
  storage. Try again when the move has finished.", and keeps what was being
  uploaded on the page;
- the bulk upload API answers `503` with `Retry-After: 60`;
- an archive import that starts waits in the queue and starts after the
  move (on a synchronous queue it fails, and **Retry import** starts it
  later);
- full-site backups refuse to start.

Readers are never paused. The pause starts only when no archive import is
running; with one running the command stops before pausing and asks you to
run `--resume` when the import has finished. **Health** and `koma:doctor`
show how long media changes have been paused, so a pause is never
forgotten.

### Pruning the old copy

After the move, the old copy is still there, as a fallback.

- In Settings, **Remove the old copy…** first shows how many files and
  bytes would be removed, and that this cannot be undone; **Remove** then
  removes them on the queue worker, under the same rules as the command.

- `php artisan koma:media:migrate --prune-source` shows what would be
  removed (count, bytes, and the first names) and removes nothing.
- `php artisan koma:media:migrate --prune-source --confirm-prune` removes
  it: only files that the move copied and verified, each only after its
  copy on the new storage is read back and still matches. A file that does
  not match, or that was deleted from the new storage since, is kept and
  named. From a bucket, files are deleted in batches
  of 500. The bucket's `.koma/site.json` stays.

### If a move is interrupted

Progress is kept in the database (`media_migration` in the settings table)
and, file by file, in `storage/app/media-migration/<id>.jsonl`, so a move
that stops for any reason (a crash, a closed SSH session, a provider error)
continues where it left off:

- `php artisan koma:media:migrate --resume` copies only what is not
  already copied and unchanged. A copy that fails its check is copied
  again; nothing switches until every file passes.
- `php artisan koma:media:migrate --abort`, any time before the switch,
  opens media changes again and leaves the site on its current storage.
  What was copied stays in the target, and a later move to the same place
  reuses it. After the site has switched, `--abort` refuses: finish with
  `--finish`, or set `MEDIA_DISK_DRIVER` back and restart before aborting.

Only one move runs at a time. The state and the progress file hold file
names, sizes, and hashes, never a key, secret, or the provider's answers.

On a site that still has legacy manga files in `storage/app/public/media`,
`koma:media:protect` refuses to run with a bucket selected: run it on local
storage first, which moves them into protected storage.

## A CDN in front of media

A CDN (a content delivery network, such as Cloudflare, Bunny, Fastly, or
CloudFront) fetches images from your site and keeps copies near your
readers. It is optional. If you set one, KomaEngine links the media that
anyone may see on the CDN. It works the same with local storage and with
a bucket: the CDN asks KomaEngine, never the bucket, so the bucket stays
private and every access rule still runs on your server.

Set the CDN's address under **Settings → Media & Storage → CDN**, or with
`MEDIA_CDN_URL` in the server environment (`KOMA_MEDIA_CDN_URL` in the
Docker env file). The environment wins: while it sets an address, the
field is read-only. The address is `https://` and a host name, such as
`https://cdn.example.com`, with no path. An address KomaEngine cannot use
in the environment is shown in Settings, and no CDN is used until it is
fixed.

**Without a CDN nothing changes:** every image address and every response
header is exactly as before.

### Setting up the CDN

Create a pull zone (the CDN fetches from an origin) with these settings:

1. **Origin:** your site's own address. The CDN asks for the same path:
   `https://cdn.example.com/media/series/…` is fetched from
   `https://example.com/media/series/…`. If KomaEngine runs in a folder of
   its site, such as `https://example.com/manga`, the path keeps it.
2. **Only `/media/` and `/branding/`** (after that folder, if any). Do not
   let the CDN serve the rest of your site.
3. **Include the query string in the cache key.** Page and cover
   addresses end in `?v=…`, which changes when the image is replaced.
4. **Do not forward cookies** (or an `Authorization` header) to your site,
   so the CDN always asks as a visitor who is signed out.
5. **Respect your site's `Cache-Control` headers.** Do not force caching
   with the CDN's own lifetime ("cache everything"): KomaEngine marks what
   may be kept, and only that.

KomaEngine itself never contacts the CDN; your readers' browsers do.

### What is linked on the CDN

KomaEngine decides this for a visitor who is signed out and has confirmed
nothing, when it renders a page and again on each image request, never
from the address an image was asked for:

| Media | Linked on the CDN when | Sent with |
| --- | --- | --- |
| Logo and site icon | Always (each file name carries a hash of the image) | `Cache-Control: public, max-age=31536000, immutable` |
| Covers and thumbnails | The series is public, and it is not mature or the mature-content gate is off | `Cache-Control: public, max-age=3600` |
| Chapter pages | As covers, and the chapter is published and a signed-out visitor may load its pages: not paid (Premium Chapters), not members-only, not locked by any other plugin, and no plugin that guards access is failing | `Cache-Control: public, max-age=3600` |

Everything else, such as pages of paid or members-only chapters, private
series, mature series while the gate is on, unpublished or scheduled
chapters, and editors' previews, is always linked on your site and sent
with `Cache-Control: private, no-store`, exactly as without a CDN. With a
CDN set, the media addresses' 404s, 503s, and mature-content redirects are
also `private, no-store`, and the images a CDN may keep are sent without
cookies. If someone asks the CDN for a locked image, the CDN gets the same
404 a signed-out visitor gets, and keeps nothing. The admin always links
images on your site.

### What can stay cached

The CDN, and readers' browsers, may keep a page or cover for up to an hour
(`max-age=3600`). When a chapter becomes paid, members-only, or
unpublished, a series becomes private or mature, or the mature-content gate
is turned on, KomaEngine links that media on your site from then on, and
your site applies the new rules at once. A copy the CDN already holds,
though, stays at its old CDN address until it expires, up to an hour
later, and anyone who has that address can load it until then. To remove
such copies sooner, purge `/media/` (or the whole zone) in the CDN's own
dashboard; KomaEngine does not purge the CDN for you. A replaced page or a
new cover gets a new address, so readers see the new image at once.

A replaced logo or icon gets a new file name; the old file can stay cached
for a year.

### Checking the CDN

Ask the CDN for a cover of a public series (copy its address from a page's
source):

```bash
curl -sI 'https://cdn.example.com/media/series/<series>/cover?v=<version>'
```

It should answer with `Cache-Control: max-age=3600, public`, no
`Set-Cookie`, and, on a second request, your CDN's "hit" header. The same
request for a page of a paid chapter answers 404 with
`Cache-Control: no-store, private`.

A copy of the site restored from a backup keeps the CDN address. On
another host, such as a staging copy, clear it or give the copy a CDN of
its own: the CDN fetches from the original site.

## Privacy

On the local disk, KomaEngine makes no outside connection for media.

With a bucket selected, KomaEngine connects only to the configured
endpoint (Amazon S3's regional address when it is empty), with the
configured key. It makes no other cloud connection for media, and it
never contacts a KomaEngine server for storage: there is no KomaEngine
storage service, licence check, or telemetry behind any of this. Test
connection connects to the endpoint typed in the form, under the rules in
[Addresses KomaEngine contacts](#addresses-komaengine-contacts).
The bucket provider sees your media files, their names (which include the
series and chapter numbers), and your server's address.

With a CDN set, KomaEngine still makes no connection to it. Readers'
browsers load the images anyone may see from the CDN, which sees their
addresses and which images they load, and fetches those images from your
site.

## Limits

- Bucket storage was tested against the versitygw test server only; the
  provider presets were not tried (see [What was tested](#what-was-tested)).
- Only media goes in the bucket. The database, `.env`, sessions, cache,
  logs, installed plugins and themes, imports in progress, and full-site
  backups stay on the server.
- **Settings → Media & Storage** moves a site with media only through the
  queue worker; on a site with `QUEUE_CONNECTION=sync`, move it with
  `koma:media:migrate` from the server's command line. On shared hosting,
  where the cron job starts the worker, that way was not exercised before
  release (see [On shared hosting](#on-shared-hosting)).
- Moving media between local storage and a bucket pauses media changes
  for the last pass and the switch; on a site whose storage comes from the
  environment, that pause lasts until you have changed the environment
  and run `--finish`.
- Media is always served through KomaEngine; there are no direct or signed
  bucket links for readers. A CDN, if set, caches only what KomaEngine
  sends it, and KomaEngine does not purge its cache.
