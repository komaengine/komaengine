#!/usr/bin/env bash

# The plugin and theme directory end to end (X1–X3, T1), offline:
#
#   tests/Release/extension-directory-smoke.sh [--docker]
#
# Packages a fixture plugin (1.0.0, then 1.1.0), a theme, and a plugin no
# index lists with scripts/release/package-extension.sh from exact commits of
# a throwaway repository, writes indexes with write-directory-index.sh, signs
# them with a key made for the run, and serves them as https://komaengine.com/
# with a throwaway CA on a private Docker network. Then, on a flat-file
# install of KOMA_TEST_SOURCE_COMMIT's release ZIP (APP_ENV=staging with
# KOMA_TRUST_TEST_KEYS), or with --docker on that commit's Docker image in a
# Compose project of its own (production, with the run's key added by a
# QA-only plugin, never the maintainer stack's volumes), it:
#
#   1. installs the plugin and the theme with koma:extension:install;
#   2. publishes a newer index and updates the plugin to 1.1.0 with
#      koma:extension:list --updates and koma:extension:update;
#   3. signs in as the administrator in a browser and uploads the unlisted
#      plugin through Plugins → Upload, which installs it as "Uploaded — not
#      verified", and sees the Plugins list label both;
#   4. with --docker, enables the plugin, recreates every container
#      (up -d --force-recreate), and checks that the installs are still there
#      and that the worker boots the plugin;
#   5. deletes the theme and the uploaded plugin with koma:extension:delete.
#
# Everything it made is removed.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MODE=flatfile
case "${1:-}" in
    '') ;;
    --docker) MODE=docker ;;
    *) printf 'Usage: %s [--docker]\n' "$0" >&2; exit 2 ;;
esac
# This smoke names its own images; a published image in the shell must not reach Compose.
unset KOMA_APP_IMAGE
OUTPUT_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-extension-directory.XXXXXX")"
SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
RUN="$RANDOM-$$"
BUILDER_IMAGE="koma-extdir-builder-$RUN:local"
RUNNER_IMAGE="koma-extdir-runner-$RUN:local"
APP_IMAGE="koma-extdir-app-$RUN:local"
QA_IMAGE="koma-extdir-qa-$RUN:local"
NETWORK="koma-extdir-$RUN"
PROJECT="koma-extdir-$RUN"
FEED="koma-extdir-feed-$RUN"
SITE="koma-extdir-site-$RUN"
BUILD_CACHE="koma-extdir-cache-$RUN"
ENV_FILE="$OUTPUT_ROOT/koma.docker.env"
ARTIFACT_ROOT="${KOMA_BROWSER_ARTIFACT_ROOT:-$ROOT/storage/framework/testing/extension-directory/$RUN}"
ADMIN_EMAIL='process-owner@koma.test'
ADMIN_PASSWORD='correct-horse-process'
APP_KEY_VALUE="base64:$(openssl rand -base64 32)"

if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo "KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit." >&2
    exit 2
fi

cleanup() {
    docker rm -f "$FEED" "$SITE" >/dev/null 2>&1 || true
    if [[ -f "$ENV_FILE" ]]; then
        docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$ROOT/docker-compose.yml" down -v --remove-orphans >/dev/null 2>&1 || true
    fi
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    # Files the containers wrote as root, removed while the image is there.
    docker run --rm --volume "$OUTPUT_ROOT:/output" "$BUILDER_IMAGE" sh -c 'rm -rf /output/* /output/.[!.]*' >/dev/null 2>&1 || true
    docker image rm "$BUILDER_IMAGE" "$RUNNER_IMAGE" "$APP_IMAGE" "$QA_IMAGE" >/dev/null 2>&1 || true
    docker volume rm "$BUILD_CACHE" >/dev/null 2>&1 || true
    rm -rf "$OUTPUT_ROOT"
}
trap cleanup EXIT

say() { printf 'extension-directory: [%s] %s\n' "$MODE" "$*"; }
# art, support, and compose are defined below for the chosen mode.
row() { art koma:extension:list "${@:3}" | tr -s ' ' | grep -E "^\| $1 \| $2 \|" || true; }
# A step's output is shown only when it fails, with what the extensions list says then.
step() {
    local output
    if ! output="$("$@" 2>&1)"; then
        printf '%s\n' "$output" >&2
        art koma:extension:list >&2 || true
        echo "This step failed: $*" >&2
        exit 1
    fi
}
expect_row() {
    local found
    found="$(row "$1" "$2" "${@:4}")"
    [[ "$found" == *"$3"* ]] || { printf 'Expected %s %s to show "%s", found: %s\n' "$1" "$2" "$3" "${found:-nothing}" >&2; exit 1; }
}


docker build --quiet --file "$ROOT/tests/Release/flatfile-builder.Dockerfile" --tag "$BUILDER_IMAGE" "$ROOT" >/dev/null

# The packages, each from an exact commit of a throwaway repository.
DIRECTORY="$OUTPUT_ROOT/directory"
REPO="$DIRECTORY/repo"
mkdir -p "$DIRECTORY/tls" "$DIRECTORY/site/directory" "$DIRECTORY/site/downloads" "$DIRECTORY/packages" \
    "$REPO/extensions/plugins" "$REPO/extensions/themes"
mkdir -m 0700 "$DIRECTORY/keys"
cp -R "$ROOT/tests/Browser/support/directory/qa-reading-note" "$REPO/extensions/plugins/"
cp -R "$ROOT/tests/Browser/support/directory/qa-paper" "$REPO/extensions/themes/"
mkdir -p "$REPO/extensions/plugins/qa-upload-note"
cat > "$REPO/extensions/plugins/qa-upload-note/plugin.json" <<'JSON'
{
    "name": "QA Upload Note",
    "slug": "qa-upload-note",
    "version": "1.0.0",
    "description": "Release smoke fixture that no directory lists: installed by upload.",
    "author": "KomaEngine",
    "requires": {
        "koma": "1.0.0"
    },
    "class": "KomaQa\\UploadNote\\QaUploadNotePlugin",
    "entry": "qa-upload-note.php"
}
JSON
cat > "$REPO/extensions/plugins/qa-upload-note/qa-upload-note.php" <<'PHP'
<?php

namespace KomaQa\UploadNote;

use App\Engine\Plugins\Contracts\Plugin;

/** Release smoke fixture installed by upload; it adds nothing. */
class QaUploadNotePlugin implements Plugin
{
    public function register(): void {}

    public function boot(): void {}
}
PHP
repo_commit() {
    git -C "$REPO" add -A
    GIT_AUTHOR_DATE="$1" GIT_COMMITTER_DATE="$1" git -C "$REPO" -c user.name='Release smoke' \
        -c user.email='release-smoke@example.invalid' -c commit.gpgsign=false commit -q -m "$2"
    git -C "$REPO" rev-parse HEAD
}
package() {
    "$ROOT/scripts/release/package-extension.sh" --repository "$REPO" --source-ref "$1" \
        --path "$2" --output "$DIRECTORY/packages" >/dev/null
}
git -C "$REPO" init -q
first="$(repo_commit 2026-11-30T03:00:00Z 'Directory fixtures 1.0.0')"
package "$first" extensions/plugins/qa-reading-note
package "$first" extensions/themes/qa-paper
package "$first" extensions/plugins/qa-upload-note
sed -i.bak 's/"version": "1.0.0"/"version": "1.1.0"/' "$REPO/extensions/plugins/qa-reading-note/plugin.json"
rm -f "$REPO/extensions/plugins/qa-reading-note/plugin.json.bak"
second="$(repo_commit 2026-11-30T04:00:00Z 'QA Reading Note 1.1.0')"
package "$second" extensions/plugins/qa-reading-note
cp "$ROOT/tests/Browser/support/directory/qa-paper-1.0.0-preview.png" "$DIRECTORY/packages/"
say "packaged qa-reading-note 1.0.0 and 1.1.0, qa-paper 1.0.0, and the unlisted qa-upload-note 1.0.0"

# Indexes signed with a key made for the run, served as komaengine.com.
openssl req -x509 -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$DIRECTORY/tls/ca.key" \
    -subj '/CN=KomaEngine directory smoke CA' -days 2 -out "$DIRECTORY/tls/ca.pem" 2>/dev/null
openssl req -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$DIRECTORY/tls/site.key" \
    -subj '/CN=komaengine.com' -out "$DIRECTORY/tls/site.csr" 2>/dev/null
printf 'subjectAltName=DNS:komaengine.com\nextendedKeyUsage=serverAuth\n' > "$DIRECTORY/tls/ext"
openssl x509 -req -in "$DIRECTORY/tls/site.csr" -CA "$DIRECTORY/tls/ca.pem" -CAkey "$DIRECTORY/tls/ca.key" \
    -CAcreateserial -days 2 -extfile "$DIRECTORY/tls/ext" -out "$DIRECTORY/tls/site.pem" 2>/dev/null
rm -f "$DIRECTORY/tls/ca.key"
chmod 644 "$DIRECTORY/tls/site.pem" "$DIRECTORY/tls/site.key" "$DIRECTORY/tls/ca.pem"
"$ROOT/scripts/release/koma-sign.sh" keygen "$DIRECTORY/keys/directory.key" > "$DIRECTORY/keygen.txt"
KEY_ID="$(sed -n 's/^key_id: //p' "$DIRECTORY/keygen.txt")"
PUBLIC_KEY="$(sed -n 's/^public_key: //p' "$DIRECTORY/keygen.txt")"
cp "$DIRECTORY"/packages/*.zip "$DIRECTORY/packages/qa-paper-1.0.0-preview.png" "$DIRECTORY/site/downloads/"

publish_index() {
    local plugin_version="$1" serial="$2"
    printf '%s\n' '{"packages": [' \
        "{\"type\": \"plugin\", \"slug\": \"qa-reading-note\", \"version\": \"$plugin_version\", \"homepage\": \"https://komaengine.com/\"}," \
        '{"type": "theme", "slug": "qa-paper", "version": "1.0.0", "homepage": "https://komaengine.com/", "preview": "qa-paper-1.0.0-preview.png"}' \
        ']}' > "$DIRECTORY/directory.json"
    rm -f "$DIRECTORY/index.json" "$DIRECTORY/index.json.sig"
    "$ROOT/scripts/release/write-directory-index.sh" --source "$DIRECTORY/directory.json" \
        --packages "$DIRECTORY/packages" --serial "$serial" --output "$DIRECTORY/index.json" >/dev/null
    "$ROOT/scripts/release/koma-sign.sh" sign "$DIRECTORY/keys/directory.key" "$DIRECTORY/index.json" >/dev/null
    cp "$DIRECTORY/index.json" "$DIRECTORY/index.json.sig" "$DIRECTORY/site/directory/"
    chmod -R a+rX "$DIRECTORY/site"
}
publish_index 1.0.0 1

# The browser runner, as tests/Release/browser-qa-smoke.sh builds it.
mkdir -p "$OUTPUT_ROOT/runner-context/tests"
cp "$ROOT/package.json" "$ROOT/package-lock.json" "$ROOT/playwright.config.js" "$OUTPUT_ROOT/runner-context/"
cp -R "$ROOT/tests/Browser" "$OUTPUT_ROOT/runner-context/tests/Browser"
docker build --quiet --file "$OUTPUT_ROOT/runner-context/tests/Browser/Dockerfile" --tag "$RUNNER_IMAGE" \
    "$OUTPUT_ROOT/runner-context" >/dev/null
mkdir -p "$ARTIFACT_ROOT"

feed() {
    docker run --detach --name "$FEED" --network "$1" --network-alias komaengine.com \
        --volume "$DIRECTORY/site:/site:ro" --volume "$DIRECTORY/tls:/ca:ro" \
        --volume "$ROOT/tests/Browser/support/directory-server.php:/support/directory-server.php:ro" \
        "$BUILDER_IMAGE" php /support/directory-server.php >/dev/null
}

if [[ "$MODE" == flatfile ]]; then
    mkdir -p "$OUTPUT_ROOT/build"
    docker run --rm \
        --env KOMA_SOURCE_REF="$SOURCE_COMMIT" \
        --env GIT_CONFIG_COUNT=1 --env GIT_CONFIG_KEY_0=safe.directory --env GIT_CONFIG_VALUE_0=/workspace \
        --env COMPOSER_CACHE_DIR=/build-cache/composer --env COMPOSER_MAX_PARALLEL_HTTP --env npm_config_cache=/build-cache/npm \
        --volume "$BUILD_CACHE:/build-cache" --volume "$ROOT:/workspace:ro" --volume "$OUTPUT_ROOT/build:/output" \
        --workdir /workspace "$BUILDER_IMAGE" bash -lc 'scripts/build-flatfile.sh /output' > "$OUTPUT_ROOT/build.log"
    built="$(sed -n 's/^DIRECTORY=//p' "$OUTPUT_ROOT/build.log" | tail -n 1)"
    mkdir -p "$OUTPUT_ROOT/site"
    cp -R "$OUTPUT_ROOT/build/$(basename "$built")" "$OUTPUT_ROOT/site/komaengine"
    say "built and unpacked the release ZIP of ${SOURCE_COMMIT:0:12}"

    docker network create "$NETWORK" >/dev/null
    feed "$NETWORK"
    APP=/output/site/komaengine
    docker run --detach --name "$SITE" --network "$NETWORK" --network-alias site \
        --env APP_ENV=staging --env APP_DEBUG=false --env "APP_KEY=$APP_KEY_VALUE" --env APP_URL=http://site:8099 \
        --env DB_CONNECTION=sqlite --env "DB_DATABASE=$APP/database/database.sqlite" \
        --env CACHE_STORE=file --env SESSION_DRIVER=file --env QUEUE_CONNECTION=sync \
        --env INSTALLER_ENVIRONMENT_MODE=process --env INSTALLER_WRITE_ENV=false --env INSTALLER_WRITE_ROBOTS=false \
        --env MEDIA_DISK_DRIVER=local --env PHP_CLI_SERVER_WORKERS=4 \
        --env "KOMA_TRUST_TEST_KEYS=$KEY_ID:$PUBLIC_KEY" --env "KOMA_APP_ROOT=$APP" \
        --volume "$ROOT:/workspace:ro" \
        --volume "$DIRECTORY/tls/ca.pem:/usr/local/share/ca-certificates/koma-directory-smoke-ca.crt:ro" \
        --volume "$OUTPUT_ROOT:/output" --workdir /output "$BUILDER_IMAGE" \
        bash -lc '
            set -euo pipefail
            # Root trusts the CA; the site, like a hosting account, runs as
            # www-data, which the extension commands insist on.
            update-ca-certificates >/dev/null 2>&1
            mkdir -p "$KOMA_APP_ROOT/database" && touch "$KOMA_APP_ROOT/database/database.sqlite" "$KOMA_APP_ROOT/.env"
            chmod -R a+rwX "$KOMA_APP_ROOT"
            (cd "$KOMA_APP_ROOT" && runuser -u www-data -- php /workspace/tests/Release/support/install-database.php >/dev/null)
            exec runuser -u www-data -- php -S 0.0.0.0:8099 -t "$KOMA_APP_ROOT/public" /workspace/tests/Release/support/flatfile-router.php
        ' >/dev/null
    for _ in $(seq 1 90); do
        docker exec "$SITE" php -r 'exit(@file_get_contents("http://127.0.0.1:8099/up") === false ? 1 : 0);' 2>/dev/null && break
        sleep 1
    done
    art() { docker exec --user www-data "$SITE" bash -c 'cd "$KOMA_APP_ROOT" && php artisan "$@"' artisan "$@"; }
    support() { docker exec --user www-data "$SITE" bash -c 'cd "$KOMA_APP_ROOT" && php /workspace/tests/Release/support/extension-directory.php "$@"' support "$@"; }
    BASE_URL=http://site:8099
    say "installed on SQLite and served on the run's network, with the run's key trusted (APP_ENV=staging)"
else
    # The exact image, then a QA layer with the run's CA and the plugin that
    # pins its key, as tests/Release/browser-qa-smoke.sh does.
    mkdir -p "$OUTPUT_ROOT/source"
    git -C "$ROOT" archive "$SOURCE_COMMIT" | tar -x -C "$OUTPUT_ROOT/source"
    VERSION="$(tr -d '\r\n' < "$OUTPUT_ROOT/source/VERSION")"
    docker build --quiet --tag "$APP_IMAGE" \
        --build-arg "KOMA_RELEASE_VERSION=$VERSION" --build-arg "KOMA_RELEASE_COMMIT=$SOURCE_COMMIT" \
        --build-arg KOMA_RELEASE_DIRTY=false --build-arg "KOMA_RELEASE_BUILD_ID=$VERSION+${SOURCE_COMMIT:0:12}" \
        --build-arg KOMA_TRUSTED_BUILD=true "$OUTPUT_ROOT/source" >/dev/null
    mkdir -p "$OUTPUT_ROOT/qa-context/plugins"
    cp -R "$ROOT/tests/Browser/support/plugins/qa-directory-trust" "$OUTPUT_ROOT/qa-context/plugins/"
    printf '{"key_id": "%s", "public_key": "%s"}\n' "$KEY_ID" "$PUBLIC_KEY" > "$OUTPUT_ROOT/qa-context/plugins/qa-directory-trust/trusted-key.json"
    cp "$DIRECTORY/tls/ca.pem" "$OUTPUT_ROOT/qa-context/koma-directory-smoke-ca.crt"
    docker build --quiet --tag "$QA_IMAGE" --file - "$OUTPUT_ROOT/qa-context" >/dev/null <<DOCKERFILE
FROM $APP_IMAGE
COPY plugins/ /var/www/html/plugins/
COPY koma-directory-smoke-ca.crt /usr/local/share/ca-certificates/koma-directory-smoke-ca.crt
RUN update-ca-certificates >/dev/null
DOCKERFILE
    say "built the Docker image of ${SOURCE_COMMIT:0:12} and its QA layer"

    PORT="$(( 20000 + RANDOM % 20000 ))"
    umask 077
    cat > "$ENV_FILE" <<EOF
KOMA_APP_IMAGE=$QA_IMAGE
KOMA_APP_NAME=KomaEngine directory smoke
KOMA_APP_URL=http://host.docker.internal:$PORT
KOMA_APP_PORT=$PORT
KOMA_APP_KEY=$APP_KEY_VALUE
KOMA_DB_DATABASE=komaengine
KOMA_DB_USERNAME=koma
KOMA_DB_PASSWORD=koma-db-$RUN
KOMA_DB_ROOT_PASSWORD=koma-root-$RUN
KOMA_SESSION_SECURE_COOKIE=false
KOMA_LOG_LEVEL=info
KOMA_DB_QUEUE_RETRY_AFTER=3660
KOMA_QUEUE_WORKER_TIMEOUT=3600
EOF
    umask 022
    compose() { docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$ROOT/docker-compose.yml" "$@"; }
    step compose up -d --no-build --wait app worker
    feed "${PROJECT}_default"
    for container in app worker; do
        step compose cp "$ROOT/tests/Release/support/install-database.php" "$container:/tmp/install-database.php"
        step compose cp "$ROOT/tests/Release/support/extension-directory.php" "$container:/tmp/extension-directory.php"
    done
    compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html APP_URL="http://host.docker.internal:$PORT" php /tmp/install-database.php >/dev/null
    art() { compose exec -T app gosu www-data php artisan "$@"; }
    support() { compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html php /tmp/extension-directory.php "$@"; }
    step support enable qa-directory-trust
    BASE_URL="http://host.docker.internal:$PORT"
    say "installed on MariaDB in Compose project $PROJECT (production), with the run's key pinned by a QA plugin"
fi

# 1. Install from the signed directory.
step art koma:extension:install plugin qa-reading-note
step art koma:extension:install theme qa-paper
expect_row plugin qa-reading-note '| 1.0.0 | installed | disabled |'
expect_row theme qa-paper '| 1.0.0 | installed |'
say "installed qa-reading-note 1.0.0 (disabled until enabled) and qa-paper 1.0.0 from the directory"

# 2. A newer index; update.
publish_index 1.1.0 2
expect_row plugin qa-reading-note '| 1.0.0 | installed | disabled | 1.1.0 |' --updates
step art koma:extension:update plugin qa-reading-note
expect_row plugin qa-reading-note '| 1.1.0 | installed | disabled |'
say "koma:extension:list --updates offered 1.1.0, and koma:extension:update installed it"

# 3. Upload an unlisted plugin in a browser, as the administrator.
docker run --rm --init --ipc=host \
    $([[ "$MODE" == flatfile ]] && printf -- '--network %s' "$NETWORK" || printf -- '--add-host=host.docker.internal:host-gateway') \
    --env "KOMA_BROWSER_BASE_URL=$BASE_URL" \
    --env "KOMA_BROWSER_ADMIN_EMAIL=$ADMIN_EMAIL" --env "KOMA_BROWSER_ADMIN_PASSWORD=$ADMIN_PASSWORD" \
    --env KOMA_BROWSER_UPLOAD_ZIP=/packages/qa-upload-note-1.0.0.zip \
    --env "KOMA_BROWSER_OUTPUT_DIR=/artifacts/$MODE" \
    --volume "$DIRECTORY/packages:/packages:ro" --volume "$ARTIFACT_ROOT:/artifacts" \
    "$RUNNER_IMAGE" tests/Browser/extensions/directory-upload.spec.js --project chromium-desktop
expect_row plugin qa-upload-note '| 1.0.0 | installed | disabled |'
say "uploaded qa-upload-note in the browser: installed as \"Uploaded — not verified\", listed beside qa-reading-note \"From the directory\""

# 4. Docker only: the installs outlive the containers, and the worker boots the plugin.
if [[ "$MODE" == docker ]]; then
    step support enable qa-reading-note
    step compose up -d --no-build --force-recreate --wait app worker
    for container in app worker; do
        step compose cp "$ROOT/tests/Release/support/extension-directory.php" "$container:/tmp/extension-directory.php"
    done
    expect_row plugin qa-reading-note '| 1.1.0 | installed | enabled |'
    expect_row theme qa-paper '| 1.0.0 | installed |'
    expect_row plugin qa-upload-note '| 1.0.0 | installed |'
    say "after up -d --force-recreate: qa-reading-note 1.1.0 (enabled), qa-paper, and qa-upload-note are still installed"
    compose exec -T worker gosu www-data env KOMA_APP_ROOT=/var/www/html php /tmp/extension-directory.php booted qa-reading-note
fi

# 5. Delete.
step art koma:extension:delete theme qa-paper
step art koma:extension:delete plugin qa-upload-note
[[ -z "$(row theme qa-paper)" && -z "$(row plugin qa-upload-note)" ]] || { echo "The deleted extensions are still listed." >&2; exit 1; }
expect_row plugin qa-reading-note '| 1.1.0 | installed |'
say "deleted qa-paper and qa-upload-note; qa-reading-note stays"

printf 'Extension directory smoke passed (%s): install, update, unverified upload, and delete%s.\n' "$MODE" \
    "$([[ "$MODE" == docker ]] && printf ', and the installs survived recreated containers with the worker booting the plugin')"
