#!/usr/bin/env bash

# Pre-update database snapshot and restore on MariaDB (C2). Builds the local
# image, installs KomaEngine into a throwaway Compose project with its own
# MariaDB container, and runs tests/Release/support/exercise-update-snapshot.php:
# both dump paths (mysqldump and the built-in dumper), a migration applied
# after each snapshot, the restore, and equal checksums. Then it loads the
# built-in dump into a second, empty database with the mariadb client and
# compares checksums again. The project and its volumes are removed.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# This check builds the local image through Compose and runs it by name, so a
# published image exported in the shell must not reach Compose.
unset KOMA_APP_IMAGE
TEMP_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/koma-update-snapshot-mariadb.XXXXXX")"
PROJECT="koma-update-snapshot-mariadb-$RANDOM-$$"
ENV_FILE="$TEMP_ROOT/koma.docker.env"
APP_PORT="$((20000 + RANDOM % 10000))"
APP_KEY_VALUE="base64:$(openssl rand -base64 32)"
DB_PASSWORD="koma-snapshot-db-$RANDOM-$$"
DB_ROOT_PASSWORD="koma-snapshot-root-$RANDOM-$$"

cleanup() {
    docker compose -p "$PROJECT" --env-file "$ENV_FILE" down -v --remove-orphans >/dev/null 2>&1 || true
    rm -rf "$TEMP_ROOT"
}
trap cleanup EXIT

umask 077
printf '%s\n' \
    'KOMA_APP_NAME=KomaEngine Update Snapshot Smoke' \
    "KOMA_APP_URL=http://127.0.0.1:$APP_PORT" \
    "KOMA_APP_PORT=$APP_PORT" \
    "KOMA_APP_KEY=$APP_KEY_VALUE" \
    'KOMA_DB_DATABASE=komaengine' \
    'KOMA_DB_USERNAME=koma' \
    "KOMA_DB_PASSWORD=$DB_PASSWORD" \
    "KOMA_DB_ROOT_PASSWORD=$DB_ROOT_PASSWORD" \
    'KOMA_SESSION_SECURE_COOKIE=false' \
    'KOMA_LOG_LEVEL=error' \
    'KOMA_DB_QUEUE_RETRY_AFTER=3660' \
    'KOMA_QUEUE_WORKER_TIMEOUT=3600' > "$ENV_FILE"

compose() {
    docker compose -p "$PROJECT" --env-file "$ENV_FILE" "$@"
}

cd "$ROOT"
compose up -d --build --wait

app_container="$(compose ps -q app)"
docker cp "$ROOT/tests/Release/support/install-database.php" "$app_container:/tmp/install-database.php"
docker cp "$ROOT/tests/Release/support/exercise-update-snapshot.php" "$app_container:/tmp/exercise-update-snapshot.php"
compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html php /tmp/install-database.php >/dev/null
# Nothing else writes while the snapshots are compared.
compose stop worker scheduler >/dev/null

compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html \
    php /tmp/exercise-update-snapshot.php exercise /tmp/snapshot-reload

compose exec -T db sh -lc 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" --execute="
    CREATE DATABASE komaengine_reload CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON komaengine_reload.* TO koma;"'
compose exec -T app gosu www-data sh -c '
    mariadb --defaults-extra-file=/tmp/snapshot-reload/client.cnf --binary-mode --database=komaengine_reload \
        < /tmp/snapshot-reload/database.sql'
compose exec -T app gosu www-data env KOMA_APP_ROOT=/var/www/html \
    php /tmp/exercise-update-snapshot.php compare komaengine_reload /tmp/snapshot-reload/snapshot.json

# Nothing the snapshot wrote is left readable by others, and no client
# option file is left behind.
compose exec -T app sh -c '
    test "$(stat -c %a /var/www/html/storage/app/updates/smoke-pdo/database.sql)" = 600
    test "$(stat -c %a /var/www/html/storage/app/updates/smoke-mysqldump/database.sql)" = 600
    ! find /var/www/html/storage/app/updates -name .database-client.cnf -print -quit | grep -q .
'
compose exec -T app gosu www-data php artisan koma:doctor --mode=operational >/dev/null

printf 'Temporary Compose MariaDB update snapshot/restore smoke passed.\n'
