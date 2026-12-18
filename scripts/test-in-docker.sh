#!/usr/bin/env bash

# Run the PHP test suite in a disposable container built from the pinned PHP
# image, so no PHP or Composer is needed on the host. The working tree is
# copied in (tracked files plus untracked files Git does not ignore); nothing
# is mounted, and your .env, vendor/, and storage stay out.
#
#   scripts/test-in-docker.sh                 PHP 8.4, full suite
#   scripts/test-in-docker.sh 8.3             another supported PHP version
#   scripts/test-in-docker.sh 8.4 --filter=Installer
#   KOMA_TEST_COMMAND='vendor/bin/pint --test' scripts/test-in-docker.sh
#   KOMA_TEST_S3=1 scripts/test-in-docker.sh 8.4 --group=s3

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION='8.4'
if [[ "${1:-}" =~ ^8\.[345]$ ]]; then
    VERSION="$1"
    shift
fi

. "$ROOT/scripts/release/image-lock.env"

case "$VERSION" in
    8.3) PHP_IMAGE="$KOMA_PHP_83_CLI_IMAGE" ;;
    8.4) PHP_IMAGE="$KOMA_PHP_84_CLI_IMAGE" ;;
    8.5) PHP_IMAGE="$KOMA_PHP_85_CLI_IMAGE" ;;
esac

TAG="komaengine-dev-php${VERSION/./}:local"

docker build --quiet --tag "$TAG" --file - "$ROOT/tests/Release" >/dev/null <<DOCKERFILE
FROM $KOMA_COMPOSER_IMAGE AS composer
FROM $PHP_IMAGE
RUN apt-get update && apt-get install -y --no-install-recommends \
        unzip libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev \
        libzip-dev libicu-dev libonig-dev libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"\$(nproc)" pdo_mysql pdo_sqlite mbstring gd zip intl bcmath exif pcntl \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer
DOCKERFILE

# With KOMA_TEST_S3=1 the bucket tests run against a throwaway S3 server
# (versitygw, pinned in image-lock.env) on a private network with no published
# port. Its credentials are random for each run and reach both containers by
# variable name only. Every exit removes the containers and the network.
S3_ARGS=()
if [[ "${KOMA_TEST_S3:-}" == 1 ]]; then
    random_hex() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }
    S3_RUN="koma-s3-test-$(random_hex 5)"
    s3_cleanup() {
        docker rm -f -v "$S3_RUN-tests" "$S3_RUN-server" >/dev/null 2>&1 || true
        docker network rm "$S3_RUN" >/dev/null 2>&1 || true
    }
    trap s3_cleanup EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    ROOT_ACCESS_KEY="koma-test-$(random_hex 8)"
    ROOT_SECRET_KEY="$(random_hex 20)"
    export ROOT_ACCESS_KEY ROOT_SECRET_KEY
    export KOMA_TEST_S3_ENDPOINT='http://s3:7070' KOMA_TEST_S3_KEY="$ROOT_ACCESS_KEY" \
        KOMA_TEST_S3_SECRET="$ROOT_SECRET_KEY" KOMA_TEST_S3_BUCKET='koma-test' \
        KOMA_TEST_S3_REGION='us-east-1'

    docker network create --label io.komaengine.test-run="$S3_RUN" "$S3_RUN" >/dev/null
    docker run --detach --name "$S3_RUN-server" --network "$S3_RUN" --network-alias s3 \
        --label io.komaengine.test-run="$S3_RUN" --tmpfs /data \
        --env ROOT_ACCESS_KEY --env ROOT_SECRET_KEY \
        "$KOMA_VERSITYGW_IMAGE" --port :7070 --quiet posix /data >/dev/null
    docker run --rm --network "$S3_RUN" --label io.komaengine.test-run="$S3_RUN" \
        --entrypoint php "$TAG" -r '
            for ($i = 0; $i < 60; $i++) {
                if (@fsockopen("s3", 7070, $code, $message, 1)) {
                    exit(0);
                }
                usleep(250000);
            }
            exit(1);' || {
        echo 'The S3 test server did not start:' >&2
        docker logs --tail 5 "$S3_RUN-server" >&2 || true
        exit 1
    }
    S3_ARGS=(--name "$S3_RUN-tests" --network "$S3_RUN" --init
        --label io.komaengine.test-run="$S3_RUN"
        --env KOMA_TEST_S3_ENDPOINT --env KOMA_TEST_S3_KEY --env KOMA_TEST_S3_SECRET
        --env KOMA_TEST_S3_BUCKET --env KOMA_TEST_S3_REGION)
fi

run_suite() {
    git ls-files -z --cached --others --exclude-standard \
        | COPYFILE_DISABLE=1 tar --no-xattrs --null --files-from - --create --file - \
        | docker run --rm -i ${S3_ARGS[@]+"${S3_ARGS[@]}"} \
            --env KOMA_TEST_COMMAND="${KOMA_TEST_COMMAND:-}" "$TAG" bash -c '
            set -euo pipefail
            mkdir /app && tar --extract --file - --directory /app && cd /app
            composer install --no-interaction --no-progress --prefer-dist --quiet
            install -m 0600 .env.example .env
            php artisan key:generate --force --quiet
            if [[ -n "$KOMA_TEST_COMMAND" ]]; then
                exec bash -c "$KOMA_TEST_COMMAND"
            fi
            exec php -d memory_limit=512M artisan test "$@"
        ' koma-test "$@"
}

cd "$ROOT"
if [[ "${KOMA_TEST_S3:-}" == 1 ]]; then
    # In the background, so Ctrl-C interrupts the wait at once and the trap
    # removes the containers, instead of waiting for the run to finish.
    run_suite "$@" &
    wait "$!"
else
    run_suite "$@"
fi
