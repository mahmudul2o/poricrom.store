# Phase 4 runbook — media organisation (owner, after deploy)

Repo side is done and tested in both layouts (47/47 legacy, 48/48 private).
New uploads are routed by kind and thumbnailed; old flat files keep working.

## 1. Deploy latest code
Deploy fresh zips (`scripts/build-packages.sh`) to storefront + admin as usual.
No env change needed for Phase 4 itself.

## 2. Copy seed images into media (once, server Terminal)
Upload `scripts/seed-media.php` to the storefront root, then:
```
cd ~/public_html
php seed-media.php ~/public_html ~/poricroma_private/media
```
(If Phase 3 flip is not done yet, omit the second argument — it uses
`uploads/` — or pass your uploads path.) Expect `copied=77 conflicts=0`.
Safe to re-run (identical files are skipped). Delete the script after.

## 3. Verify in admin
Admin → **Catalog tab → Media Files → Refresh report**:
- Totals by folder (products/branding/avatars/root legacy/thumbs)
- Missing referenced files list (fix in product edit if any appear)
- Orphan files list — review, then Delete only files you recognise as unused
  (referenced files are blocked by the server with 409)

## 4. Upload smoke test
Upload one product image, one branding logo and one avatar in admin, then
confirm in File Manager:
- `media/products/<id-or-pending>/…` (+ `thumbs/…-400.webp`, `…-800.webp` when GD is available)
- `media/branding/…`, `media/avatars/…`
Old flat files in the media root remain served; Phase 5 maps DB references
to the new storage keys during schema migration.
