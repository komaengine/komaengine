#!/usr/bin/env bash

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
. "$ROOT/scripts/release/image-lock.env"
SOURCE_REF="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
TEMP_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-browser-qa.XXXXXX")"
RUN_ID="$(openssl rand -hex 6)"
APP_IMAGE="koma-browser-app-${RUN_ID}:local"
# The exact image plus the browser fixture plugin; only the QA stacks run it.
QA_APP_IMAGE="koma-browser-qa-app-${RUN_ID}:local"
RUNNER_IMAGE="koma-browser-runner-${RUN_ID}:local"
COMPOSE_FILE="$ROOT/tests/Browser/docker-compose.yml"
ARTIFACT_ROOT="${KOMA_BROWSER_ARTIFACT_ROOT:-$ROOT/storage/framework/testing/browser-qa/$RUN_ID}"
TRUSTED_BUILD="${KOMA_BROWSER_TRUSTED_BUILD:-true}"
STEP='initialization'
PROJECTS=(
    chromium-desktop
    firefox-desktop
    webkit-desktop
    chromium-phone
    firefox-phone
    webkit-phone
)
ACTIVE_PROJECTS=()

usage() {
    cat <<'EOF'
Usage: tests/Release/browser-qa-smoke.sh [--source-ref HASH] [--project NAME]

Builds an exact Git revision, then runs browser installation, core publishing,
and plugin directory journeys (against a directory signed for this run and
served on each stack's own network) on fresh disposable MariaDB/storage for
Chromium, Firefox, and
WebKit at desktop and phone viewports. Repeat --project to run a subset.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --source-ref)
            SOURCE_REF="${2:-}"
            shift 2
            ;;
        --project)
            ACTIVE_PROJECTS+=("${2:-}")
            shift 2
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            printf 'Unknown browser QA argument: %s\n' "$1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

if [[ ${#ACTIVE_PROJECTS[@]} -gt 0 ]]; then
    PROJECTS=("${ACTIVE_PROJECTS[@]}")
fi

full_commit() {
    local ref="$1"

    [[ "$ref" =~ ^[0-9a-f]{40}$ ]] || return 1
    [[ "$(git -C "$ROOT" rev-parse --verify "${ref}^{commit}" 2>/dev/null)" == "$ref" ]]
}

known_project() {
    case "$1" in
        chromium-desktop|firefox-desktop|webkit-desktop|chromium-phone|firefox-phone|webkit-phone) return 0 ;;
        *) return 1 ;;
    esac
}

compose() {
    local project="$1"
    local env_file="$2"
    shift 2

    docker compose \
        --project-name "$project" \
        --env-file "$env_file" \
        --file "$COMPOSE_FILE" \
        "$@"
}

maintainer_volume_fingerprint() {
    docker volume inspect \
        --format '{{.Name}} {{.CreatedAt}}' \
        komaengine_koma-db komaengine_koma-storage \
        | LC_ALL=C sort \
        | shasum -a 256 \
        | awk '{print $1}'
}

allocate_port() {
    node -e '
        const net = require("node:net");
        const server = net.createServer();
        server.listen(0, "127.0.0.1", () => {
            process.stdout.write(String(server.address().port));
            server.close();
        });
    '
}

cleanup_project() {
    local compose_project="$1"
    local env_file="$2"

    if [[ -f "$env_file" ]]; then
        compose "$compose_project" "$env_file" --profile runtime down --volumes --remove-orphans >/dev/null 2>&1 || true
    fi
}

cleanup() {
    local project
    local compose_project
    local env_file

    for project in "${PROJECTS[@]}"; do
        compose_project="koma-qa-${RUN_ID}-${project//-/_}"
        env_file="$TEMP_ROOT/$project.env"
        cleanup_project "$compose_project" "$env_file"
    done

    docker image rm -f "$RUNNER_IMAGE" "$QA_APP_IMAGE" "$APP_IMAGE" >/dev/null 2>&1 || true
    rm -rf -- "$TEMP_ROOT"
}

on_exit() {
    local status=$?

    cleanup
    if [[ "$status" -ne 0 ]]; then
        printf 'Browser QA smoke failed during %s.\n' "$STEP" >&2
        printf 'Failure artifacts: %s\n' "$ARTIFACT_ROOT" >&2
    fi
    exit "$status"
}
trap on_exit EXIT

full_commit "$SOURCE_REF" || {
    printf 'Browser QA requires a full immutable commit hash: %s\n' "$SOURCE_REF" >&2
    exit 2
}

[[ "$TRUSTED_BUILD" == true || "$TRUSTED_BUILD" == false ]] || {
    printf 'KOMA_BROWSER_TRUSTED_BUILD must be true or false.\n' >&2
    exit 2
}

for project in "${PROJECTS[@]}"; do
    known_project "$project" || {
        printf 'Unknown Playwright project: %s\n' "$project" >&2
        exit 2
    }
done

STEP='maintainer-volume snapshot'
VOLUMES_BEFORE="$(maintainer_volume_fingerprint)"

STEP='exact source export'
mkdir -p "$TEMP_ROOT/source"
git -C "$ROOT" archive "$SOURCE_REF" | tar -x -C "$TEMP_ROOT/source"
VERSION="$(tr -d '\r\n' < "$TEMP_ROOT/source/VERSION")"
BUILD_ID="${VERSION}+${SOURCE_REF:0:12}"

STEP='exact application image build'
build_args=()
if [[ "$TRUSTED_BUILD" == true ]]; then
    build_args+=(
        --build-arg "KOMA_RELEASE_VERSION=$VERSION"
        --build-arg "KOMA_RELEASE_COMMIT=$SOURCE_REF"
        --build-arg KOMA_RELEASE_DIRTY=false
        --build-arg "KOMA_RELEASE_BUILD_ID=$BUILD_ID"
        --build-arg KOMA_TRUSTED_BUILD=true
    )
fi
docker build --tag "$APP_IMAGE" "${build_args[@]}" "$TEMP_ROOT/source"

STEP='local signed directory'
# The plugin directory journey installs from a directory index signed for this
# run only: a throwaway CA and certificate for komaengine.com (served on each
# stack's own network), a throwaway Ed25519 key, and a package built from an
# exact commit of a throwaway repository with the release tooling.
DIRECTORY_ROOT="$TEMP_ROOT/directory"
mkdir -p "$DIRECTORY_ROOT/tls" "$DIRECTORY_ROOT/site/directory" "$DIRECTORY_ROOT/site/downloads" "$DIRECTORY_ROOT/packages"
mkdir -m 0700 "$DIRECTORY_ROOT/keys"
openssl req -x509 -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$DIRECTORY_ROOT/tls/ca.key" \
    -subj '/CN=KomaEngine browser QA CA' -days 2 -out "$DIRECTORY_ROOT/tls/ca.pem" 2>/dev/null
openssl req -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$DIRECTORY_ROOT/tls/site.key" \
    -subj '/CN=komaengine.com' -out "$DIRECTORY_ROOT/tls/site.csr" 2>/dev/null
printf 'subjectAltName=DNS:komaengine.com\nextendedKeyUsage=serverAuth\n' > "$DIRECTORY_ROOT/tls/ext"
openssl x509 -req -in "$DIRECTORY_ROOT/tls/site.csr" -CA "$DIRECTORY_ROOT/tls/ca.pem" -CAkey "$DIRECTORY_ROOT/tls/ca.key" \
    -CAcreateserial -days 2 -extfile "$DIRECTORY_ROOT/tls/ext" -out "$DIRECTORY_ROOT/tls/site.pem" 2>/dev/null
rm -f "$DIRECTORY_ROOT/tls/ca.key"
chmod 644 "$DIRECTORY_ROOT/tls/site.pem" "$DIRECTORY_ROOT/tls/site.key" "$DIRECTORY_ROOT/tls/ca.pem"
mkdir -p "$DIRECTORY_ROOT/repo/extensions/plugins"
cp -R "$ROOT/tests/Browser/support/directory/qa-reading-note" "$DIRECTORY_ROOT/repo/extensions/plugins/"
mkdir -p "$DIRECTORY_ROOT/repo/extensions/themes"
cp -R "$ROOT/tests/Browser/support/directory/qa-paper" "$DIRECTORY_ROOT/repo/extensions/themes/"
git -C "$DIRECTORY_ROOT/repo" init -q
git -C "$DIRECTORY_ROOT/repo" add -A
GIT_AUTHOR_DATE='2026-11-24T00:00:00Z' GIT_COMMITTER_DATE='2026-11-24T00:00:00Z' \
    git -C "$DIRECTORY_ROOT/repo" -c user.name='Browser QA' -c user.email='browser-qa@example.invalid' \
    -c commit.gpgsign=false commit -q -m 'QA directory package'
"$ROOT/scripts/release/package-extension.sh" --repository "$DIRECTORY_ROOT/repo" \
    --source-ref "$(git -C "$DIRECTORY_ROOT/repo" rev-parse HEAD)" \
    --path extensions/plugins/qa-reading-note --output "$DIRECTORY_ROOT/packages" >/dev/null
"$ROOT/scripts/release/package-extension.sh" --repository "$DIRECTORY_ROOT/repo" \
    --source-ref "$(git -C "$DIRECTORY_ROOT/repo" rev-parse HEAD)" \
    --path extensions/themes/qa-paper --output "$DIRECTORY_ROOT/packages" >/dev/null
cp "$ROOT/tests/Browser/support/directory/qa-paper-1.0.0-preview.png" "$DIRECTORY_ROOT/packages/"
printf '%s\n' '{"packages": [' \
    '{"type": "plugin", "slug": "qa-reading-note", "version": "1.0.0", "homepage": "https://komaengine.com/"},' \
    '{"type": "theme", "slug": "qa-paper", "version": "1.0.0", "homepage": "https://komaengine.com/", "preview": "qa-paper-1.0.0-preview.png"}' \
    ']}' > "$DIRECTORY_ROOT/directory.json"
"$ROOT/scripts/release/write-directory-index.sh" --source "$DIRECTORY_ROOT/directory.json" \
    --packages "$DIRECTORY_ROOT/packages" --serial 1 --output "$DIRECTORY_ROOT/index.json" >/dev/null
"$ROOT/scripts/release/koma-sign.sh" keygen "$DIRECTORY_ROOT/keys/qa-directory.key" > "$DIRECTORY_ROOT/keygen.txt"
"$ROOT/scripts/release/koma-sign.sh" sign "$DIRECTORY_ROOT/keys/qa-directory.key" "$DIRECTORY_ROOT/index.json" >/dev/null
cp "$DIRECTORY_ROOT/index.json" "$DIRECTORY_ROOT/index.json.sig" "$DIRECTORY_ROOT/site/directory/"
cp "$DIRECTORY_ROOT/packages/qa-reading-note-1.0.0.zip" "$DIRECTORY_ROOT/packages/qa-paper-1.0.0.zip" \
    "$DIRECTORY_ROOT/packages/qa-paper-1.0.0-preview.png" "$DIRECTORY_ROOT/site/downloads/"
chmod -R a+rX "$DIRECTORY_ROOT/site"
rm -rf "$DIRECTORY_ROOT/keys"

STEP='browser fixture plugin layer'
# Every container boots enabled plugins, so the browser fixture plugins (a
# locked chapter, a plugin admin page, the run's directory key) are added to
# the image the stacks run rather than copied into one container, with the
# run's throwaway CA in the system trust store. The exact image above stays as
# built.
mkdir -p "$TEMP_ROOT/fixture-context/plugins"
cp -R "$ROOT/tests/Browser/support/plugins/." "$TEMP_ROOT/fixture-context/plugins/"
printf '{"key_id": "%s", "public_key": "%s"}\n' \
    "$(sed -n 's/^key_id: //p' "$DIRECTORY_ROOT/keygen.txt")" \
    "$(sed -n 's/^public_key: //p' "$DIRECTORY_ROOT/keygen.txt")" \
    > "$TEMP_ROOT/fixture-context/plugins/qa-directory-trust/trusted-key.json"
cp "$DIRECTORY_ROOT/tls/ca.pem" "$TEMP_ROOT/fixture-context/koma-qa-ca.crt"
docker build --tag "$QA_APP_IMAGE" --file - "$TEMP_ROOT/fixture-context" <<DOCKERFILE
FROM $APP_IMAGE
COPY plugins/ /var/www/html/plugins/
COPY koma-qa-ca.crt /usr/local/share/ca-certificates/koma-qa-ca.crt
RUN update-ca-certificates >/dev/null
DOCKERFILE

STEP='browser runner image build'
mkdir -p "$TEMP_ROOT/runner-context/tests"
cp "$ROOT/package.json" "$ROOT/package-lock.json" "$ROOT/playwright.config.js" "$TEMP_ROOT/runner-context/"
cp -R "$ROOT/tests/Browser" "$TEMP_ROOT/runner-context/tests/Browser"
docker build \
    --file "$TEMP_ROOT/runner-context/tests/Browser/Dockerfile" \
    --tag "$RUNNER_IMAGE" \
    "$TEMP_ROOT/runner-context"

for project in "${PROJECTS[@]}"; do
    compose_project="koma-qa-${RUN_ID}-${project//-/_}"
    env_file="$TEMP_ROOT/$project.env"
    artifact_directory="$ARTIFACT_ROOT/$project"
    port="$(allocate_port)"
    app_url="http://hostmachine:$port"
    database_password="$(openssl rand -hex 24)"
    database_root_password="$(openssl rand -hex 24)"
    application_key="base64:$(openssl rand -base64 32 | tr -d '\r\n')"

    mkdir -p "$artifact_directory"
    umask 077
    {
        printf 'KOMA_QA_APP_IMAGE=%s\n' "$QA_APP_IMAGE"
        printf 'KOMA_QA_APP_KEY=%s\n' "$application_key"
        printf 'KOMA_QA_APP_URL=%s\n' "$app_url"
        printf 'KOMA_QA_APP_PORT=%s\n' "$port"
        printf 'KOMA_QA_DB_PASSWORD=%s\n' "$database_password"
        printf 'KOMA_QA_DB_ROOT_PASSWORD=%s\n' "$database_root_password"
        printf 'KOMA_QA_PHP_CLI_IMAGE=%s\n' "$KOMA_PHP_84_CLI_IMAGE"
        printf 'KOMA_QA_DIRECTORY_SITE=%s\n' "$DIRECTORY_ROOT/site"
        printf 'KOMA_QA_DIRECTORY_TLS=%s\n' "$DIRECTORY_ROOT/tls"
    } > "$env_file"
    chmod 600 "$env_file"

    STEP="$project disposable stack startup"
    compose "$compose_project" "$env_file" up -d --wait app

    STEP="$project browser installer"
    setup_token="$(compose "$compose_project" "$env_file" exec -T app gosu www-data php artisan koma:installer-token)"
    [[ "$setup_token" =~ ^[a-f0-9]{64}$ ]]
    docker run --rm \
        --init \
        --ipc=host \
        --add-host=hostmachine:host-gateway \
        --env "KOMA_BROWSER_BASE_URL=$app_url" \
        --env "KOMA_BROWSER_DB_PASSWORD=$database_password" \
        --env "KOMA_BROWSER_SETUP_TOKEN=$setup_token" \
        --env KOMA_BROWSER_OUTPUT_DIR=/artifacts/install \
        --volume "$artifact_directory:/artifacts" \
        "$RUNNER_IMAGE" \
        tests/Browser/install.spec.js \
        --project="$project"

    STEP="$project isolated fixture seed"
    app_container="$(compose "$compose_project" "$env_file" ps -q app)"
    docker cp "$ROOT/tests/Browser/support/seed-release.php" "$app_container:/tmp/koma-qa-seed.php"
    compose "$compose_project" "$env_file" exec -T app \
        gosu www-data php /tmp/koma-qa-seed.php >/dev/null
    compose "$compose_project" "$env_file" exec -T app rm -f /tmp/koma-qa-seed.php

    STEP="$project queue and scheduler startup"
    compose "$compose_project" "$env_file" --profile runtime up -d worker scheduler
    # The health journey expects a scheduler heartbeat, which is written on the
    # scheduler's first minute tick; a fast journey can reach it sooner.
    docker cp "$ROOT/tests/Browser/support/scheduler-seen.php" "$app_container:/tmp/koma-qa-scheduler-seen.php"
    scheduler_deadline=$((SECONDS + 120))
    until compose "$compose_project" "$env_file" exec -T app \
        gosu www-data php /tmp/koma-qa-scheduler-seen.php; do
        [[ "$SECONDS" -lt "$scheduler_deadline" ]] || {
            echo 'The scheduler did not record a run within two minutes.' >&2
            exit 1
        }
        sleep 2
    done
    compose "$compose_project" "$env_file" exec -T app rm -f /tmp/koma-qa-scheduler-seen.php

    STEP="$project publishing and reader journey"
    docker run --rm \
        --init \
        --ipc=host \
        --add-host=hostmachine:host-gateway \
        --env "KOMA_BROWSER_BASE_URL=$app_url" \
        --env KOMA_BROWSER_OUTPUT_DIR=/artifacts/core \
        --volume "$artifact_directory:/artifacts" \
        "$RUNNER_IMAGE" \
        tests/Browser/core.spec.js \
        --project="$project"

    STEP="$project release administration and edge-state journey"
    docker run --rm \
        --init \
        --ipc=host \
        --add-host=hostmachine:host-gateway \
        --env "KOMA_BROWSER_BASE_URL=$app_url" \
        --env KOMA_BROWSER_OUTPUT_DIR=/artifacts/release \
        --volume "$artifact_directory:/artifacts" \
        "$RUNNER_IMAGE" \
        tests/Browser/release.spec.js \
        --project="$project"

    STEP="$project plugin directory journey"
    docker run --rm \
        --init \
        --ipc=host \
        --add-host=hostmachine:host-gateway \
        --env "KOMA_BROWSER_BASE_URL=$app_url" \
        --env KOMA_BROWSER_OUTPUT_DIR=/artifacts/directory \
        --volume "$artifact_directory:/artifacts" \
        "$RUNNER_IMAGE" \
        tests/Browser/core/plugin-directory.spec.js \
        --project="$project"

    STEP="$project theme directory journey"
    docker run --rm \
        --init \
        --ipc=host \
        --add-host=hostmachine:host-gateway \
        --env "KOMA_BROWSER_BASE_URL=$app_url" \
        --env KOMA_BROWSER_OUTPUT_DIR=/artifacts/theme-directory \
        --volume "$artifact_directory:/artifacts" \
        "$RUNNER_IMAGE" \
        tests/Browser/core/theme-directory.spec.js \
        --project="$project"

    STEP="$project operational doctor"
    compose "$compose_project" "$env_file" exec -T app \
        gosu www-data php artisan koma:doctor --mode=operational --json \
        | grep -q '"ready":true'

    STEP="$project cleanup"
    cleanup_project "$compose_project" "$env_file"
done

STEP='maintainer-volume verification'
VOLUMES_AFTER="$(maintainer_volume_fingerprint)"
[[ "$VOLUMES_AFTER" == "$VOLUMES_BEFORE" ]] || {
    printf 'Authoritative maintainer volume identities changed during browser QA.\n' >&2
    exit 1
}

STEP='complete'
printf 'Browser QA smoke passed for source %s across %s project(s).\n' "$SOURCE_REF" "${#PROJECTS[@]}"
