# Publishing preview websites from GitHub → cPanel (separate from production)

Goal: every push to `main` on GitHub publishes a **real PHP preview install**:

- Storefront preview: **https://demo.poricroma.store** → `~/git_sites/storefront`
- Admin preview: **https://admin.demo.poricroma.store** → `~/git_sites/admin`

These have their own `.env`, `data/` (database) and `uploads/` — completely
separate from production (`public_html`, admin site root). The FTP account is
rooted at `~/git_sites` only, so the GitHub workflow **cannot** touch production.

> Current state: the old `git.*` domains serve static Cloudflare Worker
> previews (display-only, no backend) and are superseded by the real
> `demo.*` preview installs below. The Worker previews can be retired anytime.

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
   | `demo.poricroma.store` | `/home/CPUSER/git_sites/storefront` |
   | `admin.demo.poricroma.store` | `/home/CPUSER/git_sites/admin` |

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
   PORICROMA_PUBLIC_BASE_URL=https://demo.poricroma.store
   PORICROMA_ADMIN_HOST=admin.demo.poricroma.store
   PORICROMA_ALLOWED_HOSTS=demo.poricroma.store,admin.demo.poricroma.store
   PORICROMA_BOOTSTRAP_ADMIN_USERNAME=admin@poricroma.store
   PORICROMA_BOOTSTRAP_ADMIN_PASSWORD=PUT_A_STRONG_PASSWORD_HERE
   ```

   `~/git_sites/admin/.env`
   ```ini
   PORICROMA_STOREFRONT_ROOT=/home/CPUSER/git_sites/storefront
   PORICROMA_ADMIN_HOST=admin.demo.poricroma.store
   PORICROMA_PUBLIC_BASE_URL=https://demo.poricroma.store
   PORICROMA_ALLOWED_HOSTS=demo.poricroma.store,admin.demo.poricroma.store
   ```

## Step 3 — First deploy + verify (owner)
1. GitHub → Actions → **Publish preview websites (cPanel)** → Run workflow.
2. Sign in at the preview admin with `admin@poricroma.store`
   + bootstrap password → change it → delete the two `PORICROMA_BOOTSTRAP_*`
   lines from the preview storefront `.env`.
   (Locked out later? Use `scripts/reset-admin-password.php` in the preview root.)
3. Test: add a product, place a test COD order on the preview storefront,
   confirm it appears **only** in preview admin.

## Step 4 — DNS + SSL verification for the demo domains
1. Cloudflare → DNS: records `demo` and `admin.demo` must point to your server
   IP (same origin IP as the existing `@` record). Keep them **DNS only (grey)**
   until certificates are installed — AutoSSL validates more reliably direct.
2. cPanel → SSL/TLS Status → select both demo domains → **Run AutoSSL**.
3. Verify https://demo.poricroma.store and the admin login over HTTPS.
4. Optional later: switch records to Proxied (orange) + SSL Full (strict).
   Grey/DNS-only works permanently too and avoids cache/WAF surprises on admin.

## Notes
- Preview starts **empty** (fresh DB). Optional seeding later: public catalogue
  only — never copy production orders/customers/payments/admin users.
- Production publishing is a separate, later decision — this workflow can only
  reach `~/git_sites` by construction of the FTP account home directory.
- After master-plan Phase 3 (`PORICROMA_PRIVATE_ROOT`), point both preview
  `.env` files at a preview private dir instead of docroot `data/`.
