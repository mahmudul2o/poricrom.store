#!/usr/bin/env bash
# Phase 1 single-source sync.
#
# Canonical sources (edit ONLY these):
#   canonical/api/index.php     -> poricroma-storefront/api/index.php
#                               -> poricroma-admin/api/index.php
#   canonical/shared/*          -> poricroma-storefront/shared/*
#                               -> poricroma-admin/shared/*
#
# Storefront-only files in poricroma-storefront/shared/
# (storefront-analytics.js, storefront-whatsapp.*) are NOT touched.
# Fails (exit 1) if any destination differs from canonical after copying.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CANON_API="$ROOT/canonical/api/index.php"
CANON_SHARED="$ROOT/canonical/shared"
PACKAGES=("poricroma-storefront" "poricroma-admin")

fail() { echo "SYNC FAIL: $*" >&2; exit 1; }

[ -f "$CANON_API" ] || fail "missing $CANON_API"
[ -d "$CANON_SHARED" ] || fail "missing $CANON_SHARED"

for pkg in "${PACKAGES[@]}"; do
  dest_api="$ROOT/$pkg/api/index.php"
  dest_shared="$ROOT/$pkg/shared"
  [ -d "$ROOT/$pkg" ] || fail "missing package $pkg"
  mkdir -p "$(dirname "$dest_api")" "$dest_shared"
  cp "$CANON_API" "$dest_api"
  cp -a "$CANON_SHARED/." "$dest_shared/"
done

# --- verification: destinations must be byte-identical to canonical ---
canon_api_hash="$(sha256sum "$CANON_API" | awk '{print $1}')"
for pkg in "${PACKAGES[@]}"; do
  h="$(sha256sum "$ROOT/$pkg/api/index.php" | awk '{print $1}')"
  [ "$h" = "$canon_api_hash" ] || fail "$pkg/api/index.php differs from canonical"
done

while IFS= read -r -d '' src; do
  rel="${src#"$CANON_SHARED"/}"
  for pkg in "${PACKAGES[@]}"; do
    cmp -s "$src" "$ROOT/$pkg/shared/$rel" || fail "$pkg/shared/$rel differs from canonical"
  done
done < <(find "$CANON_SHARED" -type f -print0 | sort -z)

echo "OK: canonical API + shared synced to both packages (hash-verified)."
echo "  api sha256: $canon_api_hash"
