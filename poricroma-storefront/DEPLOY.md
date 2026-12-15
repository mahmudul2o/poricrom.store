# Poricroma storefront package (poricroma.store)

Code and static pages only. It does NOT contain your live data: `data/` (database, settings),
`uploads/` and your `.env` are not in this zip, so extracting it over the existing site will not overwrite them.

## Install / upgrade
1. Back up the whole site first (cPanel > Backup, or download `data/` and `uploads/`).
2. Upload this zip to the storefront folder (usually `public_html`) and Extract. Overwrite when asked.
3. DELETE the old `public_html/admin/` folder. The admin now lives on its own site.
4. Open your existing `.env` and add this line (see `.env.example`):
   `PORICROMA_ADMIN_HOST=admin.poricroma.store`
   Keep `PORICROMA_PUBLIC_BASE_URL=https://poricroma.store`.
5. Visit https://poricroma.store and place a test order. Then install the admin package.

## What changed
- `/admin` returns 404 on the storefront; `/api/admin/*` is refused on any host except the admin host.
- Admin sessions are ignored on the storefront host.
- `api/index.php` now understands PORICROMA_ADMIN_HOST and PORICROMA_STOREFRONT_ROOT (used by the admin package).

New install instead of upgrade? Also set PORICROMA_BOOTSTRAP_ADMIN_USERNAME / PASSWORD in `.env` once, sign in on the admin site, change the password, then remove those lines.

## Data layout & schema v2 (Phases 3–7)
- Preferred: set `PORICROMA_PRIVATE_ROOT=/home/CPANELUSER/poricroma_private` in `.env` —
  database in `<root>/database`, uploads in `<root>/media` (outside every web root).
  Redeploying this zip never touches data, `.env` or uploads.
- Schema v2 (`poricroma.db`) is enabled per domain, in order, only after
  `/api/admin/schema-diagnostics` reports equal for 24–48h per domain:
  `PC_V2_SETTINGS=1`, then `PC_V2_CATALOG=1`, `PC_V2_ORDERS=1`, `PC_V2_PAYMENTS=1`
  (add the same lines to the admin `.env`). Rollback = delete the flag line.
- Final cutover (`PC_V2_CUTOVER=1`, stops legacy JSON mirror writes) only after
  `scripts/cutover-check.php` prints `CUTOVER: GO` and legacy data is archived
  with `scripts/archive-legacy.php`. See `docs/PHASE3-RUNBOOK.md`,
  `docs/PHASE6-RUNBOOK.md`, `docs/PHASE7-RUNBOOK.md` in the GitHub repo.
