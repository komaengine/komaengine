#!/usr/bin/env bash

# Stage a one-click core update on a flat-file install (C3), offline.
#
# Builds the release ZIP of KOMA_TEST_SOURCE_COMMIT and of a successor commit
# that only raises the patch version, signs an update.json for the successor
# with a throwaway Ed25519 key, and serves it as https://komaengine.com/ on a
# private Docker network with a throwaway CA. A fresh install of the first
# ZIP, with an in-tree SQLite database and a few files of its own, requests
# the update; one `schedule:run` stages it beside the site, where it must
# verify, while the site serves unchanged. `koma:update:run --cancel` then
# removes it. The network, containers, and images are removed.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
OUTPUT_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-core-update-stage.XXXXXX")"
SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
BUILDER_IMAGE="koma-core-update-builder-$RANDOM-$$:local"
NETWORK="koma-core-update-stage-$RANDOM-$$"
FEED="koma-core-update-feed-$RANDOM-$$"

if [[ ! "$SOURCE_COMMIT" =~ ^[0-9a-f]{40}$ ]] \
    || [[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" != "$SOURCE_COMMIT" ]]; then
    echo "KOMA_TEST_SOURCE_COMMIT must be an available full lowercase 40-character Git commit." >&2
    exit 2
fi

cleanup() {
    docker rm -f "$FEED" >/dev/null 2>&1 || true
    docker network rm "$NETWORK" >/dev/null 2>&1 || true
    docker image rm "$BUILDER_IMAGE" >/dev/null 2>&1 || true
    rm -rf "$OUTPUT_ROOT"
}
trap cleanup EXIT

FROM_VERSION="$(git -C "$ROOT" show "$SOURCE_COMMIT:VERSION" | tr -d '\r\n')"
IFS=. read -r major minor patch <<< "$FROM_VERSION"
TO_VERSION="$major.$minor.$((patch + 1))"

# The successor: the same tree with the next patch version, as its own commit.
SUCCESSOR_REPO="$OUTPUT_ROOT/successor-repo"
git clone -q --no-checkout "$ROOT" "$SUCCESSOR_REPO"
git -C "$SUCCESSOR_REPO" -c advice.detachedHead=false checkout -q --detach "$SOURCE_COMMIT"
printf '%s\n' "$TO_VERSION" > "$SUCCESSOR_REPO/VERSION"
GIT_AUTHOR_DATE='2026-11-26T03:00:00Z' GIT_COMMITTER_DATE='2026-11-26T03:00:00Z' \
    git -C "$SUCCESSOR_REPO" -c user.name='Release smoke' -c user.email='release-smoke@example.invalid' \
    -c commit.gpgsign=false commit -q -am "Fixture successor $TO_VERSION"
SUCCESSOR_COMMIT="$(git -C "$SUCCESSOR_REPO" rev-parse HEAD)"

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
        --volume "$repo:/workspace:ro" \
        --volume "$output:/output" \
        --workdir /workspace \
        "$BUILDER_IMAGE" \
        bash -lc 'scripts/build-flatfile.sh /output' > "$output.log"
}
build "$ROOT" "$SOURCE_COMMIT" "$OUTPUT_ROOT/base"
build "$SUCCESSOR_REPO" "$SUCCESSOR_COMMIT" "$OUTPUT_ROOT/successor"
base_directory="$OUTPUT_ROOT/base/$(basename "$(sed -n 's/^DIRECTORY=//p' "$OUTPUT_ROOT/base.log" | tail -n 1)")"
successor_zip="$OUTPUT_ROOT/successor/$(basename "$(sed -n 's/^ARCHIVE=//p' "$OUTPUT_ROOT/successor.log" | tail -n 1)")"
[[ -d "$base_directory" && -f "$successor_zip" ]] || { echo "The builds did not report their outputs." >&2; exit 1; }
printf 'core-update-stage: built %s (%s) and successor %s (%s)\n' "$FROM_VERSION" "${SOURCE_COMMIT:0:12}" "$TO_VERSION" "${SUCCESSOR_COMMIT:0:12}"

# The signed feed, served as komaengine.com with a throwaway CA.
SITE="$OUTPUT_ROOT/feed/site"
TLS="$OUTPUT_ROOT/feed/tls"
mkdir -p "$SITE/releases" "$SITE/downloads" "$TLS"
mkdir -m 0700 "$OUTPUT_ROOT/feed/keys"
openssl req -x509 -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$TLS/ca.key" \
    -subj '/CN=KomaEngine update smoke CA' -days 2 -out "$TLS/ca.pem" 2>/dev/null
openssl req -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$TLS/site.key" \
    -subj '/CN=komaengine.com' -out "$TLS/site.csr" 2>/dev/null
printf 'subjectAltName=DNS:komaengine.com\nextendedKeyUsage=serverAuth\n' > "$TLS/ext"
openssl x509 -req -in "$TLS/site.csr" -CA "$TLS/ca.pem" -CAkey "$TLS/ca.key" \
    -CAcreateserial -days 2 -extfile "$TLS/ext" -out "$TLS/site.pem" 2>/dev/null
rm -f "$TLS/ca.key"
chmod 644 "$TLS/site.pem" "$TLS/site.key" "$TLS/ca.pem"

cp "$successor_zip" "$SITE/downloads/"
"$ROOT/scripts/release/write-update-manifest.sh" --zip "$successor_zip" --version "$TO_VERSION" \
    --min-from "$FROM_VERSION" --release-url "https://github.com/komaengine/komaengine/releases/tag/v$TO_VERSION" \
    --serial 1 --output "$SITE/releases/update.json" >/dev/null
"$ROOT/scripts/release/koma-sign.sh" keygen "$OUTPUT_ROOT/feed/keys/update.key" > "$OUTPUT_ROOT/feed/keygen.txt"
"$ROOT/scripts/release/koma-sign.sh" sign "$OUTPUT_ROOT/feed/keys/update.key" "$SITE/releases/update.json" >/dev/null
rm -rf "$OUTPUT_ROOT/feed/keys"
chmod -R a+rX "$SITE"
TEST_KEY="$(sed -n 's/^key_id: //p' "$OUTPUT_ROOT/feed/keygen.txt"):$(sed -n 's/^public_key: //p' "$OUTPUT_ROOT/feed/keygen.txt")"

docker network create "$NETWORK" >/dev/null
docker run --detach --name "$FEED" --network "$NETWORK" --network-alias komaengine.com \
    --volume "$SITE:/site:ro" --volume "$TLS:/ca:ro" \
    --volume "$ROOT/tests/Browser/support/directory-server.php:/support/directory-server.php:ro" \
    "$BUILDER_IMAGE" php /support/directory-server.php >/dev/null

# The install: the first build under sites/komaengine, so the updater stages
# into sites/komaengine.next-<version> on the same disk. APP_ENV is not
# production, so KOMA_TRUST_TEST_KEYS can trust this run's key (D3).
mkdir -p "$OUTPUT_ROOT/sites"
cp -R "$base_directory" "$OUTPUT_ROOT/sites/komaengine"
docker run --rm \
    --network "$NETWORK" \
    --env APP_ENV=staging \
    --env APP_DEBUG=false \
    --env APP_KEY="base64:$(openssl rand -base64 32)" \
    --env APP_URL=http://127.0.0.1:8099 \
    --env DB_CONNECTION=sqlite \
    --env DB_DATABASE=/output/sites/komaengine/database/database.sqlite \
    --env CACHE_STORE=file \
    --env SESSION_DRIVER=file \
    --env QUEUE_CONNECTION=sync \
    --env INSTALLER_ENVIRONMENT_MODE=process \
    --env INSTALLER_WRITE_ENV=false \
    --env INSTALLER_WRITE_ROBOTS=false \
    --env MEDIA_DISK_DRIVER=local \
    --env KOMA_TRUST_TEST_KEYS="$TEST_KEY" \
    --env KOMA_APP_ROOT=/output/sites/komaengine \
    --env KOMA_TO_VERSION="$TO_VERSION" \
    --volume "$ROOT:/workspace:ro" \
    --volume "$TLS/ca.pem:/usr/local/share/ca-certificates/koma-update-smoke-ca.crt:ro" \
    --volume "$OUTPUT_ROOT:/output" \
    --workdir /output/sites/komaengine \
    "$BUILDER_IMAGE" \
    bash -lc '
        set -euo pipefail
        update-ca-certificates >/dev/null 2>&1
        live_hashes() {
            find . -path ./storage -prune -o -path ./database -prune -o -path ./bootstrap/cache -prune \
                -o -type f -print | LC_ALL=C sort | xargs sha256sum
        }
        serves() {
            php -r "\$h = @get_headers(\"http://127.0.0.1:8099/up\"); echo \$h[0] ?? \"no answer\";"
        }

        mkdir -p database plugins/smoke-extra
        touch database/database.sqlite .env
        chmod 600 .env
        php /workspace/tests/Release/support/install-database.php >/dev/null
        printf "User-agent: *\n" > public/robots.txt
        printf "memory_limit=512M\n" > .user.ini
        printf "kept by the operator\n" > plugins/smoke-extra/notes.txt

        php -S 127.0.0.1:8099 -t public public/index.php >/dev/null 2>&1 &
        server=$!
        trap "kill $server 2>/dev/null || true" EXIT
        for i in $(seq 1 50); do [[ "$(serves)" == *200* ]] && break; sleep 0.2; done
        printf "core-update-stage: before staging the site answers %s\n" "$(serves)"

        php artisan schedule:run >/dev/null
        php /workspace/tests/Release/support/exercise-core-update-stage.php request
        live_hashes > /tmp/live-before.txt

        php artisan schedule:run >/dev/null
        php /workspace/tests/Release/support/exercise-core-update-stage.php check-staged
        (cd "../komaengine.next-$KOMA_TO_VERSION" && sha256sum --check --quiet KOMA-FILES.sha256)
        printf "core-update-stage: sha256sum --check passes in the staged tree\n"
        live_hashes > /tmp/live-after.txt
        cmp -s /tmp/live-before.txt /tmp/live-after.txt || { echo "Staging changed the live site." >&2; exit 1; }
        printf "core-update-stage: the live site files are unchanged (%s files compared)\n" "$(wc -l < /tmp/live-after.txt | tr -d " ")"
        [[ "$(serves)" == *200* ]] || { echo "The site stopped answering after staging." >&2; exit 1; }
        printf "core-update-stage: after staging the site answers %s\n" "$(serves)"

        php artisan koma:update:status | sed -n "/^Update /,\$p" | sed "s/^/core-update-stage: status /"
        php artisan koma:update:run --cancel
        php /workspace/tests/Release/support/exercise-core-update-stage.php check-cancelled
    '

printf 'Flat-file core update staging smoke passed for %s → %s.\n' "$FROM_VERSION" "$TO_VERSION"
