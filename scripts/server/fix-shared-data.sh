#!/usr/bin/env bash
# Poricroma — make admin.poricroma.store and poricroma.store share ONE data set.
#
# Target layout (Phase 3 private root):
#   PORICROMA_PRIVATE_ROOT=/home/poricro1/poricro1
#     data   -> /home/poricro1/poricro1/database  (orders.db + JSON files)
#     media  -> /home/poricro1/poricro1/media     (live uploads)
#   Both sites use the storefront as template root:
#     storefront: own root (/home/poricro1/public_html)
#     admin:      PORICROMA_STOREFRONT_ROOT=/home/poricro1/public_html
#   uploads/ in both docroots become symlinks to the shared media folder.
#
# Default = dry run (prints every step, changes nothing).
# Run with --apply on the server after the owner approves.
# It makes a full backup first in ~/poricroma-backups/pre-unify-<UTC>/.
set -euo pipefail

HOME_DIR="/home/poricro1"
STORE="$HOME_DIR/public_html"
ADMIN="$HOME_DIR/admin.poricroma.store"
SHARE_ROOT="$HOME_DIR/poricro1"
SHARE_DB="$SHARE_ROOT/database"
SHARE_MEDIA="$SHARE_ROOT/media"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP="$HOME_DIR/poricroma-backups/pre-unify-$STAMP"
APPLY=0

if [ "${1:-}" = "--apply" ]; then
    APPLY=1
elif [ -n "${1:-}" ]; then
    echo "usage: $0 [--apply]" >&2
    exit 2
fi

say()  { echo "[fix] $*"; }
step() { echo "+ $*"; }
die()  { echo "[ERROR] $*" >&2; exit 1; }

run() {
    step "$*"
    if [ "$APPLY" = "1" ]; then "$@"; fi
}

env_set() {
    local file="$1" key="$2" val="$3"
    if [ "$APPLY" != "1" ]; then
        echo "would set $key=$val in $file"
        return 0
    fi
    php -r '
        $f = $argv[1]; $k = $argv[2]; $v = $argv[3];
        $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $re = "/^" . preg_quote($k, "/") . "=/";
        $found = false;
        foreach ($lines as $i => $l) {
            if (preg_match($re, $l)) { $lines[$i] = $k . "=" . $v; $found = true; }
        }
        if (!$found) { $lines[] = $k . "=" . $v; }
        file_put_contents($f, implode("\n", $lines) . "\n");
    ' "$file" "$key" "$val"
    step "set $key=$val in $file"
}

# ---------- 0. Preflight ----------
say "mode: $([ "$APPLY" = "1" ] && echo APPLY || echo DRY-RUN)"
say "backup will be written to: $BACKUP"

for p in "$STORE" "$ADMIN" "$STORE/api/index.php" "$ADMIN/api/index.php" \
         "$STORE/.env" "$ADMIN/.env" "$STORE/data/orders.db" "$ADMIN/data/orders.db"; do
    [ -e "$p" ] || die "missing: $p"
done
command -v php >/dev/null || die "php CLI not found"
php -r 'exit(class_exists("PDO") && in_array("sqlite", PDO::getAvailableDrivers()) ? 0 : 1);' \
    || die "PHP has no pdo_sqlite"

# ---------- 1. Backup everything first ----------
say "step 1/7: backup live .env, data, uploads and old shared folder"
if [ "$APPLY" = "1" ]; then mkdir -p "$BACKUP"; fi
run cp -a "$STORE/.env" "$BACKUP/storefront.env"
run cp -a "$ADMIN/.env" "$BACKUP/admin.env"
run cp -a "$STORE/data" "$BACKUP/storefront-data"
run cp -a "$ADMIN/data" "$BACKUP/admin-data"
run cp -a "$STORE/uploads" "$BACKUP/storefront-uploads"
run cp -a "$ADMIN/uploads" "$BACKUP/admin-uploads"
if [ -d "$SHARE_ROOT" ]; then
    run cp -a "$SHARE_ROOT/." "$BACKUP/old-share-root/"
fi

# ---------- 2. Build the shared database folder ----------
say "step 2/7: build shared database from the admin data (2 watches)"
TMP_DB="$SHARE_DB.new.$STAMP"
if [ "$APPLY" = "1" ]; then
    mkdir -p "$TMP_DB"
    cp -a "$ADMIN/data/." "$TMP_DB/"
    # Storefront-only reference files that admin uses too.
    for f in bangladesh-addresses.json analytics_events.json; do
        if [ ! -f "$TMP_DB/$f" ] && [ -f "$STORE/data/$f" ]; then
            cp -a "$STORE/data/$f" "$TMP_DB/$f"
        fi
    done
else
    step "copy $ADMIN/data/. -> shared database (then storefront-only JSON files)"
fi

# Move old shared backup folders aside so live database/ is clean.
for old in "$SHARE_DB" "$SHARE_MEDIA" "$SHARE_ROOT/uploads" "$SHARE_ROOT/.env"; do
    if [ -e "$old" ]; then
        run mv "$old" "$BACKUP/old-share-$(basename "$old").moved"
    fi
done
if [ "$APPLY" = "1" ]; then
    mv "$TMP_DB" "$SHARE_DB"
    step "moved new database into $SHARE_DB"
fi
run mkdir -p "$SHARE_MEDIA"

# ---------- 3. Self-heal shared uploads folder + symlinks ----------
say "step 3/7: share uploads (media) between both docroots"
if [ -f "$STORE/uploads/.htaccess" ] && [ "$APPLY" = "1" ]; then
    cp -a "$STORE/uploads/.htaccess" "$SHARE_MEDIA/.htaccess"
fi
for d in "$STORE/uploads" "$ADMIN/uploads"; do
    if [ -L "$d" ] && [ "$(readlink "$d")" = "$SHARE_MEDIA" ]; then
        say "$d already links to $SHARE_MEDIA"
    else
        run mv "$d" "$BACKUP/$(basename "$(dirname "$d")")-uploads.moved"
        run ln -s "$SHARE_MEDIA" "$d"
    fi
done

# ---------- 4. One shared customer key secret ----------
say "step 4/7: share the customer key secret (used for payment tokens)"
if [ -f "$ADMIN/data/.customer_key_secret" ] && [ ! -f "$STORE/data/.customer_key_secret" ]; then
    run cp -a "$ADMIN/data/.customer_key_secret" "$STORE/data/.customer_key_secret"
    if [ "$APPLY" = "1" ]; then chmod 600 "$STORE/data/.customer_key_secret"; fi
else
    say "no copy needed"
fi

# ---------- 5. Point both .env files at the shared data ----------
say "step 5/7: update .env files"
env_set "$STORE/.env" "PORICROMA_PRIVATE_ROOT" "$SHARE_ROOT"
env_set "$ADMIN/.env" "PORICROMA_PRIVATE_ROOT" "$SHARE_ROOT"
env_set "$ADMIN/.env" "PORICROMA_STOREFRONT_ROOT" "$STORE"

# ---------- 6. Verify ----------
say "step 6/7: verify shared database"
if [ "$APPLY" = "1" ]; then
    php -r '
        $db = new PDO("sqlite:" . $argv[1] . "/orders.db");
        foreach (["watches", "orders", "store_settings", "admin_users"] as $t) {
            echo "  $t=" . $db->query("SELECT COUNT(*) FROM $t")->fetchColumn() . "\n";
        }
    ' "$SHARE_DB"
    php -l "$STORE/api/index.php" >/dev/null || die "storefront API lint failed"
    php -l "$ADMIN/api/index.php" >/dev/null || die "admin API lint failed"
    curl -fsS --max-time 20 https://poricroma.store/api/health | head -c 400 || true
    echo
    curl -fsS --max-time 20 https://admin.poricroma.store/api/health | head -c 400 || true
    echo
else
    step "query shared database counts, php -l, and GET /api/health on both hosts"
fi

# ---------- 7. Rollback hint ----------
say "step 7/7: rollback path if something is wrong:"
cat <<EOF
  BACKUP=$BACKUP
  1. Restore env files:
       cp -a "$BACKUP/storefront.env" "$STORE/.env"
       cp -a "$BACKUP/admin.env" "$ADMIN/.env"
  2. Restore data folders:
       rm -rf "$STORE/data" "$ADMIN/data"
       cp -a "$BACKUP/storefront-data" "$STORE/data"
       cp -a "$BACKUP/admin-data" "$ADMIN/data"
  3. Restore uploads folders (remove symlinks first):
       rm -f "$STORE/uploads" "$ADMIN/uploads"
       cp -a "$BACKUP/storefront-uploads" "$STORE/uploads"
       cp -a "$BACKUP/admin-uploads" "$ADMIN/uploads"
  4. Restore old shared folder:
       rm -rf "$SHARE_ROOT"
       mkdir -p "$SHARE_ROOT"
       cp -a "$BACKUP/old-share-root/." "$SHARE_ROOT/"
EOF

if [ "$APPLY" = "1" ]; then
    say "DONE. Shared data now at $SHARE_DB"
else
    say "DRY-RUN done. Nothing changed. Re-run with --apply to make the change."
fi
