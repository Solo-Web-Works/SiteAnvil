#!/usr/bin/env bash
# Build a release tarball and SHA-256 manifest from a clean, tagged git commit.
# Run from the repository: bash install/build-release.sh [--out DIR]

set -euo pipefail
umask 077

SOURCE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT_DIR="$SOURCE_DIR/dist"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --out)
            if [[ $# -lt 2 ]]; then
                echo "--out needs a folder." >&2
                exit 1
            fi
            OUT_DIR="$2"
            shift 2
            ;;
        -h|--help)
            echo "Usage: $0 [--out DIR]"
            exit 0
            ;;
        *)
            echo "Unknown option: $1" >&2
            echo "Usage: $0 [--out DIR]" >&2
            exit 1
            ;;
    esac
done

if ! command -v git >/dev/null 2>&1; then
    echo "git is needed for a release build." >&2
    exit 1
fi

if ! git -C "$SOURCE_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    echo "Run this script from a git checkout." >&2
    exit 1
fi

if [[ -n "$(git -C "$SOURCE_DIR" status --porcelain --untracked-files=all)" ]]; then
    echo "The repository has uncommitted changes. Commit or remove them before a release build." >&2
    exit 1
fi

TAG="$(git -C "$SOURCE_DIR" describe --tags --exact-match HEAD 2>/dev/null || true)"
if [[ -z "$TAG" ]]; then
    echo "HEAD has no tag. Tag the release commit before a release build." >&2
    exit 1
fi

VERSION="$(php -r 'require $argv[1] . "/src/Support/Release.php"; require $argv[1] . "/src/Config.php"; echo SiteAnvil\Config::VERSION;' "$SOURCE_DIR")"
if [[ "$TAG" != "v${VERSION}" ]]; then
    echo "Tag $TAG does not match Config::VERSION $VERSION (expected v$VERSION)." >&2
    exit 1
fi

COMMIT="$(git -C "$SOURCE_DIR" rev-parse HEAD)"
COMMIT_EPOCH="$(git -C "$SOURCE_DIR" log -1 --format=%ct HEAD)"
COMMIT_TIME="$(git -C "$SOURCE_DIR" log -1 --format=%cI HEAD)"
NAME="siteanvil-${VERSION}"

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/$NAME"

for item in bin src views public plugins sql etc systemd install licenses; do
    if [[ -e "$SOURCE_DIR/$item" ]]; then
        cp -a -- "$SOURCE_DIR/$item" "$STAGE/$NAME/$item"
    fi
done

for item in README.md CHANGELOG.md THIRD_PARTY_NOTICES.md SBOM.spdx.json; do
    if [[ -f "$SOURCE_DIR/$item" ]]; then
        cp -a -- "$SOURCE_DIR/$item" "$STAGE/$NAME/$item"
    fi
done

if [[ -f "$SOURCE_DIR/config/config.example.php" ]]; then
    mkdir -p "$STAGE/$NAME/config"
    cp -a -- "$SOURCE_DIR/config/config.example.php" "$STAGE/$NAME/config/config.example.php"
fi

printf 'version=%s\ncommit=%s\ntag=%s\ndirty=no\nbuilt_at=%s\n' \
    "$VERSION" "$COMMIT" "$TAG" "$COMMIT_TIME" > "$STAGE/$NAME/RELEASE"

mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"
TARBALL="$OUT_DIR/${NAME}.tar.gz"
tar --sort=name --mtime="@$COMMIT_EPOCH" --owner=0 --group=0 --numeric-owner \
    -C "$STAGE" -cf - "$NAME" | gzip -n > "$TARBALL"
( cd "$OUT_DIR" && sha256sum "${NAME}.tar.gz" > SHA256SUMS )

echo "Built $TARBALL"
echo "Checksum manifest: $OUT_DIR/SHA256SUMS"
( cd "$OUT_DIR" && sha256sum -c SHA256SUMS )
