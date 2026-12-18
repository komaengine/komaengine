#!/usr/bin/env bash

# Full-site backup, damage, and restore of a site whose media is in a bucket,
# end to end in Docker and offline:
#
#   tests/Release/site-backup-s3-smoke.sh [--sqlite|--mariadb]
#
# (both databases, SQLite first, without an option). Builds the Docker image
# of KOMA_TEST_SOURCE_COMMIT (default HEAD) and runs every site from it on a
# private network with no way out, beside a throwaway S3 test server
# (KOMA_VERSITYGW_IMAGE) whose key is made for the run. For each database it
# installs a site with its media in the bucket, creates the release recovery
# fixture and a chapter of pages, backs the site up, and verifies the backup;
# then:
#
#   e. the published 1.3.1 image verifies the backup, and refuses a copy with
#      one media byte changed;
#   a. deletes the source's media objects and catalog rows, restores into a
#      new root and an empty prefix, and starts the copy: operational doctor
#      ready, the recovery fixture identical, every object's SHA-256 equal, a
#      new marker that only the copy's database names, and pages served;
#   b. restores the same backup into a new root with local media, and starts it;
#   c. backs up that local copy and restores it into another empty prefix;
#   d. kills a restore while it uploads media: nothing is published and the
#      prefix has no marker; a retry against that prefix is refused, and a
#      retry into a new prefix succeeds.
#
# It prints each step's time and the sizes. KOMA_S3_SMOKE_PAGES and
# KOMA_S3_SMOKE_PAGE_KIB size the chapter (default 40 pages of about 256 KiB);
# KOMA_S3_SMOKE_131_IMAGE overrides the 1.3.1 image. Everything it makes
# carries the label io.komaengine.release-check=<run> and is removed on any
# exit; the maintainer volumes are checked untouched.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
. "$ROOT/scripts/release/image-lock.env"

DATABASES=(sqlite mariadb)
case "${1:-}" in
    '') ;;
    --sqlite) DATABASES=(sqlite) ;;
    --mariadb) DATABASES=(mariadb) ;;
    *) printf 'Usage: %s [--sqlite|--mariadb]\n' "$0" >&2; exit 2 ;;
esac

SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo 'KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit.' >&2
    exit 2
fi
PAGES="${KOMA_S3_SMOKE_PAGES:-40}"
PAGE_KIB="${KOMA_S3_SMOKE_PAGE_KIB:-256}"
if [[ ! "$PAGES" =~ ^[1-9][0-9]{0,4}$ || ! "$PAGE_KIB" =~ ^[1-9][0-9]{0,4}$ ]]; then
    echo 'KOMA_S3_SMOKE_PAGES and KOMA_S3_SMOKE_PAGE_KIB must be whole numbers from 1 to 99999.' >&2
    exit 2
fi
# The published 1.3.1 release image, by the digest its release recorded.
VERIFIER_IMAGE="${KOMA_S3_SMOKE_131_IMAGE:-ghcr.io/komaengine/komaengine:1.3.1@sha256:25bd7eb0da3fd6e8f1d0cbcdf5defc05e4cfaa4cd4d32b4860a8c4769668e92e}"

RUN_ID="$(openssl rand -hex 6)"
PREFIX="koma-s3-smoke-$RUN_ID"
LABEL="io.komaengine.release-check=$RUN_ID"
NETWORK="$PREFIX"
APP_IMAGE="$PREFIX-app:local"
TEMP_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-site-backup-s3.XXXXXX")"
SUPPORT="$TEMP_ROOT/source/tests/Release/support"
BUCKET="koma-drill-$RUN_ID"
# Every prefix carries the run's id, so the backup can be searched for it.
PREFIX_ROOT="drill-$RUN_ID"
APP_KEY_VALUE="base64:$(openssl rand -base64 32 | tr -d '\n')"
# The test server's key; not AWS-shaped. Passed to containers by name only.
export MEDIA_S3_ACCESS_KEY_ID="koma-smoke-$(openssl rand -hex 8)"
export MEDIA_S3_SECRET_ACCESS_KEY="$(openssl rand -hex 20)"
export ROOT_ACCESS_KEY="$MEDIA_S3_ACCESS_KEY_ID" ROOT_SECRET_KEY="$MEDIA_S3_SECRET_ACCESS_KEY"
export MARIADB_PASSWORD="koma-source-$(openssl rand -hex 12)"
export MARIADB_ROOT_PASSWORD="koma-root-$(openssl rand -hex 12)"
TARGET_DB_PASSWORD="koma-target-$(openssl rand -hex 12)"
SQLITE_PASSWORD="unused-$(openssl rand -hex 8)"
STEP='initialization'
SUMMARY=()

maintainer_volume_identity() {
    local name
    for name in komaengine_koma-db komaengine_koma-storage; do
        if docker volume inspect "$name" >/dev/null 2>&1; then
            docker volume inspect --format '{{.Name}} {{.CreatedAt}}' "$name"
        else
            printf '%s absent\n' "$name"
        fi
    done | LC_ALL=C sort | shasum -a 256 | awk '{print $1}'
}

# Everything carrying the run's label, so an interrupted run leaves nothing.
remove_labelled() {
    local id
    for id in $(docker ps -aq --filter "label=$LABEL"); do
        docker rm -f -v "$id" >/dev/null 2>&1 || true
    done
    for id in $(docker network ls -q --filter "label=$LABEL"); do
        docker network rm "$id" >/dev/null 2>&1 || true
    done
    for id in $(docker volume ls -q --filter "label=$LABEL"); do
        docker volume rm -f "$id" >/dev/null 2>&1 || true
    done
}

cleanup() {
    remove_labelled
    docker image rm -f "$APP_IMAGE" >/dev/null 2>&1 || true
    rm -rf "$TEMP_ROOT"
}

on_exit() {
    local code=$?
    trap - EXIT INT TERM
    cleanup
    if [[ "$code" -ne 0 ]]; then
        printf 'Bucket site backup smoke failed during %s.\n' "$STEP" >&2
    fi
    exit "$code"
}
trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

say() { printf 's3-backup: %s\n' "$*"; }
now() { python3 -I -c 'import time; print(f"{time.time():.3f}")'; }
since() { python3 -I -c 'import sys, time; print(f"{time.time() - float(sys.argv[1]):.1f}")' "$1"; }
json_field() {
    python3 -I -c 'import json, sys
value = json.load(open(sys.argv[1]))
for key in sys.argv[2:]:
    value = value[key]
print("null" if value is None else value)' "$@"
}
# Both files hold the same, non-empty "objects" map.
same_objects() {
    python3 -I -c 'import json, sys
first, second = (json.load(open(name))["objects"] for name in sys.argv[1:3])
sys.exit(0 if first and first == second else 1)' "$1" "$2"
}
# The SHA-256 the objects map gives the key that matches a pattern.
object_sha() {
    python3 -I -c 'import json, re, sys
objects = json.load(open(sys.argv[1]))["objects"]
print(next(value for key, value in objects.items() if re.fullmatch(sys.argv[2], key)))' "$1" "$2"
}
sha_of() { printf '%s' "$1" | shasum -a 256 | awk '{print $1}'; }
fail() { echo "$*" >&2; exit 1; }

MAINTAINER_BEFORE="$(maintainer_volume_identity)"

STEP='building the Docker image of the exact commit'
mkdir -p "$TEMP_ROOT/source" "$TEMP_ROOT/out"
git -C "$ROOT" archive "$SOURCE_COMMIT" | tar -x -C "$TEMP_ROOT/source"
VERSION="$(tr -d '\r\n' < "$TEMP_ROOT/source/VERSION")"
started="$(now)"
docker build --quiet --label "$LABEL" --tag "$APP_IMAGE" \
    --build-arg "KOMA_RELEASE_VERSION=$VERSION" --build-arg "KOMA_RELEASE_COMMIT=$SOURCE_COMMIT" \
    --build-arg KOMA_RELEASE_DIRTY=false --build-arg "KOMA_RELEASE_BUILD_ID=$VERSION+${SOURCE_COMMIT:0:12}" \
    --build-arg KOMA_TRUSTED_BUILD=true "$TEMP_ROOT/source" >/dev/null
say "built the image of $VERSION at ${SOURCE_COMMIT:0:12} in $(since "$started") s"

STEP='pulling the 1.3.1 verifier image'
docker image inspect "$VERIFIER_IMAGE" >/dev/null 2>&1 || docker pull --quiet "$VERIFIER_IMAGE" >/dev/null
[[ "$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.version"}}' "$VERIFIER_IMAGE")" == 1.3.1 ]] \
    || fail "$VERIFIER_IMAGE is not a 1.3.1 image."

STEP='starting the S3 test server on a private network'
# --internal: no container in the run can reach anything outside it.
docker network create --internal --label "$LABEL" "$NETWORK" >/dev/null
docker volume create --label "$LABEL" "$PREFIX-s3-data" >/dev/null
docker run --detach --name "$PREFIX-s3" --network "$NETWORK" --network-alias s3 --label "$LABEL" \
    --volume "$PREFIX-s3-data:/data" --env ROOT_ACCESS_KEY --env ROOT_SECRET_KEY \
    "$KOMA_VERSITYGW_IMAGE" --port :7070 --quiet posix /data >/dev/null
docker run --rm --network "$NETWORK" --label "$LABEL" --entrypoint php "$APP_IMAGE" -r '
    for ($i = 0; $i < 120; $i++) {
        if (@fsockopen("s3", 7070, $code, $message, 1)) {
            exit(0);
        }
        usleep(250000);
    }
    exit(1);' || { docker logs --tail 5 "$PREFIX-s3" >&2 || true; fail 'The S3 test server did not start.'; }

# --- helpers for one database's sites ---------------------------------------

DB=''
WORK=''
SITE_ENV=()

# site_env DATABASE local|s3 [PREFIX]: the runtime environment of one site.
site_env() {
    local database="$1" media="$2" prefix="${3:-}"
    SITE_ENV=(--env 'APP_NAME=KomaEngine S3 smoke' --env APP_ENV=production --env APP_DEBUG=false
        --env "APP_KEY=$APP_KEY_VALUE" --env APP_URL=http://localhost --env LOG_CHANNEL=stderr --env LOG_LEVEL=warning
        --env CACHE_STORE=file --env SESSION_DRIVER=file --env QUEUE_CONNECTION=database --env FILESYSTEM_DISK=public
        --env INSTALLER_ENVIRONMENT_MODE=process --env INSTALLER_WRITE_ENV=false --env INSTALLER_WRITE_ROBOTS=false)
    if [[ "$DB" == sqlite ]]; then
        SITE_ENV+=(--env DB_CONNECTION=sqlite --env "DB_DATABASE=$database" --env "DB_PASSWORD=$SQLITE_PASSWORD")
    elif [[ "$database" == komaengine ]]; then
        SITE_ENV+=(--env DB_CONNECTION=mariadb --env DB_HOST=db --env DB_PORT=3306 --env DB_DATABASE=komaengine
            --env DB_USERNAME=koma --env "DB_PASSWORD=$MARIADB_PASSWORD")
    else
        SITE_ENV+=(--env DB_CONNECTION=mariadb --env DB_HOST=db --env DB_PORT=3306 --env "DB_DATABASE=$database"
            --env DB_USERNAME=koma_target --env "DB_PASSWORD=$TARGET_DB_PASSWORD")
    fi
    if [[ "$media" == s3 ]]; then
        SITE_ENV+=(--env MEDIA_DISK_DRIVER=s3 --env "MEDIA_S3_BUCKET=$BUCKET" --env MEDIA_S3_REGION=us-east-1
            --env MEDIA_S3_ENDPOINT=http://s3:7070 --env MEDIA_S3_ACCESS_KEY_ID --env MEDIA_S3_SECRET_ACCESS_KEY
            --env MEDIA_S3_PATH_STYLE=true --env "MEDIA_S3_PREFIX=$prefix" --env MEDIA_S3_ALLOW_HTTP=true)
    else
        SITE_ENV+=(--env MEDIA_DISK_DRIVER=local)
    fi
}

# start_site NAME ROLE: a container of the image with the work volume at /work
# and /work/NAME/storage as its storage, after site_env.
start_site() {
    local name="$1" role="$2" mode=--detach
    [[ "$role" == migrate ]] && mode=--rm
    docker run "$mode" --name "$PREFIX-$DB-$name-$role" --network "$NETWORK" --label "$LABEL" \
        --volume "$WORK:/work" \
        --mount "type=volume,src=$WORK,dst=/var/www/html/storage,volume-subpath=$name/storage" \
        --volume "$SUPPORT:/koma-support:ro" \
        "${SITE_ENV[@]}" "$APP_IMAGE" "$role" >/dev/null
    if [[ "$role" == web ]]; then
        for _ in $(seq 1 60); do
            docker exec "$PREFIX-$DB-$name-web" curl -fsS -o /dev/null http://127.0.0.1/up 2>/dev/null && return 0
            sleep 1
        done
        docker logs --tail 20 "$PREFIX-$DB-$name-web" >&2 || true
        fail "The $DB $name site did not answer."
    fi
}

# Keeps the site's log for the secret check, then removes it.
stop_site() {
    docker logs "$PREFIX-$DB-$1-web" > "$TEMP_ROOT/out/$DB-$1-web.log" 2>&1 || true
    docker rm -f -v "$PREFIX-$DB-$1-web" >/dev/null
}
# As the web server's user, in the app root.
run() { local name="$1"; shift; docker exec "$PREFIX-$DB-$name-web" gosu www-data env KOMA_APP_ROOT=/var/www/html "$@"; }
artisan() { local name="$1"; shift; run "$name" php artisan "$@"; }
media() { local name="$1"; shift; run "$name" php /koma-support/bucket-media.php "$@"; }
# A file in /work written by the web server's user, mode 0600, from stdin.
write_private() { docker exec -i --user www-data "$PREFIX-$DB-source-web" sh -c "umask 077 && cat > /work/$1"; }

bucket_credentials() {
    printf '%s\n' "# Restore target for the $DB drill" "MEDIA_S3_BUCKET=$BUCKET" 'MEDIA_S3_REGION=us-east-1' \
        'MEDIA_S3_ENDPOINT=http://s3:7070' "MEDIA_S3_ACCESS_KEY_ID=$MEDIA_S3_ACCESS_KEY_ID" \
        "MEDIA_S3_SECRET_ACCESS_KEY=$MEDIA_S3_SECRET_ACCESS_KEY" 'MEDIA_S3_PATH_STYLE=true' \
        "MEDIA_S3_PREFIX=$2" 'MEDIA_S3_ALLOW_HTTP=true' | write_private "creds/$1.env"
}

# Restore options for a target database (MariaDB only).
database_target() {
    [[ "$DB" == sqlite ]] || printf -- '--database-credentials=/work/creds/target.cnf\n--database-target=%s\n' "$1"
}

# No key or secret of the test server in a file or a captured output.
assert_no_secret() {
    if grep -R -q -F -e "$MEDIA_S3_SECRET_ACCESS_KEY" -e "$MEDIA_S3_ACCESS_KEY_ID" "$@" 2>/dev/null; then
        fail "The bucket key or secret appears in $*."
    fi
}

# HTTP through the site's own Apache: "status sha256" of a GET.
http_get() {
    docker exec "$PREFIX-$DB-$1-web" sh -c \
        'code="$(curl -sS -o /tmp/koma-body -w "%{http_code}" "http://127.0.0.1$1")" && printf "%s %s\n" "$code" "$(sha256sum /tmp/koma-body | cut -d " " -f 1)"' \
        sh "$2"
}

# The site serves the reader, a page, and the cover with the fixture's bytes.
assert_serves_pages() {
    local name="$1" objects="$2" seed="$TEMP_ROOT/out/$DB-seed.json" result
    result="$(docker exec "$PREFIX-$DB-$name-web" curl -sS -o /dev/null -w '%{http_code}' http://127.0.0.1/series/bucket-drill/chapter/1)"
    [[ "$result" == 200 ]] || fail "The $DB $name reader page answered $result."
    result="$(http_get "$name" "$(json_field "$seed" page_url)")"
    [[ "$result" == "200 $(json_field "$objects" objects "$(json_field "$seed" page_key)")" ]] \
        || fail "The $DB $name site served a page as [$result]."
    result="$(http_get "$name" /media/series/bucket-drill/cover)"
    [[ "$result" == "200 $(object_sha "$objects" 'covers/[^/]+/cover\.webp')" ]] \
        || fail "The $DB $name site served the cover as [$result]."
}

# The copy NAME: doctor ready, the recovery fixture and every object as the
# source had them, and pages served. Its objects go to $TEMP_ROOT/out.
assert_copy() {
    local name="$1" out="$TEMP_ROOT/out/$DB-$1"
    artisan "$name" koma:doctor --mode=operational --json > "$out-doctor.json" \
        || { cat "$out-doctor.json" >&2; fail "The $DB $name copy's operational doctor failed."; }
    run "$name" php /koma-support/verify-recovery-fixture.php > "$out-state.json"
    cmp -s "$TEMP_ROOT/out/$DB-source-state.json" "$out-state.json" \
        || fail "The $DB $name copy's recovery fixture differs from the source's."
    media "$name" objects > "$out-objects.json"
    same_objects "$TEMP_ROOT/out/$DB-source-objects.json" "$out-objects.json" \
        || fail "The $DB $name copy's media differ from the source's."
    assert_serves_pages "$name" "$out-objects.json"
}

# --- one database ------------------------------------------------------------

drill() {
    DB="$1"
    WORK="$PREFIX-$DB-work"
    local out="$TEMP_ROOT/out/$DB" source_prefix="$PREFIX_ROOT/$DB/source" started seconds result

    STEP="preparing the $DB work volume"
    docker volume create --label "$LABEL" "$WORK" >/dev/null
    docker run --rm --label "$LABEL" --network none --user root --volume "$WORK:/work" --entrypoint sh "$APP_IMAGE" -c '
        set -e
        chown www-data:www-data /work && chmod 0700 /work
        install -d -o www-data -g www-data -m 0700 /work/source /work/source/storage /work/creds
        install -o www-data -g www-data -m 0600 /dev/null /work/source/database.sqlite
        head -c 48 /dev/urandom > /work/operator-secrets.age
        chown www-data:www-data /work/operator-secrets.age && chmod 0600 /work/operator-secrets.age'

    local source_db=/work/source/database.sqlite restored_db=/work/restored/database/database.sqlite
    local local_db=/work/local/database/database.sqlite from_local_db=/work/from-local/database/database.sqlite
    if [[ "$DB" == mariadb ]]; then
        source_db=komaengine restored_db=koma_restored local_db=koma_local from_local_db=koma_from_local
        STEP='starting MariaDB'
        docker volume create --label "$LABEL" "$PREFIX-db-data" >/dev/null
        docker run --detach --name "$PREFIX-db" --network "$NETWORK" --network-alias db --label "$LABEL" \
            --volume "$PREFIX-db-data:/var/lib/mysql" --env MARIADB_DATABASE=komaengine --env MARIADB_USER=koma \
            --env MARIADB_PASSWORD --env MARIADB_ROOT_PASSWORD "$KOMA_MARIADB_IMAGE" >/dev/null
        for attempt in $(seq 1 60); do
            docker exec "$PREFIX-db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
            [[ "$attempt" -lt 60 ]] || fail 'MariaDB did not become ready.'
            sleep 2
        done
        # Empty target databases for the restores, and an account limited to them.
        {
            printf "CREATE USER 'koma_target'@'%%' IDENTIFIED BY '%s';\n" "$TARGET_DB_PASSWORD"
            for target in koma_restored koma_local koma_from_local koma_interrupted koma_retried; do
                printf 'CREATE DATABASE %s; GRANT ALL PRIVILEGES ON %s.* TO '"'koma_target'@'%%'"';\n' "$target" "$target"
            done
        } | docker exec -i "$PREFIX-db" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'
    fi

    STEP="installing the $DB source site with its media in the bucket"
    site_env "$source_db" s3 "$source_prefix"
    start_site source migrate
    start_site source web
    media source bucket >/dev/null
    run source php /koma-support/install-database.php >/dev/null
    # The first full check claims the empty prefix with a marker.
    artisan source koma:doctor --mode=operational --json > "$out-source-doctor.json" \
        || { cat "$out-source-doctor.json" >&2; fail 'The source site is not ready.'; }
    run source php /koma-support/create-recovery-fixture.php
    media source seed "$PAGES" "$PAGE_KIB" > "$out-seed.json"
    run source php /koma-support/verify-recovery-fixture.php > "$out-source-state.json"
    media source objects > "$out-source-objects.json"
    local source_binding objects bytes
    source_binding="$(json_field "$out-source-objects.json" binding)"
    objects="$(json_field "$out-source-objects.json" count)"
    bytes="$(json_field "$out-source-objects.json" bytes)"
    [[ "$source_binding" =~ ^[a-f0-9]{32}$ && "$(json_field "$out-source-objects.json" marker)" == "$source_binding" ]] \
        || fail 'The source prefix was not claimed with a marker.'
    assert_serves_pages source "$out-source-objects.json"
    # Apache sends PHP responses chunked; the record notes what it sent.
    local headers
    headers="$(docker exec "$PREFIX-$DB-source-web" curl -sS -o /dev/null -D - \
        "http://127.0.0.1$(json_field "$out-seed.json" page_url)" | tr -d '\r' \
        | grep -i -E '^(content-type|content-length|transfer-encoding|cache-control):' | tr '\n' ' ' || true)"
    say "[$DB] source site on prefix $source_prefix: $objects media objects, $bytes bytes; a page through Apache: $headers"

    STEP="backing up the $DB bucket site"
    started="$(now)"
    artisan source koma:site-backup:create /work/backup --secrets-bundle=/work/operator-secrets.age > "$out-backup.txt"
    local backup_seconds verify_seconds backup_size
    backup_seconds="$(since "$started")"
    started="$(now)"
    artisan source koma:site-backup:verify /work/backup > "$out-verify.txt"
    verify_seconds="$(since "$started")"
    media source tree /work/backup/storage/public/media > "$out-backup-media.json"
    same_objects "$out-source-objects.json" "$out-backup-media.json" \
        || fail 'The backup does not hold exactly the bucket media.'
    backup_size="$(docker exec "$PREFIX-$DB-source-web" du -sk /work/backup | cut -f 1)"
    # The key and secret reach the search by variable name only.
    docker run --rm --label "$LABEL" --network none --volume "$WORK:/work:ro" \
        --env MEDIA_S3_ACCESS_KEY_ID --env MEDIA_S3_SECRET_ACCESS_KEY --entrypoint sh "$APP_IMAGE" -c \
        'grep -R -l -F -e "$1" -e "$2" -e s3:7070 -e "$MEDIA_S3_ACCESS_KEY_ID" -e "$MEDIA_S3_SECRET_ACCESS_KEY" /work/backup || true' \
        sh "$BUCKET" "$PREFIX_ROOT" > "$out-backup-names.txt"
    [[ ! -s "$out-backup-names.txt" ]] || fail "The backup names the bucket, prefix, endpoint, key, or secret: $(cat "$out-backup-names.txt")"
    say "[$DB] backup: ${backup_seconds} s, verify ${verify_seconds} s, ${backup_size} KiB; holds exactly the $objects objects; names no bucket, prefix, endpoint, key, or secret"

    STEP="verifying the $DB bucket-site backup with the 1.3.1 image"
    started="$(now)"
    docker run --rm --label "$LABEL" --network none --user 33:33 --volume "$WORK:/work:ro" --entrypoint php \
        "$VERIFIER_IMAGE" artisan koma:site-backup:verify /work/backup > "$out-verify-131.txt" 2>&1 \
        || { cat "$out-verify-131.txt" >&2; fail 'The 1.3.1 verifier refused the bucket-site backup.'; }
    grep -q 'Site backup verified.' "$out-verify-131.txt"
    seconds="$(since "$started")"
    docker run --rm --label "$LABEL" --network none --user 33:33 --volume "$WORK:/work" --entrypoint sh "$APP_IMAGE" -c '
        set -e
        # Hard links keep a large copy cheap; the changed page gets its own file.
        cp -al /work/backup /work/tampered
        page="$(find /work/tampered/storage/public/media/pages -type f -name "001.webp" | head -n 1)"
        cp "$page" "$page.new"
        printf X | dd of="$page.new" bs=1 seek=100 conv=notrunc 2>/dev/null
        mv "$page.new" "$page"'
    if docker run --rm --label "$LABEL" --network none --user 33:33 --volume "$WORK:/work:ro" --entrypoint php \
        "$VERIFIER_IMAGE" artisan koma:site-backup:verify /work/tampered > "$out-verify-131-tampered.txt" 2>&1; then
        fail 'The 1.3.1 verifier accepted a backup with a changed media byte.'
    fi
    grep -q 'SHA-256' "$out-verify-131-tampered.txt" || { cat "$out-verify-131-tampered.txt" >&2; fail 'The 1.3.1 verifier failed for another reason.'; }
    docker exec "$PREFIX-$DB-source-web" rm -rf /work/tampered
    say "[$DB] the published 1.3.1 image ($VERIFIER_IMAGE) verifies the backup (${seconds} s) and refuses a copy with one page byte changed"

    STEP="damaging the $DB source site"
    media source damage > "$out-damage.json"
    [[ "$(json_field "$out-damage.json" left)" == 0 && "$(json_field "$out-damage.json" series)" == 0 ]] \
        || fail 'The source site was not damaged.'
    say "[$DB] deleted the source's $(json_field "$out-damage.json" deleted_objects) media objects and its catalog rows"

    STEP="refusing the $DB source site's own prefix as a restore target"
    if [[ "$DB" == mariadb ]]; then
        printf '%s\n' '[client]' 'host=db' 'port=3306' 'user=koma_target' "password=$TARGET_DB_PASSWORD" | write_private creds/target.cnf
    fi
    bucket_credentials own "$source_prefix"
    # shellcheck disable=SC2046
    if artisan source koma:site-backup:restore /work/backup --target-root=/work/refused --media-target=bucket \
        --media-credentials=/work/creds/own.env $(database_target koma_restored) > "$out-own.txt" 2>&1; then
        fail 'A restore into the source site'"'"'s own prefix was not refused.'
    fi
    grep -q "own media bucket and prefix" "$out-own.txt" || { cat "$out-own.txt" >&2; fail 'The own-prefix refusal changed.'; }

    STEP="restoring the $DB backup into a new root and an empty prefix"
    local restored_prefix="$PREFIX_ROOT/$DB/restored"
    bucket_credentials restored "$restored_prefix"
    # shellcheck disable=SC2046
    artisan source koma:site-backup:restore /work/backup --target-root=/work/restored --media-target=bucket \
        --media-credentials=/work/creds/restored.env $(database_target koma_restored) > "$out-plan.txt"
    grep -q -F "Media target: Bucket \"$BUCKET\" at http://s3:7070, region us-east-1, prefix \"$restored_prefix\", empty" "$out-plan.txt" \
        || { cat "$out-plan.txt" >&2; fail 'The restore plan does not name the empty bucket target.'; }
    started="$(now)"
    # shellcheck disable=SC2046
    artisan source koma:site-backup:restore /work/backup --target-root=/work/restored --media-target=bucket \
        --media-credentials=/work/creds/restored.env $(database_target koma_restored) --force > "$out-restore-bucket.txt"
    local restore_bucket_seconds
    restore_bucket_seconds="$(since "$started")"
    assert_no_secret "$out-plan.txt" "$out-restore-bucket.txt" "$out-own.txt"
    site_env "$restored_db" s3 "$restored_prefix"
    start_site restored web
    assert_copy restored
    local copy_binding
    copy_binding="$(json_field "$out-restored-objects.json" binding)"
    [[ "$copy_binding" =~ ^[a-f0-9]{32}$ && "$copy_binding" != "$source_binding" \
        && "$(json_field "$out-restored-objects.json" marker)" == "$copy_binding" ]] \
        || fail 'The restored prefix does not carry a new marker that only the copy names.'
    media source objects > "$out-source-after.json"
    [[ "$(json_field "$out-source-after.json" count)" == 0 && "$(json_field "$out-source-after.json" marker)" == "$source_binding" ]] \
        || fail 'The restore changed the source prefix.'
    stop_site restored
    say "[$DB] (a) restored into a new root and prefix $restored_prefix in ${restore_bucket_seconds} s: doctor ready, fixture and all $objects objects equal, a new marker, pages served"

    STEP="restoring the $DB bucket-site backup into a new root with local media"
    started="$(now)"
    # shellcheck disable=SC2046
    artisan source koma:site-backup:restore /work/backup --target-root=/work/local $(database_target koma_local) --force > "$out-restore-local.txt"
    local restore_local_seconds
    restore_local_seconds="$(since "$started")"
    site_env "$local_db" local
    start_site local web
    assert_copy local
    [[ "$(json_field "$out-local-objects.json" binding)" == null && "$(json_field "$out-local-objects.json" marker)" == null ]] \
        || fail 'The local copy still names a bucket binding.'
    result="$(http_get local /media/series/recovery-fixture/chapters/1/pages/1)"
    [[ "$result" == "200 $(sha_of reader-media)" ]] || fail "The local copy served the recovery page as [$result]."
    say "[$DB] (b) restored the bucket site's backup with local media in ${restore_local_seconds} s: doctor ready, fixture and all $objects files equal, no binding"

    STEP="backing up the $DB local copy and restoring it into an empty prefix"
    started="$(now)"
    artisan local koma:site-backup:create /work/backup-local --secrets-bundle=/work/operator-secrets.age > "$out-backup-local.txt"
    artisan local koma:site-backup:verify /work/backup-local >> "$out-backup-local.txt"
    local backup_local_seconds
    backup_local_seconds="$(since "$started")"
    local from_local_prefix="$PREFIX_ROOT/$DB/from-local"
    bucket_credentials from-local "$from_local_prefix"
    started="$(now)"
    # shellcheck disable=SC2046
    artisan local koma:site-backup:restore /work/backup-local --target-root=/work/from-local --media-target=bucket \
        --media-credentials=/work/creds/from-local.env $(database_target koma_from_local) --force > "$out-restore-from-local.txt"
    local from_local_seconds
    from_local_seconds="$(since "$started")"
    assert_no_secret "$out-restore-from-local.txt"
    stop_site local
    site_env "$from_local_db" s3 "$from_local_prefix"
    start_site from-local web
    assert_copy from-local
    [[ "$(json_field "$out-from-local-objects.json" marker)" == "$(json_field "$out-from-local-objects.json" binding)" ]] \
        || fail 'The prefix restored from the local backup has no matching marker.'
    stop_site from-local
    say "[$DB] (c) backed up the local copy (${backup_local_seconds} s with verify) and restored it into prefix $from_local_prefix in ${from_local_seconds} s: doctor ready, fixture and objects equal"

    STEP="interrupting a $DB restore during the media upload"
    local interrupted_prefix="$PREFIX_ROOT/$DB/interrupted" retried_prefix="$PREFIX_ROOT/$DB/retried"
    bucket_credentials interrupted "$interrupted_prefix"
    # The restore runs in the background; when its first object appears, it
    # is killed outright, as an operator's kill -9 or the OOM killer would.
    docker exec "$PREFIX-$DB-source-web" gosu www-data env KOMA_APP_ROOT=/var/www/html \
        "TARGET_PREFIX=$interrupted_prefix" "DATABASE_TARGET=$(database_target koma_interrupted | tr '\n' ' ')" sh -c '
        php artisan koma:site-backup:restore /work/backup --target-root=/work/interrupted --media-target=bucket \
            --media-credentials=/work/creds/interrupted.env $DATABASE_TARGET --force > /work/interrupted.log 2>&1 &
        restore=$!
        if MEDIA_S3_PREFIX="$TARGET_PREFIX" php /koma-support/bucket-media.php wait-for-object 300; then
            kill -KILL "$restore" 2>/dev/null || true
        fi
        code=0
        wait "$restore" 2>/dev/null || code=$?
        echo "$code"' > "$out-interrupted-exit.txt"
    [[ "$(cat "$out-interrupted-exit.txt")" == 137 ]] \
        || fail "The restore was not killed during the upload (exit $(cat "$out-interrupted-exit.txt")); raise KOMA_S3_SMOKE_PAGES."
    docker exec "$PREFIX-$DB-source-web" gosu www-data env KOMA_APP_ROOT=/var/www/html "MEDIA_S3_PREFIX=$interrupted_prefix" \
        php /koma-support/bucket-media.php objects > "$out-interrupted-objects.json"
    local partial
    partial="$(json_field "$out-interrupted-objects.json" count)"
    [[ "$partial" -ge 1 && "$(json_field "$out-interrupted-objects.json" marker)" == null ]] \
        || fail 'The interrupted prefix should hold some objects and no marker.'
    docker exec "$PREFIX-$DB-source-web" sh -c 'test ! -e /work/interrupted && ls -d /work/.interrupted.restore-staging-* >/dev/null' \
        || fail 'The killed restore published a target or left no staging folder.'
    if [[ "$DB" == mariadb ]]; then
        result="$(docker exec "$PREFIX-db" sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" --batch --skip-column-names --execute="SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '"'koma_interrupted'"'"')"
        [[ "$result" == 0 ]] || fail 'The killed restore wrote to its target database before the media upload ended.'
    fi
    # shellcheck disable=SC2046
    if artisan source koma:site-backup:restore /work/backup --target-root=/work/interrupted-again --media-target=bucket \
        --media-credentials=/work/creds/interrupted.env $(database_target koma_interrupted) --force > "$out-retry-refused.txt" 2>&1; then
        fail 'A retry against the partly written prefix was not refused.'
    fi
    grep -q 'already holds files' "$out-retry-refused.txt" || { cat "$out-retry-refused.txt" >&2; fail 'The partly written prefix was refused for another reason.'; }
    bucket_credentials retried "$retried_prefix"
    started="$(now)"
    # shellcheck disable=SC2046
    artisan source koma:site-backup:restore /work/backup --target-root=/work/retried --media-target=bucket \
        --media-credentials=/work/creds/retried.env $(database_target koma_retried) --force > "$out-retried.txt"
    seconds="$(since "$started")"
    docker exec "$PREFIX-$DB-source-web" gosu www-data env KOMA_APP_ROOT=/var/www/html "MEDIA_S3_PREFIX=$retried_prefix" \
        php /koma-support/bucket-media.php objects > "$out-retried-objects.json"
    same_objects "$out-source-objects.json" "$out-retried-objects.json" && [[ "$(json_field "$out-retried-objects.json" marker)" != null ]] \
        || fail 'The retry into a new prefix did not restore every object with a marker.'
    say "[$DB] (d) killed a restore after $partial of $objects objects: nothing published, no marker; the retry against that prefix was refused; a retry into a new prefix took ${seconds} s"

    STEP="removing the $DB drill and checking its logs for the bucket key"
    stop_site source
    if [[ "$DB" == mariadb ]]; then
        docker rm -f -v "$PREFIX-db" >/dev/null
        docker volume rm "$PREFIX-db-data" >/dev/null
    fi
    docker volume rm "$WORK" >/dev/null
    assert_no_secret "$TEMP_ROOT/out"

    SUMMARY+=("$DB: $objects objects, $bytes bytes, backup ${backup_size} KiB; backup ${backup_seconds} s, verify ${verify_seconds} s, restore to bucket ${restore_bucket_seconds} s, restore to local ${restore_local_seconds} s, local backup ${backup_local_seconds} s, local to bucket ${from_local_seconds} s")
}

for database in "${DATABASES[@]}"; do
    drill "$database"
done

STEP='removing the run'
remove_labelled
docker image rm -f "$APP_IMAGE" >/dev/null
[[ -z "$(docker ps -aq --filter "label=$LABEL")$(docker network ls -q --filter "label=$LABEL")$(docker volume ls -q --filter "label=$LABEL")$(docker images -q --filter "label=$LABEL")" ]] \
    || fail 'Labelled containers, networks, volumes, or images remain.'
[[ "$(maintainer_volume_identity)" == "$MAINTAINER_BEFORE" ]] || fail 'The maintainer volumes changed during the smoke.'

printf 's3-backup: %s\n' "${SUMMARY[@]}"
printf 'Bucket site backup smoke passed on %s: backup, 1.3.1 verify, destructive restore into a new prefix, bucket to local, local to bucket, and an interrupted restore.\n' "${DATABASES[*]}"
