# Poricroma — Master Improvement Plan

**Goal:** One roadmap combining (A) the general system-improvement plan and
(B) the database/media relocation plan. Website code must be redeployable at
any time without touching data; the backend must be single-sourced and tested;
operations (courier, notifications, backups, monitoring) automated; then
performance and growth features added on top.

> **AIs/developers:** read `AGENTS.md` first — owner preferences (commit + push
> after every change, phase-by-phase, simple communication, secrets rules)
> and current status live there. Keep both files updated per phase.

**Baseline today**

- Two deployable packages: `poricroma-storefront/` (`poricroma.store`),
  `poricroma-admin/` (`admin.poricroma.store`).
- Identical 11,179-line `api/index.php` copy in each package; `shared/` duplicated.
- SQLite (WAL) + JSON mirrors in storefront `data/`; uploads in storefront `uploads/`.
- Git baseline done: commit `6cae010` on `main`, 167 files (Phase 0 below).

**Golden rules for every phase**

1. Copy before move — old location stays as rollback until verified.
2. Backup before deploy; one domain/feature migrated at a time.
3. Both API copies identical after every change until Phase 1 single-sourcing lands.
4. Exit gate per phase must pass before the next phase starts.
5. Every phase ends with a Git commit on `main`.

**Target server layout**

```text
/home/CPANELUSER/
├── public_html/            storefront CODE only (zip-safe)
├── admin_site/             admin CODE only (zip-safe)
└── poricroma_private/      DATA — never deployed, never web-accessible
    ├── database/poricroma.db (+WAL)
    ├── media/products/ | branding/ | avatars/
    ├── reference/bangladesh-addresses.json
    ├── secrets/.customer_key_secret
    └── backups/
```

---

## Phase 0 — Version control baseline ✅ DONE
- Git repo at workspace root, branch `main`, initial commit `6cae010`.
- `.gitignore` excludes: real `.env`, `.customer_key_secret`, live `data/`
  DB/JSON (server-only), `uploads/` contents, `*.zip`, `poricroma_private/`.
  Reference dataset `bangladesh-addresses.json` tracked intentionally.
- Remaining: push to a private remote (off-machine safety). *Owner decision.*

## Phase 1 — Single source of truth & packaging (Priority 1) ✅ DONE
*Effort: 2–3 days. Depends on: Phase 0.*
- Status: canonical sources in `canonical/api/index.php` +
  `canonical/shared/`; `scripts/sync-sources.sh` copies + hash-verifies both
  packages (drift in `modern-interactions.js` resolved to the admin-host-aware
  version). `scripts/build-packages.sh` runs sync, `php -l`, `node --check`,
  then builds versioned zips in `dist/` (`v<YYYYMMDD>-<sha>`, `-dirty` suffix
  when uncommitted) excluding `.env`/DB/`data/*`/`uploads/*` contents.
  Smoke-tested from the built storefront zip (health/catalog/addresses OK).
- Pick one canonical `api/index.php` source; sync script copies it to both
  packages and fails if hashes differ. Same for `shared/` (resolve current
  `modern-interactions.js` drift between packages).
- `scripts/build-packages.sh`: produces versioned storefront/admin zips,
  excluding `.env`, `data/`, `uploads/`, `poricroma_private/`, `*.zip`.
- Build gates: `php -l` on both API copies, JS syntax check, hash-equality check.
- Deploy checklist + rollback zip naming (`poricroma-storefront-vYYYYMMDD.zip`).
- **Exit:** one edit to canonical API → both packages updated → hashes match.

## Phase 2 — Safety foundation: backups, staging, tests (Priorities 2 + relocation Phase 0/7)
*Effort: 3–4 days. Depends on: Phase 1.*
- Status: repo side DONE — `tests/run-tests.sh` (34/34 money-flow checks green:
  login/forced-change, catalog, COD/coupon/free-shipping, idempotency, stock
  reserve/restore, transitions, tracking tokens, bKash verify + duplicate TrxID,
  sandbox/live webhooks incl. bad-signature, RBAC, backup redaction);
  `scripts/preflight.php`, `scripts/backup-site.php` (VACUUM INTO snapshot +
  sha256 manifest), `scripts/restore-check.php` — drill passes locally on a
  synthetic populated site. Server-side execution (production preflight +
  off-server backup download + restore drill) is in `docs/PHASE2-RUNBOOK.md`
  for the owner to run in cPanel Terminal; staging = demo.* preview installs.
- Server preflight: inventory live `data/`/`uploads/` (counts, sizes, orphan
  images), test PHP `open_basedir` + symlink support for sibling private dir.
- Verified backup set (off-server): cPanel backup + SQLite online backup +
  `data/` + `uploads/` + `.env`; checksum manifest; restore drill on staging.
- Automated tests for money flows: COD single-order, idempotency retry,
  coupon/free-shipping maths, variant stock reserve/restore, manual
  bKash/Nagad verify, ZiniPay webhook (valid/duplicate/bad signature),
  status transitions, RBAC boundaries, tracking tokens, backup redaction.
- Staging subdomain with sanitized data copy for pre-deploy UAT.
- **Exit:** restore from backup proven; core test suite green.

## Phase 3 — Private data relocation (relocation Phase 1)
*Effort: 1 day + 48h soak. Depends on: Phase 2.*
- Status: repo side DONE — canonical API honors `PORICROMA_PRIVATE_ROOT`
  (`<root>/database` + `<root>/media`, legacy fallback when unset; upload
  resolver + backup manifest use media root); `scripts/migrate-to-private.php`
  (dry-run/apply, copy+sha256 verify, refuse-overwrite, VACUUM INTO snapshot)
  drilled locally PASS; full suite green in BOTH layouts (36/36 legacy,
  37/37 private incl. upload-to-media + addresses-from-private); Phase 2
  scripts (preflight/backup/reset/cron) honor the private root.
  Production flip (copy → symlink uploads → env line → UAT) is owner-run
  per `docs/PHASE3-RUNBOOK.md` after a Phase 2 backup; rollback = unset env.
- Code: `PORICROMA_PRIVATE_ROOT` env in both `.env` files; `$dataDir` →
  `<root>/database`, `$uploadDir` → `<root>/media`, legacy fallback when unset;
  `pcResolveUploadFile()` uses media root. (Both API copies via Phase 1 sync.)
- Server: create `poricroma_private/`; **copy** live data + media incl.
  `.customer_key_secret`; symlink `public_html/uploads` → private `media`
  (fallback if symlinks unavailable: PHP media endpoint `/api/media/...`).
- UAT after env flip: COD order, image upload, payment verify, receipt PDF
  logo, tracking link. Rollback = unset env (originals untouched).
- **Exit:** all flows run on private dir; site redeploy zip proved harmless.

## Phase 4 — Media organisation (relocation Phase 2 + Priority 7 images)
*Effort: 2 days. Depends on: Phase 3.*
- Status: repo side DONE — uploads routed by `kind` (`products/<id>/`,
  `branding/`, `avatars/`, legacy no-kind → `products/pending`, never flat),
  storage keys returned (`key`/`keys`/`files[]`), GD thumbnails 400/800 WebP
  when available (guarded when absent — this dev machine has no GD, nightly
  CI/server exercise that path), nested-path resolver, admin media-report +
  safe-delete API (referenced=409, traversal=400, thumbs cleaned) with a
  Catalog-tab UI card, admin upload sites send kind/product_id;
  `scripts/seed-media.php` drilled (77 files copied, idempotent rerun).
  Suite green both layouts (47/47 + 48/48). Server deploy + seed run per
  `docs/PHASE4-RUNBOOK.md`; old flat refs keep resolving (Phase 5 remaps).
- Uploads routed by `kind`: `media/products/<product-id>/…`, `branding/`,
  `avatars/`; DB stores relative storage keys only, never absolute paths.
- Generate thumbnails (400/800px, WebP) at upload; strip metadata already done.
- Copy seed `watches/images/` into `media/products/seed/`.
- Admin media report: missing referenced files + orphan files (delete via
  admin only, after reference check).
- **Exit:** no new flat uploads; every product image resolves from media root.

## Phase 5 — Simplified schema design (relocation Phase 3 + Priority 3 data)
*Effort: 1–2 days, design only. Depends on: Phase 2 inventory.*
- Status: DONE (design only, no production code changed) — `docs/SCHEMA-V2.md`
  (decisions: keep text IDs; money = REAL BDT 2dp, poisha rejected for v2;
  timestamps ISO8601 UTC; FK on; `schema_version` replaces ALTER-tries) and
  `schema/schema-v2.sql` (25 tables + `customers` view, validated in SQLite:
  FK enforced, view works). Old→new mapping covers every JSON blob
  (variants/gallery/items/timeline/specs/settings/coupons) + image-ref
  rewriting rules + Phase 6 order (settings → catalog → orders → analytics).
Target: one `poricroma.db`, `foreign_keys=ON`, schema-version table (proper
migrations replacing try/catch ALTERs), indexes on slug/brand/phone/status/dates,
existing text IDs/slugs preserved (no URL breakage).

Day-to-day tables: `products`, `product_variants`, `product_images`,
`categories` + `product_categories`, `orders`, `order_items` (replaces
`items_json`), `payments`, `settings` (key/value_json for store, site-content,
filters, email, payment config), `admin_users`, `audit_log`, and a
`customers` SQL view over orders. Internal tables retained: payment drafts,
consents, stock alerts, notification outbox, SEO redirects, analytics/security
events, idempotency, inventory ledger.
- Deliverable: old→new mapping for every JSON blob (`variants_json`,
  `gallery_json`, `items_json`, specs, settings files); decide money
  representation (keep REAL BDT for compatibility vs integer minor units)
  and timestamp convention.
- **Exit:** mapping reviewed; no production code changed.

## Phase 6 — DB migration & shadow run (relocation Phases 4–5 + Priority 9 repo layer)
*Effort: 4–5 days. Depends on: Phases 4–5.*
- Status: repo side DONE — `scripts/migrate-schema-v2.php` (one-transaction
  import from v1 DB/JSON, image-ref rewriting, PASS/FAIL verification of
  counts+revenue/stock/payment sums; verify-only rerun + `--rebuild`;
  drilled PASS from JSON sources AND v1 SQLite sources); repository layer in
  canonical API behind `PC_V2_SETTINGS/CATALOG/ORDERS/PAYMENTS` flags with
  shadow-write syncs on central save paths (settings/catalog incl. inventory,
  orders create/status/bulk/cod, payment saves) and
  `GET /api/admin/schema-diagnostics`; suite green in v2 shadow mode (50/50).
  Two real bugs found+fixed by PDO testing: missing orders
  `confirmed_at/...` columns broke draft-payment commits, and
  `payments.order_id` FK-free (drafts precede orders). Server flip per
  `docs/PHASE6-RUNBOOK.md` (one domain at a time, 24–48h diagnostics each).
- Idempotent CLI migration script: imports `orders.db`/JSON into new schema in
  one transaction; rewrites image references to media keys; verification
  report must match old vs new (row counts, revenue, stock, payment sums).
- Repository layer per domain behind env flags (e.g. `PC_V2_CATALOG=1`);
  new schema shadow-written while old storage still serves reads.
- Admin Diagnostics: old-vs-new comparison per domain.
- Migrate in order: settings/content → catalog + media → orders/payments/
  customers → analytics. Each domain: flag on → 24–48h compare → next.
- **Rollback per domain:** flip flag back (writes mirrored = no data loss).
- **Exit:** all domains read/write new schema; reports equal for 48h.

## Phase 7 — Cutover & decommission (relocation Phase 6)
*Effort: 1 day + 7–14 day soak. Depends on: Phase 6.*
- Status: repo side DONE — `PC_V2_CUTOVER=1` stops legacy JSON mirror writes
  (PDO mode only, per-domain flags respected; shadow syncs run from in-memory
  arrays), missing order-write hooks added (PUT/PATCH/DELETE/clear-all),
  diagnostics reports cutover state; `scripts/archive-legacy.php` (drilled
  PASS) and `scripts/cutover-check.php` (NO-GO→GO drilled) added; both
  `DEPLOY.md` + `.env.example` updated (private root, v2 flags, cutover).
  Suite green in cutover layout (51/51). Server cutover per
  `docs/PHASE7-RUNBOOK.md` after Phase 6 flags soak 48h equal; legacy
  fallback code removal deferred to post-soak (Phase 11 cleanup).
- Per domain after soak: stop JSON mirror writes; archive legacy `data/` to
  `poricroma_private/backups/legacy-<date>/`.
- Full UAT: order→payment→dispatch→tracking, all admin tabs, SEO
  sitemap/feeds/product pages, backup download + restore.
- Remove legacy fallback paths and old `public_html/data` only after soak.
- Update both `DEPLOY.md` + `.env.example` (`PORICROMA_PRIVATE_ROOT`, layout).
- **Exit:** JSON mirrors gone; rollback now = restore archived legacy copy.

## Phase 8 — Operations automation (Priorities 3 + 8)
*Effort: 2–3 days + ongoing. Depends on: Phases 2–3 (cron/scripts can start earlier).*
- Status: repo side DONE — daily backup cron + retention + optional rclone
  (Phase 2 automation) extended with `scripts/server/watchdog.php` (webhook
  failures, stale pending payments, stuck outbox, security/auth spikes,
  lockouts, disk, backup freshness, DB integrity, drill marker; exit 0/1/2,
  `--json`, `--send` email), monthly `restore-drill.sh` (drilled PASS),
  installer now adds watchdog 08:17 + drill monthly crons; email failures
  persisted to outbox as `status=failed` (no longer suppress retries);
  diagnostics endpoint/UI gained an ops section (integrity, sizes, counts,
  media missing/orphans, security/outbox/stale-payment/backup/disk).
  Suite green all layouts (51–54 checks incl. email-failure persistence).
  Owner: run updated installer once on server (`docs/OPERATIONS.md`).
- Daily cron: SQLite online backup → `poricroma_private/backups/` (14-day
  retention) + weekly off-server copy; quarterly restore drill.
- Watchdog alerts (email/WhatsApp digest): failed ZiniPay webhooks, payments
  pending verification too long, email failures, stuck outbox queue,
  CSP/security-event spikes, login lockouts, disk growth, backup failures.
- Admin Diagnostics: `integrity_check`, DB size, table counts, missing/orphan
  media, SQLite-vs-legacy reconciliation (until Phase 7 completes).
- **Exit:** a broken webhook/backup is noticed by alert, not by a customer.

## Phase 9 — Fulfilment & customer communication (Priorities 4–6)
*Effort: 1–3 weeks. Depends on: Phases 3–6 stable.*
- Courier APIs (Steadfast/Pathao/RedX where offered): create consignment from
  confirmed order, sync AWB + attempts + NDR/RTO reason + COD remittance;
  SLA boards for unconfirmed / ready-to-dispatch / NDR follow-up / overdue COD;
  customer RTO-risk signals from order history.
- WhatsApp Business API + SMS fallback: confirmation, dispatch, delivered,
  payment and back-in-stock templates (Bangla/English), consent suppression,
  delivery receipts, retry/dead-letter in outbox.
- Abandoned checkout + manual-payment completion: reminder with secure link,
  payment expiry timer, duplicate-TrxID detection, funnel reporting
  (draft → initiated → submitted → verified).
- **Exit:** staff no longer copy CSVs/portals or chase payments manually.

**Status:** ✅ repo side done — outbox dispatch/retry + receipts, courier adapters
(Steadfast/Pathao/RedX + mock) + webhook/board/RTO risk, notification +
courier settings, checkout funnel + abandoned-checkout reminders, CLI dispatch
cron, admin panels, tests, runbook. Local suite: legacy 73/73, private 74/74.
(v2/cutover need `pdo_sqlite` — unavailable on dev machine, present on prod.)

## Phase 10 — Performance & scalability (Priority 7)
*Effort: 3–5 days. Depends on: Phases 4 (thumbnails) & 6 (SQL aggregation).*
- Responsive WebP/AVIF images, lazy-loading, explicit dimensions (CLS).
- Build-time minify/concatenate + content-hash cache-busting (replaces manual `?v=`).
- Short-cache public catalog/settings/filters with ETags.
- Paginate admin orders/customers/payments; precompute analytics summaries
  (stop loading all orders/events per request); tune indexes.
- **Exit:** measurably better mobile LCP/INP; admin lists stay fast as data grows.

## Phase 11 — Code modularisation (Priority 9)
*Effort: 1–2 weeks incremental. Depends on: Phases 1, 2, 6.*
- Split `api/index.php` into modules: bootstrap, config, db, auth, orders,
  catalog, payments, email, analytics, seo, routes — one module at a time,
  tests (Phase 2) guarding each move.
- Split admin's single `index.html` into section templates/JS modules.
- Keep cPanel deployment simple (static files, no server build step in prod).
- **Exit:** no single file > ~2,000 lines; changes reviewable by module.

## Phase 12 — Storefront growth & UX (Priority 10)
*Effort: ongoing. Depends on: Phases 8–10.*
- Deeper server-rendered SEO listing/product content (JSON-LD already exists),
  shareable filter/search URLs, fuzzy search + synonyms.
- Verified reviews tied to delivered orders; customer warranty-claim portal
  (photo upload, status, SLA); bundles, loyalty/referral coupons with expiry
  and per-customer limits; recently-viewed/compare.
- Accessibility pass: modal keyboard/focus handling, contrast, labels,
  reduced-motion; Bangla/English toggle if audience data supports it.
- **Exit:** features ship behind measurement (analytics funnel) one at a time.

---

## Roadmap at a glance

| Phase | Name | Effort | Downtime risk |
|---|---|---|---|
| 0 | Git baseline ✅ | done (`6cae010`) | none |
| 1 | Single source + packaging | 2–3 d | none |
| 2 | Backups, staging, tests | 3–4 d | none |
| 3 | Private data relocation | 1 d + soak | none (env flip) |
| 4 | Media organisation | 2 d | none |
| 5 | Schema design | 1–2 d | none |
| 6 | Migration + shadow run | 4–5 d | none (flags) |
| 7 | Cutover + decommission | 1 d + soak | minutes |
| 8 | Ops automation/alerts | 2–3 d | none |
| 9 | Courier + WhatsApp + checkout recovery | 1–3 wks | none |
| 10 | Performance | 3–5 d | none |
| 11 | Modularisation | 1–2 wks incr. | low (tested moves) |
| 12 | Growth features | ongoing | none |

## Appendix — where the earlier plans went

General improvement plan (Priority 1–10) → Phase 1 (single source), Phase 2
(tests/staging), Phase 8 (monitoring/backups), Phase 9 (courier/WhatsApp/
checkout recovery), Phase 10 (performance), Phase 11 (modularisation),
Phase 12 (growth/UX); data-integrity items also in Phases 5–7.

Database-relocation plan (Phases 0–8) → Phase 2 (discovery/backup),
Phase 3 (relocation), Phase 4 (media), Phase 5 (schema), Phase 6
(migration/shadow), Phase 7 (cutover), Phase 8 (backups/monitoring);
its documentation step is Phase 7 `DEPLOY.md` updates.

**Definition of done (whole plan):** code zips overwrite safely with zero data
touch; one tested API source; one private `poricroma.db` + organized `media/`;
courier/notifications automated; alerts catch breakages first; pages fast on
mobile; new storefront features measured before/after.
