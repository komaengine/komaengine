#!/usr/bin/env bash

# Moves a working Docker site's media from local storage into a bucket and
# back with koma:media:migrate, end to end and offline:
#
#   tests/Release/media-migration-smoke.sh
#
# Builds the Docker image of KOMA_TEST_SOURCE_COMMIT (default HEAD) and runs
# the site from it (SQLite, a web container and a queue worker) on a private
# network with no way out, beside a throwaway S3 test server
# (KOMA_VERSITYGW_IMAGE) whose key is made for the run. It installs the site
# on local storage with the bucket's MEDIA_S3_* values set, stores real
# images through KomaEngine's own upload services (a cover, a chapter of
# pages, a logo) and plugin files of random bytes, and while a reader polls
# the reader page, a page, the cover, and the logo:
#
#   1. a dry run reports every file and writes nothing;
#   2. a move to the bucket is killed during its copy, and --resume finishes
#      the copy and verify, holding media changes paused;
#   3. the environment switches to the bucket (web and worker recreated, as
#      docker compose up -d does), --finish restarts the worker and opens
#      media changes; every SHA-256 in the bucket equals the original;
#   4. the local copy is pruned;
#   5. the same back to local storage, and the bucket copy is pruned (only
#      the prefix's marker stays).
#
# The reader gets 200 for every request outside the two switches. It prints
# each step's time, and the copy's peak memory. KOMA_MIGRATION_SMOKE_PAGES
# (default 12 real pages), KOMA_MIGRATION_SMOKE_SMALL (240 files of 8 KiB),
# KOMA_MIGRATION_SMOKE_LARGE and KOMA_MIGRATION_SMOKE_LARGE_MIB (3 files of
# 12 MiB) size the media. Everything it makes carries the label
# io.komaengine.release-check=<run> and is removed on any exit; the
# maintainer volumes are checked untouched.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
. "$ROOT/scripts/release/image-lock.env"

[[ $# -eq 0 ]] || { printf 'Usage: %s\n' "$0" >&2; exit 2; }

SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo 'KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit.' >&2
    exit 2
fi
PAGES="${KOMA_MIGRATION_SMOKE_PAGES:-12}"
SMALL="${KOMA_MIGRATION_SMOKE_SMALL:-240}"
LARGE="${KOMA_MIGRATION_SMOKE_LARGE:-3}"
LARGE_MIB="${KOMA_MIGRATION_SMOKE_LARGE_MIB:-12}"
for value in "$PAGES" "$LARGE_MIB"; do
    [[ "$value" =~ ^[1-9][0-9]{0,3}$ ]] || { echo 'KOMA_MIGRATION_SMOKE_PAGES and _LARGE_MIB must be whole numbers from 1 to 9999.' >&2; exit 2; }
done
for value in "$SMALL" "$LARGE"; do
    [[ "$value" =~ ^[0-9]{1,4}$ ]] || { echo 'KOMA_MIGRATION_SMOKE_SMALL and _LARGE must be whole numbers from 0 to 9999.' >&2; exit 2; }
done

RUN_ID="$(openssl rand -hex 6)"
PREFIX="koma-migrate-smoke-$RUN_ID"
LABEL="io.komaengine.release-check=$RUN_ID"
NETWORK="$PREFIX"
APP_IMAGE="$PREFIX-app:local"
WORK="$PREFIX-work"
POLLER="$PREFIX-reader"
TEMP_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-media-migration.XXXXXX")"
OUT="$TEMP_ROOT/out"
SUPPORT="$TEMP_ROOT/source/tests/Release/support"
BUCKET="koma-migrate-$RUN_ID"
MEDIA_PREFIX="site-$RUN_ID"
APP_KEY_VALUE="base64:$(openssl rand -base64 32 | tr -d '\n')"
# The test server's key; not AWS-shaped. Passed to containers by name only.
export MEDIA_S3_ACCESS_KEY_ID="koma-smoke-$(openssl rand -hex 8)"
export MEDIA_S3_SECRET_ACCESS_KEY="$(openssl rand -hex 20)"
export ROOT_ACCESS_KEY="$MEDIA_S3_ACCESS_KEY_ID" ROOT_SECRET_KEY="$MEDIA_S3_SECRET_ACCESS_KEY"
SQLITE_PASSWORD="unused-$(openssl rand -hex 8)"
STEP='initialization'
WINDOWS=()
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
        printf 'Media migration smoke failed during %s.\n' "$STEP" >&2
    fi
    exit "$code"
}
trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

say() { printf 'media-migration: %s\n' "$*"; }
now() { python3 -I -c 'import time; print(f"{time.time():.3f}")'; }
since() { python3 -I -c 'import sys, time; print(f"{time.time() - float(sys.argv[1]):.1f}")' "$1"; }
json_field() {
    python3 -I -c 'import json, sys
value = json.load(open(sys.argv[1]))
for key in sys.argv[2:]:
    value = value[key]
print("null" if value is None else str(value).lower() if isinstance(value, bool) else value)' "$@"
}
# Both files hold the same, non-empty "objects" map.
same_objects() {
    python3 -I -c 'import json, sys
first, second = (json.load(open(name))["objects"] for name in sys.argv[1:3])
sys.exit(0 if first and first == second else 1)' "$1" "$2"
}
fail() { echo "$*" >&2; exit 1; }

MAINTAINER_BEFORE="$(maintainer_volume_identity)"

STEP='building the Docker image of the exact commit'
mkdir -p "$TEMP_ROOT/source" "$OUT"
git -C "$ROOT" archive "$SOURCE_COMMIT" | tar -x -C "$TEMP_ROOT/source"
VERSION="$(tr -d '\r\n' < "$TEMP_ROOT/source/VERSION")"
started="$(now)"
docker build --quiet --label "$LABEL" --tag "$APP_IMAGE" \
    --build-arg "KOMA_RELEASE_VERSION=$VERSION" --build-arg "KOMA_RELEASE_COMMIT=$SOURCE_COMMIT" \
    --build-arg KOMA_RELEASE_DIRTY=false --build-arg "KOMA_RELEASE_BUILD_ID=$VERSION+${SOURCE_COMMIT:0:12}" \
    --build-arg KOMA_TRUSTED_BUILD=true "$TEMP_ROOT/source" >/dev/null
say "built the image of $VERSION at ${SOURCE_COMMIT:0:12} in $(since "$started") s"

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

# --- the site -----------------------------------------------------------------

SITE_ENV=()

# site_env local|s3: the site's environment. The MEDIA_S3_* values are set
# either way; MEDIA_DISK_DRIVER chooses.
site_env() {
    SITE_ENV=(--env 'APP_NAME=KomaEngine migration smoke' --env APP_ENV=production --env APP_DEBUG=false
        --env "APP_KEY=$APP_KEY_VALUE" --env APP_URL=http://localhost --env LOG_CHANNEL=stderr --env LOG_LEVEL=info
        --env CACHE_STORE=file --env SESSION_DRIVER=file --env QUEUE_CONNECTION=database --env FILESYSTEM_DISK=public
        --env INSTALLER_ENVIRONMENT_MODE=process --env INSTALLER_WRITE_ENV=false --env INSTALLER_WRITE_ROBOTS=false
        --env DB_CONNECTION=sqlite --env DB_DATABASE=/work/database.sqlite --env "DB_PASSWORD=$SQLITE_PASSWORD"
        --env "MEDIA_DISK_DRIVER=$1" --env "MEDIA_S3_BUCKET=$BUCKET" --env MEDIA_S3_REGION=us-east-1
        --env MEDIA_S3_ENDPOINT=http://s3:7070 --env MEDIA_S3_ACCESS_KEY_ID --env MEDIA_S3_SECRET_ACCESS_KEY
        --env MEDIA_S3_PATH_STYLE=true --env "MEDIA_S3_PREFIX=$MEDIA_PREFIX" --env MEDIA_S3_ALLOW_HTTP=true)
}

# start_site ROLE: a container of the image with the work volume at /work and
# /work/storage as its storage, after site_env. The worker restarts by itself,
# as the Compose file's does.
start_site() {
    local role="$1" mode=(--detach)
    [[ "$role" == migrate ]] && mode=(--rm)
    [[ "$role" == worker ]] && mode=(--detach --restart unless-stopped)
    [[ "$role" == web ]] && mode=(--detach --network-alias web)
    docker run "${mode[@]}" --name "$PREFIX-$role" --network "$NETWORK" --label "$LABEL" \
        --volume "$WORK:/work" \
        --mount "type=volume,src=$WORK,dst=/var/www/html/storage,volume-subpath=storage" \
        --volume "$SUPPORT:/koma-support:ro" \
        "${SITE_ENV[@]}" "$APP_IMAGE" "$role" >/dev/null
    if [[ "$role" == web ]]; then
        for _ in $(seq 1 60); do
            docker exec "$PREFIX-web" curl -fsS -o /dev/null http://127.0.0.1/up 2>/dev/null && return 0
            sleep 1
        done
        docker logs --tail 20 "$PREFIX-web" >&2 || true
        fail 'The site did not answer.'
    fi
}

# Keeps a container's log for the secret check, then removes it.
STOPPED=0
stop_site() {
    STOPPED=$((STOPPED + 1))
    docker logs "$PREFIX-$1" > "$OUT/$1-$STOPPED.log" 2>&1 || true
    docker rm -f -v "$PREFIX-$1" >/dev/null
}

# As the web server's user, in the app root.
run() { docker exec "$PREFIX-web" gosu www-data env KOMA_APP_ROOT=/var/www/html "$@"; }
artisan() { run php artisan "$@"; }
support() { run php /koma-support/media-migration.php "$@"; }

# koma:media:migrate with --json; its JSON goes to $OUT/NAME.json, its log
# to $OUT/NAME.log, and its peak memory (the largest child's resident set,
# in KiB) to $OUT/NAME.rss.
migrate() {
    local name="$1"; shift
    run php -r '
        $command = "php artisan koma:media:migrate --json";
        foreach (array_slice($argv, 1) as $option) {
            $command .= " ".escapeshellarg($option);
        }
        passthru($command, $code);
        fwrite(STDERR, "koma-peak-rss-kib=".getrusage(1)["ru_maxrss"]."\n");
        exit($code);' -- "$@" > "$OUT/$name.json" 2> "$OUT/$name.log" \
        || { cat "$OUT/$name.json" "$OUT/$name.log" >&2; fail "koma:media:migrate $* failed."; }
    sed -n 's/^koma-peak-rss-kib=//p' "$OUT/$name.log" > "$OUT/$name.rss"
}

# No key or secret of the test server in a file or a captured output.
assert_no_secret() {
    if grep -R -q -F -e "$MEDIA_S3_SECRET_ACCESS_KEY" -e "$MEDIA_S3_ACCESS_KEY_ID" "$@" 2>/dev/null; then
        fail "The bucket key or secret appears in $*."
    fi
}

# HTTP through the site's own Apache: "status sha256" of a GET.
http_get() {
    docker exec "$PREFIX-web" sh -c \
        'code="$(curl -sS -o /tmp/koma-body -w "%{http_code}" "http://127.0.0.1$1")" && printf "%s %s\n" "$code" "$(sha256sum /tmp/koma-body | cut -d " " -f 1)"' \
        sh "$1"
}

# The reader page answers, and the page and cover are the bytes in HASHES.
assert_serves() {
    local hashes="$1" result
    result="$(docker exec "$PREFIX-web" curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1$(json_field "$OUT/seed.json" reader_url)")"
    [[ "$result" == 200 ]] || fail "The reader page answered $result."
    result="$(http_get "$(json_field "$OUT/seed.json" page_url)")"
    [[ "$result" == "200 $(json_field "$hashes" objects "$(json_field "$OUT/seed.json" page_key)")" ]] \
        || fail "The site served a page as [$result]."
    result="$(http_get "$(json_field "$OUT/seed.json" cover_url)")"
    [[ "$result" == "200 $(json_field "$hashes" objects "$(json_field "$OUT/seed.json" cover_key)")" ]] \
        || fail "The site served the cover as [$result]."
}

# The time on the reader's clock, which stamps its requests.
mark() { docker exec "$POLLER" date +%s.%N; }

# Recreates the web server and worker with MEDIA_DISK_DRIVER=$1, as changing
# the env file and running docker compose up -d does. The reader's requests
# in this window may fail to connect; the window is recorded, and its length
# left in SWITCHED.
SWITCHED=''
switch_environment() {
    local from to
    from="$(mark)"
    stop_site web
    stop_site worker
    site_env "$1"
    start_site web
    start_site worker
    to="$(mark)"
    WINDOWS+=("$from $to")
    SWITCHED="$(python3 -I -c 'import sys; print(f"{float(sys.argv[2]) - float(sys.argv[1]):.1f}")' "$from" "$to")"
    wait_for_worker_start
}

# The new worker runs queue:work and, after a few seconds to boot, has read
# the last restart signal, so a signal sent from now on restarts it.
# (queue:work prints nothing when it starts.)
wait_for_worker_start() {
    for _ in $(seq 1 60); do
        if [[ "$(docker inspect --format '{{.State.Running}}' "$PREFIX-worker")" == true ]] \
            && docker exec "$PREFIX-worker" grep -q -a 'queue:work' /proc/1/cmdline 2>/dev/null; then
            sleep 6
            [[ "$(docker inspect --format '{{.State.Running}} {{.RestartCount}}' "$PREFIX-worker")" == 'true 0' ]] \
                || fail 'The queue worker stopped after it started.'
            return 0
        fi
        sleep 1
    done
    fail 'The queue worker did not start.'
}

# The worker exited for the restart signal and Docker started it again.
wait_for_worker_restart() {
    for _ in $(seq 1 60); do
        [[ "$(docker inspect --format '{{.RestartCount}}' "$PREFIX-worker")" -ge 1 ]] && return 0
        sleep 1
    done
    fail 'The queue worker did not restart after --finish.'
}

STEP='preparing the work volume'
docker volume create --label "$LABEL" "$WORK" >/dev/null
docker run --rm --label "$LABEL" --network none --user root --volume "$WORK:/work" --entrypoint sh "$APP_IMAGE" -c '
    set -e
    chown www-data:www-data /work && chmod 0700 /work
    install -d -o www-data -g www-data -m 0700 /work/storage
    install -o www-data -g www-data -m 0600 /dev/null /work/database.sqlite'

STEP='installing the site on local storage with the bucket values set'
site_env local
start_site migrate
start_site web
start_site worker
support bucket >/dev/null
run php /koma-support/install-database.php >/dev/null
artisan koma:doctor --mode=operational --json > "$OUT/doctor-local.json" \
    || { cat "$OUT/doctor-local.json" >&2; fail 'The local site is not ready.'; }

STEP='storing real images and plugin files'
started="$(now)"
support seed "$PAGES" "$SMALL" "$LARGE" "$LARGE_MIB" > "$OUT/seed.json"
support hashes local > "$OUT/original.json"
OBJECTS="$(json_field "$OUT/original.json" count)"
BYTES="$(json_field "$OUT/original.json" bytes)"
assert_serves "$OUT/original.json"
say "stored $OBJECTS files, $BYTES bytes ($PAGES real pages with a watermark, so two files each, a cover and thumbnail, a logo, $SMALL small and $LARGE large plugin files) in $(since "$started") s"

STEP='starting the reader'
READER_URLS="$(json_field "$OUT/seed.json" reader_url) $(json_field "$OUT/seed.json" page_url) $(json_field "$OUT/seed.json" cover_url) $(json_field "$OUT/seed.json" logo_url)"
docker run --detach --name "$POLLER" --network "$NETWORK" --label "$LABEL" --entrypoint sh "$APP_IMAGE" -c '
    while :; do
        for url in $0; do
            printf "%s %s %s\n" "$(date +%s.%N)" "$(curl -s -o /dev/null -w "%{http_code}" --max-time 10 "http://web$url")" "$url"
        done
        sleep 0.2
    done' "$READER_URLS" >/dev/null

STEP='a dry run'
migrate dry-run --to=bucket --dry-run
[[ "$(json_field "$OUT/dry-run.json" result)" == dry_run && "$(json_field "$OUT/dry-run.json" plan objects)" == "$OBJECTS" \
    && "$(json_field "$OUT/dry-run.json" plan bytes)" == "$BYTES" && "$(json_field "$OUT/dry-run.json" plan target_state)" == empty ]] \
    || { cat "$OUT/dry-run.json" >&2; fail 'The dry run did not report every file.'; }
support hashes bucket > "$OUT/after-dry-run.json"
support state > "$OUT/state-dry-run.json"
[[ "$(json_field "$OUT/after-dry-run.json" count)" == 0 && "$(json_field "$OUT/after-dry-run.json" marker)" == null \
    && "$(json_field "$OUT/state-dry-run.json" migration)" == null ]] || fail 'The dry run wrote something.'
say "dry run: $OBJECTS files, $BYTES bytes, about $(json_field "$OUT/dry-run.json" plan bucket_download_bytes) bytes of bucket downloads; nothing written"

STEP='killing the move to the bucket during its copy'
# The move runs in the background; once a tenth of the files are in the
# bucket it is killed outright, as an operator's kill -9 or the OOM killer would.
docker exec "$PREFIX-web" gosu www-data env KOMA_APP_ROOT=/var/www/html "THRESHOLD=$((OBJECTS / 10 + 1))" sh -c '
    php artisan koma:media:migrate --to=bucket --json > /tmp/killed.json 2>&1 &
    move=$!
    if php /koma-support/media-migration.php wait-for-target bucket "$THRESHOLD" 300; then
        kill -KILL "$move" 2>/dev/null || true
    fi
    code=0
    wait "$move" 2>/dev/null || code=$?
    echo "$code"' > "$OUT/killed-exit.txt"
[[ "$(cat "$OUT/killed-exit.txt")" == 137 ]] \
    || fail "The move was not killed during its copy (exit $(cat "$OUT/killed-exit.txt")); raise KOMA_MIGRATION_SMOKE_SMALL."
support state > "$OUT/state-killed.json"
support hashes bucket > "$OUT/bucket-killed.json"
PARTIAL="$(json_field "$OUT/bucket-killed.json" count)"
[[ "$(json_field "$OUT/state-killed.json" migration phase)" == copy && "$(json_field "$OUT/state-killed.json" frozen)" == false \
    && "$PARTIAL" -ge 1 && "$PARTIAL" -lt "$OBJECTS" ]] \
    || { cat "$OUT/state-killed.json" >&2; fail 'The killed move should be in its copy, with media changes open and part of the media copied.'; }
say "killed the move after $PARTIAL of $OBJECTS files: step copy, media changes open"

STEP='resuming the move to the bucket'
started="$(now)"
migrate resume-to-bucket --resume
TO_BUCKET_SECONDS="$(since "$started")"
TO_BUCKET_RSS="$(tr -d '\n' < "$OUT/resume-to-bucket.rss")"
[[ "$(json_field "$OUT/resume-to-bucket.json" result)" == waiting_for_switch ]] \
    || { cat "$OUT/resume-to-bucket.json" >&2; fail 'The resumed move did not stop for the switch.'; }
support state > "$OUT/state-waiting.json"
[[ "$(json_field "$OUT/state-waiting.json" frozen)" == true && "$(json_field "$OUT/state-waiting.json" driver)" == local ]] \
    || fail 'Media changes should be paused, on local storage, until the switch.'
support hashes bucket > "$OUT/bucket-verified.json"
same_objects "$OUT/original.json" "$OUT/bucket-verified.json" || fail 'The bucket does not hold exactly the original media.'
artisan koma:doctor --mode=operational --json > "$OUT/doctor-frozen.json" || true
grep -q 'have been paused for' "$OUT/doctor-frozen.json" || fail 'koma:doctor does not show the paused media changes.'
say "resumed: copied the rest and verified all $OBJECTS files in $TO_BUCKET_SECONDS s, peak memory $TO_BUCKET_RSS KiB; media changes paused, doctor says so"

STEP='switching the environment to the bucket and finishing'
switch_environment s3
SWITCH_SECONDS="$SWITCHED"
migrate finish-to-bucket --finish
[[ "$(json_field "$OUT/finish-to-bucket.json" result)" == completed ]] \
    || { cat "$OUT/finish-to-bucket.json" >&2; fail '--finish did not complete the move to the bucket.'; }
wait_for_worker_restart
support state > "$OUT/state-bucket.json"
support hashes bucket > "$OUT/bucket.json"
[[ "$(json_field "$OUT/state-bucket.json" frozen)" == false && "$(json_field "$OUT/state-bucket.json" driver)" == s3 \
    && "$(json_field "$OUT/bucket.json" marker)" == "$(json_field "$OUT/state-bucket.json" binding)" ]] \
    || fail 'After --finish the site should use the bucket it is bound to, with media changes open.'
same_objects "$OUT/original.json" "$OUT/bucket.json" || fail 'The bucket media differ from the original.'
artisan koma:doctor --mode=operational --json > "$OUT/doctor-bucket.json" \
    || { cat "$OUT/doctor-bucket.json" >&2; fail 'The site on the bucket is not ready.'; }
assert_serves "$OUT/bucket.json"
say "switched to the bucket (web and worker down for $SWITCH_SECONDS s); --finish restarted the worker; every hash equal, doctor ready, pages served"

STEP='pruning the local copy'
migrate prune-local-preview --prune-source
support hashes local > "$OUT/local-before-prune.json"
[[ "$(json_field "$OUT/prune-local-preview.json" prune objects)" == "$OBJECTS" && "$(json_field "$OUT/local-before-prune.json" count)" == "$OBJECTS" ]] \
    || fail 'The prune preview should name every file and remove none.'
migrate prune-local --prune-source --confirm-prune
support hashes local > "$OUT/local-after-prune.json"
[[ "$(json_field "$OUT/prune-local.json" prune removed)" == "$OBJECTS" && "$(json_field "$OUT/local-after-prune.json" count)" == 0 ]] \
    || fail 'The local copy was not pruned.'
say "pruned the local copy: $OBJECTS files removed"

STEP='moving back to local storage'
started="$(now)"
migrate to-local --to=local
TO_LOCAL_SECONDS="$(since "$started")"
TO_LOCAL_RSS="$(tr -d '\n' < "$OUT/to-local.rss")"
[[ "$(json_field "$OUT/to-local.json" result)" == waiting_for_switch ]] \
    || { cat "$OUT/to-local.json" >&2; fail 'The move to local storage did not stop for the switch.'; }
support hashes local > "$OUT/local-verified.json"
same_objects "$OUT/original.json" "$OUT/local-verified.json" || fail 'storage/app/media does not hold exactly the original media.'
docker exec "$PREFIX-web" sh -c 'test -z "$(find /var/www/html/storage/app/media -type f ! -perm 0600)" && test -z "$(find /var/www/html/storage/app/media -mindepth 1 -type d ! -perm 0700)" && test -z "$(find /var/www/html/storage/app/media -name ".koma-migrate-*")"' \
    || fail 'The files written back are not 0600 in 0700 folders, or a temporary file was left.'
switch_environment local
BACK_SECONDS="$SWITCHED"
migrate finish-to-local --finish
[[ "$(json_field "$OUT/finish-to-local.json" result)" == completed ]] \
    || { cat "$OUT/finish-to-local.json" >&2; fail '--finish did not complete the move to local storage.'; }
support state > "$OUT/state-local.json"
[[ "$(json_field "$OUT/state-local.json" frozen)" == false && "$(json_field "$OUT/state-local.json" driver)" == local ]] \
    || fail 'After --finish the site should use local storage with media changes open.'
artisan koma:doctor --mode=operational --json > "$OUT/doctor-back.json" \
    || { cat "$OUT/doctor-back.json" >&2; fail 'The site back on local storage is not ready.'; }
support hashes local > "$OUT/local.json"
same_objects "$OUT/original.json" "$OUT/local.json" || fail 'The local media differ from the original.'
assert_serves "$OUT/local.json"
migrate prune-bucket --prune-source --confirm-prune
support hashes bucket > "$OUT/bucket-after-prune.json"
[[ "$(json_field "$OUT/prune-bucket.json" prune removed)" == "$OBJECTS" && "$(json_field "$OUT/bucket-after-prune.json" count)" == 0 \
    && "$(json_field "$OUT/bucket-after-prune.json" marker)" != null ]] || fail 'The bucket copy was not pruned down to its marker.'
say "moved back to local storage in $TO_LOCAL_SECONDS s (peak memory $TO_LOCAL_RSS KiB; web and worker down for $BACK_SECONDS s); every hash equal; pruned the bucket to its marker"

STEP='checking what the reader got'
docker logs "$POLLER" > "$OUT/reader.log" 2>&1
docker rm -f "$POLLER" >/dev/null
python3 -I -c 'import sys
windows = [tuple(float(value) for value in window.split()) for window in sys.argv[2:]]
inside, outside, bad = {}, 0, []
for line in open(sys.argv[1]):
    parts = line.split()
    if len(parts) != 3:
        continue
    stamp, code, url = float(parts[0]), parts[1], parts[2]
    # A request that started just before a window may end inside it.
    if any(start - 11 <= stamp <= end for start, end in windows):
        inside[code] = inside.get(code, 0) + 1
        if code.startswith("5"):
            bad.append(line.strip())
    else:
        outside += 1
        if code != "200":
            bad.append(line.strip())
if bad or outside < 20:
    print(f"{outside} requests outside the switches; not 200 (or 5xx in a switch): {bad[:10]}", file=sys.stderr)
    sys.exit(1)
print(f"{outside} requests outside the switches all 200; during the switches {dict(sorted(inside.items()))}")' \
    "$OUT/reader.log" "${WINDOWS[@]}" > "$OUT/reader-summary.txt" \
    || { cat "$OUT/reader-summary.txt" >&2; fail 'The reader got an error outside the switches.'; }
say "reader: $(cat "$OUT/reader-summary.txt")"

STEP='checking the outputs, logs, and journals for the bucket key'
run sh -c 'cat storage/app/media-migration/*.jsonl' > "$OUT/journals.jsonl"
[[ -s "$OUT/journals.jsonl" ]] || fail 'No migration journal was kept.'
stop_site web
stop_site worker
assert_no_secret "$OUT"

STEP='removing the run'
remove_labelled
docker image rm -f "$APP_IMAGE" >/dev/null
[[ -z "$(docker ps -aq --filter "label=$LABEL")$(docker network ls -q --filter "label=$LABEL")$(docker volume ls -q --filter "label=$LABEL")$(docker images -q --filter "label=$LABEL")" ]] \
    || fail 'Labelled containers, networks, volumes, or images remain.'
[[ "$(maintainer_volume_identity)" == "$MAINTAINER_BEFORE" ]] || fail 'The maintainer volumes changed during the smoke.'

printf 'media-migration: %s\n' "$OBJECTS files, $BYTES bytes; to bucket ${TO_BUCKET_SECONDS} s after the kill (peak ${TO_BUCKET_RSS} KiB), to local ${TO_LOCAL_SECONDS} s (peak ${TO_LOCAL_RSS} KiB)"
printf 'Media migration smoke passed: dry run, a killed and resumed move to the bucket, the switch and --finish, prune, the move back, and readers served throughout.\n'
