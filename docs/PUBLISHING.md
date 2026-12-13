# Publishing preview websites from GitHub (Cloudflare Pages)

Goal — no cPanel involved. Every push to `main` on GitHub auto-publishes:

- Storefront preview: **https://git.poricroma.store**
- Admin preview: **https://git.admin.poricroma.store**

**No IP address is needed.** Cloudflare Pages creates the DNS records and SSL
for the custom domains automatically when you add them (step 4). Do *not*
manually add A records for `git` / `git.admin` — if you already added any
pointing at a server IP, delete those two records first.

Why Cloudflare Pages (not GitHub Pages): GitHub Pages allows only **one**
custom domain per repo, but we need two previews. Cloudflare Pages lets one
GitHub repo feed two projects with different build outputs.

## One-time setup in Cloudflare (~10 minutes)

### 1. Create the storefront project
Cloudflare dashboard → **Workers & Pages** → **Create** → **Pages** tab →
**Connect to Git** → select repo `tylerdurden-git/poricroma.store` → use these settings:

| Setting | Value |
|---|---|
| Project name | `git-poricroma-storefront` (any name) |
| Production branch | `main` |
| Build command | `bash scripts/build-pages-preview.sh storefront` |
| Build output directory | `dist-pages/storefront` |

**Save and Deploy.** First build takes a few minutes.

### 2. Create the admin project (same repo, second project)
Repeat: **Create → Pages → Connect to Git** → same repo `tylerdurden-git/poricroma.store`:

| Setting | Value |
|---|---|
| Project name | `git-poricroma-admin` (any name) |
| Production branch | `main` |
| Build command | `bash scripts/build-pages-preview.sh admin` |
| Build output directory | `dist-pages/admin` |

**Save and Deploy.**

### 3. Add the custom domains (this creates the DNS — no IP needed)
- Storefront project → **Custom domains** → **Set up a custom domain** →
  `git.poricroma.store` → Activate. Cloudflare adds the DNS record + SSL for you.
- Admin project → **Custom domains** → `git.admin.poricroma.store` → Activate.

### 4. Visit
- https://git.poricroma.store — storefront preview
- https://git.admin.poricroma.store — admin preview (login page shell)

## How it works

On every push to `main`, Cloudflare rebuilds both projects from GitHub.
`scripts/build-pages-preview.sh` syncs canonical sources, copies the package,
strips server-only files (`api/`, `.env`, zips, live data), snapshots the
public production responses (catalogue, site content, filters, categories,
settings) into `_preview/*.json`, and rewrites those page fetches to the
snapshots. To refresh the preview data, push any commit or retry the
deployment in Cloudflare.

## If Cloudflare shows the Workers Builds flow instead of Pages

Newer Cloudflare imports a repo as a Worker with build/deploy commands
(`npx wrangler deploy`). That also works using the repo's static-assets
configs — **no Worker code needed**:

| Project | Build command | Deploy command |
|---|---|---|
| Storefront | `bash scripts/build-pages-preview.sh storefront` | `npx wrangler deploy` (uses root `wrangler.toml`) |
| Admin | `bash scripts/build-pages-preview.sh admin` | `npx wrangler deploy --config wrangler.admin.toml` |

Then attach domains under each Worker's **Settings → Domains & Routes →
Add custom domain** (`git.poricroma.store` / `git.admin.poricroma.store`).

## Limits of the preview (important)

- **Static only.** Cloudflare Pages/GitHub cannot run PHP, so the preview has
  no backend: checkout/orders/payments/tracking do not submit, and the admin
  preview cannot sign in (its API lives on the real admin host).
- Storefront catalogue/content/settings/categories shown are **live snapshots
  from production at build time**; cart works in the browser (localStorage).
- The preview URLs are public to anyone who knows them, and the repo can stay
  **private** — Cloudflare builds from it via your GitHub connection; no
  secrets are deployed (the build strips `api/` and `.env`).
- This preview does **not** replace production `poricroma.store` /
  `admin.poricroma.store` on cPanel. When Phase 3+ of `PLAN.md` is done, the
  same GitHub-built zips (`scripts/build-packages.sh`) deploy there separately.
