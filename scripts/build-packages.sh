#!/usr/bin/env bash
# Phase 1 packaging: sync -> lint gates -> versioned deploy zips in dist/.
#
# Usage: scripts/build-packages.sh [version-suffix]
#   default version: v<YYYYMMDD>-<short-git-sha> (+-dirty when tree is dirty)
#
# Zips exclude runtime/secrets so they are safe to extract over a live site:
#   .env, *.zip, poricroma_private/, data/* (except .htaccess +
#   bangladesh-addresses.json), uploads/* (except .htaccess + .gitkeep)
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

echo "==> Sync canonical sources"
bash scripts/sync-sources.sh

echo "==> PHP lint (canonical + both copies)"
for f in canonical/api/index.php poricroma-storefront/api/index.php poricroma-admin/api/index.php; do
  php -l "$f" >/dev/null || { echo "PHP LINT FAIL: $f" >&2; exit 1; }
done
echo "    php -l OK"

echo "==> JS syntax check (node --check)"
js_failed=0
while IFS= read -r -d '' js; do
  node --check "$js" >/dev/null 2>&1 || { echo "JS FAIL: $js" >&2; js_failed=1; }
done < <(find canonical poricroma-storefront poricroma-admin -name '*.js' -print0)
[ "$js_failed" -eq 0 ] || exit 1
echo "    node --check OK"

# --- version ---
if [ "${1:-}" != "" ]; then
  VERSION="$1"
else
  SHA="$(git rev-parse --short HEAD 2>/dev/null || echo nogit)"
  DIRTY=""
  if [ -n "$(git status --porcelain 2>/dev/null)" ]; then DIRTY="-dirty"; fi
  VERSION="v$(date +%Y%m%d)-${SHA}${DIRTY}"
fi

DIST="$ROOT/dist"
mkdir -p "$DIST"
STAGE="$(mktemp -d "${TMPDIR:-/tmp/opencode}/poricroma-build.XXXXXX")"
trap 'rm -rf "$STAGE"' EXIT

build_one() {
  local pkg="$1"
  local out="$DIST/${pkg}-${VERSION}.zip"
  local work="$STAGE/$pkg"
  mkdir -p "$work"
  cp -a "$ROOT/$pkg/." "$work/"

  # Strip runtime/secrets from the deployable copy.
  rm -f "$work/.env" "$work"/*.zip
  rm -rf "$work/poricroma_private"
  if [ -d "$work/data" ]; then
    find "$work/data" -type f ! -name '.htaccess' ! -name 'bangladesh-addresses.json' -delete
  fi
  if [ -d "$work/uploads" ]; then
    find "$work/uploads" -type f ! -name '.htaccess' ! -name '.gitkeep' -delete
  fi

  rm -f "$out"
  (cd "$work" && zip -qr "$out" .)
  echo "built: $out"
  sha256sum "$out"
}

echo "==> Building zips ($VERSION)"
build_one poricroma-storefront
build_one poricroma-admin

echo "==> Archive sanity (no .env / db / nested zips allowed)"
for z in "$DIST"/*-"$VERSION".zip; do
  if unzip -Z1 "$z" | grep -E "(^|/)\.env$|\.db$|\.zip$" >/dev/null; then
    echo "SANITY FAIL: forbidden file in $z" >&2; exit 1
  fi
done
echo "OK: packages ready in dist/ (version $VERSION)"
