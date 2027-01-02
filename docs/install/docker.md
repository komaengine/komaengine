# Docker installation

The Compose topology runs MariaDB 11, a one-shot migration container, the web
application, a dedicated archive/default queue worker, and the scheduler. The
database is not published to the host. Adminer is optional and loopback-only.

`VERSION` is the authoritative application version. Normal Compose builds are
explicitly identified as development builds (`unavailable` commit, `unknown`
dirty state, `development` build ID). A trusted artifact build must instead use
an exact exported Git commit and supply its full commit, `false` dirty state,
`<VERSION>+<first-12-commit>` build ID, and `KOMA_TRUSTED_BUILD=true`. The
Dockerfile rejects a missing commit, dirty trusted source, a version that does
not equal `VERSION`, or a mismatched build ID. The resulting OCI labels,
runtime environment, and `/var/www/html/KOMA-BUILD-METADATA.txt` carry the same
identity and Composer/npm lock hashes.

## Working with the stack

Use the same env file, here `../koma.docker.env`, for every Compose invocation,
and run application commands inside the relevant container. Do not run host
PHP, Composer development servers, queue workers, schedulers, or Vite servers
alongside the stack.

```bash
docker compose --env-file ../koma.docker.env up -d --build --wait
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan migrate:status
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan koma:doctor --mode=operational
```

Inspect PHP limits and extensions in `app`, because host PHP configuration is
not evidence for the Apache/PHP-FPM container. The production image omits
development dependencies; when PHP automation needs them, use or add an
ephemeral Docker test container rather than running host PHP.

## Configure stable secrets

Copy the example outside the application tree and restrict its permissions:

```bash
cp .env.docker.example ../koma.docker.env
chmod 600 ../koma.docker.env
printf 'base64:%s\n' "$(openssl rand -base64 32)"
```

Put that generated value in `KOMA_APP_KEY`, set a real `KOMA_APP_URL`, and set
unique `KOMA_DB_PASSWORD` and `KOMA_DB_ROOT_PASSWORD` values. KomaEngine
rejects blank/common placeholder database passwords and an invalid key. Keep
the key stable across every rebuild, restart, and recovery.

The container itself speaks plain HTTP, so HTTPS comes from a proxy in front of it, such
as Nginx or Caddy on the same machine. Name that proxy in `KOMA_TRUSTED_PROXIES`, or the
pages come without their styles and all visitors count as one:
[A proxy or CDN in front of your site](reverse-proxy.md).

Leave the `KOMA_RELEASE_*` values at their documented development defaults when
you build from a source checkout. Release tooling must build from an immutable Git export,
not a dirty working directory, and set all five values together. Merely changing
the env-file values does not turn a working-tree Compose rebuild into a trusted
artifact.

## Run the published image

Each release also publishes a signed image,
`ghcr.io/komaengine/komaengine:<version>`. To run it instead of building this
checkout, use the `docker-compose.yml` from the same release, set the image in
the Docker env file, and pull instead of building:

```dotenv
KOMA_APP_IMAGE=ghcr.io/komaengine/komaengine:1.5.0
```

```bash
docker compose --env-file ../koma.docker.env pull
docker compose --env-file ../koma.docker.env up -d --no-build --wait
```

Use an exact version, never `latest`. Adding the digest from the release notes
(`ghcr.io/komaengine/komaengine:1.5.0@sha256:…`) makes the reference
unchangeable, and [the supply-chain guide](../SUPPLY_CHAIN.md) shows how to
verify the image's signature first. The `KOMA_RELEASE_*` values only apply to
local builds and can stay at their defaults.

Do not use `--build` while `KOMA_APP_IMAGE` names a published image: Compose
would build this checkout and tag the result with the published name, so a
local build would look like the official release. Leave `KOMA_APP_IMAGE` unset
to build from source, as the other commands in this guide do.

## Start and install

```bash
docker compose --env-file ../koma.docker.env up -d --build --wait
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan koma:doctor --mode=bootstrap
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan koma:installer-token
```

Open the configured URL at `/install` over HTTPS and enter the server-generated
setup token. Do not place it in a URL or shared log. The database step is
already filled in for the Compose MariaDB service: driver MariaDB, host `db`,
port `3306`, and the database and user from the Docker env file. Enter only the
password, which is the `KOMA_DB_PASSWORD` value in that file. SQLite is not
offered under Docker Compose. The storage step keeps media on the
`koma-storage` volume unless you choose a bucket there
([Choosing a bucket when installing](../storage.md#choosing-a-bucket-when-installing));
when the Docker env file sets `KOMA_MEDIA_DISK_DRIVER=s3` and the other
`KOMA_MEDIA_S3_*` values, the step shows that bucket read-only instead.
After setup:

```bash
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan koma:doctor --mode=operational
```

`koma-storage` persists media, private retained imports, sessions, cache, and
logs. `koma-db` persists MariaDB. Recreating containers is safe only while both
volumes and the same application key are retained.

## Operations

```bash
docker compose --env-file ../koma.docker.env ps
docker compose --env-file ../koma.docker.env logs -f app worker scheduler
docker compose --env-file ../koma.docker.env --profile tools up -d adminer
```

The web healthcheck is bootstrap readiness, so a fresh container can expose the
installer. Operational readiness additionally requires `installed_at`. When
media is in a bucket, chosen by `KOMA_MEDIA_DISK_DRIVER=s3` or in the
installer or Settings ([docs/storage.md](../storage.md)), bootstrap
readiness includes the bucket:
the app container is reported unhealthy, and `up --wait` fails, while the
bucket cannot be reached or refuses KomaEngine's key. The healthcheck only
reads the bucket's small marker file. The
worker refuses to start unless `KOMA_QUEUE_WORKER_TIMEOUT` is lower than
`KOMA_DB_QUEUE_RETRY_AFTER`; the shipped values are 3,600 and 3,660 seconds.

Plugins and themes installed into the site (from **Plugins → Add new** or
**Upload**, or with `koma:extension:install`), rather than built into the
image, live in `storage/app/extensions/` on the `koma-storage` volume. The app,
worker, and scheduler all mount it, so an installed extension survives
`up -d --build` and image updates; the entrypoint creates the folders for
`www-data`. The scheduler starts a fresh `schedule:run` every minute and
workers restart when a plugin is enabled or disabled, so both pick up the
change without a restart of their own. A plugin copied by hand into a
container's `plugins/` folder is in that container only: it must be present
in every container (app, worker, and scheduler). A container without it
disables it for the whole site; one that guards access, such as Premium
Chapters, stays enabled, and that container closes every chapter instead.

Container uploads are configured for a 512 MB file and 520 MB POST body. Keep
`KOMA_SESSION_SECURE_COOKIE=true` behind HTTPS. Application logs go to container
stderr.

Every Compose service uses Docker's rotating `local` log driver instead of the
daemon default, which is often an unbounded `json-file`. Each container keeps
at most `KOMA_LOG_MAX_FILE` files (default 5) of `KOMA_LOG_MAX_SIZE` (default
`10m`); older output is discarded. A changed limit applies when Compose
recreates the container. Forward logs to your own collector if you need longer
history, and check the bound with `tests/Release/log-bounds-smoke.sh`.

Before and after debugging, verify that no host-side KomaEngine server, queue,
scheduler, or Vite process is competing with the Compose stack. A temporary
host process, if ever unavoidable, must be stopped as soon as the check ends.

## Safe update outline

1. Read the target release notes and [recovery contract](recovery.md).
2. Take and verify a consistent database, storage, secret, and release backup.
3. Build the exact target source without changing the running volumes, or set
   `KOMA_APP_IMAGE` to the target release's published image and run
   `docker compose ... pull`.
4. Run `docker compose ... up -d --build --wait` (with a published image,
   `--no-build` instead of `--build`); the one-shot migration, which also runs
   enabled plugins' migrations, must complete before the web, worker, or
   scheduler starts.
5. Run operational doctor and verify a reader image through its protected
   `/media/...` route. The migration container automatically moves and verifies
   media that early pre-release builds kept in `storage/app/public/media`
   before web startup.

### Can this site update itself?

No. A Docker install updates by pulling the new image or rebuilding it, as
above, never from inside the running container, so **Updates** has no
update button here. Once **Check now** or the daily update check has found a
newer verified release, it says so and shows the commands for both. `php artisan koma:update:status` prints the same.

Automated full-site backup creation/verification and guarded restore are
available for SQLite, MySQL, and MariaDB. MySQL/MariaDB restore requires a
separately provisioned empty target database and a mode-0600 client credentials
file; it never reuses the active database target. KomaEngine supplies these
commands; the backup schedule, the off-host copy, and a tested recovery are the
operator's, as described in [recovery](recovery.md).
