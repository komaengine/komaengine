#!/usr/bin/env bash

# Update now in a browser (C6), offline, on a flat-file SQLite install.
#
# Builds the release ZIP of KOMA_TEST_SOURCE_COMMIT (version X.Y.Z), of a
# successor that only raises the patch version (X.Y.Z+1), and of a second
# (X.Y.Z+2) whose new migration fails. Signed update.json files are served as
# https://komaengine.com/ on a private Docker network with a throwaway CA and
# key. For each browser project (Chromium at desktop and phone size by
# default; repeat --project to choose), a fresh install is served by PHP's
# built-in server with `schedule:run` every five seconds standing in for
# cron, and tests/Browser/update/core-update.spec.js clicks Check now and
# Update now to Z+1 and follows the page to done, then does the same for Z+2
# and follows it to the rollback. Screenshots, axe results, and layout checks
# are kept in KOMA_BROWSER_ARTIFACT_ROOT (default
# storage/framework/testing/core-update-browser/<run>). The network,
# containers, volume, and images are removed.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
OUTPUT_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-core-update-browser.XXXXXX")"
SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
RUN="$RANDOM-$$"
BUILDER_IMAGE="koma-core-update-browser-builder-$RUN:local"
RUNNER_IMAGE="koma-core-update-browser-runner-$RUN:local"
NETWORK="koma-core-update-browser-$RUN"
FEED="koma-core-update-browser-feed-$RUN"
SITE_PREFIX="koma-core-update-browser-site-$RUN"
BUILD_CACHE="koma-core-update-browser-cache-$RUN"
ARTIFACT_ROOT="${KOMA_BROWSER_ARTIFACT_ROOT:-$ROOT/storage/framework/testing/core-update-browser/$RUN}"
ADMIN_EMAIL='process-owner@koma.test'
ADMIN_PASSWORD='correct-horse-process'
PROJECTS=()

while [[ $# -gt 0 ]]; do
    case "$1" in
        --project) PROJECTS+=("${2:-}"); shift 2 ;;
        *) printf 'Unknown argument: %s\n' "$1" >&2; exit 2 ;;
    esac
done
[[ ${#PROJECTS[@]} -gt 0 ]] || PROJECTS=(chromium-desktop chromium-phone)

if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo "KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit." >&2
    exit 2
fi

cleanup() {
    for project in "${PROJECTS[@]}"; do
        docker rm -f "$SITE_PREFIX-$project" >/dev/null 2>&1 || true
    done
    docker rm -f "$FEED" >/dev/null 2>&1 || true
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    # Files the containers wrote as root, removed while the image is there.
    docker run --rm --volume "$OUTPUT_ROOT:/output" "$BUILDER_IMAGE" sh -c 'rm -rf /output/* /output/.[!.]*' >/dev/null 2>&1 || true
    docker image rm "$BUILDER_IMAGE" "$RUNNER_IMAGE" >/dev/null 2>&1 || true
    docker volume rm "$BUILD_CACHE" >/dev/null 2>&1 || true
    rm -rf "$OUTPUT_ROOT"
}
trap cleanup EXIT

FROM_VERSION="$(git -C "$ROOT" show "$SOURCE_COMMIT:VERSION" | tr -d '\r\n')"
IFS=. read -r major minor patch <<< "$FROM_VERSION"
GOOD_VERSION="$major.$minor.$((patch + 1))"
BAD_VERSION="$major.$minor.$((patch + 2))"

# The successors, each its own commit on top of the selected one.
SUCCESSOR_REPO="$OUTPUT_ROOT/successor-repo"
git clone -q --no-checkout "$ROOT" "$SUCCESSOR_REPO"
git -C "$SUCCESSOR_REPO" -c advice.detachedHead=false checkout -q --detach "$SOURCE_COMMIT"
commit() {
    GIT_AUTHOR_DATE='2026-11-30T03:00:00Z' GIT_COMMITTER_DATE='2026-11-30T03:00:00Z' \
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

        throw new RuntimeException('The update smoke migration fails on purpose.');
    }
};
PHP
git -C "$SUCCESSOR_REPO" add VERSION database/migrations/2099_01_01_000000_fail_for_update_smoke.php
BAD_COMMIT="$(commit "Fixture successor $BAD_VERSION with a failing migration")"

docker build --quiet \
    --file "$ROOT/tests/Release/flatfile-builder.Dockerfile" \
    --tag "$BUILDER_IMAGE" \
    "$ROOT" >/dev/null

build() {
    local repo="$1" commit="$2" output="$3"
    mkdir -p "$output"
    docker run --rm \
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
[[ -d "$base_directory" && -f "$good_zip" && -f "$bad_zip" ]] || { echo "The builds did not report their outputs." >&2; exit 1; }
printf 'core-update-browser: built %s, %s, and %s (its migration fails)\n' "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION"

# The signed feed, served as komaengine.com with a throwaway CA and key.
FEED_SITE="$OUTPUT_ROOT/feed/site"
TLS="$OUTPUT_ROOT/feed/tls"
KEYS="$OUTPUT_ROOT/feed/keys"
mkdir -p "$FEED_SITE/releases" "$FEED_SITE/downloads" "$TLS"
mkdir -m 0700 "$KEYS"
openssl req -x509 -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$TLS/ca.key" \
    -subj '/CN=KomaEngine update browser smoke CA' -days 2 -out "$TLS/ca.pem" 2>/dev/null
openssl req -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$TLS/site.key" \
    -subj '/CN=komaengine.com' -out "$TLS/site.csr" 2>/dev/null
printf 'subjectAltName=DNS:komaengine.com\nextendedKeyUsage=serverAuth\n' > "$TLS/ext"
openssl x509 -req -in "$TLS/site.csr" -CA "$TLS/ca.pem" -CAkey "$TLS/ca.key" \
    -CAcreateserial -days 2 -extfile "$TLS/ext" -out "$TLS/site.pem" 2>/dev/null
rm -f "$TLS/ca.key"
chmod 644 "$TLS/site.pem" "$TLS/site.key" "$TLS/ca.pem"
"$ROOT/scripts/release/koma-sign.sh" keygen "$KEYS/update.key" > "$OUTPUT_ROOT/feed/keygen.txt"
TEST_KEY="$(sed -n 's/^key_id: //p' "$OUTPUT_ROOT/feed/keygen.txt"):$(sed -n 's/^public_key: //p' "$OUTPUT_ROOT/feed/keygen.txt")"
cp "$good_zip" "$bad_zip" "$FEED_SITE/downloads/"
SERIAL=0

publish() {
    local zip="$1" version="$2" min_from="$3"
    SERIAL=$((SERIAL + 1))
    rm -f "$FEED_SITE/releases/update.json" "$FEED_SITE/releases/update.json.sig"
    "$ROOT/scripts/release/write-update-manifest.sh" --zip "$zip" --version "$version" \
        --min-from "$min_from" --release-url "https://github.com/komaengine/komaengine/releases/tag/v$version" \
        --serial "$SERIAL" --output "$FEED_SITE/releases/update.json" >/dev/null
    "$ROOT/scripts/release/koma-sign.sh" sign "$KEYS/update.key" "$FEED_SITE/releases/update.json" >/dev/null
    chmod -R a+rX "$FEED_SITE"
}

docker network create "$NETWORK" >/dev/null
docker run --detach --name "$FEED" --network "$NETWORK" --network-alias komaengine.com \
    --volume "$FEED_SITE:/site:ro" --volume "$TLS:/ca:ro" \
    --volume "$ROOT/tests/Browser/support/directory-server.php:/support/directory-server.php:ro" \
    "$BUILDER_IMAGE" php /support/directory-server.php >/dev/null

# The browser runner, as tests/Release/browser-qa-smoke.sh builds it.
mkdir -p "$OUTPUT_ROOT/runner-context/tests"
cp "$ROOT/package.json" "$ROOT/package-lock.json" "$ROOT/playwright.config.js" "$OUTPUT_ROOT/runner-context/"
cp -R "$ROOT/tests/Browser" "$OUTPUT_ROOT/runner-context/tests/Browser"
docker build --quiet --file "$OUTPUT_ROOT/runner-context/tests/Browser/Dockerfile" --tag "$RUNNER_IMAGE" \
    "$OUTPUT_ROOT/runner-context" >/dev/null
mkdir -p "$ARTIFACT_ROOT"

# One site per project: a fresh install served by PHP's built-in server,
# with schedule:run every five seconds in place of cron.
start_site() {
    local project="$1" app="/output/sites-$1/komaengine"
    mkdir -p "$OUTPUT_ROOT/sites-$project"
    cp -R "$base_directory" "$OUTPUT_ROOT/sites-$project/komaengine"
    docker run --detach --name "$SITE_PREFIX-$project" \
        --network "$NETWORK" --network-alias "site-$project" \
        --env APP_ENV=staging \
        --env APP_DEBUG=false \
        --env "APP_KEY=base64:$(openssl rand -base64 32)" \
        --env "APP_URL=http://site-$project:8099" \
        --env DB_CONNECTION=sqlite \
        --env "DB_DATABASE=$app/database/database.sqlite" \
        --env CACHE_STORE=file \
        --env SESSION_DRIVER=file \
        --env QUEUE_CONNECTION=sync \
        --env INSTALLER_ENVIRONMENT_MODE=process \
        --env INSTALLER_WRITE_ENV=false \
        --env INSTALLER_WRITE_ROBOTS=false \
        --env MEDIA_DISK_DRIVER=local \
        --env PHP_CLI_SERVER_WORKERS=4 \
        --env "KOMA_TRUST_TEST_KEYS=$TEST_KEY" \
        --env "KOMA_APP_ROOT=$app" \
        --volume "$ROOT:/workspace:ro" \
        --volume "$TLS/ca.pem:/usr/local/share/ca-certificates/koma-update-smoke-ca.crt:ro" \
        --volume "$OUTPUT_ROOT:/output" \
        --workdir /output \
        "$BUILDER_IMAGE" \
        bash -lc '
            set -euo pipefail
            update-ca-certificates >/dev/null 2>&1
            APP="$KOMA_APP_ROOT"
            mkdir -p "$APP/database" && touch "$APP/database/database.sqlite"
            touch "$APP/.env" && chmod 600 "$APP/.env"
            (cd "$APP" && php /workspace/tests/Release/support/install-database.php >/dev/null)
            (while true; do (cd "$APP" && php artisan schedule:run >>/output/cron-'"$project"'.log 2>&1) || true; sleep 5; done) &
            exec php -S 0.0.0.0:8099 -t "$APP/public" /workspace/tests/Release/support/flatfile-router.php
        ' >/dev/null
    for _ in $(seq 1 60); do
        docker exec "$SITE_PREFIX-$project" php -r 'exit(@file_get_contents("http://127.0.0.1:8099/up") === false ? 1 : 0);' 2>/dev/null && return 0
        sleep 1
    done
    docker logs "$SITE_PREFIX-$project" >&2 || true
    echo "The $project site did not start." >&2
    exit 1
}

browse() {
    local project="$1" version="$2" expectation="$3"
    docker run --rm --init --ipc=host \
        --network "$NETWORK" \
        --env "KOMA_BROWSER_BASE_URL=http://site-$project:8099" \
        --env "KOMA_BROWSER_ADMIN_EMAIL=$ADMIN_EMAIL" \
        --env "KOMA_BROWSER_ADMIN_PASSWORD=$ADMIN_PASSWORD" \
        --env "KOMA_BROWSER_UPDATE_TO=$version" \
        --env "KOMA_BROWSER_UPDATE_EXPECT=$expectation" \
        --env "KOMA_BROWSER_OUTPUT_DIR=/artifacts/$project-$expectation" \
        --volume "$ARTIFACT_ROOT:/artifacts" \
        "$RUNNER_IMAGE" \
        tests/Browser/update/core-update.spec.js --project "$project"
}

site_version() { tr -d '\n' < "$OUTPUT_ROOT/sites-$1/komaengine/VERSION"; }

for project in "${PROJECTS[@]}"; do
    start_site "$project"
    printf 'core-update-browser: [%s] %s is installed and served\n' "$project" "$FROM_VERSION"

    publish "$good_zip" "$GOOD_VERSION" "$FROM_VERSION"
    browse "$project" "$GOOD_VERSION" done
    [[ "$(site_version "$project")" == "$GOOD_VERSION" && -d "$OUTPUT_ROOT/sites-$project/komaengine.previous-$FROM_VERSION" ]]
    printf 'core-update-browser: [%s] Update now took the site to %s; the page followed it to done\n' "$project" "$GOOD_VERSION"

    publish "$bad_zip" "$BAD_VERSION" "$GOOD_VERSION"
    browse "$project" "$BAD_VERSION" rolled_back
    [[ "$(site_version "$project")" == "$GOOD_VERSION" && -d "$OUTPUT_ROOT/sites-$project/komaengine.failed-$BAD_VERSION" ]]
    printf 'core-update-browser: [%s] Update now to %s rolled back to %s; the page followed it\n' "$project" "$BAD_VERSION" "$GOOD_VERSION"

    docker rm -f "$SITE_PREFIX-$project" >/dev/null
done

printf 'Update now browser smoke passed for %s → %s and the %s rollback in %s; artifacts in %s\n' \
    "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION" "${PROJECTS[*]}" "$ARTIFACT_ROOT"
