# Publishing preview websites from GitHub → cPanel (separate from production)

Goal: every push to `main` on GitHub publishes a **real PHP preview install**:

- Storefront preview: **https://git.poricroma.store** → `~/git_sites/storefront`
- Admin preview: **https://git.admin.poricroma.store** → `~/git_sites/admin`

These have their own `.env`, `data/` (database) and `uploads/` — completely
separate from production (`public_html`, admin site root). The FTP account is
rooted at `~/git_sites` only, so the GitHub workflow **cannot** touch production.

> Current state: the `git.*` domains temporarily serve static Cloudflare Worker
> previews (display-only, no backend). Step 4 below switches them to cPanel.

## Step 1 — Repo side ✅ DONE
`.github/workflows/publish-preview.yml`: on push to `main` it runs
`scripts/build-packages.sh preview` (sync + `php -l` + `node --check`), then
FTP-deploys both zips with `dangerous-synchronize: false` (server `.env`,
`data/`, `uploads/` never deleted). Until the secrets below exist it skips itself.

## Step 2 — cPanel prep (owner, ~15 min)
Replace `CPUSER` with your real cPanel username.

1. **Subdomains** (cPanel → Domains → Create a new domain, twice):

   | Subdomain | Document root |
   |---|---|
   | `git.poricroma.store` | `/home/CPUSER/git_sites/storefront` |
   | `git.admin.poricroma.store` | `/home/CPUSER/git_sites/admin` |

2. **FTP account** (cPanel → FTP Accounts → Add FTP account):
   - Login: `gitdeploy@poricroma.store`, strong password (save it)
   - Directory: `/home/CPUSER/git_sites`

3. **GitHub secrets** (repo → Settings → Secrets and variables → Actions), x3:

   | Name | Value |
   |---|---|
   | `PREVIEW_FTP_SERVER` | `ftp.poricroma.store` (or your server hostname/IP) |
   | `PREVIEW_FTP_USERNAME` | `gitdeploy@poricroma.store` |
   | `PREVIEW_FTP_PASSWORD` | password from step 2 |

4. **Preview `.env` files** (File Manager, one time, in each docroot):

   `~/git_sites/storefront/.env`
   ```ini
   PORICROMA_PUBLIC_BASE_URL=https://git.poricroma.store
   PORICROMA_ADMIN_HOST=git.admin.poricroma.store
   PORICROMA_ALLOWED_HOSTS=git.poricroma.store,git.admin.poricroma.store
   PORICROMA_BOOTSTRAP_ADMIN_USERNAME=admin@poricroma.store
   PORICROMA_BOOTSTRAP_ADMIN_PASSWORD=PUT_A_STRONG_PASSWORD_HERE
   ```

   `~/git_sites/admin/.env`
   ```ini
   PORICROMA_STOREFRONT_ROOT=/home/CPUSER/git_sites/storefront
   PORICROMA_ADMIN_HOST=git.admin.poricroma.store
   PORICROMA_PUBLIC_BASE_URL=https://git.poricroma.store
   PORICROMA_ALLOWED_HOSTS=git.poricroma.store,git.admin.poricroma.store
   ```

## Step 3 — First deploy + verify (owner)
1. GitHub → Actions → **Publish preview websites (cPanel)** → Run workflow.
2. Sign in at the preview admin (after Step 4 DNS) with `admin@poricroma.store`
   + bootstrap password → change it → delete the two `PORICROMA_BOOTSTRAP_*`
   lines from the preview storefront `.env`.
   (Locked out later? Use `scripts/reset-admin-password.php` in the preview root.)
3. Test: add a product, place a test COD order on the preview storefront,
   confirm it appears **only** in preview admin.

## Step 4 — DNS cutover from Cloudflare Workers to cPanel
1. In both Worker projects (`git-poricroma-storefront`, `git-poricroma-admin`):
   **Settings → Domains & Routes** → remove the custom domain. (Retires static previews.)
2. Cloudflare → DNS: add A records **`git`** and **`git.admin`** → your server IP
   (same origin IP as the existing `@` record), TTL Auto, **DNS only (grey)** first.
3. cPanel → AutoSSL for both subdomains; verify HTTPS + admin login.
4. Optional later: switch records to Proxied (orange) + SSL Full (strict).
   Grey/DNS-only works permanently too and avoids cache/WAF surprises on admin.
   Rollback: delete the A records, re-add Worker custom domains.

## Notes
- Preview starts **empty** (fresh DB). Optional seeding later: public catalogue
  only — never copy production orders/customers/payments/admin users.
- Production publishing is a separate, later decision — this workflow can only
  reach `~/git_sites` by construction of the FTP account home directory.
- After master-plan Phase 3 (`PORICROMA_PRIVATE_ROOT`), point both preview
  `.env` files at a preview private dir instead of docroot `data/`.
