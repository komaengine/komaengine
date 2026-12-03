#!/usr/bin/env bash

# Everything an operator needs to rehearse one-click updates on a real host
# (T1's owner check), from a feed other than komaengine.com:
#
#   tests/Release/self-update-rehearsal-kit.sh --feed-url https://HOST/PATH/ --output DIR
#
# Builds the release ZIP of KOMA_TEST_SOURCE_COMMIT (default HEAD; version
# X.Y.Z) as the candidate, a successor that only raises the patch version
# (X.Y.Z+1), and a second (X.Y.Z+2) whose new migration changes the schema
# and then fails. Makes a signing key for this kit only (it never touches the
# production key) and writes two signed feeds for --feed-url, each a folder
# to publish at that address:
#
#   DIR/feed-1-success/   releases/latest.json, releases/update.json(.sig),
#                         downloads/<X.Y.Z+1 ZIP>
#   DIR/feed-2-rollback/  the same for X.Y.Z+2 (a higher serial)
#
# plus DIR/candidate/<X.Y.Z ZIP>, DIR/site.env (the lines for the site's
# .env), and DIR/README.txt with the steps. The kit's private key is deleted
# once the feeds are signed.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
FEED_URL='' OUTPUT=''
while [[ $# -gt 0 ]]; do
    case "$1" in
        --feed-url) FEED_URL="${2:-}"; shift 2 ;;
        --output) OUTPUT="${2:-}"; shift 2 ;;
        *) printf 'Unknown argument: %s\n' "$1" >&2; exit 2 ;;
    esac
done
[[ "$FEED_URL" =~ ^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~-]+)*/?$ ]] \
    || { echo "--feed-url must be an https:// address without a query, such as https://feed.example.com/koma/." >&2; exit 2; }
FEED_URL="${FEED_URL%/}/"
[[ -n "$OUTPUT" && ! -e "$OUTPUT" ]] || { echo "--output must name a folder that does not exist yet." >&2; exit 2; }
SOURCE_COMMIT="${KOMA_TEST_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
[[ "$(git -C "$ROOT" rev-parse --verify "${SOURCE_COMMIT}^{commit}" 2>/dev/null)" == "$SOURCE_COMMIT" ]] \
    || { echo "KOMA_TEST_SOURCE_COMMIT must be an available full commit." >&2; exit 2; }

WORK="$(mktemp -d "${TMPDIR:-/tmp}/koma-rehearsal-kit.XXXXXX")"
RUN="$RANDOM-$$"
BUILDER_IMAGE="koma-rehearsal-kit-builder-$RUN:local"
BUILD_CACHE="koma-rehearsal-kit-cache-$RUN"
cleanup() {
    docker run --rm --volume "$WORK:/work" "$BUILDER_IMAGE" sh -c 'rm -rf /work/* /work/.[!.]*' >/dev/null 2>&1 || true
    docker image rm "$BUILDER_IMAGE" >/dev/null 2>&1 || true
    docker volume rm "$BUILD_CACHE" >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

FROM_VERSION="$(git -C "$ROOT" show "$SOURCE_COMMIT:VERSION" | tr -d '\r\n')"
IFS=. read -r major minor patch <<< "$FROM_VERSION"
GOOD_VERSION="$major.$minor.$((patch + 1))"
BAD_VERSION="$major.$minor.$((patch + 2))"

# The successors, each its own commit on top of the candidate.
REPO="$WORK/successor-repo"
git clone -q --no-checkout "$ROOT" "$REPO"
git -C "$REPO" -c advice.detachedHead=false checkout -q --detach "$SOURCE_COMMIT"
commit() {
    git -C "$REPO" add -A
    GIT_AUTHOR_DATE='2026-11-30T03:00:00Z' GIT_COMMITTER_DATE='2026-11-30T03:00:00Z' \
        git -C "$REPO" -c user.name='Rehearsal kit' -c user.email='rehearsal-kit@example.invalid' \
        -c commit.gpgsign=false commit -q -m "$1"
    git -C "$REPO" rev-parse HEAD
}
printf '%s\n' "$GOOD_VERSION" > "$REPO/VERSION"
GOOD_COMMIT="$(commit "Rehearsal successor $GOOD_VERSION")"
printf '%s\n' "$BAD_VERSION" > "$REPO/VERSION"
cat > "$REPO/database/migrations/2099_01_01_000000_fail_for_update_rehearsal.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Rehearsal fixture only: changes the schema, then fails, so the updater
// must restore its database copy and roll back.
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('update_rehearsal_half_done', fn (Blueprint $table) => $table->id());

        throw new RuntimeException('The rehearsal migration fails on purpose.');
    }
};
PHP
BAD_COMMIT="$(commit "Rehearsal successor $BAD_VERSION with a failing migration")"

docker build --quiet --file "$ROOT/tests/Release/flatfile-builder.Dockerfile" --tag "$BUILDER_IMAGE" "$ROOT" >/dev/null
# Every ZIP is built from the kit's clone, which holds the candidate commit
# too: a worktree's .git is a pointer file the builder cannot follow.
build() {
    local commit="$1" output="$2" archive
    mkdir -p "$output"
    docker run --rm \
        --env KOMA_SOURCE_REF="$commit" \
        --env GIT_CONFIG_COUNT=1 --env GIT_CONFIG_KEY_0=safe.directory --env GIT_CONFIG_VALUE_0=/workspace \
        --env COMPOSER_CACHE_DIR=/build-cache/composer --env COMPOSER_MAX_PARALLEL_HTTP --env npm_config_cache=/build-cache/npm \
        --volume "$BUILD_CACHE:/build-cache" --volume "$REPO:/workspace:ro" --volume "$output:/output" \
        --workdir /workspace "$BUILDER_IMAGE" bash -lc 'scripts/build-flatfile.sh /output' > "$output.log" \
        || { echo "rehearsal-kit: building $commit failed." >&2; return 1; }
    archive="$(basename "$(sed -n 's/^ARCHIVE=//p' "$output.log" | tail -n 1)")"
    [[ -n "$archive" && -f "$output/$archive" ]] \
        || { echo "rehearsal-kit: building $commit produced no ZIP." >&2; return 1; }
    printf '%s/%s' "$output" "$archive"
}
candidate_zip="$(build "$SOURCE_COMMIT" "$WORK/candidate")"
good_zip="$(build "$GOOD_COMMIT" "$WORK/good")"
bad_zip="$(build "$BAD_COMMIT" "$WORK/bad")"
printf 'rehearsal-kit: built %s (candidate), %s, and %s (its migration fails)\n' "$FROM_VERSION" "$GOOD_VERSION" "$BAD_VERSION"

mkdir -m 0700 "$WORK/keys"
"$ROOT/scripts/release/koma-sign.sh" keygen "$WORK/keys/rehearsal.key" > "$WORK/keygen.txt"
TEST_KEY="$(sed -n 's/^key_id: //p' "$WORK/keygen.txt"):$(sed -n 's/^public_key: //p' "$WORK/keygen.txt")"

mkdir -p "$OUTPUT/candidate"
cp "$candidate_zip" "$OUTPUT/candidate/"
feed() {
    local folder="$OUTPUT/$1" zip="$2" version="$3" min_from="$4" serial="$5"
    mkdir -p "$folder/releases" "$folder/downloads"
    cp "$zip" "$folder/downloads/"
    "$ROOT/scripts/release/write-update-manifest.sh" --zip "$zip" --version "$version" --min-from "$min_from" \
        --release-url "https://github.com/komaengine/komaengine/releases/tag/v$version" --serial "$serial" \
        --downloads-url "${FEED_URL}downloads/" --output "$folder/releases/update.json" >/dev/null
    "$ROOT/scripts/release/koma-sign.sh" sign "$WORK/keys/rehearsal.key" "$folder/releases/update.json" >/dev/null
    printf '{"version": "%s", "tag": "v%s", "released": "%s", "release_url": "https://github.com/komaengine/komaengine/releases/tag/v%s"}\n' \
        "$version" "$version" "$(date -u +%Y-%m-%d)" "$version" > "$folder/releases/latest.json"
}
feed feed-1-success "$good_zip" "$GOOD_VERSION" "$FROM_VERSION" 1
feed feed-2-rollback "$bad_zip" "$BAD_VERSION" "$GOOD_VERSION" 2
rm -rf "$WORK/keys"

printf 'APP_ENV=staging\nKOMA_TRUST_TEST_KEYS=%s\nKOMA_TEST_UPDATE_FEED=%s\n' "$TEST_KEY" "$FEED_URL" > "$OUTPUT/site.env"
cat > "$OUTPUT/README.txt" <<EOF
KomaEngine one-click update rehearsal kit
Built from ${SOURCE_COMMIT}; feed address ${FEED_URL}

This kit is for a test site only. Its signing key was made for this kit and
deleted after signing; the site trusts it only outside production.

1. Install candidate/$(basename "$candidate_zip") ($FROM_VERSION) on the test site
   as the flat-file guide says, with cron running schedule:run every minute.
2. Add the three lines of site.env to the site's .env. The Updates page and
   Health then say that test signing keys are trusted and that updates come
   from a test feed.
3. Publish the contents of feed-1-success/ at ${FEED_URL}, so that
   ${FEED_URL}releases/update.json and the ZIP under
   ${FEED_URL}downloads/ are reachable over HTTPS from the site.
4. On Updates: Check now, wait until every condition on the checklist passes,
   then Update now and confirm. The page follows the update to "Updated to
   $GOOD_VERSION", usually within three or four minutes.
5. Replace the published files with the contents of feed-2-rollback/. On
   Updates: Check now, then Update now to $BAD_VERSION. (Right after an update
   the checklist says cron has not run until its next run, within a minute.) Its migration fails on
   purpose: the page follows it to "The update to $BAD_VERSION was rolled back",
   and the site runs $GOOD_VERSION again with its data as before.
6. Afterwards remove the three site.env lines (or the test site) and the
   published feed.
EOF
printf 'rehearsal-kit: wrote %s (candidate, feed-1-success, feed-2-rollback, site.env, README.txt)\n' "$OUTPUT"
