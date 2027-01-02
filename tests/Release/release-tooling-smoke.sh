#!/usr/bin/env bash

# Release tooling for one-click updates and the directory: package a fixture
# plugin and theme from an exact commit of a throwaway repository, and the real
# Premium Chapters and Koma Ads from KOMA_TEST_SOURCE_COMMIT (default HEAD) of
# this one (clean, reproducible, within the extractor's limits), write the
# update manifest and the directory index, each twice (the bytes must match),
# check what each script refuses, sign both documents with a throwaway key,
# and verify them with the application's own SignedDocument and unpack every
# package with SafeZipExtractor inside the PHP test container. No production
# key is read or made; the throwaway key is deleted with the work folder.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
RELEASE="$ROOT/scripts/release"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/koma-release-tooling.XXXXXX")"
# The container check reads its payload from the copied tree: the packages are
# too large for an environment variable.
PAYLOAD="tests/Release/support/release-tooling-payload-$$.json"
trap 'rm -rf "$TMP" "${ROOT:?}/$PAYLOAD"' EXIT

ok() { echo "ok    $*"; }
die() { echo "FAIL  $*" >&2; exit 1; }
step() { printf '\n== %s\n' "$*"; }
refuses() {
    local label="$1"
    shift
    if "$@" >"$TMP/refused.out" 2>&1; then
        cat "$TMP/refused.out" >&2
        die "accepted: $label"
    fi
    ok "refuses $label: $(tail -n 1 "$TMP/refused.out" | sed 's/^[^:]*: //')"
}
same() {
    cmp -s "$1" "$2" || die "$3 differ between two runs"
    ok "$3 are byte identical across two runs ($(shasum -a 256 "$1" | cut -c1-16)…)"
}
json() {
    # json FILE EXPRESSION: evaluate a Python expression over the parsed file as d
    python3 -I -c 'import json, sys; d = json.load(open(sys.argv[1])); print(eval(sys.argv[2]))' "$1" "$2"
}
expect_json() {
    local got
    got="$(json "$1" "$2")"
    [[ "$got" == "$3" ]] || die "$1: $2 is [$got], expected [$3]"
    ok "$(basename "$1"): $2 = $3"
}

command -v zip >/dev/null || die 'this smoke needs zip to build a stand-in release ZIP'

step 'A throwaway repository with one plugin and one theme'
REPO="$TMP/repo"
mkdir -p "$REPO/extensions/plugins" "$REPO/extensions/themes"
cp -R "$ROOT/tests/Fixtures/plugins/margin-note" "$REPO/extensions/plugins/"
mkdir -p "$REPO/extensions/plugins/margin-note/resources/views"
printf '<p>{{ $note }}</p>\n' > "$REPO/extensions/plugins/margin-note/resources/views/note.blade.php"
cp -R "$ROOT/tests/Fixtures/themes/aozora" "$REPO/extensions/themes/"
commit() {
    git -C "$REPO" add -A
    GIT_AUTHOR_DATE='2026-11-20T00:00:00Z' GIT_COMMITTER_DATE='2026-11-20T00:00:00Z' \
        git -C "$REPO" -c user.name='Release smoke' -c user.email='smoke@example.invalid' \
        -c commit.gpgsign=false commit -q -m "$1"
    git -C "$REPO" rev-parse HEAD
}
git -C "$REPO" init -q
REF="$(commit 'Fixture extensions')"
ok "fixture commit $REF"

step 'Package both extensions twice'
for run in 1 2; do
    mkdir -p "$TMP/packages-$run"
    for path in extensions/plugins/margin-note extensions/themes/aozora; do
        "$RELEASE/package-extension.sh" --repository "$REPO" --source-ref "$REF" \
            --path "$path" --output "$TMP/packages-$run" | tee -a "$TMP/packages-$run.log"
    done
done
same "$TMP/packages-1/margin-note-1.0.0.zip" "$TMP/packages-2/margin-note-1.0.0.zip" 'plugin packages'
same "$TMP/packages-1/aozora-1.0.0.zip" "$TMP/packages-2/aozora-1.0.0.zip" 'theme packages'
unzip -Z1 "$TMP/packages-1/margin-note-1.0.0.zip" > "$TMP/entries"
[[ "$(head -n 1 "$TMP/entries")" == margin-note/ ]] && ! grep -qv '^margin-note/' "$TMP/entries" \
    || die 'the plugin package does not have the single root margin-note/'
ok "plugin package entries: $(tr '\n' ' ' < "$TMP/entries")"
unzip -tq "$TMP/packages-1/margin-note-1.0.0.zip" >/dev/null && unzip -tq "$TMP/packages-1/aozora-1.0.0.zip" >/dev/null
ok 'both packages pass unzip -t'

refuses 'an abbreviated commit' "$RELEASE/package-extension.sh" --repository "$REPO" \
    --source-ref "${REF:0:12}" --path extensions/plugins/margin-note --output "$TMP/refused"
refuses 'a path outside extensions/' "$RELEASE/package-extension.sh" --repository "$REPO" \
    --source-ref "$REF" --path tests/Fixtures --output "$TMP/refused"
refuses 'a package that already exists' "$RELEASE/package-extension.sh" --repository "$REPO" \
    --source-ref "$REF" --path extensions/plugins/margin-note --output "$TMP/packages-1"
python3 -I - "$REPO/extensions/plugins/margin-note/plugin.json" <<'PY'
import json, sys
path = sys.argv[1]
data = json.load(open(path))
data['version'] = '1.0'
open(path, 'w').write(json.dumps(data, indent=4) + '\n')
PY
BAD_REF="$(commit 'Bad version')"
refuses 'a manifest whose version is not x.y.z' "$RELEASE/package-extension.sh" --repository "$REPO" \
    --source-ref "$BAD_REF" --path extensions/plugins/margin-note --output "$TMP/refused"

# Each refusal below is one change on top of the good fixture.
variant() {
    # variant LABEL SHELL: apply SHELL in the fixture plugin's folder, commit, expect a refusal
    git -C "$REPO" -c advice.detachedHead=false checkout -q --detach "$REF"
    (cd "$REPO/extensions/plugins/margin-note" && bash -c "$2")
    local ref
    ref="$(commit "$1")"
    refuses "$1" "$RELEASE/package-extension.sh" --repository "$REPO" \
        --source-ref "$ref" --path extensions/plugins/margin-note --output "$TMP/refused"
}
# Key-shaped strings are built at run time so this file holds none.
variant 'a package with an environment file' 'printf "APP_KEY=\n" > .env'
variant 'a live secret key anywhere' 'printf "key = %s%s\n" "sk_li" "ve_$(printf "0%.0s" $(seq 24))" > notes.txt'
variant 'a test secret key outside vendored docs' 'printf "<?php return %s%s;\n" "\"sk_te" "st_$(printf "1%.0s" $(seq 24))\"" > secret.php'
variant 'vendor/ without composer.lock' 'mkdir vendor && printf "<?php\n" > vendor/autoload.php'
variant 'vendor/ that does not match composer.lock' 'mkdir -p vendor/composer && printf "{\"packages\": [{\"name\": \"acme/lib\", \"version\": \"1.0.0\"}]}\n" > composer.lock && printf "{\"packages\": [], \"dev\": false, \"dev-package-names\": []}\n" > vendor/composer/installed.json'
variant 'vendor/ with development packages' 'mkdir -p vendor/composer && printf "{\"packages\": []}\n" > composer.lock && printf "{\"packages\": [], \"dev\": true, \"dev-package-names\": []}\n" > vendor/composer/installed.json'

step 'Package the real Premium Chapters and Koma Ads from this commit, twice'
SOURCE_REF="$(git -C "$ROOT" rev-parse "${KOMA_TEST_SOURCE_COMMIT:-HEAD}^{commit}")"
for run in 1 2; do
    for slug in premium-chapters koma-ads; do
        "$RELEASE/package-extension.sh" --source-ref "$SOURCE_REF" --path "extensions/plugins/$slug" \
            --output "$TMP/packages-$run" | tee -a "$TMP/packages-$run.log"
    done
done
# check_package SLUG LABEL FILE...: the same bytes twice, no tests, and every FILE inside.
check_package() {
    local slug="$1" label="$2" version package want
    shift 2
    version="$(git -C "$ROOT" show "$SOURCE_REF:extensions/plugins/$slug/plugin.json" \
        | python3 -I -c 'import json, sys; print(json.load(sys.stdin)["version"])')"
    package="$TMP/packages-1/$slug-$version.zip"
    same "$package" "$TMP/packages-2/$slug-$version.zip" "$label packages"
    unzip -Z1 "$package" > "$TMP/$slug-entries"
    ! grep -q "^$slug/tests/" "$TMP/$slug-entries" || die "the $label package ships its tests"
    for want in plugin.json "$slug.php" LICENSE README.md "$@"; do
        grep -qx "$slug/$want" "$TMP/$slug-entries" || die "the $label package lacks $want"
    done
    ok "$label $version package: $(grep -c . "$TMP/$slug-entries") entries, $(wc -c < "$package" | tr -d ' ') bytes, no tests/"
    PACKAGE_VERSION="$version"
}
check_package premium-chapters 'Premium Chapters' composer.lock vendor/autoload.php vendor/composer/installed.json \
    vendor/stripe/stripe-php/CHANGELOG.md vendor/stripe/stripe-php/LICENSE
PREMIUM_VERSION="$PACKAGE_VERSION"
check_package koma-ads 'Koma Ads'
ADS_VERSION="$PACKAGE_VERSION"
! grep -q '^koma-ads/vendor/' "$TMP/koma-ads-entries" || die 'the Koma Ads package brings a vendor folder'

step 'Write the directory index twice'
GENERATED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
cat > "$TMP/directory.json" <<JSON
{
    "packages": [
        {"type": "theme", "slug": "aozora", "version": "1.0.0", "homepage": "https://komaengine.com/themes/"},
        {"type": "plugin", "slug": "margin-note", "version": "1.0.0", "homepage": "https://komaengine.com/features/"},
        {"type": "plugin", "slug": "premium-chapters", "version": "$PREMIUM_VERSION", "homepage": "https://komaengine.com/features/"},
        {"type": "plugin", "slug": "koma-ads", "version": "$ADS_VERSION", "homepage": "https://komaengine.com/features/"}
    ]
}
JSON
for run in 1 2; do
    "$RELEASE/write-directory-index.sh" --source "$TMP/directory.json" --packages "$TMP/packages-1" \
        --serial 7 --generated-at "$GENERATED" --output "$TMP/index-$run.json"
done
same "$TMP/index-1.json" "$TMP/index-2.json" 'directory indexes'
expect_json "$TMP/index-1.json" "d['schema']" koma-directory-v1
expect_json "$TMP/index-1.json" "[p['type'] + ':' + p['slug'] for p in d['packages']]" "['plugin:koma-ads', 'plugin:margin-note', 'plugin:premium-chapters', 'theme:aozora']"
expect_json "$TMP/index-1.json" "d['packages'][1]['zip_url']" https://komaengine.com/downloads/margin-note-1.0.0.zip
expect_json "$TMP/index-1.json" "d['packages'][1]['sha256']" "$(shasum -a 256 "$TMP/packages-1/margin-note-1.0.0.zip" | cut -c1-64)"
expect_json "$TMP/index-1.json" "list(d['packages'][1])" \
    "['type', 'slug', 'name', 'version', 'description', 'author', 'requires', 'zip_url', 'sha256', 'bytes', 'homepage']"
expect_json "$TMP/index-1.json" "d['packages'][1]['requires']" "{'koma': '0.1.0', 'php': '8.2.0'}"
expect_json "$TMP/index-1.json" "d['generated_at'] == '$GENERATED'" True
expect_json "$TMP/index-1.json" "[(p['name'], p['version'], p['requires']) for p in d['packages'] if p['slug'] == 'premium-chapters']" \
    "[('Premium Chapters', '$PREMIUM_VERSION', {'koma': '1.3.0', 'php': '8.3.0'})]"
expect_json "$TMP/index-1.json" "[(p['name'], p['version'], p['requires']) for p in d['packages'] if p['slug'] == 'koma-ads']" \
    "[('Koma Ads', '$ADS_VERSION', {'koma': '1.5.0', 'php': '8.3.0'})]"

printf '{"packages": [{"type": "plugin", "slug": "margin-note", "version": "2.0.0", "homepage": "https://komaengine.com/"}]}\n' > "$TMP/missing.json"
refuses 'a listed package that was not built' "$RELEASE/write-directory-index.sh" --source "$TMP/missing.json" \
    --packages "$TMP/packages-1" --serial 7 --output "$TMP/refused-index.json"
printf '{"packages": [{"type": "plugin", "slug": "margin-note", "version": "1.0.0", "homepage": "https://komaengine.com/"}, {"type": "plugin", "slug": "margin-note", "version": "1.0.0", "homepage": "https://komaengine.com/"}]}\n' > "$TMP/twice.json"
refuses 'a package listed twice' "$RELEASE/write-directory-index.sh" --source "$TMP/twice.json" \
    --packages "$TMP/packages-1" --serial 7 --output "$TMP/refused-index.json"
printf '{"packages": [{"type": "theme", "slug": "margin-note", "version": "1.0.0", "homepage": "https://komaengine.com/"}]}\n' > "$TMP/wrongtype.json"
refuses 'a plugin listed as a theme' "$RELEASE/write-directory-index.sh" --source "$TMP/wrongtype.json" \
    --packages "$TMP/packages-1" --serial 7 --output "$TMP/refused-index.json"
# The website's own list, as the release pack will sign it.
"$RELEASE/write-directory-index.sh" --source "$ROOT/website/data/directory.json" --packages "$TMP/packages-1" \
    --serial 1 --generated-at "$GENERATED" --output "$TMP/site-index.json"
expect_json "$TMP/site-index.json" "[(p['type'], p['slug'], p['version'], p['homepage']) for p in d['packages']]" \
    "[('plugin', 'koma-ads', '$ADS_VERSION', 'https://github.com/komaengine/komaengine/blob/main/docs/koma-ads.md'), ('plugin', 'premium-chapters', '$PREMIUM_VERSION', 'https://github.com/komaengine/komaengine/blob/main/docs/premium-chapters.md')]"

step 'Write the update manifest twice'
mkdir -p "$TMP/core/komaengine"
printf '1.3.1\n' > "$TMP/core/komaengine/VERSION"
printf '{"require": {"php": ">=8.3 <8.6"}}\n' > "$TMP/core/komaengine/composer.json"
printf 'format=koma-build-v1\nartifact=flatfile\nrelease_version=1.3.1\n' > "$TMP/core/komaengine/KOMA-BUILD-METADATA.txt"
(cd "$TMP/core" && zip -X -r -q ../komaengine-20261120-000000.zip komaengine)
CORE="$TMP/komaengine-20261120-000000.zip"
URL=https://github.com/komaengine/komaengine/releases/tag/v1.3.1
for run in 1 2; do
    "$RELEASE/write-update-manifest.sh" --zip "$CORE" --version 1.3.1 --min-from 1.3.0 \
        --release-url "$URL" --serial 3 --generated-at "$GENERATED" --output "$TMP/update-$run.json"
done
same "$TMP/update-1.json" "$TMP/update-2.json" 'update manifests'
expect_json "$TMP/update-1.json" "list(d)" \
    "['schema', 'version', 'released', 'zip_url', 'zip_sha256', 'zip_bytes', 'min_from', 'requires', 'release_url', 'serial', 'generated_at', 'expires_at']"
expect_json "$TMP/update-1.json" "d['zip_url']" https://komaengine.com/downloads/komaengine-20261120-000000.zip
expect_json "$TMP/update-1.json" "d['zip_sha256']" "$(shasum -a 256 "$CORE" | cut -c1-64)"
expect_json "$TMP/update-1.json" "d['zip_bytes']" "$(wc -c < "$CORE" | tr -d ' ')"
expect_json "$TMP/update-1.json" "d['requires']" "{'php': '8.3.0'}"
expect_json "$TMP/update-1.json" "d['released'] == '${GENERATED%%T*}'" True
expect_json "$TMP/update-1.json" \
    "__import__('datetime').datetime.fromisoformat(d['expires_at'][:-1]) - __import__('datetime').datetime.fromisoformat(d['generated_at'][:-1])" \
    '30 days, 0:00:00'

refuses 'a ZIP of another version' "$RELEASE/write-update-manifest.sh" --zip "$CORE" --version 1.3.2 \
    --min-from 1.3.0 --release-url "${URL%1.3.1}1.3.2" --serial 3 --output "$TMP/refused-update.json"
refuses '--min-from above the version' "$RELEASE/write-update-manifest.sh" --zip "$CORE" --version 1.3.1 \
    --min-from 1.4.0 --release-url "$URL" --serial 3 --output "$TMP/refused-update.json"
refuses 'a release URL off GitHub' "$RELEASE/write-update-manifest.sh" --zip "$CORE" --version 1.3.1 \
    --min-from 1.3.0 --release-url https://example.invalid/v1.3.1 --serial 3 --output "$TMP/refused-update.json"
refuses 'a serial of 0' "$RELEASE/write-update-manifest.sh" --zip "$CORE" --version 1.3.1 \
    --min-from 1.3.0 --release-url "$URL" --serial 0 --output "$TMP/refused-update.json"
refuses 'an existing output' "$RELEASE/write-update-manifest.sh" --zip "$CORE" --version 1.3.1 \
    --min-from 1.3.0 --release-url "$URL" --serial 3 --output "$TMP/update-1.json"

step 'Sign both documents with a throwaway key'
mkdir -m 0700 "$TMP/keys"
"$RELEASE/koma-sign.sh" keygen "$TMP/keys/throwaway.key" > "$TMP/keygen"
KEY_ID="$(sed -n 's/^key_id: //p' "$TMP/keygen")"
PUBLIC="$(sed -n 's/^public_key: //p' "$TMP/keygen")"
ok "throwaway key $KEY_ID"
"$RELEASE/koma-sign.sh" sign "$TMP/keys/throwaway.key" "$TMP/update-1.json"
"$RELEASE/koma-sign.sh" sign "$TMP/keys/throwaway.key" "$TMP/index-1.json"
"$RELEASE/koma-sign.sh" verify "$PUBLIC" "$TMP/update-1.json"
"$RELEASE/koma-sign.sh" verify "$PUBLIC" "$TMP/index-1.json"

step 'Verify with SignedDocument and unpack with SafeZipExtractor in the PHP test container'
python3 -I - "$TMP" "$KEY_ID" "$PUBLIC" "premium-chapters-$PREMIUM_VERSION.zip" "koma-ads-$ADS_VERSION.zip" > "$ROOT/$PAYLOAD" <<'PY'
import base64, json, sys
tmp, key_id, public, *plugins = sys.argv[1:]
read = lambda name: base64.b64encode(open(f'{tmp}/{name}', 'rb').read()).decode()
payload = {
    'key_id': key_id,
    'public_key': public,
    'update': {'body': read('update-1.json'), 'sig': read('update-1.json.sig')},
    'index': {'body': read('index-1.json'), 'sig': read('index-1.json.sig')},
    'packages': {name: read(f'packages-1/{name}') for name in ['margin-note-1.0.0.zip', 'aozora-1.0.0.zip', *plugins]},
}
print(json.dumps(payload))
PY
KOMA_TEST_COMMAND="php tests/Release/support/verify-release-tooling.php $PAYLOAD" \
    "$ROOT/scripts/test-in-docker.sh" 8.4 | tee "$TMP/verify.log"
grep -q '^FAIL' "$TMP/verify.log" && die 'the container check failed'

printf '\nRelease tooling smoke passed.\n'
