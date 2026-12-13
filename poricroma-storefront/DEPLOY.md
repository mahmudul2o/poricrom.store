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
