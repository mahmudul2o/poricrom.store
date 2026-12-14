#!/usr/bin/env bash
# Automated Phase 2 backup runner (installed on the server by install-automation.sh).
# Runs: backup-site.php -> restore-check.php -> prune old backups -> optional rclone off-site copy.
# Config: optional KEY=VALUE lines in ./backup.env next to this script:
#   SITE_ROOT=/home/CPUSER/public_html
#   BACKUP_ROOT=/home/CPUSER/poricroma-backups
#   BACKUP_RETENTION_DAYS=14
#   BACKUP_RCLONE_REMOTE=remote:poricroma-backups   (needs `rclone config` done once by owner)
set -uo pipefail

TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SITE_ROOT="${SITE_ROOT:-$HOME/public_html}"
BACKUP_ROOT="${BACKUP_ROOT:-$HOME/poricroma-backups}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
BACKUP_RCLONE_REMOTE="${BACKUP_RCLONE_REMOTE:-}"
if [ -f "$TOOLS_DIR/backup.env" ]; then
  set -a; . "$TOOLS_DIR/backup.env"; set +a
fi
SITE_ROOT="${SITE_ROOT:-$HOME/public_html}"
BACKUP_ROOT="${BACKUP_ROOT:-$HOME/poricroma-backups}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"

LOG_DIR="$BACKUP_ROOT/logs"
mkdir -p "$LOG_DIR"
LOG="$LOG_DIR/backup.log"
log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG"; }

# single-instance lock when flock is available
if command -v flock >/dev/null 2>&1; then
  exec 9>"$TOOLS_DIR/.backup.lock"
  flock -n 9 || { log "Another backup run is active; exit."; exit 0; }
fi

log "=== backup run start (site=$SITE_ROOT dest=$BACKUP_ROOT retention=${BACKUP_RETENTION_DAYS}d) ==="

OUT="$(php "$TOOLS_DIR/backup-site.php" "$SITE_ROOT" "$BACKUP_ROOT" 2>&1)"
RC=$?
printf '%s\n' "$OUT" | tee -a "$LOG"
if [ $RC -ne 0 ]; then log "ERROR backup-site failed rc=$RC"; exit $RC; fi

LATEST="$(printf '%s\n' "$OUT" | sed -n 's/^Backup created: //p' | head -1)"
if [ -z "$LATEST" ] || [ ! -d "$LATEST" ]; then
  log "ERROR could not find created backup dir in output"; exit 1
fi

php "$TOOLS_DIR/restore-check.php" "$LATEST" >>"$LOG" 2>&1
RC=$?
if [ $RC -ne 0 ]; then log "ERROR restore-check FAILED for $LATEST"; exit $RC; fi
log "restore-check PASS for $LATEST"

# prune timestamped backups older than retention (logs untouched)
if [ "$BACKUP_RETENTION_DAYS" -ge 0 ] 2>/dev/null; then
  find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -name '20[0-9]*' \
    -mtime +"$BACKUP_RETENTION_DAYS" -print -exec rm -rf {} + >>"$LOG" 2>&1 || true
  find "$LOG_DIR" -name '*.log' -mtime +30 -delete 2>/dev/null || true
fi

# optional off-server copy via rclone (owner configures `rclone config` once)
if [ -n "${BACKUP_RCLONE_REMOTE:-}" ]; then
  if command -v rclone >/dev/null 2>&1; then
    log "rclone copy -> $BACKUP_RCLONE_REMOTE/$(basename "$LATEST")"
    rclone copy "$LATEST" "$BACKUP_RCLONE_REMOTE/$(basename "$LATEST")" >>"$LOG" 2>&1
    RC=$?
    if [ $RC -ne 0 ]; then log "ERROR rclone upload failed rc=$RC"; exit $RC; fi
    log "rclone upload OK"
  else
    log "ERROR BACKUP_RCLONE_REMOTE is set but rclone is not installed; local backup kept, OFF-SERVER COPY MISSING"
    exit 2
  fi
fi

log "=== backup run OK: $LATEST ==="
exit 0
