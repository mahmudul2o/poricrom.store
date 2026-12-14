# Poricroma — Owner Preferences & Project Handover (read this first)

> **For any AI / developer starting here:** read this file and `PLAN.md`,
> run `git log --oneline -5 && git status`, then run
> `bash scripts/sync-sources.sh` to confirm a clean tree before touching code.
> Update the **Current status** section below after every phase, and push.

## Owner preferences (always follow)

1. **Never lose code.** After every meaningful change: run the build gates,
   `git add -A`, commit with a clear message, and `git push` to GitHub
   (`origin main`). Never leave finished work unpushed/local-only.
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
  (`origin`, branch `main`). Backup remote `old`:
  https://github.com/mahmudul2o/poricrom.store — keep both pushed after
  every commit until tyler/Cloudflare is proven, then `old` is archive-only.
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
- ▶️ Next: **Phase 2** — verified backups/restore drill, server preflight
  (open_basedir/symlink tests), staging + money-flow test suite.
- Preview publishing via **Cloudflare Pages** (see `docs/PUBLISHING.md`):
  owner creates two Pages projects from this repo — storefront
  (`bash scripts/build-pages-preview.sh storefront` → `dist-pages/storefront`,
  custom domain `git.poricroma.store`) and admin (`… admin` →
  `dist-pages/admin`, custom domain `git.admin.poricroma.store`).
  Cloudflare auto-creates DNS/SSL (no IP, no manual A records, no cPanel).
  Static preview only: build snapshots production public GET data; PHP
  features (orders/payments/admin login) do not run in preview.
  Storefront preview verified live by owner at https://git.poricroma.store
  (Worker `git-poricroma-storefront`, Ready deployment). Admin preview
  verified live by owner at https://git.admin.poricroma.store
  (Worker `git-poricroma-admin`, Ready deployment).
- One-time admin password reset: `scripts/reset-admin-password.php`
  (run once on production server via cPanel Terminal; CLI-only, generates
  the temporary password on-server, sets must-change, invalidates sessions).
- Owner: Mahmudul Hasan (GitHub accounts: `tylerdurden-git` primary repo /
  Cloudflare test, `mahmudul2o` backup repo). Update this section per phase.
