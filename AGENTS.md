# Poricroma — Owner Preferences & Project Handover (read this first)

> **For any AI / developer starting here:** read this file and `PLAN.md`,
> run `git log --oneline -5 && git status`, then run
> `bash scripts/sync-sources.sh` to confirm a clean tree before touching code.
> Update the **Current status** section below after every phase, and push.

## Owner preferences (always follow)

1. **Never lose code — always upload to BOTH GitHub accounts.** After every
   meaningful change: run the build gates, `git add -A`, commit with a clear
   message, then push to **both** remotes: `git push origin main` (tylerdurden-git)
   AND `git push old main` (mahmudul2o). Never push to only one account, and
   never leave finished work unpushed/local-only.
2. **Work phase by phase.** One phase from `PLAN.md` at a time; verify it
   (build/tests/UAT) before starting the next. Report evidence: commit hash,
   test/build output, zip names — not just claims.
3. **Communicate simply.** Owner prefers short, plain-English, direct answers
   with numbered steps for anything they must do manually (e.g. GitHub/cPanel
   clicks). Avoid long theory unless a plan is explicitly requested.
4. **Safety first with data.** Copy before move, backup before deploy/deploy-over,
   keep a rollback path. Never delete/move live server data, change production
   `.env`, DNS, or DB without explicit owner instruction in that session.
5. **Secrets never leave the machine.** Never commit or print real `.env`
   values, tokens, private keys, or `.customer_key_secret`. `.gitignore`
   already excludes them — if anything secret gets staged, unstage and fix first.
6. **Keep this file current.** When the owner states a new preference, decision,
   or phase completes: update this file (and `PLAN.md` status), commit, push.

## GitHub (source of safety)

- Primary repo: https://github.com/tylerdurden-git/poricroma.store
  (`origin`, branch `main`). Second account repo (always keep in sync,
  permanent owner rule): https://github.com/mahmudul2o/poricrom.store
  (remote `old`). **Every commit is pushed to BOTH remotes, always.**
- On the owner's PC, push works via SSH aliases: `github-tyler`
  (key `~/.ssh/poricroma_tyler`, account tylerdurden-git — primary) and
  `github-poricroma` (key `~/.ssh/poricroma_github`, account mahmudul2o — backup).
  A fresh clone/AI machine must set up its own GitHub SSH key and use
  `git@github.com:tylerdurden-git/poricroma.store.git`.
- Clone start: `git clone git@github.com:tylerdurden-git/poricroma.store.git`

## Project facts

- **Poricroma Horology** — Bangladeshi (BD) watch e-commerce.
  Storefront `poricroma.store`, admin `admin.poricroma.store` (cPanel shared
  hosting, Apache/LiteSpeed, PHP, SQLite WAL + JSON fallback, timezone Asia/Dhaka, BDT).
- Two deploy packages in repo: `poricroma-storefront/`, `poricroma-admin/`.
  **Edit canonical sources only** (Phase 1):
  `canonical/api/index.php` and `canonical/shared/*` are the masters;
  `*/api/index.php` and common `*/shared/*` in the packages are generated copies.
  After editing canonical: `bash scripts/sync-sources.sh`.
  Build deploy zips: `bash scripts/build-packages.sh` → `dist/*.zip`
  (excludes `.env`, DB, live `data/*`, `uploads/*` contents — safe to extract over live site).
- Local dev machine: Ubuntu, `php` CLI (note: no `pdo_sqlite` locally — API
  falls back to JSON mode in smoke tests; production uses PDO SQLite), `node`, `zip`.
- Payments: COD default; manual bKash/Nagad (personal) with TrxID verification;
  ZiniPay gateway with webhook auto-confirm. See `PLAN.md` Phase 9 for automation plans.
- Live server data (DB, JSON mirrors, uploads, `.env`) exists **only on the
  server** — never in Git. `data/bangladesh-addresses.json` is the one tracked
  reference dataset.

## Target direction (from `PLAN.md` — the master plan)

- Website **code** folders (`public_html/`, `admin_site/`) must be redeploy-safe.
- All **data** moves outside web roots to `poricroma_private/`
  (single SQLite `database/poricroma.db`, `media/products|branding|avatars/`,
  `secrets/`, `backups/`) via `PORICROMA_PRIVATE_ROOT` env (Phase 3).
- Then simplify DB to one normalized SQLite schema (Phases 5–7), automate
  courier/WhatsApp/notifications (Phase 9), performance (10),
  modularisation (11), growth features (12). Follow phase order in `PLAN.md`.

## Current status

- ✅ Phase 0 — Git baseline (`6cae010`), pushed to GitHub.
- ✅ Phase 1 — Canonical API/shared sources + sync/build scripts (`e97456b`);
  drift in `modern-interactions.js` resolved; `php -l` + `node --check` gates;
  versioned zips build to `dist/`; smoke-tested from built zip.
- ✅ Phase 2 (repo side) — `tests/run-tests.sh` 34/34 green; preflight /
  backup (VACUUM INTO + sha256 manifest) / restore-check scripts drilled
  locally. Automation added: `scripts/server/install-automation.sh` +
  `backup-cron.sh` (daily cron: backup → restore-check → prune → optional
  rclone off-site) and nightly-tests GitHub workflow — verified locally;
  owner runs installer once on server (`docs/PHASE2-RUNBOOK.md`).
- ✅ Phase 3 (repo side) — API honors `PORICROMA_PRIVATE_ROOT`
  (`database/` + `media/`, legacy fallback); `migrate-to-private.php`
  drilled PASS; suite green in both layouts (36/36 + 37/37); Phase 2 scripts
  honor private root. Production flip pending owner (`docs/PHASE3-RUNBOOK.md`:
  backup → copy → symlink uploads → env line → UAT, 48h soak).
- ✅ Phase 4 (repo side) — kind-routed uploads (`products/<id>|pending`,
  `branding/`, `avatars/`), storage keys in responses, GD thumbnails 400/800
  when available, nested media resolver, admin media-report + safe-delete
  (API + Catalog-tab UI), `seed-media.php` drilled (77 files). Suite green
  both layouts (47/47 + 48/48; thumbs path needs GD — absent locally).
  Server deploy/seed/UAT pending owner (`docs/PHASE4-RUNBOOK.md`).
- ✅ Phase 5 (design) — `docs/SCHEMA-V2.md` + `schema/schema-v2.sql`
  (25 tables + customers view, SQLite-validated): text IDs kept, money =
  REAL BDT 2dp, timestamps ISO8601 UTC, full old→new JSON-blob mapping +
  image-ref rewriting rules. No production code changed.
- ✅ Phase 6 (repo side) — `migrate-schema-v2.php` drilled PASS (JSON + v1
  SQLite sources, verify/rebuild); v2 repository reads behind `PC_V2_*` flags
  with shadow-write syncs; `/api/admin/schema-diagnostics`; suite v2 mode
  50/50 (PDO+GD locally via extracted extensions). Server flip pending owner
  (`docs/PHASE6-RUNBOOK.md`, one domain at a time). Also fixed en route:
  missing orders `confirmed_at…` columns (broke PDO draft-payment commits).
- ✅ Phase 7 (repo side) — `PC_V2_CUTOVER=1` stops JSON mirror writes
  (PDO-only, per-domain); order PUT/PATCH/DELETE/clear-all shadow hooks;
  `archive-legacy.php` + `cutover-check.php` drilled (PASS / NO-GO→GO);
  DEPLOY.md + .env.example updated both packages; suite cutover mode 51/51
  (all four layouts green). Server cutover pending owner
  (`docs/PHASE7-RUNBOOK.md`) after Phase 6 soak.
- ✅ Phase 8 (repo side) — watchdog (`scripts/server/watchdog.php`: webhook
  failures, stale payments, outbox/email failures, security/auth spikes,
  lockouts, disk, backup freshness, integrity, drill marker; exit 0/1/2,
  `--json`/`--send`), monthly restore-drill script, installer crons updated,
  email failures persisted (`status=failed`, retries not suppressed),
  diagnostics ops section + admin UI panel. Suite green all layouts
  (51–54 checks). Owner runs updated installer once (`docs/OPERATIONS.md`).
- ✅ Phase 9 (repo side) — outbox dispatch/retry + receipts, courier adapters
  (Steadfast/Pathao/RedX + mock) + webhook/SLA board/RTO risk, notification +
  courier settings, checkout funnel + abandoned-checkout reminders, CLI dispatch
  cron, admin panels, tests, runbook. Suite: legacy 73/73, private 74/74
  (v2/cutover need pdo_sqlite — dev machine lacks it, prod has it).
  Owner: run `scripts/server/install-automation.sh` once on server to install
  the every-10-min outbox-dispatch cron (`docs/PHASE9-RUNBOOK.md`).
- Preview publishing (see `docs/PUBLISHING.md`): static Cloudflare Worker
  previews at `git.*` are display-only/superseded. Real separate cPanel
  preview installs use **https://demo.poricroma.store** +
  **https://admindemo.poricroma.store** (`~/git_sites/storefront` +
  `~/git_sites/admin`, own `.env`/DB/uploads, production untouched),
  published from GitHub via FTP Actions workflow. Step 1 (repo) done;
  owner created the demo subdomains + Cloudflare DNS — pending FTP
  account, GitHub secrets, preview `.env` files, first deploy + AutoSSL.
- One-time admin password reset: `scripts/reset-admin-password.php`
  (run once on production server via cPanel Terminal; CLI-only, generates
  the temporary password on-server, sets must-change, invalidates sessions).
- Owner: Mahmudul Hasan (GitHub accounts: `tylerdurden-git` primary repo /
  Cloudflare test, `mahmudul2o` backup repo). Update this section per phase.
