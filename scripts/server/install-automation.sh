#!/usr/bin/env bash
# One-time installer — run ONCE on the production server (cPanel Terminal):
#   bash install-automation.sh
# Prereqs: preflight.php backup-site.php restore-check.php backup-cron.sh
#          install-automation.sh watchdog.php restore-drill.sh (last two optional)
#          all uploaded into ~/poricroma-tools/
# What it does:
#   1. creates backup.env template (edit SITE_ROOT if your storefront is not ~/public_html)
#   2. installs daily 03:17 backup cron (+ 08:17 watchdog, monthly restore drill
#      when those files are present; idempotent: replaces previous entries)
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
# Optional watchdog alert email (leave unset to rely on cron output mail):
# WATCHDOG_ALERT_EMAIL=you@example.com
EOF
  echo "created backup.env (check SITE_ROOT=$HOME/public_html is your storefront root)"
else
  echo "backup.env exists — keeping it"
fi

set -a; . "$TOOLS_DIR/backup.env" 2>/dev/null || true; set +a
SITE_ROOT="${SITE_ROOT:-$HOME/public_html}"
CRON_LINES=()
CRON_LINES+=("17 3 * * * $TOOLS_DIR/backup-cron.sh >> $HOME/poricroma-backups/logs/cron.log 2>&1 # poricroma-auto-backup")
if [ -f "$TOOLS_DIR/watchdog.php" ]; then
  CRON_LINES+=("17 8 * * * php $TOOLS_DIR/watchdog.php $SITE_ROOT --send >> $HOME/poricroma-backups/logs/watchdog.log 2>&1 # poricroma-watchdog")
else
  echo "watchdog.php not present — skipping watchdog cron"
fi
if [ -f "$TOOLS_DIR/outbox-dispatch.php" ]; then
  CRON_LINES+=("*/10 * * * * php $TOOLS_DIR/outbox-dispatch.php $SITE_ROOT >> $HOME/poricroma-backups/logs/outbox-dispatch.log 2>&1 # poricroma-outbox-dispatch")
else
  echo "outbox-dispatch.php not present — skipping outbox dispatch cron"
fi
if [ -f "$TOOLS_DIR/restore-drill.sh" ]; then
  chmod +x "$TOOLS_DIR/restore-drill.sh" 2>/dev/null || true
  CRON_LINES+=("17 4 1 * * bash $TOOLS_DIR/restore-drill.sh >> $HOME/poricroma-backups/logs/drill.log 2>&1 # poricroma-restore-drill")
else
  echo "restore-drill.sh not present — skipping monthly drill cron"
fi
if [ "${PC_SKIP_CRONTAB:-}" = "1" ]; then
  echo "PC_SKIP_CRONTAB=1 — would install cron lines:"
  printf '  %s\n' "${CRON_LINES[@]}"
else
  TMP_CRONTAB="$(mktemp)"
  crontab -l 2>/dev/null | grep -vE 'poricroma-(auto-backup|watchdog|restore-drill)' > "$TMP_CRONTAB" || true
  printf '%s\n' "${CRON_LINES[@]}" >> "$TMP_CRONTAB"
  crontab "$TMP_CRONTAB"
  rm -f "$TMP_CRONTAB"
  echo "cron installed (see lines below)"
  crontab -l | grep poricroma- || true
fi

echo "--- test backup run ---"
bash "$TOOLS_DIR/backup-cron.sh"
echo "--- installer done. Logs: ~/poricroma-backups/logs/ ---"
