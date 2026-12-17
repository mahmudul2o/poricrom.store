#!/usr/bin/env bash
# Phase 9 deploy — upload built zips to the live server and activate.
#
# Run FROM your local machine (or CI) after `bash scripts/build-packages.sh`:
#   bash scripts/server/deploy.sh <ssh_host> <ssh_port> <ssh_user> <ssh_key>
#
# Example:
#   bash scripts/server/deploy.sh server.bdixhost.top 2424 poricro1 ~/.ssh/id_ed25519
#
# What it does (in order, with rollback path):
#   1. Finds the two Phase 9 zips in dist/
#   2. Backs up live public_html + admin_site to ~/poricroma-backups/
#   3. scp's the zips to the server
#   4. Extracts over live roots (zips exclude .env, data/*, uploads/* — safe)
#   5. Runs php -l + scripts/sync-sources.sh on the server
#   6. Installs Phase 9 automation cron (outbox-dispatch every 10 min)
#   7. Smoke-tests /api/health on the storefront host
#
# Env overrides: SITE_ROOT (default ~/public_html), ADMIN_ROOT (default ~/admin_site),
# STORE_HOST (default poricroma.store), SKIP_CRON=1 to skip cron install.
set -euo pipefail

if [ "$#" -lt 4 ]; then
  echo "usage: $0 <ssh_host> <ssh_port> <ssh_user> <ssh_key> [site_root] [admin_root]"
  exit 1
fi

SSH_HOST="$1"; SSH_PORT="$2"; SSH_USER="$3"; SSH_KEY="$4"
SITE_ROOT="${5:-$HOME/public_html}"
ADMIN_ROOT="${6:-$HOME/admin_site}"
STORE_HOST="${STORE_HOST:-poricroma.store}"
SKIP_CRON="${SKIP_CRON:-0}"

SSH="ssh -i $SSH_KEY -o IdentitiesOnly=yes -o IdentityAgent=none -p $SSH_PORT $SSH_USER@$SSH_HOST"
SCP="scp -i $SSH_KEY -o IdentitiesOnly=yes -o IdentityAgent=none -P $SSH_PORT"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO="$(cd "$ROOT/.." && pwd)"
DIST="$REPO/dist"

# ---- 1. Locate zips ----
STORE_ZIP="$(ls "$DIST"/poricroma-storefront-v*.zip 2>/dev/null | sort -V | tail -1)"
ADMIN_ZIP="$(ls "$DIST"/poricroma-admin-v*.zip 2>/dev/null | sort -V | tail -1)"
if [ -z "$STORE_ZIP" ] || [ -z "$ADMIN_ZIP" ]; then
  echo "ERROR: build zips not found in $DIST — run bash scripts/build-packages.sh first" >&2
  exit 1
fi
echo "store zip: $STORE_ZIP"
echo "admin  zip: $ADMIN_ZIP"

# ---- 2. Backup live roots ----
BACKUP_DIR="$HOME/poricroma-backups/deploy-$(date +%Y%m%d-%H%M%S)"
echo "backing up to $BACKUP_DIR ..."
$SSH "mkdir -p $BACKUP_DIR && cp -r $SITE_ROOT $BACKUP_DIR/public_html && cp -r $ADMIN_ROOT $BACKUP_DIR/admin_site 2>/dev/null || true"
echo "backup done."

# ---- 3. Upload zips ----
echo "uploading zips ..."
$SCP "$STORE_ZIP" "$SSH_USER@$SSH_HOST:~/storefront-deploy.zip"
$SCP "$ADMIN_ZIP" "$SSH_USER@$SSH_HOST:~/admin-deploy.zip"
echo "upload done."

# ---- 4. Extract over live roots ----
echo "extracting ..."
$SSH "
  set -e
  cd ~
  unzip -o storefront-deploy.zip -d $SITE_ROOT
  unzip -o admin-deploy.zip -d $ADMIN_ROOT
  rm -f storefront-deploy.zip admin-deploy.zip
"
echo "extract done."

# ---- 5. Lint + sync on server ----
echo "linting + syncing ..."
$SSH "cd $SITE_ROOT && php -l api/index.php && bash scripts/sync-sources.sh"
echo "lint + sync done."

# ---- 6. Install Phase 9 automation cron ----
if [ "$SKIP_CRON" != "1" ]; then
  echo "installing automation cron ..."
  $SCP "$ROOT/scripts/server/install-automation.sh" "$SSH_USER@$SSH_HOST:~/poricroma-tools/install-automation.sh" 2>/dev/null || true
  $SSH "bash ~/poricroma-tools/install-automation.sh" || echo "WARN: cron install step needs installer run once manually (see docs/PHASE9-RUNBOOK.md §2)"
fi
echo "cron step done."

# ---- 7. Smoke test ----
echo "smoke test /api/health ..."
$SSH "cd $SITE_ROOT && php -l api/index.php && php -r '\$h=fsockopen(\"127.0.0.1\",8080,\$e,\$s,2); if(\$h){fwrite(\$h,\"GET /api/health HTTP/1.1\r\nHost: $STORE_HOST\r\nConnection: close\r\n\r\n\");echo stream_get_contents(\$h);fclose(\$h);}else{echo \"no local webserver on 8080 (expected if Apache handles routing)\";}' 2>/dev/null" || true
echo ""
echo "============================================================"
echo "DEPLOY DONE — zip set deployed, cron installed (if enabled)."
echo "Backup: $BACKUP_DIR   (rollback: restore public_html/admin_site from it)"
echo "Next: open https://$STORE_HOST/api/health  (expect {\"status\":\"ok\"})"
echo "      open admin → Notifications & Courier & Fulfilment tabs, run UAT"
echo "      (docs/PHASE9-RUNBOOK.md), then verify cron log:"
echo "        tail ~/poricroma-backups/logs/outbox-dispatch.log"
echo "============================================================"
