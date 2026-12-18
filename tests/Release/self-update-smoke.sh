#!/usr/bin/env bash

# One-click core updates end to end on a flat-file install (C4, C5, T1),
# offline:
#
#   tests/Release/self-update-smoke.sh [--sqlite|--mariadb|--bucket]
#
# (both databases, SQLite first, without an option). Builds the release ZIP
# of KOMA_TEST_SOURCE_COMMIT (version X.Y.Z), of a successor that only
# raises the patch version (X.Y.Z+1), of a second (X.Y.Z+2) whose new
# migration changes the schema and then fails, and of a third (X.Y.Z+3)
# whose bootstrap/app.php throws once installed, so it cannot start at all,
# and of a fourth (X.Y.Z+4) that only raises the patch version again.
# Signed update.json files are served as https://komaengine.com/ on a
# private Docker network with a throwaway CA and a key made for the run, and
# the site runs with APP_ENV=staging and KOMA_TRUST_TEST_KEYS. For each
# database, a fresh install with its own files, an uploaded file, and data:
#
#   1. updates to Z+1, one `schedule:run` per phase (stage, switch, finish),
#      and keeps all of it;
#   2. tries Z+2, which must roll back to Z+1 with the database identical to
#      before and report it;
#   3. tries Z+3, which artisan's boot guard must roll back within three
#      `schedule:run`s of the switch;
#   4. tries Z+4, whose ZIP was changed after the manifest was signed: the
#      download must be refused and the site left as it was;
#   5. is offered Z+4 again, unchanged, in a manifest that expired: Check
#      now must refuse it and accept no newer manifest.
#
# After each, the version, the data, the uploaded file, the extra plugin
# folder, `.env`, and maintenance are checked, and the site must answer.
#
# --bucket runs cases 1 and 2 on SQLite with the site's media in a bucket on
# a throwaway S3 test server (KOMA_VERSITYGW_IMAGE) instead of a local
# file: the update's finish steps (koma:media:protect and the operational
# doctor's bucket check) must pass, and every object's SHA-256, the prefix's
# marker, and the database's binding must be the same after the update and
# after the rollback, with nothing written to storage/app/media; a page is
# served from the bucket afterwards. The pre-update snapshot stays the
# database alone: the updater never copies or moves bucket media.
#
# The network, containers, volumes, and images are removed. Each carries the
# label io.komaengine.release-check=core-update-<run>.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DATABASES=(sqlite mariadb)
MEDIA=local
case "${1:-}" in
    '') ;;
    --sqlite) DATABASES=(sqlite) ;;
    --mariadb) DATABASES=(mariadb) ;;
    --bucket) DATABASES=(sqlite); MEDIA=bucket ;;
    *) printf 'Usage: %s [--sqlite|--mariadb|--bucket]\n' "$0" >&2; exit 2 ;;
esac
OUTPUT_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-core-update.XXXXXX")"
SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
RUN="$RANDOM-$$"
BUILDER_IMAGE="koma-core-update-builder-$RUN:local"
NETWORK="koma-core-update-$RUN"
FEED="koma-core-update-feed-$RUN"
DATABASE="koma-core-update-db-$RUN"
# One Composer and npm cache for the smoke's builds, so each package is
# downloaded once.
BUILD_CACHE="koma-core-update-cache-$RUN"
MARIADB_IMAGE="$(sed -n 's/^ *image: \(mariadb:[^ ]*\)$/\1/p' "$ROOT/docker-compose.yml" | head -n 1)"
DB_PASSWORD="koma-update-db-$RUN"
LABEL="io.komaengine.release-check=core-update-$RUN"
# --bucket: the S3 test server and the key made for the run, which reach
# containers by variable name only.
S3="koma-core-update-s3-$RUN"
MEDIA_ENV=(--env MEDIA_DISK_DRIVER=local)
if [[ "$MEDIA" == bucket ]]; then
    . "$ROOT/scripts/release/image-lock.env"
    export MEDIA_S3_ACCESS_KEY_ID="koma-update-$(openssl rand -hex 8)"
    export MEDIA_S3_SECRET_ACCESS_KEY="$(openssl rand -hex 20)"
    export ROOT_ACCESS_KEY="$MEDIA_S3_ACCESS_KEY_ID" ROOT_SECRET_KEY="$MEDIA_S3_SECRET_ACCESS_KEY"
    MEDIA_ENV=(--env MEDIA_DISK_DRIVER=s3 --env "MEDIA_S3_BUCKET=koma-update-$RUN" --env MEDIA_S3_REGION=us-east-1
        --env MEDIA_S3_ENDPOINT=http://s3:7070 --env MEDIA_S3_ACCESS_KEY_ID --env MEDIA_S3_SECRET_ACCESS_KEY
        --env MEDIA_S3_PATH_STYLE=true --env MEDIA_S3_PREFIX=update-smoke --env MEDIA_S3_ALLOW_HTTP=true)
fi

if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo "KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit." >&2
    exit 2
fi

cleanup() {
    # -v: MariaDB's data is an anonymous volume, removed with its container.
    docker rm -f -v "$FEED" "$DATABASE" "$S3" >/dev/null 2>&1 || true
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    # Files the containers wrote as root, removed while the image is there.
    docker run --rm --label "$LABEL" --volume "$OUTPUT_ROOT:/output" "$BUILDER_IMAGE" sh -c 'rm -rf /output/* /output/.[!.]*' >/dev/null 2>&1 || true
    docker image rm "$BUILDER_IMAGE" >/dev/null 2>&1 || true
    docker volume rm "$BUILD_CACHE" >/dev/null 2>&1 || true
    rm -rf "$OUTPUT_ROOT"
}
trap cleanup EXIT

FROM_VERSION="$(git -C "$ROOT" show "$SOURCE_COMMIT:VERSION" | tr -d '\r\n')"
IFS=. read -r major minor patch <<< "$FROM_VERSION"
GOOD_VERSION="$major.$minor.$((patch + 1))"
BAD_VERSION="$major.$minor.$((patch + 2))"
CRASH_VERSION="$major.$minor.$((patch + 3))"
TAMPERED_VERSION="$major.$minor.$((patch + 4))"

# The successors, each its own commit on top of the selected one.
SUCCESSOR_REPO="$OUTPUT_ROOT/successor-repo"
git clone -q --no-checkout "$ROOT" "$SUCCESSOR_REPO"
git -C "$SUCCESSOR_REPO" -c advice.detachedHead=false checkout -q --detach "$SOURCE_COMMIT"
commit() {
    GIT_AUTHOR_DATE='2026-11-27T03:00:00Z' GIT_COMMITTER_DATE='2026-11-27T03:00:00Z' \
        git -C "$SUCCESSOR_REPO" -c user.name='Release smoke' -c user.email='release-smoke@example.invalid' \
        -c commit.gpgsign=false commit -q -m "$1"
    git -C "$SUCCESSOR_REPO" rev-parse HEAD
}
printf '%s\n' "$GOOD_VERSION" > "$SUCCESSOR_REPO/VERSION"
git -C "$SUCCESSOR_REPO" add VERSION
GOOD_COMMIT="$(commit "Fixture successor $GOOD_VERSION")"
printf '%s\n' "$BAD_VERSION" > "$SUCCESSOR_REPO/VERSION"
cat > "$SUCCESSOR_REPO/database/migrations/2099_01_01_000000_fail_for_update_smoke.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Release smoke fixture only: changes the schema, then fails, so the
// updater must restore the database snapshot.
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('update_smoke_half_done', fn (Blueprint $table) => $table->id());
        Schema::table('users', fn (Blueprint $table) => $table->string('update_smoke_column')->nullable());

        throw new RuntimeException('The update smoke migration fails on purpose.');
    }
};
PHP
git -C "$SUCCESSOR_REPO" add VERSION database/migrations/2099_01_01_000000_fail_for_update_smoke.php
BAD_COMMIT="$(commit "Fixture successor $BAD_VERSION with a failing migration")"
git -C "$SUCCESSOR_REPO" -c advice.detachedHead=false checkout -q --detach "$GOOD_COMMIT"
printf '%s\n' "$CRASH_VERSION" > "$SUCCESSOR_REPO/VERSION"
crash_app="$SUCCESSOR_REPO/bootstrap/app.php"
return_line="$(grep -n '^return Application::configure' "$crash_app" | head -n 1 | cut -d: -f1)"
{
    head -n "$((return_line - 1))" "$crash_app"
    cat <<'PHP'
// Release smoke fixture only: the installed release cannot start, so the
// update boot guard must roll it back. The build (no marker yet) still boots.
if (is_file(__DIR__.'/../.koma-release-build')) {
    throw new RuntimeException('The update smoke successor fails on boot.');
}

PHP
    tail -n "+$return_line" "$crash_app"
} > "$OUTPUT_ROOT/crash-app.php"
mv "$OUTPUT_ROOT/crash-app.php" "$SUCCESSOR_REPO/bootstrap/app.php"
grep -q 'fails on boot' "$SUCCESSOR_REPO/bootstrap/app.php"
git -C "$SUCCESSOR_REPO" add VERSION bootstrap/app.php
CRASH_COMMIT="$(commit "Fixture successor $CRASH_VERSION that cannot start")"
git -C "$SUCCESSOR_REPO" -c advice.detachedHead=false checkout -q --detach "$GOOD_COMMIT"
printf '%s\n' "$TAMPERED_VERSION" > "$SUCCESSOR_REPO/VERSION"
git -C "$SUCCESSOR_REPO" add VERSION
FOURTH_COMMIT="$(commit "Fixture successor $TAMPERED_VERSION")"

docker build --quiet \
    --file "$ROOT/tests/Release/flatfile-builder.Dockerfile" \
    --label "$LABEL" \
    --tag "$BUILDER_IMAGE" \
    "$ROOT" >/dev/null
docker volume create --label "$LABEL" "$BUILD_CACHE" >/dev/null

build() {
    local repo="$1" commit="$2" output="$3"
    mkdir -p "$output"
    docker run --rm \
        --label "$LABEL" \
        --env KOMA_SOURCE_REF="$commit" \
        --env GIT_CONFIG_COUNT=1 \
        --env GIT_CONFIG_KEY_0=safe.directory \
        --env GIT_CONFIG_VALUE_0=/workspace \
        --env COMPOSER_CACHE_DIR=/build-cache/composer \
        --env COMPOSER_MAX_PARALLEL_HTTP \
        --env npm_config_cache=/build-cache/npm \
        --volume "$BUILD_CACHE:/build-cache" \
        --volume "$repo:/workspace:ro" \
        --volume "$output:/output" \
        --workdir /workspace \
        "$BUILDER_IMAGE" \
        bash -lc 'scripts/build-flatfile.sh /output' > "$output.log"
}
reported() { sed -n "s/^$1=//p" "$2.log" | tail -n 1; }
build "$ROOT" "$SOURCE_COMMIT" "$OUTPUT_ROOT/base"
build "$SUCCESSOR_REPO" "$GOOD_COMMIT" "$OUTPUT_ROOT/good"
build "$SUCCESSOR_REPO" "$BAD_COMMIT" "$OUTPUT_ROOT/bad"
base_directory="$OUTPUT_ROOT/base/$(basename "$(reported DIRECTORY "$OUTPUT_ROOT/base")")"
good_zip="$OUTPUT_ROOT/good/$(basename "$(reported ARCHIVE "$OUTPUT_ROOT/good")")"
bad_zip="$OUTPUT_ROOT/bad/$(basename "$(reported ARCHIVE "$OUTPUT_ROOT/bad")")"
[[ -d "$base_directory" && -f "$good_zip" && -f "$bad_zip" ]] \
    || { echo "The builds did not report their outputs." >&2; exit 1; }
if [[ "$MEDIA" == local ]]; then
    build "$SUCCESSOR_REPO" "$CRASH_COMMIT" "$OUTPUT_ROOT/crash"
    build "$SUCCESSOR_REPO" "$FOURTH_COMMIT" "$OUTPUT_ROOT/fourth"
    crash_zip="$OUTPUT_ROOT/crash/$(basename "$(reported ARCHIVE "$OUTPUT_ROOT/crash")")"
    fourth_zip="$OUTPUT_ROOT/fourth/$(basename "$(reported ARCHIVE "$OUTPUT_ROOT/fourth")")"
    [[ -f "$crash_zip" && -f "$fourth_zip" ]] || { echo "The builds did not report their outputs." >&2; exit 1; }
    printf 'core-update: built %s, %s, %s (its migration fails), %s (it cannot start), and %s\n' \
        "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION" "$CRASH_VERSION" "$TAMPERED_VERSION"
else
    printf 'core-update: built %s, %s, and %s (its migration fails)\n' "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION"
fi

# The signed feed, served as komaengine.com with a throwaway CA and key.
SITE="$OUTPUT_ROOT/feed/site"
TLS="$OUTPUT_ROOT/feed/tls"
KEYS="$OUTPUT_ROOT/feed/keys"
mkdir -p "$SITE/releases" "$SITE/downloads" "$TLS"
mkdir -m 0700 "$KEYS"
openssl req -x509 -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$TLS/ca.key" \
    -subj '/CN=KomaEngine update smoke CA' -days 2 -out "$TLS/ca.pem" 2>/dev/null
openssl req -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$TLS/site.key" \
    -subj '/CN=komaengine.com' -out "$TLS/site.csr" 2>/dev/null
printf 'subjectAltName=DNS:komaengine.com\nextendedKeyUsage=serverAuth\n' > "$TLS/ext"
openssl x509 -req -in "$TLS/site.csr" -CA "$TLS/ca.pem" -CAkey "$TLS/ca.key" \
    -CAcreateserial -days 2 -extfile "$TLS/ext" -out "$TLS/site.pem" 2>/dev/null
rm -f "$TLS/ca.key"
chmod 644 "$TLS/site.pem" "$TLS/site.key" "$TLS/ca.pem"
"$ROOT/scripts/release/koma-sign.sh" keygen "$KEYS/update.key" > "$OUTPUT_ROOT/feed/keygen.txt"
TEST_KEY="$(sed -n 's/^key_id: //p' "$OUTPUT_ROOT/feed/keygen.txt"):$(sed -n 's/^public_key: //p' "$OUTPUT_ROOT/feed/keygen.txt")"
cp "$good_zip" "$bad_zip" "$SITE/downloads/"
# Case 4's package: a copy of Z+4's release ZIP whose bytes are changed
# once its manifest is signed; case 5's: an unchanged copy.
TAMPERED_ZIP="$SITE/downloads/komaengine-20991231-000000.zip"
EXPIRED_ZIP="$SITE/downloads/komaengine-20991231-000100.zip"
if [[ "$MEDIA" == local ]]; then
    cp "$crash_zip" "$SITE/downloads/"
    cp "$fourth_zip" "$EXPIRED_ZIP"
fi

publish() {
    local zip="$1" version="$2" min_from="$3" serial="$4" generated=()
    [[ -n "${5:-}" ]] && generated=(--generated-at "$5")
    rm -f "$SITE/releases/update.json" "$SITE/releases/update.json.sig"
    "$ROOT/scripts/release/write-update-manifest.sh" --zip "$zip" --version "$version" \
        --min-from "$min_from" --release-url "https://github.com/komaengine/komaengine/releases/tag/v$version" \
        --serial "$serial" --output "$SITE/releases/update.json" "${generated[@]}" >/dev/null
    "$ROOT/scripts/release/koma-sign.sh" sign "$KEYS/update.key" "$SITE/releases/update.json" >/dev/null
    chmod -R a+rX "$SITE"
}

docker network create --label "$LABEL" "$NETWORK" >/dev/null
docker run --detach --name "$FEED" --network "$NETWORK" --network-alias komaengine.com --label "$LABEL" \
    --volume "$SITE:/site:ro" --volume "$TLS:/ca:ro" \
    --volume "$ROOT/tests/Browser/support/directory-server.php:/support/directory-server.php:ro" \
    "$BUILDER_IMAGE" php /support/directory-server.php >/dev/null

if [[ "$MEDIA" == bucket ]]; then
    docker run --detach --name "$S3" --network "$NETWORK" --network-alias s3 --label "$LABEL" --tmpfs /data \
        --env ROOT_ACCESS_KEY --env ROOT_SECRET_KEY "$KOMA_VERSITYGW_IMAGE" --port :7070 --quiet posix /data >/dev/null
    docker run --rm --network "$NETWORK" --label "$LABEL" "$BUILDER_IMAGE" php -r '
        for ($i = 0; $i < 120; $i++) {
            if (@fsockopen("s3", 7070, $code, $message, 1)) {
                exit(0);
            }
            usleep(250000);
        }
        exit(1);' || { docker logs --tail 5 "$S3" >&2 || true; echo 'The S3 test server did not start.' >&2; exit 1; }
fi

# Runs one script in a fresh container on the smoke's network, as cron would
# run the site: every command starts from the site's path, never from a
# working directory that a switch has since renamed.
site() {
    local db="$1" script="$2"
    local env=(--env DB_CONNECTION=sqlite --env "DB_DATABASE=/output/sites-$db/komaengine/database/database.sqlite")
    if [[ "$db" == mariadb ]]; then
        env=(--env DB_CONNECTION=mariadb --env DB_HOST=db --env DB_PORT=3306 --env DB_DATABASE=komaengine
            --env DB_USERNAME=koma --env "DB_PASSWORD=$DB_PASSWORD")
    fi
    docker run --rm \
        --network "$NETWORK" \
        --label "$LABEL" \
        --env APP_ENV=staging \
        --env APP_DEBUG=false \
        --env "APP_KEY=$APP_KEY_VALUE" \
        --env APP_URL=http://127.0.0.1:8099 \
        "${env[@]}" \
        --env CACHE_STORE=file \
        --env SESSION_DRIVER=file \
        --env QUEUE_CONNECTION=sync \
        --env INSTALLER_ENVIRONMENT_MODE=process \
        --env INSTALLER_WRITE_ENV=false \
        --env INSTALLER_WRITE_ROBOTS=false \
        "${MEDIA_ENV[@]}" \
        --env "KOMA_MEDIA=$MEDIA" \
        --env "KOMA_TRUST_TEST_KEYS=$TEST_KEY" \
        --env "KOMA_APP_ROOT=/output/sites-$db/komaengine" \
        --env "KOMA_DB=$db" \
        --env "KOMA_GOOD=$GOOD_VERSION" \
        --env "KOMA_CRASH=$CRASH_VERSION" \
        --env "KOMA_TAMPERED=$TAMPERED_VERSION" \
        --volume "$ROOT:/workspace:ro" \
        --volume "$TLS/ca.pem:/usr/local/share/ca-certificates/koma-update-smoke-ca.crt:ro" \
        --volume "$OUTPUT_ROOT:/output" \
        --workdir /output \
        "$BUILDER_IMAGE" \
        bash -lc '
            set -euo pipefail
            update-ca-certificates >/dev/null 2>&1
            APP="$KOMA_APP_ROOT"
            art() { (cd "$APP" && php artisan "$@"); }
            check() { (cd "$APP" && php /workspace/tests/Release/support/exercise-core-update.php "$@"); }
            serves() { php -r "\$h = @get_headers(\"http://127.0.0.1:8099/up\"); echo \$h[0] ?? \"no answer\";"; }
            phase() { art koma:update:status --json | php -r "echo json_decode(stream_get_contents(STDIN), true)[\"update\"][\"phase\"] ?? \"none\";"; }
            tick() { art schedule:run >/dev/null; printf "core-update: [%s] after schedule:run the update is %s\n" "$KOMA_DB" "$(phase)"; }
            # For a new version that cannot start: tolerate the failing run,
            # and read the phase without booting the framework.
            raw_phase() { php /workspace/tests/Release/support/update-phase.php "$APP"; }
            bucket() { (cd "$APP" && php /workspace/tests/Release/support/bucket-media.php "$@"); }
            # The uploaded media: a local file, or every object in the bucket
            # as it was before the update, served by the site, and nothing in
            # storage/app/media.
            media_intact() {
                if [[ "$KOMA_MEDIA" == local ]]; then
                    [[ "$(cat "$APP/storage/app/media/smoke/cover.txt")" == "an uploaded cover" ]]
                    return
                fi
                bucket objects > "/output/bucket-now-$KOMA_DB.json"
                php -r '"'"'$before = json_decode(file_get_contents($argv[1]), true); $now = json_decode(file_get_contents($argv[2]), true);
                    exit($before === $now && $now["count"] > 0 && preg_match("/\A[a-f0-9]{32}\z/", (string) $now["binding"]) === 1 && $now["marker"] === $now["binding"] ? 0 : 1);'"'"' \
                    "/output/bucket-before-$KOMA_DB.json" "/output/bucket-now-$KOMA_DB.json" \
                    || { echo "The bucket media changed." >&2; exit 1; }
                [[ -z "$(find "$APP/storage/app/media" -type f 2>/dev/null)" ]] || { echo "Media was written to storage/app/media." >&2; exit 1; }
                php -r '"'"'$seed = json_decode(file_get_contents($argv[1]), true); $objects = json_decode(file_get_contents($argv[2]), true)["objects"];
                    $body = @file_get_contents("http://127.0.0.1:8099".$seed["page_url"]);
                    exit(is_string($body) && hash("sha256", $body) === $objects[$seed["page_key"]] ? 0 : 1);'"'"' \
                    "/output/bucket-seed-$KOMA_DB.json" "/output/bucket-now-$KOMA_DB.json" \
                    || { echo "The site did not serve a page from the bucket." >&2; exit 1; }
            }
            media_name() { [[ "$KOMA_MEDIA" == local ]] && printf "the uploaded file" || printf "the bucket media (objects, marker, binding)"; }
            # After each case: the files the operator added, the upload, and maintenance.
            intact() {
                [[ "$(stat -c %a "$APP/.env")" == 600 && "$(cat "$APP/public/robots.txt")" == "User-agent: *" ]]
                [[ "$(cat "$APP/.user.ini")" == "memory_limit=512M" && -f "$APP/plugins/smoke-extra/notes.txt" ]]
                media_intact
                [[ ! -e "$APP/storage/framework/down" ]]
                [[ "$(tr -d "\n" < "$APP/VERSION")" == "$1" ]]
                printf "core-update: [%s] %s runs; .env (0600), robots.txt, .user.ini, the extra plugin, and %s are intact; maintenance is off\n" "$KOMA_DB" "$1" "$(media_name)"
            }
            crash_tick() {
                local code=0
                art schedule:run >/dev/null 2>"/output/crash-tick-$KOMA_DB.err" || code=$?
                printf "core-update: [%s] after schedule:run (exit %s) the update is %s\n" "$KOMA_DB" "$code" "$(raw_phase)"
            }
            php -S 127.0.0.1:8099 -t "$APP/public" "$APP/public/index.php" >/dev/null 2>&1 &
            server=$!
            trap "kill $server 2>/dev/null || true" EXIT
            '"$script"
}

flow() {
    local db="$1"
    APP_KEY_VALUE="base64:$(openssl rand -base64 32)"
    mkdir -p "$OUTPUT_ROOT/sites-$db"
    cp -R "$base_directory" "$OUTPUT_ROOT/sites-$db/komaengine"

    if [[ "$db" == mariadb ]]; then
        docker run --detach --name "$DATABASE" --network "$NETWORK" --network-alias db --label "$LABEL" \
            --env MARIADB_DATABASE=komaengine --env MARIADB_USER=koma --env "MARIADB_PASSWORD=$DB_PASSWORD" \
            --env "MARIADB_ROOT_PASSWORD=root-$DB_PASSWORD" "$MARIADB_IMAGE" >/dev/null
        for _ in $(seq 1 60); do
            docker exec "$DATABASE" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
            sleep 1
        done
    fi

    publish "$good_zip" "$GOOD_VERSION" "$FROM_VERSION" 1
    site "$db" '
        mkdir -p "$APP/database" "$APP/plugins/smoke-extra"
        [[ "$KOMA_DB" == sqlite ]] && touch "$APP/database/database.sqlite"
        touch "$APP/.env" && chmod 600 "$APP/.env"
        [[ "$KOMA_MEDIA" == local ]] || bucket bucket >/dev/null
        (cd "$APP" && php /workspace/tests/Release/support/install-database.php >/dev/null)
        printf "User-agent: *\n" > "$APP/public/robots.txt"
        printf "memory_limit=512M\n" > "$APP/.user.ini"
        printf "kept by the operator\n" > "$APP/plugins/smoke-extra/notes.txt"
        if [[ "$KOMA_MEDIA" == local ]]; then
            mkdir -p "$APP/storage/app/media/smoke"
            printf "an uploaded cover\n" > "$APP/storage/app/media/smoke/cover.txt"
        else
            # The first full check claims the empty prefix; then a chapter of pages.
            art koma:doctor --mode=operational --json >/dev/null
            bucket seed 6 64 > "/output/bucket-seed-$KOMA_DB.json"
            bucket objects > "/output/bucket-before-$KOMA_DB.json"
            printf "core-update: [%s] media in the bucket: %s objects, marker and binding %s\n" "$KOMA_DB" \
                "$(php -r '"'"'echo json_decode(file_get_contents($argv[1]), true)["count"];'"'"' "/output/bucket-before-$KOMA_DB.json")" \
                "$(php -r '"'"'echo json_decode(file_get_contents($argv[1]), true)["binding"];'"'"' "/output/bucket-before-$KOMA_DB.json")"
        fi
        for i in $(seq 1 50); do [[ "$(serves)" == *200* ]] && break; sleep 0.2; done
        printf "core-update: [%s] before the update the site answers %s\n" "$KOMA_DB" "$(serves)"

        art schedule:run >/dev/null
        check request
        check fingerprint "/output/before-good-$KOMA_DB.json"
        tick; tick; tick
        check done "$KOMA_GOOD"
        check same-data "/output/before-good-$KOMA_DB.json"
        [[ "$(cat "$APP/public/robots.txt")" == "User-agent: *" && "$(cat "$APP/.user.ini")" == "memory_limit=512M" ]]
        [[ -f "$APP/plugins/smoke-extra/notes.txt" ]]
        media_intact
        [[ "$(stat -c %a "$APP/.env")" == 600 && -L "$APP/public/storage" ]]
        printf "core-update: [%s] .env (0600), robots.txt, .user.ini, the extra plugin folder, and %s are intact; public/storage is linked\n" "$KOMA_DB" "$(media_name)"
        [[ "$(serves)" == *200* ]] || { echo "The site does not answer after the update." >&2; exit 1; }
        printf "core-update: [%s] after the update the site answers %s\n" "$KOMA_DB" "$(serves)"
    '
    [[ "$(tr -d '\n' < "$OUTPUT_ROOT/sites-$db/komaengine/VERSION")" == "$GOOD_VERSION" ]]

    publish "$bad_zip" "$BAD_VERSION" "$GOOD_VERSION" 2
    site "$db" '
        art schedule:run >/dev/null
        check request
        check fingerprint "/output/before-bad-$KOMA_DB.json"
        tick; tick; tick; tick
        check rolled-back "$KOMA_GOOD"
        check same-data "/output/before-bad-$KOMA_DB.json"
        [[ "$(serves)" == *200* ]] || { echo "The site does not answer after the rollback." >&2; exit 1; }
        printf "core-update: [%s] after the rollback the site answers %s\n" "$KOMA_DB" "$(serves)"
        intact "$KOMA_GOOD"
    '
    [[ "$(tr -d '\n' < "$OUTPUT_ROOT/sites-$db/komaengine/VERSION")" == "$GOOD_VERSION" ]]
    [[ -d "$OUTPUT_ROOT/sites-$db/komaengine.failed-$BAD_VERSION" && -d "$OUTPUT_ROOT/sites-$db/komaengine.previous-$FROM_VERSION" ]]
    printf 'core-update: [%s] %s runs again; %s is kept as komaengine.failed-%s and %s as komaengine.previous-%s\n' \
        "$db" "$GOOD_VERSION" "$BAD_VERSION" "$BAD_VERSION" "$FROM_VERSION" "$FROM_VERSION"
    # A bucket site stops here: the update and the rollback are what could
    # touch its media.
    [[ "$MEDIA" == local ]] || return 0

    publish "$crash_zip" "$CRASH_VERSION" "$GOOD_VERSION" 3
    site "$db" '
        art schedule:run >/dev/null
        check request
        check fingerprint "/output/before-crash-$KOMA_DB.json"
        tick; crash_tick
        [[ "$(raw_phase)" == switching && "$(tr -d "\n" < "$APP/VERSION")" == "$KOMA_CRASH" ]]
        printf "core-update: [%s] %s is in the site folder and cannot start\n" "$KOMA_DB" "$KOMA_CRASH"
        for run in 1 2 3; do
            crash_tick
            [[ "$(raw_phase)" == rolled_back* ]] && break
        done
        [[ "$(raw_phase)" == "rolled_back (not reported yet)" ]] || { echo "The boot guard did not roll back within three runs." >&2; exit 1; }
        grep -q "could not start, so the update was rolled back" "/output/crash-tick-$KOMA_DB.err"
        printf "core-update: [%s] the boot guard rolled back on run %s: %s\n" "$KOMA_DB" "$run" "$(cat "/output/crash-tick-$KOMA_DB.err")"
        tick
        check rolled-back "$KOMA_GOOD" guard
        check same-data "/output/before-crash-$KOMA_DB.json"
        [[ "$(serves)" == *200* ]] || { echo "The site does not answer after the boot guard rolled back." >&2; exit 1; }
        printf "core-update: [%s] after the boot guard rolled back the site answers %s\n" "$KOMA_DB" "$(serves)"
        intact "$KOMA_GOOD"
    '
    [[ "$(tr -d '\n' < "$OUTPUT_ROOT/sites-$db/komaengine/VERSION")" == "$GOOD_VERSION" ]]
    [[ -d "$OUTPUT_ROOT/sites-$db/komaengine.failed-$CRASH_VERSION" && ! -e "$OUTPUT_ROOT/sites-$db/komaengine.previous-$GOOD_VERSION" ]]
    printf 'core-update: [%s] %s runs again; %s is kept as komaengine.failed-%s\n' "$db" "$GOOD_VERSION" "$CRASH_VERSION" "$CRASH_VERSION"

    # 4. A package changed after signing: the manifest verifies, the download does not.
    cp "$fourth_zip" "$TAMPERED_ZIP"
    publish "$TAMPERED_ZIP" "$TAMPERED_VERSION" "$GOOD_VERSION" 4
    printf 'X' | dd of="$TAMPERED_ZIP" bs=1 seek=4096 count=1 conv=notrunc 2>/dev/null
    site "$db" '
        art schedule:run >/dev/null
        check request
        check fingerprint "/output/before-tampered-$KOMA_DB.json"
        tick
        check failed "$KOMA_GOOD" "SHA-256"
        check same-data "/output/before-tampered-$KOMA_DB.json"
        [[ ! -e "$APP.next-$KOMA_TAMPERED" ]]
        [[ "$(serves)" == *200* ]] || { echo "The site does not answer after the refused download." >&2; exit 1; }
        intact "$KOMA_GOOD"
    '

    # 5. A manifest past its expiry: Check now refuses it, and nothing is requested.
    publish "$EXPIRED_ZIP" "$TAMPERED_VERSION" "$GOOD_VERSION" 5 "$(date -u -v-40d +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || date -u -d '40 days ago' +%Y-%m-%dT%H:%M:%SZ)"
    site "$db" '
        check refused 4 "expired"
        art schedule:run >/dev/null
        [[ "$(raw_phase)" == failed ]]
        intact "$KOMA_GOOD"
    '
}

for db in "${DATABASES[@]}"; do
    flow "$db"
done

if [[ "$MEDIA" == bucket ]]; then
    printf 'Self-update smoke passed on %s with media in a bucket: %s → %s and %s rolled back, with every object, the marker, and the binding unchanged.\n' \
        "${DATABASES[*]}" "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION"
else
    printf 'Self-update smoke passed on %s: %s → %s; %s rolled back; %s, which cannot start, rolled back by the boot guard; %s, changed after signing, refused; and an expired manifest refused.\n' \
        "${DATABASES[*]}" "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION" "$CRASH_VERSION" "$TAMPERED_VERSION"
fi
