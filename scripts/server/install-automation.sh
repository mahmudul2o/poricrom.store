#!/usr/bin/env bash
# One-time installer — run ONCE on the production server (cPanel Terminal):
#   bash install-automation.sh
# Prereqs: preflight.php backup-site.php restore-check.php backup-cron.sh
#          install-automation.sh all uploaded into ~/poricroma-tools/
# What it does:
#   1. creates backup.env template (edit SITE_ROOT if your storefront is not ~/public_html)
#   2. installs a daily 03:17 cron job (idempotent: replaces any previous entry)
#   3. runs one test backup + restore-check immediately
# Env: PC_SKIP_CRONTAB=1 skips the crontab step (used by local tests).
set -euo pipefail

TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$TOOLS_DIR"
chmod +x backup-cron.sh 2>/dev/null || true

for f in preflight.php backup-site.php restore-check.php backup-cron.sh; do
  [ -f "$TOOLS_DIR/$f" ] || { echo "MISSING $f in $TOOLS_DIR — upload all 5 files first." >&2; exit 1; }
done

mkdir -p "$HOME/poricroma-backups/logs"
if [ ! -f "$TOOLS_DIR/backup.env" ]; then
  cat > "$TOOLS_DIR/backup.env" <<EOF
# Poricroma automated backup config (server-only, do not commit real values)
SITE_ROOT=$HOME/public_html
BACKUP_ROOT=$HOME/poricroma-backups
BACKUP_RETENTION_DAYS=14
# Optional off-server copy (set after running: rclone config)
# BACKUP_RCLONE_REMOTE=remote:poricroma-backups
EOF
  echo "created backup.env (check SITE_ROOT=$HOME/public_html is your storefront root)"
else
  echo "backup.env exists — keeping it"
fi

CRON_LINE="17 3 * * * $TOOLS_DIR/backup-cron.sh >> $HOME/poricroma-backups/logs/cron.log 2>&1 # poricroma-auto-backup"
if [ "${PC_SKIP_CRONTAB:-}" = "1" ]; then
  echo "PC_SKIP_CRONTAB=1 — would install cron line:"
  echo "  $CRON_LINE"
else
  TMP_CRONTAB="$(mktemp)"
  crontab -l 2>/dev/null | grep -v 'poricroma-auto-backup' > "$TMP_CRONTAB" || true
  echo "$CRON_LINE" >> "$TMP_CRONTAB"
  crontab "$TMP_CRONTAB"
  rm -f "$TMP_CRONTAB"
  echo "cron installed (daily 03:17 server time)"
  crontab -l | grep poricroma-auto-backup || true
fi

echo "--- test backup run ---"
bash "$TOOLS_DIR/backup-cron.sh"
echo "--- installer done. Logs: ~/poricroma-backups/logs/ ---"
