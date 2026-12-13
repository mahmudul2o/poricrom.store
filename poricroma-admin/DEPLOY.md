# Poricroma admin package (admin.poricroma.store)

A standalone admin site. It uses the storefront's database, settings and uploads through
PORICROMA_STOREFRONT_ROOT, so both sites always show the same data.

## Install
1. DNS: add an `admin` record (A or CNAME) pointing to the same server as poricroma.store.
2. cPanel > Domains: create the subdomain `admin.poricroma.store`.
   IMPORTANT: set its document root OUTSIDE public_html, e.g. `/home/CPANELUSER/admin_site`.
   (cPanel's default, `public_html/admin.poricroma.store`, would also expose it under the main domain.)
3. Run AutoSSL / enable HTTPS for the subdomain.
4. Upload this zip into that document root and Extract.
5. Rename `.env.example` to `.env` and edit it. Set PORICROMA_STOREFRONT_ROOT to the real server path of the
   storefront folder (the one containing `data/` and `uploads/`), e.g. `/home/CPANELUSER/public_html`.
6. Install the storefront package first (it adds PORICROMA_ADMIN_HOST to the storefront too).
7. Open https://admin.poricroma.store and sign in with your existing admin account.

## Notes
- Everyone is signed out once (the session cookie now belongs to the admin host). Reinstall the admin PWA from the new address.
- Product images and uploads are stored on the storefront; the admin loads them from https://poricroma.store.
- If saves fail with a permission or open_basedir error, make sure the admin site runs as the same cPanel user and that PHP may access the storefront path.
- The admin is marked noindex and robots.txt disallows everything.
