#!/usr/bin/env bash

# Ed25519 keys and detached signatures for KomaEngine's signed documents
# (releases/update.json and directory/index.json). Every command runs
# koma-sign.php in the pinned PHP CLI image with no network, so no host PHP
# is used and the private key never leaves this machine. Only the key's
# own file is mounted; nothing prints it.
#
#   scripts/release/koma-sign.sh keygen <private-key-path>
#   scripts/release/koma-sign.sh sign <private-key-path> <file>      writes <file>.sig
#   scripts/release/koma-sign.sh verify <public-key-base64> <file>   reads <file>.sig
#   scripts/release/koma-sign.sh help

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TOOL="$ROOT/scripts/release/koma-sign.php"
. "$ROOT/scripts/release/image-lock.env"

usage() {
    sed -n '3,13p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

die() {
    printf 'koma-sign: %s\n' "$1" >&2
    exit 1
}

# Absolute, symlink-free directory of a path's parent.
parent_dir() {
    (cd "$(dirname "$1")" 2>/dev/null && pwd -P) || die "the directory for $1 does not exist."
}

# Docker Desktop can report a mode the container set rather than the host's,
# so the key file's mode is checked here as well as in the container.
require_private_mode() {
    local mode
    mode="$(stat -c '%a' "$1" 2>/dev/null || stat -f '%Lp' "$1")"
    [[ "$mode" =~ ^[0-7]*[0-7]00$ ]] \
        || die 'the private key file is readable by other users; run chmod 600 on it.'
}

run_tool() {
    docker run --rm --network none --read-only --cap-drop ALL \
        --security-opt no-new-privileges \
        --user "$(id -u):$(id -g)" \
        --volume "$TOOL:/tool/koma-sign.php:ro" \
        "$@"
}

command="${1:-help}"

case "$command" in
    keygen)
        [[ $# -eq 2 ]] || die 'usage: keygen <private-key-path>'
        key_dir="$(parent_dir "$2")"
        key_name="$(basename "$2")"
        [[ ! -e "$key_dir/$key_name" && ! -L "$key_dir/$key_name" ]] \
            || die 'refusing to overwrite an existing file.'
        run_tool --volume "$key_dir:/key" "$KOMA_PHP_84_CLI_IMAGE" \
            php /tool/koma-sign.php keygen "/key/$key_name"
        ;;
    sign)
        [[ $# -eq 3 ]] || die 'usage: sign <private-key-path> <file>'
        [[ -f "$2" ]] || die 'the private key file does not exist.'
        require_private_mode "$2"
        [[ -f "$3" ]] || die 'the file to sign does not exist.'
        key_path="$(parent_dir "$2")/$(basename "$2")"
        work_dir="$(parent_dir "$3")"
        run_tool --volume "$key_path:/key/signing.key:ro" --volume "$work_dir:/work" \
            "$KOMA_PHP_84_CLI_IMAGE" \
            php /tool/koma-sign.php sign /key/signing.key "/work/$(basename "$3")"
        ;;
    verify)
        [[ $# -eq 3 ]] || die 'usage: verify <public-key-base64> <file>'
        [[ -f "$3" ]] || die 'the file to verify does not exist.'
        work_dir="$(parent_dir "$3")"
        run_tool --volume "$work_dir:/work:ro" "$KOMA_PHP_84_CLI_IMAGE" \
            php /tool/koma-sign.php verify "$2" "/work/$(basename "$3")"
        ;;
    help | -h | --help)
        usage
        ;;
    *)
        usage >&2
        exit 2
        ;;
esac
