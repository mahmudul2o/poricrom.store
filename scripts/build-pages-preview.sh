#!/usr/bin/env bash
# Build a static preview for Cloudflare Pages (no PHP backend).
#
# Usage:
#   bash scripts/build-pages-preview.sh storefront   # -> dist-pages/storefront
#   bash scripts/build-pages-preview.sh admin        # -> dist-pages/admin
#
# - Copies the package, strips server-only files (api/, .env, *.zip, live data).
# - Snapshots public production GET responses (catalog, site-content, filters,
#   categories, settings, marketing/config) into _preview/*.json at build time,
#   and rewrites those exact-endpoint fetches to the snapshots.
# - POST/PHP features (orders, payments, admin login) do not run in preview.
set -euo pipefail

TARGET="${1:-storefront}"
case "$TARGET" in
  storefront|admin) ;;
  *) echo "usage: $0 storefront|admin" >&2; exit 1 ;;
esac

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
PKG="poricroma-$TARGET"
OUT="$ROOT/dist-pages/$TARGET"

bash scripts/sync-sources.sh

rm -rf "$OUT"
mkdir -p "$OUT"
cp -a "$PKG/." "$OUT/"

# Strip anything server-only or secret from the public preview.
rm -rf "$OUT/api" "$OUT/poricroma_private"
rm -f "$OUT/.env" "$OUT"/*.zip
find "$OUT/data" -type f ! -name '.htaccess' ! -name 'bangladesh-addresses.json' -delete 2>/dev/null || true
find "$OUT/uploads" -type f ! -name '.htaccess' ! -name '.gitkeep' -delete 2>/dev/null || true

# --- public-data snapshots from production (best-effort, valid fallbacks) ---
mkdir -p "$OUT/_preview"
snapshot() { # endpoint  file  fallback-json
  local url="https://poricroma.store/api/$1" dest="$OUT/_preview/$2" fallback="$3"
  if command -v curl >/dev/null 2>&1; then
    curl -fsSL --retry 2 --max-time 15 "$url" -o "$dest" 2>/dev/null || printf '%s' "$fallback" > "$dest"
  else
    printf '%s' "$fallback" > "$dest"
  fi
}
snapshot catalog catalog.json '{"success":true,"count":0,"watches":[]}'
snapshot site-content site-content.json '{"success":true,"content":{}}'
snapshot filters filters.json '{"success":true,"filters":{"brands":[],"categories":[],"straps":[],"colors":[]}}'
snapshot categories categories.json '{"success":true,"categories":[]}'
snapshot settings settings.json '{"success":true,"settings":{}}'
snapshot marketing/config marketing-config.json '{"success":true,"meta_pixel_id":""}'

# --- rewrite exact-endpoint GET fetches to snapshots (preview copy only) ---
python3 - "$OUT" <<'PY'
import pathlib, re, sys
out = pathlib.Path(sys.argv[1])
mapping = {
    "/api/catalog": "/_preview/catalog.json",
    "/api/site-content": "/_preview/site-content.json",
    "/api/filters": "/_preview/filters.json",
    "/api/categories": "/_preview/categories.json",
    "/api/settings": "/_preview/settings.json",
    "/api/marketing/config": "/_preview/marketing-config.json",
    "/api/addresses": "/data/bangladesh-addresses.json",
}
for path in list(out.rglob("*.html")) + list(out.rglob("*.js")):
    text = path.read_text(encoding="utf-8", errors="ignore")
    orig = text
    for src, dst in mapping.items():
        text = re.sub(r"(['\"])"+re.escape(src)+r"\1", r"\g<1>"+dst+r"\g<1>", text)
    if text != orig:
        path.write_text(text, encoding="utf-8")
print("rewrote snapshot fetches under", out)
PY

echo "OK: preview built at $OUT (target=$TARGET)"
