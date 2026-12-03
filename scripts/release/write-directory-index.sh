#!/usr/bin/env bash

# Write the unsigned directory index from the source list and built packages:
#
#   scripts/release/write-directory-index.sh --source website/data/directory.json \
#       --packages DIR --serial N --output index.json [--generated-at 2026-11-20T00:00:00Z]
#
# Each source entry names a type, slug, version, and homepage (and for a theme
# an optional preview image in DIR); DIR must hold SLUG-VERSION.zip, built by
# package-extension.sh. Name, description, author, and requirements come from
# the manifest inside each ZIP. Entries are sorted by type and slug, and the
# index expires 30 days after --generated-at (default now). Sign it with
# scripts/release/koma-sign.sh before publishing; see docs/SUPPLY_CHAIN.md.

set -euo pipefail

. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/release-tool-lib.sh"

source_file='' packages='' serial='' output='' generated_at=''
while [[ $# -gt 0 ]]; do
    case "$1" in
        --source) source_file="${2:-}"; shift 2 ;;
        --packages) packages="${2:-}"; shift 2 ;;
        --serial) serial="${2:-}"; shift 2 ;;
        --output) output="${2:-}"; shift 2 ;;
        --generated-at) generated_at="${2:-}"; shift 2 ;;
        *) release_fail "unknown option $1" ;;
    esac
done

[[ -f "$source_file" ]] || release_fail '--source must be a file.'
[[ -n "$serial" && -n "$output" ]] || release_fail '--serial and --output are required.'
[[ ! -e "$output" ]] || release_fail "$output already exists."
packages_dir="$(release_dir "$packages")"
source_dir="$(release_dir "$(dirname "$source_file")")"
out_dir="$(release_dir "$(dirname "$output")")"
generated_at="${generated_at:-$(release_now)}"

release_tool "$source_dir/$(basename "$source_file"):/in/directory.json:ro" "$packages_dir:/packages:ro" "$out_dir:/out" -- \
    directory-index /in/directory.json /packages "$serial" "$generated_at" "/out/$(basename "$output")"
