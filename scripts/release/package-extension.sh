#!/usr/bin/env bash

# Build a directory package from one extension folder at an exact commit:
#
#   scripts/release/package-extension.sh --source-ref FULL_COMMIT \
#       --path extensions/plugins/SLUG --output DIR [--repository DIR]
#
# Writes DIR/SLUG-VERSION.zip with one root folder SLUG/, entries in byte
# order, the commit's time on every entry, fixed permissions, and no extra
# fields, so the same commit always gives the same bytes. The manifest is
# checked first (slug, version x.y.z, requires.koma, and for a plugin its
# class and entry), then the contents (no .env file or key-shaped secret, and
# a bundled vendor/ that matches composer.lock); a top-level tests/ folder is
# left out. Prints the file's SHA-256 and size as JSON.

set -euo pipefail

. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/release-tool-lib.sh"

ref='' source_path='' output='' repository="$RELEASE_ROOT"
while [[ $# -gt 0 ]]; do
    case "$1" in
        --source-ref) ref="${2:-}"; shift 2 ;;
        --path) source_path="${2:-}"; shift 2 ;;
        --output) output="${2:-}"; shift 2 ;;
        --repository) repository="${2:-}"; shift 2 ;;
        *) release_fail "unknown option $1" ;;
    esac
done

[[ "$ref" =~ ^[0-9a-f]{40}$ ]] || release_fail '--source-ref must be a full lower-case 40-character commit.'
[[ "$(git -C "$repository" rev-parse --verify --quiet "${ref}^{commit}")" == "$ref" ]] \
    || release_fail "--source-ref $ref is not a commit in $repository."
[[ "$source_path" =~ ^extensions/(plugins|themes)/[a-z0-9][a-z0-9-]{0,63}$ ]] \
    || release_fail '--path must be extensions/plugins/SLUG or extensions/themes/SLUG.'
[[ "$(git -C "$repository" cat-file -t "$ref:$source_path" 2>/dev/null)" == tree ]] \
    || release_fail "$source_path is not a folder at $ref."
[[ -n "$output" ]] || release_fail '--output is required.'
mkdir -p "$output"
output="$(release_dir "$output")"

case "$source_path" in
    extensions/plugins/*) type=plugin ;;
    *) type=theme ;;
esac
slug="$(basename "$source_path")"
mtime="$(git -C "$repository" log -1 --format=%ct "$ref")"

work="$(mktemp -d "${TMPDIR:-/tmp}/koma-package.XXXXXX")"
trap 'rm -rf "$work"' EXIT
git -C "$repository" archive --format=tar "$ref" "$source_path" | tar -x -C "$work"

release_tool "$work/$source_path:/tree/$slug:ro" "$output:/out" -- \
    package "/tree/$slug" "$type" /out "$mtime"
