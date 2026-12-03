# Shared by package-extension.sh, write-update-manifest.sh, and
# write-directory-index.sh: run release-tool.php in the pinned PHP CLI image
# with no network, as the invoking user, with only the given folders mounted.
# Source it; it is not a command.

RELEASE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
. "$RELEASE_ROOT/scripts/release/image-lock.env"

release_fail() {
    printf '%s: %s\n' "$(basename "$0")" "$1" >&2
    exit 2
}

# Absolute, symlink-free path of an existing folder.
release_dir() {
    [[ -d "$1" ]] || release_fail "$1 is not a folder."
    (cd "$1" && pwd -P)
}

# release_tool MOUNT... -- ARGS: each MOUNT is host:container[:ro].
release_tool() {
    local mounts=()
    while [[ "$1" != -- ]]; do
        mounts+=(--volume "$1")
        shift
    done
    shift
    docker run --rm --network none --read-only --cap-drop ALL \
        --security-opt no-new-privileges --user "$(id -u):$(id -g)" --env TZ=UTC \
        --volume "$RELEASE_ROOT/scripts/release/release-tool.php:/tool/release-tool.php:ro" \
        "${mounts[@]}" "$KOMA_PHP_84_CLI_IMAGE" php /tool/release-tool.php "$@"
}

release_now() {
    date -u +%Y-%m-%dT%H:%M:%SZ
}
