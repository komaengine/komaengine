#!/usr/bin/env bash

# Premium Chapters from the signed directory, end to end and offline:
#
#   tests/Release/premium-chapters-smoke.sh [--docker]
#
# Packages extensions/plugins/premium-chapters from KOMA_TEST_SOURCE_COMMIT
# (default HEAD) with scripts/release/package-extension.sh, lists it in a
# directory index signed with a key made for the run, and serves it as
# https://komaengine.com/ with a throwaway CA on a private Docker network.
#
# Flat-file (that commit's release ZIP on SQLite, APP_ENV=staging with
# KOMA_TRUST_TEST_KEYS, on an internal network with no way out): a site
# runs the plugin from an old copy in plugins/premium-chapters with data in
# its tables; the directory install refuses while that bundled copy is there;
# the copy is removed and the plugin installed from the directory and
# enabled; its rows and settings are unchanged. Then its admin pages answer,
# a paid chapter is locked for a guest, reconcile says Stripe is not set up,
# a site backup holds the plugin, and the log shows no attempt to reach
# Stripe.
#
# --docker (that commit's image with a QA layer that pins the run's key, in a
# Compose project of its own on MariaDB, never the maintainer stack's
# volumes): installs, enables, and seeds it, checks the pages, recreates
# every container, finds it still installed and enabled with its rows, and
# shows the worker boots it; a site backup holds it.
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
unset KOMA_APP_IMAGE
OUTPUT_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-premium-chapters.XXXXXX")"
SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
RUN="$RANDOM-$$"
BUILDER_IMAGE="koma-premium-builder-$RUN:local"
APP_IMAGE="koma-premium-app-$RUN:local"
QA_IMAGE="koma-premium-qa-$RUN:local"
NETWORK="koma-premium-$RUN"
PROJECT="koma-premium-$RUN"
FEED="koma-premium-feed-$RUN"
SITE="koma-premium-site-$RUN"
BUILD_CACHE="koma-premium-cache-$RUN"
ENV_FILE="$OUTPUT_ROOT/koma.docker.env"
APP_KEY_VALUE="base64:$(openssl rand -base64 32)"
PACKAGE_PATH=extensions/plugins/premium-chapters

if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo "KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit." >&2
    exit 2
fi

cleanup() {
    docker rm -f -v "$FEED" "$SITE" >/dev/null 2>&1 || true
    if [[ -f "$ENV_FILE" ]]; then
        docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$ROOT/docker-compose.yml" down -v --remove-orphans >/dev/null 2>&1 || true
    fi
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    docker run --rm --volume "$OUTPUT_ROOT:/output" "$BUILDER_IMAGE" sh -c 'rm -rf /output/* /output/.[!.]*' >/dev/null 2>&1 || true
    docker image rm "$BUILDER_IMAGE" "$APP_IMAGE" "$QA_IMAGE" >/dev/null 2>&1 || true
    docker volume rm "$BUILD_CACHE" >/dev/null 2>&1 || true
    rm -rf "$OUTPUT_ROOT"
}
trap cleanup EXIT

say() { printf 'premium-chapters: [%s] %s\n' "$MODE" "$*"; }
step() {
    local output
    if ! output="$("$@" 2>&1)"; then
        printf '%s\n' "$output" >&2
        echo "This step failed: $*" >&2
        exit 1
    fi
    [[ -z "$output" ]] || printf '%s\n' "$output" | grep -E '^premium-chapters:' || true
}
# state FIELD: one field of `support state` as Python prints it.
field() { support state | python3 -I -c 'import json, sys; print(json.load(sys.stdin)[sys.argv[1]])' "$1"; }
expect() {
    local got
    got="$(field "$1")"
    [[ "$got" == "$2" ]] || { echo "Expected $1 to be [$2], found [$got]." >&2; support state >&2 || true; exit 1; }
}

docker build --quiet --file "$ROOT/tests/Release/flatfile-builder.Dockerfile" --tag "$BUILDER_IMAGE" "$ROOT" >/dev/null

# The package from the exact commit, and an index that lists it.
DIRECTORY="$OUTPUT_ROOT/directory"
mkdir -p "$DIRECTORY/tls" "$DIRECTORY/site/directory" "$DIRECTORY/site/downloads" "$DIRECTORY/packages"
mkdir -m 0700 "$DIRECTORY/keys"
"$ROOT/scripts/release/package-extension.sh" --source-ref "$SOURCE_COMMIT" --path "$PACKAGE_PATH" \
    --output "$DIRECTORY/packages" > "$DIRECTORY/package.json"
VERSION_PC="$(python3 -I -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$DIRECTORY/package.json")"
say "packaged Premium Chapters $VERSION_PC from ${SOURCE_COMMIT:0:12}"

openssl req -x509 -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$DIRECTORY/tls/ca.key" \
    -subj '/CN=KomaEngine Premium Chapters smoke CA' -days 2 -out "$DIRECTORY/tls/ca.pem" 2>/dev/null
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
cp "$DIRECTORY"/packages/*.zip "$DIRECTORY/site/downloads/"
printf '{"packages": [{"type": "plugin", "slug": "premium-chapters", "version": "%s", "homepage": "https://komaengine.com/"}]}\n' \
    "$VERSION_PC" > "$DIRECTORY/directory.json"
"$ROOT/scripts/release/write-directory-index.sh" --source "$DIRECTORY/directory.json" \
    --packages "$DIRECTORY/packages" --serial 1 --output "$DIRECTORY/index.json" >/dev/null
"$ROOT/scripts/release/koma-sign.sh" sign "$DIRECTORY/keys/directory.key" "$DIRECTORY/index.json" >/dev/null
rm -rf "$DIRECTORY/keys"
cp "$DIRECTORY/index.json" "$DIRECTORY/index.json.sig" "$DIRECTORY/site/directory/"
chmod -R a+rX "$DIRECTORY/site"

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
    # The old way: the plugin's folder copied into plugins/ by hand.
    git -C "$ROOT" archive "$SOURCE_COMMIT" "$PACKAGE_PATH" | tar -x -C "$OUTPUT_ROOT"
    mv "$OUTPUT_ROOT/$PACKAGE_PATH" "$OUTPUT_ROOT/site/komaengine/plugins/premium-chapters"
    say "built the release ZIP of ${SOURCE_COMMIT:0:12} and copied Premium Chapters into plugins/ the old way"

    # Internal: the site can reach the directory and nothing else.
    docker network create --internal "$NETWORK" >/dev/null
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
        --volume "$DIRECTORY/tls/ca.pem:/usr/local/share/ca-certificates/koma-premium-smoke-ca.crt:ro" \
        --volume "$OUTPUT_ROOT:/output" --workdir /output "$BUILDER_IMAGE" \
        bash -lc '
            set -euo pipefail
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
    support() { docker exec --user www-data "$SITE" bash -c 'cd "$KOMA_APP_ROOT" && php /workspace/tests/Release/support/premium-chapters.php "$@"' support "$@"; }

    # A site that ran the module from the old copy, with sales data.
    expect source bundled
    step support enable
    step support seed
    before_rows="$(field rows)"
    before_settings="$(field settings)"
    say "the old copy is enabled with data: $before_rows"

    # The directory refuses while the bundled copy is there.
    if art koma:extension:install plugin premium-chapters > "$OUTPUT_ROOT/refused.log" 2>&1; then
        echo "The directory install was accepted beside the bundled copy." >&2
        exit 1
    fi
    grep -qi 'bundled' "$OUTPUT_ROOT/refused.log" || { cat "$OUTPUT_ROOT/refused.log" >&2; exit 1; }
    say "the directory install refuses while plugins/premium-chapters is there: $(grep -i bundled "$OUTPUT_ROOT/refused.log" | head -n 1 | sed 's/^ *//')"

    # Move: remove the copy, install from the directory, enable.
    docker exec "$SITE" rm -rf "$APP/plugins/premium-chapters"
    step art koma:extension:install plugin premium-chapters
    step support enable
    expect source installed
    expect version "$VERSION_PC"
    expect enabled True
    expect failures '[]'
    expect rows "$before_rows"
    expect settings "$before_settings"
    say "removed the old copy, installed $VERSION_PC from the directory, enabled it: same rows and settings"
else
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
    cp "$DIRECTORY/tls/ca.pem" "$OUTPUT_ROOT/qa-context/koma-premium-smoke-ca.crt"
    docker build --quiet --tag "$QA_IMAGE" --file - "$OUTPUT_ROOT/qa-context" >/dev/null <<DOCKERFILE
FROM $APP_IMAGE
COPY plugins/ /var/www/html/plugins/
COPY koma-premium-smoke-ca.crt /usr/local/share/ca-certificates/koma-premium-smoke-ca.crt
RUN update-ca-certificates >/dev/null
DOCKERFILE
    say "built the Docker image of ${SOURCE_COMMIT:0:12} and its QA layer"

    PORT="$(( 20000 + RANDOM % 20000 ))"
    umask 077
    cat > "$ENV_FILE" <<EOF
KOMA_APP_IMAGE=$QA_IMAGE
KOMA_APP_NAME=KomaEngine Premium Chapters smoke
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
    copy_support() {
        for container in app worker; do
            compose cp "$ROOT/tests/Release/support/install-database.php" "$container:/tmp/install-database.php" >/dev/null
            compose cp "$ROOT/tests/Release/support/extension-directory.php" "$container:/tmp/extension-directory.php" >/dev/null
            compose cp "$ROOT/tests/Release/support/premium-chapters.php" "$container:/tmp/premium-chapters.php" >/dev/null
        done
    }
    step compose up -d --no-build --wait app worker
    feed "${PROJECT}_default"
    copy_support
    compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html APP_URL="http://host.docker.internal:$PORT" php /tmp/install-database.php >/dev/null
    art() { compose exec -T app gosu www-data php artisan "$@"; }
    support() { compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html php /tmp/premium-chapters.php "$@"; }
    step compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html php /tmp/extension-directory.php enable qa-directory-trust
    say "installed on MariaDB in Compose project $PROJECT (production), with the run's key pinned by a QA plugin"

    step art koma:extension:install plugin premium-chapters
    step support enable
    step support seed
    expect source installed
    expect version "$VERSION_PC"
    expect enabled True
    before_rows="$(field rows)"
    say "installed $VERSION_PC from the directory and enabled it on MariaDB: $before_rows"
fi

# Both: it works without Stripe, and a backup holds it.
step support pages
art premium-chapters:reconcile > "$OUTPUT_ROOT/reconcile.log" 2>&1 \
    && grep -q 'Stripe is not set up yet, so there is nothing to reconcile.' "$OUTPUT_ROOT/reconcile.log" \
    || { cat "$OUTPUT_ROOT/reconcile.log" >&2; echo 'Reconcile did not say Stripe is not set up.' >&2; exit 1; }
say "reconcile without keys: \"Stripe is not set up yet, so there is nothing to reconcile.\""

if [[ "$MODE" == flatfile ]]; then
    # A backup needs the operator's encrypted secret bundle; random bytes stand in.
    openssl rand -out "$OUTPUT_ROOT/operator-secrets.age" 48
    chmod 644 "$OUTPUT_ROOT/operator-secrets.age"
    step art koma:site-backup:create /output/backup --secrets-bundle=/output/operator-secrets.age
    docker exec "$SITE" test -f /output/backup/release/extensions/plugins/premium-chapters/plugin.json \
        || { docker exec "$SITE" find /output/backup -maxdepth 3 >&2; echo 'The backup does not hold Premium Chapters.' >&2; exit 1; }
    say "a site backup holds the plugin under release/extensions/plugins/premium-chapters"
    if docker exec "$SITE" bash -c 'grep -RIil -e "stripe" -e "Could not resolve" "$KOMA_APP_ROOT"/storage/logs 2>/dev/null' | grep -q .; then
        docker exec "$SITE" bash -c 'tail -n 40 "$KOMA_APP_ROOT"/storage/logs/*.log' >&2 || true
        echo 'The site logged an attempt to reach Stripe.' >&2
        exit 1
    fi
    say "on a network with no way out, the log shows no attempt to reach Stripe"
else
    step compose up -d --no-build --force-recreate --wait app worker
    copy_support
    expect source installed
    expect enabled True
    expect rows "$before_rows"
    compose exec -T worker gosu www-data env KOMA_APP_ROOT=/var/www/html php /tmp/premium-chapters.php booted
    say "after up -d --force-recreate: still installed and enabled with the same rows, and the worker boots it"
    step compose exec -T app gosu www-data sh -c 'head -c 48 /dev/urandom > /tmp/operator-secrets.age'
    step compose exec -T app gosu www-data php artisan koma:site-backup:create /tmp/premium-backup \
        --secrets-bundle=/tmp/operator-secrets.age
    compose exec -T app test -f /tmp/premium-backup/release/extensions/plugins/premium-chapters/plugin.json \
        || { echo 'The backup does not hold Premium Chapters.' >&2; exit 1; }
    say "a site backup holds the plugin under release/extensions/plugins/premium-chapters"
fi

printf 'Premium Chapters smoke passed (%s): %s from a signed directory%s.\n' "$MODE" "$VERSION_PC" \
    "$([[ "$MODE" == flatfile ]] && printf ', moved from an old plugins/ copy with its data, no Stripe request' || printf ', on MariaDB, through recreated containers')"
