# Poricroma Schema v2 — design (Phase 5)

Design only; **no production code or data changed**. Machine-readable DDL:
`schema/schema-v2.sql` (validated in SQLite: builds clean, FK enforced, view works).
Phase 6 implements migration + repository layer against this design.

## Decisions

| Topic | Decision | Why |
|---|---|---|
| File | One `poricroma.db` in `<private>/database/` (Phase 3 root) | Single backup/inspect file; rename from `orders.db` at Phase 6 cutover |
| IDs | Keep existing TEXT ids (`watches.id`, `PC-…` orders, `PAY-…`, usernames, `slug`s) | No URL/cart/localStorage breakage; new tables use INTEGER PK only where nothing external references them |
| Money | **REAL BDT major units, rounded to 2dp at repository write** (reject integer poisha for v2) | Existing prices/discounts/totals are floats end-to-end (JS + PHP); converting risks silent 100× errors. Revisit only with a dedicated migration + dual-read period |
| Timestamps | ISO8601 UTC text (`2026-01-01T00:00:00+00:00`); date-only fields `YYYY-MM-DD`; display converts to Asia/Dhaka in PHP | v1 mixes `gmdate('c')`, `date('c')` (Dhaka) and SQLite `CURRENT_TIMESTAMP` (UTC naive). Migration normalizes naive UTC → ISO8601+00:00, Dhaka-aware values → converted to UTC |
| FKs | `PRAGMA foreign_keys=ON` per connection; composite FK for variant images; snapshots survive product deletion (`ON DELETE SET NULL` + snapshot columns on `order_items`) | Integrity without losing order history |
| Versioning | `schema_version` table; Phase 6 applies ordered steps (v2 baseline → events → coupons…) replacing try/catch `ALTER TABLE` blocks | Reproducible upgrades, safe reruns |
| Media refs | `product_images.media_key` = relative key (`products/<id>/<file>`); `external_url` for manual/http refs | No absolute server paths in DB; resolver serves `/uploads/<key>` |
| Rate limits | Stay in files (`rate_limits.json`) | Transient, high-write; DB would contend. Explicitly out of scope |
| JSON leftovers | `specs_json` (residual flexible specs), `cod_meta_json`, `callback_json`, `meta_json`, draft `data_json`, ledger `items_json` (transition) | Flexible/externally-shaped payloads; normalized in later phases only where reporting needs it |

## New schema overview (25 tables + 1 view)

Day-to-day: `products`, `product_variants`, `product_images`, `categories`,
`product_categories`, `coupons`, `orders`, `order_items`, `order_events`,
`payments`, `payment_events`, `settings`, `admin_users`, `audit_log`,
`customers` **view** (derived from orders; consent joins by HMAC phone key in PHP).
Internal (retained/renamed): `payment_drafts`, `consent_records`, `stock_alerts`,
`notification_outbox`, `seo_redirects`, `analytics_events`, `security_events`,
`order_idempotency`, `inventory_ledger` (ex-`order_inventory`), `provider_events`.

## Old → new mapping

### Tables
| v1 | v2 | Notes |
|---|---|---|
| `watches` | `products` + `product_variants` + `product_images` + `product_categories` | See blob mapping below |
| `orders` | `orders` + `order_items` + `order_events` | Header columns renamed (`customer→customer_name`, `placed_at` kept); `items_json/timeline_json/tracking_history_json` exploded |
| `payments` | `payments` + `payment_events` | `timeline_json` → events; unique partial index on personal `trx_id` (app already checks duplicates); `order_id` intentionally FK-free because draft payments are created before their order row (learned in Phase 6 tests) |
| `store_settings` | `settings` (same keys) | `categories_config` key retired after `categories` table cutover; `*_initialized` keys dropped (schema_version replaces) |
| `admin_audit` | `audit_log` | `timestamp→created_at`, `detail_json` kept |
| `order_inventory` | `inventory_ledger` | `items_json` kept transitionally; stock movements derived in Phase 6 step 2 |
| `admin_users`, `seo_redirects`, `consent_records`, `stock_alerts`, `notification_outbox`, `payment_drafts`, `order_idempotency` | same names/columns (nullable flags normalized) | no semantic change |
| *(JSON files)* `analytics_events.json`, `security_events.json`, `provider_events.json` | `analytics_events`, `security_events`, `provider_events` tables | importer in Phase 6 analytics domain |

### JSON blobs → relational
| Source | Destination | Rule |
|---|---|---|
| `watches.variants_json[]` | `product_variants` rows | `id→id`, `color/label→label`, `hex→color_hex`, `stockQuantity→stock_quantity`, `price→price_override`, order = array index |
| `watches.gallery_json[]` + `watches.image` | `product_images` rows | gallery order = `sort_order`; main `image` flagged `is_primary` (inserted first if absent from gallery); variant images (`variants[].images[])` get `variant_id` set |
| `watches.colors_json` | — (derived) | Repository synthesizes from variants; not stored |
| `watches.specs_json` | `products.specs_json` (residual) + columns | Extract `discountType/discountValue→discount_*`, `assurances→assurances_json`, `warranty→warranty_json`, `inBox/inBoxItems→in_box_json`; everything else (strap, case, movement…) stays in `specs_json` |
| `watches.categories_json[]` | `product_categories` + `categories` | Slugs normalized; missing category rows created (`match_type='category'`, or `'brand'` when slug equals brand) |
| `categories_config.json` / settings key | `categories` table | Direct field mapping (existing normalizer semantics preserved) |
| `orders.items_json[]` | `order_items` rows | Snapshot: name/variant label resolved from catalog at migration time; `unit_price`, `quantity`, `line_total=price×qty` (rounded) |
| `orders.timeline_json[]` | `order_events` (`source='timeline'`) | status/title/note/time preserved in order |
| `orders.tracking_history_json` | `order_events` (`source='tracking_history'`) | Merged chronologically by repository reads |
| `payments.timeline_json[]` | `payment_events` rows | status/title/note/time preserved |
| `settings.coupons` map + `free_delivery_coupon` | `coupons` table | `amount/type/minimum/expiresAt/usageLimit` direct; free-delivery coupon → row `type='free_delivery'`; Phase 6 pricing reads table when flag on, settings writes sync to table during shadow |
| `store_settings.json` / `site_content.json` / `filter_config.json` / `payment_settings.json` / `email_settings.json` | `settings` rows with same keys | Whole-document JSON retained (admin UI edits documents) |

### Image reference rewriting (Phase 6, one transaction with import)
| Old reference | New `media_key` |
|---|---|
| `/watches/images/<rel>` | `products/seed/<rel>` (after `seed-media.php` copy) |
| `/uploads/<flat>` (legacy) | `<flat>` (media-root file, kept until Phase 4 cleanup report moves it) |
| `/uploads/products/...`, `/uploads/branding/...`, `/uploads/avatars/...` | key unchanged (strip prefix) |
| `http(s)://…` manual URLs | `external_url`, `media_key=NULL` |
| anything else | `external_url` verbatim + listed in migration report for manual review |

## Phase 6 implementation order (from this design)
1. `schema_version` + v2 DDL apply on a **copy**; importer (one transaction, idempotent:
   `INSERT … ON CONFLICT(key/id) DO UPDATE`), verification report must match:
   row counts per table, orders revenue/subtotal/discount sums, payments by status,
   stock sums (product + variant), image reference counts (mapped/missing/external).
2. Repository functions in canonical API behind flags (`PC_V2_SETTINGS`,
   `PC_V2_CATALOG`, `PC_V2_ORDERS`, `PC_V2_PAYMENTS`): settings/content →
   catalog+media → orders/payments/customers → analytics. Admin Diagnostics
   compares old/new per domain for 24–48h before each flag becomes authoritative.
3. Cutover: rename `orders.db → poricroma.db` in private `database/`
   (binary-compatible — same SQLite file, new schema inside), drop retired
   JSON mirrors per domain, keep v1 tables read-only until soak ends.

## Known risks / open questions for Phase 6
- Composite FK `(product_id, variant_id)` with NULL variant: verified SQLite MATCH SIMPLE behaviour in DDL test.
- `specs_json` residual keys are free-form today (admin writes many); repository must pass through unknown keys untouched.
- Coupon dual-source during shadow: settings writes remain source until pricing flag flips; table is sync-read-only until then.
- `orders` subtotal column: v1 DB has it via ALTERs in some installs, JSON always has it — importer defaults from snapshot/`items` sum and reports diffs.
- Large `analytics_events.json` import size: stream/chunk inserts, exclude from Phase 6 first domain (analytics last).
