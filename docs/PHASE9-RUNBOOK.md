# Phase 9 runbook — fulfilment & customer communication (owner)

Repo side is done: notification outbox (templates, consent suppression, retry /
dead-letter, receipts), courier adapters (Steadfast / Pathao / RedX + mock) with
consignment booking, webhook sync, SLA board + RTO risk, checkout funnel +
abandoned-checkout reminders, notification + courier settings, and CLI dispatch.
No real courier/WhatsApp/SMS credentials are bundled — every provider starts in
mock/test mode; the owner plugs in real keys later via the admin UI.

Verified locally (JSON fallback, PDO not required): legacy 73/73, private 74/74.
(v2 / cutover modes need `pdo_sqlite`, which is unavailable on this dev machine
but present on production.)

## Prerequisites
- Latest code deployed to storefront + admin (build zips from `dist/`).
- Phase 2 backup automation installed (installer run once).
- Admin account exists; you can log in.

## 1. Deploy latest code
Extract the fresh `poricroma-storefront` and `poricroma-admin` zips over the
live roots (safe: zips exclude `.env`, `data/*`, `uploads/*`). Sync is automatic
via `scripts/sync-sources.sh` at build time.

## 2. Install / re-run automation (installs Phase 9 cron)
Run once on the server (cPanel Terminal), after uploading the tools to
`~/poricroma-tools/`:
```
bash scripts/server/install-automation.sh
```
What's new in Phase 9: an additional cron entry is installed:
- **Every 10 min** `php outbox-dispatch.php $SITE_ROOT` → dispatches queued
  notification reminders (mock/WhatsApp/SMS/email per settings), retries failed
  records (respecting backoff), marks dead-letter at max attempts.
  Log: `~/poricroma-backups/logs/outbox-dispatch.log`

Existing crons (03:17 backup, 08:17 watchdog, monthly drill) are unchanged.
`PC_SKIP_CRONTAB=1 bash scripts/server/install-automation.sh` skips crontab
(for local verification).

## 3. Notification settings (admin → Notifications tab)
Open admin → **Notifications**. Defaults: mock mode for WhatsApp + SMS, global
enabled, max 5 attempts, 5-minute retry backoff, abandoned-checkout reminder at
60 minutes.

To go live:
- **WhatsApp (Meta Cloud API):** set provider `meta`, phone number ID, access
  token. Templates bn/en for `order_placed`, `order_status`,
  `payment_confirmed`, `back_in_stock`, `abandoned_checkout`, `payment_reminder`
  can be edited here.
- **SMS (HTTP):** set provider `http`, endpoint, API key, sender ID.
  `fallback_from_whatsapp` sends SMS when WhatsApp fails (if customer has SMS
  consent).
- Secrets are masked (`••••abcd`) in responses and never logged.

## 4. Courier settings (admin → Courier & Fulfilment tab)
Open admin → **Courier & Fulfilment**. Providers default to mock: consignment
booking returns `MOCK-<PROVIDER>-<...>` AWBs. To go live, enter real API
credentials for Steadfast / Pathao / RedX and uncheck "Mock" per provider.

- **Book a consignment:** open an order (status `processing`/`confirmed`), the
  SLA board shows it under "Ready to Dispatch" once the ready-dispatch hours
  elapse. Booking sets AWB, tracking link, moves status to `confirmed`, and
  queues an `order_status` notification (if the customer consented).
- **Courier webhook:** `POST /api/courier/webhook/{provider}` (HMAC signed when
  `webhook_secret` is set, idempotent via `provider_events`). Updates order
  status (in_transit / delivered / returned / cancelled), COD state, NDR reason,
  attempts, and queues status notifications on transition.
- **SLA board:** unconfirmed, ready-to-dispatch, NDR follow-up, overdue COD, each
  with RTO risk level per customer phone.

## 5. Abandoned checkout
- Drafts expire after `pcPaymentDraftTtlSeconds()` (30 days).
- `GET /api/admin/abandoned-checkouts` lists drafts older than
  `abandoned_minutes` (default 60) with no payment and no reminder queued.
- `POST /api/admin/abandoned-checkouts/{id}/remind` queues an
  `abandoned_checkout` reminder with a secure resume link
  (`/order/?resume=<draft>&rt=<token>`). A fresh resume token is issued at
  queue time (the stored draft token hash cannot be reversed).
- Requires valid customer phone + order_updates consent on that channel.

## 6. Checkout funnel
`GET /api/admin/checkout-funnel` returns draft→initiated→submitted→verified
counts with stage conversion rates, expired drafts, method stats, duplicate
TrxID flags, and the abandoned list (last 30 days, configurable via `?days=`).

## 7. Outbox dispatch & retries
- Cron runs `outbox-dispatch.php` every 10 minutes (see §2).
- Manual: `POST /api/admin/outbox/dispatch` (admin only) or
  `php api/index.php outbox-dispatch [--limit=50] [--force] [--id=NTF-...]`.
- `POST /api/admin/outbox/{id}/retry` resets a failed/dead/suppressed record to
  `queued` (zeroes attempts).
- Receipt webhook: `POST /api/notifications/webhook` (HMAC via
  `notification_settings.webhook_secret` when set) updates
  `delivery_status` / `delivered_at` from provider delivery receipts.
- Records reaching `max_attempts` go to `status='dead'` (dead-letter); admin
  can retry them manually.

## 8. Consent (customer-facing)
`POST /api/customers/consent` requires `phone`, `consented`,
`consent_text`, `consent_version`, `purpose` (`order_updates` /
`stock_alerts`), `channel` (`whatsapp` | `email` | `sms`). Withdrawal
(`consented=false`) suppresses future outbox for that channel/purpose.
No outbound message is sent without an active consent channel.

## 9. UAT checklist
- [ ] Admin Notifications tab loads; save settings; secrets masked.
- [ ] Grant consent (whatsapp) → place order → reminder queued → dispatch sends
  (mock) → withdraw consent → next reminder suppressed.
- [ ] Retry a failed/suppressed outbox record → back to queued.
- [ ] Courier & Fulfilment tab loads; SLA board shows counts.
- [ ] Book mock consignment on an order → AWB `MOCK-...`, status moves to
  confirmed, `order_status` reminder queued.
- [ ] Courier webhook delivered (signed) → order delivered; duplicate webhook →
  `duplicate:true`.
- [ ] Funnel endpoint returns stages; abandoned checkouts list; remind a draft
  → resume link works.
- [ ] Manager (orders permission only) gets 403 on notification/courier
  settings and outbox dispatch.
- [ ] Watchdog still reports OK; outbox-dispatch cron log has entries.

## 10. Rollback
Remove the `*/10 * * * *` outbox-dispatch cron line (edit crontab), revert to
the previous zip. Outbox data (`notification_outbox.json` / table) is additive
and safe to keep.

## Shortcuts / known limits
- `shortcut: courier webhook sync uses stored state for mock providers; live
  provider pull-sync is not wired to real credentials yet. Upgrade: implement
  `pcCourierCreateConsignment` HTTP calls against real Steadfast/Pathao/RedX
  endpoints once keys are provisioned.`
- `shortcut: payment-draft resume token is regenerated on each remind; old
  resume links stop working. This limits link sharing but keeps links
  single-use-by-design.`
