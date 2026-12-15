# Phase 7 runbook — cutover & decommission (owner)

Repo side is done: with `PC_V2_CUTOVER=1` the legacy JSON mirrors stop being
written (PDO mode, per-domain flags) and all reads/writes run on schema v2.
Verified locally: legacy 48/48, private 49/49, v2 shadow 50/50, cutover 51/51.

**Prerequisites:** Phase 6 flags all on + diagnostics equal for 48h, Phase 2 backup done.

## 1. Deploy latest code (flags already on, cutover still off)
Deploy fresh zips to storefront + admin. Smoke-test.

## 2. Archive legacy data (before mirrors stop)
Upload `scripts/archive-legacy.php` + `scripts/cutover-check.php` to the server, then Terminal:
```
php archive-legacy.php ~/poricroma_private/database ~/poricroma_private/backups
php archive-legacy.php ~/poricroma_private/database ~/poricroma_private/backups --apply
```
Expect `ARCHIVE VERIFY: PASS`. Originals untouched. (Legacy path instead of
private if Phase 3 flip is not done: `~/public_html/data`.)

## 3. Go / no-go check
```
php cutover-check.php ~/public_html /home/CPUSER/poricroma_private
```
Must print `CUTOVER: GO`. Any FAIL = fix that reason first (usually a flag
line missing in one `.env`, or diagnostics not equal).

## 4. Enable cutover
Add to **both** `.env` files: `PC_V2_CUTOVER=1`
JSON mirrors (`orders.json`, `watches.json`, `payments.json`, settings JSONs)
stop updating from this moment; `poricroma.db` is the only live store.

## 5. Full UAT (all must pass)
- [ ] Order → payment (bKash manual + gateway) → dispatch status → tracking link
- [ ] Every admin tab loads (orders, payments, catalog, customers, warranty, analytics, coupons, categories, filters, content, delivery, email, users, backup)
- [ ] Product + SEO pages: `/watches/<slug>`, `/home/categories/<slug>`, `/sitemap.xml`, `/robots.txt`, feeds
- [ ] Backup download works (`/api/backup`) and `restore-check.php` passes on a fresh automated backup
- [ ] Diagnostics endpoint: all equal true, cutover true

## 6. Soak 7–14 days, then finish
- Keep the legacy archive + old `data/` copies untouched during soak.
- **Rollback during soak:** remove `PC_V2_CUTOVER=1` (mirrors resume; v1 DB
  still receives writes via shadow paths) — or full restore from the Phase 7 archive.
- After clean soak: legacy fallback code removal is a follow-up code commit
  (Phase 11 modularisation removes the v1 loaders); archive stays as the
  last-resort rollback copy. Do not delete the archive.

Notes:
- Mirror files may still exist with old timestamps — that is expected; they are stale by design after cutover.
- Media files are unaffected (private `media/` keeps serving via uploads symlink).
