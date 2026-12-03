#!/usr/bin/env bash

# Write the unsigned core update manifest for one release ZIP:
#
#   scripts/release/write-update-manifest.sh --zip komaengine-YYYYMMDD-HHMMSS.zip \
#       --version X.Y.Z --min-from X.Y.Z --release-url URL --serial N \
#       --output update.json [--generated-at 2026-11-20T00:00:00Z] [--released YYYY-MM-DD] \
#       [--downloads-url https://feed.example/downloads/]
#
# The ZIP must be the official release ZIP for that version (its VERSION and
# build metadata say so); the manifest points at its copy under
# https://komaengine.com/downloads/, or for a rehearsal's test feed
# (KOMA_TEST_UPDATE_FEED) under --downloads-url, and takes the minimum PHP
# version from its composer.json. It expires 30 days after --generated-at (default now).
# --released defaults to the date of --generated-at. Sign it with
# scripts/release/koma-sign.sh before publishing; see docs/SUPPLY_CHAIN.md.

set -euo pipefail

. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/release-tool-lib.sh"

zip='' version='' min_from='' release_url='' serial='' output='' generated_at='' released='' downloads_url=''
while [[ $# -gt 0 ]]; do
    case "$1" in
        --zip) zip="${2:-}"; shift 2 ;;
        --version) version="${2:-}"; shift 2 ;;
        --min-from) min_from="${2:-}"; shift 2 ;;
        --release-url) release_url="${2:-}"; shift 2 ;;
        --serial) serial="${2:-}"; shift 2 ;;
        --output) output="${2:-}"; shift 2 ;;
        --generated-at) generated_at="${2:-}"; shift 2 ;;
        --released) released="${2:-}"; shift 2 ;;
        --downloads-url) downloads_url="${2:-}"; shift 2 ;;
        *) release_fail "unknown option $1" ;;
    esac
done

[[ -f "$zip" ]] || release_fail '--zip must be a file.'
[[ -n "$version" && -n "$min_from" && -n "$release_url" && -n "$serial" && -n "$output" ]] \
    || release_fail '--version, --min-from, --release-url, --serial, and --output are required.'
[[ ! -e "$output" ]] || release_fail "$output already exists."
generated_at="${generated_at:-$(release_now)}"
released="${released:-${generated_at%%T*}}"
zip_dir="$(release_dir "$(dirname "$zip")")"
out_dir="$(release_dir "$(dirname "$output")")"

release_tool "$zip_dir/$(basename "$zip"):/in/$(basename "$zip"):ro" "$out_dir:/out" -- \
    update-manifest "/in/$(basename "$zip")" "$version" "$min_from" "$release_url" "$serial" \
    "$generated_at" "$released" "/out/$(basename "$output")" ${downloads_url:+"$downloads_url"}
