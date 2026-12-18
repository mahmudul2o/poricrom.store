# Poricroma — Database Connection Fix (Shared Data for Admin and Storefront)

Date: 2026-12-18
Status: problem documented, fix not applied yet.
Goal: admin (`admin.poricroma.store`) is the warehouse and storefront
(`poricroma.store`) is the shop. Both must read and write ONE data set at
`/home/poricro1/poricro1/database`.

> No secret values are written in this file. Never print `.env` values,
> `.customer_key_secret`, SSH keys or tokens.

## 1. Problem (what is wrong now)

The storefront shows 0 watches. The admin has 2 watches. They are not using
the same database.

Evidence from the live server (read-only check):

| Site | Root | `.env` setting | Data folder in use |
|---|---|---|---|
| Storefront `poricroma.store` | `/home/poricro1/public_html` | no `STOREFRONT_ROOT`, no `PRIVATE_ROOT` | `/home/poricro1/public_html/data` (0 watches) |
| Admin `admin.poricroma.store` | `/home/poricro1/admin.poricroma.store` | `PORICROMA_STOREFRONT_ROOT=/home/poricrom/public_html` (typo; folder does not exist) | `/home/poricro1/admin.poricroma.store/data` (2 watches) |

- Public check: `https://poricroma.store/api/catalog` -> `count: 0`.
- Admin check: `https://admin.poricroma.store/api/health` -> `watches_in_db: 2`.
- `/home/poricro1/poricro1/database` holds only old backup copies from
  `upload.sh` (`data/`, `uploads/`, `.env`). No site uses it.
- `/home/poricro1/admin_site` has no `.env` and no DB. It is only a deploy
  target. The live admin is `/home/poricro1/admin.poricroma.store`.
- `/home/poricro1/poricroma_private` holds an old DB copy and is not used.

### Root cause in the code (`canonical/api/index.php`)

1. Each site reads only the `.env` beside its own `api/` folder:
   `$projectRoot . '/.env'`. The parent `/home/poricro1/.env` is not loaded by
   web requests.
2. The admin typo makes `is_dir($storefrontRoot)` false, so the code falls back
   to the admin folder itself.
3. The storefront has no `PORICROMA_PRIVATE_ROOT`, so it uses its own
   `public_html/data`.
4. Only `PORICROMA_PRIVATE_ROOT` moves data outside the web root:
   data = `<root>/database`, media = `<root>/media`.
   Else `PORICROMA_STOREFRONT_ROOT` (or own root) -> `data/` + `uploads/`.

## 2. Target (how it must work)

- Both sites set `PORICROMA_PRIVATE_ROOT=/home/poricro1/poricro1`.
  - Shared data: `/home/poricro1/poricro1/database/orders.db` + JSON files.
  - Shared media: `/home/poricro1/poricro1/media`.
- Storefront: no `STOREFRONT_ROOT` needed (it is the template root itself).
- Admin: `PORICROMA_STOREFRONT_ROOT=/home/poricro1/public_html` (fixes the typo
  so admin uses storefront templates and the shared payment secret path).
- Both `uploads/` folders link to the shared media folder:
  `/home/poricro1/public_html/uploads` and
  `/home/poricro1/admin.poricroma.store/uploads` -> `/home/poricro1/poricro1/media`.
- One `.customer_key_secret` shared through
  `/home/poricro1/public_html/data/.customer_key_secret` (the code always reads
  the secret from the storefront root).

Result: the 2 admin watches show on the storefront. New orders from the shop go
to the same DB the admin reads.

## 3. Fix (clean steps, backup first)

A ready script exists at `scripts/server/fix-shared-data.sh` (dry-run by
default; `--apply` to run). It does all steps below and prints rollback
commands. Manual steps are the same:

1. **Backup** (copy, never move live data first):
   - `/home/poricro1/public_html/.env`, `data/`, `uploads/`
   - `/home/poricro1/admin.poricroma.store/.env`, `data/`, `uploads/`
   - `/home/poricro1/poricro1/` (old backup folder)
   Put them in `/home/poricro1/poricroma-backups/pre-unify-<UTC>/`.
2. **Build shared data**: copy admin `data/` into a new folder
   `/home/poricro1/poricro1/database`. Add storefront-only JSON files if
   missing (`bangladesh-addresses.json`, `analytics_events.json`). Move old
   `/home/poricro1/poricro1/database` backup copy to the backup folder first.
3. **Share media**: create `/home/poricro1/poricro1/media`. Copy
   `public_html/uploads/.htaccess` there. Replace both `uploads/` folders with
   symlinks to `/home/poricro1/poricro1/media`.
4. **Share secret**: copy
   `/home/poricro1/admin.poricroma.store/data/.customer_key_secret` to
   `/home/poricro1/public_html/data/.customer_key_secret` (mode 600) if the
   target is missing. Do not print it.
5. **Update `.env`** (backups already taken):
   - `public_html/.env`: add `PORICROMA_PRIVATE_ROOT=/home/poricro1/poricro1`
   - `admin.poricroma.store/.env`: add the same line, and change
     `PORICROMA_STOREFRONT_ROOT=/home/poricro1/public_html`
6. **Verify** (all must pass):
   - `sqlite3 /home/poricro1/poricro1/database/orders.db "SELECT COUNT(*) FROM watches;"` -> 2
   - `php -l` on both `api/index.php`
   - `GET https://poricroma.store/api/health` -> `db_mode: pdo`, `watches_in_db: 2`
   - `GET https://admin.poricroma.store/api/health` -> `db_mode: pdo`, `watches_in_db: 2`
   - `GET https://poricroma.store/api/catalog` -> `count: 2`
   - Add one test order from the shop if the owner allows, and see it in admin.
7. **Rollback**: restore the backed-up `.env` files, `data/`, `uploads/` and
   put the old `/home/poricro1/poricro1` back (`rm` the symlinks before
   restoring folders). The script prints exact commands.

### How to reach the server (read-only check / run script)

```bash
ssh -i ~/.ssh/id_ed25519 -o IdentitiesOnly=yes -o IdentityAgent=none -p 2424 poricro1@server.bdixhost.top
```

PHP 8.1.34, `pdo_sqlite`, `sqlite3` CLI are installed. Do not edit production
`.env`, DB or DNS without the owner's OK in that session.

### Local (repo) part

- The code needs no change. The bug is server configuration (the typo and the
  missing shared root).
- Optional check locally: `bash -n scripts/server/fix-shared-data.sh`.
- After server fix, update `ssh.md` (local only, in `.gitignore`) and report
  the result. Push any repo change to BOTH remotes:
  `git push origin main` and `git push old main`.

## 4. Prompt for another AI

Copy the block below to the other AI. It has all facts it needs.

```text
You are fixing the Poricroma storefront/admin shared database on the live
server. Read AGENTS.md first. Rules: read-only until the owner says OK; never
print secret values; back up before changing; push any repo change to BOTH
remotes (origin and old); answer briefly in plain English.

PROBLEM
- poricroma.store (live storefront) has 0 watches. admin.poricroma.store has
  2 watches. They read different data folders.
- Code: canonical/api/index.php reads only the .env beside its own api/ folder.
  PORICROMA_PRIVATE_ROOT=<root> puts data in <root>/database and media in
  <root>/media. Without it, PORICROMA_STOREFRONT_ROOT (or its own root) gives
  data/ and uploads/.
- Storefront root is /home/poricro1/public_html. It has no PRIVATE_ROOT and no
  STOREFRONT_ROOT, so it uses /home/poricro1/public_html/data (0 watches).
- Admin root is /home/poricro1/admin.poricroma.store. Its .env has
  PORICROMA_STOREFRONT_ROOT=/home/poricrom/public_html (typo, folder missing),
  so it falls back to its own data folder (2 watches).
- /home/poricro1/poricro1/database holds only old backups and is not used.
- /home/poricro1/admin_site is only a deploy target (no .env, no DB).
- SSH: ssh -i ~/.ssh/id_ed25519 -o IdentitiesOnly=yes -o IdentityAgent=none
  -p 2424 poricro1@server.bdixhost.top

TARGET
- Admin = warehouse, storefront = shop, ONE data set at
  /home/poricro1/poricro1/database and media at /home/poricro1/poricro1/media.
- Both .env files get PORICROMA_PRIVATE_ROOT=/home/poricro1/poricro1.
- Admin .env gets PORICROMA_STOREFRONT_ROOT=/home/poricro1/public_html.
- Both uploads/ folders become symlinks to /home/poricro1/poricro1/media.
- Copy admin data/.customer_key_secret to public_html/data/ if missing (600).

STEPS
1. Ask owner for OK if not already given in this session.
2. Backup live .env, data/, uploads/ from both sites and the old
   /home/poricro1/poricro1 folder to /home/poricro1/poricroma-backups/pre-unify-<UTC>/.
3. Use scripts/server/fix-shared-data.sh (dry-run first, then --apply), or do
   the same steps manually. Never print .env or secret values.
4. Verify: shared DB watches=2; php -l both APIs; /api/health on both hosts
   shows db_mode pdo and watches_in_db 2; storefront /api/catalog count=2.
5. If any check fails, roll back from the backup folder and report.
6. Report commit hash, checks seen, and anything not verified. Update local
   ssh.md (never push ssh.md).
```
