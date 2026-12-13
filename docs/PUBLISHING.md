# Publishing preview websites from GitHub

Goal: every push to `main` on GitHub automatically publishes the latest code to

- Storefront preview: **https://git.poricroma.store**
- Admin preview: **https://git.admin.poricroma.store**

These are separate preview installs on the same hosting (their own `.env`,
`data/` and `uploads/`) — they never touch production `poricroma.store` data.

## One-time setup (owner, ~15 minutes)

Replace `CPUSER` below with your real cPanel username (shown in cPanel sidebar/top).

### 1. Create the two subdomains in cPanel
cPanel → Domains → Create a new domain, twice:

| Subdomain | Document root |
|---|---|
| `git.poricroma.store` | `/home/CPUSER/git_sites/storefront` |
| `git.admin.poricroma.store` | `/home/CPUSER/git_sites/admin` |

Then AutoSSL → run for both. (DNS is automatic — same server.)

### 2. Create a scoped FTP account
cPanel → FTP Accounts → Add FTP account:
- Login: `gitdeploy@poricroma.store`, strong password (save it)
- Directory: `/home/CPUSER/git_sites`

### 3. Add GitHub secrets
GitHub repo → Settings → Secrets and variables → Actions → *New repository secret*, x3:

| Name | Value |
|---|---|
| `PREVIEW_FTP_SERVER` | `ftp.poricroma.store` (or server IP/hostname from cPanel) |
| `PREVIEW_FTP_USERNAME` | `gitdeploy@poricroma.store` |
| `PREVIEW_FTP_PASSWORD` | the FTP password from step 2 |

### 4. Create preview `.env` files (one time)
File Manager → open each preview docroot → create `.env` with exactly this:

**`/home/CPUSER/git_sites/storefront/.env`**
```ini
PORICROMA_PUBLIC_BASE_URL=https://git.poricroma.store
PORICROMA_ADMIN_HOST=git.admin.poricroma.store
PORICROMA_ALLOWED_HOSTS=git.poricroma.store,git.admin.poricroma.store
PORICROMA_BOOTSTRAP_ADMIN_USERNAME=previewadmin
PORICROMA_BOOTSTRAP_ADMIN_PASSWORD=PUT_A_STRONG_PASSWORD_HERE
```

**`/home/CPUSER/git_sites/admin/.env`**
```ini
PORICROMA_STOREFRONT_ROOT=/home/CPUSER/git_sites/storefront
PORICROMA_ADMIN_HOST=git.admin.poricroma.store
PORICROMA_PUBLIC_BASE_URL=https://git.poricroma.store
PORICROMA_ALLOWED_HOSTS=git.poricroma.store,git.admin.poricroma.store
```

### 5. First publish + sign in
- GitHub → Actions → **Publish preview websites** → Run workflow.
  (After secrets exist, every push to `main` publishes automatically.)
- Visit https://git.admin.poricroma.store → sign in with `previewadmin` /
  the bootstrap password → change password when asked.
- Delete the two `PORICROMA_BOOTSTRAP_*` lines from the preview storefront `.env`.
- Visit https://git.poricroma.store , place a test order — preview data is
  fully separate from production.

## How it works

`scripts/build-packages.sh preview` (sync + `php -l` + `node --check`) builds
both zips; the workflow unzips and FTP-deploys them with
`dangerous-synchronize: false`, so server `.env`, `data/` and `uploads/` are
never deleted or overwritten. Until the secrets exist, the workflow skips
itself with a warning instead of failing.

## Notes / limits

- Preview admin host is `git.admin.poricroma.store` via each preview `.env`
  (`PORICROMA_ADMIN_HOST`) — production hosts are unaffected.
- After master-plan Phase 3 (`PORICROMA_PRIVATE_ROOT`) lands, point both
  preview `.env` files at a preview private dir (e.g.
  `/home/CPUSER/git_private_preview`) instead of docroot `data/`.
- GitHub Pages is **not** used: Pages cannot run PHP/SQLite, so a github.io
  copy could never be the real working shop. These subdomains run the real
  PHP stack on your hosting.
