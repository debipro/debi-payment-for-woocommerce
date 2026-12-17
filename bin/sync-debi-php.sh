#!/usr/bin/env bash
#
# Replace lib/debi-php with a published debi/debi-php release.
#
# The plugin ships the SDK source under lib/debi-php/ (tiny spl_autoload_register,
# no Composer vendor in the wordpress.org ZIP). Never hand-edit that tree: sync
# from a Packagist/GitHub tag so updates stay reproducible.
#
# Usage:
#   bin/sync-debi-php.sh           # latest stable on Packagist
#   bin/sync-debi-php.sh 0.2.1     # exact version (with or without leading v)
#   bin/sync-debi-php.sh v0.2.1
#
# Env:
#   DEBI_PHP_TARGET  Override the destination directory (default: <repo>/lib/debi-php)
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="${DEBI_PHP_TARGET:-$ROOT/lib/debi-php}"
REPO_SLUG="debipro/debi-php"
PACKAGIST="https://repo.packagist.org/p2/debi/debi-php.json"

require_command() {
	if ! command -v "$1" >/dev/null 2>&1; then
		echo "Missing required command: $1" >&2
		exit 1
	fi
}

require_command curl
require_command tar
require_command python3
require_command rsync

resolve_version() {
	local raw="${1:-}"
	if [[ -n "$raw" ]]; then
		raw="${raw#v}"
		echo "$raw"
		return
	fi
	curl -fsSL "$PACKAGIST" | python3 -c '
import json, sys
pkgs = json.load(sys.stdin)["packages"]["debi/debi-php"]
for p in pkgs:
    v = p.get("version") or ""
    if v.startswith("v") and "dev" not in v and "alpha" not in v and "beta" not in v and "RC" not in v:
        print(v.lstrip("v"))
        break
else:
    sys.exit("Could not resolve a stable debi/debi-php version from Packagist")
'
}

VERSION="$(resolve_version "${1:-}")"
TAG="v${VERSION}"
URL="https://github.com/${REPO_SLUG}/archive/refs/tags/${TAG}.tar.gz"

STAGING="$(mktemp -d)"
cleanup() {
	rm -rf "$STAGING"
}
trap cleanup EXIT

echo "Syncing debi/debi-php ${TAG} -> ${TARGET}"

curl -fsSL "$URL" -o "$STAGING/sdk.tar.gz"
mkdir -p "$STAGING/extract"
tar -xzf "$STAGING/sdk.tar.gz" -C "$STAGING/extract"
SRC="$(find "$STAGING/extract" -mindepth 1 -maxdepth 1 -type d | head -1)"

if [[ ! -d "$SRC/src" || ! -f "$SRC/LICENSE" ]]; then
	echo "Unexpected archive layout under $SRC" >&2
	exit 1
fi

# Prefer the tag's VERSION file; fall back to writing the resolved version.
if [[ -f "$SRC/VERSION" ]]; then
	ARCHIVED_VERSION="$(tr -d '[:space:]' < "$SRC/VERSION")"
	if [[ "$ARCHIVED_VERSION" != "$VERSION" ]]; then
		echo "VERSION mismatch: archive says ${ARCHIVED_VERSION}, expected ${VERSION}" >&2
		exit 1
	fi
fi

mkdir -p "$TARGET"
rsync -a --delete \
	--exclude '.git' \
	"$SRC/src/" "$TARGET/src/"
cp "$SRC/LICENSE" "$TARGET/LICENSE"
printf '%s\n' "$VERSION" > "$TARGET/VERSION"

echo "OK: lib/debi-php is now ${VERSION}"
echo "Next: run the test suite, commit lib/debi-php, and drop any temporary workarounds the new SDK makes redundant."
