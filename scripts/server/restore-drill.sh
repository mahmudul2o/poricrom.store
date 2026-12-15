#!/usr/bin/env bash
# Quarterly restore drill: restore-check the LATEST backup into a temp copy,
# verify counts, stamp the drill marker (watchdog warns if >90 days old).
# Usage: bash restore-drill.sh [backupRoot]   (default ~/poricroma-backups)
# Env: KEEP_DRILL=1 keeps the temp restored copy for inspection.
set -uo pipefail
TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKUP_ROOT="${1:-$HOME/poricroma-backups}"
LATEST="$(ls -d "$BACKUP_ROOT"/20* 2>/dev/null | sort | tail -1)"
if [ -z "$LATEST" ] || [ ! -d "$LATEST" ]; then
  echo "DRILL FAIL: no backups found under $BACKUP_ROOT" >&2; exit 1
fi
DRILL_DIR="$(mktemp -d "${TMPDIR:-/tmp}/poricroma-drill.XXXXXX")"
echo "drill: latest backup = $LATEST"
echo "drill: restoring files/ -> $DRILL_DIR"
mkdir -p "$DRILL_DIR"
cp -a "$LATEST/files/." "$DRILL_DIR/"
CHECK="$TOOLS_DIR/restore-check.php"
[ -f "$CHECK" ] || CHECK="$TOOLS_DIR/../restore-check.php"
php "$CHECK" "$LATEST" "$DRILL_DIR"
RC=$?
if [ $RC -eq 0 ]; then
  touch "$TOOLS_DIR/.last-restore-drill"
  echo "DRILL PASS (marker updated)"
else
  echo "DRILL FAIL rc=$RC" >&2
fi
if [ "${KEEP_DRILL:-}" = "1" ]; then
  echo "kept drill dir: $DRILL_DIR"
else
  rm -rf "$DRILL_DIR"
fi
exit $RC
