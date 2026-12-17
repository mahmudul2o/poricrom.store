# Operations automation (Phase 8)

## Daily backup (already automated in Phase 2)
`scripts/server/install-automation.sh` installs:
- **03:17 daily** `backup-cron.sh`: verified backup → restore-check → prune >14d → optional rclone off-site copy. Log: `~/poricroma-backups/logs/backup.log`

## Watchdog (new in Phase 8)
`scripts/server/watchdog.php` runs daily **08:17** via cron (installed by the
same installer when the file is present). It checks and reports:
- Webhook failures in last 24h, security-event spike, auth failures + locked accounts
- Payments pending verification older than 12h
- Stuck notification queue (>24h) and **email delivery failures (7d)** — failed
  SMTP attempts are now recorded in the outbox (`channel=email, status=failed`)
  instead of vanishing, and no longer block retries
- Backup freshness, DB integrity (v1 + v2), disk free space
- Restore-drill marker age (quarterly)

Exit codes: `0` OK, `1` warnings, `2` critical. Thresholds via env in
`~/poricroma-tools/backup.env` (`WATCHDOG_PENDING_HOURS`, `WATCHDOG_WEBHOOK_24H`,
`WATCHDOG_SECURITY_24H`, `WATCHDOG_AUTH_24H`, `WATCHDOG_DISK_FREE_PCT`,
`WATCHDOG_BACKUP_MAX_HOURS`, `WATCHDOG_DRILL_MAX_DAYS`, `WATCHDOG_ALERT_EMAIL`).
With `--send` (cron uses it) alerts are also emailed via PHP `mail()` when
`WATCHDOG_ALERT_EMAIL` is set; cPanel cron output mail also applies.
Manual: `php watchdog.php ~/public_html [--json] [--send]`

## Outbox dispatch (new in Phase 9)
`scripts/server/outbox-dispatch.php` runs every **10 minutes** via cron
(installed by `install-automation.sh` when the file is present): it boots the
storefront API in CLI mode and calls `outbox-dispatch`, which processes queued
notification reminders (WhatsApp / SMS / email per settings), retries failed
records within backoff, and dead-letters records at `max_attempts`. Log:
`~/poricroma-backups/logs/outbox-dispatch.log`.
Manual: `php outbox-dispatch.php ~/public_html [--limit=50] [--force] [--id=NTF-...]`

## Quarterly restore drill
`scripts/server/restore-drill.sh` runs monthly via cron (installed by the
installer): restores the latest backup into a temp dir, runs `restore-check.php`
against it, stamps `~/poricroma-tools/.last-restore-drill`. Watchdog warns if
the marker is missing or >90 days old.

## Admin visibility
Backup tab → **System & Engine Diagnostics → Operational Diagnostics**
(and `GET /api/admin/schema-diagnostics` → `ops`): integrity v1/v2, DB file
sizes, table counts, media missing/orphans, security/webhook/auth counts (24h),
outbox stale + email failures, stale pending payments, last backup age, disk %,
plus schema-v2 equality per domain.

## Nightly tests
GitHub Actions `nightly-tests.yml` runs the full money-flow suite daily
(09:17 Dhaka) — red run = investigate before deploying that day's changes.
