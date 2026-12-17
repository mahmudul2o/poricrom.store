-- Poricroma schema v2 (DESIGN — not yet used in production; Phase 6 migrates to this)
-- One file: poricroma.db inside the Phase 3 private root: <private>/database/poricroma.db
-- Conventions: TEXT ids preserved from v1 (URLs/cart/localStorage keep working),
-- money = REAL BDT major units rounded to 2dp (see docs/SCHEMA-V2.md decision),
-- timestamps = ISO8601 UTC text, FK enforcement ON (per-connection pragma).

CREATE TABLE schema_version (
  version INTEGER PRIMARY KEY,
  description TEXT NOT NULL,
  applied_at TEXT NOT NULL
);
INSERT INTO schema_version VALUES (2, 'v2 normalized baseline (design)', '1970-01-01T00:00:00+00:00');

CREATE TABLE products (
  id TEXT PRIMARY KEY,
  slug TEXT NOT NULL UNIQUE,
  brand TEXT NOT NULL DEFAULT '',
  name TEXT NOT NULL DEFAULT '',
  ref TEXT NOT NULL DEFAULT '',
  series TEXT NOT NULL DEFAULT '',
  price REAL NOT NULL CHECK (price >= 0),
  original_price REAL,
  cost_price REAL,
  badge TEXT NOT NULL DEFAULT '',
  badge_type TEXT NOT NULL DEFAULT '',
  short_spec TEXT NOT NULL DEFAULT '',
  in_stock INTEGER NOT NULL DEFAULT 1,
  stock_quantity INTEGER,
  low_stock_threshold INTEGER,
  restock_alert_enabled INTEGER NOT NULL DEFAULT 0,
  last_restocked_at TEXT,
  discount_type TEXT NOT NULL DEFAULT 'amount',
  discount_value REAL NOT NULL DEFAULT 0,
  assurances_json TEXT NOT NULL DEFAULT '{}',
  warranty_json TEXT NOT NULL DEFAULT '{}',
  in_box_json TEXT NOT NULL DEFAULT '{}',
  specs_json TEXT NOT NULL DEFAULT '{}',   -- residual flexible specs (strap, case, movement, …)
  active INTEGER NOT NULL DEFAULT 1,
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX idx_products_brand_active ON products (brand, active);
CREATE INDEX idx_products_active_sort ON products (active, sort_order, name);

CREATE TABLE product_variants (
  product_id TEXT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
  id TEXT NOT NULL,                          -- per-product variant id (e.g. 'black')
  label TEXT NOT NULL DEFAULT '',
  color_hex TEXT,
  price_override REAL,
  stock_quantity INTEGER,
  in_stock INTEGER NOT NULL DEFAULT 1,
  sort_order INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (product_id, id)
);

CREATE TABLE product_images (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  product_id TEXT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
  variant_id TEXT,
  media_key TEXT,                            -- relative storage key, e.g. 'products/<id>/<file>.jpg' (NULL = external)
  external_url TEXT,
  thumb_key TEXT,
  alt_text TEXT NOT NULL DEFAULT '',
  width INTEGER,
  height INTEGER,
  sort_order INTEGER NOT NULL DEFAULT 0,
  is_primary INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  UNIQUE (product_id, media_key),
  FOREIGN KEY (product_id, variant_id) REFERENCES product_variants(product_id, id) ON DELETE SET NULL
);
CREATE INDEX idx_product_images_product ON product_images (product_id, sort_order);

CREATE TABLE categories (
  id TEXT PRIMARY KEY,
  slug TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL DEFAULT '',
  description TEXT NOT NULL DEFAULT '',
  image_key TEXT,
  enabled INTEGER NOT NULL DEFAULT 1,
  sort_order INTEGER NOT NULL DEFAULT 0,
  match_type TEXT NOT NULL DEFAULT 'brand' CHECK (match_type IN ('brand','category','query')),
  match_value TEXT NOT NULL DEFAULT '',
  is_brand INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE product_categories (
  product_id TEXT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
  category_id TEXT NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
  PRIMARY KEY (product_id, category_id)
);

CREATE TABLE coupons (
  code TEXT PRIMARY KEY COLLATE NOCASE,
  type TEXT NOT NULL DEFAULT 'flat' CHECK (type IN ('flat','percent','free_delivery')),
  amount REAL NOT NULL DEFAULT 0 CHECK (amount >= 0),
  minimum REAL NOT NULL DEFAULT 0,
  expires_at TEXT,
  usage_limit INTEGER NOT NULL DEFAULT 0,
  enabled INTEGER NOT NULL DEFAULT 1,
  message TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE orders (
  id TEXT PRIMARY KEY,
  ref TEXT NOT NULL DEFAULT '',
  customer_name TEXT NOT NULL DEFAULT '',
  phone TEXT NOT NULL DEFAULT '',
  email TEXT NOT NULL DEFAULT '',
  address TEXT NOT NULL DEFAULT '',
  destination TEXT NOT NULL DEFAULT '',
  delivery_zone TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'processing',
  step INTEGER NOT NULL DEFAULT 0,
  payment_status TEXT NOT NULL DEFAULT 'unpaid',
  payment_method TEXT NOT NULL DEFAULT '',
  payment_reference TEXT NOT NULL DEFAULT '',
  subtotal REAL NOT NULL DEFAULT 0,
  delivery_fee REAL NOT NULL DEFAULT 0,
  discount REAL NOT NULL DEFAULT 0,
  total REAL NOT NULL DEFAULT 0,
  discount_code TEXT NOT NULL DEFAULT '',
  source TEXT NOT NULL DEFAULT 'Website',
  is_sample INTEGER NOT NULL DEFAULT 0,
  delivery_note TEXT NOT NULL DEFAULT '',
  expected_delivery TEXT,
  cod_meta_json TEXT NOT NULL DEFAULT '{}',        -- normalized further in Phase 9 (courier APIs)
  location_json TEXT NOT NULL DEFAULT '{}',
  attribution_json TEXT NOT NULL DEFAULT '{}',
  pricing_snapshot_json TEXT NOT NULL DEFAULT '{}',
  warranty_meta_json TEXT NOT NULL DEFAULT '{}',
  placed_at TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX idx_orders_status_created ON orders (status, created_at DESC);
CREATE INDEX idx_orders_phone ON orders (phone);
CREATE INDEX idx_orders_discount_code ON orders (discount_code COLLATE NOCASE);
CREATE INDEX idx_orders_payment_status ON orders (payment_status, created_at DESC);

CREATE TABLE order_items (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  order_id TEXT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
  product_id TEXT REFERENCES products(id) ON DELETE SET NULL,
  variant_id TEXT,
  product_name TEXT NOT NULL DEFAULT '',     -- snapshot at purchase time
  variant_label TEXT NOT NULL DEFAULT '',
  ref_snapshot TEXT NOT NULL DEFAULT '',
  unit_price REAL NOT NULL CHECK (unit_price >= 0),
  quantity INTEGER NOT NULL CHECK (quantity > 0),
  line_total REAL NOT NULL CHECK (line_total >= 0),
  created_at TEXT NOT NULL
);
CREATE INDEX idx_order_items_order ON order_items (order_id);
CREATE INDEX idx_order_items_product ON order_items (product_id);

CREATE TABLE order_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  order_id TEXT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
  status TEXT NOT NULL DEFAULT '',
  step INTEGER NOT NULL DEFAULT 0,
  title TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '',
  source TEXT NOT NULL DEFAULT 'timeline',   -- timeline | tracking_history | payment | admin
  created_at TEXT NOT NULL
);
CREATE INDEX idx_order_events_order ON order_events (order_id, created_at);

CREATE TABLE payments (
  id TEXT PRIMARY KEY,
  order_id TEXT,  -- no FK: draft payments are created BEFORE their order row exists
  method TEXT NOT NULL DEFAULT '',
  provider TEXT NOT NULL DEFAULT '',
  amount REAL NOT NULL DEFAULT 0 CHECK (amount >= 0),
  currency TEXT NOT NULL DEFAULT 'BDT',
  status TEXT NOT NULL DEFAULT 'pending_verification',
  trx_id TEXT NOT NULL DEFAULT '',
  sender_number TEXT NOT NULL DEFAULT '',
  receiver_number TEXT NOT NULL DEFAULT '',
  gateway_reference TEXT NOT NULL DEFAULT '',
  reference TEXT NOT NULL DEFAULT '',
  checkout_url TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '',
  verified_at TEXT,
  verified_by TEXT NOT NULL DEFAULT '',
  callback_json TEXT NOT NULL DEFAULT '{}',  -- raw provider payload (retained short-term)
  meta_json TEXT NOT NULL DEFAULT '{}',      -- session/draft hashes etc. (retained short-term)
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX idx_payments_order ON payments (order_id);
CREATE INDEX idx_payments_status_created ON payments (status, created_at DESC);
CREATE UNIQUE INDEX idx_payments_trx ON payments (trx_id) WHERE trx_id <> '' AND provider = 'personal';

CREATE TABLE payment_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  payment_id TEXT NOT NULL REFERENCES payments(id) ON DELETE CASCADE,
  status TEXT NOT NULL DEFAULT '',
  title TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE INDEX idx_payment_events_payment ON payment_events (payment_id, created_at);

CREATE TABLE settings (
  key TEXT PRIMARY KEY,                      -- store_settings|site_content|filter_config|email_settings|payment_settings
  value_json TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE admin_users (
  username TEXT PRIMARY KEY COLLATE NOCASE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('admin','manager')),
  permissions_json TEXT NOT NULL DEFAULT '[]',
  active INTEGER NOT NULL DEFAULT 1,
  must_change_password INTEGER NOT NULL DEFAULT 1,
  session_version INTEGER NOT NULL DEFAULT 1,
  totp_secret TEXT NOT NULL DEFAULT '',
  totp_enabled INTEGER NOT NULL DEFAULT 0,
  failed_login_count INTEGER NOT NULL DEFAULT 0,
  locked_until TEXT,
  full_name TEXT NOT NULL DEFAULT '',
  phone TEXT NOT NULL DEFAULT '',
  avatar_url TEXT NOT NULL DEFAULT '',
  last_login TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE audit_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created_at TEXT NOT NULL,
  action TEXT NOT NULL,
  entity TEXT NOT NULL DEFAULT '',
  entity_id TEXT NOT NULL DEFAULT '',
  actor TEXT NOT NULL DEFAULT 'admin',
  detail_json TEXT NOT NULL DEFAULT '{}'
);
CREATE INDEX idx_audit_time ON audit_log (created_at DESC);

-- Internal/operational tables (retained, renamed where noted)
CREATE TABLE payment_drafts (
  id TEXT PRIMARY KEY, token_hash TEXT NOT NULL, data_json TEXT NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'active', expires_at TEXT, consumed_at TEXT, payment_id TEXT DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE INDEX idx_payment_drafts_status ON payment_drafts (status, expires_at);

CREATE TABLE consent_records (
  id TEXT PRIMARY KEY, customer_key TEXT NOT NULL, channel TEXT NOT NULL DEFAULT 'whatsapp',
  purpose TEXT NOT NULL, consented INTEGER NOT NULL DEFAULT 1, source TEXT NOT NULL DEFAULT '',
  consent_text TEXT NOT NULL DEFAULT '', consent_version TEXT NOT NULL DEFAULT '',
  captured_at TEXT, method TEXT NOT NULL DEFAULT '', withdrawn_at TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  UNIQUE (customer_key, channel, purpose)
);

CREATE TABLE stock_alerts (
  id TEXT PRIMARY KEY, customer_key TEXT NOT NULL, watch_id TEXT NOT NULL,
  variant_id TEXT NOT NULL DEFAULT '', channel TEXT NOT NULL DEFAULT 'whatsapp',
  status TEXT NOT NULL DEFAULT 'active', metadata_json TEXT NOT NULL DEFAULT '{}',
  fulfilled_at TEXT, created_at TEXT NOT NULL,
  UNIQUE (customer_key, watch_id, variant_id)
);

CREATE TABLE notification_outbox (
  id TEXT PRIMARY KEY, customer_key TEXT NOT NULL, channel TEXT NOT NULL DEFAULT 'whatsapp',
  template TEXT NOT NULL, context_json TEXT NOT NULL DEFAULT '{}', dedupe_key TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL DEFAULT 'queued', error TEXT NOT NULL DEFAULT '',
  sent_at TEXT, created_at TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0, last_attempt_at TEXT NOT NULL DEFAULT '',
  delivered_at TEXT NOT NULL DEFAULT '', delivery_status TEXT NOT NULL DEFAULT '',
  provider_message_id TEXT NOT NULL DEFAULT '', provider TEXT NOT NULL DEFAULT '',
  lang TEXT NOT NULL DEFAULT ''
);

CREATE TABLE seo_redirects (
  source_path TEXT PRIMARY KEY, target_path TEXT NOT NULL,
  entity_type TEXT NOT NULL DEFAULT '', entity_id TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL
);

CREATE TABLE analytics_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_type TEXT NOT NULL, page TEXT NOT NULL DEFAULT '', session_id TEXT NOT NULL DEFAULT '',
  client_event_id TEXT UNIQUE, payload_json TEXT NOT NULL DEFAULT '{}', created_at TEXT NOT NULL
);
CREATE INDEX idx_analytics_created ON analytics_events (created_at DESC);

CREATE TABLE security_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created_at TEXT NOT NULL, action TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '',
  route TEXT NOT NULL DEFAULT '', detail_json TEXT NOT NULL DEFAULT '{}'
);

CREATE TABLE order_idempotency (
  key TEXT PRIMARY KEY, order_id TEXT NOT NULL REFERENCES orders(id) ON DELETE CASCADE, created_at TEXT NOT NULL
);

CREATE TABLE inventory_ledger (
  order_id TEXT PRIMARY KEY REFERENCES orders(id) ON DELETE CASCADE,
  items_json TEXT NOT NULL DEFAULT '[]',     -- transition: Phase 6 step 2 derives from order_items/stock_movements
  status TEXT NOT NULL DEFAULT 'reserved', restored_at TEXT, created_at TEXT NOT NULL
);

CREATE TABLE provider_events (
  event_key TEXT PRIMARY KEY, provider TEXT NOT NULL DEFAULT '',
  payment_id TEXT, received_at TEXT NOT NULL
);

-- Customers derived from orders (no duplicated customer table).
-- Consent/outbox joins (customer_key = HMAC of phone) are done in the repository layer.
CREATE VIEW customers AS
SELECT
  phone AS phone,
  MAX(customer_name) AS display_name,
  MAX(email) AS email,
  COUNT(*) AS order_count,
  SUM(total) AS total_spent,
  MIN(placed_at) AS first_order_at,
  MAX(placed_at) AS last_order_at,
  SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) AS delivered_count,
  SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count
FROM orders
WHERE phone <> ''
GROUP BY phone;
