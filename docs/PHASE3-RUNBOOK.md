# Phase 3 runbook — move data outside the web roots (owner, one time)

Repo side is done and tested (both legacy and private layouts: 36/36 + 37/37
checks). These steps flip **production** safely. Estimated time: 20 minutes
+ 48h soak. **Do not skip the backup in step 1.**

## 1. Backup first (mandatory)
Run the Phase 2 backup (automated cron or manual `backup-site.php`) and keep
the downloaded off-server copy. No backup = do not proceed.

## 2. Deploy the new code (safe before flip)
Deploy the latest zips (`scripts/build-packages.sh`) to storefront + admin as
usual. With `PORICROMA_PRIVATE_ROOT` unset the code still uses in-tree
`data/` + `uploads/` — nothing changes yet. Quick smoke: site loads, admin login works.

## 3. Copy data to the private dir (dry-run, then apply)
Upload `scripts/migrate-to-private.php` to the storefront root, then in Terminal:
```
cd ~/public_html
php migrate-to-private.php ~/public_html ~/poricroma_private
php migrate-to-private.php ~/public_html ~/poricroma_private --apply
```
Expect `MIGRATION VERIFY: PASS`. The script refuses to overwrite an existing
private database. Copies: `data/* → poricroma_private/database/`
(incl. `.customer_key_secret`), `uploads/* → poricroma_private/media/`,
`orders.db` via consistent snapshot. Originals stay untouched.

## 4. Symlink uploads (Terminal, one command per site)
```
mv ~/public_html/uploads ~/public_html/uploads-legacy
ln -s ~/poricroma_private/media ~/public_html/uploads
```
Same for the admin site root (`mv <admin_root>/uploads <admin_root>/uploads-legacy`,
`ln -s ~/poricroma_private/media <admin_root>/uploads`).
Verify: `ls ~/public_html/uploads` shows your uploaded files.

## 5. Flip the env (both hosts)
Add this line to **both** `.env` files (storefront + admin in File Manager):
```
PORICROMA_PRIVATE_ROOT=/home/CPUSER/poricroma_private
```
(Replace `CPUSER` with your real cPanel username.)

## 6. UAT checklist (all must pass)
- [ ] Storefront home/watches load; product images show
- [ ] Place a test COD order → appears in admin
- [ ] Upload a product image in admin → saved under `~/poricroma_private/media/` (check File Manager/Terminal)
- [ ] Verify a manual bKash payment in admin
- [ ] Send/download receipt PDF (logo renders)
- [ ] Tracking link for the test order opens

## 7. Soak + rollback
- Keep `uploads-legacy/` and the old in-tree `data/` untouched for 48h.
- **Rollback (any problem):** remove the `PORICROMA_PRIVATE_ROOT` line from
  both `.env` files, replace the symlink with `uploads-legacy`
  (`rm ~/public_html/uploads && mv ~/public_html/uploads-legacy ~/public_html/uploads`),
  same for admin. Site returns to legacy data immediately.
- After 48h clean UAT: archive `uploads-legacy` into your backup area;
  Phase 4 then reorganises `media/` into `products/branding/avatars`.

Notes:
- Redeploying code zips after the flip can never touch the database/media:
  zips exclude `data/`/`uploads/` contents by construction.
- Phase 2 scripts (`preflight.php`, `backup-site.php`, `reset-admin-password.php`,
  backup cron) already honor `PORICROMA_PRIVATE_ROOT` automatically.
