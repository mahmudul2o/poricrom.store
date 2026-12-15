# Phase 6 runbook — schema v2 migration & shadow flip (owner)

Repo side is done and tested (legacy 48/48, private 49/49, v2 shadow 50/50).
v1 stays authoritative until you flip flags one domain at a time.
**Backup first (Phase 2), always.**

## 1. Deploy latest code (flags off = no behaviour change)
Deploy fresh zips to storefront + admin. Smoke-test login/catalogue/orders.

## 2. Import into poricroma.db (creates alongside orders.db, reads unchanged)
Upload to the server (e.g. `~/poricroma-tools/`): `scripts/migrate-schema-v2.php`
and `schema/schema-v2.sql` (same folder is fine — script also accepts
`SCHEMA_V2_SQL=/path/to/schema-v2.sql`).
```
cd ~/poricroma-tools
php migrate-schema-v2.php ~/public_html /home/CPUSER/poricroma_private
```
(Second arg = Phase 3 private root; omit it for legacy in-tree data.)
Expect `MIGRATION VERIFY: PASS`. Re-running without `--rebuild` only verifies.
Report: `<data>/schema-v2-migration-report.json`.

## 3. Check diagnostics (still flags off)
Admin panel API: `GET /api/admin/schema-diagnostics` (admin login required) —
expect `v2.connected=true` and all `equal` values true before flipping.

## 4. Flip domains one at a time (24–48h each)
Add the line to **both** `.env` files, then UAT that domain + re-check diagnostics:
1. `PC_V2_SETTINGS=1` — store settings/content/filters/categories/payment+email settings
2. `PC_V2_CATALOG=1` — products/variants/images/categories reads (stock stays correct via shadow sync on every inventory change)
3. `PC_V2_ORDERS=1` — orders/items/timeline reads (tracking included)
4. `PC_V2_PAYMENTS=1` — payments reads (webhook binding uses v2 order_id)

Shadow writes keep v2 in sync automatically on settings/catalog/order/payment
saves, so diagnostics should stay equal. **Rollback per domain:** delete that
flag line from both `.env` files — reads fall back to v1 instantly, no data loss.

## 5. Done criteria, then Phase 7
All flags on + diagnostics equal for 48h → Phase 7 cutover (retire JSON
mirrors, archive legacy `data/`, rename DB to `poricroma.db` as the only file).
