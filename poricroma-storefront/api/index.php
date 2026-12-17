<?php
/**
 * Poricroma Horology Web Hosting PHP API Engine
 * Provides full REST API backend on standard shared web hosting (cPanel, Apache, LiteSpeed, Nginx)
 * Works with SQLite (PDO / SQLite3) or auto-falls back to persistent data/ JSON storage.
 */

$projectRoot = dirname(__DIR__);
$envPath = $projectRoot . '/.env';
if (is_readable($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $envLine) {
        $envLine = trim($envLine);
        if ($envLine === '' || $envLine[0] === '#' || strpos($envLine, '=') === false) continue;
        if (strpos($envLine, 'export ') === 0) $envLine = substr($envLine, 7);
        [$envKey, $envValue] = explode('=', $envLine, 2);
        $envKey = trim($envKey);
        $envValue = trim($envValue);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $envKey) || getenv($envKey) !== false) continue;
        if (strlen($envValue) >= 2 && (($envValue[0] === '"' && substr($envValue, -1) === '"') || ($envValue[0] === "'" && substr($envValue, -1) === "'"))) {
            $envValue = substr($envValue, 1, -1);
        }
        putenv($envKey . '=' . $envValue);
        $_ENV[$envKey] = $envValue;
        $_SERVER[$envKey] = $envValue;
    }
}

// Phase 9: CLI mode (outbox-dispatch) runs from cron without HTTP headers/host checks.
if (PHP_SAPI !== 'cli') {
    // JSON + security headers (no wildcard CORS)
    $cspNonce = bin2hex(random_bytes(16));
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Content-Security-Policy: ' . pcCspPolicy($cspNonce));
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Vary: Origin');
    if (pcRequestIsSecure($_SERVER, $_SERVER['REMOTE_ADDR'] ?? '')) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    $requestHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    $requestHostInfo = pcParseHostAuthority($requestHost);
    $requestHostName = $requestHostInfo ? $requestHostInfo['name'] : '';
    if (!$requestHostInfo || !pcHostAllowed($requestHostName)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error_code' => 'HOST_NOT_ALLOWED', 'error' => 'Host is not allowed.']);
        exit;
    }

    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '' && pcOriginExactlyMatchesRequest($origin, $_SERVER, $_SERVER['REMOTE_ADDR'] ?? '')) {
        $originParts = parse_url($origin);
        $originHost = strtolower(rtrim((string)($originParts['host'] ?? ''), '.'));
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-CSRF-Token, X-Poricroma-Payment-Token, X-Poricroma-Draft-Token, X-Poricroma-Tracking-Token');
        if (!filter_var($originHost, FILTER_VALIDATE_IP)) header('Access-Control-Allow-Credentials: true');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

// Disable error display in output to prevent JSON corruption
ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Dhaka');

// Split deployment: the admin site can point at the storefront folder so both share one database.
$storefrontRoot = rtrim((string)(getenv('PORICROMA_STOREFRONT_ROOT') ?: ''), '/');
if ($storefrontRoot === '' || !is_dir($storefrontRoot)) $storefrontRoot = $projectRoot;
$GLOBALS['pcStorefrontRoot'] = $storefrontRoot;
$baseDir = $storefrontRoot;
// Phase 3: optional private data root outside every web root.
// PORICROMA_PRIVATE_ROOT=/home/CPUSER/poricroma_private
//   -> database in <root>/database, uploaded media in <root>/media.
// Unset/invalid (relative) values fall back to the legacy in-tree data/+uploads/.
$privateRoot = rtrim((string)(getenv('PORICROMA_PRIVATE_ROOT') ?: ''), '/');
if ($privateRoot === '' || $privateRoot[0] !== '/') $privateRoot = '';
$GLOBALS['pcPrivateRoot'] = $privateRoot;
if ($privateRoot !== '') {
    $dataDir = $privateRoot . '/database';
    $uploadDir = $privateRoot . '/media';
} else {
    $dataDir = $baseDir . '/data';
    $uploadDir = $baseDir . '/uploads';
}
$dbFile = $dataDir . '/orders.db';

if (!is_dir($dataDir)) @mkdir($dataDir, 0750, true);
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);

// Determine database mode: PDO SQLite, SQLite3, or JSON files
$dbMode = 'json';
$pdo = null;
$sqlite3 = null;

if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers())) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec("CREATE TABLE IF NOT EXISTS store_settings (key TEXT PRIMARY KEY, value_json TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS orders (id TEXT PRIMARY KEY, ref TEXT, customer TEXT, phone TEXT, email TEXT, address TEXT, destination TEXT, delivery_zone TEXT, total REAL, delivery_fee REAL, discount REAL, status TEXT DEFAULT 'processing', payment_method TEXT, items_json TEXT, note TEXT, delivery_note TEXT DEFAULT '', expected_delivery TEXT DEFAULT '', discount_code TEXT DEFAULT '', tracking_history_json TEXT, cod_meta_json TEXT DEFAULT '{}', location_json TEXT DEFAULT '{}', attribution_json TEXT DEFAULT '{}', pricing_snapshot_json TEXT DEFAULT '{}', warranty_meta_json TEXT DEFAULT '{}', source TEXT DEFAULT 'Website', is_sample INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_idempotency (key TEXT PRIMARY KEY, order_id TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_inventory (order_id TEXT PRIMARY KEY, items_json TEXT NOT NULL DEFAULT '[]', status TEXT NOT NULL DEFAULT 'reserved', created_at TEXT DEFAULT CURRENT_TIMESTAMP, restored_at TEXT DEFAULT '');");
        $pdo->exec("CREATE TABLE IF NOT EXISTS watches (id TEXT PRIMARY KEY, brand TEXT, name TEXT, ref TEXT, series TEXT, price REAL, original_price REAL, image TEXT, badge TEXT, badge_type TEXT, short_spec TEXT, in_stock INTEGER DEFAULT 1, categories_json TEXT, specs_json TEXT, gallery_json TEXT, variants_json TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS seo_redirects (source_path TEXT PRIMARY KEY, target_path TEXT NOT NULL, entity_type TEXT NOT NULL DEFAULT '', entity_id TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS payments (id TEXT PRIMARY KEY, order_id TEXT, method TEXT, provider TEXT, amount REAL DEFAULT 0, currency TEXT DEFAULT 'BDT', status TEXT DEFAULT 'pending_verification', trx_id TEXT DEFAULT '', sender_number TEXT DEFAULT '', receiver_number TEXT DEFAULT '', gateway_reference TEXT DEFAULT '', reference TEXT DEFAULT '', checkout_url TEXT DEFAULT '', note TEXT DEFAULT '', verified_at TEXT DEFAULT '', verified_by TEXT DEFAULT '', callback_json TEXT DEFAULT '{}', meta_json TEXT DEFAULT '{}', timeline_json TEXT DEFAULT '[]', created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS consent_records (id TEXT PRIMARY KEY, customer_key TEXT NOT NULL, channel TEXT NOT NULL DEFAULT 'whatsapp', purpose TEXT NOT NULL, consented INTEGER NOT NULL DEFAULT 1, source TEXT NOT NULL DEFAULT '', consent_text TEXT DEFAULT '', consent_version TEXT DEFAULT '', captured_at TEXT DEFAULT '', method TEXT DEFAULT '', created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, withdrawn_at TEXT DEFAULT '', UNIQUE(customer_key, channel, purpose));");
        $pdo->exec("CREATE TABLE IF NOT EXISTS stock_alerts (id TEXT PRIMARY KEY, customer_key TEXT NOT NULL, watch_id TEXT NOT NULL, variant_id TEXT NOT NULL DEFAULT '', channel TEXT NOT NULL DEFAULT 'whatsapp', status TEXT NOT NULL DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP, fulfilled_at TEXT DEFAULT '', metadata_json TEXT DEFAULT '{}', UNIQUE(customer_key, watch_id, variant_id));");
        $pdo->exec("CREATE TABLE IF NOT EXISTS payment_drafts (id TEXT PRIMARY KEY, token_hash TEXT NOT NULL, data_json TEXT NOT NULL DEFAULT '{}', status TEXT NOT NULL DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP, expires_at TEXT NOT NULL DEFAULT '', consumed_at TEXT DEFAULT '', payment_id TEXT DEFAULT '');");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payment_drafts_status ON payment_drafts (status, expires_at);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS notification_outbox (id TEXT PRIMARY KEY, customer_key TEXT NOT NULL, channel TEXT NOT NULL DEFAULT 'whatsapp', template TEXT NOT NULL, context_json TEXT DEFAULT '{}', dedupe_key TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'queued', created_at TEXT DEFAULT CURRENT_TIMESTAMP, sent_at TEXT DEFAULT '', error TEXT DEFAULT '', attempts INTEGER NOT NULL DEFAULT 0, last_attempt_at TEXT DEFAULT '', delivered_at TEXT DEFAULT '', delivery_status TEXT DEFAULT '', provider_message_id TEXT DEFAULT '', provider TEXT DEFAULT '', lang TEXT DEFAULT '');");
        foreach (['attempts' => 'INTEGER NOT NULL DEFAULT 0', 'last_attempt_at' => "TEXT DEFAULT ''", 'delivered_at' => "TEXT DEFAULT ''", 'delivery_status' => "TEXT DEFAULT ''", 'provider_message_id' => "TEXT DEFAULT ''", 'provider' => "TEXT DEFAULT ''", 'lang' => "TEXT DEFAULT ''"] as $col => $definition) {
            try { $pdo->exec("ALTER TABLE notification_outbox ADD COLUMN $col $definition"); } catch (Exception $e) {}
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, timestamp TEXT NOT NULL, action TEXT NOT NULL, entity TEXT NOT NULL, entity_id TEXT NOT NULL DEFAULT '', detail_json TEXT NOT NULL DEFAULT '{}', actor TEXT NOT NULL DEFAULT 'admin');");
        try {
            $pdo->exec("ALTER TABLE admin_audit ADD COLUMN actor TEXT NOT NULL DEFAULT 'admin'");
        } catch (Exception $e) {
            if (stripos($e->getMessage(), 'duplicate column name') === false) throw $e;
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_admin_audit_time ON admin_audit (timestamp DESC);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_phone ON orders (phone);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_discount_code ON orders (discount_code COLLATE NOCASE);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payments_order_id ON payments (order_id);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_watches_id_nocase ON watches (id COLLATE NOCASE);");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_users (username TEXT PRIMARY KEY COLLATE NOCASE, password_hash TEXT NOT NULL, role TEXT NOT NULL CHECK(role IN ('admin', 'manager')), permissions_json TEXT NOT NULL DEFAULT '[]', active INTEGER NOT NULL DEFAULT 1, must_change_password INTEGER NOT NULL DEFAULT 1, session_version INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, last_login TEXT NOT NULL DEFAULT '', failed_login_count INTEGER NOT NULL DEFAULT 0, locked_until TEXT NOT NULL DEFAULT '', totp_secret TEXT NOT NULL DEFAULT '', totp_enabled INTEGER NOT NULL DEFAULT 0, full_name TEXT NOT NULL DEFAULT '', phone TEXT NOT NULL DEFAULT '', avatar_url TEXT NOT NULL DEFAULT '');");
        foreach (['failed_login_count' => 'INTEGER NOT NULL DEFAULT 0', 'locked_until' => "TEXT NOT NULL DEFAULT ''", 'totp_secret' => "TEXT NOT NULL DEFAULT ''", 'totp_enabled' => 'INTEGER NOT NULL DEFAULT 0', 'full_name' => "TEXT NOT NULL DEFAULT ''", 'phone' => "TEXT NOT NULL DEFAULT ''", 'avatar_url' => "TEXT NOT NULL DEFAULT ''"] as $column => $definition) {
            try { $pdo->exec("ALTER TABLE admin_users ADD COLUMN $column $definition"); }
            catch (Exception $e) { if (stripos($e->getMessage(), 'duplicate column name') === false) throw $e; }
        }
        foreach (['payment_status' => "TEXT DEFAULT 'unpaid'", 'payment_reference' => "TEXT DEFAULT ''", 'placed_at' => "TEXT DEFAULT ''", 'step' => "INTEGER DEFAULT 0", 'subtotal' => "REAL DEFAULT 0", 'timeline_json' => "TEXT DEFAULT '[]'", 'cod_meta_json' => "TEXT DEFAULT '{}'", 'delivery_note' => "TEXT DEFAULT ''", 'expected_delivery' => "TEXT DEFAULT ''", 'discount_code' => "TEXT DEFAULT ''", 'location_json' => "TEXT DEFAULT '{}'", 'attribution_json' => "TEXT DEFAULT '{}'", 'pricing_snapshot_json' => "TEXT DEFAULT '{}'", 'warranty_meta_json' => "TEXT DEFAULT '{}'", 'source' => "TEXT DEFAULT 'Website'", 'confirmed_at' => "TEXT DEFAULT ''", 'dispatched_at' => "TEXT DEFAULT ''", 'delivered_at' => "TEXT DEFAULT ''", 'cancelled_at' => "TEXT DEFAULT ''"] as $col => $definition) {
            try { $pdo->exec("ALTER TABLE orders ADD COLUMN $col $definition"); } catch (Exception $e) {}
        }
        foreach (['colors_json' => "TEXT DEFAULT '[]'", 'stock_quantity' => 'INTEGER',
            'cost_price' => 'REAL', 'low_stock_threshold' => 'INTEGER',
            'restock_alert_enabled' => "INTEGER DEFAULT 0", 'last_restocked_at' => "TEXT DEFAULT ''"] as $col => $definition) {
            try { $pdo->exec("ALTER TABLE watches ADD COLUMN $col $definition"); } catch (Exception $e) {}
        }
        foreach (['consent_text' => "TEXT DEFAULT ''", 'consent_version' => "TEXT DEFAULT ''",
            'captured_at' => "TEXT DEFAULT ''", 'method' => "TEXT DEFAULT ''"] as $col => $definition) {
            try { $pdo->exec("ALTER TABLE consent_records ADD COLUMN $col $definition"); } catch (Exception $e) {}
        }
        $dbMode = 'pdo';
    } catch (Exception $e) {
        $pdo = null;
    }
}

// Note: SQL queries in this engine use $pdo ($dbMode === 'pdo'); keep 'json' fallback if PDO_SQLite is unavailable.

// JSON storage helper functions
function jsonRead($file, $default = []) {
    if (!file_exists($file)) return $default;
    $fh = @fopen($file, 'rb');
    if (!$fh) return $default;
    @flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    @flock($fh, LOCK_UN);
    fclose($fh);
    if ($raw === false || $raw === '') return $default;
    $decoded = @json_decode($raw, true);
    return is_array($decoded) ? $decoded : $default;
}

function pcV2MirrorSuppressed($file) {
    // Phase 7 cutover: with PC_V2_CUTOVER=1 (and the domain flag on, PDO mode),
    // v1 JSON mirrors are no longer written — v2 poricroma.db is authoritative
    // (shadow syncs run from the in-memory arrays before/after these writes).
    $cutover = strtolower(trim((string)(getenv('PC_V2_CUTOVER') ?: '')));
    if (!in_array($cutover, ['1', 'true', 'on', 'yes'], true)) return false;
    if (($GLOBALS['dbMode'] ?? '') !== 'pdo') return false;
    $domains = [
        'orders.json' => 'orders',
        'watches.json' => 'catalog',
        'payments.json' => 'payments',
        'payment_settings.json' => 'payments',
        'store_settings.json' => 'settings',
        'site_content.json' => 'settings',
        'filter_config.json' => 'settings',
        'categories_config.json' => 'settings',
        'email_settings.json' => 'settings',
        'notification_settings.json' => 'settings',
        'courier_settings.json' => 'settings',
    ];
    $base = basename((string)$file);
    return isset($domains[$base]) && pcV2Enabled($domains[$base]);
}

function jsonWrite($file, $data) {
    if (pcV2MirrorSuppressed($file)) return true; // Phase 7: mirror retired, v2 is source
    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($encoded === false) return false;
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $encoded, LOCK_EX) === false) return false;
    @chmod($tmp, 0640);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function pcTransactionIsActive($pdo) {
    if (!$pdo) return false;
    if ($pdo->inTransaction()) return true;
    $key = spl_object_hash($pdo);
    return !empty($GLOBALS['pcImmediateTransactions'][$key]);
}

function pcBeginImmediate($pdo) {
    if (!$pdo || pcTransactionIsActive($pdo)) return false;
    $pdo->exec('BEGIN IMMEDIATE');
    // Some PDO SQLite builds do not report SQL-started transactions via inTransaction().
    $GLOBALS['pcImmediateTransactions'][spl_object_hash($pdo)] = true;
    return true;
}

function pcCommitTransaction($pdo) {
    if (!$pdo) return false;
    $key = spl_object_hash($pdo);
    if (!empty($GLOBALS['pcImmediateTransactions'][$key])) {
        $pdo->exec('COMMIT');
        unset($GLOBALS['pcImmediateTransactions'][$key]);
        return true;
    }
    if (!$pdo->inTransaction()) return false;
    $pdo->commit();
    return true;
}

function pcRollbackTransaction($pdo) {
    if (!$pdo) return false;
    $key = spl_object_hash($pdo);
    if (!empty($GLOBALS['pcImmediateTransactions'][$key])) {
        $pdo->exec('ROLLBACK');
        unset($GLOBALS['pcImmediateTransactions'][$key]);
        return true;
    }
    if (!$pdo->inTransaction()) return false;
    $pdo->rollBack();
    return true;
}

function pcStorefrontRoot() {
    return $GLOBALS['pcStorefrontRoot'] ?? dirname(__DIR__);
}

function pcPrivateRoot() {
    return (string)($GLOBALS['pcPrivateRoot'] ?? '');
}

function pcMediaRoot() {
    if (!empty($GLOBALS['uploadDir'])) return (string)$GLOBALS['uploadDir'];
    $privateRoot = pcPrivateRoot();
    return $privateRoot !== '' ? $privateRoot . '/media' : pcStorefrontRoot() . '/uploads';
}

function pcDataRoot() {
    if (!empty($GLOBALS['dataDir'])) return (string)$GLOBALS['dataDir'];
    $privateRoot = pcPrivateRoot();
    return $privateRoot !== '' ? $privateRoot . '/database' : pcStorefrontRoot() . '/data';
}

// Phase 4 media organisation: uploads are routed by kind into subfolders of
// the media root and referenced by relative storage keys (no leading slash),
// e.g. "products/<id>/<file>.jpg". Public URL stays "/uploads/<key>" via the
// uploads symlink (private mode) or the real uploads folder (legacy mode).
function pcMediaSlug($value) {
    $slug = strtolower(trim((string)$value));
    $slug = preg_replace('/[^a-z0-9-_]+/', '-', $slug);
    $slug = trim((string)$slug, '-_');
    return $slug !== '' ? substr($slug, 0, 64) : 'pending';
}
function pcMediaKindDir($kind, $productId = '') {
    $kind = strtolower(trim((string)$kind));
    if ($kind === '' ) return 'products/pending';
    if ($kind === 'avatars') return 'avatars';
    if ($kind === 'branding') return 'branding';
    if ($kind === 'products' || $kind === 'product') return 'products/' . pcMediaSlug($productId);
    return null; // unknown kind
}
function pcMediaUrlToKey($value) {
    $text = trim((string)$value);
    if (strpos($text, '/uploads/') === 0) return substr($text, strlen('/uploads/'));
    if (preg_match('#^(products|branding|avatars)/[A-Za-z0-9._/-]+$#', $text)) return $text;
    return null;
}
function pcMediaKeyIsSafe($key) {
    $key = trim((string)$key);
    if ($key === '' || $key[0] === '/' || strpos($key, '\\') !== false || strpos($key, "\0") !== false) return false;
    foreach (explode('/', $key) as $part) {
        if ($part === '' || $part === '.' || $part === '..') return false;
    }
    return (bool)preg_match('#\.(jpe?g|png|webp|gif)$#i', $key);
}
function pcMediaCollectReferencedKeys($pdo, $dataDir) {
    $found = [];
    $walk = function ($v) use (&$walk, &$found) {
        if (is_string($v)) {
            $key = pcMediaUrlToKey($v);
            if ($key !== null && pcMediaKeyIsSafe($key)) $found[$key] = true;
        } elseif (is_array($v)) {
            foreach ($v as $item) $walk($item);
        }
    };
    $walk(pcLoadCatalogWatches($pdo, $dataDir));
    $walk(pcLoadSiteContent($pdo, $dataDir));
    $walk(pcStoreSettings($pdo, $dataDir));
    foreach (pcAdminUsersRead($pdo, $dataDir) as $user) {
        if (!empty($user['avatar_url'])) $walk($user['avatar_url']);
    }
    return $found;
}
function pcMediaMakeThumbs($cleanBytes, $ext, $destDir, $baseName) {
    $thumbs = []; // width => absolute path
    if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) return $thumbs;
    $extLower = strtolower((string)$ext);
    if ($extLower === 'gif') return $thumbs; // keep animation; no thumbs
    $src = @imagecreatefromstring($cleanBytes);
    if (!$src) return $thumbs;
    $origW = imagesx($src); $origH = imagesy($src);
    $thumbDir = rtrim($destDir, '/') . '/thumbs';
    foreach ([400, 800] as $targetW) {
        if ($origW <= $targetW) continue;
        $newH = max(1, (int)round($origH * $targetW / $origW));
        $canvas = @imagecreatetruecolor($targetW, $newH);
        if (!$canvas) continue;
        if ($extLower === 'jpg' || $extLower === 'jpeg') {
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
        } else {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefill($canvas, 0, 0, $transparent);
            imagealphablending($canvas, true);
        }
        if (!@imagecopyresampled($canvas, $src, 0, 0, 0, 0, $targetW, $newH, $origW, $origH)) {
            imagedestroy($canvas);
            continue;
        }
        if (!is_dir($thumbDir)) @mkdir($thumbDir, 0750, true);
        $useWebp = function_exists('imagewebp');
        $thumbPath = $thumbDir . '/' . $baseName . '-' . $targetW . ($useWebp ? '.webp' : '.jpg');
        $ok = $useWebp ? @imagewebp($canvas, $thumbPath, 82) : @imagejpeg($canvas, $thumbPath, 82);
        imagedestroy($canvas);
        if ($ok && is_file($thumbPath)) {
            @chmod($thumbPath, 0644);
            $thumbs[$targetW] = $thumbPath;
        }
    }
    imagedestroy($src);
    return $thumbs;
}

function pcAdminHostName() {
    $raw = strtolower(trim((string)(getenv('PORICROMA_ADMIN_HOST') ?: '')));
    $raw = preg_replace('#^https?://#', '', $raw);
    $raw = preg_replace('#[/:].*$#', '', $raw);
    return rtrim($raw, '.');
}

function pcAdminHostConfigured() {
    return pcAdminHostName() !== '';
}

function pcRequestHostName() {
    $info = pcParseHostAuthority((string)($_SERVER['HTTP_HOST'] ?? ''));
    return $info ? $info['name'] : '';
}

// True when admin features may be used on the current host. Without PORICROMA_ADMIN_HOST
// (single-site install) every host is allowed; with it, only the admin host is.
function pcIsAdminHost() {
    return !pcAdminHostConfigured() || pcRequestHostName() === pcAdminHostName();
}

function pcAdminPublicUrl($fallbackOrigin) {
    $host = pcAdminHostName();
    return $host !== '' ? 'https://' . $host . '/' : rtrim((string)$fallbackOrigin, '/') . '/admin/index.html';
}

function pcLogAdminAction($pdo, $dataDir, $action, $entity, $entityId = '', $detail = []) {
    $entry = [
        'timestamp' => gmdate('c'),
        'action' => (string)$action,
        'entity' => (string)$entity,
        'entity_id' => (string)$entityId,
        'detail' => is_array($detail) ? $detail : [],
        'actor' => (string)($GLOBALS['pcAdminActor'] ?? 'admin')
    ];
    $file = $dataDir . '/admin_audit.json';
    $lock = @fopen($dataDir . '/.admin-audit.lock', 'c+');
    if ($lock) @flock($lock, LOCK_EX);
    $entries = jsonRead($file, []);
    if (!is_array($entries)) $entries = [];
    array_unshift($entries, $entry);
    $stored = jsonWrite($file, array_slice($entries, 0, 500)) !== false;
    if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO admin_audit (timestamp, action, entity, entity_id, detail_json, actor) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$entry['timestamp'], $entry['action'], $entry['entity'], $entry['entity_id'], json_encode($entry['detail']), $entry['actor']]);
            $stored = true;
        } catch (Exception $e) {}
    }
    return $stored;
}

function pcSanitizeNotificationContext($context) {
    $source = is_array($context) ? $context : [];
    $clean = [];
    foreach ($source as $key => $value) {
        $label = strtolower(trim(str_replace('-', '_', (string)$key)));
        if ($label === '' || preg_match('/(^|_)(phone|mobile|email|e_mail|name|customer|full_name|address)($|_)/', $label)) continue;
        if (is_string($value)) {
            $value = preg_replace('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', '', $value);
            $value = preg_replace('/(?<!\d)(?:\+?880)?01[3-9]\d{8}(?!\d)/', '', $value);
            $value = preg_replace('/\s+/', ' ', trim($value));
        }
        $clean[$key] = $value;
    }
    return $clean;
}

function pcMaskAdminKey($value) {
    $text = (string)($value ?? '');
    $length = strlen($text);
    return $length > 4 ? str_repeat('*', 4) . substr($text, -4) : str_repeat('*', $length);
}

function pcIsBackupSecretKey($key) {
    $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$key));
    return (bool)preg_match('/(secret|password|passwd|token|credential|credentials|authorization|apikey|privatekey)$/', $normalized)
        || in_array($normalized, ['secret', 'password', 'token', 'apikey', 'webhooksecret'], true);
}

function pcMergeRedactedSettings($current, $incoming) {
    if (!is_array($incoming)) return $incoming;
    $result = is_array($current) ? $current : [];
    foreach ($incoming as $key => $value) {
        if (pcIsBackupSecretKey($key) && ($value === '' || $value === null) && !empty($result[$key])) continue;
        $result[$key] = pcMergeRedactedSettings(isset($result[$key]) ? $result[$key] : null, $value);
    }
    return $result;
}

function pcBackupContainsRedactedSecret($value) {
    if (!is_array($value)) return false;
    foreach ($value as $key => $item) {
        if (pcIsBackupSecretKey($key) && ($item === '' || $item === null)) return true;
        if (pcBackupContainsRedactedSecret($item)) return true;
    }
    return false;
}

function pcBackupPreview($payload) {
    if (!is_array($payload) || array_keys($payload) === range(0, count($payload) - 1)) {
        throw new Exception('Backup payload must be a JSON object');
    }
    $keys = ['orders', 'watches', 'payments', 'analytics_events', 'consent_records', 'stock_alerts', 'notification_outbox'];
    $found = false;
    foreach ($keys as $key) { if (array_key_exists($key, $payload)) { $found = true; break; } }
    if (!$found) throw new Exception('Backup payload has no recognized data sections');
    $counts = [];
    $warnings = [];
    foreach ($keys as $key) {
        if (!array_key_exists($key, $payload)) {
            $counts[$key] = 0;
            $warnings[] = 'Missing section: ' . $key;
        } elseif (is_array($payload[$key])) {
            $counts[$key] = count($payload[$key]);
        } else {
            $counts[$key] = 0;
            $warnings[] = 'Invalid section shape: ' . $key;
        }
    }
    foreach (['settings', 'filters', 'content'] as $key) {
        if (array_key_exists($key, $payload) && !is_array($payload[$key])) $warnings[] = 'Invalid section shape: ' . $key;
    }
    $exportedAt = (string)($payload['timestamp'] ?? ($payload['exported_at'] ?? ($payload['date'] ?? '')));
    if ($exportedAt === '') $warnings[] = 'Backup timestamp is missing';
    $version = (string)($payload['version'] ?? '');
    if ($version === '') $warnings[] = 'Backup version is missing';
    if (pcBackupContainsRedactedSecret($payload['settings'] ?? []) || pcBackupContainsRedactedSecret($payload['payment_settings'] ?? [])) {
        $warnings[] = 'Secret fields are redacted; existing secret values will be preserved on restore.';
    }
    return [
        'success' => true,
        'version' => $version,
        'exported_at' => $exportedAt,
        'timestamp' => $exportedAt,
        'counts' => $counts,
        'warnings' => $warnings
    ];
}

function pcCouponCodeFromSource($source) {
    if (!is_array($source)) return '';
    foreach (['discountCode', 'discount_code', 'couponCode', 'coupon_code', 'coupon'] as $key) {
        $value = strtoupper(trim((string)($source[$key] ?? '')));
        if ($value !== '') return substr($value, 0, 40);
    }
    return '';
}

function pcBuildCouponReport($pdo, $dataDir) {
    $stats = [];
    $ensure = function ($code) use (&$stats) {
        if (!isset($stats[$code])) {
            $stats[$code] = ['code' => $code, 'applied' => 0, 'rejected' => 0, 'discount' => 0.0, 'orders' => 0, 'revenue' => 0.0];
        }
        return $code;
    };
    foreach (jsonRead($dataDir . '/analytics_events.json', []) as $event) {
        if (!is_array($event) || !in_array(($event['event_type'] ?? ''), ['coupon_applied', 'coupon_rejected'], true)) continue;
        $meta = json_decode((string)($event['meta_json'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $code = pcCouponCodeFromSource($meta);
        if ($code === '') continue;
        $ensure($code);
        if (($event['event_type'] ?? '') === 'coupon_applied') {
            $stats[$code]['applied']++;
            $stats[$code]['discount'] += (float)($meta['discount'] ?? 0);
        } else {
            $stats[$code]['rejected']++;
        }
    }
    foreach (pcLoadAllOrders($pdo, $dataDir) as $order) {
        $code = pcCouponCodeFromSource($order);
        if ($code === '') continue;
        $ensure($code);
        $stats[$code]['orders']++;
        $stats[$code]['revenue'] += (float)($order['total'] ?? ($order['subtotal'] ?? 0));
    }
    $codes = [];
    foreach ($stats as $entry) {
        $entry['discount'] = round($entry['discount'], 2);
        $entry['revenue'] = round($entry['revenue'], 2);
        $codes[] = $entry;
    }
    usort($codes, function ($a, $b) {
        return ($b['applied'] <=> $a['applied']) ?: strcmp($a['code'], $b['code']);
    });
    return $codes;
}

function pcBuildSearchInsights($dataDir, $pdo = null) {
    $searches = [];
    $sessions = [];
    $attribution = [];
    $events = jsonRead($dataDir . '/analytics_events.json', []);
    foreach ($events as $event) {
        if (!is_array($event) || !in_array(($event['event_type'] ?? ''), ['search', 'search_no_results'], true)) continue;
        $meta = json_decode((string)($event['meta_json'] ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $term = strtolower(trim((string)($event['search_term'] ?? ($meta['searchTerm'] ?? ($meta['search_term'] ?? '')))));
        $term = substr($term, 0, 80);
        $timestamp = (string)($event['timestamp'] ?? '');
        $page = substr((string)($meta['page'] ?? ''), 0, 40);
        $sessionId = substr((string)($meta['sessionId'] ?? ''), 0, 80);
        $source = substr((string)($meta['source'] ?? 'storefront'), 0, 40) ?: 'storefront';
        if ($term !== '') {
            if (!isset($searches[$term])) $searches[$term] = ['term' => $term, 'count' => 0, 'zero_count' => 0, 'last_seen' => ''];
            if (($event['event_type'] ?? '') === 'search_no_results') {
                $searches[$term]['zero_count']++;
                $searches[$term]['last_seen'] = max($searches[$term]['last_seen'], $timestamp);
            } else {
                $searches[$term]['count']++;
                $searches[$term]['last_seen'] = max($searches[$term]['last_seen'], $timestamp);
                if (isset($meta['resultCount']) && (int)$meta['resultCount'] === 0) $searches[$term]['zero_count']++;
                if (isset($meta['result_count']) && (int)$meta['result_count'] === 0) $searches[$term]['zero_count']++;
            }
        }
        if (!isset($attribution[$source])) $attribution[$source] = ['source' => $source, 'sessions' => [], 'events' => 0, 'orders' => 0];
        $attribution[$source]['events']++;
        if ($sessionId !== '') {
            $attribution[$source]['sessions'][$sessionId] = true;
            if (!isset($sessions[$sessionId])) {
                $sessions[$sessionId] = ['sessionId' => substr($sessionId, 0, 12), 'events' => 0, 'last_seen' => '', 'first_page' => $page, 'last_page' => $page];
            }
            $sessions[$sessionId]['events']++;
            $sessions[$sessionId]['last_seen'] = max($sessions[$sessionId]['last_seen'], $timestamp);
            $sessions[$sessionId]['last_page'] = $page ?: $sessions[$sessionId]['last_page'];
        }
    }
    foreach (pcLoadAllOrders($pdo, $dataDir) as $order) {
        $source = '';
        foreach (['attribution_source', 'attributionSource', 'source'] as $key) {
            if (!empty($order[$key])) { $source = substr((string)$order[$key], 0, 40); break; }
        }
        if ($source === '') continue;
        if (!isset($attribution[$source])) $attribution[$source] = ['source' => $source, 'sessions' => [], 'events' => 0, 'orders' => 0];
        $attribution[$source]['orders']++;
    }
    $zeroResults = [];
    $searchRows = [];
    foreach ($searches as $entry) {
        if ($entry['zero_count'] > 0) {
            $zeroResults[] = ['term' => $entry['term'], 'count' => $entry['zero_count'], 'last_seen' => $entry['last_seen']];
        }
        $searchRows[] = $entry;
    }
    usort($zeroResults, function ($a, $b) { return ($b['count'] <=> $a['count']) ?: strcmp($a['term'], $b['term']); });
    usort($searchRows, function ($a, $b) { return ($b['count'] <=> $a['count']) ?: strcmp($a['term'], $b['term']); });
    $attributionRows = [];
    foreach ($attribution as $entry) {
        if ($entry['events'] === 0 && $entry['orders'] === 0 && empty($entry['sessions'])) continue;
        $attributionRows[] = ['source' => $entry['source'], 'sessions' => count($entry['sessions']), 'events' => $entry['events'], 'orders' => $entry['orders']];
    }
    usort($attributionRows, function ($a, $b) { return ($b['events'] <=> $a['events']) ?: strcmp($a['source'], $b['source']); });
    $sessionRows = array_values($sessions);
    usort($sessionRows, function ($a, $b) { return strcmp($b['last_seen'], $a['last_seen']); });
    return [
        'zero_results' => $zeroResults,
        'searches' => $searchRows,
        'attribution' => $attributionRows,
        'sessions' => $sessionRows
    ];
}

function pcSendCsv($filename, $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $handle = fopen('php://output', 'w');
    fwrite($handle, "\xEF\xBB\xBF");
    foreach ($rows as $row) fputcsv($handle, $row, ',', '"', '\\');
    fclose($handle);
    exit;
}

function pcCodNdrLabels() {
    return [
        'customer_unreachable' => 'Customer unreachable',
        'wrong_number' => 'Wrong number',
        'address_incomplete' => 'Address incomplete',
        'customer_not_available' => 'Customer not available',
        'customer_refused' => 'Customer refused',
        'product_concern' => 'Product concern',
        'duplicate_order' => 'Duplicate order',
        'other' => 'Other'
    ];
}

function pcCodText($value, $length) {
    $text = trim((string)$value);
    if (function_exists('mb_substr')) return mb_substr($text, 0, $length);
    return substr($text, 0, $length);
}

function pcNormalizeCodMeta($source) {
    $raw = is_array($source) ? $source : [];
    $reason = strtolower(trim((string)($raw['ndrReason'] ?? '')));
    $labels = pcCodNdrLabels();
    if ($reason !== '' && !isset($labels[$reason])) $reason = 'other';
    $status = strtolower(trim((string)($raw['codStatus'] ?? '')));
    $allowedStatuses = ['pending', 'with_courier', 'collected', 'remitted', 'reconciled', 'exception'];
    if (!in_array($status, $allowedStatuses, true)) $status = '';
    $attempts = (int)($raw['attempts'] ?? 0);
    $attempts = max(0, min(10, $attempts));
    $trackingLink = pcCodText($raw['trackingLink'] ?? ($raw['tracking_link'] ?? ($raw['courierTrackingUrl'] ?? ($raw['courier_tracking_url'] ?? ''))), 500);
    if ($trackingLink !== '' && !preg_match('/^https?:\/\//i', $trackingLink)) $trackingLink = '';
    return [
        'courier' => pcCodText($raw['courier'] ?? '', 80),
        'awb' => pcCodText($raw['awb'] ?? '', 80),
        'trackingLink' => $trackingLink,
        'attempts' => $attempts,
        'ndrReason' => $reason,
        'ndrNote' => pcCodText($raw['ndrNote'] ?? '', 240),
        'codStatus' => $status,
        'reconciliationNote' => pcCodText($raw['reconciliationNote'] ?? '', 240),
        'reconciledAt' => pcCodText($raw['reconciledAt'] ?? '', 40)
    ];
}

function pcNormalizeOrderSource($source, $default = 'Website') {
    $raw = '';
    if (is_array($source)) {
        foreach (['source', 'orderSource', 'order_source', 'attribution_source', 'attributionSource'] as $key) {
            if (!empty($source[$key])) { $raw = pcCleanLocationText($source[$key], 60); break; }
        }
    } else {
        $raw = pcCleanLocationText($source, 60);
    }
    if ($raw === '') return $default ?: '';
    $aliases = [
        'fb' => 'Facebook', 'facebook' => 'Facebook',
        'insta' => 'Instagram', 'ig' => 'Instagram', 'instagram' => 'Instagram',
        'wa' => 'WhatsApp', 'whatsapp' => 'WhatsApp',
        'messenger' => 'Messenger', 'fb messenger' => 'Messenger', 'facebook messenger' => 'Messenger',
        'phone' => 'Phone Call', 'call' => 'Phone Call', 'phone call' => 'Phone Call',
        'web' => 'Website', 'website' => 'Website', 'store' => 'Website', 'storefront' => 'Website'
    ];
    $key = strtolower($raw);
    return isset($aliases[$key]) ? $aliases[$key] : $raw;
}

function pcNormalizeWarrantyClaims($source) {
    $source = is_array($source) ? $source : [];
    $claims = [];
    foreach ($source as $key => $value) {
        if (!is_array($value)) continue;
        $itemKey = trim((string)$key);
        if ($itemKey === '') continue;
        $type = strtolower(trim((string)($value['type'] ?? 'full')));
        if (!in_array($type, ['full', 'machine', 'color'], true)) $type = 'full';
        $claimedAt = trim((string)($value['claimedAt'] ?? ($value['claimed_at'] ?? '')));
        $claims[$itemKey] = [
            'claimed' => !empty($value['claimed']),
            'claimedAt' => function_exists('mb_substr') ? mb_substr($claimedAt, 0, 40) : substr($claimedAt, 0, 40),
            'type' => $type,
            'note' => function_exists('mb_substr') ? mb_substr(trim((string)($value['note'] ?? '')), 0, 240) : substr(trim((string)($value['note'] ?? '')), 0, 240)
        ];
    }
    return $claims;
}

function pcOrderWithCodMeta($order) {
    if (!is_array($order)) return $order;
    $codSource = $order['codMeta'] ?? null;
    $hasCodSource = is_array($codSource) && !empty(array_filter($codSource));
    if (!$hasCodSource && !empty($order['cod_meta_json'])) {
        $decodedCod = json_decode((string)$order['cod_meta_json'], true);
        if (is_array($decodedCod)) $codSource = $decodedCod;
    }
    $order['codMeta'] = pcNormalizeCodMeta(is_array($codSource) ? $codSource : []);
    $order['location'] = pcNormalizeOrderLocation($order);
    $order['source'] = pcNormalizeOrderSource($order);
    $attrSource = $order['attribution'] ?? [];
    if (!$attrSource && !empty($order['attribution_json'])) {
        $decodedAttribution = json_decode((string)$order['attribution_json'], true);
        if (is_array($decodedAttribution)) $attrSource = $decodedAttribution;
    }
    $order['attribution'] = pcNormalizeAdAttribution($attrSource);
    $order['metaPixelEventId'] = $order['attribution']['metaPixelEventId'] ?? '';
    $claimsSource = $order['warrantyClaims'] ?? [];
    if (!$claimsSource && !empty($order['warranty_meta_json'])) {
        $decoded = json_decode((string)$order['warranty_meta_json'], true);
        $claimsSource = is_array($decoded) ? $decoded : [];
    }
    $order['warrantyClaims'] = pcNormalizeWarrantyClaims($claimsSource);
    $snapshot = $order['pricingSnapshot'] ?? null;
    if (!is_array($snapshot) && !empty($order['pricing_snapshot_json'])) {
        $decoded = json_decode((string)$order['pricing_snapshot_json'], true);
        $snapshot = is_array($decoded) ? $decoded : [];
    }
    $order['pricingSnapshot'] = is_array($snapshot) ? $snapshot : [];
    $order['tracking_token'] = pcIssueTrackingToken($order);
    return $order;
}

function pcCleanLocationText($value, $limit = 90) {
    if ($value === null || is_array($value) || is_object($value)) return '';
    $text = trim(preg_replace('/\s+/', ' ', (string)$value), " \t\r\n,");
    $text = function_exists('mb_substr') ? mb_substr($text, 0, $limit) : substr($text, 0, $limit);
    return $text;
}

function pcParseAddressLocation($address) {
    $text = pcCleanLocationText($address, 600);
    if ($text === '') return [];
    $parts = array_values(array_filter(array_map(function ($part) { return pcCleanLocationText($part); }, explode(',', $text)), 'strlen'));
    if ($parts && strtolower(end($parts)) === 'bangladesh') array_pop($parts);
    while ($parts && preg_match('/^-\s*\d+$/', end($parts))) array_pop($parts);
    if (count($parts) < 4) return [];
    return [
        'division' => pcCleanLocationText($parts[count($parts) - 1]),
        'district' => pcCleanLocationText($parts[count($parts) - 2]),
        'thana' => pcCleanLocationText($parts[count($parts) - 3]),
        'locality' => count($parts) >= 4 ? pcCleanLocationText($parts[count($parts) - 4]) : '',
        'village' => count($parts) >= 5 ? pcCleanLocationText($parts[count($parts) - 5]) : ''
    ];
}

function pcNormalizeOrderLocation($source) {
    $source = is_array($source) ? $source : [];
    $location = is_array($source['location'] ?? null) ? $source['location'] : [];
    if (!$location && !empty($source['location_json'])) {
        $decoded = json_decode((string)$source['location_json'], true);
        $location = is_array($decoded) ? $decoded : [];
    }
    $address = $location['address'] ?? $source['address'] ?? ($source['full_address'] ?? '');
    $parsed = pcParseAddressLocation($address);
    $destination = pcCleanLocationText($location['destination'] ?? ($source['destination'] ?? ''));
    $destinationParts = array_values(array_filter(array_map(function ($part) { return pcCleanLocationText($part); }, explode(',', $destination)), 'strlen'));

    $first = function () {
        foreach (func_get_args() as $value) {
            $text = pcCleanLocationText($value);
            if ($text !== '') return $text;
        }
        return '';
    };
    $district = $first($location['district'] ?? null, $source['district'] ?? null, $source['district_name'] ?? null, $destinationParts[0] ?? null, $parsed['district'] ?? null);
    $division = $first($location['division'] ?? null, $source['division'] ?? null, $source['division_name'] ?? null, $destinationParts[1] ?? null, $parsed['division'] ?? null);
    $thana = $first($location['thana'] ?? null, $location['upazila'] ?? null, $source['thana'] ?? null, $source['upazila'] ?? null, $source['thana_name'] ?? null, $parsed['thana'] ?? null);
    $area = $first($location['area'] ?? null, $source['area'] ?? null, $source['area_name'] ?? null);
    $unionName = $first($location['union'] ?? null, $source['union'] ?? null, $source['union_name'] ?? null);
    $village = $first($location['village'] ?? null, $source['village'] ?? null, $source['village_name'] ?? null, $source['local_area'] ?? null, $source['localArea'] ?? null, $parsed['village'] ?? null);
    $locality = $first($location['locality'] ?? null, $parsed['locality'] ?? null);
    $place = $first($village, $area, $unionName, $locality, $thana, $district, $division);
    $labelParts = [$place];
    foreach ([$thana, $district, $division] as $value) {
        if ($value !== '' && !in_array(strtolower($value), array_map('strtolower', $labelParts), true)) $labelParts[] = $value;
    }
    return [
        'division' => $division,
        'district' => $district,
        'thana' => $thana,
        'area' => $area,
        'union' => $unionName,
        'locality' => $locality,
        'village' => $village,
        'place' => $place,
        'label' => implode(', ', array_values(array_filter($labelParts, 'strlen'))) . ($place ? ', Bangladesh' : '')
    ];
}

function pcBuildOrderHeatmap($orders) {
    $orders = is_array($orders) ? $orders : [];
    $districts = [];
    $places = [];
    $totalOrders = 0;
    $dhakaOrders = 0;
    $locatedOrders = 0;
    $lastOrderAt = '';

    foreach ($orders as $order) {
        if (!is_array($order)) continue;
        $location = pcNormalizeOrderLocation($order);
        $district = $location['district'] ?: ($location['division'] ?: 'Unspecified');
        $place = $location['place'] ?: 'Unspecified location';
        $zone = (string)($order['delivery_zone'] ?? ($order['deliveryZone'] ?? ''));
        $status = strtolower(trim((string)($order['status'] ?? '')));
        $delivered = $status === 'delivered';
        $amount = 0.0;
        if ($delivered) $amount = (float)($order['total'] ?? ($order['subtotal'] ?? 0));
        $placedAt = (string)($order['placed_at'] ?? ($order['placedAt'] ?? ''));
        $isDhaka = strtolower($district) === 'dhaka' || strpos(strtolower($zone), 'inside dhaka') !== false;

        $totalOrders++;
        if ($location['place'] !== '') $locatedOrders++;
        if ($isDhaka) $dhakaOrders++;
        if ($placedAt) $lastOrderAt = max($lastOrderAt, $placedAt);

        $districtKey = strtolower($district);
        if (!isset($districts[$districtKey])) {
            $districts[$districtKey] = ['district' => $district, 'division' => $location['division'], 'orders' => 0, 'delivered' => 0, 'revenue' => 0.0, 'last_order' => ''];
        }
        $districts[$districtKey]['orders']++;
        if ($delivered) {
            $districts[$districtKey]['delivered']++;
            $districts[$districtKey]['revenue'] += $amount;
        }
        if ($placedAt) $districts[$districtKey]['last_order'] = max($districts[$districtKey]['last_order'], $placedAt);

        $placeKey = $districtKey . '|' . strtolower($place);
        if (!isset($places[$placeKey])) {
            $places[$placeKey] = [
                'place' => $place, 'district' => $district, 'division' => $location['division'],
                'thana' => $location['thana'], 'area' => $location['area'] ?: ($location['union'] ?: $location['locality']),
                'village' => $location['village'], 'delivery_zone' => $zone, 'orders' => 0,
                'delivered' => 0, 'revenue' => 0.0, 'last_order' => '', 'is_dhaka' => $isDhaka
            ];
        }
        $places[$placeKey]['orders']++;
        if ($delivered) {
            $places[$placeKey]['delivered']++;
            $places[$placeKey]['revenue'] += $amount;
        }
        if ($placedAt) $places[$placeKey]['last_order'] = max($places[$placeKey]['last_order'], $placedAt);
    }

    $sortRows = function ($entries) {
        $rows = [];
        foreach ($entries as $entry) {
            $entry['revenue'] = round((float)$entry['revenue'], 2);
            $rows[] = $entry;
        }
        usort($rows, function ($a, $b) {
            if ($a['orders'] !== $b['orders']) return $b['orders'] <=> $a['orders'];
            return strcasecmp((string)($a['district'] ?? ''), (string)($b['district'] ?? ''))
                ?: strcasecmp((string)($a['place'] ?? ($a['district'] ?? '')), (string)($b['place'] ?? ($b['district'] ?? '')));
        });
        return $rows;
    };
    $districtRows = $sortRows(array_values($districts));
    $placeRows = $sortRows(array_values($places));
    $dhakaRows = array_values(array_filter($placeRows, function ($row) { return !empty($row['is_dhaka']); }));

    return [
        'generated_at' => gmdate('c'),
        'summary' => [
            'total_orders' => $totalOrders,
            'located_orders' => $locatedOrders,
            'dhaka_orders' => $dhakaOrders,
            'outside_dhaka_orders' => $totalOrders - $dhakaOrders,
            'district_count' => count($districts),
            'place_count' => count($places),
            'top_district' => $districtRows[0]['district'] ?? '',
            'top_place' => $placeRows[0]['place'] ?? '',
            'last_order_at' => $lastOrderAt
        ],
        'dhaka' => ['count' => count($dhakaRows), 'places' => $dhakaRows],
        'bangladesh' => ['districts' => $districtRows, 'places' => $placeRows, 'count' => count($districtRows)]
    ];
}

function pcPublicPaymentView($payment, $orderCommitted = null) {
    $fields = ['id', 'order_id', 'method', 'provider', 'amount', 'currency', 'status', 'trx_id',
        'gateway_reference', 'reference', 'created_at', 'updated_at', 'verified_at'];
    $view = [];
    foreach ($fields as $field) $view[$field] = $payment[$field] ?? null;
    $meta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    foreach (['submitted_method', 'amount_sent', 'amount_mismatch', 'expected_amount'] as $field) {
        if (array_key_exists($field, $meta)) $view[$field] = $meta[$field];
    }
    if ($orderCommitted !== null) $view['order_committed'] = (bool)$orderCommitted;
    if (!empty($meta['tracking_token'])) {
        $view['tracking_token'] = $meta['tracking_token'];
    } else {
        $orderData = $meta['order_data'] ?? null;
        if ($orderCommitted && is_array($orderData)) $view['tracking_token'] = pcIssueTrackingToken($orderData);
    }
    return $view;
}

function pcPaymentOrderCommitted($orders, $payment) {
    $orderId = strtoupper((string)($payment['order_id'] ?? ''));
    if ($orderId === '') return false;
    foreach ($orders as $order) {
        if (strtoupper((string)($order['id'] ?? '')) === $orderId) return true;
    }
    return false;
}

function pcBdDateTime($value) {
    if (!$value) return null;
    try {
        return (new DateTimeImmutable((string)$value))->setTimezone(new DateTimeZone('Asia/Dhaka'));
    } catch (Exception $e) {
        return null;
    }
}

function pcAnalyticsPeriod($period, $anchorValue, $startValue, $endValue, $compare) {
    $tz = new DateTimeZone('Asia/Dhaka');
    try {
        $anchor = $anchorValue ? (new DateTimeImmutable((string)$anchorValue . ' 00:00:00', $tz)) : (new DateTimeImmutable('today', $tz));
    } catch (Exception $e) {
        $anchor = new DateTimeImmutable('today', $tz);
    }
    if ($period === 'custom') {
        try {
            $start = new DateTimeImmutable((string)$startValue . ' 00:00:00', $tz);
            $last = new DateTimeImmutable((string)$endValue . ' 00:00:00', $tz);
        } catch (Exception $e) {
            throw new Exception('Choose a valid custom start and end date');
        }
        if ($last < $start) throw new Exception('The custom end date must be on or after the start date');
        $end = $last->modify('+1 day');
        $span = (int)$start->diff($last)->format('%a') + 1;
        $prevStart = $compare ? $start->modify('-' . $span . ' days') : $start;
        $prevEnd = $compare ? $start : $start;
        $anchor = $start;
    } elseif ($period === 'week') {
        $start = $anchor->modify('-' . (int)$anchor->format('N') . ' +1 days');
        $end = $start->modify('+7 days');
        $prevStart = $start->modify('-7 days');
        $prevEnd = $start;
    } elseif ($period === 'year') {
        $start = new DateTimeImmutable($anchor->format('Y') . '-01-01', $tz);
        $end = $start->modify('+1 year');
        $prevStart = $start->modify('-1 year');
        $prevEnd = $start;
    } else {
        $period = 'month';
        $start = new DateTimeImmutable($anchor->format('Y-m') . '-01', $tz);
        $end = $start->modify('+1 month');
        $prevStart = $start->modify('-1 month');
        $prevEnd = $start;
    }
    if (!$compare) { $prevStart = $start; $prevEnd = $start; }
    return [$period, $anchor, $start, $end, $prevStart, $prevEnd];
}

function pcAnalyticsInRange($dt, $start, $end) {
    return $dt && $dt->format('Y-m-d') >= $start->format('Y-m-d') && $dt->format('Y-m-d') < $end->format('Y-m-d');
}

function pcAnalyticsLabels($period, $start, $end) {
    if ($period === 'week') return ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    if ($period === 'year') return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    if ($period === 'month') {
        $labels = [];
        for ($d = 1; $d <= 31; $d++) $labels[] = (string)$d;
        return $labels;
    }
    $span = (int)$start->diff($end)->format('%a');
    if ($span <= 62) {
        $labels = [];
        for ($d = 0; $d < $span; $d++) $labels[] = $start->modify('+' . $d . ' days')->format('d M');
        return $labels;
    }
    $labels = [];
    for ($w = 0, $total = (int)ceil($span / 7); $w < $total; $w++) $labels[] = 'Week ' . ($w + 1);
    return $labels;
}

function pcAnalyticsBucket($period, $dt, $start, $end) {
    if (!$dt || !pcAnalyticsInRange($dt, $start, $end)) return null;
    if ($period === 'week') return (int)$dt->format('N') - 1;
    if ($period === 'year') return (int)$dt->format('n') - 1;
    if ($period === 'month') return (int)$dt->format('j') - 1;
    $day = (int)$start->diff($dt)->format('%a');
    return ((int)$start->diff($end)->format('%a')) > 62 ? intdiv($day, 7) : $day;
}

function pcAnalyticsAllowedPages() {
    return ['/' => true, '/home/' => true, '/watches/' => true, '/cart/' => true,
        '/order/' => true, '/about/' => true, '/tracking/' => true, '/payment/' => true];
}

function pcAnalyticsEventMetric($type) {
    $map = [
        'page_view' => 'page_views', 'product_view' => 'product_views', 'quick_view' => 'quick_views',
        'add_to_cart' => 'cart_add_events', 'checkout_start' => 'checkout_starts',
        'coupon_applied' => 'coupon_applied', 'coupon_rejected' => 'coupon_rejected',
        'payment_method_selected' => 'payment_method_selected', 'payment_initiated' => 'payment_initiated',
        'payment_submitted' => 'payment_submitted', 'payment_verified' => 'payment_verified',
        'payment_failed' => 'payment_failed', 'search' => 'search_events'
    ];
    return $map[$type] ?? null;
}

function pcAnalyticsText($value, $maxLength = 80) {
    $text = trim((string)($value ?? ''));
    $text = preg_replace('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', '', $text);
    $text = preg_replace('/\+?\d[\d\s()-]{6,}\d/', '', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return substr(trim((string)$text), 0, $maxLength);
}

function pcAnalyticsReasonAllowed($reason) {
    return in_array($reason, ['invalid', 'minimum_not_met', 'expired', 'cancelled', 'failed', 'timeout',
        'gateway_error', 'mismatch', 'verification_pending', 'unavailable', 'other'], true);
}

function pcNormalizeAnalyticsEvent($event) {
    if (!is_array($event)) return null;
    $type = strtolower(trim((string)($event['eventType'] ?? $event['event_type'] ?? $event['type'] ?? '')));
    $page = substr(trim((string)($event['page'] ?? $event['path'] ?? '')), 0, 40);
    if (pcAnalyticsEventMetric($type) === null && !in_array($type, ['order_placed', 'search_no_results'], true)) return null;
    if (!isset(pcAnalyticsAllowedPages()[$page])) return null;
    $timestamp = substr(trim((string)($event['ts'] ?? $event['timestamp'] ?? '')), 0, 40);
    try {
        $dt = new DateTimeImmutable($timestamp ?: 'now', new DateTimeZone('UTC'));
        $timestamp = $dt->setTimezone(new DateTimeZone('UTC'))->format('c');
    } catch (Exception $e) {
        $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c');
    }
    $itemId = $type === 'page_view' ? '' : pcAnalyticsText($event['itemId'] ?? $event['item_id'] ?? $event['id'] ?? '', 100);
    $searchTerm = in_array($type, ['search', 'search_no_results'], true) ? pcAnalyticsText($event['searchTerm'] ?? $event['search_term'] ?? $event['query'] ?? '', 80) : '';
    $meta = ['page' => $page];
    foreach (['itemId', 'variantId', 'orderId', 'paymentId', 'couponCode', 'status', 'reason'] as $field) {
        $value = pcAnalyticsText($event[$field] ?? null, 80);
        if ($value !== '') $meta[$field] = $value;
    }
    if (isset($meta['reason']) && !pcAnalyticsReasonAllowed(strtolower($meta['reason']))) $meta['reason'] = 'other';
    foreach (['quantity', 'value', 'discount', 'resultCount'] as $field) {
        if (!isset($event[$field]) || !is_numeric($event[$field])) continue;
        $number = (float)$event[$field];
        if ($number < 0 || $number > 10000000) continue;
        $meta[$field] = $field === 'quantity' ? max(1, min(99, (int)$number)) : round($number, 2);
    }
    $meta['currency'] = strtoupper((string)($event['currency'] ?? 'BDT')) === 'BDT' ? 'BDT' : substr((string)($event['currency'] ?? ''), 0, 8);
    foreach (['clientEventId', 'sessionId', 'source'] as $field) {
        $value = pcAnalyticsText($event[$field] ?? null, 80);
        if ($value !== '') $meta[$field] = $value;
    }
    if (!isset($meta['source'])) {
        $embedded = strtolower((string)($event['embedded'] ?? ''));
        $meta['source'] = in_array($embedded, ['1', 'true', 'yes'], true) ? 'embedded' : 'storefront';
    }
    return [
        'event_type' => $type,
        'item_id' => $itemId,
        'search_term' => $searchTerm,
        'meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE),
        'timestamp' => $timestamp,
        'client_event_id' => $meta['clientEventId'] ?? ''
    ];
}

function pcBuildFunnel($current) {
    $stages = [
        ['page_views', 'Page views'], ['product_views', 'Product views'], ['quick_views', 'Quick views'],
        ['cart_add_events', 'Add to cart'], ['checkout_starts', 'Checkout started'],
        ['orders_placed', 'Orders placed'], ['payment_verified', 'Payments verified'],
        ['successful_orders', 'Delivered']
    ];
    $funnel = [];
    $previousCount = null;
    foreach ($stages as $stage) {
        $count = (int)($current[$stage[0]] ?? 0);
        $rate = ($previousCount === null || $previousCount === 0) ? null : round($count / $previousCount, 4);
        $funnel[] = ['key' => $stage[0], 'label' => $stage[1], 'count' => $count, 'rateFromPrevious' => $rate];
        $previousCount = $count;
    }
    return $funnel;
}

function pcBuildKpis($current) {
    $placed = (int)($current['orders_placed'] ?? 0);
    $delivered = (int)($current['successful_orders'] ?? 0);
    $revenue = (float)($current['sales_revenue'] ?? 0);
    return [
        'delivered_revenue' => round($revenue),
        'confirmed_revenue' => round((float)($current['confirmed_revenue'] ?? 0)),
        'aov' => $delivered > 0 ? round($revenue / $delivered) : 0,
        'units_delivered' => (int)($current['successful_units'] ?? 0),
        'cancel_rate' => $placed > 0 ? round((int)($current['cancelled_orders'] ?? 0) / $placed, 4) : 0,
        'delivery_rate' => $placed > 0 ? round($delivered / $placed, 4) : 0,
        'online_payment_share' => $placed > 0 ? round((int)($current['online_orders'] ?? 0) / $placed, 4) : 0
    ];
}

function pcBlankAnalyticsMetrics() {
    return ['page_views' => 0, 'product_views' => 0, 'quick_views' => 0, 'cart_add_events' => 0,
        'cart_add_units' => 0, 'checkout_starts' => 0, 'coupon_applied' => 0, 'coupon_rejected' => 0,
        'payment_method_selected' => 0, 'payment_initiated' => 0, 'payment_submitted' => 0,
        'payment_verified' => 0, 'payment_failed' => 0, 'search_events' => 0, 'orders_placed' => 0,
        'online_orders' => 0, 'confirmed_revenue' => 0, 'successful_orders' => 0, 'successful_units' => 0,
        'sales_revenue' => 0, 'cancelled_orders' => 0, 'cancelled_units' => 0];
}

function pcRecordAnalyticsEvents($file, $payload, &$acceptedEvents = null) {
    $events = jsonRead($file, []);
    $incoming = (is_array($payload) && array_keys($payload) === range(0, count($payload) - 1)) ? $payload : [$payload];
    $recorded = 0;
    $seenClientIds = [];
    foreach ($events as $existing) {
        if (is_array($existing) && !empty($existing['client_event_id'])) $seenClientIds[$existing['client_event_id']] = true;
        if (is_array($existing) && !empty($existing['meta_json'])) {
            $oldMeta = json_decode((string)$existing['meta_json'], true);
            if (is_array($oldMeta) && !empty($oldMeta['clientEventId'])) $seenClientIds[$oldMeta['clientEventId']] = true;
        }
    }
    foreach ($incoming as $event) {
        $normalized = pcNormalizeAnalyticsEvent($event);
        if ($normalized === null) continue;
        if ($normalized['client_event_id'] !== '') {
            if (isset($seenClientIds[$normalized['client_event_id']])) continue;
            $seenClientIds[$normalized['client_event_id']] = true;
        }
        $events[] = [
            'id' => bin2hex(random_bytes(8)),
            'event_type' => $normalized['event_type'],
            'item_id' => $normalized['item_id'],
            'search_term' => $normalized['search_term'],
            'page' => json_decode((string)$normalized['meta_json'], true)['page'] ?? '',
            'client_event_id' => $normalized['client_event_id'],
            'meta_json' => $normalized['meta_json'],
            'timestamp' => $normalized['timestamp']
        ];
        if (is_array($acceptedEvents)) $acceptedEvents[] = $event;
        $recorded++;
    }
    if (count($events) > 5000) $events = array_slice($events, -5000);
    jsonWrite($file, array_values($events));
    return $recorded;
}

function pcSearchTrends($file) {
    $trends = [];
    foreach (jsonRead($file, []) as $event) {
        if (($event['event_type'] ?? '') !== 'search') continue;
        $term = strtolower(trim((string)($event['search_term'] ?? '')));
        if ($term === '') continue;
        $trends[$term] = ($trends[$term] ?? 0) + 1;
    }
    arsort($trends);
    $result = [];
    foreach (array_slice($trends, 0, 8, true) as $term => $count) $result[] = ['query' => $term, 'term' => $term, 'count' => $count];
    return $result;
}

function pcBuildStoreAnalytics($dataDir, $orders, $query) {
    $events = jsonRead($dataDir . '/analytics_events.json', []);
    [$period, $anchor, $start, $end, $prevStart, $prevEnd] = pcAnalyticsPeriod(
        (string)($query['period'] ?? 'month'),
        (string)($query['date'] ?? ''),
        (string)($query['start'] ?? ''),
        (string)($query['end'] ?? ''),
        !empty($query['compare'])
    );
    $current = pcBlankAnalyticsMetrics();
    $previous = pcBlankAnalyticsMetrics();
    $labels = pcAnalyticsLabels($period, $start, $end);
    $currentTrend = [];
    $previousTrend = [];
    foreach ($labels as $label) {
        $currentTrend[] = ['label' => $label, 'page_views' => 0, 'cart_adds' => 0, 'sales' => 0, 'cancelled' => 0];
        $previousTrend[] = ['label' => $label, 'page_views' => 0, 'cart_adds' => 0, 'sales' => 0, 'cancelled' => 0];
    }
    $hourlyViews = array_fill(0, 24, 0); $hourlyCarts = array_fill(0, 24, 0);
    $weekdayViews = array_fill(0, 7, 0); $weekdayCarts = array_fill(0, 7, 0);
    $dayViews = array_fill(0, 31, 0); $dayCarts = array_fill(0, 31, 0);
    $searchCounter = [];

    foreach ($events as $event) {
        $dt = pcBdDateTime($event['timestamp'] ?? null);
        $isCurrent = pcAnalyticsInRange($dt, $start, $end);
        $isPrevious = !$isCurrent && pcAnalyticsInRange($dt, $prevStart, $prevEnd);
        if (!$isCurrent && !$isPrevious) continue;
        $type = (string)($event['event_type'] ?? '');
        $metric = pcAnalyticsEventMetric($type);
        if ($metric === null) continue;
        $meta = json_decode((string)($event['meta_json'] ?? '{}'), true);
        if (!is_array($meta)) $meta = [];
        if ($isCurrent) $current[$metric]++; else $previous[$metric]++;
        if ($type === 'add_to_cart') {
            $units = max(1, min(99, (int)($meta['quantity'] ?? 1)));
            if ($isCurrent) $current['cart_add_units'] += $units; else $previous['cart_add_units'] += $units;
        }
        if ($type === 'search' && $isCurrent) {
            $term = strtolower(trim((string)($meta['searchTerm'] ?? $meta['search_term'] ?? $event['search_term'] ?? '')));
            if ($term !== '') $searchCounter[$term] = ($searchCounter[$term] ?? 0) + 1;
        }
        if ($isCurrent) {
            $idx = pcAnalyticsBucket($period, $dt, $start, $end);
            if ($idx !== null && isset($currentTrend[$idx])) $currentTrend[$idx][$type === 'page_view' ? 'page_views' : 'cart_adds']++;
            if ($type === 'page_view') { $hourlyViews[(int)$dt->format('G')]++; $weekdayViews[(int)$dt->format('N') - 1]++; $dayViews[(int)$dt->format('j') - 1]++; }
            elseif ($type === 'add_to_cart') { $hourlyCarts[(int)$dt->format('G')]++; $weekdayCarts[(int)$dt->format('N') - 1]++; $dayCarts[(int)$dt->format('j') - 1]++; }
        } else {
            $idx = pcAnalyticsBucket($period, $dt, $prevStart, $prevEnd);
            if ($idx !== null && isset($previousTrend[$idx])) $previousTrend[$idx][$type === 'page_view' ? 'page_views' : 'cart_adds']++;
        }
    }

    $priceRanges = [
        ['label' => 'Under ৳3,000', 'units' => 0, 'revenue' => 0],
        ['label' => '৳3,000–৳4,999', 'units' => 0, 'revenue' => 0],
        ['label' => '৳5,000–৳9,999', 'units' => 0, 'revenue' => 0],
        ['label' => '৳10,000+', 'units' => 0, 'revenue' => 0]
    ];
    $previousPriceRanges = $priceRanges;

    foreach ($orders as $order) {
        $status = strtolower((string)($order['status'] ?? ''));
        $cancelled = in_array($status, ['cancelled', 'canceled', 'returned', 'refused'], true);
        $delivered = $status === 'delivered';
        $placedStamp = $order['placed_at'] ?? null;
        $placedDt = pcBdDateTime($placedStamp);
        $placedCurrent = pcAnalyticsInRange($placedDt, $start, $end);
        $placedPrevious = !$placedCurrent && pcAnalyticsInRange($placedDt, $prevStart, $prevEnd);
        if ($placedCurrent || $placedPrevious) {
            $placedMetrics = $placedCurrent ? $current : $previous;
            $placedMetrics['orders_placed']++;
            $method = strtolower((string)($order['payment_method'] ?? ''));
            if (strpos($method, 'online') !== false || strpos($method, 'bkash') !== false ||
                strpos($method, 'nagad') !== false || strpos($method, 'card') !== false ||
                strpos($method, 'gateway') !== false || strpos($method, 'zini') !== false) {
                $placedMetrics['online_orders']++;
            }
            if (in_array(strtolower((string)($order['payment_status'] ?? '')), ['paid', 'verified', 'completed'], true)) {
                $placedMetrics['payment_verified']++;
            }
            if (in_array($status, ['confirmed', 'in_transit', 'transit', 'handed_over', 'delivered'], true)) {
                $placedMetrics['confirmed_revenue'] += (float)($order['subtotal'] ?? 0);
            }
            if ($placedCurrent) $current = $placedMetrics; else $previous = $placedMetrics;
        }
        if (!$cancelled && !$delivered) continue;
        $stamp = $cancelled
            ? ($order['cancelled_at'] ?? $order['updated_at'] ?? $order['placed_at'] ?? null)
            : ($order['delivered_at'] ?? $order['placed_at'] ?? null);
        $dt = pcBdDateTime($stamp);
        $isCurrent = pcAnalyticsInRange($dt, $start, $end);
        $isPrevious = !$isCurrent && pcAnalyticsInRange($dt, $prevStart, $prevEnd);
        if (!$isCurrent && !$isPrevious) continue;
        $items = $order['items'] ?? [];
        if (!is_array($items)) $items = json_decode((string)($order['items_json'] ?? '[]'), true) ?: [];
        $units = 0;
        foreach ($items as $item) $units += max(1, (int)(is_array($item) ? ($item['quantity'] ?? 1) : 1));
        $metrics = $isCurrent ? $current : $previous;
        if ($delivered) {
            $metrics['successful_orders']++;
            $metrics['successful_units'] += $units;
            $metrics['sales_revenue'] += (float)($order['subtotal'] ?? 0);
        } else {
            $metrics['cancelled_orders']++;
            $metrics['cancelled_units'] += $units;
        }
        if ($isCurrent) $current = $metrics; else $previous = $metrics;
        $trendIndex = pcAnalyticsBucket($period, $dt, $isCurrent ? $start : $prevStart, $isCurrent ? $end : $prevEnd);
        $targetTrend = $isCurrent ? $currentTrend : $previousTrend;
        if ($trendIndex !== null && isset($targetTrend[$trendIndex])) $targetTrend[$trendIndex][$delivered ? 'sales' : 'cancelled']++;
        if (!$delivered) continue;
        $targetPrices = $isCurrent ? $priceRanges : $previousPriceRanges;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $price = (float)($item['price'] ?? 0);
            $qty = max(1, (int)($item['quantity'] ?? 1));
            $bucket = $price < 3000 ? 0 : ($price < 5000 ? 1 : ($price < 10000 ? 2 : 3));
            $targetPrices[$bucket]['units'] += $qty;
            $targetPrices[$bucket]['revenue'] += round($price * $qty);
        }
        if ($isCurrent) $priceRanges = $targetPrices; else $previousPriceRanges = $targetPrices;
    }

    $current['sales_revenue'] = round($current['sales_revenue']);
    $previous['sales_revenue'] = round($previous['sales_revenue']);
    $hourly = []; $weekdays = []; $daysOfMonth = [];
    for ($h = 0; $h < 24; $h++) $hourly[] = ['label' => sprintf('%02d:00', $h), 'page_views' => $hourlyViews[$h], 'cart_adds' => $hourlyCarts[$h]];
    for ($d = 0; $d < 7; $d++) $weekdays[] = ['label' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$d], 'page_views' => $weekdayViews[$d], 'cart_adds' => $weekdayCarts[$d]];
    for ($d = 0; $d < 31; $d++) $daysOfMonth[] = ['label' => (string)($d + 1), 'page_views' => $dayViews[$d], 'cart_adds' => $dayCarts[$d]];
    $activityKeys = ['page_views', 'product_views', 'quick_views', 'cart_add_events', 'checkout_starts', 'search_events'];
    $noActivity = true;
    foreach ([$current, $previous] as $metrics) {
        foreach ($activityKeys as $key) {
            if ((int)($metrics[$key] ?? 0) !== 0) $noActivity = false;
        }
    }
    arsort($searchCounter);
    $searchTrends = [];
    foreach (array_slice($searchCounter, 0, 8, true) as $term => $count) {
        $searchTrends[] = ['term' => $term, 'query' => $term, 'count' => $count];
    }

    return [
        'period' => $period,
        'anchor' => $anchor->format('Y-m-d'),
        'current_range' => ['start' => $start->format('Y-m-d'), 'end' => $end->modify('-1 day')->format('Y-m-d')],
        'previous_range' => !empty($query['compare']) ? ['start' => $prevStart->format('Y-m-d'), 'end' => $prevEnd->modify('-1 day')->format('Y-m-d')] : null,
        'compare' => !empty($query['compare']),
        'is_demo' => false,
        'liveUnavailable' => $noActivity,
        'current' => $current,
        'previous' => $previous,
        'kpis' => pcBuildKpis($current),
        'previous_kpis' => pcBuildKpis($previous),
        'funnel' => pcBuildFunnel($current),
        'trend' => $currentTrend,
        'previous_trend' => $previousTrend,
        'hourly' => $hourly,
        'weekdays' => $weekdays,
        'days_of_month' => $daysOfMonth,
        'price_ranges' => $priceRanges,
        'previous_price_ranges' => $previousPriceRanges,
        'search_trends' => $searchTrends
    ];
}

function poricroma_assurance_flags($value) {
    $source = is_array($value) ? $value : [];
    $flags = [];
    foreach (['genuine', 'warranty', 'cod'] as $key) {
        $flags[$key] = !array_key_exists($key, $source) || !in_array($source[$key], [false, 0, '0', 'false', 'no'], true);
    }
    return $flags;
}


// ---------------------------------------------------------------------------
// Security helpers: admin auth, safe reads, public projections, upload validation
// ---------------------------------------------------------------------------
const PC_ADMIN_PASSWORD_ITERATIONS = 600000;
const PC_ADMIN_PASSWORD_MAX_LENGTH = 256;
const PC_DEFAULT_MANAGER_PERMISSIONS = ['orders', 'catalog', 'warranty', 'analytics', 'customers', 'payments'];
const PC_ADMIN_ONLY_PERMISSIONS = ['users', 'content', 'categories', 'filters', 'coupons', 'delivery', 'email', 'backup'];
const PC_ADMIN_PERMISSION_LABELS = [
    'orders' => 'Orders Pipeline', 'catalog' => 'Watch Inventory',
    'warranty' => 'Warranty Tracker', 'analytics' => 'Store Analytics',
    'content' => 'Storefront & Content', 'categories' => 'Categories',
    'filters' => 'Filters & Brands', 'coupons' => 'Coupons & Promos',
    'delivery' => 'Delivery Rates', 'email' => 'Email & Senders',
    'backup' => 'Backup & System', 'payments' => 'Payments',
    'customers' => 'Customers', 'users' => 'User Management'
];

function pcAdminPasswordHash($password) {
    $material = hash('sha256', "poricroma-admin-password-v1\0" . (string)$password);
    $hash = password_hash($material, PASSWORD_BCRYPT, ['cost' => 12]);
    if ($hash === false) throw new RuntimeException('Could not hash the admin password.');
    return 'bcrypt_sha256$' . $hash;
}

function pcAdminPasswordLength($password) {
    return function_exists('mb_strlen') ? mb_strlen((string)$password, 'UTF-8') : strlen((string)$password);
}

function pcAdminValidUsername($value) {
    $username = strtolower(trim((string)$value));
    if (preg_match('/^[a-z0-9._-]{3,32}$/', $username)) return true;
    if (strlen($username) > 254 || !preg_match(
        '#^([a-z0-9_%+-]+(?:\.[a-z0-9_%+-]+)*)@((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)$#i',
        $username,
        $matches
    )) return false;
    return strlen($matches[1]) <= 64 && strlen($matches[2]) <= 253;
}

function pcAdminPasswordVerify($password, $encoded) {
    $encoded = (string)$encoded;
    if (strpos($encoded, 'bcrypt_sha256$') === 0) {
        $material = hash('sha256', "poricroma-admin-password-v1\0" . (string)$password);
        return password_verify($material, substr($encoded, strlen('bcrypt_sha256$')));
    }
    if (preg_match('/^\$2[aby]\$/', $encoded)) {
        return password_verify((string)$password, $encoded);
    }
    $parts = explode('$', (string)$encoded, 4);
    if (count($parts) !== 4 || $parts[0] !== 'pbkdf2_sha256' || (int)$parts[1] !== PC_ADMIN_PASSWORD_ITERATIONS) return false;
    $salt = hex2bin($parts[2]);
    if ($salt === false) return false;
    $digest = hash_pbkdf2('sha256', (string)$password, $salt, PC_ADMIN_PASSWORD_ITERATIONS, 32, true);
    return hash_equals($parts[3], base64_encode($digest));
}

function pcAdminNormalizePermissions($value) {
    if (!is_array($value)) return [];
    $permissions = [];
    foreach ($value as $permission) {
        $permission = (string)$permission;
        if (preg_match('/^[a-z][a-z0-9_-]{1,39}$/', $permission)) $permissions[$permission] = true;
    }
    $permissions = array_keys($permissions);
    sort($permissions, SORT_STRING);
    return $permissions;
}

function pcAdminUsersRead($pdo, $dataDir) {
    if ($pdo) {
        $stmt = $pdo->query('SELECT username, password_hash, role, permissions_json, active, must_change_password, session_version, created_at, updated_at, last_login, failed_login_count, locked_until, totp_secret, totp_enabled, full_name, phone, avatar_url FROM admin_users');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } else {
        $rows = jsonRead($dataDir . '/admin_users.json', []);
    }
    $users = [];
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['username'])) continue;
        $permissions = $row['permissions'] ?? json_decode((string)($row['permissions_json'] ?? '[]'), true);
        $users[strtolower((string)$row['username'])] = [
            'username' => strtolower((string)$row['username']),
            'password_hash' => (string)($row['password_hash'] ?? ''),
            'role' => (($row['role'] ?? '') === 'admin') ? 'admin' : 'manager',
            'permissions' => pcAdminNormalizePermissions($permissions),
            'active' => (int)($row['active'] ?? 1),
            'must_change_password' => (int)($row['must_change_password'] ?? 1),
            'session_version' => (int)($row['session_version'] ?? 1),
            'created_at' => (string)($row['created_at'] ?? ''),
            'updated_at' => (string)($row['updated_at'] ?? ''),
            'last_login' => (string)($row['last_login'] ?? ''),
            'failed_login_count' => (int)($row['failed_login_count'] ?? 0),
            'locked_until' => (string)($row['locked_until'] ?? ''),
            'totp_secret' => (string)($row['totp_secret'] ?? ''),
            'totp_enabled' => (int)($row['totp_enabled'] ?? 0),
            'full_name' => (string)($row['full_name'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'avatar_url' => (string)($row['avatar_url'] ?? ''),
        ];
    }
    return $users;
}

function pcAdminUsersWrite($pdo, $dataDir, $users) {
    if ($pdo) {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO admin_users (username, password_hash, role, permissions_json, active, must_change_password, session_version, created_at, updated_at, last_login, failed_login_count, locked_until, totp_secret, totp_enabled, full_name, phone, avatar_url) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(username) DO UPDATE SET '
                . 'password_hash=excluded.password_hash, role=excluded.role, permissions_json=excluded.permissions_json, '
                . 'active=excluded.active, must_change_password=excluded.must_change_password, '
                . 'session_version=excluded.session_version, updated_at=excluded.updated_at, last_login=excluded.last_login, '
                . 'failed_login_count=excluded.failed_login_count, locked_until=excluded.locked_until, '
                . 'totp_secret=excluded.totp_secret, totp_enabled=excluded.totp_enabled, '
                . 'full_name=excluded.full_name, phone=excluded.phone, avatar_url=excluded.avatar_url'
            );
            foreach ($users as $user) {
                $stmt->execute([
                    $user['username'], $user['password_hash'], $user['role'],
                    json_encode($user['permissions'] ?? []), (int)$user['active'],
                    (int)$user['must_change_password'], (int)$user['session_version'],
                    $user['created_at'], $user['updated_at'], $user['last_login'],
                    (int)($user['failed_login_count'] ?? 0), (string)($user['locked_until'] ?? ''),
                    (string)($user['totp_secret'] ?? ''), (int)($user['totp_enabled'] ?? 0),
                    (string)($user['full_name'] ?? ''), (string)($user['phone'] ?? ''),
                    (string)($user['avatar_url'] ?? '')
                ]);
            }
            return true;
        } catch (Throwable $e) { return false; }
    }
    return jsonWrite($dataDir . '/admin_users.json', array_values($users)) !== false;
}

function pcAdminUsersEnsure($pdo, $dataDir) {
    $users = pcAdminUsersRead($pdo, $dataDir);
    $now = gmdate('c');
    $disabledDefault = false;
    foreach (['admin' => 'admin', 'user' => 'user'] as $username => $password) {
        if (!empty($users[$username]['active'])
            && pcAdminPasswordVerify($password, $users[$username]['password_hash'] ?? '')) {
            $users[$username]['active'] = 0;
            $users[$username]['session_version'] = (int)($users[$username]['session_version'] ?? 1) + 1;
            $users[$username]['updated_at'] = $now;
            $disabledDefault = true;
        }
    }

    $bootstrapUsername = strtolower(trim((string)(getenv('PORICROMA_BOOTSTRAP_ADMIN_USERNAME') ?: '')));
    $bootstrapPassword = (string)(getenv('PORICROMA_BOOTSTRAP_ADMIN_PASSWORD') ?: '');
    $hasActiveAdmin = false;
    foreach ($users as $user) {
        if (($user['role'] ?? '') === 'admin' && !empty($user['active'])) {
            $hasActiveAdmin = true;
            break;
        }
    }
    $bootstrapConfigured = pcAdminValidUsername($bootstrapUsername)
        && pcAdminPasswordLength($bootstrapPassword) >= 12
        && pcAdminPasswordLength($bootstrapPassword) <= PC_ADMIN_PASSWORD_MAX_LENGTH;
    if (!$hasActiveAdmin && $bootstrapConfigured) {
        $previous = $users[$bootstrapUsername] ?? [];
        $users[$bootstrapUsername] = [
            'username' => $bootstrapUsername,
            'password_hash' => pcAdminPasswordHash($bootstrapPassword),
            'role' => 'admin', 'permissions' => [], 'active' => 1,
            'must_change_password' => 1,
            'session_version' => (int)($previous['session_version'] ?? 0) + 1,
            'created_at' => $previous['created_at'] ?? $now,
            'updated_at' => $now, 'last_login' => ''
        ];
    }

    if ($users && !pcAdminUsersWrite($pdo, $dataDir, $users)) return false;
    if ($disabledDefault && !$bootstrapConfigured) {
        error_log('Disabled seeded Poricroma admin credentials; configure PORICROMA_BOOTSTRAP_ADMIN_USERNAME and PORICROMA_BOOTSTRAP_ADMIN_PASSWORD to restore access.');
    }
    return true;
}

function pcAdminNormalizeProfileFields($payload, $current = []) {
    $fullName = array_key_exists('full_name', $payload)
        ? substr(trim((string)preg_replace('/\s+/', ' ', (string)($payload['full_name'] ?? ''))), 0, 120)
        : (string)($current['full_name'] ?? '');
    $phone = array_key_exists('phone', $payload)
        ? substr(trim((string)preg_replace('/\s+/', ' ', (string)($payload['phone'] ?? ''))), 0, 32)
        : (string)($current['phone'] ?? '');
    if ($phone !== '' && !preg_match('/^[0-9+\-\s().]{6,24}$/', $phone)) {
        return [null, 'Use a valid phone number (6–24 digits).'];
    }
    if (array_key_exists('avatar_url', $payload)) {
        $avatarUrl = trim((string)($payload['avatar_url'] ?? ''));
        if ($avatarUrl !== '') {
            if (strlen($avatarUrl) > 500) return [null, 'Profile photo URL is too long.'];
            $isLocal = (strpos($avatarUrl, '/uploads/') === 0 || strpos($avatarUrl, '/home/') === 0);
            $scheme = strtolower((string)parse_url($avatarUrl, PHP_URL_SCHEME));
            $host = (string)parse_url($avatarUrl, PHP_URL_HOST);
            if (!$isLocal && (!in_array($scheme, ['http', 'https'], true) || $host === '')) {
                return [null, 'Profile photo must be an uploaded image or valid http(s) URL.'];
            }
        }
    } else {
        $avatarUrl = (string)($current['avatar_url'] ?? '');
    }
    return [['full_name' => $fullName, 'phone' => $phone, 'avatar_url' => $avatarUrl], null];
}

function pcAdminUserPublic($user) {
    if (!$user) return null;
    return [
        'username' => $user['username'], 'role' => $user['role'],
        'permissions' => $user['role'] === 'admin' ? array_keys(PC_ADMIN_PERMISSION_LABELS) : $user['permissions'],
        'must_change_password' => (bool)$user['must_change_password'],
        'mfa_enabled' => !empty($user['totp_enabled']),
        'created_at' => $user['created_at'], 'updated_at' => $user['updated_at'],
        'last_login' => $user['last_login'],
        'full_name' => (string)($user['full_name'] ?? ''),
        'phone' => (string)($user['phone'] ?? ''),
        'avatar_url' => (string)($user['avatar_url'] ?? '')
    ];
}

function pcAdminPermissionForRequest($path, $method = 'GET') {
    $path = (string)(parse_url((string)$path, PHP_URL_PATH) ?: '');
    if (strpos($path, '/api/admin/users') === 0) return 'users';
    if (preg_match('#^/api/admin/(audit|security-events|idempotency|restore-preview)(?:/|$)#', $path)
        || in_array($path, ['/api/backup', '/api/restore', '/api/admin/rotate-key'], true)) return 'backup';
    if (strpos($path, '/api/admin/consents') === 0 || strpos($path, '/api/admin/stock-alerts') === 0
        || strpos($path, '/api/admin/outbox') === 0 || strpos($path, '/api/consents') === 0
        || strpos($path, '/api/stock-alerts') === 0 || strpos($path, '/api/reminders') === 0
        || strpos($path, '/api/admin/abandoned-checkouts') === 0
        || strpos($path, '/api/customers') === 0 || strpos($path, '/api/export/customers') === 0) return 'customers';
    if (strpos($path, '/api/warranty') === 0) return 'warranty';
    if (strpos($path, '/api/admin/checkout-funnel') === 0) return 'analytics';
    if (strpos($path, '/api/admin/courier') === 0) return 'orders';
    if (strpos($path, '/api/analytics') === 0 || in_array($path, [
        '/api/admin/search-insights', '/api/admin/order-heatmap', '/api/admin/coupons/report',
        '/api/export/sales.csv', '/api/export/analytics.csv', '/api/stats'
    ], true)) return 'analytics';
    if (strpos($path, '/api/payments') === 0 || strpos($path, '/api/payment-drafts') === 0) return 'payments';
    if (strpos($path, '/api/catalog') === 0 || $path === '/api/upload') return 'catalog';
    if (strpos($path, '/api/orders') === 0 || $path === '/api/export/orders.csv') {
        return strtoupper((string)$method) === 'DELETE' ? 'admin' : 'orders';
    }
    if (in_array($path, ['/api/site-content', '/api/categories', '/api/admin/categories', '/api/filters',
        '/api/settings', '/api/payment-settings', '/api/email-settings',
        '/api/notification-settings', '/api/courier-settings'], true)) return 'admin';
    return 'admin';
}

function pcAdminUserHasPermission($user, $permission) {
    if (!$user || empty($user['active'])) return false;
    if (($user['role'] ?? '') === 'admin') return true;
    if ($permission === 'admin' || in_array($permission, PC_ADMIN_ONLY_PERMISSIONS, true)) return false;
    return in_array($permission, $user['permissions'] ?? [], true);
}

function pcAdminActiveAdminCount($users) {
    $count = 0;
    foreach ($users as $user) {
        if (($user['role'] ?? '') === 'admin' && !empty($user['active'])) $count++;
    }
    return $count;
}

function pcRequestAdminUser($baseDir, $pdo, $dataDir) {
    if (!pcIsAdminHost()) return false;
    $sessionToken = pcAdminSessionFromCookie();
    $user = pcVerifyAdminSessionToken($sessionToken, $pdo, $dataDir);
    if (!$user) return false;
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $csrf = '';
        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                if (strtolower((string)$key) === 'x-csrf-token') { $csrf = trim((string)$value); break; }
            }
        }
        if ($csrf === '' && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) $csrf = trim((string)$_SERVER['HTTP_X_CSRF_TOKEN']);
        if (!hash_equals(pcAdminCsrfToken($sessionToken), $csrf)) {
            pcRecordSecurityEvent($dataDir, 'admin_csrf_rejected', 'missing or invalid CSRF token', $_SERVER['REQUEST_URI'] ?? '');
            $GLOBALS['pcAdminAuthError'] = 'CSRF_INVALID';
            return false;
        }
    }
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
    if (!empty($user['must_change_password']) && !in_array($path, [
        '/api/admin/session', '/api/admin/logout', '/api/admin/change-password'
    ], true)) return false;
    $GLOBALS['pcAdminActor'] = $user['username'];
    return $user;
}

function isAdminAuthorized($baseDir) {
    $user = pcRequestAdminUser($baseDir, $GLOBALS['pdo'] ?? null, $GLOBALS['dataDir'] ?? ($baseDir . '/data'));
    if (!$user) return false;
    $permission = pcAdminPermissionForRequest($_SERVER['REQUEST_URI'] ?? '', $_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!pcAdminUserHasPermission($user, $permission)) return false;
    if (($user['role'] ?? '') !== 'admin' && $permission === 'analytics'
        && !in_array(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET', 'HEAD'], true)) return false;
    return true;
}

function requireAdmin($baseDir) {
    $dataDir = $GLOBALS['dataDir'] ?? ($baseDir . '/data');
    if (!pcRateLimit($dataDir, 'admin', 300, 60)) exit;
    $GLOBALS['pcAdminAuthError'] = '';
    $user = pcRequestAdminUser($baseDir, $GLOBALS['pdo'] ?? null, $dataDir);
    if (!$user) {
        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
        if (($GLOBALS['pcAdminAuthError'] ?? '') === 'CSRF_INVALID') {
            pcSendApiError('CSRF_INVALID', 'Security token is missing or expired. Refresh the page and try again.', 403);
        } elseif (pcAdminUserFromCookie($GLOBALS['pdo'] ?? null, $dataDir) && $path !== '/api/admin/change-password') {
            pcSendApiError('PASSWORD_CHANGE_REQUIRED', 'Change your temporary password before continuing.', 403);
        } else {
            pcSendApiError('UNAUTHORIZED', 'Unauthorized: valid account session required', 401);
        }
        exit;
    }
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $permission = pcAdminPermissionForRequest($path, $method);
    if (!pcAdminUserHasPermission($user, $permission)) {
        pcSendApiError('PERMISSION_DENIED', 'Your account does not have access to this section.', 403);
        exit;
    }
    if (($user['role'] ?? '') !== 'admin' && $permission === 'analytics' && !in_array($method, ['GET', 'HEAD'], true)) {
        pcSendApiError('PERMISSION_DENIED', 'Analytics access is read-only.', 403);
        exit;
    }
    static $auditRecorded = false;
    if (!$auditRecorded && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        pcLogAdminAction($GLOBALS['pdo'] ?? null, $dataDir, 'admin.api.' . $permission . '.' . strtolower($method),
            'api', $path, ['method' => $method, 'permission' => $permission]);
        $auditRecorded = true;
    }
    return true;
}

function pcAdminUserFromCookie($pdo, $dataDir) {
    return pcVerifyAdminSessionToken(pcAdminSessionFromCookie(), $pdo, $dataDir);
}

function readLimitedBody($maxBytes) {
    $rawLength = isset($_SERVER['CONTENT_LENGTH']) ? trim((string)$_SERVER['CONTENT_LENGTH']) : '';
    if ($rawLength !== '' && !ctype_digit($rawLength)) return [null, 'INVALID_REQUEST_SIZE'];
    $len = $rawLength === '' ? 0 : (int)$rawLength;
    if ($len > $maxBytes) return [null, 'BODY_TOO_LARGE'];
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false) $raw = '';
    if (strlen($raw) > $maxBytes) return [null, 'BODY_TOO_LARGE'];
    return [$raw, null];
}

function readLimitedJsonBody($maxBytes = 26214400) {
    [$raw, $err] = readLimitedBody($maxBytes);
    if ($err) return [null, $err];
    if ($raw === '' || $raw === null) return [[], null];
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) return [null, 'INVALID_JSON'];
    return [$data, null];
}

function publicStoreSettings($settings) {
    if (!is_array($settings)) $settings = [];
    $defaults = [
        'store_name' => 'Poricroma Horology',
        'delivery_inside_dhaka' => 65,
        'delivery_outside_dhaka' => 120,
        'free_shipping_threshold' => 10000,
        'coupons' => (object)[],
        'free_delivery_coupon' => ['enabled' => false, 'code' => 'FREESHIP', 'minimum' => 0, 'message' => 'Free delivery applied!'],
        'customer_stock_alerts_enabled' => true,
        'public_order_notes_enabled' => false
    ];
    return [
        'store_name' => $settings['store_name'] ?? $defaults['store_name'],
        'delivery_inside_dhaka' => $settings['delivery_inside_dhaka'] ?? $defaults['delivery_inside_dhaka'],
        'delivery_outside_dhaka' => $settings['delivery_outside_dhaka'] ?? $defaults['delivery_outside_dhaka'],
        'free_shipping_threshold' => $settings['free_shipping_threshold'] ?? $defaults['free_shipping_threshold'],
        'coupons' => $settings['coupons'] ?? $defaults['coupons'],
        'free_delivery_coupon' => $settings['free_delivery_coupon'] ?? $defaults['free_delivery_coupon'],
        'customer_stock_alerts_enabled' => pcSettingEnabled($settings, 'customer_stock_alerts_enabled', true),
        'public_order_notes_enabled' => pcSettingEnabled($settings, 'public_order_notes_enabled', false)
    ];
}

function pcNullableInt($value) {
    if ($value === null || $value === '') return null;
    if (!is_numeric($value)) return null;
    return max(0, (int)$value);
}

function pcNullableFloat($value) {
    if ($value === null || $value === '') return null;
    if (!is_numeric($value)) return null;
    return max(0, round((float)$value, 2));
}

function pcNormalizeWatchDiscount($source, $existing = [], $manualOriginal = null) {
    $source = is_array($source) ? $source : [];
    $existing = is_array($existing) ? $existing : [];
    $specs = is_array($source['specs'] ?? null) ? $source['specs'] : [];
    $pick = function ($key, $aliases) use ($source, $specs, $existing) {
        foreach (array_merge([$key], $aliases) as $name) {
            if (array_key_exists($name, $source) && $source[$name] !== null && $source[$name] !== '') return $source[$name];
            if (array_key_exists($name, $specs) && $specs[$name] !== null && $specs[$name] !== '') return $specs[$name];
            if (array_key_exists($name, $existing) && $existing[$name] !== null && $existing[$name] !== '') return $existing[$name];
        }
        return null;
    };

    $rawType = strtolower(trim((string)($pick('discountType', ['discount_type']) ?? '')));
    if (in_array($rawType, ['percent', 'percentage', '%'], true)) {
        $type = 'percent';
    } elseif (in_array($rawType, ['amount', 'fixed', 'bdt'], true)) {
        $type = 'amount';
    } else {
        $type = 'none';
    }
    $rawValue = $pick('discountValue', ['discount_value']);
    $value = ($rawValue !== null && $rawValue !== '' && is_numeric($rawValue)) ? max(0.0, round((float)$rawValue, 2)) : 0.0;
    $priceSource = $pick('price', []);
    $price = is_numeric($priceSource) ? max(0.0, (float)$priceSource) : 0.0;
    $originalSource = $manualOriginal !== null && $manualOriginal !== '' ? $manualOriginal : $pick('original_price', ['originalPrice']);
    $original = is_numeric($originalSource) ? max(0.0, (float)$originalSource) : 0.0;

    if ($type === 'none' && $value > 0) $type = 'amount';
    if ($type === 'none' && $original > $price) {
        $type = 'amount';
        $value = round($original - $price, 2);
    }
    if ($type === 'amount' && $value <= 0) {
        $value = round(max(0.0, $original - $price), 2);
        if ($value <= 0) $type = 'none';
    }
    if ($type === 'percent') {
        $value = min(90.0, $value);
        if ($value <= 0) $type = 'none';
    }

    if ($type === 'amount') {
        $original = round($price + $value, 2);
    } elseif ($type === 'percent') {
        $original = round($price / (1 - $value / 100.0), 2);
    } else {
        $value = 0.0;
        $original = $original > $price ? $original : $price;
    }
    return [
        'discountType' => $type,
        'discount_type' => $type,
        'discountValue' => $value,
        'discount_value' => $value,
        'original_price' => $original,
        'originalPrice' => $original
    ];
}

function pcNormalizeInventory($source, $existing = []) {
    $source = is_array($source) ? $source : [];
    $existing = is_array($existing) ? $existing : [];
    $pick = function ($key, $aliases) use ($source, $existing) {
        foreach (array_merge([$key], $aliases) as $name) {
            if (array_key_exists($name, $source)) return $source[$name];
        }
        return $existing[$key] ?? null;
    };
    $restock = $pick('restockAlertEnabled', ['restock_alert_enabled']);
    $last = $pick('lastRestockedAt', ['last_restocked_at']);
    return [
        'stockQuantity' => pcNullableInt($pick('stockQuantity', ['stock_quantity'])),
        'costPrice' => pcNullableFloat($pick('costPrice', ['cost_price'])),
        'lowStockThreshold' => pcNullableInt($pick('lowStockThreshold', ['low_stock_threshold'])),
        'restockAlertEnabled' => !in_array($restock, [false, 0, '0', 'false', 'no', null, ''], true),
        'lastRestockedAt' => $last ? (string)$last : ''
    ];
}

function pcIsRecentRestock($value) {
    if (!$value) return false;
    $timestamp = strtotime(str_replace('Z', '+00:00', (string)$value));
    return $timestamp !== false && $timestamp <= time() && (time() - $timestamp) <= 14 * 86400;
}

function pcEnrichWatch($watch, $fallbackThreshold = 5) {
    $inventory = pcNormalizeInventory($watch);
    foreach ($inventory as $key => $value) $watch[$key] = $value;
    $discount = pcNormalizeWatchDiscount($watch, $watch);
    foreach ($discount as $key => $value) $watch[$key] = $value;
    $warrantyMeta = pcWatchWarrantyMetadata($watch);
    $inBox = pcNormalizeInBox($watch, $watch);
    $watch['warrantyInfo'] = $warrantyMeta;
    $watch['inBox'] = $inBox;
    $watch['inBoxItems'] = $inBox['items'];
    if (is_array($watch['specs'] ?? null)) {
        $watch['specs']['discountType'] = $discount['discountType'];
        $watch['specs']['discountValue'] = $discount['discountValue'];
        $watch['specs']['warranty'] = pcWarrantyConfigFromMetadata($warrantyMeta);
        $watch['specs']['inBox'] = $inBox;
        $watch['specs']['inBoxItems'] = $inBox['items'];
    }
    $price = (float)($watch['price'] ?? 0);
    $cost = $inventory['costPrice'];
    $watch['marginAmount'] = ($cost !== null && $price > 0) ? round($price - $cost, 2) : null;
    $watch['marginPercent'] = ($cost !== null && $price > 0) ? round(($price - $cost) / $price * 100, 2) : null;
    $watch['markupPercent'] = ($cost !== null && $cost > 0) ? round(($price - $cost) / $cost * 100, 2) : null;
    $threshold = $inventory['lowStockThreshold'] !== null ? $inventory['lowStockThreshold'] : (int)$fallbackThreshold;
    $quantity = $inventory['stockQuantity'];
    if (array_key_exists('inStock', $watch) && !$watch['inStock']) {
        $watch['stockState'] = 'out_of_stock';
    } elseif ($quantity === null) {
        $watch['stockState'] = 'untracked';
    } elseif ($quantity <= $threshold) {
        $watch['stockState'] = 'low_stock';
    } else {
        $watch['stockState'] = 'in_stock';
    }
    $watch['backInStock'] = (bool)($inventory['restockAlertEnabled'] && pcIsRecentRestock($inventory['lastRestockedAt']));
    return $watch;
}

function pcPublicWatch($watch) {
    $private = ['costPrice', 'marginAmount', 'marginPercent', 'markupPercent',
        'lowStockThreshold', 'restockAlertEnabled', 'lastRestockedAt',
        'cost_price', 'margin_amount', 'margin_percent', 'markup_percent',
        'low_stock_threshold', 'restock_alert_enabled', 'last_restocked_at'];
    foreach ($private as $key) unset($watch[$key]);
    return $watch;
}

function pcNormalizePhone($value) {
    $digits = preg_replace('/[\s\-\+\(\)\.]/', '', (string)$value);
    if (strlen($digits) >= 12 && strpos($digits, '880') === 0) {
        $digits = '0' . substr($digits, 3);
    } elseif (strlen($digits) > 10 && strpos($digits, '88') === 0) {
        $digits = substr($digits, 2);
    }
    return $digits;
}

function pcIsValidBdPhone($value) {
    return (bool)preg_match('/^01[3-9]\d{8}$/', pcNormalizePhone($value));
}

function pcCustomerSecret($dataDir) {
    static $cache = [];
    if (isset($cache[$dataDir])) return $cache[$dataDir];
    $path = $dataDir . '/.customer_key_secret';
    if (is_file($path)) {
        $secret = trim((string)@file_get_contents($path));
        if ($secret !== '') {
            $cache[$dataDir] = $secret;
            return $secret;
        }
    }
    $secret = bin2hex(random_bytes(32));
    @file_put_contents($path, $secret, LOCK_EX);
    @chmod($path, 0600);
    $cache[$dataDir] = $secret;
    return $secret;
}

function pcCustomerKey($phone, $dataDir) {
    $phone = pcNormalizePhone($phone);
    return $phone === '' ? '' : hash_hmac('sha256', $phone, pcCustomerSecret($dataDir));
}

function pcSettingEnabled($cfg, $key, $default = true) {
    if (!is_array($cfg) || !array_key_exists($key, $cfg)) return $default;
    return !in_array($cfg[$key], [false, 0, '0', 'false', 'no', null, ''], true);
}

function pcStoreSettings($pdo, $dataDir) {
    $defaults = [
        'store_name' => 'Poricroma Horology',
        'delivery_inside_dhaka' => 65,
        'delivery_outside_dhaka' => 120,
        'free_shipping_threshold' => 10000,
        'coupons' => [],
        'free_delivery_coupon' => ['enabled' => false, 'code' => 'FREESHIP', 'minimum' => 0, 'message' => 'Free delivery applied!'],
        'courier_partners' => ['Steadfast Courier', 'Pathao Courier', 'RedX Logistics'],
        'inventory_low_stock_threshold' => 5,
        'inventory_restock_alerts_enabled' => true,
        'customer_order_updates_enabled' => true,
        'customer_stock_alerts_enabled' => true,
        'public_order_notes_enabled' => false
    ];
    $settings = jsonRead($dataDir . '/store_settings.json', []);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'store_settings'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['value_json'])) {
                $decoded = json_decode($row['value_json'], true);
                if (is_array($decoded)) $settings = $decoded;
            }
        } catch (Exception $e) {}
    }
    if (pcV2Enabled('settings')) {
        $v2Settings = pcV2Setting($dataDir, 'store_settings');
        if (is_array($v2Settings)) $settings = $v2Settings;
    }
    if (!is_array($settings)) $settings = [];
    return array_merge($defaults, $settings);
}

function pcNormalizeAdAttribution($source) {
    $source = is_array($source) ? $source : [];
    $result = [];
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'fbclid', 'gclid', 'fbp', 'fbc', 'metaPixelEventId'] as $key) {
        $value = preg_replace('/[\x00-\x1f\x7f]/', '', trim((string)($source[$key] ?? '')));
        if ($value !== '') $result[$key] = substr($value, 0, 250);
    }
    foreach (['fbp' => '_fbp', 'fbc' => '_fbc'] as $key => $cookieName) {
        if (!isset($result[$key]) && !empty($_COOKIE[$cookieName])) {
            $result[$key] = substr((string)$_COOKIE[$cookieName], 0, 250);
        }
    }
    return $result;
}

function pcMetaCapiSend($eventName, $eventId, $page, $value, $itemId, $attribution, $email = '', $phone = '') {
    $pixelId = trim((string)(getenv('META_PIXEL_ID') ?: ''));
    $accessToken = trim((string)(getenv('META_CAPI_ACCESS_TOKEN') ?: ''));
    $apiVersion = trim((string)(getenv('META_CAPI_API_VERSION') ?: 'v21.0'));
    if (!ctype_digit($pixelId) || $accessToken === '' || !preg_match('/^v\d+(?:\.\d+)?$/', $apiVersion) || trim((string)$eventId) === '') return false;
    $userData = [];
    $email = strtolower(preg_replace('/\s+/', '', trim((string)$email)));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $userData['em'] = [hash('sha256', $email)];
    $phone = pcNormalizePhone($phone);
    if (preg_match('/^01[3-9]\d{8}$/', $phone)) $userData['ph'] = [hash('sha256', '+88' . $phone)];
    foreach (['fbp', 'fbc'] as $key) {
        if (!empty($attribution[$key])) $userData[$key] = substr((string)$attribution[$key], 0, 250);
    }
    $remoteIp = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remoteIp !== '') $userData['client_ip_address'] = substr($remoteIp, 0, 64);
    $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    if ($userAgent !== '') $userData['client_user_agent'] = $userAgent;
    $customData = ['currency' => 'BDT'];
    if (is_numeric($value) && (float)$value >= 0 && (float)$value <= 10000000) $customData['value'] = round((float)$value, 2);
    if (trim((string)$itemId) !== '') $customData += ['content_ids' => [substr((string)$itemId, 0, 100)], 'content_type' => 'product'];
    $base = pcSeoOrigin();
    $page = is_string($page) && strpos($page, '/') === 0 ? $page : '/';
    $body = json_encode(['data' => [[
        'event_name' => (string)$eventName,
        'event_time' => time(),
        'event_id' => substr((string)$eventId, 0, 100),
        'action_source' => 'website',
        'event_source_url' => rtrim($base, '/') . $page,
        'user_data' => $userData,
        'custom_data' => $customData
    ]]], JSON_UNESCAPED_SLASHES);
    if (!is_string($body)) return false;
    $url = 'https://graph.facebook.com/' . $apiVersion . '/' . $pixelId . '/events?access_token=' . rawurlencode($accessToken);
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2
        ]);
        $response = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false || $status < 200 || $status >= 300) {
            error_log('Meta CAPI delivery failed: ' . ($error !== '' ? $error : 'HTTP ' . $status));
            return false;
        }
        return true;
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => $body, 'timeout' => 2, 'ignore_errors' => true
    ]]);
    $response = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $match)) $status = (int)$match[1];
    }
    if ($response === false || $status < 200 || $status >= 300) {
        error_log('Meta CAPI delivery failed: HTTP ' . $status);
        return false;
    }
    return true;
}

function pcMetaPurchaseVerified($pdo, $dataDir, $event) {
    $orderId = strtoupper(trim((string)($event['orderId'] ?? '')));
    $eventId = trim((string)($event['clientEventId'] ?? ''));
    if ($orderId === '' || $eventId === '') return false;
    $order = null;
    if ($pdo) {
        $stmt = $pdo->prepare('SELECT * FROM orders WHERE UPPER(id) = ? OR UPPER(ref) = ? LIMIT 1');
        $stmt->execute([$orderId, $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) $order = pcOrderWithCodMeta($row);
    } else {
        foreach (jsonRead($dataDir . '/orders.json', []) as $candidate) {
            if (is_array($candidate) && (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId)) {
                $order = pcOrderWithCodMeta($candidate);
                break;
            }
        }
    }
    if (!is_array($order) || ($order['metaPixelEventId'] ?? '') !== $eventId) return false;
    if (in_array(strtolower((string)($order['status'] ?? '')), ['cancelled', 'canceled', 'returned', 'refused'], true)) return false;
    return is_numeric($event['value'] ?? null) && abs((float)($order['total'] ?? 0) - (float)$event['value']) <= 0.01;
}

function pcOrderStatusTitle($status) {
    $titles = [
        'processing' => 'Order Placed', 'confirmed' => 'Order Confirmed',
        'in_transit' => 'Handed over to Courier', 'transit' => 'Handed over to Courier',
        'handed_over' => 'Handed over to Courier', 'delivered' => 'Delivered',
        'cancelled' => 'Cancelled', 'canceled' => 'Cancelled',
        'returned' => 'Returned', 'refused' => 'Refused'
    ];
    return $titles[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function pcNormalizeOrderStatus($status) {
    $status = strtolower(trim((string)$status));
    return ['canceled' => 'cancelled', 'transit' => 'in_transit', 'handed_over' => 'in_transit'][$status] ?? $status;
}

function pcOrderStatusTransitionAllowed($current, $target) {
    $current = pcNormalizeOrderStatus($current);
    $target = pcNormalizeOrderStatus($target);
    $allowed = [
        'processing' => ['confirmed', 'cancelled'],
        'confirmed' => ['in_transit', 'cancelled'],
        'in_transit' => ['delivered', 'cancelled', 'returned'],
        'delivered' => ['returned'],
        'cancelled' => [],
        'returned' => []
    ];
    return $current === $target || in_array($target, $allowed[$current] ?? [], true);
}

function pcOrderDeliveryZone($order, $trusted = false) {
    $order = is_array($order) ? $order : [];
    if ($trusted) {
        $explicit = strtolower(trim((string)($order['deliveryZone'] ?? $order['delivery_zone'] ?? '')));
        if ($explicit !== '') return $explicit;
    }
    $parts = [$order['district'] ?? '', $order['division'] ?? '', $order['destination'] ?? '', $order['address'] ?? ''];
    $location = $order['location'] ?? null;
    if (is_array($location)) {
        $parts[] = $location['district'] ?? '';
        $parts[] = $location['division'] ?? '';
    }
    $text = implode(' ', array_filter($parts, function ($part) { return $part !== '' && $part !== null; }));
    return preg_match('/\bdhaka\b/i', $text) ? 'inside_dhaka' : 'outside_dhaka';
}

function pcCouponUsageCount($pdo, $dataDir, $code) {
    $code = strtoupper(trim((string)$code));
    if ($code === '') return 0;
    if ($pdo instanceof PDO) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE UPPER(COALESCE(discount_code, '')) = ?");
        $stmt->execute([$code]);
        return (int)$stmt->fetchColumn();
    }
    $used = 0;
    foreach (pcLoadAllOrders($pdo, $dataDir) as $order) {
        $orderCode = strtoupper(trim((string)($order['discount_code'] ?? $order['discountCode'] ?? $order['coupon_code'] ?? $order['couponCode'] ?? '')));
        if ($orderCode === $code) $used++;
    }
    return $used;
}

function pcCouponStatusError($pdo, $dataDir, $coupon, $code) {
    if (!is_array($coupon)) return 'This coupon code is no longer valid.';
    $expiry = trim((string)($coupon['expiresAt'] ?? $coupon['expires_at'] ?? ''));
    if ($expiry !== '') {
        try {
            $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka'));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry)) {
                $expiryDate = DateTimeImmutable::createFromFormat('!Y-m-d', $expiry, new DateTimeZone('Asia/Dhaka'));
                if (!$expiryDate || $expiryDate->format('Y-m-d') !== $expiry) return 'This coupon has an invalid expiry date.';
                if ($now->format('Y-m-d') > $expiry) return 'This coupon has expired.';
            } elseif (new DateTimeImmutable($expiry, new DateTimeZone('Asia/Dhaka')) < $now) {
                return 'This coupon has expired.';
            }
        } catch (Exception $e) {
            return 'This coupon has an invalid expiry date.';
        }
    }
    $rawLimit = $coupon['usageLimit'] ?? $coupon['usage_limit'] ?? null;
    if ($rawLimit !== null && $rawLimit !== '') {
        if (!preg_match('/^\d+$/', (string)$rawLimit)) return 'This coupon has invalid usage-limit settings.';
        $limit = (int)$rawLimit;
        if ($limit > 0 && pcCouponUsageCount($pdo, $dataDir, $code) >= $limit) {
            return 'This coupon has reached its usage limit.';
        }
    }
    return '';
}

function pcCalculateOrderTotals($pdo, $dataDir, $order, $trusted = false) {
    $cfg = pcStoreSettings($pdo, $dataDir);
    $subtotal = (float)($order['subtotal'] ?? $order['sub_total'] ?? 0);
    $discount = $trusted ? (float)($order['discount'] ?? 0) : 0.0;
    $zone = pcOrderDeliveryZone($order, $trusted);
    $threshold = (float)($cfg['free_shipping_threshold'] ?? 0);
    $inside = strpos($zone, 'inside') !== false || in_array($zone, ['dhaka', 'inside_dhaka'], true);
    $zoneRate = $inside ? ($cfg['delivery_inside_dhaka'] ?? 65) : ($cfg['delivery_outside_dhaka'] ?? 120);
    $code = pcCouponCodeFromSource($order);
    $freeCoupon = is_array($cfg['free_delivery_coupon'] ?? null) ? $cfg['free_delivery_coupon'] : [];
    $freeCode = strtoupper(trim((string)($freeCoupon['code'] ?? '')));
    $freeCandidate = pcSettingEnabled($freeCoupon, 'enabled', false) && $code !== '' && $code === $freeCode;
    $couponError = '';
    $freeValid = false;
    if ($freeCandidate) {
        $couponError = pcCouponStatusError($pdo, $dataDir, $freeCoupon, $code);
        if ($couponError === '' && $subtotal < (float)($freeCoupon['minimum'] ?? 0)) $couponError = 'This coupon starts at ' . number_format((float)($freeCoupon['minimum'] ?? 0), 0) . ' BDT.';
        $freeValid = $couponError === '';
    }
    $thresholdFree = $threshold > 0 && $subtotal >= $threshold;
    $delivery = ($thresholdFree || $freeValid) ? 0.0 : (float)$zoneRate;
    $coupons = is_array($cfg['coupons'] ?? null) ? $cfg['coupons'] : [];
    if ($freeValid) {
        $discount = 0.0;
    } elseif ($code !== '') {
        $coupon = $coupons[$code] ?? null;
        if ($couponError === '') $couponError = pcCouponStatusError($pdo, $dataDir, $coupon, $code);
        if ($couponError === '' && is_array($coupon) && $subtotal < (float)($coupon['minimum'] ?? 0)) {
            $couponError = 'This coupon starts at ' . number_format((float)($coupon['minimum'] ?? 0), 0) . ' BDT.';
        }
        if (is_array($coupon) && $subtotal >= (float)($coupon['minimum'] ?? 0) && $couponError === '') {
            $discount = (float)($coupon['amount'] ?? 0);
        } else {
            $discount = 0.0;
        }
    }
    $total = max(0.0, $subtotal + $delivery - $discount);
    return [
        'subtotal' => $subtotal,
        'deliveryFee' => $delivery,
        'discount' => $discount,
        'total' => $total,
        'deliveryZone' => $zone,
        'freeShipping' => $delivery === 0.0 && ($thresholdFree || $freeValid),
        'freeDeliveryCoupon' => (bool)$freeValid,
        'couponError' => $couponError
    ];
}

function pcLoadAllOrders($pdo, $dataDir) {
    if (pcV2Enabled('orders')) {
        $v2Orders = pcV2LoadOrders($dataDir);
        if ($v2Orders !== null) return $v2Orders;
    }
    $orders = array_map('pcOrderWithCodMeta', jsonRead($dataDir . '/orders.json', []));
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT * FROM orders ORDER BY rowid DESC")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $orders = [];
                foreach ($rows as $row) {
                    $row['items'] = json_decode($row['items_json'] ?? '[]', true) ?: [];
                    $row['timeline'] = json_decode($row['timeline_json'] ?? '[]', true) ?: [];
                    $orders[] = pcOrderWithCodMeta($row);
                }
            }
        } catch (Exception $e) {}
    }
    return is_array($orders) ? $orders : [];
}

function pcWarrantyBool($value, $default = false) {
    if ($value === null || $value === '') return $default;
    if (is_bool($value)) return $value;
    if (is_numeric($value)) return (float)$value !== 0.0;
    $text = strtolower(trim((string)$value));
    if (in_array($text, ['true', '1', 'yes', 'y', 'on', 'enabled', 'active'], true)) return true;
    if (in_array($text, ['false', '0', 'no', 'n', 'off', 'disabled', 'none'], true)) return false;
    return $default;
}

function pcWarrantyMonths($value) {
    if ($value === null || $value === '' || is_bool($value)) return 0;
    if (is_array($value)) {
        foreach (['months', 'periodMonths', 'durationMonths', 'value', 'duration', 'period'] as $key) {
            $parsed = pcWarrantyMonths($value[$key] ?? null);
            if ($parsed) return $parsed;
        }
        return 0;
    }
    $text = (string)$value;
    if (!preg_match('/(\d+(?:\.\d+)?)/', $text, $match)) return 0;
    $months = (int)round((float)$match[1]);
    if ($months <= 0) return 0;
    $lowered = strtolower($text);
    if (strpos($lowered, 'year') !== false && strpos($lowered, 'month') === false) $months *= 12;
    elseif (strpos($lowered, 'week') !== false) $months = max(1, (int)round($months / 4));
    elseif (strpos($lowered, 'day') !== false) $months = max(1, (int)round($months / 30));
    return min($months, 120);
}

function pcWatchWarrantyMetadata($watch) {
    $watch = is_array($watch) ? $watch : [];
    $specs = is_array($watch['specs'] ?? null) ? $watch['specs'] : [];
    $block = is_array($watch['warranty'] ?? null) ? $watch['warranty'] : (is_array($specs['warranty'] ?? null) ? $specs['warranty'] : []);
    $assurances = is_array($watch['assurances'] ?? null) ? $watch['assurances'] : (is_array($specs['assurances'] ?? null) ? $specs['assurances'] : []);
    $machine = is_array($block['machine'] ?? null) ? $block['machine'] : (is_array($block['mechanical'] ?? null) ? $block['mechanical'] : []);
    $color = is_array($block['color'] ?? null) ? $block['color'] : [];
    $pick = function ($names) use ($watch, $specs, $block, $machine, $color) {
        foreach ([$watch, $specs, $block, $machine, $color] as $source) {
            foreach ($names as $key) {
                if (array_key_exists($key, $source) && $source[$key] !== null && $source[$key] !== '') return $source[$key];
            }
        }
        return null;
    };

    $generalRaw = null;
    foreach ([$watch, $specs, $block] as $source) {
        $value = $source['hasWarranty'] ?? $source['warrantyEnabled'] ?? $source['warrantyAvailable'] ?? $source['warranty'] ?? null;
        if (is_array($value)) continue;
        if ($value !== null && $value !== '') { $generalRaw = $value; break; }
    }
    if ($generalRaw === null) $generalRaw = $assurances['warranty'] ?? null;

    $machineRaw = $pick(['machineWarrantyEnabled', 'machineWarranty', 'mechanicalWarranty', 'hasMachineWarranty']);
    $colorRaw = $pick(['colorWarrantyEnabled', 'colorWarranty', 'hasColorWarranty']);
    if ($machineRaw === null) $machineRaw = $machine['enabled'] ?? null;
    if ($colorRaw === null) $colorRaw = $color['enabled'] ?? null;
    $generalMonths = pcWarrantyMonths($pick(['warrantyMonths', 'warranty_months', 'warrantyPeriod', 'warranty_period']));
    if ($generalMonths <= 0) $generalMonths = pcWarrantyMonths($block['months'] ?? null);
    if ($generalMonths <= 0 && pcWarrantyBool($generalRaw, false)) $generalMonths = 12;
    $machineMonths = pcWarrantyMonths($pick(['machineWarrantyMonths', 'machine_warranty_months', 'machineWarrantyPeriod', 'machine_warranty_period', 'mechanicalWarrantyMonths']));
    $colorMonths = pcWarrantyMonths($pick(['colorWarrantyMonths', 'color_warranty_months', 'colorWarrantyPeriod', 'color_warranty_period']));
    if ($machineMonths <= 0) $machineMonths = pcWarrantyMonths($machine['months'] ?? null);
    if ($colorMonths <= 0) $colorMonths = pcWarrantyMonths($color['months'] ?? null);

    if ($generalRaw !== null) {
        $generalBool = pcWarrantyBool($generalRaw);
        $machineEnabled = pcWarrantyBool($machineRaw, $generalBool);
        $colorEnabled = pcWarrantyBool($colorRaw, $generalBool);
    } else {
        $machineEnabled = pcWarrantyBool($machineRaw, $machineMonths > 0);
        $colorEnabled = pcWarrantyBool($colorRaw, $colorMonths > 0);
    }
    if ($machineMonths <= 0 && !(is_string($generalRaw) && strtolower($generalRaw) === 'false') && $generalRaw !== false && $generalRaw !== 0 && pcWarrantyBool($generalRaw, true)) $machineMonths = $generalMonths;
    if ($colorMonths <= 0 && !(is_string($generalRaw) && strtolower($generalRaw) === 'false') && $generalRaw !== false && $generalRaw !== 0 && pcWarrantyBool($generalRaw, true)) $colorMonths = $generalMonths;
    if (!$machineEnabled) $machineMonths = 0;
    if (!$colorEnabled) $colorMonths = 0;

    $labels = [];
    if ($machineEnabled) $labels[] = 'Machine' . ($machineMonths ? ' ' . $machineMonths . 'm' : '');
    if ($colorEnabled) $labels[] = 'Color' . ($colorMonths ? ' ' . $colorMonths . 'm' : '');
    return [
        'hasWarranty' => $machineEnabled || $colorEnabled,
        'machineWarranty' => $machineEnabled,
        'colorWarranty' => $colorEnabled,
        'machineWarrantyMonths' => $machineMonths,
        'colorWarrantyMonths' => $colorMonths,
        'warrantyMonths' => max($machineMonths, $colorMonths),
        'warrantyLabel' => $labels ? implode(' · ', $labels) : 'No warranty'
    ];
}

function pcWarrantyConfigFromMetadata($meta) {
    $meta = is_array($meta) ? $meta : [];
    return [
        'machine' => [
            'enabled' => !empty($meta['machineWarranty']),
            'months' => (int)($meta['machineWarrantyMonths'] ?? 0)
        ],
        'color' => [
            'enabled' => !empty($meta['colorWarranty']),
            'months' => (int)($meta['colorWarrantyMonths'] ?? 0)
        ]
    ];
}

function pcNormalizeInBoxItems($source) {
    if ($source === null) return [];
    if (is_array($source)) $values = $source;
    elseif (is_string($source)) $values = preg_split('/[,\n]/', $source);
    else return [];
    $items = [];
    $seen = [];
    foreach ($values as $value) {
        if (is_array($value) || is_object($value)) continue;
        $item = trim((string)$value);
        if ($item === '') continue;
        $key = strtolower($item);
        if (in_array($key, $seen, true)) continue;
        $seen[] = $key;
        $items[] = pcPaySubstr($item, 0, 120);
        if (count($items) >= 30) break;
    }
    return $items;
}

function pcNormalizeInBox($source, $existing = []) {
    $source = is_array($source) ? $source : [];
    $existing = is_array($existing) ? $existing : [];
    $specs = is_array($source['specs'] ?? null) ? $source['specs'] : [];
    $existingSpecs = is_array($existing['specs'] ?? null) ? $existing['specs'] : [];
    $raw = is_array($source['inBox'] ?? null) ? $source['inBox'] : (is_array($specs['inBox'] ?? null) ? $specs['inBox'] : []);
    $existingRaw = is_array($existing['inBox'] ?? null) ? $existing['inBox'] : (is_array($existingSpecs['inBox'] ?? null) ? $existingSpecs['inBox'] : []);
    $pick = function ($pairs) {
        foreach ($pairs as $pair) {
            if (is_array($pair[0]) && array_key_exists($pair[1], $pair[0])) return $pair[0][$pair[1]];
        }
        return null;
    };
    $enabledSource = $pick([
        [$raw, 'enabled'], [$source, 'inBoxEnabled'], [$specs, 'inBoxEnabled'],
        [$source, 'hasInBoxItems'], [$specs, 'hasInBoxItems'],
        [$existingRaw, 'enabled'], [$existing, 'inBoxEnabled'], [$existingSpecs, 'inBoxEnabled']
    ]);
    $itemsSource = $pick([
        [$raw, 'items'], [$source, 'inBoxItems'], [$source, 'in_box_items'],
        [$source, 'includedItems'], [$source, 'included_items'],
        [$specs, 'inBoxItems'], [$specs, 'in_box_items'],
        [$existingRaw, 'items'], [$existing, 'inBoxItems'], [$existingSpecs, 'inBoxItems']
    ]);
    $enabled = pcWarrantyBool($enabledSource, false);
    return [
        'enabled' => $enabled,
        'items' => $enabled ? pcNormalizeInBoxItems($itemsSource) : []
    ];
}

function pcAddWarrantyMonths($startValue, $months) {
    if (!$startValue || $months <= 0) return '';
    try {
        $started = new DateTimeImmutable(str_replace('Z', '+00:00', (string)$startValue));
    } catch (Exception $e) {
        return '';
    }
    $monthIndex = ((int)$started->format('Y')) * 12 + ((int)$started->format('m')) - 1 + (int)$months;
    $year = intdiv($monthIndex, 12);
    $month = ($monthIndex % 12) + 1;
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $day = min((int)$started->format('d'), (int)$first->format('t'));
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

function pcBuildWarrantyRecords($orders, $watches) {
    $catalog = [];
    foreach ($watches as $watch) {
        if (is_array($watch) && !empty($watch['id'])) $catalog[(string)$watch['id']] = pcWatchWarrantyMetadata($watch);
    }
    $records = [];
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $soon = (new DateTimeImmutable('today'))->modify('+30 days')->format('Y-m-d');
    foreach ($orders as $order) {
        if (!is_array($order)) continue;
        $status = strtolower(trim((string)($order['status'] ?? '')));
        $cancelled = in_array($status, ['cancelled', 'canceled', 'returned', 'return'], true);
        $delivered = $status === 'delivered';
        $placed = $order['placed_at'] ?? ($order['created_at'] ?? '');
        $started = $placed;
        $claims = pcNormalizeWarrantyClaims($order['warrantyClaims'] ?? []);
        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) continue;
            $itemId = trim((string)($item['id'] ?? ($item['watchId'] ?? '')));
            $itemMeta = pcWatchWarrantyMetadata($item);
            $catalogMeta = $catalog[$itemId] ?? null;
            if ($catalogMeta && $catalogMeta['hasWarranty']) $meta = $catalogMeta;
            elseif ($itemMeta['hasWarranty'] || !$catalogMeta) $meta = $itemMeta;
            else $meta = $catalogMeta;
            $machineExpiry = !empty($meta['machineWarranty']) ? pcAddWarrantyMonths($started, (int)($meta['machineWarrantyMonths'] ?? 0)) : '';
            $colorExpiry = !empty($meta['colorWarranty']) ? pcAddWarrantyMonths($started, (int)($meta['colorWarrantyMonths'] ?? 0)) : '';
            $expiries = array_values(array_filter([$machineExpiry, $colorExpiry]));
            $expiryState = function ($value) use ($today, $soon) {
                if (!$value) return 'pending';
                if ($value < $today) return 'expired';
                if ($value <= $soon) return 'expiring';
                return 'active';
            };
            $coverageTypes = [];
            if (!empty($meta['machineWarranty'])) {
                $coverageTypes[] = [
                    'key' => 'machine', 'label' => 'Machine warranty', 'months' => (int)($meta['machineWarrantyMonths'] ?? 0),
                    'start' => $started, 'end' => $machineExpiry, 'status' => $expiryState($machineExpiry)
                ];
            }
            if (!empty($meta['colorWarranty'])) {
                $coverageTypes[] = [
                    'key' => 'color', 'label' => 'Color warranty', 'months' => (int)($meta['colorWarrantyMonths'] ?? 0),
                    'start' => $started, 'end' => $colorExpiry, 'status' => $expiryState($colorExpiry)
                ];
            }
            $states = array_column($coverageTypes, 'status');
            $claim = $claims[(string)$index] ?? [];
            $warrantyClaim = [
                'claimed' => !empty($claim['claimed']),
                'claimedAt' => (string)($claim['claimedAt'] ?? ''),
                'type' => (string)($claim['type'] ?? 'full'),
                'note' => (string)($claim['note'] ?? '')
            ];
            if ($cancelled) $coverageStatus = 'cancelled';
            elseif (!$meta['hasWarranty']) $coverageStatus = 'not_covered';
            elseif ($warrantyClaim['claimed']) $coverageStatus = 'claimed';
            elseif (!$expiries) $coverageStatus = 'pending';
            elseif (in_array('expired', $states, true)) $coverageStatus = 'expired';
            elseif (in_array('expiring', $states, true)) $coverageStatus = 'expiring';
            else $coverageStatus = 'active';
            $name = $item['name'] ?? ($item['watchName'] ?? ($itemId ?: 'Timepiece'));
            $variant = $item['variantName'] ?? ($item['variant'] ?? ($item['color'] ?? ''));
            $record = [
                'id' => ($order['id'] ?? ($order['ref'] ?? 'order')) . '-' . ($itemId ?: $index) . '-' . $index,
                'itemIndex' => $index,
                'orderId' => $order['id'] ?? '',
                'orderRef' => $order['ref'] ?? ($order['id'] ?? ''),
                'orderStatus' => $status,
                'placedAt' => $placed,
                'coverageStart' => $started,
                'deliveredAt' => $order['delivered_at'] ?? '',
                'customerName' => $order['customer'] ?? ($order['name'] ?? ''),
                'customerPhone' => (string)($order['phone'] ?? ''),
                'customerEmail' => $order['email'] ?? '',
                'address' => $order['address'] ?? '',
                'watchId' => $itemId,
                'watchName' => $name,
                'brand' => $item['brand'] ?? '',
                'watchRef' => $item['ref'] ?? '',
                'variant' => $variant,
                'quantity' => $item['quantity'] ?? 1,
                'image' => $item['image'] ?? '',
                'hasWarranty' => (bool)$meta['hasWarranty'],
                'machineWarranty' => (bool)$meta['machineWarranty'],
                'colorWarranty' => (bool)$meta['colorWarranty'],
                'machineWarrantyMonths' => (int)$meta['machineWarrantyMonths'],
                'colorWarrantyMonths' => (int)$meta['colorWarrantyMonths'],
                'warrantyLabel' => $meta['warrantyLabel'],
                'machineWarrantyEnd' => $machineExpiry,
                'colorWarrantyEnd' => $colorExpiry,
                'coverageTypes' => $coverageTypes,
                'warrantyEnd' => $expiries ? max($expiries) : '',
                'warrantyClaim' => $warrantyClaim,
                'coverageStatus' => $coverageStatus,
                'delivered' => $delivered
            ];
            $searchValues = array_map(function ($value) { return (string)($value ?? ''); }, array_intersect_key($record, array_flip([
                'orderRef', 'orderId', 'customerName', 'customerPhone', 'customerEmail',
                'watchName', 'watchRef', 'brand', 'variant', 'warrantyLabel', 'coverageStatus'
            ])));
            $searchValues[] = $warrantyClaim['claimed'] ? 'warranty claimed' : '';
            $record['searchText'] = strtolower(implode(' ', $searchValues));
            $records[] = $record;
        }
    }
    usort($records, function ($a, $b) {
        return strcmp((string)($b['coverageStart'] ?? ($b['placedAt'] ?? '')), (string)($a['coverageStart'] ?? ($a['placedAt'] ?? '')));
    });
    return $records;
}

function pcWarrantySummary($records) {
    $summary = [
        'total' => count($records), 'warranted' => 0, 'active' => 0, 'expiring' => 0,
        'expired' => 0, 'pending' => 0, 'notCovered' => 0, 'cancelled' => 0, 'claimed' => 0
    ];
    foreach ($records as $record) {
        if (!empty($record['hasWarranty'])) $summary['warranted']++;
        $claim = $record['warrantyClaim'] ?? [];
        if (is_array($claim) && !empty($claim['claimed'])) $summary['claimed']++;
        $key = $record['coverageStatus'] ?? '';
        if ($key === 'not_covered') $key = 'notCovered';
        if ($key === 'claimed') continue;
        if (array_key_exists($key, $summary)) $summary[$key]++;
    }
    return $summary;
}

function pcCleanConsentEvidence($value, $maxLength = 500) {
    $text = strip_tags((string)($value ?? ''));
    $text = str_replace(["\r", "\0"], '', $text);
    $text = preg_replace('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    $text = preg_replace('/[ \t]+/', ' ', $text);
    return substr(trim($text), 0, $maxLength);
}

function pcNormalizeConsentMethod($source) {
    $method = strtolower(trim((string)($source ?? '')));
    return in_array($method, ['checkout', 'stock_alert', 'checkout_consent', 'admin'], true) ? $method : 'checkout';
}

function pcConsentBooleanFrom($value, &$valid = null) {
    $valid = true;
    if (is_bool($value)) return $value;
    if ($value === 1 || $value === '1' || $value === 'true' || $value === 'TRUE' || $value === 'yes' || $value === 'on') return true;
    if ($value === 0 || $value === '0' || $value === 'false' || $value === 'FALSE' || $value === 'no' || $value === 'off' || $value === '') return false;
    $valid = false;
    return false;
}

function pcConsentDecisionFrom($payload, $allowConsentAlias = false) {
    $source = is_array($payload) ? $payload : [];
    if (array_key_exists('consented', $source)) {
        $raw = $source['consented'];
    } elseif ($allowConsentAlias && array_key_exists('consent', $source)) {
        $raw = $source['consent'];
    } else {
        return [null, 'CONSENT_REQUIRED'];
    }
    $valid = true;
    $consented = pcConsentBooleanFrom($raw, $valid);
    if (!$valid) return [null, 'CONSENT_REQUIRED'];
    return [$consented, ''];
}

function pcValidateConsentEvidence($payload, $allowConsentAlias = false) {
    [$consented, $error] = pcConsentDecisionFrom($payload, $allowConsentAlias);
    if ($error !== '') return [null, $error];
    $source = is_array($payload) ? $payload : [];
    $evidence = [
        'consented' => $consented,
        'consent_text' => pcCleanConsentEvidence($source['consent_text'] ?? ($source['consentText'] ?? ''), 500),
        'consent_version' => pcCleanConsentEvidence($source['consent_version'] ?? ($source['consentVersion'] ?? ''), 40),
        'captured_at' => gmdate('c'),
        'method' => pcNormalizeConsentMethod($source['source'] ?? ($source['method'] ?? 'checkout'))
    ];
    if ($consented) {
        if ($evidence['consent_text'] === '') return [null, 'CONSENT_TEXT_REQUIRED'];
        if ($evidence['consent_version'] === '') return [null, 'CONSENT_VERSION_REQUIRED'];
    }
    return [$evidence, ''];
}

function pcNormalizeConsent($record) {
    if (!is_array($record)) $record = [];
    $record['consented'] = !empty($record['consented']);
    $channel = strtolower(trim((string)($record['channel'] ?? 'whatsapp')));
    $record['channel'] = in_array($channel, ['whatsapp', 'email', 'sms'], true) ? $channel : 'whatsapp';
    $record['purpose'] = $record['purpose'] ?? 'order_updates';
    $record['consent_text'] = (string)($record['consent_text'] ?? ($record['consentText'] ?? ''));
    $record['consent_version'] = (string)($record['consent_version'] ?? ($record['consentVersion'] ?? ''));
    $record['captured_at'] = (string)($record['captured_at'] ?? ($record['capturedAt'] ?? ''));
    $record['method'] = (string)($record['method'] ?? $record['source'] ?? 'checkout');
    $record['created_at'] = $record['created_at'] ?? gmdate('c');
    $record['updated_at'] = $record['updated_at'] ?? '';
    $record['withdrawn_at'] = $record['withdrawn_at'] ?? '';
    return $record;
}

function pcNormalizeAlert($record) {
    if (!is_array($record)) $record = [];
    $record['variant_id'] = (string)($record['variant_id'] ?? '');
    $record['channel'] = $record['channel'] ?? 'whatsapp';
    $record['status'] = $record['status'] ?? 'active';
    $record['fulfilled_at'] = $record['fulfilled_at'] ?? '';
    $metadata = $record['metadata'] ?? (json_decode($record['metadata_json'] ?? '{}', true) ?: []);
    $record['metadata'] = is_array($metadata) ? $metadata : [];
    return $record;
}

function pcNormalizeReminder($record) {
    if (!is_array($record)) $record = [];
    $channel = strtolower(trim((string)($record['channel'] ?? 'whatsapp')));
    $record['channel'] = in_array($channel, ['whatsapp', 'email', 'sms'], true) ? $channel : 'whatsapp';
    $record['status'] = $record['status'] ?? 'queued';
    $record['created_at'] = $record['created_at'] ?? gmdate('c');
    $record['sent_at'] = $record['sent_at'] ?? '';
    $record['error'] = $record['error'] ?? '';
    $record['attempts'] = max(0, (int)($record['attempts'] ?? 0));
    $record['last_attempt_at'] = (string)($record['last_attempt_at'] ?? '');
    $record['delivered_at'] = (string)($record['delivered_at'] ?? '');
    $record['delivery_status'] = (string)($record['delivery_status'] ?? '');
    $record['provider_message_id'] = (string)($record['provider_message_id'] ?? '');
    $record['provider'] = (string)($record['provider'] ?? '');
    $record['lang'] = (string)($record['lang'] ?? '');
    $context = $record['context'] ?? (json_decode($record['context_json'] ?? '{}', true) ?: []);
    $record['context'] = is_array($context) ? $context : [];
    return $record;
}

function pcLoadConsents($pdo, $dataDir) {
    $records = array_map('pcNormalizeConsent', jsonRead($dataDir . '/consent_records.json', []));
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT * FROM consent_records ORDER BY rowid DESC")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) $records = array_map('pcNormalizeConsent', $rows);
        } catch (Exception $e) {}
    }
    return $records;
}

function pcLoadAlerts($pdo, $dataDir) {
    $records = array_map('pcNormalizeAlert', jsonRead($dataDir . '/stock_alerts.json', []));
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT * FROM stock_alerts ORDER BY rowid DESC")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) $records = array_map('pcNormalizeAlert', $rows);
        } catch (Exception $e) {}
    }
    return $records;
}

function pcLoadReminders($pdo, $dataDir) {
    $records = array_map('pcNormalizeReminder', jsonRead($dataDir . '/notification_outbox.json', []));
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT * FROM notification_outbox ORDER BY rowid DESC")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) $records = array_map('pcNormalizeReminder', $rows);
        } catch (Exception $e) {}
    }
    return $records;
}

function pcSaveConsents($pdo, $dataDir, $records) {
    $records = array_values($records);
    jsonWrite($dataDir . '/consent_records.json', $records);
    if (!$pdo) return;
    try {
        $pdo->exec('DELETE FROM consent_records');
        $stmt = $pdo->prepare("INSERT INTO consent_records (id, customer_key, channel, purpose, consented, source, consent_text, consent_version, captured_at, method, created_at, updated_at, withdrawn_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($records as $record) {
            $stmt->execute([
                $record['id'] ?? '', $record['customer_key'] ?? '', $record['channel'] ?? 'whatsapp',
                $record['purpose'] ?? 'order_updates', !empty($record['consented']) ? 1 : 0,
                $record['source'] ?? '', $record['consent_text'] ?? '', $record['consent_version'] ?? '',
                $record['captured_at'] ?? '', $record['method'] ?? ($record['source'] ?? ''),
                $record['created_at'] ?? gmdate('c'),
                $record['updated_at'] ?? '', $record['withdrawn_at'] ?? ''
            ]);
        }
    } catch (Exception $e) {}
}

function pcSaveAlerts($pdo, $dataDir, $records) {
    $records = array_values($records);
    jsonWrite($dataDir . '/stock_alerts.json', $records);
    if (!$pdo) return;
    try {
        $pdo->exec('DELETE FROM stock_alerts');
        $stmt = $pdo->prepare("INSERT INTO stock_alerts (id, customer_key, watch_id, variant_id, channel, status, created_at, fulfilled_at, metadata_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($records as $record) {
            $stmt->execute([
                $record['id'] ?? '', $record['customer_key'] ?? '', $record['watch_id'] ?? '',
                $record['variant_id'] ?? '', $record['channel'] ?? 'whatsapp', $record['status'] ?? 'active',
                $record['created_at'] ?? gmdate('c'), $record['fulfilled_at'] ?? '',
                json_encode(is_array($record['metadata'] ?? null) ? $record['metadata'] : [])
            ]);
        }
    } catch (Exception $e) {}
}

function pcSaveReminders($pdo, $dataDir, $records) {
    $records = array_values($records);
    jsonWrite($dataDir . '/notification_outbox.json', $records);
    if (!$pdo) return;
    try {
        $pdo->exec('DELETE FROM notification_outbox');
        $stmt = $pdo->prepare("INSERT INTO notification_outbox (id, customer_key, channel, template, context_json, dedupe_key, status, created_at, sent_at, error, attempts, last_attempt_at, delivered_at, delivery_status, provider_message_id, provider, lang) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($records as $record) {
            $stmt->execute([
                $record['id'] ?? '', $record['customer_key'] ?? '', $record['channel'] ?? 'whatsapp',
                $record['template'] ?? 'order_status',
                json_encode(is_array($record['context'] ?? null) ? $record['context'] : []),
                $record['dedupe_key'] ?? ($record['id'] ?? ''), $record['status'] ?? 'queued',
                $record['created_at'] ?? gmdate('c'), $record['sent_at'] ?? '', $record['error'] ?? '',
                max(0, (int)($record['attempts'] ?? 0)), (string)($record['last_attempt_at'] ?? ''),
                (string)($record['delivered_at'] ?? ''), (string)($record['delivery_status'] ?? ''),
                (string)($record['provider_message_id'] ?? ''), (string)($record['provider'] ?? ''),
                (string)($record['lang'] ?? '')
            ]);
        }
    } catch (Exception $e) {}
}

function pcConsentChannel($consents, $key, $purpose) {
    $matched = [];
    foreach ($consents as $record) {
        if (($record['customer_key'] ?? '') !== $key || ($record['purpose'] ?? '') !== $purpose) continue;
        $matched[] = $record;
    }
    foreach (['email', 'whatsapp', 'sms'] as $channel) {
        foreach ($matched as $record) {
            if (($record['channel'] ?? 'whatsapp') === $channel && !empty($record['consented'])) return $channel;
        }
    }
    return '';
}

function pcHasConsent($consents, $key, $purpose) {
    return pcConsentChannel($consents, $key, $purpose) !== '';
}

function pcConsentActiveForChannel($consents, $key, $purpose, $channel) {
    foreach ($consents as $record) {
        if (($record['customer_key'] ?? '') !== $key) continue;
        if (($record['purpose'] ?? '') !== $purpose) continue;
        if (($record['channel'] ?? 'whatsapp') !== $channel) continue;
        if (!empty($record['consented'])) return true;
    }
    return false;
}

function pcConsentFlags($consents, $key) {
    $flags = ['order_updates' => false, 'stock_alerts' => false];
    foreach ($consents as $record) {
        if (($record['customer_key'] ?? '') !== $key) continue;
        $purpose = $record['purpose'] ?? '';
        if (isset($flags[$purpose])) $flags[$purpose] = !empty($record['consented']);
    }
    return $flags;
}

function pcQueueNotification(&$reminders, $key, $template, $context, $dedupe, $dataDir, $pdo, $channel = 'whatsapp') {
    if ($key === '' || $dedupe === '') return false;
    if (!in_array($channel, ['whatsapp', 'email', 'sms'], true)) $channel = 'whatsapp';
    foreach ($reminders as $record) {
        if (($record['dedupe_key'] ?? '') === $dedupe) return false;
    }
    $reminders[] = pcNormalizeReminder([
        'id' => 'NTF-' . strtoupper(bin2hex(random_bytes(8))),
        'customer_key' => $key,
        'channel' => $channel,
        'template' => $template,
        'context' => pcSanitizeNotificationContext($context),
        'dedupe_key' => $dedupe,
        'status' => 'queued',
        'created_at' => gmdate('c')
    ]);
    pcSaveReminders($pdo, $dataDir, $reminders);
    return true;
}

function pcQueueOrderUpdate(&$consents, &$reminders, $order, $template, $status, $suffix, $dataDir, $pdo) {
    $settings = pcStoreSettings($pdo, $dataDir);
    if (!pcSettingEnabled($settings, 'customer_order_updates_enabled', true)) return false;
    $phone = pcNormalizePhone($order['phone'] ?? ($order['customer_phone'] ?? ''));
    if (!pcIsValidBdPhone($phone)) return false;
    $key = pcCustomerKey($phone, $dataDir);
    $channel = pcConsentChannel($consents, $key, 'order_updates');
    if ($channel === '') return false;
    $orderId = (string)($order['id'] ?? ($order['ref'] ?? ''));
    $currentStatus = strtolower(trim((string)($status ?: ($order['status'] ?? 'processing'))));
    $context = ['orderId' => $orderId, 'ref' => $order['ref'] ?? $orderId, 'status' => $currentStatus];
    return pcQueueNotification($reminders, $key, $template, $context, "order:$orderId:$template:$currentStatus:$suffix", $dataDir, $pdo, $channel);
}

function pcQueueBackInStockAlerts(&$alerts, &$reminders, $watch, $dataDir, $pdo) {
    $settings = pcStoreSettings($pdo, $dataDir);
    if (!pcSettingEnabled($settings, 'customer_stock_alerts_enabled', true)) return 0;
    if (empty($watch['inStock'])) return 0;
    $watchId = (string)($watch['id'] ?? '');
    if ($watchId === '') return 0;
    $queued = 0;
    $restockedAt = $watch['lastRestockedAt'] ?? gmdate('c');
    $variants = is_array($watch['variants'] ?? null) ? $watch['variants'] : [];
    foreach ($alerts as &$alert) {
        if (($alert['watch_id'] ?? '') !== $watchId || ($alert['status'] ?? 'active') !== 'active') continue;
        $variantId = (string)($alert['variant_id'] ?? '');
        if ($variantId !== '') {
            $variantMatch = false;
            foreach ($variants as $variant) {
                if (!is_array($variant)) continue;
                $candidate = (string)($variant['id'] ?? ($variant['sku'] ?? ($variant['ref'] ?? '')));
                if ($candidate === $variantId && ($variant['inStock'] ?? true)) {
                    $variantMatch = true;
                    break;
                }
            }
            if (!$variantMatch) continue;
        }
        $key = (string)($alert['customer_key'] ?? '');
        $context = ['watchId' => $watchId, 'watchName' => $watch['name'] ?? '', 'variantId' => $variantId];
        if (pcQueueNotification($reminders, $key, 'back_in_stock', $context, "stock:$watchId:$variantId:$restockedAt:$key", $dataDir, $pdo)) $queued++;
        $alert['status'] = 'fulfilled';
        $alert['fulfilled_at'] = $restockedAt;
    }
    unset($alert);
    if ($queued) pcSaveAlerts($pdo, $dataDir, $alerts);
    return $queued;
}

function pcQueueAlertFulfillment($alert, $dataDir, $pdo) {
    $settings = pcStoreSettings($pdo, $dataDir);
    if (!pcSettingEnabled($settings, 'customer_stock_alerts_enabled', true)) return false;
    $key = (string)($alert['customer_key'] ?? '');
    if ($key === '') return false;
    $consents = pcLoadConsents($pdo, $dataDir);
    $channel = pcConsentChannel($consents, $key, 'stock_alerts');
    if ($channel === '') return false;
    $watchId = (string)($alert['watch_id'] ?? '');
    $selected = null;
    foreach (pcLoadCatalogWatches($pdo, $dataDir) as $watch) {
        if (($watch['id'] ?? '') === $watchId) { $selected = $watch; break; }
    }
    if (!$selected || empty($selected['inStock'])) return false;
    $variantId = (string)($alert['variant_id'] ?? '');
    $context = ['watchId' => $watchId, 'watchName' => $selected['name'] ?? '', 'variantId' => $variantId];
    $reminders = pcLoadReminders($pdo, $dataDir);
    $dedupe = "stock:alert:" . ($alert['id'] ?? '') . ":$watchId:$variantId";
    return pcQueueNotification($reminders, $key, 'back_in_stock', $context, $dedupe, $dataDir, $pdo, $channel);
}

function pcAdminOperationalRows($pdo, $dataDir) {
    $orders = pcLoadAllOrders($pdo, $dataDir);
    return [
        'derived' => pcDeriveCustomers($orders, $dataDir),
        'consents' => pcLoadConsents($pdo, $dataDir),
        'alerts' => pcLoadAlerts($pdo, $dataDir),
        'reminders' => pcLoadReminders($pdo, $dataDir)
    ];
}

function pcAdminConsentView($record, $derived, $consents) {
    $record['customer'] = pcAdminCustomerView($record['customer_key'] ?? '', $derived, $consents);
    return $record;
}

function pcAdminStockAlertView($record, $derived, $consents, $pdo = null, $dataDir = '') {
    $record['customer'] = pcAdminCustomerView($record['customer_key'] ?? '', $derived, $consents);
    $record['watchName'] = $record['watch_id'] ?? '';
    foreach (pcLoadCatalogWatches($pdo, $dataDir) as $watch) {
        if (($watch['id'] ?? '') !== ($record['watch_id'] ?? '')) continue;
        $record['watchName'] = $watch['name'] ?? ($watch['ref'] ?? $record['watch_id']);
        break;
    }
    return $record;
}

function pcAdminOutboxView($record, $derived, $consents) {
    $record['customer'] = pcAdminCustomerView($record['customer_key'] ?? '', $derived, $consents);
    return $record;
}

function pcDeriveCustomers($orders, $dataDir) {
    $groups = [];
    foreach ($orders as $order) {
        if (!is_array($order)) continue;
        $phone = pcNormalizePhone($order['phone'] ?? ($order['customer_phone'] ?? ''));
        if (!pcIsValidBdPhone($phone)) continue;
        $key = pcCustomerKey($phone, $dataDir);
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'customerKey' => $key, 'name' => '', 'phone' => $phone, 'email' => '',
                'order_count' => 0, 'delivered_orders' => 0, 'confirmed_orders' => 0, 'cancelled_orders' => 0,
                'delivered_revenue' => 0.0, 'confirmed_revenue' => 0.0,
                'first_order_at' => '', 'last_order_at' => '', 'orders' => []
            ];
        }
        $group = &$groups[$key];
        $status = strtolower(trim((string)($order['status'] ?? 'processing')));
        $placedAt = (string)($order['placed_at'] ?? ($order['created_at'] ?? ''));
        $subtotal = (float)($order['subtotal'] ?? 0);
        $group['order_count']++;
        if (!empty($order['customer'])) $group['name'] = (string)$order['customer'];
        if (!empty($order['email'])) $group['email'] = (string)$order['email'];
        if ($placedAt !== '') {
            if ($group['first_order_at'] === '' || $placedAt < $group['first_order_at']) $group['first_order_at'] = $placedAt;
            if ($placedAt > $group['last_order_at']) $group['last_order_at'] = $placedAt;
        }
        if ($status === 'delivered') {
            $group['delivered_orders']++;
            $group['delivered_revenue'] += $subtotal;
        } elseif (in_array($status, ['confirmed', 'in_transit', 'transit', 'handed_over'], true)) {
            $group['confirmed_orders']++;
            $group['confirmed_revenue'] += $subtotal;
        } elseif (in_array($status, ['cancelled', 'canceled', 'returned', 'refused'], true)) {
            $group['cancelled_orders']++;
        }
        $group['orders'][] = [
            'id' => $order['id'] ?? ($order['ref'] ?? ''),
            'ref' => $order['ref'] ?? ($order['id'] ?? ''),
            'status' => $status,
            'step' => $order['step'] ?? 0,
            'placed_at' => $placedAt,
            'subtotal' => round($subtotal, 2),
            'total' => round((float)($order['total'] ?? 0), 2),
            'payment_method' => $order['payment_method'] ?? '',
            'delivery_zone' => $order['delivery_zone'] ?? ''
        ];
        unset($group);
    }
    foreach ($groups as &$group) {
        $group['delivered_revenue'] = round($group['delivered_revenue'], 2);
        $group['confirmed_revenue'] = round($group['confirmed_revenue'], 2);
        $group['is_repeat'] = $group['delivered_orders'] >= 2;
        usort($group['orders'], function ($a, $b) {
            return strcmp($b['placed_at'] ?? '', $a['placed_at'] ?? '');
        });
    }
    unset($group);
    return $groups;
}

function pcCustomerMetrics($customers) {
    $rows = array_values($customers);
    $total = count($rows);
    $repeat = 0;
    foreach ($rows as $row) if (!empty($row['is_repeat'])) $repeat++;
    $sum = function ($key) use ($rows) {
        $total = 0;
        foreach ($rows as $row) $total += (float)($row[$key] ?? 0);
        return round($total, 2);
    };
    return [
        'total_customers' => $total,
        'repeat_customers' => $repeat,
        'repeat_rate' => $total ? round($repeat / $total, 4) : 0,
        'total_orders' => $sum('order_count'),
        'delivered_orders' => $sum('delivered_orders'),
        'confirmed_orders' => $sum('confirmed_orders'),
        'cancelled_orders' => $sum('cancelled_orders'),
        'delivered_revenue' => $sum('delivered_revenue'),
        'confirmed_revenue' => $sum('confirmed_revenue')
    ];
}

function pcAdminCustomerView($key, $derived, $consents, $withFlags = false) {
    $customer = $derived[$key] ?? [
        'customerKey' => $key, 'name' => '', 'phone' => '', 'email' => '',
        'order_count' => 0, 'delivered_orders' => 0, 'confirmed_orders' => 0, 'cancelled_orders' => 0,
        'delivered_revenue' => 0, 'confirmed_revenue' => 0,
        'first_order_at' => '', 'last_order_at' => '', 'is_repeat' => false
    ];
    if ($withFlags) $customer['consents'] = pcConsentFlags($consents, $key);
    return $customer;
}

function pcSeedWatchesTableIfNeeded($pdo, $dataDir, $seedWatches = null) {
    if (!$pdo) return;
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM watches")->fetchColumn();
        if ($count > 0) return;
        $initStmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'watches_initialized'");
        $initStmt->execute();
        if ($initStmt->fetchColumn()) return;
        $list = is_array($seedWatches) ? $seedWatches : jsonRead($dataDir . '/watches.json', []);
        if (!is_array($list) || empty($list)) return;
        $ownsTx = pcBeginImmediate($pdo);
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO watches (id, brand, name, ref, series, price, original_price, image, badge, badge_type, short_spec, in_stock, categories_json, specs_json, gallery_json, variants_json, colors_json, stock_quantity, cost_price, low_stock_threshold, restock_alert_enabled, last_restocked_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)");
        foreach ($list as $w) {
            if (!is_array($w) || empty($w['id'])) continue;
            $inv = pcNormalizeInventory($w);
            $cats = $w['category'] ?? ($w['categories'] ?? []);
            if (is_string($cats)) $cats = [$cats];
            elseif (!is_array($cats)) $cats = [];
            $stmt->execute([
                (string)$w['id'],
                (string)($w['brand'] ?? 'casio'),
                (string)($w['name'] ?? 'Timepiece'),
                (string)($w['ref'] ?? $w['id']),
                (string)($w['series'] ?? 'PORICROMA LUXURY'),
                (float)($w['price'] ?? 0),
                (float)($w['original_price'] ?? ($w['originalPrice'] ?? ($w['price'] ?? 0))),
                (string)($w['image'] ?? ''),
                (string)($w['badge'] ?? ''),
                (string)($w['badgeType'] ?? ($w['badge_type'] ?? 'bestseller')),
                (string)($w['shortSpec'] ?? ($w['short_spec'] ?? '')),
                array_key_exists('inStock', $w) ? (!empty($w['inStock']) ? 1 : 0) : (!empty($w['in_stock']) || !array_key_exists('in_stock', $w) ? 1 : 0),
                json_encode(array_values($cats)),
                json_encode(is_array($w['specs'] ?? null) ? $w['specs'] : []),
                json_encode(is_array($w['gallery'] ?? null) ? $w['gallery'] : []),
                json_encode(is_array($w['variants'] ?? null) ? $w['variants'] : []),
                json_encode(is_array($w['colors'] ?? null) ? $w['colors'] : []),
                $inv['stockQuantity'],
                $inv['costPrice'],
                $inv['lowStockThreshold'],
                !empty($inv['restockAlertEnabled']) ? 1 : 0,
                (string)($inv['lastRestockedAt'] ?? '')
            ]);
        }
        $mark = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('watches_initialized', '\"true\"', CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
        $mark->execute();
        if ($ownsTx && pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
    } catch (Exception $e) {
        if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
    }
}

// =========================================================================
// Phase 6: schema-v2 repository layer (shadow reads behind PC_V2_* flags).
// v1 storage stays authoritative until a domain flag is flipped; shadow
// writers below rebuild a domain in poricroma.db from the v1 arrays after
// each v1 write, so reads can switch per-domain with instant rollback
// (unset flag). See docs/SCHEMA-V2.md.
// =========================================================================
function pcV2Enabled($domain) {
    $on = function ($v) { return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true); };
    if ($on(getenv('PC_V2_ALL') ?: '')) return true;
    return $on(getenv('PC_V2_' . strtoupper($domain)) ?: '');
}
function pcV2Db($dataDir) {
    static $cache = [];
    $key = (string)$dataDir;
    if (array_key_exists($key, $cache)) return $cache[$key];
    $db = null;
    $file = rtrim($key, '/') . '/poricroma.db';
    if (is_file($file) && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        try {
            $db = new PDO('sqlite:' . $file);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('PRAGMA foreign_keys = ON');
            $db->exec('PRAGMA busy_timeout = 5000');
        } catch (Throwable $e) { $db = null; }
    }
    $cache[$key] = $db;
    return $db;
}
function pcV2Ts($value, $fallbackNow = true) {
    $text = trim((string)($value ?? ''));
    if ($text === '') return $fallbackNow ? gmdate('c') : null;
    if (is_numeric($text)) return gmdate('c', (int)$text);
    $ts = strtotime(str_replace('Z', '+00:00', $text));
    return $ts === false ? ($fallbackNow ? gmdate('c') : null) : gmdate('c', $ts);
}
function pcV2Money($v) { return round((float)($v ?? 0), 2); }
function pcV2Setting($dataDir, $keyName) {
    $db = pcV2Db($dataDir);
    if (!$db) return null;
    try {
        $stmt = $db->prepare('SELECT value_json FROM settings WHERE key = ?');
        $stmt->execute([$keyName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $decoded = json_decode((string)$row['value_json'], true);
        return is_array($decoded) ? $decoded : null;
    } catch (Throwable $e) { return null; }
}
function pcV2SyncSetting($dataDir, $keyName, $value) {
    $db = pcV2Db($dataDir);
    if (!$db || !is_array($value)) return false;
    try {
        $stmt = $db->prepare('INSERT INTO settings (key,value_json,updated_at) VALUES (?,?,?) ON CONFLICT(key) DO UPDATE SET value_json=excluded.value_json, updated_at=excluded.updated_at');
        $stmt->execute([$keyName, json_encode($value, JSON_UNESCAPED_UNICODE), gmdate('c')]);
        return true;
    } catch (Throwable $e) { return false; }
}
function pcV2MediaRef($url) {
    $text = trim((string)$url);
    if ($text === '') return [null, null];
    if (strpos($text, '/watches/images/') === 0) {
        $key = 'products/seed/' . substr($text, strlen('/watches/images/'));
        return [pcMediaKeyIsSafe($key) || preg_match('#\.svg$#i', $key) ? $key : null, pcMediaKeyIsSafe($key) || preg_match('#\.svg$#i', $key) ? null : $text];
    }
    if (strpos($text, '/uploads/') === 0) {
        $key = substr($text, strlen('/uploads/'));
        return pcMediaKeyIsSafe($key) ? [$key, null] : [null, $text];
    }
    if (preg_match('#^(products|branding|avatars)/[A-Za-z0-9._/-]+$#', $text) && pcMediaKeyIsSafe($text)) return [$text, null];
    return [null, $text];
}
function pcV2BindAll($stmt, $values) {
    foreach ($values as $i => $v) {
        $type = PDO::PARAM_STR;
        if ($v === null) { $type = PDO::PARAM_NULL; }
        elseif (is_bool($v)) { $type = PDO::PARAM_INT; $v = $v ? 1 : 0; }
        elseif (is_int($v)) { $type = PDO::PARAM_INT; }
        elseif (is_float($v)) { $stmt->bindValue($i + 1, $v, PDO::PARAM_STR); continue; }
        $stmt->bindValue($i + 1, $v, $type);
    }
    $stmt->execute();
}
function pcV2EnsureCategory($db, $slugInput, $nameFallback = '', $matchType = 'category', $isBrand = false) {
    $slug = pcCategorySlug($slugInput);
    if ($slug === '') return null;
    $name = trim((string)$nameFallback) !== '' ? trim((string)$nameFallback) : ucwords(str_replace('-', ' ', $slug));
    $stmt = $db->prepare('INSERT OR IGNORE INTO categories (id,slug,name,description,image_key,enabled,sort_order,match_type,match_value,is_brand,created_at,updated_at) VALUES (?,?,?,?,?,1,9999,?,?,?,?,?)');
    $now = gmdate('c');
    pcV2BindAll($stmt, [$slug, $slug, $name, '', null, $matchType, $slug, $isBrand ? 1 : 0, $now, $now]);
    return $slug;
}
function pcV2RebuildCatalog($dataDir, $watches) {
    $db = pcV2Db($dataDir);
    if (!$db || !is_array($watches)) return false;
    try {
        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        $db->exec('DELETE FROM product_images');
        $db->exec('DELETE FROM product_variants');
        $db->exec('DELETE FROM product_categories');
        $db->exec('DELETE FROM products');
        $insP = $db->prepare('INSERT INTO products (id,slug,brand,name,ref,series,price,original_price,cost_price,badge,badge_type,short_spec,in_stock,stock_quantity,low_stock_threshold,restock_alert_enabled,last_restocked_at,discount_type,discount_value,assurances_json,warranty_json,in_box_json,specs_json,active,sort_order,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insV = $db->prepare('INSERT OR REPLACE INTO product_variants (product_id,id,label,color_hex,price_override,stock_quantity,in_stock,sort_order) VALUES (?,?,?,?,?,?,?,?)');
        $insI = $db->prepare('INSERT INTO product_images (product_id,variant_id,media_key,external_url,thumb_key,alt_text,width,height,sort_order,is_primary,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $insPC = $db->prepare('INSERT OR IGNORE INTO product_categories (product_id,category_id) VALUES (?,?)');
        $sort = 0;
        foreach ($watches as $watch) {
            if (!is_array($watch) || trim((string)($watch['id'] ?? '')) === '') continue;
            $sort++;
            $wid = (string)$watch['id'];
            $inv = pcNormalizeInventory($watch);
            $discount = pcNormalizeWatchDiscount($watch, $watch);
            $specs = is_array($watch['specs'] ?? null) ? $watch['specs'] : [];
            $assurances = $watch['assurances'] ?? ($specs['assurances'] ?? []);
            $warranty = $watch['warranty'] ?? ($specs['warranty'] ?? []);
            $inBox = $watch['inBox'] ?? ($specs['inBox'] ?? ['items' => $specs['inBoxItems'] ?? []]);
            $residual = $specs;
            foreach (['discountType', 'discountValue', 'assurances', 'warranty', 'inBox', 'inBoxItems'] as $rk) unset($residual[$rk]);
            $slug = pcSeoSlug($watch['name'] ?? ($watch['ref'] ?? $wid));
            if ($slug === '') $slug = pcMediaSlug($wid);
            $baseSlug = $slug; $n = 2;
            while (true) {
                $q = $db->prepare('SELECT COUNT(*) FROM products WHERE slug = ? AND id <> ?');
                $q->execute([$slug, $wid]);
                if ((int)$q->fetchColumn() === 0) break;
                $slug = $baseSlug . '-' . $n++;
            }
            pcV2BindAll($insP, [
                $wid, $slug, (string)($watch['brand'] ?? ''), (string)($watch['name'] ?? ''), (string)($watch['ref'] ?? ''),
                (string)($watch['series'] ?? ''), pcV2Money($watch['price'] ?? 0),
                isset($discount['original_price']) && $discount['original_price'] !== null ? pcV2Money($discount['original_price']) : null,
                $inv['costPrice'] !== null ? pcV2Money($inv['costPrice']) : null,
                (string)($watch['badge'] ?? ''), (string)($watch['badgeType'] ?? ($watch['badge_type'] ?? '')),
                (string)($watch['shortSpec'] ?? ($watch['short_spec'] ?? '')),
                !empty($watch['inStock'] ?? ($watch['in_stock'] ?? 1)) ? 1 : 0,
                $inv['stockQuantity'], $inv['lowStockThreshold'], !empty($inv['restockAlertEnabled']) ? 1 : 0,
                $inv['lastRestockedAt'] !== '' ? pcV2Ts($inv['lastRestockedAt']) : null,
                (string)($discount['discountType'] ?? 'amount'), pcV2Money($discount['discountValue'] ?? 0),
                json_encode(is_array($assurances) ? $assurances : []), json_encode(is_array($warranty) ? $warranty : []),
                json_encode(is_array($inBox) ? $inBox : []), json_encode($residual, JSON_UNESCAPED_UNICODE),
                1, $sort, pcV2Ts($watch['created_at'] ?? ($watch['createdAt'] ?? '')), pcV2Ts($watch['updated_at'] ?? ($watch['updatedAt'] ?? '')),
            ]);
            $variantIds = [];
            $vSort = 0;
            foreach ((is_array($watch['variants'] ?? null) ? $watch['variants'] : []) as $variant) {
                if (!is_array($variant)) continue;
                $vSort++;
                $vid = trim((string)($variant['id'] ?? ($variant['color'] ?? ('variant-' . $vSort))));
                if ($vid === '') continue;
                $variantIds[] = $vid;
                $vStock = array_key_exists('stockQuantity', $variant) ? pcNullableInt($variant['stockQuantity']) : null;
                pcV2BindAll($insV, [$wid, $vid, (string)($variant['color'] ?? ($variant['label'] ?? '')), $variant['hex'] ?? null,
                    isset($variant['price']) && $variant['price'] !== '' && $variant['price'] !== null ? pcV2Money($variant['price']) : null,
                    $vStock, !empty($variant['inStock'] ?? true) ? 1 : 0, $vSort]);
            }
            $imageEntries = [];
            $addImage = function ($url, $variantId, $isMain) use (&$imageEntries) {
                $url = trim((string)$url);
                if ($url === '') return;
                [$key, $ext] = pcV2MediaRef($url);
                $dedupe = ($variantId ?? '') . '|' . ($key ?? $ext);
                foreach ($imageEntries as $e) if ($e['dedupe'] === $dedupe) return;
                $imageEntries[] = ['url' => $url, 'key' => $key, 'external' => $ext, 'variant' => $variantId, 'main' => $isMain];
            };
            $addImage($watch['image'] ?? '', null, true);
            foreach ((is_array($watch['gallery'] ?? null) ? $watch['gallery'] : []) as $entry) {
                if (is_array($entry)) $addImage($entry['url'] ?? ($entry['src'] ?? ($entry['path'] ?? '')), null, false);
                else $addImage($entry, null, false);
            }
            foreach ((is_array($watch['variants'] ?? null) ? $watch['variants'] : []) as $variant) {
                if (!is_array($variant)) continue;
                $vid = trim((string)($variant['id'] ?? ($variant['color'] ?? '')));
                $vImgs = [];
                foreach (['images', 'gallery'] as $gk) if (is_array($variant[$gk] ?? null)) $vImgs = array_merge($vImgs, $variant[$gk]);
                if (!empty($variant['image'])) $vImgs[] = $variant['image'];
                if (!empty($variant['imageUrl'])) $vImgs[] = $variant['imageUrl'];
                foreach ($vImgs as $entry) {
                    if (is_array($entry)) $addImage($entry['url'] ?? ($entry['src'] ?? ($entry['path'] ?? '')), $vid !== '' ? $vid : null, false);
                    else $addImage($entry, $vid !== '' ? $vid : null, false);
                }
            }
            $iSort = 0; $hasPrimary = false;
            foreach ($imageEntries as $e) {
                $iSort++;
                $isPrimary = ($e['main'] && !$hasPrimary) ? 1 : 0;
                if ($isPrimary) $hasPrimary = true;
                // promote first row to primary if main image was missing
                if ($iSort === 1 && !$hasPrimary) { $isPrimary = 1; $hasPrimary = true; }
                pcV2BindAll($insI, [$wid, $e['variant'], $e['key'], $e['external'], null, (string)($watch['name'] ?? ''), null, null, $iSort, $isPrimary, gmdate('c')]);
            }
            $cats = [];
            foreach (['category', 'categories'] as $ck) {
                if (is_array($watch[$ck] ?? null)) $cats = array_merge($cats, $watch[$ck]);
                elseif (is_string($watch[$ck] ?? null) && trim((string)$watch[$ck]) !== '') $cats[] = $watch[$ck];
            }
            foreach (array_unique(array_map('strval', $cats)) as $catName) {
                $isBrand = strtolower(trim($catName)) === strtolower(trim((string)($watch['brand'] ?? '')));
                $cs = pcV2EnsureCategory($db, $catName, $catName, $isBrand ? 'brand' : 'category', $isBrand);
                if ($cs !== null) {
                    $st = $db->prepare('INSERT OR IGNORE INTO product_categories (product_id,category_id) VALUES (?,?)');
                    $st->execute([$wid, $cs]);
                }
            }
        }
        if ($ownTx) $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return false;
    }
}
function pcV2SyncCatalogFromFile($dataDir, $pdo = null) {
    // Read through the v1 loader with the catalog flag temporarily off so a
    // v2-read request still syncs v2 from the authoritative v1 state.
    $prev = getenv('PC_V2_CATALOG');
    putenv('PC_V2_CATALOG=');
    if (getenv('PC_V2_ALL') !== false && trim((string)getenv('PC_V2_ALL')) !== '') {
        $prevAll = getenv('PC_V2_ALL');
        putenv('PC_V2_ALL=');
    }
    try {
        $watches = pcLoadCatalogWatches($pdo, $dataDir);
    } finally {
        putenv('PC_V2_CATALOG' . ($prev === false ? '' : '=' . $prev));
        if (isset($prevAll)) putenv('PC_V2_ALL=' . $prevAll);
    }
    return pcV2RebuildCatalog($dataDir, is_array($watches) ? $watches : []);
}
function pcV2LoadCatalog($dataDir) {
    $db = pcV2Db($dataDir);
    if (!$db) return null;
    try {
        $products = $db->query('SELECT * FROM products ORDER BY sort_order, rowid')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return null; }
    $out = [];
    $stmtV = $db->prepare('SELECT * FROM product_variants WHERE product_id = ? ORDER BY sort_order, rowid');
    $stmtI = $db->prepare('SELECT * FROM product_images WHERE product_id = ? ORDER BY sort_order, id');
    $stmtC = $db->prepare('SELECT c.slug FROM product_categories pc JOIN categories c ON c.id = pc.category_id WHERE pc.product_id = ? ORDER BY c.sort_order, c.slug');
    foreach ($products as $row) {
        $stmtV->execute([$row['id']]);
        $variants = []; $colors = [];
        foreach ($stmtV->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $variant = ['id' => $v['id'], 'color' => $v['label'], 'label' => $v['label'], 'hex' => $v['color_hex'],
                'stockQuantity' => $v['stock_quantity'] !== null ? (int)$v['stock_quantity'] : null,
                'inStock' => (bool)$v['in_stock']];
            if ($v['price_override'] !== null) $variant['price'] = (float)$v['price_override'];
            $variants[] = $variant;
            if ($v['label'] !== '' && !in_array($v['label'], $colors, true)) $colors[] = $v['label'];
        }
        $stmtI->execute([$row['id']]);
        $gallery = []; $image = ''; $variantImages = [];
        foreach ($stmtI->fetchAll(PDO::FETCH_ASSOC) as $im) {
            $url = $im['media_key'] ? '/uploads/' . $im['media_key'] : (string)($im['external_url'] ?? '');
            if ($url === '') continue;
            if (!empty($im['variant_id'])) $variantImages[$im['variant_id']][] = $url;
            else $gallery[] = $url;
            if (!empty($im['is_primary']) || $image === '') $image = $url;
        }
        foreach ($variants as &$variant) {
            if (!empty($variantImages[$variant['id']])) $variant['images'] = $variantImages[$variant['id']];
        }
        unset($variant);
        $stmtC->execute([$row['id']]);
        $cats = array_map('strval', $stmtC->fetchAll(PDO::FETCH_COLUMN));
        $specs = json_decode((string)($row['specs_json'] ?? '{}'), true) ?: [];
        $assurances = json_decode((string)($row['assurances_json'] ?? '{}'), true) ?: [];
        $warranty = json_decode((string)($row['warranty_json'] ?? '{}'), true) ?: [];
        $inBox = json_decode((string)($row['in_box_json'] ?? '{}'), true) ?: [];
        $specs['assurances'] = $assurances;
        $specs['warranty'] = $warranty;
        $specs['inBox'] = $inBox;
        $specs['inBoxItems'] = $inBox['items'] ?? [];
        $specs['discountType'] = $row['discount_type'];
        $specs['discountValue'] = (float)$row['discount_value'];
        $watch = [
            'id' => $row['id'], 'brand' => $row['brand'], 'name' => $row['name'], 'ref' => $row['ref'],
            'series' => $row['series'], 'price' => (float)$row['price'],
            'originalPrice' => $row['original_price'] !== null ? (float)$row['original_price'] : null,
            'original_price' => $row['original_price'] !== null ? (float)$row['original_price'] : null,
            'costPrice' => $row['cost_price'] !== null ? (float)$row['cost_price'] : null,
            'cost_price' => $row['cost_price'] !== null ? (float)$row['cost_price'] : null,
            'badge' => $row['badge'], 'badgeType' => $row['badge_type'], 'badge_type' => $row['badge_type'],
            'shortSpec' => $row['short_spec'], 'short_spec' => $row['short_spec'],
            'image' => $image, 'gallery' => $gallery, 'variants' => $variants, 'colors' => $colors,
            'category' => $cats, 'categories' => $cats, 'specs' => $specs,
            'assurances' => $assurances, 'warranty' => $warranty, 'inBox' => $inBox, 'inBoxItems' => $inBox['items'] ?? [],
            'inStock' => (bool)$row['in_stock'], 'in_stock' => (int)$row['in_stock'],
            'stockQuantity' => $row['stock_quantity'] !== null ? (int)$row['stock_quantity'] : null,
            'stock_quantity' => $row['stock_quantity'] !== null ? (int)$row['stock_quantity'] : null,
            'lowStockThreshold' => $row['low_stock_threshold'] !== null ? (int)$row['low_stock_threshold'] : null,
            'restockAlertEnabled' => (bool)$row['restock_alert_enabled'],
            'lastRestockedAt' => (string)($row['last_restocked_at'] ?? ''),
            'created_at' => $row['created_at'], 'updated_at' => $row['updated_at'],
        ];
        $out[] = pcEnrichWatch($watch);
    }
    return $out;
}
function pcV2RebuildOrders($dataDir, $orders) {
    $db = pcV2Db($dataDir);
    if (!$db || !is_array($orders)) return false;
    try {
        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        $db->exec('DELETE FROM order_events');
        $db->exec('DELETE FROM order_items');
        $db->exec('DELETE FROM orders');
        $insO = $db->prepare('INSERT INTO orders (id,ref,customer_name,phone,email,address,destination,delivery_zone,status,step,payment_status,payment_method,payment_reference,subtotal,delivery_fee,discount,total,discount_code,source,is_sample,delivery_note,expected_delivery,cod_meta_json,location_json,attribution_json,pricing_snapshot_json,warranty_meta_json,placed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insI = $db->prepare('INSERT INTO order_items (order_id,product_id,variant_id,product_name,variant_label,ref_snapshot,unit_price,quantity,line_total,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $insE = $db->prepare('INSERT INTO order_events (order_id,status,step,title,note,source,created_at) VALUES (?,?,?,?,?,?,?)');
        $prodExists = $db->prepare('SELECT COUNT(*) FROM products WHERE id = ?');
        foreach ($orders as $order) {
            if (!is_array($order) || trim((string)($order['id'] ?? '')) === '') continue;
            $oid = (string)$order['id'];
            $items = is_array($order['items'] ?? null) ? $order['items'] : [];
            $subtotal = isset($order['subtotal']) && is_numeric($order['subtotal']) ? pcV2Money($order['subtotal']) : 0.0;
            if ($subtotal == 0.0) {
                foreach ($items as $it) if (is_array($it)) $subtotal += pcV2Money($it['price'] ?? 0) * max(1, (int)($it['quantity'] ?? 1));
                $subtotal = pcV2Money($subtotal);
            }
            $pricingSnap = $order['pricingSnapshot'] ?? $order['pricing_snapshot'] ?? null;
            if ($pricingSnap === null && isset($order['pricing_snapshot_json'])) {
                $pricingSnap = json_decode((string)$order['pricing_snapshot_json'], true);
            }
            $now = gmdate('c');
            pcV2BindAll($insO, [
                $oid, (string)($order['ref'] ?? $oid), (string)($order['customer'] ?? ($order['customer_name'] ?? ($order['name'] ?? ''))),
                (string)($order['phone'] ?? ''), (string)($order['email'] ?? ''), (string)($order['address'] ?? ''),
                (string)($order['destination'] ?? ''), (string)($order['deliveryZone'] ?? ($order['delivery_zone'] ?? '')),
                (string)($order['status'] ?? 'processing'), (int)($order['step'] ?? 0),
                (string)($order['payment_status'] ?? 'unpaid'), (string)($order['payment_method'] ?? ($order['paymentMethod'] ?? '')),
                (string)($order['payment_reference'] ?? ''), $subtotal,
                pcV2Money($order['deliveryFee'] ?? ($order['delivery_fee'] ?? 0)),
                pcV2Money($order['discount'] ?? 0), pcV2Money($order['total'] ?? 0),
                strtoupper(trim((string)($order['discount_code'] ?? ($order['discountCode'] ?? '')))),
                (string)($order['source'] ?? 'Website'), !empty($order['is_sample']) ? 1 : 0,
                (string)($order['delivery_note'] ?? ($order['deliveryNote'] ?? '')),
                isset($order['expected_delivery']) && trim((string)$order['expected_delivery']) !== '' ? pcV2Ts($order['expected_delivery']) : (isset($order['expectedDelivery']) && trim((string)$order['expectedDelivery']) !== '' ? pcV2Ts($order['expectedDelivery']) : null),
                json_encode(is_array($order['codMeta'] ?? null) ? $order['codMeta'] : (is_array($order['cod_meta'] ?? null) ? $order['cod_meta'] : [])),
                json_encode(is_array($order['location'] ?? null) ? $order['location'] : []),
                json_encode(is_array($order['attribution'] ?? null) ? $order['attribution'] : []),
                json_encode(is_array($pricingSnap) ? $pricingSnap : []),
                json_encode(is_array($order['warrantyMeta'] ?? null) ? $order['warrantyMeta'] : (is_array($order['warranty_meta'] ?? null) ? $order['warranty_meta'] : [])),
                pcV2Ts($order['placed_at'] ?? ($order['placedAt'] ?? ($order['created_at'] ?? '')), false),
                pcV2Ts($order['created_at'] ?? ($order['placed_at'] ?? ($order['placedAt'] ?? ''))),
                pcV2Ts($order['updated_at'] ?? ($order['updatedAt'] ?? '')),
            ]);
            $created = pcV2Ts($order['created_at'] ?? ($order['placed_at'] ?? ''));
            foreach ($items as $it) {
                if (!is_array($it)) continue;
                $pid = trim((string)($it['id'] ?? ($it['watchId'] ?? '')));
                $prodExists->execute([$pid]);
                $pidVal = ((int)$prodExists->fetchColumn() > 0 && $pid !== '') ? $pid : null;
                $qty = max(1, (int)($it['quantity'] ?? 1));
                $unit = pcV2Money($it['price'] ?? 0);
                pcV2BindAll($insI, [$oid, $pidVal, trim((string)($it['variantId'] ?? ($it['variant_id'] ?? ''))) ?: null,
                    (string)($it['name'] ?? ($it['product_name'] ?? '')), (string)($it['variantLabel'] ?? ($it['color'] ?? ($it['label'] ?? ''))),
                    (string)($it['ref'] ?? ($it['sku'] ?? '')), $unit, $qty, pcV2Money($unit * $qty), $created]);
            }
            $addEvent = function ($entry, $source) use ($insE, $oid) {
                if (!is_array($entry)) return;
                pcV2BindAll($insE, [$oid, (string)($entry['status'] ?? ''), (int)($entry['step'] ?? 0),
                    (string)($entry['title'] ?? ($entry['status'] ?? '')), (string)($entry['note'] ?? ($entry['message'] ?? '')),
                    $source, pcV2Ts($entry['time'] ?? ($entry['created_at'] ?? ($entry['date'] ?? '')))]);
            };
            foreach ((is_array($order['timeline'] ?? null) ? $order['timeline'] : []) as $ev) $addEvent($ev, 'timeline');
            foreach ((is_array($order['tracking_history'] ?? null) ? $order['tracking_history'] : []) as $ev) $addEvent($ev, 'tracking_history');
        }
        if ($ownTx) $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return false;
    }
}
function pcV2LoadOrders($dataDir) {
    $db = pcV2Db($dataDir);
    if (!$db) return null;
    try {
        $rows = $db->query('SELECT * FROM orders ORDER BY created_at DESC, rowid DESC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return null; }
    $stmtI = $db->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id');
    $stmtE = $db->prepare('SELECT * FROM order_events WHERE order_id = ? ORDER BY created_at, id');
    $out = [];
    foreach ($rows as $row) {
        $stmtI->execute([$row['id']]);
        $items = [];
        foreach ($stmtI->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $items[] = ['id' => $it['product_id'] ?? $it['ref_snapshot'], 'variantId' => $it['variant_id'] ?? '',
                'name' => $it['product_name'], 'color' => $it['variant_label'], 'ref' => $it['ref_snapshot'],
                'price' => (float)$it['unit_price'], 'quantity' => (int)$it['quantity']];
        }
        $stmtE->execute([$row['id']]);
        $timeline = [];
        foreach ($stmtE->fetchAll(PDO::FETCH_ASSOC) as $ev) {
            $timeline[] = ['status' => $ev['status'], 'step' => (int)$ev['step'], 'title' => $ev['title'],
                'note' => $ev['note'], 'time' => $ev['created_at'], 'source' => $ev['source']];
        }
        $order = $row;
        $order['customer'] = $row['customer_name'];
        $order['deliveryFee'] = (float)$row['delivery_fee'];
        $order['deliveryZone'] = $row['delivery_zone'];
        $order['paymentMethod'] = $row['payment_method'];
        $order['placedAt'] = $row['placed_at'];
        $order['codMeta'] = json_decode((string)$row['cod_meta_json'], true) ?: [];
        $order['location'] = json_decode((string)$row['location_json'], true) ?: [];
        $order['attribution'] = json_decode((string)$row['attribution_json'], true) ?: [];
        $order['pricingSnapshot'] = json_decode((string)$row['pricing_snapshot_json'], true) ?: [];
        $order['warrantyMeta'] = json_decode((string)$row['warranty_meta_json'], true) ?: [];
        $order['items'] = $items;
        $order['timeline'] = $timeline;
        $order['subtotal'] = (float)$row['subtotal'];
        $order['delivery_fee'] = (float)$row['delivery_fee'];
        $order['discount'] = (float)$row['discount'];
        $order['total'] = (float)$row['total'];
        $out[] = pcOrderWithCodMeta($order);
    }
    return $out;
}
function pcV2RebuildPayments($dataDir, $payments) {
    $db = pcV2Db($dataDir);
    if (!$db || !is_array($payments)) return false;
    try {
        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        $db->exec('DELETE FROM payment_events');
        $db->exec('DELETE FROM payments');
        $insP = $db->prepare('INSERT INTO payments (id,order_id,method,provider,amount,currency,status,trx_id,sender_number,receiver_number,gateway_reference,reference,checkout_url,note,verified_at,verified_by,callback_json,meta_json,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insE = $db->prepare('INSERT INTO payment_events (payment_id,status,title,note,created_at) VALUES (?,?,?,?,?)');
        foreach ($payments as $p) {
            if (!is_array($p) || trim((string)($p['id'] ?? '')) === '') continue;
            // payments.order_id has no FK in v2: draft payments precede their order row.
            $oid = trim((string)($p['order_id'] ?? '')) !== '' ? (string)$p['order_id'] : null;
            $created = pcV2Ts($p['created_at'] ?? '');
            pcV2BindAll($insP, [(string)$p['id'], $oid, (string)($p['method'] ?? ''), (string)($p['provider'] ?? ''),
                pcV2Money($p['amount'] ?? 0), (string)($p['currency'] ?? 'BDT'), (string)($p['status'] ?? 'pending_verification'),
                (string)($p['trx_id'] ?? ''), (string)($p['sender_number'] ?? ''), (string)($p['receiver_number'] ?? ''),
                (string)($p['gateway_reference'] ?? ''), (string)($p['reference'] ?? ''), (string)($p['checkout_url'] ?? ''),
                (string)($p['note'] ?? ''), isset($p['verified_at']) && trim((string)$p['verified_at']) !== '' ? pcV2Ts($p['verified_at']) : null,
                (string)($p['verified_by'] ?? ''), json_encode(is_array($p['callback'] ?? null) ? $p['callback'] : []),
                json_encode(is_array($p['meta'] ?? null) ? $p['meta'] : []), $created, pcV2Ts($p['updated_at'] ?? ($p['created_at'] ?? ''))]);
            foreach ((is_array($p['timeline'] ?? null) ? $p['timeline'] : []) as $ev) {
                if (!is_array($ev)) continue;
                pcV2BindAll($insE, [(string)$p['id'], (string)($ev['status'] ?? ''), (string)($ev['title'] ?? ($ev['status'] ?? '')),
                    (string)($ev['note'] ?? ''), pcV2Ts($ev['time'] ?? ($ev['created_at'] ?? ''))]);
            }
        }
        if ($ownTx) $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return false;
    }
}
function pcV2LoadPayments($dataDir) {
    $db = pcV2Db($dataDir);
    if (!$db) return null;
    try {
        $rows = $db->query('SELECT * FROM payments ORDER BY created_at DESC, rowid DESC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return null; }
    $stmtE = $db->prepare('SELECT * FROM payment_events WHERE payment_id = ? ORDER BY created_at, id');
    $out = [];
    foreach ($rows as $row) {
        $stmtE->execute([$row['id']]);
        $timeline = [];
        foreach ($stmtE->fetchAll(PDO::FETCH_ASSOC) as $ev) {
            $timeline[] = ['status' => $ev['status'], 'title' => $ev['title'], 'note' => $ev['note'], 'time' => $ev['created_at']];
        }
        $row['amount'] = (float)$row['amount'];
        $row['meta'] = json_decode((string)$row['meta_json'], true) ?: [];
        $row['callback'] = json_decode((string)$row['callback_json'], true) ?: [];
        $row['timeline'] = $timeline;
        $out[] = $row;
    }
    return $out;
}
function pcV2SyncCategories($dataDir, $categories) {
    $db = pcV2Db($dataDir);
    if (!$db || !is_array($categories)) return false;
    try {
        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        $db->exec('DELETE FROM categories');
        $ins = $db->prepare('INSERT INTO categories (id,slug,name,description,image_key,enabled,sort_order,match_type,match_value,is_brand,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $now = gmdate('c');
        foreach ($categories as $cat) {
            if (!is_array($cat)) continue;
            $imageKey = null;
            if (!empty($cat['image'])) { [$imageKey] = pcV2MediaRef($cat['image']); }
            pcV2BindAll($ins, [(string)($cat['id'] ?? $cat['slug']), (string)($cat['slug'] ?? $cat['id']),
                (string)($cat['name'] ?? ''), (string)($cat['description'] ?? ''), $imageKey,
                !empty($cat['enabled']) ? 1 : 0, (int)($cat['order'] ?? 0),
                (string)($cat['matchType'] ?? ($cat['match_type'] ?? 'brand')), (string)($cat['matchValue'] ?? ($cat['match_value'] ?? '')),
                !empty($cat['is_brand']) ? 1 : 0, $now, $now]);
        }
        if ($ownTx) $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return false;
    }
}

function pcLoadCatalogWatches($pdo, $dataDir) {
    if (pcV2Enabled('catalog')) {
        $v2Watches = pcV2LoadCatalog($dataDir);
        if ($v2Watches !== null) return $v2Watches;
    }
    $watches = jsonRead($dataDir . '/watches.json', []);
    if ($pdo) {
        pcSeedWatchesTableIfNeeded($pdo, $dataDir, $watches);
        try {
            $stmt = $pdo->query("SELECT * FROM watches ORDER BY rowid ASC");
            $dbWatches = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $row['category'] = json_decode($row['categories_json'] ?? '[]', true) ?: [];
                if (is_string($row['category'])) { $row['category'] = [$row['category']]; }
                elseif (!is_array($row['category'])) { $row['category'] = []; }
                $bSlug = strtolower(trim((string)($row['brand'] ?? 'casio')));
                if ($bSlug !== '' && !in_array($bSlug, array_map('strtolower', $row['category']), true)) {
                    array_unshift($row['category'], $bSlug);
                }
                $row['categories'] = $row['category'];
                $row['specs'] = json_decode($row['specs_json'] ?? '{}', true) ?: [];
                $row['gallery'] = json_decode($row['gallery_json'] ?? '[]', true) ?: [];
                $row['variants'] = json_decode($row['variants_json'] ?? '[]', true) ?: [];
                $row['colors'] = json_decode($row['colors_json'] ?? '[]', true) ?: [];
                if (empty($row['colors'])) {
                    $row['colors'] = $row['specs']['colors'] ?? [];
                    foreach ($row['variants'] as $variant) {
                        if (is_array($variant)) {
                            $label = $variant['color'] ?? $variant['label'] ?? $variant['name'] ?? '';
                            if ($label !== '' && !in_array($label, $row['colors'], true)) $row['colors'][] = $label;
                        }
                    }
                }
                $row['inStock'] = (bool)($row['in_stock'] ?? 1);
                $dbWatches[] = pcEnrichWatch($row);
            }
            if (!empty($dbWatches)) return $dbWatches;
        } catch (Exception $e) {}
    }
    foreach ($watches as &$watch) $watch = pcEnrichWatch($watch);
    unset($watch);
    return $watches;
}

function pcNormalizeMatchKey($value) {
    return preg_replace('/[^a-z0-9]+/', '', strtolower(trim((string)$value)));
}

function pcBuildProductSalesAnalytics($pdo, $dataDir, $watches = null) {
    if (!is_array($watches)) {
        $watches = pcLoadCatalogWatches($pdo, $dataDir);
    }
    $orders = pcLoadAllOrders($pdo, $dataDir);

    $salesMap = [];
    $nameIndex = [];
    $refIndex = [];
    foreach ($watches as $origIdx => $w) {
        $wid = (string)($w['id'] ?? '');
        if ($wid === '') continue;
        $salesMap[$wid] = [
            'watch' => $w,
            'orig_idx' => $origIdx,
            'units_sold' => 0,
            'cancelled_units' => 0,
            'revenue' => 0.0,
            'orders_count' => 0
        ];
        $nKey = pcNormalizeMatchKey($w['name'] ?? '');
        if ($nKey !== '' && !isset($nameIndex[$nKey])) $nameIndex[$nKey] = $wid;
        $rKey = pcNormalizeMatchKey($w['ref'] ?? '');
        if ($rKey !== '' && !isset($refIndex[$rKey])) $refIndex[$rKey] = $wid;
    }

    $totalUnits = 0;
    $totalRevenue = 0.0;
    $catTally = [];
    $regionTally = ['Inside Dhaka' => 0, 'Outside Dhaka' => 0];
    $cancelledStatuses = ['cancelled', 'canceled', 'returned', 'refused'];

    foreach ($orders as $o) {
        $st = strtolower(trim((string)($o['status'] ?? '')));
        $isCancelled = in_array($st, $cancelledStatuses, true);
        $isDelivered = ($st === 'delivered');
        if (!$isDelivered && !$isCancelled) continue;

        if ($isDelivered) {
            $dest = strtolower((string)($o['destination'] ?? ($o['delivery_zone'] ?? '')));
            $isDhaka = strpos($dest, 'inside') !== false || strpos($dest, 'dhaka') !== false;
            $regionTally[$isDhaka ? 'Inside Dhaka' : 'Outside Dhaka']++;
        }

        $items = $o['items'] ?? [];
        if (!is_array($items)) $items = json_decode((string)($o['items_json'] ?? '[]'), true) ?: [];

        foreach ($items as $itm) {
            if (!is_array($itm)) continue;
            $wid = (string)($itm['id'] ?? '');
            if ($wid === '' || !isset($salesMap[$wid])) {
                $nKey = pcNormalizeMatchKey($itm['name'] ?? '');
                $rKey = pcNormalizeMatchKey($itm['ref'] ?? '');
                if ($nKey !== '' && isset($nameIndex[$nKey])) $wid = $nameIndex[$nKey];
                elseif ($rKey !== '' && isset($refIndex[$rKey])) $wid = $refIndex[$rKey];
                else $wid = '';
            }
            if ($wid === '' || !isset($salesMap[$wid])) continue;

            $qty = max(0, (int)($itm['quantity'] ?? 1));
            if ($qty === 0) continue;
            if ($isCancelled) {
                $salesMap[$wid]['cancelled_units'] += $qty;
                continue;
            }

            $price = (float)($itm['price'] ?? ($salesMap[$wid]['watch']['price'] ?? 0));
            $salesMap[$wid]['units_sold'] += $qty;
            $salesMap[$wid]['revenue'] += ($qty * $price);
            $salesMap[$wid]['orders_count']++;
            $totalUnits += $qty;
            $totalRevenue += ($qty * $price);

            foreach (($salesMap[$wid]['watch']['category'] ?? []) as $cat) {
                $catTally[$cat] = ($catTally[$cat] ?? 0) + $qty;
            }
        }
    }

    $soldWatches = [];
    $unsoldWatches = [];
    foreach ($watches as $origIdx => $w) {
        $wid = (string)($w['id'] ?? '');
        $s = $salesMap[$wid] ?? ['units_sold' => 0, 'cancelled_units' => 0, 'revenue' => 0.0, 'orders_count' => 0];
        $share = $totalUnits > 0 ? round(($s['units_sold'] / $totalUnits) * 100, 1) : 0;
        $wCopy = $w;
        $wCopy['units_sold'] = $s['units_sold'];
        $wCopy['sales_count'] = $s['units_sold'];
        $wCopy['cancelled_units'] = $s['cancelled_units'];
        $wCopy['revenue'] = round($s['revenue'], 2);
        $wCopy['orders_count'] = $s['orders_count'];
        $wCopy['volume_share'] = $share;
        $wCopy['_orig_idx'] = $origIdx;
        if ($s['units_sold'] > 0) $soldWatches[] = $wCopy;
        else $unsoldWatches[] = $wCopy;
    }

    usort($soldWatches, function ($a, $b) {
        $cmp = $b['units_sold'] <=> $a['units_sold'];
        if ($cmp !== 0) return $cmp;
        $revCmp = $b['revenue'] <=> $a['revenue'];
        if ($revCmp !== 0) return $revCmp;
        $dateCmp = strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        return $dateCmp !== 0 ? $dateCmp : ($a['_orig_idx'] <=> $b['_orig_idx']);
    });

    usort($unsoldWatches, function ($a, $b) {
        $dateCmp = strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        return $dateCmp !== 0 ? $dateCmp : ($a['_orig_idx'] <=> $b['_orig_idx']);
    });

    $unsoldCount = count($unsoldWatches);
    $cutoff = $unsoldCount > 2 ? max(1, (int)floor($unsoldCount / 2)) : $unsoldCount;
    $newAdditions = array_slice($unsoldWatches, 0, $cutoff);
    $leastSold = array_slice($unsoldWatches, $cutoff);

    $ranked = [];
    $rankIdx = 1;
    $appendRanked = function ($items, $tier, $label, $rating) use (&$ranked, &$rankIdx) {
        foreach ($items as $item) {
            unset($item['_orig_idx']);
            $item['sales_rank'] = $rankIdx++;
            $item['sales_tier'] = $tier;
            $item['demand_badge'] = '';
            $item['demand_label'] = $label;
            $item['demand_rating'] = $rating;
            $ranked[] = $item;
        }
    };

    $appendRanked($soldWatches, 'best_seller', 'Top Seller', 'High Demand');
    $appendRanked($newAdditions, 'new_arrival', 'New Addition', 'Fresh Arrival');
    $appendRanked($leastSold, 'least_sold', 'Standard', 'Catalog Collection');

    return [
        'ranked_watches' => $ranked,
        'total_units' => $totalUnits,
        'total_revenue' => $totalRevenue,
        'cat_tally' => $catTally,
        'region_tally' => $regionTally
    ];
}

function pcSeoSlug($value) {
    $slug = strtolower(trim((string)$value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    return trim((string)$slug, '-') ?: 'watch';
}

function pcSeoOrigin() {
    $configured = trim((string)(getenv('PORICROMA_PUBLIC_BASE_URL') ?: ''));
    return rtrim($configured !== '' ? $configured : pcCanonicalOrigin($_SERVER, $_SERVER['REMOTE_ADDR'] ?? ''), '/');
}

function pcSeoUrl($origin, $path) {
    return rtrim((string)$origin, '/') . '/' . ltrim((string)$path, '/');
}

function pcSeoImageUrl($origin, $path) {
    $value = trim((string)$path);
    if ($value === '') return '';
    if (strpos($value, '//') === 0) return 'https:' . $value;
    if (preg_match('#^https?://#i', $value)) return $value;
    return pcSeoUrl($origin, $value);
}

function pcSeoText($value, $limit = 5000) {
    $text = html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', trim($text));
    return function_exists('mb_substr') ? mb_substr($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit);
}

function pcSeoIsActive($item) {
    if (!is_array($item)) return false;
    $enabled = strtolower(trim((string)($item['enabled'] ?? ($item['active'] ?? true))));
    $demo = strtolower(trim((string)($item['demoOnly'] ?? false)));
    return !in_array($enabled, ['0', 'false', 'no', 'off', ''], true)
        && !in_array($demo, ['1', 'true', 'yes', 'on'], true);
}

function pcSeoProductSlug($watch) {
    return pcSeoSlug($watch['name'] ?? $watch['ref'] ?? $watch['id'] ?? 'watch');
}

function pcSeoProductUrl($origin, $watch) {
    return pcSeoUrl($origin, '/watches/' . rawurlencode(pcSeoProductSlug($watch)));
}

function pcSeoCategoryUrl($origin, $category) {
    return pcSeoUrl($origin, '/home/categories/' . rawurlencode(pcSeoSlug($category['slug'] ?? $category['id'] ?? $category['name'] ?? 'category')));
}

function pcSeoAvailability($watch) {
    $quantity = $watch['stockQuantity'] ?? $watch['stock_quantity'] ?? null;
    if ($quantity !== null && is_numeric($quantity) && (int)$quantity <= 0) return 'out of stock';
    $inStock = strtolower(trim((string)($watch['inStock'] ?? ($watch['in_stock'] ?? true))));
    return !in_array($inStock, ['0', 'false', 'no', 'off', ''], true) ? 'in stock' : 'out of stock';
}

function pcSeoPrice($watch) {
    return max(0, (float)($watch['price'] ?? 0));
}

function pcSeoRedirectTarget($pdo, $dataDir, $path) {
    if ($pdo) {
        try {
            $stmt = $pdo->prepare('SELECT target_path FROM seo_redirects WHERE source_path = ?');
            $stmt->execute([(string)$path]);
            $target = $stmt->fetchColumn();
            if ($target) return (string)$target;
        } catch (Exception $e) {}
    }
    $entries = jsonRead($dataDir . '/seo_redirects.json', []);
    foreach (is_array($entries) ? $entries : [] as $entry) {
        if (is_array($entry) && ($entry['source_path'] ?? '') === $path) return (string)($entry['target_path'] ?? '');
    }
    return '';
}

function pcSeoRecordRedirect($pdo, $dataDir, $source, $target, $entityType = '', $entityId = '') {
    $source = '/' . ltrim((string)$source, '/');
    $target = '/' . ltrim((string)$target, '/');
    if ($source === $target || $source === '/' || $target === '/') return false;
    if ($pdo) {
        $stmt = $pdo->prepare('INSERT OR REPLACE INTO seo_redirects (source_path, target_path, entity_type, entity_id, created_at) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)');
        return $stmt->execute([$source, $target, (string)$entityType, (string)$entityId]);
    }
    $entries = jsonRead($dataDir . '/seo_redirects.json', []);
    $entries = is_array($entries) ? $entries : [];
    $entries = array_values(array_filter($entries, function ($entry) use ($source) {
        return !is_array($entry) || ($entry['source_path'] ?? '') !== $source;
    }));
    $entries[] = [
        'source_path' => $source, 'target_path' => $target,
        'entity_type' => (string)$entityType, 'entity_id' => (string)$entityId,
        'created_at' => gmdate('c')
    ];
    return jsonWrite($dataDir . '/seo_redirects.json', $entries);
}

function pcSeoRemoveRedirect($pdo, $dataDir, $source) {
    $source = '/' . ltrim((string)$source, '/');
    if ($pdo) {
        $stmt = $pdo->prepare('DELETE FROM seo_redirects WHERE source_path = ?');
        return $stmt->execute([$source]);
    }
    $entries = jsonRead($dataDir . '/seo_redirects.json', []);
    $entries = array_values(array_filter(is_array($entries) ? $entries : [], function ($entry) use ($source) {
        return !is_array($entry) || ($entry['source_path'] ?? '') !== $source;
    }));
    return jsonWrite($dataDir . '/seo_redirects.json', $entries);
}

function pcSeoRenderDocument($template, $title, $description, $canonical, $image = '', $product = null) {
    $title = pcSeoText($title, 200);
    $description = pcSeoText($description, 500);
    $tags = [
        '<meta name="description" content="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '">',
        '<link rel="canonical" href="' . htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') . '">',
        '<meta property="og:title" content="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">',
        '<meta property="og:description" content="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '">',
        '<meta property="og:url" content="' . htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') . '">',
        '<meta property="og:type" content="' . (is_array($product) ? 'product' : 'website') . '">'
    ];
    if ($image !== '') {
        $tags[] = '<meta property="og:image" content="' . htmlspecialchars($image, ENT_QUOTES, 'UTF-8') . '">';
        $tags[] = '<meta name="twitter:card" content="summary_large_image">';
    }
    if (is_array($product)) {
        $price = pcSeoPrice($product);
        $tags[] = '<meta property="product:price:amount" content="' . number_format($price, 2, '.', '') . '">';
        $tags[] = '<meta property="product:price:currency" content="BDT">';
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $title,
            'image' => $image !== '' ? [$image] : [],
            'description' => $description,
            'sku' => (string)($product['ref'] ?? $product['id'] ?? ''),
            'brand' => ['@type' => 'Brand', 'name' => pcSeoText($product['brand'] ?? 'Poricroma', 100)],
            'offers' => [
                '@type' => 'Offer',
                'url' => $canonical,
                'priceCurrency' => 'BDT',
                'price' => number_format($price, 2, '.', ''),
                'availability' => pcSeoAvailability($product) === 'in stock' ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'itemCondition' => 'https://schema.org/NewCondition'
            ]
        ];
        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $tags[] = '<script type="application/ld+json">' . $schemaJson . '</script>';
    }
    $block = '<!-- PORICROMA_DYNAMIC_SEO_START -->' . "\n" . implode("\n", $tags) . "\n" . '<!-- PORICROMA_DYNAMIC_SEO_END -->';
    $safeTitle = '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
    $template = preg_replace('/<title>.*?<\/title>/is', $safeTitle, (string)$template, 1);
    $template = preg_replace_callback(
        '/<!-- PORICROMA_DYNAMIC_SEO_START -->.*?<!-- PORICROMA_DYNAMIC_SEO_END -->/s',
        function () use ($block) { return $block; },
        $template,
        1,
        $replaced
    );
    if (!$replaced) $template = preg_replace('/<\/head\s*>/i', $block . "\n</head>", $template, 1);
    return $template;
}

function pcSeoSend($body, $contentType, $status = 200) {
    http_response_code((int)$status);
    header('Content-Type: ' . $contentType);
    if (stripos((string)$contentType, 'text/html') === 0) {
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://connect.facebook.net; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; img-src 'self' data: blob: https://www.facebook.com https://placehold.co; font-src 'self' data: https://fonts.gstatic.com; connect-src 'self' https://www.facebook.com; frame-src 'self'; worker-src 'self' blob:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'; report-uri /api/security/csp-report");
    }
    header('Cache-Control: public, max-age=300');
    header('X-Robots-Tag: index, follow');
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $body;
    exit;
}

function pcSeoHandleRequest($pdo, $dataDir, $route, $requestPath) {
    $origin = pcSeoOrigin();
    if ($route === 'robots') {
        return pcSeoSend(
            "User-agent: *\nAllow: /watches/\nAllow: /home/categories/\nDisallow: /admin\nDisallow: /cart\nDisallow: /checkout\nDisallow: /order\nDisallow: /login\nDisallow: /signup\nDisallow: /account\nSitemap: " . pcSeoUrl($origin, '/sitemap.xml') . "\n",
            'text/plain; charset=utf-8'
        );
    }

    if ($route === 'admin-manifest') {
        $content = pcLoadSiteContent($pdo, $dataDir);
        $branding = is_array($content['branding'] ?? null) ? $content['branding'] : [];
        $adminBase = (pcAdminHostConfigured() && pcIsAdminHost()) ? '/' : '/admin/';
        $baseDir = dirname($dataDir);
        $i192 = pcResolveUploadFile($baseDir, $branding['icon_192'] ?? '') !== '' ? (string)$branding['icon_192'] : '';
        $i512 = pcResolveUploadFile($baseDir, $branding['icon_512'] ?? '') !== '' ? (string)$branding['icon_512'] : '';
        $iFallback = pcResolveUploadFile($baseDir, $branding['icon'] ?? '') !== '' ? (string)$branding['icon'] : '';
        $icons = ($i192 !== '' || $i512 !== '' || $iFallback !== '')
            ? [
                ['src' => $i192 !== '' ? $i192 : $iFallback, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $i512 !== '' ? $i512 : $iFallback, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any']
            ]
            : [
                ['src' => $adminBase . 'icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $adminBase . 'icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => $adminBase . 'icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable']
            ];
        $manifest = [
            'id' => $adminBase,
            'name' => 'Poricroma Admin',
            'short_name' => 'Poricroma Admin',
            'description' => 'Poricroma Horology Store Control Center',
            'start_url' => $adminBase,
            'scope' => $adminBase,
            'display' => 'standalone',
            'orientation' => 'any',
            'theme_color' => '#0055b8',
            'background_color' => '#f8fafc',
            'icons' => $icons
        ];
        return pcSeoSend(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 'application/manifest+json; charset=utf-8');
    }

    $watches = pcLoadCatalogWatches($pdo, $dataDir);
    $config = pcGetCategoriesConfig($pdo, $dataDir);
    $categories = is_array($config['categories'] ?? null) ? $config['categories'] : [];
    $watches = array_values(array_filter($watches, 'pcSeoIsActive'));
    $categories = array_values(array_filter($categories, function ($category) {
        return is_array($category) && ($category['enabled'] ?? true) !== false;
    }));

    if ($route === 'sitemap') {
        $urls = [[pcSeoUrl($origin, '/home/'), gmdate('Y-m-d')]];
        foreach ($watches as $watch) {
            $updated = trim((string)($watch['updated_at'] ?? $watch['updatedAt'] ?? ''));
            $urls[] = [pcSeoProductUrl($origin, $watch), preg_match('/^\d{4}-\d{2}-\d{2}/', $updated) ? substr($updated, 0, 10) : gmdate('Y-m-d')];
        }
        foreach ($categories as $category) {
            if (empty($category['slug']) && empty($category['id'])) continue;
            $updated = trim((string)($category['updated_at'] ?? $category['updatedAt'] ?? ''));
            $urls[] = [pcSeoCategoryUrl($origin, $category), preg_match('/^\d{4}-\d{2}-\d{2}/', $updated) ? substr($updated, 0, 10) : gmdate('Y-m-d')];
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($urls as $row) {
            $xml .= '<url><loc>' . htmlspecialchars($row[0], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc><lastmod>' . htmlspecialchars($row[1], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod></url>';
        }
        return pcSeoSend($xml . '</urlset>', 'application/xml; charset=utf-8');
    }

    if ($route === 'meta-feed') {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['id', 'title', 'description', 'availability', 'condition', 'price', 'link', 'image_link', 'brand']);
        foreach ($watches as $watch) {
            $price = pcSeoPrice($watch);
            $image = pcSeoImageUrl($origin, $watch['image'] ?? '');
            if ($price <= 0 || $image === '') continue;
            fputcsv($stream, [
                (string)($watch['id'] ?? $watch['ref'] ?? ''),
                pcSeoText($watch['name'] ?? $watch['ref'] ?? 'Watch', 200),
                pcSeoText($watch['description'] ?? $watch['shortSpec'] ?? $watch['short_spec'] ?? $watch['name'] ?? '', 5000),
                pcSeoAvailability($watch), 'new', number_format($price, 2, '.', '') . ' BDT',
                pcSeoProductUrl($origin, $watch), $image, pcSeoText($watch['brand'] ?? 'Poricroma', 100)
            ]);
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return pcSeoSend($csv, 'text/csv; charset=utf-8');
    }

    if ($route === 'google-feed') {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel><title>Poricroma Watches</title><link>' . htmlspecialchars($origin, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</link><description>Active Poricroma watch catalog</description>';
        foreach ($watches as $watch) {
            $price = pcSeoPrice($watch);
            $image = pcSeoImageUrl($origin, $watch['image'] ?? '');
            if ($price <= 0 || $image === '') continue;
            $fields = [
                'id' => $watch['id'] ?? $watch['ref'] ?? '',
                'title' => pcSeoText($watch['name'] ?? $watch['ref'] ?? 'Watch', 200),
                'description' => pcSeoText($watch['description'] ?? $watch['shortSpec'] ?? $watch['short_spec'] ?? $watch['name'] ?? '', 5000),
                'link' => pcSeoProductUrl($origin, $watch),
                'image_link' => $image,
                'availability' => pcSeoAvailability($watch),
                'price' => number_format($price, 2, '.', '') . ' BDT',
                'brand' => pcSeoText($watch['brand'] ?? 'Poricroma', 100),
                'condition' => 'new'
            ];
            $xml .= '<item>';
            foreach ($fields as $key => $value) $xml .= '<g:' . $key . '>' . htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</g:' . $key . '>';
            $xml .= '</item>';
        }
        return pcSeoSend($xml . '</channel></rss>', 'application/rss+xml; charset=utf-8');
    }

    if (!in_array($route, ['product', 'category'], true)) return false;
    $redirect = pcSeoRedirectTarget($pdo, $dataDir, $requestPath);
    if ($redirect !== '') {
        header('Location: ' . $redirect, true, 301);
        header('Cache-Control: public, max-age=3600');
        exit;
    }

    $slug = pcSeoSlug($_GET['slug'] ?? '');
    if ($route === 'product') {
        $watch = null;
        foreach ($watches as $candidate) {
            if (pcSeoProductSlug($candidate) === $slug || strtolower((string)($candidate['id'] ?? '')) === $slug) {
                $watch = $candidate;
                break;
            }
        }
        if (!$watch) return pcSeoSend('Product not found', 'text/plain; charset=utf-8', 404);
        $canonical = pcSeoProductUrl($origin, $watch);
        $canonicalPath = parse_url($canonical, PHP_URL_PATH);
        if ($requestPath !== $canonicalPath) {
            header('Location: ' . $canonical, true, 301);
            header('Cache-Control: public, max-age=3600');
            exit;
        }
        $templatePath = pcStorefrontRoot() . '/watches/details.html';
        $template = file_get_contents($templatePath);
        $title = (string)($watch['name'] ?? $watch['ref'] ?? 'Watch') . ' — Poricroma';
        $description = $watch['description'] ?? $watch['shortSpec'] ?? $watch['short_spec'] ?? $watch['name'] ?? '';
        $image = pcSeoImageUrl($origin, $watch['image'] ?? '');
        return pcSeoSend(pcSeoRenderDocument($template, $title, $description, $canonical, $image, $watch), 'text/html; charset=utf-8');
    }

    $category = null;
    foreach ($categories as $candidate) {
        if (pcSeoSlug($candidate['slug'] ?? $candidate['id'] ?? $candidate['name'] ?? '') === $slug) {
            $category = $candidate;
            break;
        }
    }
    if (!$category) return pcSeoSend('Category not found', 'text/plain; charset=utf-8', 404);
    $canonical = pcSeoCategoryUrl($origin, $category);
    $canonicalPath = parse_url($canonical, PHP_URL_PATH);
    if ($requestPath !== $canonicalPath) {
        header('Location: ' . $canonical, true, 301);
        header('Cache-Control: public, max-age=3600');
        exit;
    }
    $templatePath = pcStorefrontRoot() . '/watches/category/index.html';
    $template = file_get_contents($templatePath);
    $title = (string)($category['name'] ?? 'Watch Category') . ' Watches — Poricroma';
    $description = $category['description'] ?? ('Shop ' . ($category['name'] ?? 'watches') . ' watches at Poricroma.');
    $image = pcSeoImageUrl($origin, $category['image'] ?? '');
    return pcSeoSend(pcSeoRenderDocument($template, $title, $description, $canonical, $image), 'text/html; charset=utf-8');
}

function detectUploadImageExt($tmpPath) {
    if (!is_file($tmpPath)) return null;
    $data = @file_get_contents($tmpPath, false, null, 0, 16);
    if ($data === false || strlen($data) < 12) return null;
    if (strncmp($data, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
    if (strncmp($data, "\x89PNG\r\n\x1a\n", 8) === 0) return 'png';
    if (strncmp($data, 'GIF87a', 6) === 0 || strncmp($data, 'GIF89a', 6) === 0) return 'gif';
    if (strncmp($data, 'RIFF', 4) === 0 && substr($data, 8, 4) === 'WEBP') return 'webp';
    return null;
}

function pcStripImageMetadata($bytes, $ext) {
    $bytes = (string)$bytes;
    $ext = strtolower(trim((string)$ext));
    $length = strlen($bytes);
    if ($length < 12) return false;

    if ($ext === 'jpg' || $ext === 'jpeg') {
        if (substr($bytes, 0, 2) !== "\xFF\xD8") return false;
        $output = "\xFF\xD8";
        $pos = 2;
        $sawScan = false;
        $sawEoi = false;
        while ($pos + 1 < $length) {
            if (ord($bytes[$pos]) !== 0xFF) {
                if ($sawScan) { $output .= $bytes[$pos]; $pos++; continue; }
                return false;
            }
            $marker = ord($bytes[$pos + 1]);
            if ($marker === 0xFF) { $output .= "\xFF"; $pos++; continue; }
            if ($marker === 0x00) { $output .= "\xFF\x00"; $pos += 2; continue; }
            if ($marker === 0xD8) { $output .= "\xFF\xD8"; $pos += 2; continue; }
            if ($marker === 0xD9) { $output .= "\xFF\xD9"; $sawEoi = true; break; }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $output .= "\xFF" . chr($marker);
                $pos += 2;
                continue;
            }
            if ($pos + 4 > $length) return false;
            $segmentLength = unpack('n', substr($bytes, $pos + 2, 2))[1];
            if ($segmentLength < 2 || $pos + 2 + $segmentLength > $length) return false;
            if (($marker >= 0xE0 && $marker <= 0xEF) || $marker === 0xFE) {
                // Drop APPn (EXIF/XMP/ICC) and COM segments.
            } else {
                $output .= substr($bytes, $pos, 2 + $segmentLength);
                if ($marker === 0xDA) $sawScan = true;
            }
            $pos += 2 + $segmentLength;
        }
        return ($sawScan && $sawEoi) ? $output : false;
    }

    if ($ext === 'png') {
        $signature = "\x89PNG\r\n\x1a\n";
        if (substr($bytes, 0, 8) !== $signature) return false;
        $output = $signature;
        $pos = 8;
        $critical = ['IHDR' => true, 'PLTE' => true, 'IDAT' => true, 'IEND' => true];
        $sawHeader = false;
        $sawData = false;
        $sawEnd = false;
        while ($pos + 12 <= $length) {
            $chunkLength = unpack('N', substr($bytes, $pos, 4))[1];
            $type = substr($bytes, $pos + 4, 4);
            if ($pos + 12 + $chunkLength > $length) return false;
            if (!isset($critical[$type])) { $pos += 12 + $chunkLength; continue; }
            $chunkData = substr($bytes, $pos + 8, $chunkLength);
            $crc = substr($bytes, $pos + 8 + $chunkLength, 4);
            if (pack('N', crc32($type . $chunkData)) !== $crc) return false;
            $output .= substr($bytes, $pos, 12 + $chunkLength);
            if ($type === 'IHDR') {
                if ($pos !== 8) return false;
                $sawHeader = true;
            } elseif ($type === 'IDAT') $sawData = true;
            $pos += 12 + $chunkLength;
            if ($type === 'IEND') { $sawEnd = true; break; }
        }
        return ($sawHeader && $sawData && $sawEnd) ? $output : false;
    }

    if ($ext === 'gif') {
        if (!in_array(substr($bytes, 0, 6), ['GIF87a', 'GIF89a'], true) || $length < 13) return false;
        $readBlocks = function ($pos) use ($bytes, $length) {
            $first = '';
            while ($pos < $length) {
                $size = ord($bytes[$pos]);
                $pos++;
                if ($size === 0) return [$pos, true, $first];
                if ($first === '') $first = substr($bytes, $pos, min(11, $size));
                if ($pos + $size > $length) break;
                $pos += $size;
            }
            return [$pos, false, $first];
        };
        $packed = ord($bytes[10]);
        $output = substr($bytes, 0, 13);
        $pos = 13;
        if (($packed & 0x80) !== 0) {
            $tableSize = 3 * (1 << (($packed & 0x07) + 1));
            if ($pos + $tableSize > $length) return false;
            $output .= substr($bytes, $pos, $tableSize);
            $pos += $tableSize;
        }
        $sawImage = false;
        $sawTrailer = false;
        while ($pos < $length) {
            $block = ord($bytes[$pos]);
            if ($block === 0x3B) { $output .= $bytes[$pos]; $sawTrailer = true; break; }
            if ($block === 0x21) {
                if ($pos + 1 >= $length) return false;
                $label = ord($bytes[$pos + 1]);
                [$end, $complete, $first] = $readBlocks($pos + 2);
                if (!$complete) return false;
                $keep = $label === 0xF9 || ($label === 0xFF && substr($first, 0, 11) === 'NETSCAPE2.0');
                if ($keep) $output .= substr($bytes, $pos, $end - $pos);
                $pos = $end;
                continue;
            }
            if ($block === 0x2C) {
                if ($pos + 11 > $length) return false;
                $localPacked = ord($bytes[$pos + 9]);
                $end = $pos + 11;
                if (($localPacked & 0x80) !== 0) {
                    $localTableSize = 3 * (1 << (($localPacked & 0x07) + 1));
                    $end += $localTableSize;
                }
                if ($end > $length) return false;
                [$end, $complete] = $readBlocks($end);
                if (!$complete) return false;
                $output .= substr($bytes, $pos, $end - $pos);
                $sawImage = true;
                $pos = $end;
                continue;
            }
            return false;
        }
        return ($sawImage && $sawTrailer) ? $output : false;
    }

    // WEBP: safe structural stripping requires rewriting RIFF chunks (VP8/VP8L/VP8X/ALPH/ANIM),
    // which cannot be validated reliably with string functions only. Preserve original bytes.
    if ($ext === 'webp' && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') return $bytes;
    return false;
}

// Helper: Read raw request payload
function getJsonPayload($maxBytes = 262144) {
    [$data, $error] = readLimitedJsonBody($maxBytes);
    return ($error || !is_array($data)) ? [] : $data;
}

// ---------------------------------------------------------------------------
// Poricroma Pay gateway helpers (shared by all payment routes)
// ---------------------------------------------------------------------------
function pcPayDefaults() {
    return [
        'mode' => 'live',
        'personal' => [
            'bkash' => '01619109904',
            'nagad' => '01619109904',
            'hint' => 'Send money to the number shown above, then enter the Transaction ID from your confirmation SMS.',
            'instructions' => 'Open bKash/Nagad → Send Money → enter the Poricroma number → send the exact order total → copy the TrxID and paste it in checkout.'
        ],
        'methods' => ['cod' => true, 'online_payment' => true, 'bkash_personal' => true, 'nagad_personal' => true, 'gateway_card' => true, 'zinipay' => true],
        'providers' => [
            'gateway' => [
                'provider' => 'zinipay',
                'label' => 'Online Payment (bKash / Nagad / Cards via ZiniPay)',
                'init_url' => 'https://api.zinipay.com/v1/payment/create',
                'verify_url' => 'https://api.zinipay.com/v1/payment/verify',
                'brand_domain' => 'https://poricroma.store',
                'store_id' => 'poricroma',
                'api_key' => '',
                'secret' => ''
            ]
        ],
        'webhook_secret' => '',
        'gateway_mode' => 'auto',
        'auto_confirm_on_paid' => true,
        'sandbox_auto_paid' => true
    ];
}

function pcPaySettings($pdo, $dataDir) {
    $cfg = pcPayDefaults();
    $raw = null;
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'payment_settings'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) $raw = $row['value_json'];
        } catch (Exception $e) {}
    }
    if (!$raw && file_exists($dataDir . '/payment_settings.json')) $raw = @file_get_contents($dataDir . '/payment_settings.json');
    $saved = $raw ? json_decode($raw, true) : null;
    if (pcV2Enabled('payments')) {
        $v2Pay = pcV2Setting($dataDir, 'payment_settings');
        if (is_array($v2Pay)) $saved = $v2Pay;
    }
    if (is_array($saved)) {
        foreach ($saved as $key => $value) {
            if (is_array($value) && isset($cfg[$key]) && is_array($cfg[$key])) $cfg[$key] = array_merge($cfg[$key], $value);
            else $cfg[$key] = $value;
        }
    }
    return $cfg;
}

function pcPaySaveSettings($pdo, $dataDir, $cfg) {
    jsonWrite($dataDir . '/payment_settings.json', $cfg);
    pcV2SyncSetting($dataDir, 'payment_settings', $cfg);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('payment_settings', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([json_encode($cfg)]);
        } catch (Exception $e) {}
    }
}

function pcPayBool($value) { return $value === true || in_array(strtolower((string)$value), ['1', 'true', 'on', 'yes'], true); }

function pcPayAmountNote($amountSent, $expected, $status) {
    if ($status === 'paid') return 'Payment received and verified. Your order is being confirmed.';
    if ($status === 'amount_mismatch' && $amountSent !== null && $expected !== null) {
        return $amountSent < $expected
            ? 'Payment received but the amount is less than the bill. Customer care will call you, or contact us on WhatsApp.'
            : 'Payment received but the amount is more than the bill. Customer care will call you, or contact us on WhatsApp.';
    }
    return 'Payment details submitted. Awaiting verification by our customer care team.';
}

function pcPaySubstr($text, $start, $length = null) {
    $text = (string)$text;
    if (function_exists('mb_substr')) {
        return $length === null ? mb_substr($text, $start) : mb_substr($text, $start, $length);
    }
    if (function_exists('preg_split')) {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars !== false) return implode('', array_slice($chars, $start, $length));
    }
    return $length === null ? substr($text, $start) : substr($text, $start, $length);
}

function pcPayPublic($cfg) {
    $personal = is_array($cfg['personal'] ?? null) ? $cfg['personal'] : [];
    $methods = is_array($cfg['methods'] ?? null) ? $cfg['methods'] : [];
    $gateway = is_array($cfg['providers']['gateway'] ?? null) ? $cfg['providers']['gateway'] : [];
    $gatewayEnabled = !empty($gateway['api_key']) || !empty($gateway['secret']) || ($cfg['mode'] ?? 'sandbox') === 'sandbox';
    $gatewayMode = strtolower(trim((string)($cfg['gateway_mode'] ?? 'auto')));
    if (!in_array($gatewayMode, ['auto', 'manual'], true)) $gatewayMode = 'auto';
    return [
        'mode' => ($cfg['mode'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox',
        'methods' => [
            'cod' => ['enabled' => ($methods['cod'] ?? true) !== false],
            'bkash' => ['enabled' => ($methods['bkash_personal'] ?? true) !== false, 'number' => (string)($personal['bkash'] ?? '')],
            'nagad' => ['enabled' => ($methods['nagad_personal'] ?? true) !== false, 'number' => (string)($personal['nagad'] ?? '')],
            'card' => ['enabled' => ($methods['gateway_card'] ?? true) !== false],
            'online_payment' => ['enabled' => ($methods['online_payment'] ?? true) !== false],
            'zinipay' => ['enabled' => ($methods['zinipay'] ?? true) !== false]
        ],
        'hint' => (string)($personal['hint'] ?? ''),
        'instructions' => (string)($personal['instructions'] ?? ''),
        'gateway_provider' => (string)($gateway['provider'] ?? 'zinipay'),
        'gateway_label' => (string)($gateway['label'] ?? 'Online Payment (bKash / Nagad / Cards via ZiniPay)'),
        'gateway_brand_domain' => (string)($gateway['brand_domain'] ?? 'https://poricroma.store'),
        'gateway_enabled' => $gatewayEnabled,
        'gateway_mode' => $gatewayMode,
        'gateway_auto' => $gatewayEnabled && $gatewayMode === 'auto'
    ];
}

function pcPayMask($cfg) {
    $safe = $cfg;
    foreach (($safe['providers'] ?? []) as $name => $provider) {
        if (!is_array($provider)) continue;
        $safe['providers'][$name]['configured'] = !empty($provider['api_key']) || !empty($provider['secret']);
        foreach (['api_key', 'secret'] as $field) {
            if (!empty($provider[$field])) $safe['providers'][$name][$field] = '••••' . substr((string)$provider[$field], -4);
        }
    }
    if (!empty($safe['webhook_secret'])) $safe['webhook_secret'] = '••••' . substr((string)$safe['webhook_secret'], -4);
    return $safe;
}

function pcPayMerge($cfg, $payload) {
    if (!is_array($payload)) return $cfg;
    if (array_key_exists('mode', $payload)) $cfg['mode'] = strtolower((string)$payload['mode']) === 'live' ? 'live' : 'sandbox';
    foreach (['auto_confirm_on_paid', 'sandbox_auto_paid'] as $key) {
        if (array_key_exists($key, $payload)) $cfg[$key] = pcPayBool($payload[$key]);
    }
    $incomingPersonal = is_array($payload['personal'] ?? null) ? $payload['personal'] : [];
    foreach (['bkash', 'nagad', 'hint', 'instructions'] as $key) {
        if (array_key_exists($key, $incomingPersonal)) $cfg['personal'][$key] = pcPaySubstr(trim((string)$incomingPersonal[$key]), 0, 400);
        elseif (array_key_exists($key, $payload)) $cfg['personal'][$key] = pcPaySubstr(trim((string)$payload[$key]), 0, 400);
    }
    $incomingMethods = is_array($payload['methods'] ?? null) ? $payload['methods'] : [];
    foreach (array_keys(pcPayDefaults()['methods']) as $key) {
        if (array_key_exists($key, $incomingMethods)) $cfg['methods'][$key] = pcPayBool($incomingMethods[$key]);
        elseif (array_key_exists($key, $payload)) $cfg['methods'][$key] = pcPayBool($payload[$key]);
    }
    foreach (($payload['providers'] ?? []) as $name => $updates) {
        if (!is_array($updates)) continue;
        foreach ($updates as $key => $value) {
            if (in_array($key, ['api_key', 'secret'], true)) {
                $text = trim((string)$value);
                if ($text === '' || strpos($text, '••••') === 0) continue;
            } elseif ($key === 'configured') continue;
            $cfg['providers'][$name][$key] = pcPaySubstr((string)$value, 0, 300);
        }
    }
    if (array_key_exists('webhook_secret', $payload)) {
        $text = trim((string)$payload['webhook_secret']);
        if ($text !== '' && strpos($text, '••••') !== 0) $cfg['webhook_secret'] = pcPaySubstr($text, 0, 300);
    }
    return $cfg;
}

function pcEmailDefaults() {
    return [
        'enabled' => false,
        'send_on_order' => true,
        'admin_notify_on_order' => true,
        'admin_notify_email' => 'mahmudulhasan3146@gmail.com',
        'from_name' => 'Poricroma',
        'from_email' => '',
        'reply_to' => 'support@poricroma.store',
        'senders' => [],
        'role_senders' => [
            'customer_order' => 'default',
            'customer_status' => 'default',
            'admin_order' => 'default'
        ],
        'smtp_host' => '',
        'smtp_port' => 587,
        'smtp_secure' => 'starttls',
        'smtp_user' => '',
        'smtp_password' => '',
        'tracking_base_url' => 'https://poricroma.store',
        'receipt_subject' => 'Your Poricroma receipt - {order_id}',
        'receipt_message' => 'Thank you for shopping with Poricroma. Your invoice is attached, and you can track your order any time using the link below.'
    ];
}

function pcNormalizeEmailSenders($cfg) {
    $rawSenders = is_array($cfg['senders'] ?? null) ? $cfg['senders'] : [];
    $senders = [];
    $seenIds = [];
    $idx = 0;
    foreach ($rawSenders as $item) {
        $idx++;
        if (!is_array($item)) continue;
        $fromEmail = pcPaySubstr(trim((string)($item['from_email'] ?? '')), 0, 250);
        if ($fromEmail === '') continue;
        $rawId = trim((string)($item['id'] ?? ''));
        $slug = trim((string)preg_replace('/[^a-zA-Z0-9_-]+/', '_', $rawId), '_');
        if ($slug === '') $slug = 'sender_' . $idx;
        $uniqueId = $slug;
        $counter = 2;
        while (in_array($uniqueId, $seenIds, true)) {
            $uniqueId = $slug . '_' . $counter;
            $counter++;
        }
        $seenIds[] = $uniqueId;
        $sPort = (int)($item['smtp_port'] ?? 587);
        $sPort = max(1, min(65535, $sPort > 0 ? $sPort : 587));
        $sSecure = strtolower(trim((string)($item['smtp_secure'] ?? 'starttls')));
        if (!in_array($sSecure, ['starttls', 'ssl', 'none'], true)) $sSecure = 'starttls';
        $senders[] = [
            'id' => pcPaySubstr($uniqueId, 0, 80),
            'label' => pcPaySubstr(trim((string)($item['label'] ?? ($item['from_name'] ?? $fromEmail))), 0, 120),
            'from_name' => pcPaySubstr(trim((string)($item['from_name'] ?? ($cfg['from_name'] ?? 'Poricroma'))), 0, 200),
            'from_email' => $fromEmail,
            'reply_to' => pcPaySubstr(trim((string)($item['reply_to'] ?? '')), 0, 250),
            'smtp_host' => pcPaySubstr(trim((string)($item['smtp_host'] ?? '')), 0, 250),
            'smtp_port' => $sPort,
            'smtp_secure' => $sSecure,
            'smtp_user' => pcPaySubstr(trim((string)($item['smtp_user'] ?? '')), 0, 250),
            'smtp_password' => pcPaySubstr((string)($item['smtp_password'] ?? ''), 0, 500),
        ];
    }
    if (empty($senders) && trim((string)($cfg['from_email'] ?? '')) !== '') {
        $senders[] = [
            'id' => 'default',
            'label' => pcPaySubstr(trim((string)($cfg['from_name'] ?? 'Primary Sender')) ?: 'Primary Sender', 0, 120),
            'from_name' => pcPaySubstr(trim((string)($cfg['from_name'] ?? 'Poricroma')), 0, 200),
            'from_email' => pcPaySubstr(trim((string)($cfg['from_email'] ?? '')), 0, 250),
            'reply_to' => pcPaySubstr(trim((string)($cfg['reply_to'] ?? '')), 0, 250),
            'smtp_host' => '',
            'smtp_port' => 587,
            'smtp_secure' => 'starttls',
            'smtp_user' => '',
            'smtp_password' => '',
        ];
    }
    $cfg['senders'] = $senders;
    if (trim((string)($cfg['from_email'] ?? '')) === '' && !empty($senders)) {
        $cfg['from_email'] = $senders[0]['from_email'];
        if (trim((string)($cfg['from_name'] ?? '')) === '') $cfg['from_name'] = $senders[0]['from_name'];
        if (trim((string)($cfg['reply_to'] ?? '')) === '') $cfg['reply_to'] = $senders[0]['reply_to'];
    }
    $validIds = array_map(function ($s) { return $s['id']; }, $senders);
    $fallbackId = !empty($senders) ? $senders[0]['id'] : 'default';
    $rawRoles = is_array($cfg['role_senders'] ?? null) ? $cfg['role_senders'] : [];
    $roles = [];
    foreach (['customer_order', 'customer_status', 'admin_order'] as $roleKey) {
        $chosen = trim((string)($rawRoles[$roleKey] ?? ''));
        if (!empty($validIds) && !in_array($chosen, $validIds, true)) $chosen = $fallbackId;
        $roles[$roleKey] = $chosen !== '' ? $chosen : $fallbackId;
    }
    $cfg['role_senders'] = $roles;
    return $cfg;
}

function pcEmailCfgForRole($cfg, $role) {
    $resolved = is_array($cfg) ? $cfg : [];
    $senders = is_array($resolved['senders'] ?? null) ? $resolved['senders'] : [];
    $targetId = trim((string)(($resolved['role_senders'] ?? [])[$role] ?? ''));
    $selected = null;
    foreach ($senders as $sender) {
        if (!is_array($sender)) continue;
        if (($sender['id'] ?? '') === $targetId || ($targetId !== '' && strtolower((string)($sender['from_email'] ?? '')) === strtolower($targetId))) {
            $selected = $sender;
            break;
        }
    }
    if (!$selected && !empty($senders)) $selected = $senders[0];
    if ($selected && trim((string)($selected['from_email'] ?? '')) !== '') {
        $resolved['from_email'] = trim((string)$selected['from_email']);
        if (trim((string)($selected['from_name'] ?? '')) !== '') $resolved['from_name'] = trim((string)$selected['from_name']);
        if (trim((string)($selected['reply_to'] ?? '')) !== '') $resolved['reply_to'] = trim((string)$selected['reply_to']);
        if (trim((string)($selected['smtp_host'] ?? '')) !== '') {
            $resolved['smtp_host'] = trim((string)$selected['smtp_host']);
            $resolved['smtp_port'] = (int)($selected['smtp_port'] ?? 587);
            $resolved['smtp_secure'] = (string)($selected['smtp_secure'] ?? 'starttls');
            $resolved['smtp_user'] = (string)($selected['smtp_user'] ?? '');
            if ((string)($selected['smtp_password'] ?? '') !== '') $resolved['smtp_password'] = (string)$selected['smtp_password'];
        }
    }
    return $resolved;
}

function pcEmailSettings($pdo, $dataDir) {
    $cfg = pcEmailDefaults();
    $raw = null;
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'email_settings'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) $raw = $row['value_json'];
        } catch (Exception $e) {}
    }
    if (!$raw && file_exists($dataDir . '/email_settings.json')) $raw = @file_get_contents($dataDir . '/email_settings.json');
    $saved = $raw ? json_decode($raw, true) : null;
    if (pcV2Enabled('settings')) {
        $v2Email = pcV2Setting($dataDir, 'email_settings');
        if (is_array($v2Email)) $saved = $v2Email;
    }
    if (is_array($saved)) {
        foreach ($saved as $key => $value) {
            if ($key === 'smtp_password' && ($value === '' || (is_string($value) && strpos($value, '••••') === 0))) continue;
            $cfg[$key] = $value;
        }
    }
    if (!in_array($cfg['smtp_secure'] ?? 'starttls', ['starttls', 'ssl', 'none'], true)) $cfg['smtp_secure'] = 'starttls';
    return pcNormalizeEmailSenders($cfg);
}

function pcEmailSaveSettings($pdo, $dataDir, $cfg) {
    jsonWrite($dataDir . '/email_settings.json', $cfg);
    pcV2SyncSetting($dataDir, 'email_settings', $cfg);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('email_settings', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([json_encode($cfg)]);
        } catch (Exception $e) {}
    }
}

function pcEmailMask($cfg) {
    $safe = $cfg;
    $password = (string)($cfg['smtp_password'] ?? '');
    $safe['smtp_password'] = $password !== '' ? '••••' . substr($password, -4) : '';
    $maskedSenders = [];
    foreach ((array)($safe['senders'] ?? []) as $sender) {
        if (!is_array($sender)) continue;
        $spw = (string)($sender['smtp_password'] ?? '');
        $sender['smtp_password'] = $spw !== '' ? '••••' . substr($spw, -4) : '';
        $maskedSenders[] = $sender;
    }
    $safe['senders'] = $maskedSenders;
    $safe['configured'] = (bool)(trim((string)($cfg['smtp_host'] ?? '')) !== ''
        && trim((string)($cfg['from_email'] ?? '')) !== ''
        && (trim((string)($cfg['smtp_user'] ?? '')) === '' || $password !== ''));
    return $safe;
}

function pcEmailMerge($cfg, $payload) {
    if (!is_array($payload)) return pcNormalizeEmailSenders($cfg);
    foreach (['enabled', 'send_on_order', 'admin_notify_on_order'] as $key) {
        if (array_key_exists($key, $payload)) $cfg[$key] = pcPayBool($payload[$key]);
    }
    foreach (['from_name', 'from_email', 'reply_to', 'admin_notify_email', 'smtp_host', 'smtp_secure', 'smtp_user', 'tracking_base_url', 'receipt_subject', 'receipt_message'] as $key) {
        if (array_key_exists($key, $payload)) $cfg[$key] = pcPaySubstr(trim((string)$payload[$key]), 0, 500);
    }
    if (array_key_exists('smtp_password', $payload)) {
        $text = (string)$payload['smtp_password'];
        if ($text !== '' && strpos($text, '••••') !== 0) $cfg['smtp_password'] = pcPaySubstr($text, 0, 500);
    }
    if (array_key_exists('smtp_port', $payload)) {
        $port = (int)($payload['smtp_port'] ?? 587);
        $cfg['smtp_port'] = max(1, min(65535, $port > 0 ? $port : 587));
    }
    if (!in_array($cfg['smtp_secure'] ?? 'starttls', ['starttls', 'ssl', 'none'], true)) $cfg['smtp_secure'] = 'starttls';
    if (array_key_exists('senders', $payload) && is_array($payload['senders'])) {
        $existingById = [];
        foreach ((array)($cfg['senders'] ?? []) as $existingSender) {
            if (is_array($existingSender) && !empty($existingSender['id'])) {
                $existingById[(string)$existingSender['id']] = $existingSender;
            }
        }
        $mergedSenders = [];
        foreach ($payload['senders'] as $item) {
            if (!is_array($item)) continue;
            $sid = trim((string)($item['id'] ?? ''));
            $incomingPw = (string)($item['smtp_password'] ?? '');
            if ($incomingPw === '' || strpos($incomingPw, '••••') === 0) {
                $item['smtp_password'] = (string)($existingById[$sid]['smtp_password'] ?? '');
            }
            $mergedSenders[] = $item;
        }
        $cfg['senders'] = $mergedSenders;
    }
    if (array_key_exists('role_senders', $payload) && is_array($payload['role_senders'])) {
        $cfg['role_senders'] = $payload['role_senders'];
    }
    return pcNormalizeEmailSenders($cfg);
}

function pcPdfEscape($value) {
    $text = (string)($value ?? '');
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($converted !== false) $text = $converted;
    }
    $text = preg_replace('/[^\x20-\x7E]/', '?', $text);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function pcPdfWrap($value, $max = 92) {
    $words = preg_split('/\s+/', trim((string)($value ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    if (!$words) return [''];
    $lines = [];
    $current = '';
    foreach ($words as $word) {
        while (strlen($word) > $max) {
            if ($current !== '') { $lines[] = $current; $current = ''; }
            $lines[] = substr($word, 0, $max);
            $word = substr($word, $max);
        }
        if ($current === '') $current = $word;
        elseif (strlen($current) + 1 + strlen($word) <= $max) $current .= ' ' . $word;
        else { $lines[] = $current; $current = $word; }
    }
    if ($current !== '') $lines[] = $current;
    return $lines;
}

function pcPdfPick(...$values) {
    foreach ($values as $value) {
        if ($value !== null && $value !== '' && $value !== []) return $value;
    }
    return '';
}

function pcPdfNumber($value) {
    if (!is_numeric($value)) return 0.0;
    $parsed = (float)$value;
    return abs($parsed) < 1e300 ? $parsed : 0.0;
}

function pcPdfMoney($value) {
    return 'BDT ' . number_format(max(0, (int)round(pcPdfNumber($value))), 0, '.', ',');
}

function pcEmailValue($order, $keys, $default = '') {
    foreach ((array)$keys as $key) {
        if (array_key_exists($key, $order) && $order[$key] !== null && $order[$key] !== '') return $order[$key];
    }
    return $default;
}

function pcLoadSiteContent($pdo, $dataDir) {
    if (pcV2Enabled('settings')) {
        $v2Content = pcV2Setting($dataDir, 'site_content');
        if (is_array($v2Content)) return $v2Content;
    }
    $content = null;
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'site_content'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['value_json'])) {
                $decoded = json_decode($row['value_json'], true);
                if (is_array($decoded)) $content = $decoded;
            }
        } catch (Exception $e) {}
    }
    if (!is_array($content)) {
        $content = jsonRead(rtrim((string)$dataDir, '/') . '/site_content.json', []);
    }
    return is_array($content) ? $content : [];
}

function pcResolveUploadFile($baseDir, $relUrl) {
    $text = trim((string)$relUrl);
    if (strpos($text, '/uploads/') !== 0) return '';
    $name = substr($text, strlen('/uploads/'));
    if (!pcMediaKeyIsSafe($name)) return '';
    $path = rtrim(pcMediaRoot(), '/') . '/' . $name;
    return is_file($path) ? $path : '';
}

function pcReceiptLogoJpeg($pdo = null, $dataDir = null) {
    $baseDir = pcStorefrontRoot();
    $resolvedDataDir = $dataDir ?: ($baseDir . '/data');
    $content = pcLoadSiteContent($pdo, $resolvedDataDir);
    $branding = is_array($content['branding'] ?? null) ? $content['branding'] : [];

    $receiptPath = pcResolveUploadFile($baseDir, $branding['logo_receipt'] ?? '');
    if ($receiptPath !== '') {
        $data = @file_get_contents($receiptPath);
        if ($data !== false && substr($data, 0, 2) === "\xFF\xD8") return $data;
    }

    $pngPath = pcResolveUploadFile($baseDir, $branding['logo'] ?? '');
    if ($pngPath !== '' && function_exists('imagecreatefrompng') && function_exists('imagejpeg')) {
        $src = @imagecreatefrompng($pngPath);
        if ($src) {
            $sw = max(1, imagesx($src));
            $sh = max(1, imagesy($src));
            $dst = imagecreatetruecolor(460, 214);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefill($dst, 0, 0, $white);
            $scale = min(440 / $sw, 198 / $sh);
            $dw = max(1, (int)round($sw * $scale));
            $dh = max(1, (int)round($sh * $scale));
            imagecopyresampled($dst, $src, (int)round((460 - $dw) / 2), (int)round((214 - $dh) / 2), 0, 0, $dw, $dh, $sw, $sh);
            ob_start();
            imagejpeg($dst, null, 92);
            $jpeg = ob_get_clean();
            imagedestroy($src);
            imagedestroy($dst);
            if ($jpeg !== false && substr($jpeg, 0, 2) === "\xFF\xD8") return $jpeg;
        }
    }

    $path = $baseDir . '/home/images/logo-receipt.jpg';
    if (!is_file($path)) return '';
    $data = @file_get_contents($path);
    return $data === false ? '' : $data;
}

function pcBuildReceiptPdf($order, $trackingUrl, $pdo = null, $dataDir = null) {
    $order = is_array($order) ? $order : [];
    $oid = (string)pcPdfPick(pcEmailValue($order, ['id', 'ref', 'order_id']), 'ORDER');
    $location = pcEmailValue($order, ['location'], []);
    if (is_string($location)) {
        $decoded = json_decode($location, true);
        $location = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($location)) $location = [];
    $loc = function ($keys) use ($location) {
        $values = [];
        foreach ((array)$keys as $key) $values[] = $location[$key] ?? null;
        return pcPdfPick(...$values);
    };

    $village = (string)pcPdfPick($loc(['village', 'place', 'locality']), pcEmailValue($order, ['village', 'village_name', 'local_area']));
    $area = (string)pcPdfPick($loc(['area', 'union']), pcEmailValue($order, ['area', 'area_name', 'union', 'union_name']));
    $thana = (string)pcPdfPick($loc(['thana', 'upazila']), pcEmailValue($order, ['thana', 'thana_name', 'upazila', 'upazila_name']));
    $district = (string)pcPdfPick($loc(['district']), pcEmailValue($order, ['district', 'district_name']));
    $division = (string)pcPdfPick($loc(['division']), pcEmailValue($order, ['division', 'division_name']));
    $addressLine = (string)pcEmailValue($order, ['addressLine', 'address_line', 'house', 'houseNo']);
    $destination = implode(', ', array_filter([$village, $area, $thana, $district, $division], function ($part) { return $part !== ''; }));
    $address = (string)(pcPdfPick(pcEmailValue($order, ['address', 'destination']), $destination) ?: '-');

    $customer = (string)pcPdfPick(pcEmailValue($order, ['customer', 'customer_name', 'name']), 'Customer');
    $phone = (string)pcEmailValue($order, ['phone', 'customer_phone', 'mobile']);
    $email = (string)pcEmailValue($order, ['email', 'customer_email', 'customerEmail']);
    $subtotal = pcPdfNumber(pcEmailValue($order, ['subtotal', 'sub_total', 'products_subtotal']));
    $deliveryFee = pcPdfNumber(pcEmailValue($order, ['deliveryFee', 'delivery_fee', 'deliveryCharge', 'delivery_charge']));
    $discount = pcPdfNumber(pcEmailValue($order, ['discount', 'discount_amount', 'coupon_discount']));
    $total = pcPdfNumber(pcEmailValue($order, ['total', 'grand_total', 'order_total']));
    if (!$total) $total = max(0, $subtotal + $deliveryFee - $discount);
    $discountCode = (string)pcEmailValue($order, ['discountCode', 'discount_code', 'couponCode', 'coupon_code']);
    $deliveryZone = (string)pcPdfPick(pcEmailValue($order, ['deliveryZone', 'delivery_zone', 'zone']), 'Outside Dhaka');
    $placedRaw = (string)pcPdfPick(pcEmailValue($order, ['placedAt', 'placed_at', 'created_at', 'createdAt', 'timestamp']), '-');

    $methodCode = strtolower((string)pcEmailValue($order, ['paymentMethodCode', 'payment_method_code', 'payment_code', 'method']));
    if ($methodCode === '') {
        $methodText = strtolower((string)pcEmailValue($order, ['paymentMethod', 'payment_method']));
        $methodCode = ($methodText === '' || $methodText === 'cod' || strpos($methodText, 'cash') !== false) ? 'cod' : 'online';
    }
    $paymentMethod = (string)pcPdfPick(pcEmailValue($order, ['paymentMethod', 'payment_method']), $methodCode === 'cod' ? 'Cash on Delivery' : 'Online Payment');
    $paymentStatus = strtolower(trim((string)pcPdfPick(pcEmailValue($order, ['paymentStatus', 'payment_status']), '')));
    $isOnlinePayment = $methodCode !== 'cod';
    $isPaidOnline = $isOnlinePayment && $paymentStatus === 'paid';
    if (!$isOnlinePayment) {
        $paymentMethodDisplay = $paymentMethod !== '' ? $paymentMethod : 'Cash on Delivery';
    } elseif (preg_match('/online\s*payment/i', $paymentMethod)) {
        $paymentMethodDisplay = $paymentMethod;
    } else {
        $paymentMethodDisplay = 'Online Payment' . ($paymentMethod !== '' ? ' (' . $paymentMethod . ')' : '');
    }
    $paymentReference = (string)pcPdfPick(pcEmailValue($order, ['paymentReference', 'payment_reference']), $oid);
    $footerPaymentLabel = $isPaidOnline ? 'ONLINE PAYMENT (PAID)' : ($isOnlinePayment ? 'ONLINE PAYMENT' : 'CASH ON DELIVERY');

    $placedDisplay = pcPaySubstr($placedRaw, 0, 25);
    $parsedDate = strtotime(str_replace('Z', '+00:00', $placedRaw));
    if ($parsedDate !== false) $placedDisplay = gmdate('Y-m-d H:i', $parsedDate) . ' UTC';

    $rawItems = pcPdfPick(pcEmailValue($order, ['items', 'order_items', 'orderItems', 'products']), []);
    if (is_string($rawItems)) {
        $decoded = json_decode($rawItems, true);
        $rawItems = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($rawItems)) $rawItems = [];
    $items = [];
    foreach ($rawItems as $rawItem) {
        if (!is_array($rawItem)) continue;
        $variant = (string)pcPdfPick(pcEmailValue($rawItem, ['variantName', 'variant', 'color', 'finish']), 'Standard finish');
        $quantity = pcPdfNumber(pcPdfPick(pcEmailValue($rawItem, ['quantity', 'qty', 'count']), 1));
        if (!$quantity) $quantity = 1.0;
        $items[] = [
            'name' => (string)pcPdfPick(pcEmailValue($rawItem, ['name', 'title', 'product_name', 'productName', 'model', 'id']), 'Timepiece'),
            'price' => pcPdfNumber(pcEmailValue($rawItem, ['price', 'unit_price', 'unitPrice', 'amount'])),
            'quantity' => $quantity,
            'variant' => $variant
        ];
    }
    $itemCount = (int)pcPdfNumber(pcEmailValue($order, ['itemCount', 'item_count', 'items_count']));
    if (!$itemCount) {
        $itemCount = 0;
        foreach ($items as $item) $itemCount += $item['quantity'];
    }

    $blue = '0.08 0.27 1.00';
    $dark = '0.07 0.10 0.16';
    $muted = '0.38 0.43 0.51';
    $ruleColor = '0.87 0.90 0.94';
    $light = '0.94 0.97 1.00';
    $pageWidth = 595;
    $x0 = 44;
    $contentWidth = 507;
    $streams = [];
    $content = '';
    $y = 0.0;
    $logoBytes = pcReceiptLogoJpeg($pdo, $dataDir);

    $number = function ($value) {
        $formatted = rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
        return $formatted === '' ? '0' : $formatted;
    };
    $rect = function ($x, $yPos, $width, $height, $color) use (&$content, $number) {
        $content .= sprintf("q %s rg %s %s %s %s re f Q\n", $color, $number($x), $number($yPos), $number($width), $number($height));
    };
    $rule = function ($x1, $y1, $x2, $y2, $color, $thickness = 0.7) use (&$content, $number) {
        $content .= sprintf("q %s RG %s w %s %s m %s %s l S Q\n", $color, $number($thickness), $number($x1), $number($y1), $number($x2), $number($y2));
    };
    $text = function ($value, $x, $yPos, $size, $color, $bold = false) use (&$content, $number) {
        $content .= sprintf("BT /%s %s Tf %s rg 1 0 0 1 %s %s Tm (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $color, $number($x), $number($yPos), pcPdfEscape($value));
    };
    $rightText = function ($value, $right, $yPos, $size, $color, $bold = false) use ($text) {
        $clean = pcPdfEscape($value);
        $approxWidth = strlen($clean) * $size * ($bold ? 0.56 : 0.51);
        $text($value, $right - $approxWidth, $yPos, $size, $color, $bold);
    };
    $wrapped = function ($value, $x, $yPos, $maxWidth, $size, $color, $bold = false, $maxLines = 5) use ($text) {
        $maxChars = max(12, (int)floor($maxWidth / ($size * 0.52)));
        $chunks = array_slice(pcPdfWrap($value, $maxChars), 0, $maxLines);
        foreach ($chunks as $index => $chunk) $text($chunk, $x, $yPos - $index * ($size + 3), $size, $color, $bold);
        return $yPos - count($chunks) * ($size + 3);
    };
    $footer = function ($pageNumber) use ($rule, $text, $rightText, $x0, $contentWidth, $muted, $ruleColor, $footerPaymentLabel) {
        $rule($x0, 56, $x0 + $contentWidth, 56, $ruleColor, 0.65);
        $text('PORICROMA  |  100% GENUINE  |  ' . $footerPaymentLabel, $x0, 38, 7.5, $muted, true);
        $rightText('PAGE ' . $pageNumber, $x0 + $contentWidth, 38, 7.5, $muted, true);
    };
    $startPage = function ($continued) use (&$streams, &$content, &$y, $rect, $text, $rule, $pageWidth, $blue, $dark, $muted, $light, $oid, $placedDisplay, $logoBytes) {
        if ($content !== '') $streams[] = $content;
        $content = '';
        $rect(0, 716, $pageWidth, 126, $light);
        if ($logoBytes !== '') $content .= "q 122 0 0 57 42 752 cm /Logo Do Q\n";
        else $text('PORICROMA', 42, 776, 22, $blue, true);
        $text($continued ? 'ORDER RECEIPT  /  CONTINUED' : 'ORDER RECEIPT', 337, 804, 15, $blue, true);
        $text('OFFICIAL CUSTOMER COPY', 338, 786, 7.5, $muted, true);
        $text('ORDER REFERENCE', 338, 763, 7, $muted, true);
        $text($oid, 338, 744, 14, $dark, true);
        $text('ORDER DATE', 338, 726, 7, $muted, true);
        $text($placedDisplay, 390, 726, 8, $dark);
        $rule(0, 716, $pageWidth, 716, $blue, 1.4);
        $y = 696.0;
    };
    $requireSpace = function ($height) use (&$y, &$streams, $footer, $startPage) {
        if ($y - $height < 82) {
            $footer(count($streams) + 1);
            $startPage(true);
            return true;
        }
        return false;
    };

    $startPage(false);

    $cardGap = 14;
    $cardWidth = ($contentWidth - $cardGap) / 2;
    $cardTop = 692;
    $cardBottom = 574;
    $rect($x0, $cardBottom, $cardWidth, $cardTop - $cardBottom, '0.98 0.99 1.00');
    $rect($x0 + $cardWidth + $cardGap, $cardBottom, $cardWidth, $cardTop - $cardBottom, '0.98 0.99 1.00');
    $text('CUSTOMER', $x0 + 14, 674, 8, $blue, true);
    $rule($x0 + 14, 663, $x0 + $cardWidth - 14, 663, $ruleColor, 0.6);
    $text($customer, $x0 + 14, 645, 11, $dark, true);
    $text('PHONE', $x0 + 14, 625, 7, $muted, true);
    $text($phone !== '' ? $phone : '-', $x0 + 14, 612, 9, $dark);
    if ($email !== '') {
        $text('EMAIL', $x0 + 14, 594, 7, $muted, true);
        $wrapped($email, $x0 + 14, 581, $cardWidth - 28, 8, $dark, false, 1);
    }
    $deliveryX = $x0 + $cardWidth + $cardGap;
    $text('DELIVER TO', $deliveryX + 14, 674, 8, $blue, true);
    $rule($deliveryX + 14, 663, $deliveryX + $cardWidth - 14, 663, $ruleColor, 0.6);
    $wrapped($destination !== '' ? $destination : $address, $deliveryX + 14, 645, $cardWidth - 28, 8.5, $dark, true, 2);
    $wrapped($addressLine, $deliveryX + 14, 619, $cardWidth - 28, 8, $muted, false, 2);
    $text(strtoupper($deliveryZone) . ' DELIVERY  /  ' . pcPdfMoney($deliveryFee), $deliveryX + 14, 588, 7.5, $blue, true);

    $y = 550.0;
    $text('YOUR ITEMS', $x0, $y, 9, $blue, true);
    $text($itemCount . ' PRODUCT(S)', $x0 + $contentWidth - 88, $y, 7.5, $muted, true);
    $y -= 17;
    $tableHeader = function () use (&$y, $rect, $text, $rightText, $x0, $contentWidth, $muted) {
        $rect($x0, $y - 19, $contentWidth, 24, '0.95 0.97 0.99');
        $text('TIMEPIECE', $x0 + 10, $y - 10, 7, $muted, true);
        $text('QTY', $x0 + $contentWidth - 116, $y - 10, 7, $muted, true);
        $rightText('AMOUNT', $x0 + $contentWidth - 10, $y - 10, 7, $muted, true);
        $y -= 31;
    };
    $tableHeader();
    foreach ($items as $item) {
        $nameLines = array_slice(pcPdfWrap($item['name'], 43), 0, 2);
        $variant = $item['variant'];
        $rowHeight = max(39, 23 + count($nameLines) * 10 + (($variant !== '' && $variant !== 'Standard finish') ? 8 : 0));
        if ($requireSpace($rowHeight + 3)) $tableHeader();
        foreach ($nameLines as $lineIndex => $chunk) $text($chunk, $x0 + 10, $y - 10 - $lineIndex * 10, 8.5, $dark, $lineIndex === 0);
        if ($variant !== '' && $variant !== 'Standard finish') $text($variant, $x0 + 10, $y - 10 - count($nameLines) * 10, 7.2, $muted);
        $qtyText = $item['quantity'] == floor($item['quantity']) ? (string)(int)$item['quantity'] : (string)$item['quantity'];
        $text($qtyText, $x0 + $contentWidth - 116, $y - 12, 8.5, $dark);
        $rightText(pcPdfMoney($item['price'] * $item['quantity']), $x0 + $contentWidth - 10, $y - 12, 8.5, $dark, true);
        $y -= $rowHeight;
        $rule($x0, $y, $x0 + $contentWidth, $y, $ruleColor, 0.45);
        $y -= 3;
    }
    if (!$items) $text('No line items were recorded for this order.', $x0 + 10, $y - 12, 8.5, $muted);

    $requireSpace(160);
    $totalsBottom = $y - 133;
    $totalsX = $x0 + 278;
    $totalsWidth = $contentWidth - 278;
    $rect($x0, $totalsBottom, 263, 126, '0.96 0.98 1.00');
    $text('PAYMENT', $x0 + 14, $totalsBottom + 104, 7, $muted, true);
    $text($paymentMethodDisplay, $x0 + 14, $totalsBottom + 87, strlen($paymentMethodDisplay) > 34 ? 8.8 : 10, $dark, true);
    if ($isPaidOnline) {
        $text('Status: Paid', $x0 + 14, $totalsBottom + 70, 8, '0.10 0.52 0.31', true);
    } else {
        $text($isOnlinePayment ? 'Status: Verification pending' : 'No online payment was taken.', $x0 + 14, $totalsBottom + 70, 8, $muted);
    }
    $text($isOnlinePayment ? 'Ref: ' . $paymentReference : 'Pay when your order arrives.', $x0 + 14, $totalsBottom + 57, 8, $muted);
    $text('Need an update?', $x0 + 14, $totalsBottom + 30, 8, $blue, true);
    $text('Track with this reference at /tracking/', $x0 + 14, $totalsBottom + 16, 7, $muted);
    $rect($totalsX, $totalsBottom, $totalsWidth, 126, '0.94 0.97 1.00');
    $text('ORDER TOTAL', $totalsX + 14, $totalsBottom + 105, 8, $blue, true);
    $text('Products subtotal', $totalsX + 14, $totalsBottom + 83, 8, $muted);
    $rightText(pcPdfMoney($subtotal), $totalsX + $totalsWidth - 14, $totalsBottom + 83, 8, $dark);
    $text('Delivery', $totalsX + 14, $totalsBottom + 66, 8, $muted);
    $rightText(pcPdfMoney($deliveryFee), $totalsX + $totalsWidth - 14, $totalsBottom + 66, 8, $dark);
    $text('Discount' . ($discountCode !== '' ? ' (' . $discountCode . ')' : ''), $totalsX + 14, $totalsBottom + 49, 8, $muted);
    $rightText('-' . pcPdfMoney($discount), $totalsX + $totalsWidth - 14, $totalsBottom + 49, 8, $discount ? '0.10 0.52 0.31' : $muted, (bool)$discount);
    $rule($totalsX + 14, $totalsBottom + 39, $totalsX + $totalsWidth - 14, $totalsBottom + 39, '0.78 0.85 0.93', 0.6);
    $text($isPaidOnline ? 'TOTAL PAID' : 'TOTAL DUE', $totalsX + 14, $totalsBottom + 20, 7, $muted, true);
    $rightText(pcPdfMoney($total), $totalsX + $totalsWidth - 14, $totalsBottom + 17, 13, $blue, true);
    $y = $totalsBottom - 18;
    if ($y > 72) {
        $text('Thank you for choosing Poricroma.', $x0, $y, 9, $dark, true);
        $text('We will contact you if we need to confirm your delivery details.', $x0, $y - 15, 8, $muted);
    }
    $footer(count($streams) + 1);
    $streams[] = $content;

    $pageStartId = 6;
    $streamStartId = $pageStartId + count($streams);
    $pageIds = range($pageStartId, $streamStartId - 1);
    $streamIds = range($streamStartId, $streamStartId + count($streams) - 1);
    $xobjectResources = $logoBytes !== '' ? ' /XObject << /Logo 5 0 R >>' : '';
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [' . implode(' ', array_map(function ($id) { return $id . ' 0 R'; }, $pageIds)) . '] /Count ' . count($streams) . ' >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'
    ];
    if ($logoBytes !== '') {
        $objects[] = '<< /Type /XObject /Subtype /Image /Width 460 /Height 214 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($logoBytes) . " >>\nstream\n" . $logoBytes . 'endstream';
    }
    foreach ($streams as $index => $stream) {
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>' . $xobjectResources . ' >> /Contents ' . $streamIds[$index] . ' 0 R >>';
    }
    foreach ($streams as $stream) {
        $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
    }
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $index => $object) {
        $number = $index + 1;
        $offsets[$number] = strlen($pdf);
        $pdf .= $number . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    for ($number = 1; $number <= count($objects); $number++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
    return $pdf;
}

function pcOrderTrackingUrl($order, $baseUrl = '') {
    $configured = trim((string)getenv('PORICROMA_PUBLIC_BASE_URL'));
    $base = rtrim(trim((string)($baseUrl ?: ($configured ?: 'https://poricroma.store'))), '/');
    $orderId = rawurlencode((string)pcEmailValue($order, ['id', 'ref'], ''));
    return $base . '/tracking/index.html?id=' . $orderId . '&t=' . rawurlencode(pcIssueTrackingToken($order));
}

function pcEmailHeaderSafe($value) {
    return str_replace(["\r", "\n"], ' ', (string)($value ?? ''));
}

function pcSmtpReadResponse($socket) {
    $response = '';
    while (($line = fgets($socket, 4096)) !== false) {
        $response .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break;
    }
    return $response;
}

function pcSmtpCommand($socket, $command, $expected) {
    fwrite($socket, $command . "\r\n");
    $response = pcSmtpReadResponse($socket);
    $code = (int)substr($response, 0, 3);
    if (!in_array($code, (array)$expected, true)) throw new Exception('SMTP command failed: ' . trim($response));
    return $response;
}

function pcSmtpSendMessage($cfg, $to, $headers, $message) {
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $port = (int)($cfg['smtp_port'] ?? 587);
    $secure = strtolower((string)($cfg['smtp_secure'] ?? 'starttls'));
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true]]);
    $socket = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) throw new Exception('SMTP connection failed: ' . $errstr);
    stream_set_timeout($socket, 12);
    pcSmtpReadResponse($socket);
    $hello = gethostname() ?: 'localhost';
    pcSmtpCommand($socket, 'EHLO ' . $hello, [250]);
    if ($secure === 'starttls') {
        pcSmtpCommand($socket, 'STARTTLS', [220]);
        if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new Exception('SMTP STARTTLS failed.');
        pcSmtpCommand($socket, 'EHLO ' . $hello, [250]);
    }
    $user = (string)($cfg['smtp_user'] ?? '');
    if ($user !== '') {
        pcSmtpCommand($socket, 'AUTH LOGIN', [334]);
        pcSmtpCommand($socket, base64_encode($user), [334]);
        pcSmtpCommand($socket, base64_encode((string)($cfg['smtp_password'] ?? '')), [235]);
    }
    pcSmtpCommand($socket, 'MAIL FROM:<' . pcEmailHeaderSafe($cfg['from_email'] ?? '') . '>', [250]);
    pcSmtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
    pcSmtpCommand($socket, 'DATA', [354]);
    fwrite($socket, $headers . "\r\n" . $message . "\r\n.\r\n");
    $response = pcSmtpReadResponse($socket);
    if ((int)substr($response, 0, 3) !== 250) throw new Exception('SMTP send failed: ' . trim($response));
    pcSmtpCommand($socket, 'QUIT', [221]);
    fclose($socket);
}

function pcOrderEmailGreeting($order) {
    $customer = trim((string)pcEmailValue(is_array($order) ? $order : [], ['customer', 'customer_name', 'name']));
    return $customer !== '' ? 'Hi ' . $customer . ',' : 'Hello,';
}

function pcOrderCourierEmailLines($order) {
    $meta = pcNormalizeCodMeta(is_array($order) ? ($order['codMeta'] ?? ($order['cod_meta_json'] ?? [])) : []);
    $lines = [];
    $courier = trim((string)($meta['courier'] ?? ''));
    $awb = trim((string)($meta['awb'] ?? ''));
    $trackingLink = trim((string)($meta['trackingLink'] ?? ''));
    if ($courier !== '') $lines[] = 'Courier: ' . $courier;
    if ($awb !== '') $lines[] = 'Tracking ID: ' . $awb;
    if ($trackingLink !== '' && preg_match('/^https?:\/\//i', $trackingLink)) $lines[] = 'Courier tracking link: ' . $trackingLink;
    return $lines;
}

function pcSendOrderReceiptEmail($order, $pdo, $dataDir, $baseUrl = '', $force = false) {
    $result = ['attempted' => false, 'sent' => false];
    $cfg = pcEmailCfgForRole(pcEmailSettings($pdo, $dataDir), 'customer_order');
    if (empty($cfg['enabled']) || empty($cfg['send_on_order'])) {
        $result['reason'] = 'disabled';
        return $result;
    }
    $to = trim((string)pcEmailValue($order, ['email'], ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $result['reason'] = 'no valid email';
        return $result;
    }
    $oid = (string)pcEmailValue($order, ['id', 'ref'], '');
    $receiptDedupe = 'receipt:' . $oid;
    if (!$force && pcEmailDeliverySent($receiptDedupe, $pdo, $dataDir)) {
        $result['reason'] = 'receipt already sent';
        return $result;
    }
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $from = trim((string)($cfg['from_email'] ?? ''));
    $user = trim((string)($cfg['smtp_user'] ?? ''));
    if ($host === '' || $from === '' || ($user !== '' && (string)($cfg['smtp_password'] ?? '') === '')) {
        $result['reason'] = 'incomplete email configuration';
        return $result;
    }

    $trackingUrl = pcOrderTrackingUrl($order, $cfg['tracking_base_url'] ?? $baseUrl);
    $subjectTemplate = (string)($cfg['receipt_subject'] ?? 'Your Poricroma order is placed - {order_id}');
    $subject = str_replace(['{order_id}', '{store_name}'], [$oid, (string)($cfg['from_name'] ?? 'Poricroma')], $subjectTemplate);
    $custom = trim((string)($cfg['receipt_message'] ?? ''));
    $body = pcOrderEmailGreeting($order) . "\n\nYour Poricroma order " . $oid . " has been placed successfully. We are preparing it now.\n\n";
    if ($custom !== '') $body .= $custom . "\n\n";
    $body .= "Track your order:\n" . $trackingUrl . "\n\nYour PDF receipt is attached to this email.\n\nThank you for shopping with Poricroma.";
    $pdfName = 'Poricroma-receipt-' . $oid . '.pdf';
    $boundary = '----PoricromaBoundary_' . bin2hex(random_bytes(12));
    $headers = 'From: ' . pcEmailHeaderSafe((string)($cfg['from_name'] ?? 'Poricroma')) . ' <' . pcEmailHeaderSafe($from) . ">\r\n"
        . 'To: ' . pcEmailHeaderSafe($to) . "\r\n"
        . 'Subject: ' . pcEmailHeaderSafe($subject) . "\r\n"
        . 'Reply-To: ' . pcEmailHeaderSafe((string)($cfg['reply_to'] ?? '')) . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . 'Content-Type: multipart/mixed; boundary="' . $boundary . '"' . "\r\n";
    $message = '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $body . "\r\n";
    $message .= '--' . $boundary . "\r\nContent-Type: application/pdf; name=\"" . $pdfName . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $pdfName . "\"\r\n\r\n"
        . chunk_split(base64_encode(pcBuildReceiptPdf($order, $trackingUrl, $pdo, $dataDir)), 76, "\r\n") . "\r\n--" . $boundary . "--\r\n";

    $result['attempted'] = true;
    try {
        pcSmtpSendMessage($cfg, $to, $headers, $message);
        $result['sent'] = true;
        $result['trackingUrl'] = $trackingUrl;
        try {
            pcMarkEmailDelivery($order, 'receipt_email', $receiptDedupe, [
                'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid), 'kind' => 'receipt'
            ], $pdo, $dataDir);
        } catch (Exception $e) {}
    } catch (Exception $e) {
        $result['reason'] = 'Email delivery failed.';
        try {
            pcMarkEmailDelivery($order, 'receipt_email', $receiptDedupe, [
                'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid), 'kind' => 'receipt'
            ], $pdo, $dataDir, 'failed', $e->getMessage());
        } catch (Exception $ignored) {}
    }
    return $result;
}

function pcEmailDeliverySent($dedupe, $pdo, $dataDir) {
    foreach (pcLoadReminders($pdo, $dataDir) as $record) {
        if (($record['dedupe_key'] ?? '') !== $dedupe) continue;
        $status = strtolower(trim((string)($record['status'] ?? 'sent')));
        if ($status === 'sent' || $status === '') return true;
    }
    return false;
}

function pcMarkEmailDelivery($order, $template, $dedupe, $context, $pdo, $dataDir, $status = 'sent', $error = '') {
    $records = pcLoadReminders($pdo, $dataDir);
    $now = gmdate('c');
    $record = [
        'id' => 'EMAIL-' . strtoupper(bin2hex(random_bytes(8))),
        'customer_key' => pcCustomerKey(pcNormalizePhone(pcEmailValue($order, ['phone', 'customer_phone'])), $dataDir),
        'channel' => 'email',
        'template' => $template,
        'context' => $context,
        'context_json' => json_encode($context),
        'dedupe_key' => $dedupe,
        'status' => $status,
        'created_at' => $now,
        'sent_at' => $status === 'sent' ? $now : '',
        'error' => substr((string)$error, 0, 300)
    ];
    $found = false;
    foreach ($records as &$existing) {
        if (($existing['dedupe_key'] ?? '') !== $dedupe) continue;
        $existing = $record;
        $found = true;
        break;
    }
    unset($existing);
    if (!$found) $records[] = $record;
    pcSaveReminders($pdo, $dataDir, $records);
}

function pcSendOrderStatusEmail($order, $status, $note = '', $step = null, $pdo = null, $dataDir = '', $baseUrl = '', $confirmedBy = '', $attachPdf = false, $force = false) {
    $result = ['attempted' => false, 'sent' => false];
    $order = is_array($order) ? $order : [];
    $statusKey = strtolower(trim((string)($status ?: pcEmailValue($order, ['status'], 'processing'))));
    if (in_array($statusKey, ['transit', 'handed_over', 'in_transit'], true)) $statusKey = 'in_transit';
    if (in_array($statusKey, ['cancelled', 'canceled'], true)) {
        $result['reason'] = 'cancelled orders do not send email';
        return $result;
    }
    $senderRole = ($attachPdf && $statusKey === 'confirmed') ? 'customer_order' : 'customer_status';
    $cfg = pcEmailCfgForRole(pcEmailSettings($pdo, $dataDir), $senderRole);
    if (empty($cfg['enabled'])) {
        $result['reason'] = 'disabled';
        return $result;
    }
    $to = trim((string)pcEmailValue($order, ['email'], ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $result['reason'] = 'no valid email';
        return $result;
    }
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $from = trim((string)($cfg['from_email'] ?? ''));
    $user = trim((string)($cfg['smtp_user'] ?? ''));
    if ($host === '' || $from === '' || ($user !== '' && (string)($cfg['smtp_password'] ?? '') === '')) {
        $result['reason'] = 'incomplete email configuration';
        return $result;
    }

    $oid = (string)pcEmailValue($order, ['id', 'ref'], '');
    $stepMap = ['processing' => 0, 'confirmed' => 1, 'in_transit' => 2, 'transit' => 2, 'handed_over' => 2, 'delivered' => 3, 'cancelled' => 1, 'canceled' => 1, 'returned' => 3, 'refused' => 3];
    $stepValue = $step === null ? (int)($stepMap[$statusKey] ?? 1) : (int)$step;
    $dedupe = 'order:' . $oid . ':status_email:' . $statusKey . ':' . $stepValue;
    $receiptDedupe = 'receipt:' . $oid;
    $isOnlineConfirmedPdf = (bool)($attachPdf && $statusKey === 'confirmed');
    if (!$force && (pcEmailDeliverySent($dedupe, $pdo, $dataDir) || ($isOnlineConfirmedPdf && pcEmailDeliverySent($receiptDedupe, $pdo, $dataDir)))) {
        $result['reason'] = 'status update already sent';
        return $result;
    }

    $trackingUrl = pcOrderTrackingUrl($order, $cfg['tracking_base_url'] ?? $baseUrl);
    $title = pcOrderStatusTitle($statusKey);
    $noteText = $isOnlineConfirmedPdf ? trim((string)$note) : trim((string)($note ?: pcEmailValue($order, ['delivery_note'])));
    $confirmer = trim((string)($confirmedBy !== '' ? $confirmedBy : (pcEmailValue($order, ['confirmed_by', 'confirmedBy'], '') ?: ($cfg['confirmed_by'] ?? ''))));
    if ($confirmer === '') $confirmer = 'Poricroma Customer Desk';
    $body = pcOrderEmailGreeting($order) . "\n\n";

    if ($statusKey === 'confirmed') {
        $subject = 'Your Poricroma order is confirmed - ' . $oid;
        if ($isOnlineConfirmedPdf) {
            $body .= 'Your online payment has been received, and your order ' . $oid . ' is confirmed by ' . $confirmer . " and now being prepared for courier handoff.\n\n";
            $body .= "Track your order:\n" . $trackingUrl;
            $body .= "\n\nYour PDF receipt is attached to this email.\n\nThank you for shopping with Poricroma.";
        } else {
            $body .= 'Your order ' . $oid . ' has been confirmed by ' . $confirmer . " and is now being prepared for courier handoff.\n\n";
            $body .= "Track your order:\n" . $trackingUrl;
        }
    } elseif ($statusKey === 'in_transit') {
        $subject = 'Your Poricroma order is on the way - ' . $oid;
        $body .= 'Your order ' . $oid . ' has been handed over to the courier.';
        $courierLines = pcOrderCourierEmailLines($order);
        if (!empty($courierLines)) $body .= "\n\n" . implode("\n", $courierLines);
    } elseif ($statusKey === 'delivered') {
        $subject = 'Thank you for your Poricroma order - ' . $oid;
        $body .= 'Your order ' . $oid . " has been delivered. Thank you for shopping with Poricroma.\n\n";
        $body .= "We would love to hear from you. Please leave us a review:\n";
        $body .= "https://www.facebook.com/poricroma/reviews\n\n";
        $body .= "Follow us on Facebook:\nhttps://www.facebook.com/poricroma";
        $extraLinks = $cfg['social_links'] ?? ($cfg['review_links'] ?? null);
        if (is_array($extraLinks)) {
            foreach ($extraLinks as $entry) {
                if (is_array($entry) && !empty($entry['url'])) {
                    $label = trim((string)($entry['label'] ?? 'Social'));
                    $body .= "\n" . $label . ': ' . trim((string)$entry['url']);
                } elseif (is_string($entry) && trim($entry) !== '') {
                    $body .= "\n" . trim($entry);
                }
            }
        } elseif (is_string($extraLinks) && trim($extraLinks) !== '') {
            $body .= "\n" . trim($extraLinks);
        }
    } else {
        $subject = 'Order update - ' . $oid . ' - ' . $title;
        $body .= 'Your Poricroma order ' . $oid . ' is now ' . $title . ".\n\n";
        $body .= "Track your order:\n" . $trackingUrl;
    }
    if ($noteText !== '' && $statusKey !== 'delivered') $body .= "\n\nUpdate: " . $noteText;

    if ($isOnlineConfirmedPdf) {
        $pdfName = 'Poricroma-receipt-' . $oid . '.pdf';
        $boundary = '----PoricromaBoundary_' . bin2hex(random_bytes(12));
        $headers = 'From: ' . pcEmailHeaderSafe((string)($cfg['from_name'] ?? 'Poricroma')) . ' <' . pcEmailHeaderSafe($from) . ">\r\n"
            . 'To: ' . pcEmailHeaderSafe($to) . "\r\n"
            . 'Subject: ' . pcEmailHeaderSafe($subject) . "\r\n"
            . 'Reply-To: ' . pcEmailHeaderSafe((string)($cfg['reply_to'] ?? '')) . "\r\n"
            . "MIME-Version: 1.0\r\n"
            . 'Content-Type: multipart/mixed; boundary="' . $boundary . '"' . "\r\n";
        $payload = '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $body . "\r\n"
            . '--' . $boundary . "\r\nContent-Type: application/pdf; name=\"" . $pdfName . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $pdfName . "\"\r\n\r\n"
            . chunk_split(base64_encode(pcBuildReceiptPdf($order, $trackingUrl, $pdo, $dataDir)), 76, "\r\n") . "\r\n--" . $boundary . "--\r\n";
    } else {
        $headers = 'From: ' . pcEmailHeaderSafe((string)($cfg['from_name'] ?? 'Poricroma')) . ' <' . pcEmailHeaderSafe($from) . ">\r\n"
            . 'To: ' . pcEmailHeaderSafe($to) . "\r\n"
            . 'Subject: ' . pcEmailHeaderSafe($subject) . "\r\n"
            . 'Reply-To: ' . pcEmailHeaderSafe((string)($cfg['reply_to'] ?? '')) . "\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
        $payload = $body;
    }

    $result['attempted'] = true;
    try {
        pcSmtpSendMessage($cfg, $to, $headers, $payload);
        $result['sent'] = true;
        if ($statusKey !== 'in_transit') $result['trackingUrl'] = $trackingUrl;
        try {
            pcMarkEmailDelivery($order, 'order_status_email', $dedupe, [
                'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid),
                'status' => $statusKey, 'step' => $stepValue,
                'attachedPdf' => $isOnlineConfirmedPdf
            ], $pdo, $dataDir);
            if ($isOnlineConfirmedPdf && !pcEmailDeliverySent($receiptDedupe, $pdo, $dataDir)) {
                pcMarkEmailDelivery($order, 'receipt_email', $receiptDedupe, [
                    'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid),
                    'kind' => 'online_confirmed_receipt'
                ], $pdo, $dataDir);
            }
        } catch (Exception $e) {}
    } catch (Exception $e) {
        $result['reason'] = 'Email delivery failed.';
        try {
            pcMarkEmailDelivery($order, 'order_status_email', $dedupe, [
                'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid),
                'status' => $statusKey, 'step' => $stepValue,
            ], $pdo, $dataDir, 'failed', $e->getMessage());
        } catch (Exception $ignored) {}
    }
    return $result;
}

function pcSendAdminNewOrderEmail($order, $pdo, $dataDir, $baseUrl = '', $force = false) {
    $result = ['attempted' => false, 'sent' => false];
    $order = is_array($order) ? $order : [];
    $cfg = pcEmailCfgForRole(pcEmailSettings($pdo, $dataDir), 'admin_order');
    if (empty($cfg['enabled']) || empty($cfg['admin_notify_on_order'])) {
        $result['reason'] = 'disabled';
        return $result;
    }
    $rawTargets = trim((string)($cfg['admin_notify_email'] ?? ''));
    $parts = preg_split('/[,;\s]+/', $rawTargets) ?: [];
    $recipients = [];
    foreach ($parts as $addr) {
        $clean = trim($addr);
        if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            $recipients[] = $clean;
        }
    }
    if (empty($recipients)) {
        $result['reason'] = 'no admin email configured';
        return $result;
    }
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $from = trim((string)($cfg['from_email'] ?? ''));
    $user = trim((string)($cfg['smtp_user'] ?? ''));
    if ($host === '' || $from === '' || ($user !== '' && (string)($cfg['smtp_password'] ?? '') === '')) {
        $result['reason'] = 'incomplete email configuration';
        return $result;
    }

    $oid = (string)pcEmailValue($order, ['id', 'ref'], '');
    $dedupe = 'admin_order:' . $oid;
    if (!$force && pcEmailDeliverySent($dedupe, $pdo, $dataDir)) {
        $result['reason'] = 'admin notification already sent';
        return $result;
    }

    $origin = rtrim((string)($cfg['tracking_base_url'] ?? ($baseUrl ?: 'https://poricroma.store')), '/');
    $trackingUrl = pcOrderTrackingUrl($order, $origin);
    $adminUrl = pcAdminPublicUrl($origin);
    $customer = trim((string)pcEmailValue($order, ['customer', 'customer_name'], 'Guest'));
    $phone = trim((string)pcEmailValue($order, ['phone', 'customer_phone'], ''));
    $email = trim((string)pcEmailValue($order, ['email'], '')) ?: 'Not provided';
    $zone = trim((string)pcEmailValue($order, ['deliveryZone', 'delivery_zone'], '')) ?: 'N/A';
    $destination = trim((string)pcEmailValue($order, ['destination'], ''));
    $address = trim((string)pcEmailValue($order, ['address'], ''));
    $addrParts = array_values(array_filter([$destination, $address], function ($v) { return $v !== ''; }));
    $fullAddress = !empty($addrParts) ? implode(' — ', $addrParts) : 'N/A';
    $paymentMethod = trim((string)pcEmailValue($order, ['paymentMethod', 'payment_method'], 'Cash on Delivery'));
    $paymentStatus = strtolower(trim((string)pcEmailValue($order, ['payment_status'], '')));
    $statusTitle = pcOrderStatusTitle((string)pcEmailValue($order, ['status'], 'processing'));
    $subtotal = (float)pcEmailValue($order, ['subtotal'], 0);
    $deliveryFee = (float)pcEmailValue($order, ['deliveryFee', 'delivery_fee'], 0);
    $discount = (float)pcEmailValue($order, ['discount'], 0);
    $total = (float)pcEmailValue($order, ['total'], 0);

    $itemLines = [];
    foreach ((array)($order['items'] ?? []) as $item) {
        if (!is_array($item)) continue;
        $name = trim((string)($item['name'] ?? 'Watch'));
        $variant = trim((string)($item['variantName'] ?? ($item['color'] ?? ($item['finish'] ?? ($item['variant'] ?? '')))));
        $qty = (int)($item['quantity'] ?? ($item['qty'] ?? 1));
        $price = (float)($item['price'] ?? 0);
        $lineTotal = number_format((int)round($qty * $price));
        $label = $variant !== '' ? ($name . ' (' . $variant . ')') : $name;
        $itemLines[] = '- ' . $label . ' x' . $qty . ' = BDT ' . $lineTotal;
    }
    if (empty($itemLines)) $itemLines[] = '- (No item details)';

    $totalFmt = number_format((int)round($total));
    $subject = '[Poricroma] New Order Placed - ' . $oid . ' (BDT ' . $totalFmt . ')';
    $lines = [
        'New order placed on Poricroma.',
        '',
        'Order ID: ' . $oid,
        'Order Status: ' . $statusTitle,
        'Payment: ' . $paymentMethod . ($paymentStatus !== '' ? ' (' . strtoupper($paymentStatus) . ')' : ''),
        'Customer: ' . $customer,
        'Phone: ' . ($phone !== '' ? $phone : 'N/A'),
        'Email: ' . $email,
        'Delivery Zone: ' . $zone,
        'Address: ' . $fullAddress,
        '',
        'Items:',
    ];
    foreach ($itemLines as $l) $lines[] = $l;
    $lines[] = '';
    $lines[] = 'Subtotal: BDT ' . number_format((int)round($subtotal));
    $lines[] = 'Delivery Fee: BDT ' . number_format((int)round($deliveryFee));
    if ($discount > 0) $lines[] = 'Discount: -BDT ' . number_format((int)round($discount));
    $lines[] = 'Total: BDT ' . $totalFmt;
    $lines[] = '';
    $lines[] = 'Admin Panel: ' . $adminUrl;
    $lines[] = 'Customer Tracking: ' . $trackingUrl;
    $body = implode("\n", $lines);

    $sentTo = [];
    foreach ($recipients as $to) {
        $headers = 'From: ' . pcEmailHeaderSafe((string)($cfg['from_name'] ?? 'Poricroma')) . ' <' . pcEmailHeaderSafe($from) . ">\r\n"
            . 'To: ' . pcEmailHeaderSafe($to) . "\r\n"
            . 'Subject: ' . pcEmailHeaderSafe($subject) . "\r\n"
            . 'Reply-To: ' . pcEmailHeaderSafe((string)($cfg['reply_to'] ?? '')) . "\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
        $result['attempted'] = true;
        try {
            pcSmtpSendMessage($cfg, $to, $headers, $body);
            $sentTo[] = $to;
        } catch (Exception $e) {}
    }

    if (!empty($sentTo)) {
        $result['sent'] = true;
        $result['recipients'] = $sentTo;
        try {
            pcMarkEmailDelivery($order, 'admin_order_email', $dedupe, [
                'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid), 'recipients' => $sentTo
            ], $pdo, $dataDir);
        } catch (Exception $e) {}
    } else {
        $result['reason'] = 'Email delivery failed.';
        try {
            pcMarkEmailDelivery($order, 'admin_order_email', $dedupe, [
                'orderId' => $oid, 'ref' => pcEmailValue($order, ['ref'], $oid), 'recipients' => []
            ], $pdo, $dataDir, 'failed', 'All admin recipients failed.');
        } catch (Exception $ignored) {}
    }
    return $result;
}

function pcPayMethod($value) {
    $raw = trim(strtolower((string)$value));
    $raw = preg_replace('/[^a-z0-9]+/', '_', $raw);
    $raw = trim($raw, '_');
    $map = [
        'bkash' => 'bkash_personal', 'bkash_personal' => 'bkash_personal', 'bkash_manual' => 'bkash_personal',
        'nagad' => 'nagad_personal', 'nagad_personal' => 'nagad_personal', 'nagad_manual' => 'nagad_personal',
        'card' => 'gateway_card', 'visa' => 'gateway_card', 'online' => 'online_payment',
        'online_payment' => 'online_payment', 'gateway' => 'gateway_card', 'gateway_card' => 'gateway_card',
        'gateway_bkash' => 'gateway_bkash', 'gateway_nagad' => 'gateway_nagad',
        'zinipay' => 'zinipay', 'gateway_online' => 'gateway_online',
        'sandbox' => 'sandbox', 'test' => 'sandbox', 'demo' => 'sandbox'
    ];
    return $map[$raw] ?? 'gateway_card';
}

function pcPayMethodLabel($method) {
    $labels = [
        'online_payment' => 'Online Payment',
        'zinipay' => 'Online Payment (ZiniPay)',
        'gateway_online' => 'Online Payment (ZiniPay)',
        'bkash_personal' => 'bKash (Personal)', 'nagad_personal' => 'Nagad (Personal)',
        'gateway_card' => 'Card via Poricroma Pay', 'gateway_bkash' => 'bKash via Poricroma Pay',
        'gateway_nagad' => 'Nagad via Poricroma Pay', 'sandbox' => 'Poricroma Pay Sandbox'
    ];
    return $labels[$method] ?? $method;
}

function pcPayLoad($pdo, $file, $table) {
    if ($table === 'payments' && pcV2Enabled('payments')) {
        $v2Payments = pcV2LoadPayments($dataDir ?? pcDataRoot());
        if ($v2Payments !== null) return $v2Payments;
    }
    if ($table === 'orders' && pcV2Enabled('orders')) {
        $v2Orders = pcV2LoadOrders($dataDir ?? pcDataRoot());
        if ($v2Orders !== null) return $v2Orders;
    }
    $records = jsonRead($file, []);
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT * FROM $table ORDER BY rowid DESC")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                foreach ($rows as &$row) {
                    foreach (['items', 'timeline', 'meta', 'callback'] as $field) {
                        $key = $field . '_json';
                        if (array_key_exists($key, $row)) $row[$field] = json_decode($row[$key] ?? '{}', true) ?: [];
                    }
                }
                $records = $rows;
            }
        } catch (Exception $e) {}
    }
    if (!is_array($records)) $records = [];
    foreach ($records as &$record) {
        if (!is_array($record)) $record = [];
        foreach (['meta', 'callback'] as $field) {
            if (!isset($record[$field])) $record[$field] = [];
            if (!is_array($record[$field])) $record[$field] = [];
        }
        if (!isset($record['timeline'])) $record['timeline'] = [];
    }
    return $records;
}

function pcPaySavePayments($pdo, $file, $payments) {
    jsonWrite($file, $payments);
    pcV2RebuildPayments(dirname((string)$file), $payments);
    if (!$pdo) return;
    try {
        $stmt = $pdo->prepare("INSERT OR REPLACE INTO payments (id, order_id, method, provider, amount, currency, status, trx_id, sender_number, receiver_number, gateway_reference, reference, checkout_url, note, verified_at, verified_by, callback_json, meta_json, timeline_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($payments as $p) {
            $stmt->execute([
                $p['id'] ?? '', $p['order_id'] ?? '', $p['method'] ?? '', $p['provider'] ?? '',
                (float)($p['amount'] ?? 0), $p['currency'] ?? 'BDT', $p['status'] ?? 'pending_verification',
                $p['trx_id'] ?? '', $p['sender_number'] ?? '', $p['receiver_number'] ?? '',
                $p['gateway_reference'] ?? '', $p['reference'] ?? '', $p['checkout_url'] ?? '', $p['note'] ?? '',
                $p['verified_at'] ?? '', $p['verified_by'] ?? '', json_encode($p['callback'] ?? []),
                json_encode($p['meta'] ?? []), json_encode($p['timeline'] ?? []),
                $p['created_at'] ?? date('c')
            ]);
        }
    } catch (Exception $e) {}
}

function pcPaySaveOrders($pdo, $file, $orders, $orderId = null) {
    jsonWrite($file, $orders);
    pcV2RebuildOrders(dirname((string)$file), $orders);
    if (!$pdo) return;
    try {
        $targets = $orderId ? array_filter($orders, function($o) use ($orderId) { return strtoupper((string)($o['id'] ?? '')) === strtoupper($orderId); }) : $orders;
        $stmt = $pdo->prepare("UPDATE orders SET status = ?, step = ?, payment_status = ?, payment_reference = ?, payment_method = ?, delivery_note = ?, timeline_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?");
        foreach ($targets as $o) {
            $stmt->execute([
                $o['status'] ?? 'processing', (int)($o['step'] ?? 0), $o['payment_status'] ?? 'unpaid',
                $o['payment_reference'] ?? '', $o['payment_method'] ?? 'Cash on Delivery', $o['delivery_note'] ?? '',
                json_encode($o['timeline'] ?? []), strtoupper((string)($o['id'] ?? ''))
            ]);
        }
    } catch (Exception $e) {}
}

function pcRequestPaymentDraftToken() {
    $sources = [$_GET['t'] ?? null, $_GET['token'] ?? null, $_SERVER['HTTP_X_PORICROMA_DRAFT_TOKEN'] ?? null];
    foreach ($sources as $value) {
        $text = trim((string)($value ?? ''));
        if ($text !== '') return $text;
    }
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    if (is_array($headers)) {
        foreach ($headers as $key => $value) {
            if (strtolower((string)$key) === 'x-poricroma-draft-token') {
                $text = trim((string)$value);
                if ($text !== '') return $text;
            }
        }
    }
    return '';
}

function pcPaymentDraftFile($dataDir) {
    return $dataDir . '/payment_drafts.json';
}

function pcPaymentDraftTtlSeconds() {
    return 30 * 86400;
}

function pcNormalizePaymentDraft($record) {
    if (!is_array($record)) return null;
    $data = $record['data'] ?? null;
    if (!is_array($data)) {
        $encoded = $record['data_json'] ?? '';
        $decoded = is_string($encoded) ? json_decode($encoded, true) : $encoded;
        $data = is_array($decoded) ? $decoded : [];
    }
    return [
        'id' => (string)($record['id'] ?? ''),
        'token_hash' => (string)($record['token_hash'] ?? ''),
        'data' => $data,
        'status' => (string)($record['status'] ?? 'active') === 'consumed' ? 'consumed' : 'active',
        'created_at' => (string)($record['created_at'] ?? gmdate('c')),
        'expires_at' => (string)($record['expires_at'] ?? gmdate('c', time() + pcPaymentDraftTtlSeconds())),
        'consumed_at' => (string)($record['consumed_at'] ?? ''),
        'payment_id' => (string)($record['payment_id'] ?? '')
    ];
}

function pcLoadPaymentDrafts($pdo, $dataDir) {
    $drafts = [];
    foreach (jsonRead(pcPaymentDraftFile($dataDir), []) as $row) {
        $draft = pcNormalizePaymentDraft($row);
        if ($draft && $draft['id'] !== '') $drafts[strtoupper($draft['id'])] = $draft;
    }
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT * FROM payment_drafts")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $draft = pcNormalizePaymentDraft($row);
                if ($draft && $draft['id'] !== '') $drafts[strtoupper($draft['id'])] = $draft;
            }
        } catch (Exception $e) {}
    }
    return array_values($drafts);
}

function pcSavePaymentDrafts($pdo, $dataDir, $drafts) {
    $nowTs = time();
    $mirror = [];
    foreach ($drafts as $row) {
        $draft = pcNormalizePaymentDraft($row);
        if (!$draft || $draft['id'] === '') continue;
        $expTs = strtotime($draft['expires_at']);
        if ($draft['status'] !== 'active' && $expTs !== false && $expTs < $nowTs - 86400) continue;
        if ($expTs !== false && $expTs < $nowTs - 86400) continue;
        $mirror[] = [
            'id' => $draft['id'], 'token_hash' => $draft['token_hash'],
            'data_json' => json_encode($draft['data'], JSON_UNESCAPED_UNICODE),
            'status' => $draft['status'], 'created_at' => $draft['created_at'],
            'expires_at' => $draft['expires_at'], 'consumed_at' => $draft['consumed_at'],
            'payment_id' => $draft['payment_id']
        ];
    }
    jsonWrite(pcPaymentDraftFile($dataDir), $mirror);
    if (!$pdo) return;
    $ownsTx = pcBeginImmediate($pdo);
    try {
        $pdo->exec('DELETE FROM payment_drafts');
        $stmt = $pdo->prepare("INSERT INTO payment_drafts (id, token_hash, data_json, status, created_at, expires_at, consumed_at, payment_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($mirror as $row) {
            $stmt->execute([$row['id'], $row['token_hash'], $row['data_json'], $row['status'],
                $row['created_at'], $row['expires_at'], $row['consumed_at'], $row['payment_id']]);
        }
        if ($ownsTx && pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
    } catch (Exception $e) {
        if ($ownsTx && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
    }
}

function pcCreatePaymentDraft($pdo, $dataDir, $orderData) {
    $lock = @fopen($dataDir . '/.payment-drafts.lock', 'c+');
    if ($lock) @flock($lock, LOCK_EX);
    $drafts = pcLoadPaymentDrafts($pdo, $dataDir);
    $id = 'DRF-' . strtoupper(bin2hex(random_bytes(10)));
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = gmdate('c');
    $draft = pcNormalizePaymentDraft([
        'id' => $id, 'token_hash' => hash('sha256', $token), 'data' => is_array($orderData) ? $orderData : [],
        'status' => 'active', 'created_at' => $now,
        'expires_at' => gmdate('c', time() + pcPaymentDraftTtlSeconds())
    ]);
    $drafts[] = $draft;
    pcSavePaymentDrafts($pdo, $dataDir, $drafts);
    if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    return ['id' => $id, 'token' => $token, 'token_hash' => $draft['token_hash'], 'expires_at' => $draft['expires_at']];
}

function pcFindPaymentDraft($pdo, $dataDir, $id) {
    $id = strtoupper(trim((string)$id));
    if ($id === '') return null;
    foreach (pcLoadPaymentDrafts($pdo, $dataDir) as $draft) {
        if (strtoupper($draft['id']) === $id) return $draft;
    }
    return null;
}

function pcPaymentDraftUsable($draft) {
    if (!is_array($draft) || $draft['status'] !== 'active' || $draft['token_hash'] === '') return false;
    $expires = strtotime($draft['expires_at']);
    return $expires !== false && $expires > time();
}

function pcReadPaymentDraft($pdo, $dataDir, $id, $token) {
    $draft = pcFindPaymentDraft($pdo, $dataDir, $id);
    if (!$draft || trim((string)$token) === '') return null;
    if (!hash_equals($draft['token_hash'], hash('sha256', trim((string)$token)))) return null;
    return pcPaymentDraftUsable($draft) ? $draft : null;
}

function pcConsumePaymentDraft($pdo, $dataDir, $id, $paymentId = '') {
    $drafts = pcLoadPaymentDrafts($pdo, $dataDir);
    $changed = false;
    foreach ($drafts as &$draft) {
        if (strtoupper($draft['id']) !== strtoupper(trim((string)$id))) continue;
        $draft['status'] = 'consumed';
        $draft['consumed_at'] = gmdate('c');
        $draft['payment_id'] = (string)$paymentId;
        $changed = true;
        break;
    }
    unset($draft);
    if ($changed) pcSavePaymentDrafts($pdo, $dataDir, $drafts);
    return $changed;
}

function pcPaymentOrderSummary($orderData) {
    $source = is_array($orderData) ? $orderData : [];
    $summary = [];
    foreach (['id', 'ref', 'order_id', 'orderId', 'total', 'amount', 'subtotal', 'deliveryFee', 'delivery_fee', 'discount', 'currency', 'source'] as $key) {
        if (array_key_exists($key, $source) && !is_array($source[$key])) $summary[$key] = $source[$key];
    }
    $items = [];
    foreach (($source['items'] ?? []) as $item) {
        if (!is_array($item)) continue;
        $clean = [];
        foreach (['id', 'sku', 'productId', 'variantId', 'quantity', 'qty'] as $key) {
            if (array_key_exists($key, $item) && !is_array($item[$key])) $clean[$key] = $item[$key];
        }
        if ($clean) $items[] = $clean;
    }
    $summary['items'] = $items;
    return $summary;
}

function pcActivePaymentDraftSummaries($pdo, $dataDir) {
    $summaries = [];
    foreach (pcLoadPaymentDrafts($pdo, $dataDir) as $draft) {
        if (!pcPaymentDraftUsable($draft)) continue;
        $data = $draft['data'];
        $orderId = $data['id'] ?? ($data['orderId'] ?? ($data['order_id'] ?? ($data['ref'] ?? '')));
        $summary = [
            'id' => $draft['id'], 'created_at' => $draft['created_at'], 'expires_at' => $draft['expires_at'],
            'order_id' => $orderId ?: '', 'ref' => $data['ref'] ?? ($orderId ?: '')
        ];
        foreach (['paymentMethod', 'payment_method', 'method'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '') { $summary['method'] = $data[$key]; break; }
        }
        foreach (['total', 'amount'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) { $summary['amount'] = (float)$data[$key]; break; }
        }
        $summaries[] = $summary;
    }
    return $summaries;
}

function pcPaySign($payload, $secret) {
    if (!$secret) return '';
    ksort($payload);
    return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (string)$secret);
}

function pcPayValidSig($payload, $signature, $secrets) {
    if (!$signature) return false;
    foreach ($secrets as $secret) {
        if (!$secret) continue;
        if (hash_equals(pcPaySign($payload, $secret), strtolower((string)$signature))) return true;
    }
    return false;
}

function pcNormalizeTrxId($value) {
    return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)($value ?? '')), 0, 40));
}

function pcPaymentTransitionAllowed($current, $target) {
    $current = strtolower(trim((string)$current));
    $target = strtolower(trim((string)$target));
    if ($current === '' || $current === $target) return true;
    $transitions = [
        'pending' => ['paid', 'rejected', 'failed', 'pending_verification', 'amount_mismatch', 'awaiting_payment', 'awaiting_details'],
        'awaiting_payment' => ['paid', 'rejected', 'failed', 'pending_verification', 'amount_mismatch', 'awaiting_details'],
        'awaiting_details' => ['paid', 'rejected', 'failed', 'pending_verification', 'amount_mismatch', 'awaiting_payment'],
        'failed' => ['paid', 'rejected', 'pending_verification', 'amount_mismatch'],
        'pending_verification' => ['paid', 'rejected', 'failed', 'amount_mismatch'],
        'amount_mismatch' => ['paid', 'rejected', 'failed', 'pending_verification']
    ];
    return in_array($target, $transitions[$current] ?? [], true);
}

function pcPaymentSecret() {
    $path = pcStorefrontRoot() . '/data/.customer_key_secret';
    $secret = @file_get_contents($path);
    if ($secret !== false && trim($secret) !== '') return trim($secret);
    $secret = bin2hex(random_bytes(32));
    @file_put_contents($path, $secret, LOCK_EX);
    @chmod($path, 0600);
    return $secret;
}

function pcB64UrlEncode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function pcB64UrlDecode($text) {
    return base64_decode(strtr((string)$text, '-_', '+/') . str_repeat('=', (4 - strlen((string)$text) % 4) % 4), true);
}

function pcIssuePaymentToken($payment, $ttl = 86400) {
    $now = time();
    $payload = [
        'pid' => (string)($payment['id'] ?? ''),
        'oid' => (string)($payment['order_id'] ?? ''),
        'amt' => round((float)($payment['amount'] ?? 0), 2),
        'iat' => $now,
        'exp' => $now + (int)$ttl,
        'n' => bin2hex(random_bytes(6))
    ];
    $body = pcB64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = pcB64UrlEncode(hash_hmac('sha256', $body, pcPaymentSecret(), true));
    return $body . '.' . $sig;
}

function pcVerifyPaymentToken($token, $payment) {
    $parts = explode('.', (string)$token, 2);
    if (count($parts) !== 2) return false;
    [$body, $sig] = $parts;
    $expected = pcB64UrlEncode(hash_hmac('sha256', $body, pcPaymentSecret(), true));
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(pcB64UrlDecode($body) ?: '', true);
    if (!is_array($payload)) return false;
    if ((int)($payload['exp'] ?? 0) <= time()) return false;
    if ((string)($payload['pid'] ?? '') !== (string)($payment['id'] ?? '')) return false;
    if ((string)($payload['oid'] ?? '') !== (string)($payment['order_id'] ?? '')) return false;
    if (round((float)($payload['amt'] ?? 0), 2) !== round((float)($payment['amount'] ?? 0), 2)) return false;
    $meta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    if (!empty($meta['session_token_hash']) && !hash_equals((string)$meta['session_token_hash'], hash('sha256', (string)$token))) return false;
    return true;
}

function pcPaymentSessionRequired($payment) {
    $meta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    return !empty($meta['require_session_token']);
}

function pcRequestPaymentToken($payload = null) {
    $values = [
        $_SERVER['HTTP_X_PORICROMA_PAYMENT_TOKEN'] ?? '',
        is_array($payload) ? ($payload['sessionToken'] ?? '') : '',
        is_array($payload) ? ($payload['session_token'] ?? '') : '',
        $_GET['session'] ?? '',
        $_GET['session_token'] ?? '',
        $_GET['ptoken'] ?? ''
    ];
    foreach ($values as $value) {
        $text = trim((string)$value);
        if ($text !== '') return $text;
    }
    return '';
}

function pcPaymentSessionOk($payment, $token) {
    if (!pcPaymentSessionRequired($payment)) return true;
    return pcVerifyPaymentToken($token, $payment);
}

function pcCollectProviderValues($node, $keys) {
    $found = [];
    $wanted = array_map('strtolower', $keys);
    $walk = function ($value) use (&$walk, &$found, $wanted) {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (in_array(strtolower((string)$key), $wanted, true) && $item !== null && $item !== '') {
                    $found[strtolower((string)$key)][] = trim((string)$item);
                }
                $walk($item);
            }
        }
    };
    $walk($node);
    return $found;
}

function pcProviderResultMatchesPayment($result, $payment, $requireAmount = true) {
    $values = pcCollectProviderValues($result, ['val_id', 'invoice_id', 'reference', 'gateway_reference', 'trx_id', 'transaction_id', 'payment_id', 'order_id', 'amount', 'currency', 'id', 'smsRef']);
    $identifiers = [];
    foreach (['val_id', 'invoice_id', 'reference', 'gateway_reference', 'trx_id', 'transaction_id', 'payment_id', 'id', 'smsRef'] as $key) {
        foreach ($values[$key] ?? [] as $value) $identifiers[] = strtoupper($value);
    }
    $expected = array_filter([
        strtoupper((string)($payment['gateway_reference'] ?? '')),
        strtoupper((string)($payment['id'] ?? '')),
        strtoupper((string)($payment['reference'] ?? ''))
    ], function ($v) { return $v !== ''; });
    if (!array_intersect($identifiers, $expected)) return [false, 'Provider result does not belong to this payment.'];
    foreach ($values['order_id'] ?? [] as $value) {
        if (strtoupper($value) !== strtoupper((string)($payment['order_id'] ?? ''))) return [false, 'Provider order reference does not match.'];
    }
    foreach ($values['currency'] ?? [] as $currency) {
        if (strtoupper(trim((string)$currency)) !== 'BDT') return [false, 'Provider currency does not match BDT.'];
    }
    $sawAmount = false;
    foreach ($values['amount'] ?? [] as $value) {
        if (is_numeric($value)) {
            $sawAmount = true;
            if (abs((float)$value - (float)($payment['amount'] ?? 0)) > 1) return [false, 'Provider amount does not match the order.'];
        }
    }
    if ($requireAmount && !$sawAmount) return [false, 'Provider result is missing the payment amount.'];
    return [true, ''];
}

function pcProviderEventId($raw, $headers, $payload, $provider) {
    $explicit = '';
    foreach (['x-poricroma-event-id', 'x-zinipay-event-id', 'x-gateway-event-id', 'x-event-id'] as $header) {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        if (!empty($_SERVER[$key])) { $explicit = trim((string)$_SERVER[$key]); break; }
    }
    if ($explicit === '' && is_array($payload)) {
        foreach (['event_id', 'id', 'val_id', 'invoice_id', 'smsRef'] as $key) {
            if (!empty($payload[$key])) { $explicit = trim((string)$payload[$key]); break; }
            if (!empty($payload['metadata'][$key])) { $explicit = trim((string)$payload['metadata'][$key]); break; }
        }
    }
    $digest = $explicit !== '' ? $explicit : hash('sha256', $raw ?: '');
    return $provider . ':' . substr($digest, 0, 200);
}

function pcRequestSourceIp() {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $forwarded = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
    if ($forwarded !== '' && pcPeerTrusted($remote)) return substr($forwarded, 0, 80);
    return substr($remote ?: 'unknown', 0, 80);
}

function pcRequestCorrelationId() {
    foreach (['HTTP_X_REQUEST_ID', 'HTTP_X_CORRELATION_ID'] as $name) {
        $value = trim((string)($_SERVER[$name] ?? ''));
        if ($value !== '') return substr($value, 0, 80);
    }
    return bin2hex(random_bytes(8));
}

function pcSecurityContext() {
    return ['source_ip' => pcRequestSourceIp(), 'correlation_id' => pcRequestCorrelationId()];
}

function pcRecordSecurityEvent($dataDir, $action, $reason, $route, $detail = []) {
    $events = jsonRead($dataDir . '/security_events.json', []);
    array_unshift($events, [
        'timestamp' => date('c'), 'action' => substr((string)$action, 0, 80),
        'reason' => substr((string)$reason, 0, 80), 'route' => substr((string)$route, 0, 180),
        'detail' => array_merge(pcSecurityContext(), is_array($detail) ? $detail : [])
    ]);
    jsonWrite($dataDir . '/security_events.json', array_slice($events, 0, 500));
}

function pcCspPolicy($nonce = '') {
    $scriptSource = $nonce !== '' ? "'nonce-" . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$nonce) . "'" : "'unsafe-inline'";
    return "default-src 'self'; script-src 'self' $scriptSource 'strict-dynamic'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; "
        . "worker-src 'self' blob:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; "
        . "object-src 'none'; report-uri /api/security/csp-report";
}

function pcSendApiError($code, $message, $status = 400, $retryable = false) {
    http_response_code($status);
    echo json_encode(['success' => false, 'error_code' => $code, 'error' => $message, 'retryable' => (bool)$retryable]);
}

function pcSendBodyError($error) {
    $code = in_array((string)$error, ['BODY_TOO_LARGE', 'INVALID_JSON', 'INVALID_REQUEST_SIZE'], true) ? (string)$error : 'INVALID_JSON';
    pcSendApiError(
        $code,
        $code === 'BODY_TOO_LARGE' ? 'Request body is too large.' : ($code === 'INVALID_REQUEST_SIZE' ? 'Invalid request size.' : 'Request body is not valid JSON.'),
        $code === 'BODY_TOO_LARGE' ? 413 : 400
    );
}

function pcRateLimit($dataDir, $routeClass, $limit = 300, $window = 60, $identity = '') {
    $ip = pcRequestSourceIp();
    $bucketIdentity = $identity !== ''
        ? 'identity:' . hash_hmac('sha256', (string)$identity, pcPaymentSecret())
        : $ip;
    $key = $routeClass . ':' . $bucketIdentity;
    $file = $dataDir . '/rate_limits.json';
    $lock = @fopen($dataDir . '/.rate-limits.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) fclose($lock);
        pcSendApiError('RATE_LIMIT_UNAVAILABLE', 'Request protection is temporarily unavailable.', 503, true);
        return false;
    }
    $buckets = jsonRead($file, []);
    $now = time();
    $bucket = $buckets[$key] ?? null;
    if (!is_array($bucket) || ($now - (int)($bucket['start'] ?? 0)) >= $window) {
        $bucket = ['start' => $now, 'count' => 0];
    }
    $bucket['count'] = (int)$bucket['count'] + 1;
    $buckets[$key] = $bucket;
    foreach ($buckets as $k => $v) {
        if ($now - (int)($v['start'] ?? 0) >= $window * 2) unset($buckets[$k]);
    }
    $written = jsonWrite($file, $buckets);
    flock($lock, LOCK_UN);
    fclose($lock);
    if ($written === false) {
        pcSendApiError('RATE_LIMIT_UNAVAILABLE', 'Request protection is temporarily unavailable.', 503, true);
        return false;
    }
    if ((int)$bucket['count'] > $limit) {
        header('Retry-After: ' . max(1, $window - ($now - (int)$bucket['start'])));
        pcSendApiError('RATE_LIMITED', 'Too many requests. Please try again shortly.', 429, true);
        return false;
    }
    return true;
}

function pcParseHostAuthority($host) {
    $raw = strtolower(rtrim(trim((string)$host), '.'));
    if ($raw === '' || preg_match('/[\/\s?@]/', $raw)) return null;
    if ($raw[0] === '[') {
        if (!preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $raw, $parts)) return null;
        if (!filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return null;
        $port = isset($parts[2]) && $parts[2] !== '' ? (int)$parts[2] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) return null;
        return ['name' => $parts[1], 'authority' => $raw, 'port' => $port];
    }
    if (substr_count($raw, ':') > 1) return null;
    $name = $raw;
    $port = null;
    if (preg_match('/^([^:]+):(\d+)$/', $raw, $parts)) {
        $name = $parts[1];
        $port = (int)$parts[2];
        if ($port < 1 || $port > 65535) return null;
    } elseif (strpos($raw, ':') !== false) {
        return null;
    }
    if ($name === '' || strpos($name, ':') !== false) return null;
    return ['name' => $name, 'authority' => $port !== null ? $name . ':' . $port : $name, 'port' => $port];
}

function pcAllowedHosts() {
    $hosts = ['localhost', '127.0.0.1', '::1', 'poricroma.mahmudul.online', 'demo.poricroma.store',
              'poricroma.com', 'www.poricroma.com', 'poricroma.store', 'www.poricroma.store'];
    if (pcAdminHostConfigured()) $hosts[] = pcAdminHostName();
    foreach (explode(',', (string)(getenv('PORICROMA_ALLOWED_HOSTS') ?: '')) as $entry) {
        $entry = strtolower(trim($entry));
        if ($entry !== '') $hosts[] = $entry;
    }
    $serverAddress = strtolower(trim((string)($_SERVER['SERVER_ADDR'] ?? '')));
    if ($serverAddress !== '' && filter_var($serverAddress, FILTER_VALIDATE_IP) &&
        filter_var($serverAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        $hosts[] = $serverAddress;
    }
    return array_values(array_unique($hosts));
}

function pcHostAllowed($host) {
    $host = strtolower(rtrim(trim((string)$host), '.'));
    $host = trim($host, '[]');
    if ($host === '') return false;
    return in_array($host, pcAllowedHosts(), true);
}

function pcUrlHostIsLocal($host) {
    $host = strtolower(trim((string)$host));
    if ($host === '') return false;
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
    if ($host === 'localhost' || substr($host, -10) === '.localhost') return true;
    foreach (['.local', '.lan', '.internal', '.home.arpa'] as $suffix) {
        if (substr($host, -strlen($suffix)) === $suffix) return true;
    }
    return false;
}

function pcNormalizeGatewayHost($host) {
    $host = strtolower(rtrim(trim((string)$host), '.'));
    $host = trim($host, '[]');
    if ($host === '') return '';
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return '[' . $host . ']';
    return $host;
}

function pcGatewayAllowedHosts() {
    $hosts = ['api.zinipay.com'];
    foreach (['PORICROMA_GATEWAY_ALLOWED_HOSTS', 'PORICROMA_GATEWAY_HOSTS'] as $env) {
        foreach (explode(',', (string)(getenv($env) ?: '')) as $entry) {
            $entry = trim(pcNormalizeGatewayHost($entry), '[]');
            if ($entry !== '') $hosts[] = $entry;
        }
    }
    return array_values(array_unique($hosts));
}

function pcGatewayConfigBrandHost($cfg = null) {
    if (!is_array($cfg) && isset($GLOBALS['pcGatewayConfig']) && is_array($GLOBALS['pcGatewayConfig'])) $cfg = $GLOBALS['pcGatewayConfig'];
    $brand = trim((string)(($cfg['providers']['gateway']['brand_domain'] ?? '')));
    if ($brand === '') return '';
    $parts = parse_url($brand);
    return isset($parts['host']) ? trim(pcNormalizeGatewayHost($parts['host']), '[]') : '';
}

function pcAllowedGatewayUrl($kind, $value, $cfg = null, &$reason = '') {
    $reason = '';
    $kind = strtolower(trim((string)$kind));
    if (!in_array($kind, ['init', 'verify', 'brand', 'checkout'], true)) {
        $reason = 'unknown URL type';
        return false;
    }
    $raw = trim((string)$value);
    if ($raw === '') {
        $reason = 'a URL is required';
        return false;
    }
    if (preg_match('/[\x00-\x20\x7F]/', $raw)) {
        $reason = 'contains invalid characters';
        return false;
    }
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        $reason = 'must be an absolute HTTP or HTTPS URL';
        return false;
    }
    $scheme = strtolower((string)$parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        $reason = 'only HTTP and HTTPS are allowed';
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        $reason = 'user information is not allowed';
        return false;
    }
    if (isset($parts['query']) || isset($parts['fragment']) || strpos($raw, '?') !== false || strpos($raw, '#') !== false) {
        $reason = 'query strings and fragments are not allowed';
        return false;
    }
    $host = trim(pcNormalizeGatewayHost($parts['host']), '[]');
    if ($host === '') {
        $reason = 'a host is required';
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) === false &&
        !preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host)) {
        $reason = 'the host name is invalid';
        return false;
    }
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    if (isset($parts['port']) && ($port < 1 || $port > 65535)) {
        $reason = 'the port is invalid';
        return false;
    }
    $local = pcUrlHostIsLocal($host);
    if (!$local && $scheme !== 'https') {
        $reason = 'public hosts require HTTPS';
        return false;
    }
    if (!$local && $port !== 443) {
        $reason = 'public hosts must use the default HTTPS port';
        return false;
    }
    $path = isset($parts['path']) ? (string)$parts['path'] : '';
    if ($path !== '') {
        $decoded = function_exists('rawurldecode') ? rawurldecode($path) : $path;
        if ($path[0] !== '/' || strpos($path, '\\') !== false || strpos($path, '..') !== false ||
            strpos($decoded, '\\') !== false || strpos($decoded, '..') !== false) {
            $reason = 'the path is not allowed';
            return false;
        }
    }
    $allowed = [];
    if ($kind === 'brand') {
        $allowed = pcAllowedHosts();
    } elseif ($kind === 'checkout') {
        $allowed = array_merge(['api.zinipay.com', 'checkout.zinipay.com', 'pay.zinipay.com', 'secure.zinipay.com'], pcGatewayAllowedHosts());
        $brandHost = pcGatewayConfigBrandHost($cfg);
        if ($brandHost !== '') $allowed[] = $brandHost;
    } else {
        $allowed = pcGatewayAllowedHosts();
    }
    $allowedKeys = [];
    foreach ($allowed as $entry) {
        $info = pcParseHostAuthority((string)$entry);
        $allowedKeys[] = strtolower(trim(rtrim($info ? $info['name'] : (string)$entry, '.'), '[]'));
    }
    if (!in_array($host, $allowedKeys, true)) {
        $reason = 'the host is not allowlisted';
        return false;
    }
    if ($kind === 'init' && strpos($path, '/v1/payment/') !== 0) {
        $reason = 'the path must start with /v1/payment/';
        return false;
    }
    if ($kind === 'verify' && strpos($path, '/v1/payment/verify') !== 0) {
        $reason = 'the path must start with /v1/payment/verify';
        return false;
    }
    if ($kind === 'brand' && $path !== '' && $path !== '/') {
        $reason = 'the brand URL must not include a path';
        return false;
    }
    return true;
}

function pcGatewayUrlMessage($kind, $value, $cfg = null) {
    $reason = '';
    pcAllowedGatewayUrl($kind, $value, $cfg, $reason);
    $labels = ['init' => 'payment initiation', 'verify' => 'payment verification', 'brand' => 'brand', 'checkout' => 'checkout'];
    $label = $labels[$kind] ?? (string)$kind;
    return 'Invalid gateway ' . $label . ' URL: ' . ($reason !== '' ? rtrim($reason, '.') : 'URL is not allowed.') . '.';
}

function pcGatewayConfigUrlProblems($cfg) {
    $problems = [];
    if (!is_array($cfg)) return $problems;
    foreach (($cfg['providers'] ?? []) as $name => $provider) {
        if (!is_array($provider)) continue;
        foreach (['init_url' => 'init', 'verify_url' => 'verify', 'brand_domain' => 'brand'] as $field => $kind) {
            $value = trim((string)($provider[$field] ?? ''));
            if ($value === '') continue;
            if (!pcAllowedGatewayUrl($kind, $value, $cfg, $reason)) {
                $problems[] = [
                    'provider' => (string)$name,
                    'field' => (string)$field,
                    'message' => pcGatewayUrlMessage($kind, $value, $cfg)
                ];
            }
        }
    }
    return $problems;
}

function pcOriginParseStrict($value) {
    $raw = trim((string)$value);
    if ($raw === '' || preg_match('/[\x00-\x20\x7F]/', $raw)) return null;
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return null;
    $scheme = strtolower((string)$parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) return null;
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return null;
    if (strpos($raw, '?') !== false || strpos($raw, '#') !== false) return null;
    if ((string)($parts['path'] ?? '') !== '') return null;
    $host = trim(pcNormalizeGatewayHost($parts['host']), '[]');
    if ($host === '') return null;
    if (filter_var($host, FILTER_VALIDATE_IP) === false &&
        !preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host)) return null;
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    if (isset($parts['port']) && ($port < 1 || $port > 65535)) return null;
    return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
}

function pcOriginExactlyMatchesRequest($origin, $headers = null, $remote = '') {
    $provided = pcOriginParseStrict($origin);
    if (!$provided) return false;
    $expected = pcOriginParseStrict(pcCanonicalOrigin(is_array($headers) ? $headers : [], (string)$remote));
    if (!$expected) return false;
    if ($provided['scheme'] !== $expected['scheme'] || $provided['host'] !== $expected['host'] || $provided['port'] !== $expected['port']) return false;
    if (!pcHostAllowed($provided['host'])) return false;
    if (!pcUrlHostIsLocal($provided['host']) && ($provided['scheme'] !== 'https' || $provided['port'] !== 443)) return false;
    return true;
}

function pcPeerTrusted($remote) {
    $remote = trim((string)$remote);
    if ($remote === '') return false;
    if (in_array($remote, ['127.0.0.1', '::1'], true)) return true;
    foreach (explode(',', (string)(getenv('PORICROMA_TRUSTED_PROXIES') ?: '')) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        if ($entry === $remote) return true;
        if (strpos($entry, '/') !== false && filter_var($remote, FILTER_VALIDATE_IP)) {
            [$network, $mask] = explode('/', $entry, 2);
            if (filter_var($network, FILTER_VALIDATE_IP) && ctype_digit($mask)) {
                $ipLong = ip2long($remote);
                $netLong = ip2long($network);
                if ($ipLong !== false && $netLong !== false) {
                    $bits = 32 - (int)$mask;
                    if (($ipLong >> $bits) === ($netLong >> $bits)) return true;
                }
            }
        }
    }
    return false;
}

function pcCanonicalOrigin($headers = [], $remote = '') {
    $explicit = trim((string)(getenv('PORICROMA_PUBLIC_BASE_URL') ?: ''));
    if ($explicit !== '') {
        $parts = parse_url($explicit);
        if (isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return rtrim($explicit, '/');
        }
    }
    $headers = is_array($headers) ? $headers : [];
    $hostInfo = pcParseHostAuthority($headers['HTTP_HOST'] ?? '');
    if (!$hostInfo || !pcHostAllowed($hostInfo['name'])) return 'https://poricroma.store';
    $hostOnly = $hostInfo['name'];
    $port = $hostInfo['port'];
    $forwarded = strtolower(trim(explode(',', (string)($headers['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $https = !empty($headers['HTTPS']) && strtolower((string)$headers['HTTPS']) !== 'off';
    if (in_array($forwarded, ['http', 'https'], true) && pcPeerTrusted($remote)) {
        $scheme = $forwarded;
    } else {
        $scheme = $https ? 'https' : 'http';
    }
    if (strpos($hostOnly, ':') !== false) $hostOnly = '[' . $hostOnly . ']';
    $authority = ($port && !in_array($port, [80, 443], true)) ? $hostInfo['authority'] : $hostOnly;
    return $scheme . '://' . $authority;
}

function pcRequestIsSecure($server = [], $remote = '') {
    $server = is_array($server) ? $server : [];
    if (!empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off') return true;
    $forwarded = strtolower(trim(explode(',', (string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    return $forwarded === 'https' && pcPeerTrusted($remote);
}

function pcRequestOriginAllowed($origin) {
    $parts = parse_url(trim((string)$origin));
    if (!isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return false;
    $host = strtolower(rtrim($parts['host'], '.'));
    if (!pcHostAllowed($host)) return false;
    $port = isset($parts['port']) ? (int)$parts['port'] : null;
    $isIp = (bool)filter_var($host, FILTER_VALIDATE_IP);
    $local = $host === 'localhost' || ($isIp && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
    if ($port && !in_array($port, [80, 443], true) && !$local) return false;
    if (strtolower($parts['scheme']) === 'http' && !$local) return false;
    return true;
}

function pcPublicOrderWithoutNotes($value) {
    if (!is_array($value)) return $value;
    $noteKeys = ['note', 'notes', 'delivery_note', 'delivery_notes', 'deliveryNote', 'deliveryNotes',
        'courier_note', 'courierNote', 'internal_note', 'internalNote', 'note_text', 'noteText',
        'timeline_json', 'tracking_history_json', 'notes_json'];
    $clean = [];
    foreach ($value as $key => $item) {
        if (in_array((string)$key, $noteKeys, true)) continue;
        $clean[$key] = is_array($item) ? pcPublicOrderWithoutNotes($item) : $item;
    }
    return $clean;
}

function pcPublicNotesAllowed($pdo, $dataDir) {
    return pcSettingEnabled(pcStoreSettings($pdo, $dataDir), 'public_order_notes_enabled', false);
}

function pcPublicOrderProjection($order, $allowNotes = false) {
    $source = is_array($order) ? $order : [];
    $items = [];
    foreach (($source['items'] ?? []) as $item) {
        if (!is_array($item)) continue;
        $clean = [];
        foreach (['id', 'brand', 'name', 'ref', 'image', 'quantity', 'variantName', 'variant', 'color'] as $key) {
            if (array_key_exists($key, $item) && $item[$key] !== null) $clean[$key] = $item[$key];
        }
        if ($clean) $items[] = $clean;
    }
    $timeline = [];
    foreach (($source['timeline'] ?? []) as $entry) {
        if (!is_array($entry)) continue;
        $clean = [];
        foreach (['status', 'step', 'title', 'time'] as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null) $clean[$key] = $entry[$key];
        }
        if ($allowNotes) {
            foreach (['note', 'note_text', 'detail', 'message'] as $key) {
                if (array_key_exists($key, $entry) && $entry[$key] !== null) $clean[$key] = $entry[$key];
            }
        }
        if ($clean) $timeline[] = $clean;
    }
    $view = [];
    foreach (['id', 'ref', 'status', 'step', 'placed_at', 'placedAt', 'expected_delivery', 'expectedDelivery', 'total', 'payment_status', 'delivery_zone', 'deliveryZone', 'confirmed_at', 'dispatched_at', 'delivered_at', 'cancelled_at'] as $key) {
        if (array_key_exists($key, $source) && $source[$key] !== null) $view[$key] = $source[$key];
    }
    if ($allowNotes) {
        foreach (['note', 'delivery_note', 'delivery_notes', 'deliveryNote', 'courier_note', 'internal_note'] as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null) $view[$key] = $source[$key];
        }
    }
    $view['items'] = $items;
    $view['timeline'] = $timeline;
    $view['redacted'] = true;
    return $view;
}

function pcNormalizePhoneDigits($value) {
    return pcNormalizePhone($value);
}

function pcTrackingTokenClaims($order) {
    $source = is_array($order) ? $order : [];
    $phone = pcNormalizePhoneDigits($source['phone'] ?? ($source['customer_phone'] ?? ''));
    $secret = pcPaymentSecret();
    $placedAt = trim((string)($source['placed_at'] ?? ($source['placedAt'] ?? '')));
    return [
        'id' => strtoupper(trim((string)($source['id'] ?? ''))),
        'ref' => strtoupper(trim((string)($source['ref'] ?? ''))),
        'p' => substr(hash_hmac('sha256', $phone, $secret), 0, 16),
        'v' => substr(hash_hmac('sha256', $placedAt, $secret), 0, 12),
    ];
}

function pcIssueTrackingToken($order) {
    $now = time();
    $payload = array_merge(pcTrackingTokenClaims($order), ['iat' => $now, 'exp' => $now + 15552000]);
    ksort($payload);
    $body = pcB64UrlEncode(json_encode($payload));
    return $body . '.' . pcB64UrlEncode(hash_hmac('sha256', $body, pcPaymentSecret(), true));
}

function pcVerifyTrackingToken($token, $order) {
    $parts = explode('.', trim((string)$token), 2);
    if (count($parts) !== 2) return false;
    [$body, $signature] = $parts;
    if (!hash_equals(pcB64UrlEncode(hash_hmac('sha256', $body, pcPaymentSecret(), true)), $signature)) return false;
    $payload = json_decode(pcB64UrlDecode($body) ?: '', true);
    if (!is_array($payload)) return false;
    $now = time();
    if ((int)($payload['exp'] ?? 0) <= $now || (int)($payload['iat'] ?? 0) > $now + 60) return false;
    foreach (pcTrackingTokenClaims($order) as $key => $value) {
        if ((string)($payload[$key] ?? '') !== $value) return false;
    }
    return true;
}

function pcRequestTrackingToken($query = null, $headers = null) {
    $sources = [
        ($query ?? $_GET)['t'] ?? null,
        ($query ?? $_GET)['token'] ?? null,
        ($query ?? $_GET)['tracking_token'] ?? null,
        ($headers ?? $_SERVER)['HTTP_X_PORICROMA_TRACKING_TOKEN'] ?? null,
    ];
    foreach ($sources as $value) {
        $text = trim((string)($value ?? ''));
        if ($text !== '') return $text;
    }
    return '';
}

function pcAdminSessionToken($user) {
    $now = time();
    $payload = [
        'iat' => $now, 'exp' => $now + 43200, 'n' => bin2hex(random_bytes(12)),
        'u' => (string)($user['username'] ?? ''),
        'sv' => (int)($user['session_version'] ?? 1)
    ];
    $body = pcB64UrlEncode(json_encode($payload));
    return $body . '.' . pcB64UrlEncode(hash_hmac('sha256', $body, pcPaymentSecret(), true));
}

function pcVerifyAdminSessionToken($token, $pdo = null, $dataDir = null) {
    $parts = explode('.', (string)$token, 2);
    if (count($parts) !== 2) return false;
    [$body, $signature] = $parts;
    if (!hash_equals(pcB64UrlEncode(hash_hmac('sha256', $body, pcPaymentSecret(), true)), $signature)) return false;
    $payload = json_decode(pcB64UrlDecode($body) ?: '', true);
    if (!is_array($payload) || (int)($payload['exp'] ?? 0) <= time()) return false;
    $dataDir = $dataDir ?: ($GLOBALS['dataDir'] ?? '');
    $users = pcAdminUsersRead($pdo ?: ($GLOBALS['pdo'] ?? null), $dataDir);
    $user = $users[strtolower((string)($payload['u'] ?? ''))] ?? null;
    if (!$user || empty($user['active']) || (int)($payload['sv'] ?? 0) !== (int)$user['session_version']) return false;
    return $user;
}

function pcAdminCsrfToken($sessionToken) {
    return hash_hmac('sha256', 'csrf|' . (string)$sessionToken, pcPaymentSecret());
}

function pcAdminSessionFromCookie() {
    return trim((string)($_COOKIE['poricroma_admin_session'] ?? ''));
}

function pcAdminSessionHeaders($sessionToken) {
    $secure = pcRequestIsSecure($_SERVER, $_SERVER['REMOTE_ADDR'] ?? '') ? '; Secure' : '';
    return ['Set-Cookie: poricroma_admin_session=' . $sessionToken . '; Path=/; Max-Age=43200; HttpOnly; SameSite=Strict' . $secure];
}

function pcAdminTotpKey($dataDir) {
    return hash('sha256', "poricroma-admin-totp-v1\0" . pcCustomerSecret($dataDir), true);
}

function pcAdminTotpEncryptSecret($secret, $dataDir) {
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        (string)$secret, 'aes-256-gcm', pcAdminTotpKey($dataDir),
        OPENSSL_RAW_DATA, $nonce, $tag, 'poricroma-admin-totp-v1', 16
    );
    if ($ciphertext === false || strlen($tag) !== 16) return '';
    return 'aes256gcm$' . base64_encode($nonce . $tag . $ciphertext);
}

function pcAdminTotpDecryptSecret($encoded, $dataDir) {
    $parts = explode('$', (string)$encoded, 2);
    if (count($parts) !== 2 || $parts[0] !== 'aes256gcm') return '';
    $packed = base64_decode($parts[1], true);
    if ($packed === false || strlen($packed) < 29) return '';
    $secret = openssl_decrypt(
        substr($packed, 28), 'aes-256-gcm', pcAdminTotpKey($dataDir),
        OPENSSL_RAW_DATA, substr($packed, 0, 12), substr($packed, 12, 16),
        'poricroma-admin-totp-v1'
    );
    return is_string($secret) ? $secret : '';
}

function pcAdminTotpBase32Encode($bytes) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (unpack('C*', (string)$bytes) as $byte) $bits .= str_pad(decbin($byte), 8, '0', STR_PAD_LEFT);
    $encoded = '';
    for ($i = 0; $i < strlen($bits); $i += 5) {
        $chunk = substr($bits, $i, 5);
        if (strlen($chunk) < 5) $chunk = str_pad($chunk, 5, '0');
        $encoded .= $alphabet[bindec($chunk)];
    }
    return $encoded;
}

function pcAdminTotpBase32Decode($secret) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(rtrim((string)$secret, '='))) as $character) {
        $value = strpos($alphabet, $character);
        if ($value === false) return '';
        $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) $bytes .= chr(bindec(substr($bits, $i, 8)));
    return $bytes;
}

function pcAdminTotpCodeValid($secret, $code) {
    $code = trim((string)$code);
    $secretBytes = pcAdminTotpBase32Decode($secret);
    if (!preg_match('/^\d{6}$/', $code) || $secretBytes === '') return false;
    $step = (int)floor(time() / 30);
    for ($offset = -1; $offset <= 1; $offset++) {
        $counter = $step + $offset;
        $message = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
        $digest = hash_hmac('sha1', $message, $secretBytes, true);
        $position = ord($digest[19]) & 0x0f;
        $parts = unpack('N', substr($digest, $position, 4));
        $number = ($parts[1] & 0x7fffffff) % 1000000;
        if (hash_equals(str_pad((string)$number, 6, '0', STR_PAD_LEFT), $code)) return true;
    }
    return false;
}

function pcAdminAuthRoute($path, $method, $baseDir, $pdo, $dataDir) {
    if ($path === '/api/admin/session' && $method === 'GET') {
        if (!pcRateLimit($dataDir, 'admin', 300, 60)) exit;
        $token = pcAdminSessionFromCookie();
        $user = pcVerifyAdminSessionToken($token, $pdo, $dataDir);
        if (!$user) { pcSendApiError('ADMIN_SESSION_REQUIRED', 'Account session is not active.', 401); exit; }
        echo json_encode([
            'success' => true, 'csrf_token' => pcAdminCsrfToken($token),
            'expires_in' => 43200, 'user' => pcAdminUserPublic($user)
        ]);
        exit;
    }

    if ($path === '/api/admin/login' && $method === 'POST') {
        if (!pcRateLimit($dataDir, 'admin_login', 10, 900)) exit;
        [$payload, $error] = readLimitedJsonBody(16384);
        if ($error || !is_array($payload)) { pcSendBodyError($error ?: 'INVALID_REQUEST'); exit; }
        $username = strtolower(trim((string)($payload['username'] ?? '')));
        $password = (string)($payload['password'] ?? '');
        $totpCode = (string)($payload['totp_code'] ?? '');
        $users = pcAdminUsersRead($pdo, $dataDir);
        $validUsername = pcAdminValidUsername($username);
        $user = $validUsername ? ($users[$username] ?? null) : null;
        $encoded = $user['password_hash'] ?? pcAdminPasswordHash('invalid-account');
        $validPassword = pcAdminPasswordLength($password) <= PC_ADMIN_PASSWORD_MAX_LENGTH
            && pcAdminPasswordVerify($password, $encoded);
        $totpRequired = $user && !empty($user['totp_enabled']);
        $validTotp = !$totpRequired || pcAdminTotpCodeValid(
            pcAdminTotpDecryptSecret($user['totp_secret'] ?? '', $dataDir), $totpCode
        );
        $lockedUntil = $user ? strtotime((string)($user['locked_until'] ?? '')) : false;
        $isLocked = $lockedUntil !== false && $lockedUntil > time();
        if (!$user || empty($user['active']) || !$validPassword || !$validTotp || $isLocked) {
            if ($user && !empty($user['active']) && !$isLocked) {
                $user['failed_login_count'] = (int)($user['failed_login_count'] ?? 0) + 1;
                if ($user['failed_login_count'] >= 5) {
                    $user['locked_until'] = gmdate('c', time() + 900);
                }
                $user['updated_at'] = gmdate('c');
                $users[$username] = $user;
                if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
                    pcSendApiError('AUTH_STORAGE_FAILED', 'Could not record the sign-in attempt.', 500);
                    exit;
                }
            }
            pcRecordSecurityEvent($dataDir, 'admin_auth_failed', 'invalid username or password', $path);
            $GLOBALS['pcAdminActor'] = 'anonymous';
            pcLogAdminAction($pdo, $dataDir, 'admin.login_failed', 'user', '', [
                'reason' => 'invalid_credentials'
            ]);
            if ($user && !empty($user['active']) && !$isLocked && $validPassword && $totpRequired && !$validTotp) {
                pcSendApiError($totpCode === '' ? 'MFA_REQUIRED' : 'INVALID_MFA_CODE', 'Enter a valid 6-digit authenticator code.', 401);
            } else {
                pcSendApiError('INVALID_CREDENTIALS', 'Username or password is incorrect.', 401);
            }
            exit;
        }
        $now = gmdate('c');
        $user['last_login'] = $now;
        $user['updated_at'] = $now;
        $user['failed_login_count'] = 0;
        $user['locked_until'] = '';
        if (strpos($encoded, 'bcrypt_sha256$') !== 0) $user['password_hash'] = pcAdminPasswordHash($password);
        $users[$username] = $user;
        if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
            pcSendApiError('AUTH_STORAGE_FAILED', 'Could not start the account session.', 500);
            exit;
        }
        $token = pcAdminSessionToken($user);
        foreach (pcAdminSessionHeaders($token) as $header) header($header);
        $GLOBALS['pcAdminActor'] = $username;
        pcLogAdminAction($pdo, $dataDir, 'admin.login', 'user', $username, ['role' => $user['role']]);
        echo json_encode([
            'success' => true, 'csrf_token' => pcAdminCsrfToken($token),
            'expires_in' => 43200, 'user' => pcAdminUserPublic($user)
        ]);
        exit;
    }

    if ($path === '/api/admin/totp/setup' && $method === 'POST') {
        $user = pcRequestAdminUser($baseDir, $pdo, $dataDir);
        if (!$user) { pcSendApiError('UNAUTHORIZED', 'A valid account session is required.', 401); exit; }
        if (!empty($user['must_change_password'])) {
            pcSendApiError('PASSWORD_CHANGE_REQUIRED', 'Change your password before enabling MFA.', 403); exit;
        }
        if (!empty($user['totp_enabled'])) {
            pcSendApiError('MFA_ALREADY_ENABLED', 'Authenticator verification is already enabled.', 409); exit;
        }
        [$payload, $error] = readLimitedJsonBody(16384);
        if ($error || !is_array($payload)) { pcSendBodyError($error ?: 'INVALID_REQUEST'); exit; }
        $secret = pcAdminTotpBase32Encode(random_bytes(20));
        $encrypted = pcAdminTotpEncryptSecret($secret, $dataDir);
        if ($encrypted === '') { pcSendApiError('MFA_STORAGE_FAILED', 'Could not protect the authenticator secret.', 500); exit; }
        $users = pcAdminUsersRead($pdo, $dataDir);
        $username = $user['username'];
        $users[$username]['totp_secret'] = $encrypted;
        $users[$username]['totp_enabled'] = 0;
        $users[$username]['updated_at'] = gmdate('c');
        if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
            pcSendApiError('AUTH_STORAGE_FAILED', 'Could not save authenticator setup.', 500); exit;
        }
        pcLogAdminAction($pdo, $dataDir, 'admin.mfa.setup_started', 'user', $username, []);
        $issuer = 'Poricroma Admin';
        $otpauth = 'otpauth://totp/' . rawurlencode($issuer . ':' . $username)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
        echo json_encode(['success' => true, 'secret' => $secret, 'otpauth_url' => $otpauth]);
        exit;
    }

    if (in_array($path, ['/api/admin/totp/enable', '/api/admin/totp/disable'], true) && $method === 'POST') {
        $user = pcRequestAdminUser($baseDir, $pdo, $dataDir);
        if (!$user) { pcSendApiError('UNAUTHORIZED', 'A valid account session is required.', 401); exit; }
        if (!empty($user['must_change_password'])) {
            pcSendApiError('PASSWORD_CHANGE_REQUIRED', 'Change your password before managing MFA.', 403); exit;
        }
        [$payload, $error] = readLimitedJsonBody(16384);
        if ($error || !is_array($payload)) { pcSendBodyError($error ?: 'INVALID_REQUEST'); exit; }
        $secret = pcAdminTotpDecryptSecret($user['totp_secret'] ?? '', $dataDir);
        if ($secret === '') { pcSendApiError('MFA_SETUP_REQUIRED', 'Start authenticator setup before continuing.', 400); exit; }
        $enable = $path === '/api/admin/totp/enable';
        if ($enable && !empty($user['totp_enabled'])) {
            pcSendApiError('MFA_ALREADY_ENABLED', 'Authenticator verification is already enabled.', 409); exit;
        }
        if (!$enable && empty($user['totp_enabled'])) {
            pcSendApiError('MFA_NOT_ENABLED', 'Authenticator verification is not enabled.', 409); exit;
        }
        if (!$enable && !pcAdminPasswordVerify((string)($payload['current_password'] ?? ''), $user['password_hash'])) {
            pcSendApiError('INVALID_CREDENTIALS', 'Current password is incorrect.', 403); exit;
        }
        if (!pcAdminTotpCodeValid($secret, $payload['totp_code'] ?? '')) {
            pcSendApiError('INVALID_MFA_CODE', 'Enter a valid 6-digit authenticator code.', 400); exit;
        }
        $users = pcAdminUsersRead($pdo, $dataDir);
        $username = $user['username'];
        $users[$username]['totp_secret'] = $enable ? $user['totp_secret'] : '';
        $users[$username]['totp_enabled'] = $enable ? 1 : 0;
        $users[$username]['session_version'] = (int)$users[$username]['session_version'] + 1;
        $users[$username]['updated_at'] = gmdate('c');
        if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
            pcSendApiError('AUTH_STORAGE_FAILED', 'Could not update authenticator settings.', 500); exit;
        }
        pcLogAdminAction($pdo, $dataDir, $enable ? 'admin.mfa.enabled' : 'admin.mfa.disabled', 'user', $username, []);
        $updated = $users[$username];
        $token = pcAdminSessionToken($updated);
        foreach (pcAdminSessionHeaders($token) as $header) header($header);
        echo json_encode([
            'success' => true, 'csrf_token' => pcAdminCsrfToken($token),
            'expires_in' => 43200, 'user' => pcAdminUserPublic($updated)
        ]);
        exit;
    }

    if ($path === '/api/admin/logout' && $method === 'POST') {
        $user = pcRequestAdminUser($baseDir, $pdo, $dataDir);
        if ($user) {
            $users = pcAdminUsersRead($pdo, $dataDir);
            $username = $user['username'];
            $users[$username]['session_version'] = (int)$users[$username]['session_version'] + 1;
            $users[$username]['updated_at'] = gmdate('c');
            if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
                pcSendApiError('AUTH_STORAGE_FAILED', 'Could not end the account session.', 500);
                exit;
            }
            pcLogAdminAction($pdo, $dataDir, 'admin.logout', 'user', $username, []);
        }
        $secure = pcRequestIsSecure($_SERVER, $_SERVER['REMOTE_ADDR'] ?? '') ? '; Secure' : '';
        header('Set-Cookie: poricroma_admin_session=; Path=/; Max-Age=0; HttpOnly; SameSite=Strict' . $secure);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($path === '/api/admin/change-password' && $method === 'POST') {
        $user = pcRequestAdminUser($baseDir, $pdo, $dataDir);
        if (!$user) { pcSendApiError('UNAUTHORIZED', 'A valid account session is required.', 401); exit; }
        [$payload, $error] = readLimitedJsonBody(16384);
        if ($error || !is_array($payload)) { pcSendBodyError($error ?: 'INVALID_REQUEST'); exit; }
        $current = (string)($payload['current_password'] ?? '');
        $next = (string)($payload['new_password'] ?? '');
        if (!pcAdminPasswordVerify($current, $user['password_hash'])) {
            pcSendApiError('INVALID_CREDENTIALS', 'Current password is incorrect.', 403);
            exit;
        }
        if (pcAdminPasswordLength($next) < 12 || pcAdminPasswordLength($next) > PC_ADMIN_PASSWORD_MAX_LENGTH) {
            pcSendApiError('WEAK_PASSWORD', 'Use a password between 12 and 256 characters.', 400); exit;
        }
        if (hash_equals($current, $next)) { pcSendApiError('PASSWORD_UNCHANGED', 'Choose a different password.', 400); exit; }
        $users = pcAdminUsersRead($pdo, $dataDir);
        $username = $user['username'];
        $users[$username]['password_hash'] = pcAdminPasswordHash($next);
        $users[$username]['must_change_password'] = 0;
        $users[$username]['session_version'] = (int)$users[$username]['session_version'] + 1;
        $users[$username]['updated_at'] = gmdate('c');
        if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
            pcSendApiError('AUTH_STORAGE_FAILED', 'Could not update the account password.', 500);
            exit;
        }
        pcLogAdminAction($pdo, $dataDir, 'admin.password_changed', 'user', $username, []);
        $updated = $users[$username];
        $token = pcAdminSessionToken($updated);
        foreach (pcAdminSessionHeaders($token) as $header) header($header);
        echo json_encode([
            'success' => true, 'csrf_token' => pcAdminCsrfToken($token),
            'expires_in' => 43200, 'user' => pcAdminUserPublic($updated)
        ]);
        exit;
    }

    if ($path === '/api/admin/users' && in_array($method, ['GET', 'POST'], true)) {
        requireAdmin($baseDir);
        $users = pcAdminUsersRead($pdo, $dataDir);
        if ($method === 'GET') {
            $safe = [];
            foreach ($users as $user) {
                $safe[] = [
                    'username' => $user['username'], 'role' => $user['role'],
                    'permissions' => $user['permissions'], 'active' => (bool)$user['active'],
                    'must_change_password' => (bool)$user['must_change_password'],
                    'created_at' => $user['created_at'], 'updated_at' => $user['updated_at'],
                    'last_login' => $user['last_login'],
                    'full_name' => (string)($user['full_name'] ?? ''),
                    'phone' => (string)($user['phone'] ?? ''),
                    'avatar_url' => (string)($user['avatar_url'] ?? '')
                ];
            }
            echo json_encode(['success' => true, 'users' => $safe]);
            exit;
        }
        [$payload, $error] = readLimitedJsonBody(32768);
        if ($error || !is_array($payload)) { pcSendBodyError($error ?: 'INVALID_REQUEST'); exit; }
        $username = strtolower(trim((string)($payload['username'] ?? '')));
        $password = (string)($payload['password'] ?? '');
        $role = strtolower(trim((string)($payload['role'] ?? 'manager')));
        $permissions = pcAdminNormalizePermissions($payload['permissions'] ?? []);
        [$profile, $profileErr] = pcAdminNormalizeProfileFields($payload);
        if ($profileErr) { pcSendApiError('INVALID_PROFILE', $profileErr, 400); exit; }
        if (!pcAdminValidUsername($username)) {
            pcSendApiError('INVALID_USERNAME', 'Use a 3-32 character handle or a valid email address as the username.', 400); exit;
        }
        if (!in_array($role, ['admin', 'manager'], true)) { pcSendApiError('INVALID_ROLE', 'Choose admin or manager.', 400); exit; }
        if (pcAdminPasswordLength($password) < 12 || pcAdminPasswordLength($password) > PC_ADMIN_PASSWORD_MAX_LENGTH) {
            pcSendApiError('WEAK_PASSWORD', 'Use a temporary password between 12 and 256 characters.', 400); exit;
        }
        if (isset($users[$username])) { pcSendApiError('USERNAME_EXISTS', 'That username is already in use.', 409); exit; }
        if ($role === 'admin') $permissions = [];
        else $permissions = array_values(array_diff($permissions, PC_ADMIN_ONLY_PERMISSIONS));
        $now = gmdate('c');
        $users[$username] = [
            'username' => $username, 'password_hash' => pcAdminPasswordHash($password),
            'role' => $role, 'permissions' => $permissions, 'active' => 1,
            'must_change_password' => 1, 'session_version' => 1,
            'created_at' => $now, 'updated_at' => $now, 'last_login' => '',
            'full_name' => $profile['full_name'], 'phone' => $profile['phone'],
            'avatar_url' => $profile['avatar_url']
        ];
        if (!pcAdminUsersWrite($pdo, $dataDir, $users)) { pcSendApiError('AUTH_STORAGE_FAILED', 'Could not create the user.', 500); exit; }
        pcLogAdminAction($pdo, $dataDir, 'admin.user.created', 'user', $username, ['role' => $role, 'permissions' => $permissions, 'full_name' => $profile['full_name']]);
        echo json_encode(['success' => true, 'username' => $username]);
        exit;
    }

    if (preg_match('#^/api/admin/users/([^/]+)/permanent$#', $path, $matches)
        && $method === 'DELETE') {
        requireAdmin($baseDir);
        $username = strtolower(rawurldecode($matches[1]));
        if (!pcAdminValidUsername($username)) {
            pcSendApiError('INVALID_USERNAME', 'Use a 3-32 character handle or a valid email address as the username.', 400); exit;
        }
        $users = pcAdminUsersRead($pdo, $dataDir);
        if (!isset($users[$username])) { pcSendApiError('NOT_FOUND', 'User not found.', 404); exit; }
        $actor = (string)($GLOBALS['pcAdminActor'] ?? '');
        if ($username === $actor) { pcSendApiError('SELF_DELETE_BLOCKED', 'You cannot permanently delete your own account.', 400); exit; }
        if (!empty($users[$username]['active'])) {
            pcSendApiError('USER_MUST_BE_INACTIVE', 'Move the user to Inactive Users before permanently deleting the account.', 409); exit;
        }
        if ($pdo) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('DELETE FROM admin_users WHERE username = ?');
                $stmt->execute([$username]);
                if (!pcLogAdminAction($pdo, $dataDir, 'admin.user.permanently_deleted', 'user', $username, [])) {
                    pcRollbackTransaction($pdo);
                    pcSendApiError('AUDIT_LOG_FAILED', 'Could not record the user removal in the audit log.', 500); exit;
                }
                pcCommitTransaction($pdo);
            } catch (Throwable $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                pcSendApiError('AUTH_STORAGE_FAILED', 'Could not permanently delete the user.', 500); exit;
            }
        } else {
            $previousUsers = $users;
            unset($users[$username]);
            if (!pcAdminUsersWrite($pdo, $dataDir, $users)) {
                pcSendApiError('AUTH_STORAGE_FAILED', 'Could not permanently delete the user.', 500); exit;
            }
            if (!pcLogAdminAction($pdo, $dataDir, 'admin.user.permanently_deleted', 'user', $username, [])) {
                pcAdminUsersWrite($pdo, $dataDir, $previousUsers);
                pcSendApiError('AUDIT_LOG_FAILED', 'Could not record the user removal in the audit log.', 500); exit;
            }
        }
        echo json_encode(['success' => true]);
        exit;
    }

    if (preg_match('#^/api/admin/users/([^/]+)$#', $path, $matches)
        && in_array($method, ['PATCH', 'DELETE'], true)) {
        requireAdmin($baseDir);
        $username = strtolower(rawurldecode($matches[1]));
        if (!pcAdminValidUsername($username)) {
            pcSendApiError('INVALID_USERNAME', 'Use a 3-32 character handle or a valid email address as the username.', 400); exit;
        }
        $users = pcAdminUsersRead($pdo, $dataDir);
        if (!isset($users[$username])) { pcSendApiError('NOT_FOUND', 'User not found.', 404); exit; }
        $current = $users[$username];
        $actor = (string)($GLOBALS['pcAdminActor'] ?? '');
        if ($method === 'DELETE') {
            if ($username === $actor) { pcSendApiError('SELF_DELETE_BLOCKED', 'You cannot remove your own account.', 400); exit; }
            if ($current['role'] === 'admin' && !empty($current['active'])) {
                $activeAdmins = pcAdminActiveAdminCount($users);
                if ($activeAdmins <= 1) { pcSendApiError('LAST_ADMIN_BLOCKED', 'At least one active admin account must remain.', 400); exit; }
            }
            $users[$username]['active'] = 0;
            $users[$username]['session_version'] = (int)$current['session_version'] + 1;
            $users[$username]['updated_at'] = gmdate('c');
            if (!pcAdminUsersWrite($pdo, $dataDir, $users)) { pcSendApiError('AUTH_STORAGE_FAILED', 'Could not remove the user.', 500); exit; }
            pcLogAdminAction($pdo, $dataDir, 'admin.user.removed', 'user', $username, []);
            echo json_encode(['success' => true]);
            exit;
        }

        [$payload, $error] = readLimitedJsonBody(32768);
        if ($error || !is_array($payload)) { pcSendBodyError($error ?: 'INVALID_REQUEST'); exit; }
        $role = strtolower(trim((string)($payload['role'] ?? $current['role'])));
        $permissions = pcAdminNormalizePermissions($payload['permissions'] ?? $current['permissions']);
        $active = array_key_exists('active', $payload) ? (bool)$payload['active'] : (bool)$current['active'];
        [$profile, $profileErr] = pcAdminNormalizeProfileFields($payload, $current);
        if ($profileErr) { pcSendApiError('INVALID_PROFILE', $profileErr, 400); exit; }
        if (!in_array($role, ['admin', 'manager'], true)) { pcSendApiError('INVALID_ROLE', 'Choose admin or manager.', 400); exit; }
        if ($username === $actor && ($role !== 'admin' || !$active)) {
            pcSendApiError('SELF_LOCKOUT_BLOCKED', 'You cannot deactivate or demote your own account.', 400); exit;
        }
        if ($role === 'admin') $permissions = [];
        else $permissions = array_values(array_diff($permissions, PC_ADMIN_ONLY_PERMISSIONS));
        if ($current['role'] === 'admin' && !empty($current['active']) && ($role !== 'admin' || !$active)) {
            $activeAdmins = pcAdminActiveAdminCount($users);
            if ($activeAdmins <= 1) { pcSendApiError('LAST_ADMIN_BLOCKED', 'At least one active admin account must remain.', 400); exit; }
        }
        $changed = $role !== $current['role'] || $permissions !== $current['permissions'] || $active !== (bool)$current['active'];
        $users[$username]['role'] = $role;
        $users[$username]['permissions'] = $permissions;
        $users[$username]['active'] = $active ? 1 : 0;
        $users[$username]['full_name'] = $profile['full_name'];
        $users[$username]['phone'] = $profile['phone'];
        $users[$username]['avatar_url'] = $profile['avatar_url'];
        $users[$username]['session_version'] = (int)$current['session_version'] + (int)$changed;
        $users[$username]['updated_at'] = gmdate('c');
        if (!pcAdminUsersWrite($pdo, $dataDir, $users)) { pcSendApiError('AUTH_STORAGE_FAILED', 'Could not update the user.', 500); exit; }
        pcLogAdminAction($pdo, $dataDir, 'admin.user.permissions_updated', 'user', $username,
            ['role' => $role, 'permissions' => $permissions, 'active' => $active, 'full_name' => $profile['full_name']]);
        echo json_encode(['success' => true]);
        exit;
    }
    return false;
}

function pcRedactBackupValue($value) {
    if (!is_array($value)) return $value;
    $result = [];
    foreach ($value as $key => $item) {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$key));
        $secret = (bool)preg_match('/(secret|password|passwd|token|credential|credentials|authorization|apikey|privatekey)$/', $normalized)
            || in_array($normalized, ['secret', 'password', 'token', 'apikey', 'webhooksecret'], true);
        $result[$key] = $secret ? '' : pcRedactBackupValue($item);
    }
    return $result;
}

function pcRedactSettingsForBackup($settings) {
    return pcRedactBackupValue($settings);
}

function pcAuthoritativeItems($pdo, $dataDir, $items) {
    if (!is_array($items) || !$items) return [[], 0.0, 'This order has no items.'];
    $catalog = pcLoadCatalogWatches($pdo, $dataDir);
    $byRef = [];
    foreach ($catalog as $watch) {
        if (!is_array($watch)) continue;
        foreach (['id', 'ref', 'sku'] as $key) {
            $ref = strtoupper(trim((string)($watch[$key] ?? '')));
            if ($ref !== '') $byRef[$ref] = $watch;
        }
    }
    $resolved = [];
    $subtotal = 0.0;
    foreach ($items as $item) {
        if (!is_array($item)) return [[], 0.0, 'One or more items are invalid.'];
        $ref = strtoupper(trim((string)($item['id'] ?? $item['watchId'] ?? $item['ref'] ?? '')));
        if ($ref === '') return [[], 0.0, 'An item is missing its product reference.'];
        $watch = $byRef[$ref] ?? null;
        if (!$watch) return [[], 0.0, 'One or more products are no longer available.'];
        $price = (float)($watch['price'] ?? 0);
        if ($price <= 0) return [[], 0.0, 'One or more products are not available for purchase.'];
        $remaining = $watch['stockQuantity'] ?? $watch['stock_quantity'] ?? null;
        $inStock = strtolower(trim((string)($watch['inStock'] ?? ($watch['in_stock'] ?? true))));
        if (in_array($inStock, ['0', 'false', 'no', 'off', ''], true) || ($remaining !== null && $remaining !== '' && (int)$remaining <= 0)) {
            return [[], 0.0, 'One or more products are currently out of stock.'];
        }
        $quantity = (int)($item['quantity'] ?? 1);
        if ($quantity < 1 || $quantity > 99) return [[], 0.0, 'Invalid item quantity.'];
        if ($remaining !== null && $remaining !== '' && (int)$remaining < $quantity) return [[], 0.0, 'There is not enough stock to fulfill one or more items.'];
        $variantId = trim((string)($item['variantId'] ?? $item['variant_id'] ?? ''));
        if ($variantId !== '') {
            $matched = false;
            foreach (($watch['variants'] ?? []) as $variant) {
                if (!is_array($variant) || strtoupper(trim((string)($variant['id'] ?? ''))) !== strtoupper($variantId)) continue;
                $matched = true;
                $variantInStock = strtolower(trim((string)($variant['inStock'] ?? true)));
                if (in_array($variantInStock, ['0', 'false', 'no', 'off', ''], true)) return [[], 0.0, 'The selected variant is currently out of stock.'];
                $variantRemaining = $variant['stockQuantity'] ?? null;
                if ($variantRemaining !== null && $variantRemaining !== '' && !is_numeric($variantRemaining)) return [[], 0.0, 'The selected variant has invalid stock data.'];
                if ($variantRemaining !== null && $variantRemaining !== '' && (int)$variantRemaining < $quantity) return [[], 0.0, 'There is not enough stock for the selected variant.'];
                if (($variant['price'] ?? null) !== null && $variant['price'] !== '') {
                    $variantPrice = (float)$variant['price'];
                    if ($variantPrice <= 0) return [[], 0.0, 'The selected variant has an invalid price.'];
                    $price = $variantPrice;
                }
                break;
            }
            if (!$matched) return [[], 0.0, 'The selected variant is no longer available.'];
        }
        $clean = $item;
        $clean['id'] = (string)($watch['id'] ?? $ref);
        $clean['price'] = round($price, 2);
        $clean['quantity'] = $quantity;
        $resolved[] = $clean;
        $subtotal += $clean['price'] * $quantity;
    }
    return [$resolved, round($subtotal, 2), ''];
}

function pcOrderInventoryChange($pdo, $dataDir, $orderId, $items = [], $restore = false) {
    $ledgerFile = $dataDir . '/order_inventory.json';
    $ledger = [];
    if ($pdo) {
        $stmt = $pdo->prepare('SELECT items_json, status FROM order_inventory WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $existingLedger = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } else {
        $ledger = jsonRead($ledgerFile, []);
        $existingLedger = $ledger[$orderId] ?? null;
    }

    if ($restore) {
        if (!$existingLedger || ($existingLedger['status'] ?? '') !== 'reserved') return '';
        $items = json_decode((string)($existingLedger['items_json'] ?? '[]'), true);
        if (!is_array($items)) return 'The reserved inventory record is invalid; stock was not restored.';
    } elseif ($existingLedger) {
        return 'Inventory has already been reserved for this order.';
    }

    $grouped = [];
    $ledgerItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) return 'One or more order items have invalid inventory data.';
        $productId = trim((string)($item['id'] ?? ''));
        $variantId = trim((string)($item['variantId'] ?? $item['variant_id'] ?? ''));
        $quantity = (int)($item['quantity'] ?? 1);
        if ($productId === '' || $quantity < 1) return 'One or more order items have invalid inventory data.';
        if (!isset($grouped[$productId])) $grouped[$productId] = ['quantity' => 0, 'variants' => []];
        $grouped[$productId]['quantity'] += $quantity;
        if ($variantId !== '') {
            $grouped[$productId]['variants'][$variantId] = ($grouped[$productId]['variants'][$variantId] ?? 0) + $quantity;
        }
        $ledgerItems[] = ['id' => $productId, 'variantId' => $variantId, 'quantity' => $quantity];
    }

    $watchesFile = $dataDir . '/watches.json';
    $watches = $pdo ? null : jsonRead($watchesFile, []);
    $originalWatches = $watches;
    foreach ($grouped as $productId => $requested) {
        $watchIndex = null;
        if ($pdo) {
            $stmt = $pdo->prepare('SELECT id, in_stock, stock_quantity, variants_json FROM watches WHERE UPPER(id) = UPPER(?)');
            $stmt->execute([$productId]);
            $watch = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } else {
            $watch = null;
            foreach ($watches as $index => $candidate) {
                if (is_array($candidate) && strtoupper((string)($candidate['id'] ?? '')) === strtoupper($productId)) {
                    $watchIndex = $index;
                    $watch = $candidate;
                    break;
                }
            }
        }
        if (!$watch) {
            if ($restore) continue;
            return 'One or more products are no longer available.';
        }
        $inStock = strtolower(trim((string)($watch['in_stock'] ?? ($watch['inStock'] ?? true))));
        if (!$restore && in_array($inStock, ['0', 'false', 'no', 'off', ''], true)) {
            return 'One or more products are currently out of stock.';
        }
        $stockRaw = $watch['stock_quantity'] ?? $watch['stockQuantity'] ?? null;
        if ($stockRaw === '') $stockRaw = null;
        if ($stockRaw !== null && !is_numeric($stockRaw)) return 'A product has invalid stock data.';
        $stock = $stockRaw === null ? null : (int)$stockRaw;
        if (!$restore && $stock !== null && $stock < $requested['quantity']) {
            return 'There is not enough stock to fulfill one or more items.';
        }
        if ($pdo) {
            $variants = json_decode((string)($watch['variants_json'] ?? '[]'), true);
        } else {
            $variants = $watch['variants'] ?? json_decode((string)($watch['variants_json'] ?? '[]'), true);
        }
        if (!is_array($variants)) return 'A product has invalid variant inventory data.';

        foreach ($requested['variants'] as $variantId => $quantity) {
            $matched = false;
            foreach ($variants as &$variant) {
                if (!is_array($variant) || strtoupper(trim((string)($variant['id'] ?? ''))) !== strtoupper($variantId)) continue;
                $matched = true;
                $variantInStock = strtolower(trim((string)($variant['inStock'] ?? true)));
                if (!$restore && in_array($variantInStock, ['0', 'false', 'no', 'off', ''], true)) {
                    unset($variant);
                    return 'The selected variant is currently out of stock.';
                }
                $variantStock = $variant['stockQuantity'] ?? $variant['stock_quantity'] ?? null;
                if ($variantStock === '') $variantStock = null;
                if ($variantStock !== null && !is_numeric($variantStock)) {
                    unset($variant);
                    return 'The selected variant has invalid stock data.';
                }
                if (!$restore && $variantStock !== null && (int)$variantStock < $quantity) {
                    unset($variant);
                    return 'There is not enough stock for the selected variant.';
                }
                if ($variantStock !== null) {
                    $newVariantStock = (int)$variantStock + ($restore ? $quantity : -$quantity);
                    if (array_key_exists('stock_quantity', $variant)) $variant['stock_quantity'] = $newVariantStock;
                    if (array_key_exists('stockQuantity', $variant) || !array_key_exists('stock_quantity', $variant)) {
                        $variant['stockQuantity'] = $newVariantStock;
                    }
                    $variant['inStock'] = $newVariantStock > 0;
                }
                break;
            }
            unset($variant);
            if (!$matched && !$restore) return 'The selected variant is no longer available.';
        }

        $newStock = $stock === null ? null : $stock + ($restore ? $requested['quantity'] : -$requested['quantity']);
        $nextInStockBool = $newStock === null
            ? !in_array($inStock, ['0', 'false', 'no', 'off', ''], true)
            : ($newStock > 0);
        if ($pdo) {
            if ($newStock !== null && !$restore) {
                $stmt = $pdo->prepare('UPDATE watches SET stock_quantity = ?, in_stock = ?, variants_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND (stock_quantity IS NULL OR stock_quantity >= ?)');
                $stmt->execute([$newStock, $nextInStockBool ? 1 : 0, json_encode($variants), $watch['id'], $requested['quantity']]);
                if ($stmt->rowCount() !== 1) return 'There is not enough stock to fulfill one or more items.';
            } else {
                $stmt = $pdo->prepare('UPDATE watches SET stock_quantity = ?, in_stock = ?, variants_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                $stmt->execute([$newStock, $nextInStockBool ? 1 : 0, json_encode($variants), $watch['id']]);
                if ($stmt->rowCount() !== 1) return 'Could not update product inventory.';
            }
        } else {
            if ($newStock !== null) {
                if (array_key_exists('stock_quantity', $watches[$watchIndex])) $watches[$watchIndex]['stock_quantity'] = $newStock;
                if (array_key_exists('stockQuantity', $watches[$watchIndex]) || !array_key_exists('stock_quantity', $watches[$watchIndex])) {
                    $watches[$watchIndex]['stockQuantity'] = $newStock;
                }
                $watches[$watchIndex]['inStock'] = $nextInStockBool;
                $watches[$watchIndex]['in_stock'] = $nextInStockBool ? 1 : 0;
            }
            $watches[$watchIndex]['variants'] = $variants;
            if (array_key_exists('variants_json', $watches[$watchIndex])) {
                $watches[$watchIndex]['variants_json'] = json_encode($variants);
            }
        }
    }

    if ($pdo) {
        if ($restore) {
            $stmt = $pdo->prepare("UPDATE order_inventory SET status = 'restored', restored_at = CURRENT_TIMESTAMP WHERE order_id = ? AND status = 'reserved'");
            $stmt->execute([$orderId]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO order_inventory (order_id, items_json, status) VALUES (?, ?, 'reserved')");
            $stmt->execute([$orderId, json_encode($ledgerItems)]);
        }
        pcV2SyncCatalogFromFile($dataDir, $pdo);
        return '';
    }

    if (!jsonWrite($watchesFile, $watches)) return 'Could not save product inventory.';
    if ($restore) {
        $ledger[$orderId]['status'] = 'restored';
        $ledger[$orderId]['restored_at'] = gmdate('c');
    } else {
        $ledger[$orderId] = ['items_json' => json_encode($ledgerItems), 'status' => 'reserved', 'created_at' => gmdate('c')];
    }
    if (!jsonWrite($ledgerFile, $ledger)) {
        jsonWrite($watchesFile, $originalWatches);
        return 'Could not save the inventory reservation.';
    }
    pcV2SyncCatalogFromFile($dataDir, $pdo);
    return '';
}

function pcOrderInventoryStatus($pdo, $dataDir, $orderId) {
    if ($pdo) {
        $stmt = $pdo->prepare('SELECT status FROM order_inventory WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $status = $stmt->fetchColumn();
        return $status === false ? '' : (string)$status;
    }
    $ledger = jsonRead($dataDir . '/order_inventory.json', []);
    return (string)($ledger[$orderId]['status'] ?? '');
}

function pcAuthoritativeOrderPricing($pdo, $dataDir, $orderData, $strict = false) {
    $source = is_array($orderData) ? $orderData : [];
    $trusted = !$strict;
    [$items, $subtotal, $error] = pcAuthoritativeItems($pdo, $dataDir, $source['items'] ?? []);
    if ($error) {
        if ($strict) return [null, $error];
        $items = array_values(array_filter($source['items'] ?? [], 'is_array'));
        $subtotal = round((float)($source['subtotal'] ?? 0), 2);
    }
    $pricing = pcCalculateOrderTotals($pdo, $dataDir, array_merge($source, ['subtotal' => $subtotal]), $trusted);
    if (!empty($pricing['couponError'])) return [null, $pricing['couponError']];
    $pricing['subtotal'] = $subtotal;
    $pricing['total'] = round(max(0.0, $subtotal + (float)($pricing['deliveryFee'] ?? 0) - (float)($pricing['discount'] ?? 0)), 2);
    $pricing['items'] = $items;
    $pricing['pricing_snapshot'] = [
        'subtotal' => $pricing['subtotal'], 'deliveryFee' => $pricing['deliveryFee'],
        'discount' => $pricing['discount'], 'total' => $pricing['total'],
        'freeShipping' => $pricing['freeShipping'] ?? false,
        'freeDeliveryCoupon' => $pricing['freeDeliveryCoupon'] ?? false,
        'code' => strtoupper(trim((string)($source['couponCode'] ?? $source['coupon_code'] ?? ''))),
        'zone' => $pricing['deliveryZone'] ?? '',
        'items' => array_map(function ($item) {
            return [
                'id' => $item['id'] ?? '',
                'ref' => $item['ref'] ?? ($item['sku'] ?? ''),
                'name' => $item['name'] ?? '',
                'variantId' => $item['variantId'] ?? ($item['variant_id'] ?? ''),
                'quantity' => $item['quantity'] ?? 1,
                'price' => $item['price'] ?? 0
            ];
        }, $items),
    ];
    return [$pricing, ''];
}

function pcPayVerifyZiniPay($cfg, $valId, $invoiceId = '') {
    $gateway = is_array($cfg['providers']['gateway'] ?? null) ? $cfg['providers']['gateway'] : [];
    $verifyUrl = trim((string)($gateway['verify_url'] ?? 'https://api.zinipay.com/v1/payment/verify'));
    $apiKey = trim((string)($gateway['api_key'] ?? ''));
    if ($apiKey === '') return [null, 'ZiniPay API key is not configured.'];

    $payload = [];
    if (!empty($valId)) $payload['val_id'] = (string)$valId;
    if (!empty($invoiceId)) $payload['invoice_id'] = (string)$invoiceId;
    if (empty($payload)) return [null, 'No invoice or validation ID provided.'];

    if (!pcAllowedGatewayUrl('verify', $verifyUrl, $cfg, $reason)) {
        return [null, pcGatewayUrlMessage('verify', $verifyUrl, $cfg)];
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($verifyUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'zini-api-key: ' . $apiKey,
            'zinipay-api-key: ' . $apiKey
        ]);
        $response = curl_exec($ch);
        $curlErr = $response === false ? curl_error($ch) : '';
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false) {
            return [null, 'Gateway connection failed' . ($curlErr ? ': ' . $curlErr : '.')];
        }
        $data = $response ? json_decode($response, true) : null;
        if ($httpCode >= 400 || !is_array($data)) {
            $msg = is_array($data) && !empty($data['message']) ? $data['message'] : "HTTP error $httpCode";
            return [null, $msg];
        }
        return [$data, null];
    }

    $context = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 12, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nzini-api-key: $apiKey\r\nzinipay-api-key: $apiKey\r\n",
        'content' => json_encode($payload)
    ]]);
    $raw = @file_get_contents($verifyUrl, false, $context);
    $httpCode = 0;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\b/', $http_response_header[0], $m)) {
        $httpCode = (int)$m[1];
    }
    $data = $raw ? json_decode($raw, true) : null;
    if ($httpCode >= 400 || !is_array($data)) {
        return [null, is_array($data) && !empty($data['message']) ? $data['message'] : 'ZiniPay verification failed.'];
    }
    return [$data, null];
}

function pcPayCreateGatewayCheckout($cfg, $payment, $order) {
    $gateway = is_array($cfg['providers']['gateway'] ?? null) ? $cfg['providers']['gateway'] : [];
    $initUrl = trim((string)($gateway['init_url'] ?? ''));
    $providerName = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string)($gateway['provider'] ?? ''))));
    $initHost = '';
    $initReason = '';
    if (pcAllowedGatewayUrl('init', $initUrl, $cfg, $initReason)) {
        $initParts = parse_url($initUrl);
        $initHost = strtolower(rtrim((string)($initParts['host'] ?? ''), '.'));
    }
    $isZinipay = $providerName === 'zinipay' || ($initHost !== '' && strpos($initHost, 'zinipay.com') !== false);

    if (($cfg['mode'] ?? 'sandbox') !== 'live' && !$isZinipay) {
        return [
            'checkout_url' => '/payment/index.html?token=' . urlencode($payment['id'])
                . (!empty($payment['_session_token']) ? '&session=' . urlencode($payment['_session_token']) : ''),
            'gateway_reference' => 'SANDBOX-' . strtoupper(substr($payment['id'], 0, 10)),
            'error' => null
        ];
    }
    if ($initUrl === '') {
        return ['checkout_url' => '', 'gateway_reference' => '', 'error' => 'Online gateway is not configured yet.'];
    }

    $apiKey = trim((string)($gateway['api_key'] ?? ''));
    $brandDomain = rtrim(trim((string)($gateway['brand_domain'] ?? 'https://poricroma.store')), '/');
    if ($brandDomain !== '' && !pcAllowedGatewayUrl('brand', $brandDomain, $cfg)) $brandDomain = '';
    $origin = pcPayPublicOrigin();
    if ($isZinipay) {
        // ZiniPay requires redirect/cancel/webhook URLs to match the registered brand website domain.
        if (!empty($brandDomain)) {
            $origin = $brandDomain;
        } elseif (!empty($origin) && strpos($origin, 'http') === 0) {
            // Keep active origin
        } else {
            $origin = 'https://poricroma.store';
        }
    }

    if ($isZinipay) {
        $meta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
        $cusName = trim((string)($meta['customer'] ?? ($order['customer'] ?? 'Customer'))) ?: 'Customer';
        $cusPhone = pcNormalizePhone($meta['phone'] ?? ($order['phone'] ?? ''));
        $cusEmail = trim((string)($meta['email'] ?? ($order['email'] ?? '')));
        if ($cusEmail === '') {
            $cleanRef = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string)($order['id'] ?? 'pc')));
            $cusEmail = 'order_' . substr($cleanRef, 0, 8) . '@poricroma.com';
        }
        $ordId = (string)($order['id'] ?? ($payment['order_id'] ?? ''));
        $sessionQs = !empty($payment['_session_token']) ? '&session=' . urlencode((string)$payment['_session_token']) : '';
        $body = [
            'amount' => (float)$payment['amount'],
            'cus_name' => substr($cusName, 0, 100),
            'cus_email' => substr($cusEmail, 0, 100),
            'cus_phone' => substr($cusPhone, 0, 30),
            'redirect_url' => $origin . '/order/index.html?payment=success&token=' . urlencode($payment['id']) . '&order_id=' . urlencode($ordId) . $sessionQs,
            'cancel_url' => $origin . '/order/index.html?payment=failed&token=' . urlencode($payment['id']) . '&order_id=' . urlencode($ordId) . $sessionQs,
            'webhook_url' => $origin . '/api/payments/webhook/zinipay',
            'metadata' => [
                'order_id' => $ordId,
                'payment_id' => (string)$payment['id']
            ]
        ];
        $headers = [
            'Content-Type: application/json',
            'zini-api-key: ' . $apiKey,
            'zinipay-api-key: ' . $apiKey
        ];
    } else {
        $body = [
            'order_id' => (string)($order['id'] ?? ''),
            'payment_id' => $payment['id'],
            'amount' => (float)$payment['amount'],
            'currency' => 'BDT',
            'method' => $payment['method'],
            'store_id' => (string)($gateway['store_id'] ?? ''),
            'callback_url' => $origin . '/api/payments/webhook/gateway',
            'return_url' => $origin . '/payment/index.html?token=' . urlencode($payment['id']) . '&return=1'
                . (!empty($payment['_session_token']) ? '&session=' . urlencode($payment['_session_token']) : ''),
            'customer' => (string)($order['customer'] ?? '')
        ];
        $signature = pcPaySign($body, $gateway['secret'] ?? $apiKey);
        $headers = [
            'Content-Type: application/json',
            'X-Poricroma-Signature: ' . $signature,
            'Authorization: Bearer ' . $apiKey
        ];
    }

    if (!pcAllowedGatewayUrl('init', $initUrl, $cfg, $initReason)) {
        return ['checkout_url' => '', 'gateway_reference' => '', 'error' => pcGatewayUrlMessage('init', $initUrl, $cfg)];
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($initUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $rawResponse = curl_exec($ch);
        $curlErr = $rawResponse === false ? curl_error($ch) : '';
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($rawResponse === false || $httpCode >= 400) {
            return ['checkout_url' => '', 'gateway_reference' => '', 'error' => $curlErr !== '' ? ('Gateway connection error: ' . $curlErr) : ('Gateway HTTP error ' . $httpCode)];
        }
    } else {
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => 12,
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => json_encode($body)
        ]]);
        $rawResponse = @file_get_contents($initUrl, false, $context);
    }

    $result = $rawResponse ? json_decode($rawResponse, true) : null;
    $data = is_array($result['data'] ?? null) ? $result['data'] : (is_array($result) ? $result : []);
    $checkoutUrl = '';
    foreach (['payment_url', 'checkout_url', 'url', 'redirect_url'] as $key) {
        if (!empty($data[$key])) { $checkoutUrl = (string)$data[$key]; break; }
        if (!empty($result[$key])) { $checkoutUrl = (string)$result[$key]; break; }
    }
    $reference = '';
    foreach (['val_id', 'invoice_id', 'reference', 'trx_id', 'transaction_id', 'payment_id', 'id'] as $key) {
        if (!empty($data[$key])) { $reference = (string)$data[$key]; break; }
        if (!empty($result[$key])) { $reference = (string)$result[$key]; break; }
    }
    if ($checkoutUrl === '') {
        return ['checkout_url' => '', 'gateway_reference' => $reference, 'error' => 'Gateway did not return a checkout URL.'];
    }
    if (!pcAllowedGatewayUrl('checkout', $checkoutUrl, $cfg, $checkoutReason)) {
        return ['checkout_url' => '', 'gateway_reference' => $reference, 'error' => pcGatewayUrlMessage('checkout', $checkoutUrl, $cfg)];
    }
    return ['checkout_url' => $checkoutUrl, 'gateway_reference' => $reference, 'error' => null];
}

function pcPayResolveOrderDataForPayment($pdo, $dataDir, $payment) {
    $meta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    if (!empty($meta['draft_id'])) {
        if (empty($meta['draft_token_hash'])) return [null, 'PAYMENT_DRAFT_INVALID'];
        $draft = pcFindPaymentDraft($pdo, $dataDir, $meta['draft_id']);
        if (!$draft || !hash_equals((string)$meta['draft_token_hash'], $draft['token_hash']) || !pcPaymentDraftUsable($draft)) {
            return [null, 'PAYMENT_DRAFT_INVALID'];
        }
        return [$draft['data'], ''];
    }
    $legacy = $meta['order_data'] ?? null;
    return [is_array($legacy) ? $legacy : null, ''];
}

function pcPayCommitPendingOrder($pdo, $ordersFile, &$orders, $payment, $status, $reference, $cfg, &$commitError = null) {
    $commitError = null;
    $dataDir = dirname($ordersFile);
    [$orderData, $draftError] = pcPayResolveOrderDataForPayment($pdo, $dataDir, $payment);
    if ($draftError !== '') return null;
    if (!is_array($orderData)) {
        $commitError = 'The saved payment order data is invalid.';
        return null;
    }
    $ref = strtoupper(trim((string)($orderData['id'] ?? ($orderData['ref'] ?? ($payment['order_id'] ?? '')))));
    if ($ref === '') {
        $ref = 'PC-' . date('is') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    }
    foreach ($orders as $o) {
        if (strtoupper((string)($o['id'] ?? '')) === $ref) {
            $commitError = 'An order with this reference already exists.';
            return null;
        }
    }
    $customer = trim((string)($orderData['customer'] ?? ($payment['meta']['customer'] ?? '')));
    $rawPhone = trim((string)($orderData['phone'] ?? ($payment['meta']['phone'] ?? '')));
    $orderEmail = trim((string)($orderData['email'] ?? ($payment['meta']['email'] ?? '')));
    $destination = trim((string)($orderData['destination'] ?? ''));
    $address = trim((string)($orderData['address'] ?? ''));
    $deliveryZone = trim((string)($orderData['deliveryZone'] ?? ($orderData['delivery_zone'] ?? '')));
    $location = pcNormalizeOrderLocation($orderData);
    $source = pcNormalizeOrderSource($orderData);
    $attribution = pcNormalizeAdAttribution($orderData['attribution'] ?? []);
    $metaPixelEventId = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($orderData['metaPixelEventId'] ?? ($attribution['metaPixelEventId'] ?? '')));
    if ($metaPixelEventId !== '') $attribution['metaPixelEventId'] = substr($metaPixelEventId, 0, 100);

    $orderStatus = $status === 'paid' ? 'confirmed' : 'processing';
    $step = $status === 'paid' ? 1 : 0;
    $now = date('c');
    $placedAt = $orderData['placedAt'] ?? ($orderData['placed_at'] ?? $now);
    $confirmedAt = $orderStatus === 'confirmed' ? $now : '';
    $expectedDelivery = $orderData['expectedDelivery'] ?? ($orderData['expected_delivery'] ?? date('c', time() + 2 * 86400));
    $deliveryFee = (float)($orderData['deliveryFee'] ?? ($orderData['delivery_fee'] ?? 0));
    $discount = (float)($orderData['discount'] ?? 0);
    $discountCode = pcCouponCodeFromSource($orderData);
    $subtotal = (float)($orderData['subtotal'] ?? 0);
    $total = (float)($orderData['total'] ?? ($payment['amount'] ?? ($subtotal + $deliveryFee - $discount)));

    $methodLabel = pcPayMethodLabel($payment['method'] ?? 'online');
    $trxId = (string)($payment['trx_id'] ?? $reference ?? '');
    if ($trxId !== '') $methodLabel .= ' · ' . $trxId;

    $deliveryNote = $status === 'paid'
        ? "Online payment verified via ZiniPay (" . ($payment['provider'] ?? 'zinipay') . "). Order confirmed automatically."
        : "Awaiting payment verification.";

    $items = is_array($orderData['items'] ?? null) ? $orderData['items'] : [];
    $inventoryLock = null;
    if (!$pdo) {
        $inventoryLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if (!$inventoryLock || !flock($inventoryLock, LOCK_EX)) {
            if (is_resource($inventoryLock)) fclose($inventoryLock);
            $commitError = 'Orders are temporarily unavailable while inventory is being updated.';
            return null;
        }
    }
    $inventoryError = pcOrderInventoryChange($pdo, $dataDir, $ref, $items);
    if ($inventoryError !== '') {
        if (is_resource($inventoryLock)) { flock($inventoryLock, LOCK_UN); fclose($inventoryLock); }
        $commitError = $inventoryError;
        return null;
    }
    $paymentMeta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    $pricingSnapshot = $paymentMeta['pricing_snapshot'] ?? ($orderData['pricingSnapshot'] ?? ($orderData['pricing_snapshot'] ?? []));
    if (!is_array($pricingSnapshot)) $pricingSnapshot = [];
    $pricingSnapshotJson = json_encode($pricingSnapshot);
    $timeline = [
        [
            'status' => $orderStatus,
            'step' => $step,
            'title' => $status === 'paid' ? 'Order Placed & Confirmed' : 'Order Placed',
            'time' => $now,
            'note' => $deliveryNote
        ]
    ];

    $newOrder = [
        'id' => $ref,
        'ref' => $ref,
        'customer' => $customer,
        'phone' => $rawPhone,
        'email' => $orderEmail,
        'destination' => $destination,
        'address' => $address,
        'delivery_zone' => $deliveryZone,
        'status' => $orderStatus,
        'step' => $step,
        'placed_at' => $placedAt,
        'expected_delivery' => $expectedDelivery,
        'confirmed_at' => $confirmedAt,
        'dispatched_at' => '',
        'delivered_at' => '',
        'cancelled_at' => '',
        'delivery_fee' => $deliveryFee,
        'discount' => $discount,
        'discount_code' => $discountCode,
        'discountCode' => $discountCode,
        'subtotal' => $subtotal,
        'total' => $total,
        'payment_method' => $methodLabel,
        'payment_status' => $status,
        'payment_reference' => $reference,
        'delivery_note' => $deliveryNote,
        'source' => $source,
        'attribution' => $attribution,
        'attribution_json' => json_encode($attribution),
        'metaPixelEventId' => $attribution['metaPixelEventId'] ?? '',
        'location' => $location,
        'location_json' => json_encode($location),
        'pricingSnapshot' => $pricingSnapshot,
        'pricing_snapshot_json' => $pricingSnapshotJson,
        'items' => $items,
        'timeline' => $timeline,
        'updated_at' => $now
    ];

    array_unshift($orders, $newOrder);
    if (!$pdo && !jsonWrite($ordersFile, $orders)) {
        pcOrderInventoryChange($pdo, $dataDir, $ref, [], true);
        array_shift($orders);
        if (is_resource($inventoryLock)) { flock($inventoryLock, LOCK_UN); fclose($inventoryLock); }
        $commitError = 'Could not save the confirmed order.';
        return null;
    }

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO orders (
                id, ref, customer, phone, email, destination, address, delivery_zone,
                status, step, placed_at, expected_delivery, confirmed_at, dispatched_at, delivered_at, cancelled_at,
                delivery_fee, discount, subtotal, total, payment_method, payment_status, payment_reference, delivery_note, discount_code, source, location_json, attribution_json, pricing_snapshot_json, items_json, timeline_json, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', '', '', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)");
            $stmt->execute([
                $ref, $ref, $customer, $rawPhone, $orderEmail, $destination, $address, $deliveryZone,
                $orderStatus, $step, $placedAt, $expectedDelivery, $confirmedAt,
                $deliveryFee, $discount, $subtotal, $total, $methodLabel, $status, $reference, $deliveryNote, $discountCode, $source,
                json_encode($location), json_encode($attribution), $pricingSnapshotJson, json_encode($items), json_encode($timeline)
            ]);
        } catch (Exception $e) {
            pcOrderInventoryChange($pdo, $dataDir, $ref, [], true);
            array_shift($orders);
            $commitError = 'Could not save the confirmed order.';
            return null;
        }
    }
    $consents = pcLoadConsents($pdo, $dataDir);
    $reminders = pcLoadReminders($pdo, $dataDir);
    pcQueueOrderUpdate($consents, $reminders, $newOrder, 'payment_confirmed', 'paid', (string)$reference, $dataDir, $pdo);
    $paymentMeta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    if (!empty($paymentMeta['draft_id'])) {
        pcConsumePaymentDraft($pdo, $dataDir, $paymentMeta['draft_id'], (string)($payment['id'] ?? ''));
    }
    if (is_resource($inventoryLock)) { flock($inventoryLock, LOCK_UN); fclose($inventoryLock); }
    return $newOrder;
}

function pcPayDecide($pdo, $paymentsFile, $ordersFile, &$payments, &$orders, $index, $status, $note, $cfg, $verifiedBy, &$decisionError = null) {
    $decisionError = null;
    $payment = $payments[$index];
    $originalPayment = $payment;
    $wasPaid = ($payment['status'] ?? '') === 'paid';
    if (in_array($payment['status'] ?? '', ['paid', 'rejected'], true) && $payment['status'] !== $status) return false;
    if (($payment['status'] ?? '') === $status) return true;
    if ($verifiedBy !== 'admin' && !pcPaymentTransitionAllowed($payment['status'] ?? '', $status)) return false;
    $dataDir = dirname($ordersFile);
    if ($status === 'paid') {
        $pendingOrderId = strtoupper((string)($payment['order_id'] ?? ''));
        $pendingOrderExists = false;
        foreach ($orders as $pendingOrder) {
            if (strtoupper((string)($pendingOrder['id'] ?? '')) === $pendingOrderId) { $pendingOrderExists = true; break; }
        }
        if (!$pendingOrderExists) {
            [, $draftError] = pcPayResolveOrderDataForPayment($pdo, $dataDir, $payment);
            if ($draftError !== '') {
                $decisionError = ['code' => $draftError, 'message' => 'The saved payment draft is missing, expired or invalid. The order was not placed.', 'status' => 409];
                return false;
            }
        }
    }
    $ownsTransaction = false;
    if ($pdo && !pcTransactionIsActive($pdo)) {
        pcBeginImmediate($pdo);
        $ownsTransaction = true;
    }
    $now = date('c');
    $payment['status'] = $status;
    $payment['verified_at'] = $status === 'paid' ? $now : '';
    $payment['verified_by'] = $verifiedBy;
    $payment['note'] = pcPaySubstr((string)$note, 0, 300);
    $payment['reference'] = $payment['gateway_reference'] ?? '';
    if (!$payment['reference']) $payment['reference'] = $payment['trx_id'] ?? ($payment['id'] ?? '');
    $timeline = is_array($payment['timeline'] ?? null) ? $payment['timeline'] : [];
    $timeline[] = ['status' => $status, 'title' => 'Payment ' . ucfirst($status), 'time' => $now, 'note' => pcPaySubstr((string)$note, 0, 300)];
    $payment['timeline'] = $timeline;
    $payments[$index] = $payment;

    $orderId = strtoupper((string)($payment['order_id'] ?? ''));
    $orderFound = false;
    foreach ($orders as &$order) {
        if (strtoupper((string)($order['id'] ?? '')) !== $orderId) continue;
        $orderFound = true;
        if ($status === 'paid' && ($order['status'] ?? 'processing') === 'processing') {
            $reservationStatus = pcOrderInventoryStatus($pdo, $dataDir, $orderId);
            if ($reservationStatus !== 'reserved') {
                $inventoryLock = null;
                if (!$pdo) {
                    $inventoryLock = @fopen($dataDir . '/.order-create.lock', 'c+');
                    if (!$inventoryLock || !flock($inventoryLock, LOCK_EX)) {
                        if (is_resource($inventoryLock)) fclose($inventoryLock);
                        if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                        $payments[$index] = $originalPayment;
                        $decisionError = [
                            'code' => 'INVENTORY_CONFLICT',
                            'message' => 'Payment confirmation could not be completed because inventory is busy. Retry verification before retrying payment.',
                            'status' => 409
                        ];
                        unset($order);
                        return false;
                    }
                }
                $orderItems = $order['items'] ?? null;
                if (!is_array($orderItems)) {
                    if (is_resource($inventoryLock)) { flock($inventoryLock, LOCK_UN); fclose($inventoryLock); }
                    if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                    $payments[$index] = $originalPayment;
                    $decisionError = [
                        'code' => 'INVALID_ORDER_ITEMS',
                        'message' => 'Payment confirmation could not be completed because the order item data is invalid.',
                        'status' => 409
                    ];
                    unset($order);
                    return false;
                }
                $inventoryError = $reservationStatus === 'restored'
                    ? 'Inventory for this order was already restored.'
                    : pcOrderInventoryChange($pdo, $dataDir, $orderId, $orderItems);
                if (is_resource($inventoryLock)) { flock($inventoryLock, LOCK_UN); fclose($inventoryLock); }
                if ($inventoryError !== '') {
                    if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                    $payments[$index] = $originalPayment;
                    $decisionError = [
                        'code' => 'INVENTORY_CONFLICT',
                        'message' => 'Payment confirmation could not be completed because stock could not be reserved. Contact support; do not retry the payment.',
                        'status' => 409
                    ];
                    unset($order);
                    return false;
                }
            }
        }
        $label = pcPayMethodLabel($payment['method'] ?? '');
        if (!empty($payment['trx_id'])) $label .= ' · ' . $payment['trx_id'];
        $order['payment_status'] = $status;
        $order['payment_reference'] = $payment['reference'];
        $order['payment_method'] = $label;
        $orderTimeline = is_array($order['timeline'] ?? null) ? $order['timeline'] : [];
        if ($status === 'paid' && ($order['status'] ?? 'processing') === 'processing') {
            $order['status'] = 'confirmed';
            $order['step'] = 1;
            $order['confirmed_at'] = ($order['confirmed_at'] ?? '') ?: $now;
            $orderTimeline[] = ['status' => 'confirmed', 'step' => 1, 'title' => 'Order Confirmed by Customer Desk', 'time' => $now, 'note' => 'Payment verified via Poricroma Pay (' . $label . '). Order confirmed automatically.'];
            $dataDir = dirname($ordersFile);
            $consents = pcLoadConsents($pdo, $dataDir);
            $reminders = pcLoadReminders($pdo, $dataDir);
            pcQueueOrderUpdate($consents, $reminders, $order, 'payment_confirmed', 'paid', (string)($payment['reference'] ?? ''), $dataDir, $pdo);
        }
        $order['timeline'] = $orderTimeline;
        break;
    }
    unset($order);

    if (!$orderFound && $status === 'paid') {
        [$draftOrderData, $draftError] = pcPayResolveOrderDataForPayment($pdo, $dataDir, $payment);
        if ($draftError !== '') {
            if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
            $payments[$index] = $originalPayment;
            $decisionError = ['code' => $draftError, 'message' => 'The saved payment draft is missing, expired or invalid. The order was not placed.', 'status' => 409];
            return false;
        }
        if (!is_array($draftOrderData)) {
            if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
            $payments[$index] = $originalPayment;
            $decisionError = ['code' => 'INVALID_ORDER_DATA', 'message' => 'Payment confirmation could not be completed because the saved order data is invalid.', 'status' => 409];
            return false;
        }
        if (is_array($draftOrderData)) {
            $commitError = null;
            $committedOrder = pcPayCommitPendingOrder(
                $pdo, $ordersFile, $orders, $payment, $status, $payment['reference'], $cfg, $commitError
            );
            if ($commitError !== null) {
                if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $payments[$index] = $originalPayment;
                $decisionError = [
                    'code' => 'INVENTORY_CONFLICT',
                    'message' => 'Payment confirmation could not be completed because stock could not be reserved. Contact support; do not retry the payment.',
                    'status' => 409
                ];
                return false;
            }
            if (!is_array($committedOrder)) {
                if ($ownsTransaction && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $payments[$index] = $originalPayment;
                $decisionError = ['code' => 'ORDER_COMMIT_FAILED', 'message' => 'Payment confirmation could not be completed. Contact support before retrying payment.', 'status' => 500];
                return false;
            }
            $payments[$index]['meta']['tracking_token'] = pcIssueTrackingToken($committedOrder);
            $payments[$index]['meta']['committed_order_id'] = $committedOrder['id'];
        }
    }

    if ($ownsTransaction && pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
    pcPaySavePayments($pdo, $paymentsFile, $payments);
    pcPaySaveOrders($pdo, $ordersFile, $orders, $orderId);

    if ($status === 'paid' && !$wasPaid) {
        $onlineConfirmer = $verifiedBy === 'admin' ? 'Poricroma Store Admin' : 'Poricroma Online Payment System';
        foreach ($orders as $candidate) {
            if (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId) {
                pcSendOrderStatusEmail($candidate, 'confirmed', '', 1, $pdo, dirname($ordersFile), pcPayPublicOrigin(), $onlineConfirmer, true);
                pcSendAdminNewOrderEmail($candidate, $pdo, dirname($ordersFile), pcPayPublicOrigin());
                break;
            }
        }
    }
    return true;
}

function pcPayPublicOrigin() {
    return pcCanonicalOrigin($_SERVER, $_SERVER['REMOTE_ADDR'] ?? '');
}

function pcSendPaymentDecisionError($error) {
    if (!is_array($error)) return;
    pcSendApiError((string)($error['code'] ?? 'PAYMENT_DRAFT_INVALID'),
        (string)($error['message'] ?? 'The order could not be placed from the saved payment draft.'),
        (int)($error['status'] ?? 409));
}

// =========================================================================
// Phase 9: fulfilment & customer communication
// WhatsApp/SMS outbox dispatch (templates, consent suppression, retry /
// dead-letter, receipts), courier adapters (Steadfast/Pathao/RedX + mock)
// with webhook sync, SLA boards + RTO risk, checkout funnel + abandoned
// checkout reminders.
// =========================================================================
function pcPhase9PublicBase() {
    $configured = trim((string)(getenv('PORICROMA_PUBLIC_BASE_URL') ?: ''));
    return rtrim($configured !== '' ? $configured : 'https://poricroma.store', '/');
}

function pcNotificationDefaultTemplates() {
    return [
        'order_placed' => [
            'en' => 'Hi {customer}, thanks for your order {ref} at {store_name}. Total {total} BDT. We will update you when it ships.',
            'bn' => 'হ্যালো {customer}, {store_name}-এ আপনার অর্ডার {ref} গ্রহণ করা হয়েছে। মোট {total} টাকা। শিপমেন্টের সময় জানানো হবে।'
        ],
        'order_status' => [
            'en' => 'Order {ref} status: {status}. Track: {tracking_link}',
            'bn' => 'অর্ডার {ref}-এর অবস্থা: {status}। ট্র্যাক করুন: {tracking_link}'
        ],
        'payment_confirmed' => [
            'en' => 'Payment received for order {ref} ({total} BDT). Thank you!',
            'bn' => 'অর্ডার {ref}-এর পেমেন্ট ({total} টাকা) গৃহীত হয়েছে। ধন্যবাদ!'
        ],
        'back_in_stock' => [
            'en' => '{watch_name} is back in stock at {store_name}. Shop now: {product_link}',
            'bn' => '{watch_name} আবার স্টকে আছে — {store_name}। কিনুন: {product_link}'
        ],
        'abandoned_checkout' => [
            'en' => 'Hi {customer}, your order {ref} ({total} BDT) is waiting. Complete payment securely: {payment_link}',
            'bn' => 'হ্যালো {customer}, আপনার অর্ডার {ref} ({total} টাকা) অপেক্ষা করছে। নিরাপদে পেমেন্ট সম্পন্ন করুন: {payment_link}'
        ],
        'payment_reminder' => [
            'en' => 'Reminder: payment for order {ref} ({total} BDT) is still pending. Pay securely: {payment_link}',
            'bn' => 'মনে করিয়ে দিচ্ছি: অর্ডার {ref}-এর পেমেন্ট ({total} টাকা) এখনো বাকি। নিরাপদে পেমেন্ট করুন: {payment_link}'
        ]
    ];
}

function pcNotificationDefaults() {
    return [
        'enabled' => true,
        'default_lang' => 'en',
        'max_attempts' => 5,
        'retry_backoff_minutes' => 5,
        'abandoned_minutes' => 60,
        'webhook_secret' => '',
        'whatsapp' => [
            'enabled' => true,
            'provider' => 'mock',
            'api_version' => 'v21.0',
            'phone_number_id' => '',
            'access_token' => '',
            'api_url' => 'https://graph.facebook.com'
        ],
        'sms' => [
            'enabled' => true,
            'provider' => 'mock',
            'endpoint' => '',
            'api_key' => '',
            'sender_id' => 'Poricroma',
            'fallback_from_whatsapp' => true
        ],
        'templates' => pcNotificationDefaultTemplates()
    ];
}

function pcNotificationSettings($pdo, $dataDir) {
    $cfg = pcNotificationDefaults();
    $raw = null;
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'notification_settings'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) $raw = $row['value_json'];
        } catch (Exception $e) {}
    }
    if (!$raw && file_exists($dataDir . '/notification_settings.json')) $raw = @file_get_contents($dataDir . '/notification_settings.json');
    $saved = $raw ? json_decode($raw, true) : null;
    if (pcV2Enabled('settings')) {
        $v2Notifications = pcV2Setting($dataDir, 'notification_settings');
        if (is_array($v2Notifications)) $saved = $v2Notifications;
    }
    if (is_array($saved)) {
        foreach ($saved as $key => $value) {
            if (is_array($value) && isset($cfg[$key]) && is_array($cfg[$key])) {
                if ($key === 'templates') {
                    foreach ($value as $tpl => $langs) {
                        if (!is_array($langs)) continue;
                        foreach ($langs as $lang => $text) {
                            if (is_string($text) && $text !== '') $cfg['templates'][$tpl][$lang] = $text;
                        }
                    }
                } else {
                    $cfg[$key] = array_merge($cfg[$key], $value);
                }
            } else {
                $cfg[$key] = $value;
            }
        }
    }
    foreach (['max_attempts'] as $numKey) $cfg[$numKey] = max(1, min(20, (int)($cfg[$numKey] ?? 5)));
    foreach (['retry_backoff_minutes', 'abandoned_minutes'] as $numKey) $cfg[$numKey] = max(0, (int)($cfg[$numKey] ?? 0));
    if (!in_array($cfg['default_lang'] ?? 'en', ['en', 'bn'], true)) $cfg['default_lang'] = 'en';
    if (!in_array($cfg['whatsapp']['provider'] ?? 'mock', ['mock', 'meta'], true)) $cfg['whatsapp']['provider'] = 'mock';
    if (!in_array($cfg['sms']['provider'] ?? 'mock', ['mock', 'http'], true)) $cfg['sms']['provider'] = 'mock';
    return $cfg;
}

function pcNotificationSaveSettings($pdo, $dataDir, $cfg) {
    jsonWrite($dataDir . '/notification_settings.json', $cfg);
    pcV2SyncSetting($dataDir, 'notification_settings', $cfg);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('notification_settings', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([json_encode($cfg, JSON_UNESCAPED_UNICODE)]);
        } catch (Exception $e) {}
    }
}

function pcNotificationMaskSecret($value) {
    $text = (string)($value ?? '');
    return $text === '' ? '' : '••••' . substr($text, -4);
}

function pcNotificationChannelConfigured($cfg, $channel) {
    if ($channel === 'whatsapp') {
        $w = is_array($cfg['whatsapp'] ?? null) ? $cfg['whatsapp'] : [];
        if (empty($w['enabled'])) return false;
        if (($w['provider'] ?? 'mock') === 'mock') return true;
        return trim((string)($w['phone_number_id'] ?? '')) !== '' && trim((string)($w['access_token'] ?? '')) !== '';
    }
    if ($channel === 'sms') {
        $s = is_array($cfg['sms'] ?? null) ? $cfg['sms'] : [];
        if (empty($s['enabled'])) return false;
        if (($s['provider'] ?? 'mock') === 'mock') return true;
        return trim((string)($s['endpoint'] ?? '')) !== '';
    }
    return false;
}

function pcNotificationMask($cfg) {
    $safe = $cfg;
    $wa = is_array($safe['whatsapp'] ?? null) ? $safe['whatsapp'] : [];
    $wa['access_token'] = pcNotificationMaskSecret($wa['access_token'] ?? '');
    $safe['whatsapp'] = $wa;
    $sms = is_array($safe['sms'] ?? null) ? $safe['sms'] : [];
    $sms['api_key'] = pcNotificationMaskSecret($sms['api_key'] ?? '');
    $safe['sms'] = $sms;
    $safe['webhook_secret'] = pcNotificationMaskSecret($safe['webhook_secret'] ?? '');
    $safe['configured'] = [
        'whatsapp' => pcNotificationChannelConfigured($cfg, 'whatsapp'),
        'sms' => pcNotificationChannelConfigured($cfg, 'sms')
    ];
    return $safe;
}

function pcNotificationMerge($cfg, $payload) {
    if (!is_array($payload)) return $cfg;
    if (array_key_exists('enabled', $payload)) $cfg['enabled'] = pcPayBool($payload['enabled']);
    if (array_key_exists('default_lang', $payload)) {
        $lang = strtolower(trim((string)$payload['default_lang']));
        if (in_array($lang, ['en', 'bn'], true)) $cfg['default_lang'] = $lang;
    }
    foreach (['max_attempts', 'retry_backoff_minutes', 'abandoned_minutes'] as $numKey) {
        if (array_key_exists($numKey, $payload)) $cfg[$numKey] = max(0, (int)$payload[$numKey]);
    }
    $webhookSecret = trim((string)($payload['webhook_secret'] ?? ''));
    if ($webhookSecret !== '' && strpos($webhookSecret, '••••') !== 0) $cfg['webhook_secret'] = pcPaySubstr($webhookSecret, 0, 300);

    $wa = is_array($payload['whatsapp'] ?? null) ? $payload['whatsapp'] : [];
    foreach (['enabled'] as $boolKey) if (array_key_exists($boolKey, $wa)) $cfg['whatsapp'][$boolKey] = pcPayBool($wa[$boolKey]);
    if (isset($wa['provider']) && in_array(strtolower((string)$wa['provider']), ['mock', 'meta'], true)) $cfg['whatsapp']['provider'] = strtolower((string)$wa['provider']);
    foreach (['api_version', 'phone_number_id', 'api_url'] as $textKey) {
        if (array_key_exists($textKey, $wa)) $cfg['whatsapp'][$textKey] = pcPaySubstr(trim((string)$wa[$textKey]), 0, 300);
    }
    $token = trim((string)($wa['access_token'] ?? ''));
    if ($token !== '' && strpos($token, '••••') !== 0) $cfg['whatsapp']['access_token'] = pcPaySubstr($token, 0, 600);

    $sms = is_array($payload['sms'] ?? null) ? $payload['sms'] : [];
    foreach (['enabled', 'fallback_from_whatsapp'] as $boolKey) if (array_key_exists($boolKey, $sms)) $cfg['sms'][$boolKey] = pcPayBool($sms[$boolKey]);
    if (isset($sms['provider']) && in_array(strtolower((string)$sms['provider']), ['mock', 'http'], true)) $cfg['sms']['provider'] = strtolower((string)$sms['provider']);
    foreach (['endpoint', 'sender_id'] as $textKey) {
        if (array_key_exists($textKey, $sms)) $cfg['sms'][$textKey] = pcPaySubstr(trim((string)$sms[$textKey]), 0, 300);
    }
    $smsKey = trim((string)($sms['api_key'] ?? ''));
    if ($smsKey !== '' && strpos($smsKey, '••••') !== 0) $cfg['sms']['api_key'] = pcPaySubstr($smsKey, 0, 600);

    $templates = is_array($payload['templates'] ?? null) ? $payload['templates'] : [];
    foreach ($templates as $tpl => $langs) {
        if (!is_array($langs)) continue;
        $tplKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$tpl));
        if ($tplKey === '') continue;
        foreach (['en', 'bn'] as $lang) {
            if (isset($langs[$lang]) && trim((string)$langs[$lang]) !== '') {
                $cfg['templates'][$tplKey][$lang] = pcPaySubstr(trim((string)$langs[$lang]), 0, 800);
            }
        }
    }
    $cfg['max_attempts'] = max(1, min(20, (int)($cfg['max_attempts'] ?? 5)));
    $cfg['retry_backoff_minutes'] = max(0, (int)($cfg['retry_backoff_minutes'] ?? 0));
    $cfg['abandoned_minutes'] = max(0, (int)($cfg['abandoned_minutes'] ?? 0));
    return $cfg;
}

function pcCourierLabels() {
    return ['steadfast' => 'Steadfast Courier', 'pathao' => 'Pathao Courier', 'redx' => 'RedX Logistics'];
}

function pcCourierProviderKey($value) {
    $key = strtolower(trim((string)$value));
    $key = preg_replace('/[^a-z]/', '', $key);
    if (strpos($key, 'steadfast') === 0) return 'steadfast';
    if (strpos($key, 'pathao') === 0) return 'pathao';
    if (strpos($key, 'redx') === 0) return 'redx';
    return '';
}

function pcCourierDefaults() {
    return [
        'enabled' => true,
        'default_provider' => 'steadfast',
        'webhook_secret' => '',
        'sla' => ['unconfirmed_hours' => 2, 'ready_dispatch_hours' => 12, 'overdue_cod_days' => 7],
        'providers' => [
            'steadfast' => [
                'enabled' => true, 'label' => 'Steadfast Courier', 'mock' => true,
                'base_url' => 'https://portal.steadfast.com.bd', 'api_key' => '', 'secret_key' => '',
                'tracking_url' => 'https://steadfast.com.bd/t/{awb}'
            ],
            'pathao' => [
                'enabled' => true, 'label' => 'Pathao Courier', 'mock' => true,
                'base_url' => 'https://courier-api.poricroma.store', 'client_id' => '', 'client_secret' => '',
                'access_token' => '', 'store_id' => '',
                'tracking_url' => 'https://merchant.pathao.com/tracking?consignment_id={awb}'
            ],
            'redx' => [
                'enabled' => true, 'label' => 'RedX Logistics', 'mock' => true,
                'base_url' => 'https://openapi.redx.com.bd', 'api_key' => '',
                'tracking_url' => 'https://redx.com.bd/t/{awb}'
            ]
        ]
    ];
}

function pcCourierSettings($pdo, $dataDir) {
    $cfg = pcCourierDefaults();
    $raw = null;
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'courier_settings'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) $raw = $row['value_json'];
        } catch (Exception $e) {}
    }
    if (!$raw && file_exists($dataDir . '/courier_settings.json')) $raw = @file_get_contents($dataDir . '/courier_settings.json');
    $saved = $raw ? json_decode($raw, true) : null;
    if (pcV2Enabled('settings')) {
        $v2Courier = pcV2Setting($dataDir, 'courier_settings');
        if (is_array($v2Courier)) $saved = $v2Courier;
    }
    if (is_array($saved)) {
        foreach ($saved as $key => $value) {
            if (is_array($value) && isset($cfg[$key]) && is_array($cfg[$key])) {
                if ($key === 'providers') {
                    foreach ($value as $provKey => $provCfg) {
                        if (is_array($provCfg) && isset($cfg['providers'][$provKey])) {
                            $cfg['providers'][$provKey] = array_merge($cfg['providers'][$provKey], $provCfg);
                        }
                    }
                } else {
                    $cfg[$key] = array_merge($cfg[$key], $value);
                }
            } else {
                $cfg[$key] = $value;
            }
        }
    }
    if (!isset($cfg['providers'][pcCourierProviderKey($cfg['default_provider'] ?? '')])) $cfg['default_provider'] = 'steadfast';
    foreach (['unconfirmed_hours', 'ready_dispatch_hours', 'overdue_cod_days'] as $k) {
        $cfg['sla'][$k] = max(0, (int)($cfg['sla'][$k] ?? ($k === 'overdue_cod_days' ? 7 : 2)));
    }
    return $cfg;
}

function pcCourierSaveSettings($pdo, $dataDir, $cfg) {
    jsonWrite($dataDir . '/courier_settings.json', $cfg);
    pcV2SyncSetting($dataDir, 'courier_settings', $cfg);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('courier_settings', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([json_encode($cfg, JSON_UNESCAPED_UNICODE)]);
        } catch (Exception $e) {}
    }
}

function pcCourierProviderSecretFields() {
    return [
        'steadfast' => ['api_key', 'secret_key'],
        'pathao' => ['client_secret', 'access_token'],
        'redx' => ['api_key']
    ];
}

function pcCourierProviderConfigured($cfg, $key) {
    $p = is_array($cfg['providers'][$key] ?? null) ? $cfg['providers'][$key] : [];
    if (empty($p['enabled'])) return false;
    if (!empty($p['mock'])) return false;
    $fields = pcCourierProviderSecretFields()[$key] ?? [];
    foreach ($fields as $field) {
        if (trim((string)($p[$field] ?? '')) !== '') return true;
    }
    return false;
}

function pcCourierMask($cfg) {
    $safe = $cfg;
    $secretFields = pcCourierProviderSecretFields();
    foreach (($safe['providers'] ?? []) as $key => $provider) {
        if (!is_array($provider)) continue;
        foreach (($secretFields[$key] ?? []) as $field) {
            $safe['providers'][$key][$field] = pcNotificationMaskSecret($provider[$field] ?? '');
        }
        $safe['providers'][$key]['configured'] = pcCourierProviderConfigured($cfg, $key);
        $safe['providers'][$key]['mock'] = !pcCourierProviderConfigured($cfg, $key);
    }
    $safe['webhook_secret'] = pcNotificationMaskSecret($safe['webhook_secret'] ?? '');
    return $safe;
}

function pcCourierMerge($cfg, $payload) {
    if (!is_array($payload)) return $cfg;
    if (array_key_exists('enabled', $payload)) $cfg['enabled'] = pcPayBool($payload['enabled']);
    if (array_key_exists('default_provider', $payload)) {
        $key = pcCourierProviderKey($payload['default_provider']);
        if ($key !== '') $cfg['default_provider'] = $key;
    }
    $secret = trim((string)($payload['webhook_secret'] ?? ''));
    if ($secret !== '' && strpos($secret, '••••') !== 0) $cfg['webhook_secret'] = pcPaySubstr($secret, 0, 300);
    $sla = is_array($payload['sla'] ?? null) ? $payload['sla'] : [];
    foreach (['unconfirmed_hours', 'ready_dispatch_hours', 'overdue_cod_days'] as $k) {
        if (array_key_exists($k, $sla)) $cfg['sla'][$k] = max(0, (int)$sla[$k]);
    }
    $secretFields = pcCourierProviderSecretFields();
    $providers = is_array($payload['providers'] ?? null) ? $payload['providers'] : [];
    foreach ($providers as $rawKey => $incoming) {
        $key = pcCourierProviderKey($rawKey);
        if ($key === '' || !is_array($incoming) || !isset($cfg['providers'][$key])) continue;
        if (array_key_exists('enabled', $incoming)) $cfg['providers'][$key]['enabled'] = pcPayBool($incoming['enabled']);
        if (array_key_exists('mock', $incoming)) $cfg['providers'][$key]['mock'] = pcPayBool($incoming['mock']);
        foreach (['label', 'base_url', 'tracking_url', 'store_id', 'client_id'] as $textField) {
            if (array_key_exists($textField, $incoming)) {
                $cfg['providers'][$key][$textField] = pcPaySubstr(trim((string)$incoming[$textField]), 0, 300);
            }
        }
        foreach (($secretFields[$key] ?? []) as $field) {
            if (!array_key_exists($field, $incoming)) continue;
            $value = trim((string)$incoming[$field]);
            if ($value !== '' && strpos($value, '••••') === 0) continue;
            $cfg['providers'][$key][$field] = pcPaySubstr($value, 0, 600);
        }
    }
    return $cfg;
}

function pcOutboxKnownTemplate($template, $settings) {
    return isset($settings['templates'][$template]) && is_array($settings['templates'][$template]);
}

function pcOutboxPurposeFor($template) {
    return $template === 'back_in_stock' ? 'stock_alerts' : 'order_updates';
}

function pcOutboxTemplateText($template, $context, $lang, $settings) {
    $templates = is_array($settings['templates'] ?? null) ? $settings['templates'] : [];
    $defaults = pcNotificationDefaultTemplates();
    $lang = $lang === 'bn' ? 'bn' : 'en';
    $text = $templates[$template][$lang] ?? ($defaults[$template][$lang] ?? '');
    if ($text === '') $text = $templates[$template]['en'] ?? ($defaults[$template]['en'] ?? '');
    $vars = [];
    foreach ((array)$context as $key => $value) {
        if (is_scalar($value)) $vars[(string)$key] = (string)$value;
    }
    $aliases = ['payment_link' => 'paymentLink', 'tracking_link' => 'trackingLink', 'order_id' => 'orderId', 'watch_name' => 'watchName', 'product_link' => 'productLink'];
    foreach ($aliases as $snake => $camel) {
        if (!isset($vars[$snake]) && isset($vars[$camel])) $vars[$snake] = $vars[$camel];
    }
    foreach ($vars as $key => $value) {
        $text = str_replace('{' . $key . '}', $value, $text);
    }
    return trim($text);
}

function pcOutboxResolveContext($record, $recipient, $order, $draft, $settings, $storeSettings) {
    $context = is_array($record['context'] ?? null) ? $record['context'] : [];
    $draftData = is_array($draft['data'] ?? null) ? $draft['data'] : [];
    $order = is_array($order) ? $order : [];
    $name = trim((string)($order['customer'] ?? ($order['customer_name'] ?? ($recipient['name'] ?? ''))));
    if ($name === '') $name = 'Customer';
    $ref = (string)($context['ref'] ?? ($context['orderId'] ?? ($order['ref'] ?? ($order['id'] ?? ($draftData['ref'] ?? ($draftData['id'] ?? ''))))));
    $total = $context['total'] ?? ($order['total'] ?? ($draftData['total'] ?? ($draftData['amount'] ?? '')));
    if (is_numeric($total)) $total = (float)$total == floor((float)$total) ? (string)(int)(float)$total : number_format((float)$total, 2, '.', '');
    $rawStatus = strtolower(trim((string)($context['status'] ?? ($order['status'] ?? ''))));
    $statusLabel = $rawStatus !== '' ? pcOrderStatusTitle($rawStatus) : '';
    $trackingLink = trim((string)($context['trackingLink'] ?? ($context['tracking_link'] ?? '')));
    if ($trackingLink === '' && !empty($order)) {
        $codMeta = is_array($order['codMeta'] ?? null) ? $order['codMeta'] : [];
        if (!empty($codMeta['trackingLink'])) $trackingLink = (string)$codMeta['trackingLink'];
        else $trackingLink = pcOrderTrackingUrl($order);
    }
    $paymentLink = trim((string)($context['paymentLink'] ?? ($context['payment_link'] ?? '')));
    if ($paymentLink === '' && !empty($draft['id'])) $paymentLink = pcPhase9PublicBase() . '/order/';
    $productLink = trim((string)($context['productLink'] ?? ($context['product_link'] ?? '')));
    if ($productLink === '') $productLink = pcPhase9PublicBase() . '/watches/';
    $merged = array_merge($context, [
        'customer' => $name,
        'ref' => $ref,
        'order_id' => $ref,
        'total' => (string)$total,
        'status' => $statusLabel !== '' ? $statusLabel : $rawStatus,
        'tracking_link' => $trackingLink,
        'payment_link' => $paymentLink,
        'product_link' => $productLink,
        'store_name' => (string)($storeSettings['store_name'] ?? 'Poricroma Horology'),
        'watch_name' => (string)($context['watchName'] ?? ($context['watch_name'] ?? 'Your saved timepiece'))
    ]);
    return $merged;
}

function pcOutboxRecipient($record, &$cache, $pdo, $dataDir) {
    $context = is_array($record['context'] ?? null) ? $record['context'] : [];
    $orderId = strtoupper(trim((string)($context['orderId'] ?? ($context['order_id'] ?? ($context['ref'] ?? '')))));
    $order = null;
    if ($orderId !== '') {
        if (!isset($cache['orders_by_ref'])) {
            $cache['orders_by_ref'] = [];
            foreach (($cache['orders'] ?? []) as $cand) {
                if (!is_array($cand)) continue;
                $cache['orders_by_ref'][strtoupper((string)($cand['id'] ?? ''))] = $cand;
                $cache['orders_by_ref'][strtoupper((string)($cand['ref'] ?? ''))] = $cand;
            }
        }
        $order = $cache['orders_by_ref'][$orderId] ?? null;
    }
    $draft = null;
    $draftId = strtoupper(trim((string)($context['draftId'] ?? ($context['draft_id'] ?? ''))));
    if ($draftId !== '') {
        if (!isset($cache['drafts_by_id'])) {
            $cache['drafts_by_id'] = [];
            foreach (($cache['drafts'] ?? []) as $cand) {
                if (is_array($cand) && !empty($cand['id'])) $cache['drafts_by_id'][strtoupper((string)$cand['id'])] = $cand;
            }
        }
        $draft = $cache['drafts_by_id'][$draftId] ?? null;
    }
    $phone = '';
    $email = '';
    $name = '';
    if (is_array($order)) {
        $phone = pcNormalizePhone($order['phone'] ?? ($order['customer_phone'] ?? ''));
        $email = trim((string)($order['email'] ?? ''));
        $name = trim((string)($order['customer'] ?? ($order['customer_name'] ?? '')));
    }
    if (is_array($draft)) {
        $data = is_array($draft['data'] ?? null) ? $draft['data'] : [];
        if ($phone === '') $phone = pcNormalizePhone($data['phone'] ?? ($data['customer_phone'] ?? ''));
        if ($email === '') $email = trim((string)($data['email'] ?? ''));
        if ($name === '') $name = trim((string)($data['customer'] ?? ($data['name'] ?? ($data['customer_name'] ?? ''))));
    }
    if (($phone === '' || $email === '' || $name === '') && !empty($record['customer_key'])) {
        if (!isset($cache['customers'])) $cache['customers'] = pcDeriveCustomers($cache['orders'] ?? [], $dataDir);
        $customer = $cache['customers'][(string)$record['customer_key']] ?? null;
        if (is_array($customer)) {
            if ($phone === '') $phone = pcNormalizePhone($customer['phone'] ?? '');
            if ($email === '') $email = trim((string)($customer['email'] ?? ''));
            if ($name === '') $name = trim((string)($customer['name'] ?? ''));
        }
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
    return ['phone' => pcIsValidBdPhone($phone) ? $phone : '', 'email' => $email, 'name' => $name, 'order' => $order, 'draft' => $draft];
}

function pcOutboxHttpJson($url, $headers, $body, $timeout = 8) {
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT => $timeout
        ]);
        $response = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false) return [false, 0, '', $error !== '' ? $error : 'HTTP request failed'];
        return [$status >= 200 && $status < 300, $status, (string)$response, $status >= 200 && $status < 300 ? '' : 'HTTP ' . $status];
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n" . implode("\r\n", $headers) . "\r\n",
        'content' => $body,
        'timeout' => $timeout,
        'ignore_errors' => true
    ]]);
    $response = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $match)) $status = (int)$match[1];
    }
    if ($response === false) return [false, $status, '', 'HTTP request failed'];
    return [$status >= 200 && $status < 300, $status, (string)$response, $status >= 200 && $status < 300 ? '' : 'HTTP ' . $status];
}

function pcOutboxSendWhatsApp($cfg, $phone, $text) {
    $wa = is_array($cfg['whatsapp'] ?? null) ? $cfg['whatsapp'] : [];
    if (empty($wa['enabled'])) return ['ok' => false, 'error' => 'WhatsApp is disabled'];
    $provider = strtolower((string)($wa['provider'] ?? 'mock'));
    if ($provider === 'mock') {
        return ['ok' => true, 'provider' => 'whatsapp:mock', 'message_id' => 'mock-wa-' . bin2hex(random_bytes(5))];
    }
    $phoneId = trim((string)($wa['phone_number_id'] ?? ''));
    $token = trim((string)($wa['access_token'] ?? ''));
    if ($phoneId === '' || $token === '') return ['ok' => false, 'error' => 'WhatsApp Cloud API credentials missing'];
    $apiVersion = preg_replace('/[^a-zA-Z0-9.]/', '', (string)($wa['api_version'] ?? 'v21.0')) ?: 'v21.0';
    $base = rtrim(trim((string)($wa['api_url'] ?? 'https://graph.facebook.com')) ?: 'https://graph.facebook.com', '/');
    $to = strpos($phone, '0') === 0 ? '88' . substr($phone, 1) : $phone;
    $payload = json_encode([
        'messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $text]
    ], JSON_UNESCAPED_UNICODE);
    [$ok, $status, $response, $error] = pcOutboxHttpJson($base . '/' . $apiVersion . '/' . rawurlencode($phoneId) . '/messages',
        ['Authorization: Bearer ' . $token], $payload);
    if (!$ok) return ['ok' => false, 'error' => $error !== '' ? $error : 'WhatsApp send failed'];
    $decoded = json_decode($response, true);
    $messageId = is_array($decoded) ? (string)($decoded['messages'][0]['id'] ?? '') : '';
    return ['ok' => true, 'provider' => 'whatsapp:meta', 'message_id' => $messageId];
}

function pcOutboxSendSms($cfg, $phone, $text) {
    $sms = is_array($cfg['sms'] ?? null) ? $cfg['sms'] : [];
    if (empty($sms['enabled'])) return ['ok' => false, 'error' => 'SMS is disabled'];
    $provider = strtolower((string)($sms['provider'] ?? 'mock'));
    if ($provider === 'mock') {
        return ['ok' => true, 'provider' => 'sms:mock', 'message_id' => 'mock-sms-' . bin2hex(random_bytes(5))];
    }
    $endpoint = trim((string)($sms['endpoint'] ?? ''));
    if ($endpoint === '') return ['ok' => false, 'error' => 'SMS endpoint is not configured'];
    $headers = [];
    $apiKey = trim((string)($sms['api_key'] ?? ''));
    if ($apiKey !== '') $headers[] = 'Authorization: Bearer ' . $apiKey;
    $payload = json_encode([
        'to' => $phone,
        'from' => (string)($sms['sender_id'] ?? 'Poricroma'),
        'message' => $text
    ], JSON_UNESCAPED_UNICODE);
    [$ok, $status, $response, $error] = pcOutboxHttpJson($endpoint, $headers, $payload);
    if (!$ok) return ['ok' => false, 'error' => $error !== '' ? $error : 'SMS send failed'];
    $decoded = json_decode($response, true);
    $messageId = is_array($decoded) ? (string)($decoded['id'] ?? ($decoded['message_id'] ?? ($decoded['request_id'] ?? ''))) : '';
    return ['ok' => true, 'provider' => 'sms:http', 'message_id' => $messageId];
}

function pcOutboxSendEmail($emailCfg, $to, $subject, $text) {
    $cfg = pcEmailCfgForRole($emailCfg, 'customer_status');
    if (empty($cfg['enabled'])) return ['ok' => false, 'error' => 'Email delivery is disabled'];
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $from = trim((string)($cfg['from_email'] ?? ''));
    $user = trim((string)($cfg['smtp_user'] ?? ''));
    if ($host === '' || $from === '' || ($user !== '' && (string)($cfg['smtp_password'] ?? '') === '')) {
        return ['ok' => false, 'error' => 'Email SMTP configuration is incomplete'];
    }
    $headers = 'From: ' . pcEmailHeaderSafe((string)($cfg['from_name'] ?? 'Poricroma')) . ' <' . pcEmailHeaderSafe($from) . ">\r\n"
        . 'To: ' . pcEmailHeaderSafe($to) . "\r\n"
        . 'Subject: ' . pcEmailHeaderSafe($subject) . "\r\n"
        . 'Reply-To: ' . pcEmailHeaderSafe((string)($cfg['reply_to'] ?? '')) . "\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    try {
        pcSmtpSendMessage($cfg, $to, $headers, $text);
        return ['ok' => true, 'provider' => 'email:smtp', 'message_id' => 'smtp-' . bin2hex(random_bytes(5))];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'SMTP delivery failed: ' . substr($e->getMessage(), 0, 180)];
    }
}

function pcOutboxAttempt($record, $settings, $consents, $emailSettings, $storeSettings, &$cache, $pdo, $dataDir) {
    if (empty($settings['enabled'])) {
        $record['error'] = 'Notifications are disabled globally';
        return $record;
    }
    $template = (string)($record['template'] ?? '');
    $purpose = pcOutboxPurposeFor($template);
    $recordChannel = strtolower((string)($record['channel'] ?? 'whatsapp'));
    $consented = pcConsentActiveForChannel($consents, (string)($record['customer_key'] ?? ''), $purpose, $recordChannel)
        || ($recordChannel === 'whatsapp' && !empty($settings['sms']['fallback_from_whatsapp'])
            && pcConsentActiveForChannel($consents, (string)($record['customer_key'] ?? ''), $purpose, 'sms'));
    $record['attempts'] = (int)($record['attempts'] ?? 0) + 1;
    $record['last_attempt_at'] = gmdate('c');
    $maxAttempts = max(1, (int)($settings['max_attempts'] ?? 5));
    if (!$consented) {
        $record['status'] = 'suppressed';
        $record['error'] = 'No active consent for ' . $purpose;
        return $record;
    }
    if (!isset($cache['orders'])) $cache['orders'] = pcLoadAllOrders($pdo, $dataDir);
    if (!isset($cache['drafts'])) $cache['drafts'] = pcLoadPaymentDrafts($pdo, $dataDir);
    $recipient = pcOutboxRecipient($record, $cache, $pdo, $dataDir);
    $order = $recipient['order'];
    $draft = $recipient['draft'];
    $context = pcOutboxResolveContext($record, $recipient, $order, $draft, $settings, $storeSettings);
    $lang = (string)($record['lang'] ?? '');
    if (!in_array($lang, ['en', 'bn'], true)) $lang = (string)($settings['default_lang'] ?? 'en');
    $text = pcOutboxTemplateText($template, $context, $lang, $settings);
    if ($text === '') {
        $record['status'] = 'skipped';
        $record['error'] = 'Template text is empty';
        return $record;
    }
    $channel = strtolower((string)($record['channel'] ?? 'whatsapp'));
    $result = ['ok' => false, 'error' => 'Unsupported channel'];
    $attemptedErrors = [];
    if ($channel === 'whatsapp') {
        if ($recipient['phone'] === '') {
            $attemptedErrors[] = 'No valid customer phone';
        } elseif (pcNotificationChannelConfigured($settings, 'whatsapp')) {
            $result = pcOutboxSendWhatsApp($settings, $recipient['phone'], $text);
            if (!$result['ok']) $attemptedErrors[] = (string)($result['error'] ?? 'WhatsApp failed');
        } else {
            $attemptedErrors[] = 'WhatsApp not configured';
        }
        if (!$result['ok'] && !empty($settings['sms']['fallback_from_whatsapp']) && pcNotificationChannelConfigured($settings, 'sms') && $recipient['phone'] !== '') {
            $fallback = pcOutboxSendSms($settings, $recipient['phone'], $text);
            if ($fallback['ok']) $result = $fallback;
            else $attemptedErrors[] = (string)($fallback['error'] ?? 'SMS fallback failed');
        }
    } elseif ($channel === 'sms') {
        if ($recipient['phone'] === '') {
            $result = ['ok' => false, 'error' => 'No valid customer phone'];
        } else {
            $result = pcOutboxSendSms($settings, $recipient['phone'], $text);
        }
    } elseif ($channel === 'email') {
        if ($recipient['email'] === '') {
            $result = ['ok' => false, 'error' => 'No valid customer email'];
        } else {
            $subject = (string)($context['ref'] ?? 'Poricroma') . ' · ' . ucwords(str_replace('_', ' ', $template));
            $result = pcOutboxSendEmail($emailSettings, $recipient['email'], $subject, $text);
        }
    }
    if ($result['ok']) {
        $record['status'] = 'sent';
        $record['sent_at'] = gmdate('c');
        $record['error'] = '';
        $record['provider'] = (string)($result['provider'] ?? '');
        $record['provider_message_id'] = (string)($result['message_id'] ?? '');
        $record['delivery_status'] = 'sent';
        $record['delivered_at'] = '';
    } else {
        $message = (string)($result['error'] ?? 'Delivery failed');
        if ($attemptedErrors) $message = implode('; ', array_unique(array_merge($attemptedErrors, [$message])));
        $record['error'] = substr($message, 0, 300);
        $record['status'] = $record['attempts'] >= $maxAttempts ? 'dead' : 'failed';
    }
    return $record;
}

function pcOutboxDispatchBatch($pdo, $dataDir, $limit = 50, $onlyId = '', $force = false) {
    $lock = @fopen($dataDir . '/.outbox-dispatch.lock', 'c+');
    if ($lock) @flock($lock, LOCK_EX);
    $settings = pcNotificationSettings($pdo, $dataDir);
    $storeSettings = pcStoreSettings($pdo, $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $emailSettings = pcEmailSettings($pdo, $dataDir);
    $records = pcLoadReminders($pdo, $dataDir);
    $cache = [];
    $maxAttempts = max(1, (int)($settings['max_attempts'] ?? 5));
    $backoff = max(0, (int)($settings['retry_backoff_minutes'] ?? 5)) * 60;
    $limit = max(1, min(200, (int)$limit));
    $summary = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0, 'suppressed' => 0, 'skipped' => 0];
    $results = [];
    $changed = false;
    $now = time();
    foreach ($records as $index => $record) {
        if ($summary['processed'] >= $limit) break;
        if ($onlyId !== '' && strcasecmp((string)($record['id'] ?? ''), $onlyId) !== 0) continue;
        $template = (string)($record['template'] ?? '');
        if (!pcOutboxKnownTemplate($template, $settings)) { $summary['skipped']++; continue; }
        $status = strtolower((string)($record['status'] ?? 'queued'));
        $attempts = (int)($record['attempts'] ?? 0);
        $eligible = $status === 'queued' || ($status === 'failed' && $attempts < $maxAttempts);
        if (!$eligible) { $summary['skipped']++; continue; }
        if ($status === 'failed' && !$force && $backoff > 0) {
            $last = strtotime((string)($record['last_attempt_at'] ?? ''));
            if ($last !== false && ($now - $last) < $backoff) { $summary['skipped']++; continue; }
        }
        $updated = pcOutboxAttempt($record, $settings, $consents, $emailSettings, $storeSettings, $cache, $pdo, $dataDir);
        $records[$index] = pcNormalizeReminder($updated);
        $changed = true;
        $summary['processed']++;
        $finalStatus = (string)$records[$index]['status'];
        if ($finalStatus === 'sent') $summary['sent']++;
        elseif ($finalStatus === 'dead') { $summary['dead']++; $summary['failed']++; }
        elseif ($finalStatus === 'suppressed') $summary['suppressed']++;
        else $summary['failed']++;
        $results[] = [
            'id' => $records[$index]['id'] ?? '',
            'template' => $template,
            'channel' => $records[$index]['channel'] ?? '',
            'status' => $finalStatus,
            'attempts' => (int)($records[$index]['attempts'] ?? 0),
            'provider' => $records[$index]['provider'] ?? '',
            'provider_message_id' => $records[$index]['provider_message_id'] ?? '',
            'error' => $records[$index]['error'] ?? ''
        ];
    }
    if ($changed) pcSaveReminders($pdo, $dataDir, $records);
    if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    return ['success' => true, 'processed' => $summary['processed'], 'sent' => $summary['sent'],
        'failed' => $summary['failed'], 'dead' => $summary['dead'], 'suppressed' => $summary['suppressed'],
        'skipped' => $summary['skipped'], 'results' => $results];
}

function pcOutboxRetryRecord($pdo, $dataDir, $id) {
    $records = pcLoadReminders($pdo, $dataDir);
    $saved = null;
    foreach ($records as &$record) {
        if (strcasecmp((string)($record['id'] ?? ''), (string)$id) !== 0) continue;
        $record['status'] = 'queued';
        $record['attempts'] = 0;
        $record['error'] = '';
        $record['last_attempt_at'] = '';
        $record['sent_at'] = '';
        $record['delivered_at'] = '';
        $record['delivery_status'] = '';
        $record['provider'] = '';
        $record['provider_message_id'] = '';
        $record = pcNormalizeReminder($record);
        $saved = $record;
        break;
    }
    unset($record);
    if ($saved) pcSaveReminders($pdo, $dataDir, $records);
    return $saved;
}

function pcOutboxApplyReceipt($pdo, $dataDir, $payload) {
    $id = trim((string)($payload['id'] ?? ($payload['outbox_id'] ?? '')));
    $messageId = trim((string)($payload['provider_message_id'] ?? ($payload['message_id'] ?? '')));
    $status = strtolower(trim((string)($payload['status'] ?? ($payload['delivery_status'] ?? ''))));
    $map = ['delivered' => 'delivered', 'read' => 'read', 'sent' => 'sent', 'failed' => 'failed',
        'undelivered' => 'failed', 'bounced' => 'failed', 'rejected' => 'failed'];
    $deliveryStatus = $map[$status] ?? '';
    if ($deliveryStatus === '') return [null, 'UNSUPPORTED_RECEIPT_STATUS'];
    $records = pcLoadReminders($pdo, $dataDir);
    $saved = null;
    foreach ($records as &$record) {
        $match = ($id !== '' && strcasecmp((string)($record['id'] ?? ''), $id) === 0)
            || ($messageId !== '' && (string)($record['provider_message_id'] ?? '') === $messageId);
        if (!$match) continue;
        $record['delivery_status'] = $deliveryStatus;
        if (in_array($deliveryStatus, ['delivered', 'read'], true)) {
            if (empty($record['delivered_at'])) $record['delivered_at'] = gmdate('c');
            if (($record['status'] ?? '') !== 'sent') {
                $record['status'] = 'sent';
                if (empty($record['sent_at'])) $record['sent_at'] = gmdate('c');
            }
            $record['error'] = '';
        } else {
            $record['error'] = substr((string)($payload['error'] ?? ('Provider reported ' . $deliveryStatus)), 0, 300);
            if ($deliveryStatus === 'failed') $record['status'] = 'failed';
        }
        $record = pcNormalizeReminder($record);
        $saved = $record;
        break;
    }
    unset($record);
    if ($saved) pcSaveReminders($pdo, $dataDir, $records);
    return [$saved, ''];
}

function pcCourierProviderConfig($cfg, $provider) {
    $key = pcCourierProviderKey($provider);
    if ($key === '') return [null, ''];
    if (empty($cfg['enabled'])) return [null, 'Courier integration is disabled'];
    $pcfg = is_array($cfg['providers'][$key] ?? null) ? $cfg['providers'][$key] : [];
    if (empty($pcfg['enabled'])) return [null, 'Courier provider is disabled'];
    return [$pcfg, ''];
}

function pcCourierTrackingLink($pcfg, $awb) {
    $template = trim((string)($pcfg['tracking_url'] ?? ''));
    if ($template === '') return '';
    return str_replace('{awb}', rawurlencode((string)$awb), $template);
}

function pcCourierCreateConsignment($cfg, $provider, $order) {
    $key = pcCourierProviderKey($provider);
    [$pcfg, $err] = pcCourierProviderConfig($cfg, $key);
    if (!$pcfg) return ['success' => false, 'error' => $err ?: 'Unsupported courier provider'];
    $orderId = (string)($order['id'] ?? ($order['ref'] ?? ''));
    $total = (float)($order['total'] ?? 0);
    $paymentMethod = strtolower((string)($order['payment_method'] ?? ($order['paymentMethod'] ?? 'cod')));
    $isCod = $paymentMethod === '' || strpos($paymentMethod, 'cod') !== false || strpos($paymentMethod, 'cash') !== false;
    $codAmount = $isCod ? round($total, 2) : 0;
    $isMock = !empty($pcfg['mock']) || !pcCourierProviderConfigured($cfg, $key);
    if ($isMock) {
        $prefix = strtoupper(substr($key, 0, 3));
        $awb = 'MOCK-' . $prefix . '-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $orderId), -8) ?: bin2hex(random_bytes(3)));
        return ['success' => true, 'mocked' => true, 'provider' => $key, 'awb' => $awb,
            'tracking_link' => pcCourierTrackingLink($pcfg, $awb), 'label' => (string)($pcfg['label'] ?? $key)];
    }
    $base = rtrim(trim((string)($pcfg['base_url'] ?? '')), '/');
    if ($base === '') return ['success' => false, 'error' => 'Courier base URL is not configured'];
    $customer = (string)($order['customer'] ?? ($order['customer_name'] ?? ''));
    $phone = pcNormalizePhone($order['phone'] ?? '');
    $address = (string)($order['address'] ?? '');
    $destination = (string)($order['destination'] ?? '');
    $headers = [];
    if ($key === 'steadfast') {
        $url = $base . '/api/v1/create_order';
        $headers[] = 'Api-Key: ' . (string)($pcfg['api_key'] ?? '');
        $headers[] = 'Secret-Key: ' . (string)($pcfg['secret_key'] ?? '');
        $payload = ['invoice' => $orderId, 'recipient_name' => $customer, 'recipient_phone' => $phone,
            'recipient_address' => trim($address . ($destination !== '' ? ', ' . $destination : '')),
            'cod_amount' => $codAmount, 'note' => (string)($order['delivery_note'] ?? '')];
    } elseif ($key === 'pathao') {
        $token = trim((string)($pcfg['access_token'] ?? '')) ?: trim((string)($pcfg['client_secret'] ?? ''));
        $url = $base . '/aladdin/api/v1/orders';
        $headers[] = 'Authorization: Bearer ' . $token;
        $itemCount = 0;
        foreach ((array)($order['items'] ?? []) as $item) if (is_array($item)) $itemCount += max(1, (int)($item['quantity'] ?? 1));
        $payload = ['store_id' => (string)($pcfg['store_id'] ?? ''), 'merchant_order_id' => $orderId,
            'recipient_name' => $customer, 'recipient_phone' => $phone, 'recipient_address' => $address,
            'item_quantity' => max(1, $itemCount), 'delivery_type' => 48, 'item_weight' => 0.5,
            'amount_to_collect' => $codAmount];
    } else {
        $url = $base . '/v1.0.0-beta/parcel';
        $headers[] = 'API-ACCESS-TOKEN: Bearer ' . (string)($pcfg['api_key'] ?? '');
        $payload = ['customer_name' => $customer, 'customer_phone' => $phone,
            'delivery_area' => $destination !== '' ? $destination : $address, 'customer_address' => $address,
            'cash_collection_amount' => $codAmount, 'parcel_weight' => 0.5, 'value' => round($total, 2)];
    }
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    [$ok, $status, $response, $error] = pcOutboxHttpJson($url, $headers, $body);
    $decoded = json_decode($response, true);
    if (is_array($decoded) && isset($decoded['status']) && (int)$decoded['status'] >= 400) {
        $ok = false;
        $error = (string)($decoded['message'] ?? $decoded['error'] ?? ('Courier API status ' . $decoded['status']));
    }
    if (!$ok) return ['success' => false, 'error' => $error !== '' ? $error : 'Courier API request failed'];
    $awb = '';
    if ($key === 'steadfast') {
        $awb = (string)($decoded['consignment']['tracking_code'] ?? ($decoded['consignment']['consignment_id'] ?? ''));
    } elseif ($key === 'pathao') {
        $awb = (string)($decoded['data']['consignment_id'] ?? ($decoded['data']['tracking_code'] ?? ''));
    } else {
        $awb = (string)($decoded['tracking_id'] ?? ($decoded['awb'] ?? ''));
    }
    if ($awb === '') return ['success' => false, 'error' => 'Courier API did not return an AWB'];
    return ['success' => true, 'mocked' => false, 'provider' => $key, 'awb' => $awb,
        'tracking_link' => pcCourierTrackingLink($pcfg, $awb), 'label' => (string)($pcfg['label'] ?? $key)];
}

function pcCourierApplyTrackingUpdate($order, $provider, $payload, $eventKey = '') {
    $labels = pcCourierLabels();
    $key = pcCourierProviderKey($provider);
    $cod = pcNormalizeCodMeta($order['codMeta'] ?? []);
    if (!empty($labels[$key])) $cod['courier'] = $labels[$key];
    $trackingCode = trim((string)($payload['awb'] ?? ($payload['tracking_code'] ?? ($payload['consignment_id'] ?? ''))));
    if ($trackingCode !== '' && $cod['awb'] === '') $cod['awb'] = pcCodText($trackingCode, 80);
    $rawStatus = strtolower(trim((string)($payload['status'] ?? ($payload['delivery_status'] ?? ($payload['event'] ?? '')))));
    $rawStatus = str_replace([' ', '-'], '_', $rawStatus);
    $currentStatus = pcNormalizeOrderStatus($order['status'] ?? 'processing');
    $targetStatus = '';
    $timelineTitle = '';
    if (in_array($rawStatus, ['delivered', 'delivered_success', 'delivery_completed'], true)) {
        $targetStatus = 'delivered';
        $timelineTitle = 'Delivered by courier';
    } elseif (in_array($rawStatus, ['in_transit', 'picked', 'picked_up', 'shipped', 'dispatched', 'out_for_delivery'], true)) {
        $targetStatus = 'in_transit';
        $timelineTitle = 'Courier pickup / in transit';
    } elseif (in_array($rawStatus, ['ndr', 'attempt_failed', 'delivery_failed', 'hold', 'on_hold', 'failed_delivery'], true)) {
        $timelineTitle = 'Delivery attempt failed (NDR)';
        $cod['codStatus'] = 'exception';
        $attemptsIn = isset($payload['attempts']) && is_numeric($payload['attempts']) ? (int)$payload['attempts'] : ((int)$cod['attempts'] + 1);
        $cod['attempts'] = max((int)$cod['attempts'], $attemptsIn);
        $reasonRaw = strtolower(trim((string)($payload['ndr_reason'] ?? ($payload['reason'] ?? ''))));
        $reasonMap = ['customer_unreachable' => 'customer_unreachable', 'unreachable' => 'customer_unreachable',
            'wrong_number' => 'wrong_number', 'address_incomplete' => 'address_incomplete', 'incomplete_address' => 'address_incomplete',
            'customer_not_available' => 'customer_not_available', 'not_available' => 'customer_not_available',
            'customer_refused' => 'customer_refused', 'refused' => 'customer_refused',
            'product_concern' => 'product_concern', 'duplicate_order' => 'duplicate_order', 'duplicate' => 'duplicate_order'];
        if ($key === 'steadfast' && strpos($reasonRaw, 'unreach') !== false) $reasonRaw = 'customer_unreachable';
        $cod['ndrReason'] = $reasonMap[$reasonRaw] ?? ($reasonRaw !== '' ? 'other' : $cod['ndrReason']);
        $note = trim((string)($payload['ndr_note'] ?? ($payload['note'] ?? '')));
        if ($note !== '') $cod['ndrNote'] = pcCodText($note, 240);
        if ($currentStatus === 'confirmed') $targetStatus = 'in_transit';
    } elseif (in_array($rawStatus, ['returned', 'rto', 'return_to_origin', 'returned_to_origin', 'return'], true)) {
        $targetStatus = 'returned';
        $timelineTitle = 'Returned to origin (RTO)';
        $cod['codStatus'] = 'exception';
    } elseif (in_array($rawStatus, ['cancelled', 'canceled', 'cancel'], true)) {
        $targetStatus = 'cancelled';
        $timelineTitle = 'Cancelled by courier';
    } elseif (in_array($rawStatus, ['collected', 'remitted', 'reconciled'], true)) {
        $timelineTitle = 'COD ' . $rawStatus;
    } elseif ($rawStatus !== '') {
        $timelineTitle = 'Courier update: ' . $rawStatus;
    }
    $codStatusIn = strtolower(trim((string)($payload['cod_status'] ?? ($payload['codStatus'] ?? ''))));
    if (in_array($codStatusIn, ['pending', 'with_courier', 'collected', 'remitted', 'reconciled', 'exception'], true)) {
        $cod['codStatus'] = $codStatusIn;
        if ($codStatusIn === 'reconciled' && $cod['reconciledAt'] === '') $cod['reconciledAt'] = gmdate('c');
    }
    if ($targetStatus === 'delivered' && in_array($cod['codStatus'], ['', 'pending', 'with_courier'], true)) $cod['codStatus'] = 'collected';
    $note = trim((string)($payload['note'] ?? ''));
    if ($note === '') {
        $parts = [];
        if (!empty($labels[$key])) $parts[] = $labels[$key];
        if ($cod['awb'] !== '') $parts[] = 'AWB ' . $cod['awb'];
        if ($cod['ndrReason'] !== '') $parts[] = 'NDR: ' . $cod['ndrReason'];
        if ($cod['attempts'] > 0) $parts[] = 'Attempts: ' . $cod['attempts'];
        if ($cod['codStatus'] !== '') $parts[] = 'COD: ' . $cod['codStatus'];
        $note = implode(' · ', $parts);
    }
    $statusChanged = false;
    if ($targetStatus !== '' && $targetStatus !== $currentStatus && pcOrderStatusTransitionAllowed($currentStatus, $targetStatus)) {
        $order['status'] = $targetStatus;
        $order['step'] = ['processing' => 0, 'confirmed' => 1, 'in_transit' => 2, 'delivered' => 3, 'cancelled' => 1, 'returned' => 3][$targetStatus] ?? 0;
        $statusChanged = true;
        if ($targetStatus === 'delivered') $order['delivered_at'] = gmdate('c');
        if ($targetStatus === 'cancelled') $order['cancelled_at'] = gmdate('c');
    }
    $order['codMeta'] = pcNormalizeCodMeta($cod);
    $timeline = is_array($order['timeline'] ?? null) ? $order['timeline'] : [];
    $timeline[] = [
        'status' => (string)($order['status'] ?? 'processing'),
        'step' => (int)($order['step'] ?? 0),
        'title' => $timelineTitle !== '' ? $timelineTitle : 'Courier update',
        'time' => gmdate('c'),
        'note' => substr($note, 0, 240),
        'source' => 'courier:' . $key
    ];
    $order['timeline'] = $timeline;
    $order['updated_at'] = gmdate('c');
    return [$order, $statusChanged, $targetStatus];
}

function pcSaveOrderAfterCourier($pdo, $dataDir, $orders, $order) {
    jsonWrite($dataDir . '/orders.json', $orders);
    pcV2RebuildOrders($dataDir, $orders);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("UPDATE orders SET status = ?, step = ?, cod_meta_json = ?, timeline_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?");
            $stmt->execute([
                (string)($order['status'] ?? 'processing'),
                (int)($order['step'] ?? 0),
                json_encode($order['codMeta'] ?? pcNormalizeCodMeta([])),
                json_encode($order['timeline'] ?? []),
                strtoupper((string)($order['id'] ?? ''))
            ]);
        } catch (Exception $e) {}
    }
}

function pcCourierApplyEvent($pdo, $dataDir, $provider, $payload, $eventKey = '') {
    $providerKey = pcCourierProviderKey($provider);
    if ($providerKey === '') return ['success' => false, 'status' => 400, 'code' => 'UNSUPPORTED_PROVIDER', 'error' => 'Unsupported courier provider.'];
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $matchId = strtoupper(trim((string)($payload['order_id'] ?? ($payload['invoice'] ?? ($payload['merchant_order_id'] ?? '')))));
    $matchAwb = strtoupper(trim((string)($payload['awb'] ?? ($payload['tracking_code'] ?? ($payload['consignment_id'] ?? ($payload['tracking_id'] ?? ''))))));
    $index = null;
    foreach ($orders as $i => $candidate) {
        if (!is_array($candidate)) continue;
        $candId = strtoupper((string)($candidate['id'] ?? ''));
        $candRef = strtoupper((string)($candidate['ref'] ?? ''));
        $candAwb = strtoupper((string)($candidate['codMeta']['awb'] ?? ''));
        if ($matchId !== '' && ($matchId === $candId || $matchId === $candRef)) { $index = $i; break; }
        if ($matchAwb !== '' && $matchAwb === $candAwb) { $index = $i; break; }
    }
    if ($index === null) return ['success' => false, 'status' => 404, 'code' => 'ORDER_NOT_FOUND', 'error' => 'No order matches this courier event.'];
    [$updated, $statusChanged, $targetStatus] = pcCourierApplyTrackingUpdate($orders[$index], $providerKey, $payload, $eventKey);
    $orders[$index] = $updated;
    if ($targetStatus === 'cancelled') {
        try { pcOrderInventoryChange($pdo, $dataDir, (string)($updated['id'] ?? ''), [], true); } catch (Exception $e) {}
    }
    pcSaveOrderAfterCourier($pdo, $dataDir, $orders, $updated);
    if ($statusChanged) {
        $consents = pcLoadConsents($pdo, $dataDir);
        $reminders = pcLoadReminders($pdo, $dataDir);
        pcQueueOrderUpdate($consents, $reminders, $updated, 'order_status', (string)($updated['status'] ?? ''), (string)($updated['step'] ?? 0), $dataDir, $pdo);
    }
    return ['success' => true, 'status' => 200, 'order' => $updated, 'status_changed' => $statusChanged];
}

function pcCustomerRtoRiskMap($orders) {
    $groups = [];
    foreach ($orders as $order) {
        if (!is_array($order)) continue;
        $phone = pcNormalizePhone($order['phone'] ?? '');
        if (!pcIsValidBdPhone($phone)) continue;
        if (!isset($groups[$phone])) $groups[$phone] = ['orders' => 0, 'delivered' => 0, 'returned' => 0, 'cancelled' => 0, 'ndr' => 0];
        $status = pcNormalizeOrderStatus($order['status'] ?? 'processing');
        $cod = pcNormalizeCodMeta($order['codMeta'] ?? []);
        $groups[$phone]['orders']++;
        if ($status === 'delivered') $groups[$phone]['delivered']++;
        if (in_array($status, ['returned', 'refused'], true)) $groups[$phone]['returned']++;
        if ($status === 'cancelled') $groups[$phone]['cancelled']++;
        if (!empty($cod['ndrReason']) || (int)($cod['attempts'] ?? 0) > 0 || $cod['codStatus'] === 'exception') $groups[$phone]['ndr']++;
    }
    $risk = [];
    foreach ($groups as $phone => $g) {
        $close = $g['returned'] + $g['cancelled'];
        $returnRate = $g['orders'] > 0 ? $close / $g['orders'] : 0;
        $reasons = [];
        if ($g['returned'] > 0) $reasons[] = $g['returned'] . ' returned';
        if ($g['cancelled'] > 0) $reasons[] = $g['cancelled'] . ' cancelled';
        if ($g['ndr'] > 0) $reasons[] = $g['ndr'] . ' with NDR/attempts';
        if ($g['delivered'] > 0) $reasons[] = $g['delivered'] . ' delivered';
        $score = min(100, $g['returned'] * 35 + $g['cancelled'] * 15 + $g['ndr'] * 20 + ($returnRate >= 0.5 && $g['orders'] >= 2 ? 15 : 0));
        $level = 'low';
        if ($g['returned'] >= 2 || ($g['orders'] >= 2 && $returnRate >= 0.5) || $g['ndr'] >= 2) $level = 'high';
        elseif ($g['returned'] >= 1 || $returnRate >= 0.25 || $g['ndr'] >= 1) $level = 'medium';
        $risk[$phone] = ['level' => $level, 'score' => $score, 'reasons' => $reasons,
            'orders' => $g['orders'], 'delivered' => $g['delivered'], 'returned' => $g['returned'],
            'cancelled' => $g['cancelled'], 'ndr' => $g['ndr']];
    }
    return $risk;
}

function pcCourierBoard($pdo, $dataDir) {
    $cfg = pcCourierSettings($pdo, $dataDir);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $now = time();
    $risk = pcCustomerRtoRiskMap($orders);
    $sla = $cfg['sla'] ?? [];
    $unconfirmedHours = (int)($sla['unconfirmed_hours'] ?? 2);
    $readyHours = (int)($sla['ready_dispatch_hours'] ?? 12);
    $overdueCodDays = (int)($sla['overdue_cod_days'] ?? 7);
    $board = ['unconfirmed' => [], 'ready_to_dispatch' => [], 'ndr_followup' => [], 'overdue_cod' => []];
    $summarize = function ($order, $phone, $riskMap) use ($now) {
        $status = pcNormalizeOrderStatus($order['status'] ?? 'processing');
        $cod = pcNormalizeCodMeta($order['codMeta'] ?? []);
        $ts = strtotime((string)($order['updated_at'] ?? ($order['placed_at'] ?? ($order['created_at'] ?? ''))));
        $ageHours = $ts === false ? 0.0 : round(max(0, $now - $ts) / 3600, 1);
        $paymentMethod = (string)($order['payment_method'] ?? ($order['paymentMethod'] ?? ''));
        return [
            'id' => (string)($order['id'] ?? ''), 'ref' => (string)($order['ref'] ?? ''),
            'customer' => (string)($order['customer'] ?? ($order['customer_name'] ?? '')),
            'phone' => $phone, 'status' => $status, 'step' => (int)($order['step'] ?? 0),
            'total' => round((float)($order['total'] ?? 0), 2), 'payment_method' => $paymentMethod,
            'age_hours' => $ageHours, 'age_days' => round($ageHours / 24, 1),
            'placed_at' => (string)($order['placed_at'] ?? ($order['created_at'] ?? '')),
            'courier' => $cod['courier'], 'awb' => $cod['awb'], 'tracking_link' => $cod['trackingLink'],
            'cod_status' => $cod['codStatus'], 'ndr_reason' => $cod['ndrReason'], 'attempts' => (int)$cod['attempts'],
            'rto_risk' => $riskMap[$phone] ?? ['level' => 'low', 'score' => 0, 'reasons' => [], 'orders' => 0,
                'delivered' => 0, 'returned' => 0, 'cancelled' => 0, 'ndr' => 0]
        ];
    };
    foreach ($orders as $order) {
        if (!is_array($order)) continue;
        $status = pcNormalizeOrderStatus($order['status'] ?? 'processing');
        if (in_array($status, ['cancelled', 'canceled', 'returned'], true)) continue;
        $phone = pcNormalizePhone($order['phone'] ?? '');
        $cod = pcNormalizeCodMeta($order['codMeta'] ?? []);
        $item = $summarize($order, $phone, $risk);
        if ($status === 'processing' && $item['age_hours'] >= $unconfirmedHours) {
            $board['unconfirmed'][] = $item;
        }
        if ($status === 'confirmed' && $cod['awb'] === '') {
            $item['overdue'] = $item['age_hours'] >= $readyHours;
            $board['ready_to_dispatch'][] = $item;
        }
        if (!in_array($status, ['delivered'], true) && (!empty($cod['ndrReason']) || $cod['codStatus'] === 'exception')) {
            $board['ndr_followup'][] = $item;
        }
        $isCod = strpos(strtolower((string)($order['payment_method'] ?? ($order['paymentMethod'] ?? ''))), 'cod') !== false
            || strpos(strtolower((string)($order['payment_method'] ?? ($order['paymentMethod'] ?? ''))), 'cash') !== false;
        if ($status === 'delivered' && $isCod && !in_array($cod['codStatus'], ['remitted', 'reconciled'], true) && $item['age_days'] >= $overdueCodDays) {
            $board['overdue_cod'][] = $item;
        }
    }
    foreach ($board as $key => &$rows) {
        usort($rows, function ($a, $b) { return $b['age_hours'] <=> $a['age_hours']; });
    }
    unset($rows);
    return [
        'generated_at' => gmdate('c'),
        'thresholds' => ['unconfirmed_hours' => $unconfirmedHours, 'ready_dispatch_hours' => $readyHours, 'overdue_cod_days' => $overdueCodDays],
        'counts' => [
            'unconfirmed' => count($board['unconfirmed']),
            'ready_to_dispatch' => count($board['ready_to_dispatch']),
            'ndr_followup' => count($board['ndr_followup']),
            'overdue_cod' => count($board['overdue_cod'])
        ],
        'board' => $board
    ];
}

function pcReadPaymentDraftResume($pdo, $dataDir, $id, $token) {
    $draft = pcFindPaymentDraft($pdo, $dataDir, $id);
    if (!$draft) return null;
    $token = trim((string)$token);
    if ($token === '') return null;
    $expected = (string)($draft['data']['resume_token_hash'] ?? '');
    if ($expected === '' || !hash_equals($expected, hash('sha256', $token))) return null;
    return pcPaymentDraftUsable($draft) ? $draft : null;
}

function pcPaymentDraftAdminSummary($draft, $paymentsByDraft, $remindersByDraft, $now) {
    $data = is_array($draft['data'] ?? null) ? $draft['data'] : [];
    $createdTs = strtotime((string)($draft['created_at'] ?? ''));
    $expiresTs = strtotime((string)($draft['expires_at'] ?? ''));
    $draftId = (string)($draft['id'] ?? '');
    $phone = pcNormalizePhone($data['phone'] ?? ($data['customer_phone'] ?? ''));
    $reminder = $remindersByDraft[strtoupper($draftId)] ?? null;
    $orderRef = (string)($data['ref'] ?? ($data['id'] ?? ($data['orderId'] ?? ($data['order_id'] ?? ''))));
    return [
        'id' => $draftId,
        'ref' => $orderRef !== '' ? $orderRef : $draftId,
        'status' => (string)($draft['status'] ?? 'active'),
        'created_at' => (string)($draft['created_at'] ?? ''),
        'expires_at' => (string)($draft['expires_at'] ?? ''),
        'age_minutes' => $createdTs === false ? 0 : max(0, (int)round(($now - $createdTs) / 60)),
        'expired' => $expiresTs !== false && $expiresTs <= $now,
        'customer' => (string)($data['customer'] ?? ($data['name'] ?? ($data['customer_name'] ?? ''))),
        'phone' => pcIsValidBdPhone($phone) ? $phone : '',
        'email' => filter_var((string)($data['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string)$data['email'] : '',
        'total' => round((float)($data['total'] ?? ($data['amount'] ?? 0)), 2),
        'method' => (string)($data['paymentMethod'] ?? ($data['payment_method'] ?? ($data['method'] ?? ''))),
        'item_count' => is_array($data['items'] ?? null) ? count($data['items']) : 0,
        'has_payment' => isset($paymentsByDraft[strtoupper($draftId)]),
        'reminder_status' => is_array($reminder) ? (string)($reminder['status'] ?? '') : '',
        'reminder_id' => is_array($reminder) ? (string)($reminder['id'] ?? '') : ''
    ];
}

function pcAbandonedDraftIndex($pdo, $dataDir) {
    $payments = pcPayLoad($pdo, $dataDir . '/payments.json', 'payments');
    $paymentsByDraft = [];
    foreach ($payments as $payment) {
        $draftId = strtoupper(trim((string)($payment['meta']['draft_id'] ?? '')));
        if ($draftId !== '') $paymentsByDraft[$draftId] = true;
    }
    $remindersByDraft = [];
    foreach (pcLoadReminders($pdo, $dataDir) as $reminder) {
        $dedupe = (string)($reminder['dedupe_key'] ?? '');
        if (strpos($dedupe, 'abandoned:') === 0) {
            $remindersByDraft[strtoupper(substr($dedupe, strlen('abandoned:')))] = $reminder;
        }
    }
    return [$paymentsByDraft, $remindersByDraft];
}

function pcAbandonedDraftsList($pdo, $dataDir, $minutes = null) {
    $settings = pcNotificationSettings($pdo, $dataDir);
    if ($minutes === null) $minutes = (int)($settings['abandoned_minutes'] ?? 60);
    $minutes = max(0, (int)$minutes);
    [$paymentsByDraft, $remindersByDraft] = pcAbandonedDraftIndex($pdo, $dataDir);
    $now = time();
    $list = [];
    foreach (pcLoadPaymentDrafts($pdo, $dataDir) as $draft) {
        if (!pcPaymentDraftUsable($draft)) continue;
        $summary = pcPaymentDraftAdminSummary($draft, $paymentsByDraft, $remindersByDraft, $now);
        if ($summary['has_payment']) continue;
        if ($summary['age_minutes'] < $minutes) continue;
        $list[] = $summary;
    }
    usort($list, function ($a, $b) { return $b['age_minutes'] <=> $a['age_minutes']; });
    return ['minutes' => $minutes, 'count' => count($list), 'drafts' => $list];
}

function pcCreateAbandonedReminder($pdo, $dataDir, $draftId) {
    $draftId = strtoupper(trim((string)$draftId));
    $draft = pcFindPaymentDraft($pdo, $dataDir, $draftId);
    if (!$draft || !pcPaymentDraftUsable($draft)) {
        return ['ok' => false, 'status' => 404, 'code' => 'PAYMENT_DRAFT_INVALID', 'message' => 'The payment draft is missing or expired.'];
    }
    $data = is_array($draft['data'] ?? null) ? $draft['data'] : [];
    $phone = pcNormalizePhone($data['phone'] ?? ($data['customer_phone'] ?? ''));
    if (!pcIsValidBdPhone($phone)) {
        return ['ok' => false, 'status' => 400, 'code' => 'INVALID_PHONE', 'message' => 'The draft does not have a valid customer phone.'];
    }
    $key = pcCustomerKey($phone, $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $channel = pcConsentChannel($consents, $key, 'order_updates');
    if ($channel === '') {
        return ['ok' => false, 'status' => 409, 'code' => 'CONSENT_REQUIRED', 'message' => 'The customer has not consented to order updates.'];
    }
    $reminders = pcLoadReminders($pdo, $dataDir);
    $dedupe = 'abandoned:' . $draftId;
    foreach ($reminders as $existing) {
        if (($existing['dedupe_key'] ?? '') !== $dedupe) continue;
        return ['ok' => true, 'queued' => false, 'already_queued' => true, 'reminder' => $existing,
            'channel' => $existing['channel'] ?? $channel, 'payment_link' => (string)($existing['context']['paymentLink'] ?? '')];
    }
    $token = pcB64UrlEncode(random_bytes(24));
    $drafts = pcLoadPaymentDrafts($pdo, $dataDir);
    foreach ($drafts as &$candidate) {
        if (strtoupper((string)($candidate['id'] ?? '')) !== $draftId) continue;
        $candidateData = is_array($candidate['data'] ?? null) ? $candidate['data'] : [];
        $candidateData['resume_token_hash'] = hash('sha256', $token);
        $candidate['data'] = $candidateData;
        break;
    }
    unset($candidate);
    pcSavePaymentDrafts($pdo, $dataDir, $drafts);
    $ref = (string)($data['ref'] ?? ($data['id'] ?? ($data['orderId'] ?? ($data['order_id'] ?? $draftId))));
    $total = is_numeric($data['total'] ?? ($data['amount'] ?? null)) ? round((float)($data['total'] ?? $data['amount']), 2) : 0.0;
    $link = pcPhase9PublicBase() . '/order/?resume=' . rawurlencode($draftId) . '&rt=' . rawurlencode($token);
    $context = [
        'orderId' => $ref, 'ref' => $ref, 'total' => $total, 'draftId' => $draftId,
        'paymentLink' => $link
    ];
    pcQueueNotification($reminders, $key, 'abandoned_checkout', $context, $dedupe, $dataDir, $pdo, $channel);
    $saved = null;
    foreach ($reminders as $reminder) {
        if (($reminder['dedupe_key'] ?? '') === $dedupe) { $saved = $reminder; break; }
    }
    if (!$saved) {
        return ['ok' => false, 'status' => 409, 'code' => 'REMINDER_NOT_QUEUED', 'message' => 'The abandoned checkout reminder could not be queued.'];
    }
    return ['ok' => true, 'queued' => true, 'reminder' => $saved, 'channel' => $channel, 'payment_link' => $link];
}

function pcCheckoutFunnelData($pdo, $dataDir, $days = 30) {
    $days = max(1, min(365, (int)$days));
    $cutoff = time() - $days * 86400;
    $inRange = function ($value) use ($cutoff) {
        $ts = strtotime((string)($value ?? ''));
        return $ts !== false && $ts >= $cutoff;
    };
    $drafts = pcLoadPaymentDrafts($pdo, $dataDir);
    $payments = pcPayLoad($pdo, $dataDir . '/payments.json', 'payments');
    $draftCount = 0;
    $expiredDrafts = 0;
    foreach ($drafts as $draft) {
        if ($inRange($draft['created_at'] ?? '')) $draftCount++;
        if (($draft['status'] ?? 'active') === 'active' && !pcPaymentDraftUsable($draft)) $expiredDrafts++;
    }
    $initiated = 0; $submitted = 0; $verified = 0; $linkedDraftIds = [];
    $methodStats = [];
    foreach ($payments as $payment) {
        if (!is_array($payment) || !$inRange($payment['created_at'] ?? '')) continue;
        $initiated++;
        $methodKey = (string)($payment['method'] ?? 'unknown');
        if (!isset($methodStats[$methodKey])) $methodStats[$methodKey] = ['method' => $methodKey, 'initiated' => 0, 'submitted' => 0, 'verified' => 0];
        $methodStats[$methodKey]['initiated']++;
        $status = strtolower((string)($payment['status'] ?? ''));
        $isSubmitted = !empty($payment['sender_number']) || !empty($payment['trx_id']) || in_array($status, ['pending_verification', 'amount_mismatch', 'paid'], true);
        if ($isSubmitted) { $submitted++; $methodStats[$methodKey]['submitted']++; }
        if ($status === 'paid') { $verified++; $methodStats[$methodKey]['verified']++; }
        $linkedDraft = strtoupper(trim((string)($payment['meta']['draft_id'] ?? '')));
        if ($linkedDraft !== '') $linkedDraftIds[$linkedDraft] = true;
    }
    $stages = [
        ['key' => 'draft', 'label' => 'Checkout drafts', 'count' => $draftCount],
        ['key' => 'initiated', 'label' => 'Payments initiated', 'count' => $initiated],
        ['key' => 'submitted', 'label' => 'Payment details submitted', 'count' => $submitted],
        ['key' => 'verified', 'label' => 'Payments verified', 'count' => $verified]
    ];
    $previous = null;
    foreach ($stages as &$stage) {
        $stage['rate_from_previous'] = ($previous === null || $previous === 0) ? null : round($stage['count'] / $previous, 4);
        $previous = $stage['count'];
    }
    unset($stage);
    $duplicateAttempts = 0;
    foreach (jsonRead($dataDir . '/security_events.json', []) as $event) {
        if (!is_array($event) || ($event['action'] ?? '') !== 'payment_duplicate_trx') continue;
        if ($inRange($event['timestamp'] ?? '')) $duplicateAttempts++;
    }
    $trxSeen = [];
    foreach ($payments as $payment) {
        if (($payment['provider'] ?? '') !== 'personal') continue;
        $trx = strtoupper(trim((string)($payment['trx_id'] ?? '')));
        if ($trx === '') continue;
        $trxSeen[$trx][] = (string)($payment['id'] ?? '');
    }
    $duplicateTrx = [];
    foreach ($trxSeen as $trx => $ids) if (count($ids) > 1) $duplicateTrx[] = ['trx_id' => (string)$trx, 'payment_ids' => $ids];
    $abandoned = pcAbandonedDraftsList($pdo, $dataDir, null);
    return [
        'days' => $days, 'generated_at' => gmdate('c'), 'stages' => $stages,
        'methods' => array_values($methodStats), 'drafts_linked_to_payments' => count($linkedDraftIds),
        'abandoned_count' => (int)$abandoned['count'], 'expired_drafts' => $expiredDrafts,
        'duplicate_trx_attempts' => $duplicateAttempts, 'duplicate_trx_ids' => $duplicateTrx
    ];
}

// Phase 9 CLI command (run from cron via scripts/server/outbox-dispatch.php):
//   php api/index.php outbox-dispatch [--limit=50] [--force] [--id=NTF-...]
if (PHP_SAPI === 'cli') {
    $cliArgs = is_array($argv ?? null) ? $argv : [];
    $cliCmd = (string)($cliArgs[1] ?? '');
    $cliOpts = ['limit' => 50, 'force' => false, 'id' => ''];
    foreach (array_slice($cliArgs, 2) as $arg) {
        if ($arg === '--force') $cliOpts['force'] = true;
        elseif (strpos($arg, '--limit=') === 0) $cliOpts['limit'] = max(1, (int)substr($arg, 8));
        elseif (strpos($arg, '--id=') === 0) $cliOpts['id'] = substr($arg, 5);
    }
    if ($cliCmd === 'outbox-dispatch') {
        $result = pcOutboxDispatchBatch($pdo, $dataDir, (int)$cliOpts['limit'], (string)$cliOpts['id'], (bool)$cliOpts['force']);
        echo json_encode($result, JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    if ($cliCmd === 'courier-board') {
        echo json_encode(pcCourierBoard($pdo, $dataDir), JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    fwrite(STDERR, "Usage: php api/index.php outbox-dispatch [--limit=50] [--force] [--id=NTF-...]\n");
    exit(1);
}

// Extract API Route path
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($requestUri, PHP_URL_PATH);

// Normalize path: strip script name or leading folders if hosted in subfolder
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$scriptDir = dirname($scriptName);
if ($scriptDir !== '/' && strpos($path, $scriptDir) === 0) {
    $path = '/api' . substr($path, strlen($scriptDir));
}
if (strpos($path, '/api') !== 0 && strpos($path, 'api') === 0) {
    $path = '/' . $path;
}
$path = preg_replace('#^.*?/api#', '/api', $path);

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// =========================================================================
// ROUTE DISPATCHER
// =========================================================================

$seoRoute = strtolower(trim((string)($_GET['seo'] ?? '')));
if ($seoRoute !== '') {
    $requestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    pcSeoHandleRequest($pdo, $dataDir, $seoRoute, $requestPath);
}

if ($path === '/api/marketing/config' && $method === 'GET') {
    $pixelId = trim((string)(getenv('META_PIXEL_ID') ?: ''));
    echo json_encode(['success' => true, 'meta_pixel_id' => ctype_digit($pixelId) ? $pixelId : '']);
    exit;
}

if ($path === '/api/security/csp-report' && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'csp_report', 600, 60)) exit;
    [$body, $bodyError] = readLimitedJsonBody(65536);
    if ($bodyError) { pcSendBodyError($bodyError); exit; }
    $report = is_array($body['csp-report'] ?? null) ? $body['csp-report'] : [];
    pcRecordSecurityEvent($dataDir, 'csp_violation', 'report-only violation', $path, [
        'violated_directive' => substr((string)($report['violated-directive'] ?? ($report['violatedDirective'] ?? '')), 0, 120),
        'blocked_uri' => substr((string)($report['blocked-uri'] ?? ($report['blockedUri'] ?? '')), 0, 200),
        'source_file' => substr((string)($report['source-file'] ?? ($report['sourceFile'] ?? '')), 0, 200),
        'line_number' => substr((string)($report['line-number'] ?? ($report['lineNumber'] ?? '')), 0, 20),
        'source_ip' => pcRequestSourceIp(),
        'correlation_id' => pcRequestCorrelationId(),
    ]);
    echo json_encode(['success' => true]);
    exit;
}

if (!pcAdminUsersEnsure($pdo, $dataDir)) {
    pcSendApiError('AUTH_STORAGE_FAILED', 'Could not initialize admin accounts.', 500);
    exit;
}
if (!pcIsAdminHost() && strpos($path, '/api/admin/') === 0) {
    pcSendApiError('NOT_FOUND', 'Not found.', 404);
    exit;
}
if (pcAdminAuthRoute($path, $method, $baseDir, $pdo, $dataDir)) exit;

// 1. Health check
if ($path === '/api/health') {
    echo json_encode([
        'status' => 'ok',
        'engine' => 'php',
        'db_mode' => $dbMode,
        'time' => date('c'),
        'orders_in_db' => count(pcLoadAllOrders($pdo, $dataDir)),
        'watches_in_db' => count(pcLoadCatalogWatches($pdo, $dataDir)),
        'payments_in_db' => count(pcPayLoad($pdo, $dataDir . '/payments.json', 'payments')),
        'timezone' => 'Asia/Dhaka'
    ]);
    exit;
}

if ($path === '/api/admin/audit' && $method === 'GET') {
    requireAdmin($baseDir);
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 200)));
    $actorFilter = strtolower(trim((string)($_GET['actor'] ?? '')));
    $categoryFilter = strtolower(trim((string)($_GET['category'] ?? '')));
    $usersByName = pcAdminUsersRead($pdo, $dataDir);
    $entries = jsonRead($dataDir . '/admin_audit.json', []);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT id, timestamp, action, entity, entity_id, detail_json, actor FROM admin_audit ORDER BY id DESC LIMIT 1200");
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $entries = [];
                foreach ($rows as $row) {
                    $detail = json_decode($row['detail_json'] ?? '{}', true);
                    $row['detail'] = is_array($detail) ? $detail : [];
                    unset($row['detail_json']);
                    $entries[] = $row;
                }
            }
        } catch (Exception $e) {}
    }
    $entries = is_array($entries) ? $entries : [];
    $classifyWork = function ($action, $entity, $entityId, $detail) {
        $act = (string)$action;
        $ent = (string)$entity;
        $eid = (string)$entityId;
        $det = is_array($detail) ? $detail : [];
        $cat = 'system';
        if (strpos($act, 'order.') === 0 || $ent === 'order' || strpos($act, '.orders.') !== false) {
            $cat = ($act === 'warranty.claim') ? 'warranty' : 'orders';
        } elseif (strpos($act, 'warranty.') === 0 || strpos($act, '.warranty.') !== false) {
            $cat = 'warranty';
        } elseif (strpos($act, 'payment.') === 0 || $ent === 'payment' || strpos($act, '.payments.') !== false) {
            $cat = 'payments';
        } elseif (strpos($act, 'catalog.') === 0 || $ent === 'catalog' || strpos($act, '.catalog.') !== false || $eid === '/api/upload') {
            $cat = 'catalog';
        } elseif (strpos($act, 'admin.consent.') === 0 || strpos($act, 'admin.stock_alert.') === 0 || strpos($act, 'admin.outbox.') === 0 || strpos($act, '.customers.') !== false) {
            $cat = 'customers';
        } elseif (in_array($act, ['admin.login', 'admin.login_failed', 'admin.logout', 'admin.password_changed'], true) || strpos($act, 'admin.mfa.') === 0) {
            $cat = 'auth';
        } elseif (strpos($act, 'admin.user.') === 0 || strpos($act, '.users.') !== false) {
            $cat = 'users';
        } elseif (strpos($act, 'settings.') === 0 || in_array($eid, ['/api/settings', '/api/site-content', '/api/filters', '/api/admin/categories', '/api/email-settings', '/api/payment-settings'], true)) {
            $cat = 'settings';
        }
        $summary = ($act === 'admin.api.catalog.post' && $eid === '/api/upload')
            ? 'Uploaded media image'
            : trim($act . ' ' . $eid);
        return [$cat, $summary];
    };
    $userCounts = [];
    $userLastAt = [];
    $filtered = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) continue;
        $actorKey = strtolower(trim((string)($entry['actor'] ?? 'admin')));
        $entry['actor'] = $actorKey;
        $uinfo = $usersByName[$actorKey] ?? ['username' => $actorKey, 'role' => 'admin', 'active' => 1, 'full_name' => '', 'phone' => '', 'avatar_url' => ''];
        [$cat, $summary] = $classifyWork($entry['action'] ?? '', $entry['entity'] ?? '', $entry['entity_id'] ?? '', $entry['detail'] ?? []);
        $entry['category'] = $cat;
        $entry['summary'] = $summary;
        $entry['actor_name'] = ($uinfo['full_name'] ?? '') !== '' ? $uinfo['full_name'] : $actorKey;
        $entry['actor_avatar'] = (string)($uinfo['avatar_url'] ?? '');
        $entry['actor_role'] = (string)($uinfo['role'] ?? 'admin');
        $entry['actor_phone'] = (string)($uinfo['phone'] ?? '');
        $userCounts[$actorKey] = ($userCounts[$actorKey] ?? 0) + 1;
        if (!isset($userLastAt[$actorKey])) $userLastAt[$actorKey] = (string)($entry['timestamp'] ?? '');
        if ($actorFilter !== '' && $actorKey !== $actorFilter) continue;
        if ($categoryFilter !== '' && $categoryFilter !== 'all' && $cat !== $categoryFilter) continue;
        if (count($filtered) < $limit) $filtered[] = $entry;
    }
    $allActors = array_unique(array_merge(array_keys($usersByName), array_keys($userCounts)));
    $userSummaries = [];
    foreach ($allActors as $uname) {
        $uinfo = $usersByName[$uname] ?? ['username' => $uname, 'role' => 'admin', 'active' => 1, 'full_name' => '', 'phone' => '', 'avatar_url' => ''];
        $userSummaries[] = [
            'username' => $uname,
            'full_name' => (string)($uinfo['full_name'] ?? ''),
            'avatar_url' => (string)($uinfo['avatar_url'] ?? ''),
            'role' => (string)($uinfo['role'] ?? 'admin'),
            'phone' => (string)($uinfo['phone'] ?? ''),
            'active' => !empty($uinfo['active']),
            'work_count' => (int)($userCounts[$uname] ?? 0),
            'last_work_at' => (string)($userLastAt[$uname] ?? '')
        ];
    }
    echo json_encode(['success' => true, 'count' => count($filtered), 'entries' => $filtered, 'user_summaries' => $userSummaries]);
    exit;
}

if ($path === '/api/admin/security-events' && $method === 'GET') {
    requireAdmin($baseDir);
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));
    $entries = jsonRead($dataDir . '/security_events.json', []);
    $entries = is_array($entries) ? array_slice($entries, 0, $limit) : [];
    $visible = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) continue;
        $route = (string)($entry['route'] ?? '');
        $routePath = parse_url($route, PHP_URL_PATH);
        $detail = is_array($entry['detail'] ?? null) ? pcSanitizeNotificationContext($entry['detail']) : [];
        foreach ($detail as $key => $value) {
            if (pcIsBackupSecretKey($key)) unset($detail[$key]);
        }
        $visible[] = [
            'timestamp' => (string)($entry['timestamp'] ?? ''),
            'action' => (string)($entry['action'] ?? ''),
            'reason' => (string)($entry['reason'] ?? ''),
            'route' => is_string($routePath) ? $routePath : substr($route, 0, 180),
            'detail' => $detail
        ];
    }
    pcRecordSecurityEvent($dataDir, 'security_events_viewed', 'admin viewer accessed', $path, ['limit' => $limit]);
    echo json_encode(['success' => true, 'count' => count($visible), 'entries' => $visible]);
    exit;
}

if ($path === '/api/admin/idempotency' && $method === 'GET') {
    requireAdmin($baseDir);
    $map = jsonRead($dataDir . '/order_idempotency.json', []);
    $entries = [];
    $fallbackTime = gmdate('c', is_file($dataDir . '/order_idempotency.json') ? filemtime($dataDir . '/order_idempotency.json') : time());
    $orderIndex = [];
    foreach (pcLoadAllOrders($pdo, $dataDir) as $order) {
        $orderIndex[strtoupper((string)($order['id'] ?? ''))] = $order;
    }
    foreach ((is_array($map) ? $map : []) as $key => $orderId) {
        $key = (string)$key;
        $orderId = (string)$orderId;
        $createdAt = $fallbackTime;
        if (isset($orderIndex[strtoupper($orderId)])) {
            $order = $orderIndex[strtoupper($orderId)];
            $createdAt = (string)($order['created_at'] ?? ($order['placed_at'] ?? ($order['updated_at'] ?? $createdAt)));
        }
        $entries[] = [
            'key' => $key,
            'order_id' => $orderId,
            'created_at' => $createdAt,
            'masked_key' => pcMaskAdminKey($key)
        ];
    }
    usort($entries, function ($a, $b) {
        return (strcmp($b['created_at'], $a['created_at']) ?: strcmp($a['key'], $b['key']));
    });
    echo json_encode(['success' => true, 'count' => count($entries), 'entries' => $entries]);
    exit;
}

if ($path === '/api/admin/coupons/report' && $method === 'GET') {
    requireAdmin($baseDir);
    echo json_encode(['success' => true, 'codes' => pcBuildCouponReport($pdo, $dataDir)]);
    exit;
}

if ($path === '/api/admin/search-insights' && $method === 'GET') {
    requireAdmin($baseDir);
    echo json_encode(array_merge(['success' => true], pcBuildSearchInsights($dataDir, $pdo)));
    exit;
}

if ($path === '/api/admin/order-heatmap' && $method === 'GET') {
    requireAdmin($baseDir);
    echo json_encode(array_merge(['success' => true], pcBuildOrderHeatmap(pcLoadAllOrders($pdo, $dataDir))));
    exit;
}

// 1c. Public address dataset for checkout
if ($path === '/api/addresses' && $method === 'GET') {
    $addrFile = $dataDir . '/bangladesh-addresses.json';
    $addr = jsonRead($addrFile, []);
    if (!is_array($addr) || empty($addr)) {
        http_response_code(500);
        echo json_encode(['divisions' => [], 'error' => 'Address data unavailable']);
        exit;
    }
    echo json_encode($addr);
    exit;
}

function pcCategorySlug($value) {
    $slug = strtolower(trim((string)$value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    return trim((string)$slug, '-');
}

function pcNormalizeCategoriesConfig($payload) {
    $src = $payload;
    if (is_array($payload) && isset($payload['categories'])) $src = $payload['categories'];
    if (!is_array($src)) $src = [];
    $items = []; $seen = [];
    foreach ($src as $i => $raw) {
        if (!is_array($raw)) continue;
        $name = trim((string)($raw['name'] ?? $raw['label'] ?? $raw['title'] ?? ''));
        $slug = pcCategorySlug($raw['slug'] ?? $raw['id'] ?? $name);
        if ($name === '' && $slug === '') continue;
        if ($name === '') $name = ucwords(str_replace('-', ' ', $slug));
        if ($slug === '') $slug = 'category-' . ($i + 1);
        $base = $slug; $n = 2;
        while (isset($seen[$slug])) { $slug = $base . '-' . $n; $n++; }
        $matchType = strtolower(trim((string)($raw['matchType'] ?? $raw['match_type'] ?? 'brand')));
        if (!in_array($matchType, ['brand','category','query'], true)) $matchType = 'brand';
        $enabled = $raw['enabled'] ?? ($raw['active'] ?? true);
        $enabled = !in_array(strtolower(trim((string)$enabled)), ['0','false','no','off',''], true) || $enabled === true || $enabled === 1;
        $rawIsBrand = $raw['is_brand'] ?? ($raw['isBrand'] ?? null);
        if ($rawIsBrand === null) {
            $isBrand = ($matchType === 'brand');
        } else {
            $isBrand = !in_array(strtolower(trim((string)$rawIsBrand)), ['0','false','no','off',''], true) && (bool)$rawIsBrand;
        }
        $categoryType = $isBrand ? 'brand' : 'category';
        if ($isBrand) {
            $matchType = 'brand';
        } elseif ($matchType === 'brand') {
            $matchType = 'category';
        }
        $order = (int)($raw['order'] ?? $raw['sortOrder'] ?? ($i + 1));
        if ($order < 1) $order = $i + 1;
        $items[] = [
            'id' => trim((string)($raw['id'] ?? $slug)) ?: $slug,
            'name' => $name,
            'slug' => $slug,
            'description' => trim((string)($raw['description'] ?? '')),
            'image' => trim((string)($raw['image'] ?? $raw['coverImage'] ?? $raw['cover'] ?? '')),
            'enabled' => (bool)$enabled,
            'order' => $order,
            'matchType' => $matchType,
            'matchValue' => trim((string)($raw['matchValue'] ?? $raw['match_value'] ?? $slug)) ?: $slug,
            'is_brand' => (bool)$isBrand,
            'type' => $categoryType
        ];
        $seen[$slug] = true;
    }
    usort($items, function($a,$b){ $d = ($a['order'] <=> $b['order']); return $d !== 0 ? $d : strcasecmp($a['name'],$b['name']); });
    foreach ($items as $i => &$it) { $it['order'] = $i + 1; }
    return ['categories' => $items];
}

function pcGetCategoriesConfig($pdo, $dataDir) {
    $file = $dataDir . '/categories_config.json';
    $raw = null;
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'categories_config'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['value_json'])) $raw = json_decode($row['value_json'], true);
        } catch (Exception $e) {}
    }
    if ($raw === null) $raw = jsonRead($file, ['categories' => []]);
    if (pcV2Enabled('settings')) {
        $db2 = pcV2Db($dataDir);
        if ($db2) {
            try {
                $rows = $db2->query('SELECT * FROM categories ORDER BY sort_order, slug')->fetchAll(PDO::FETCH_ASSOC);
                if ($rows) {
                    $cats = [];
                    foreach ($rows as $r) {
                        $cats[] = ['id' => $r['id'], 'name' => $r['name'], 'slug' => $r['slug'],
                            'description' => $r['description'], 'image' => $r['image_key'] ? '/uploads/' . $r['image_key'] : '',
                            'enabled' => (bool)$r['enabled'], 'order' => (int)$r['sort_order'],
                            'matchType' => $r['match_type'], 'matchValue' => $r['match_value'],
                            'is_brand' => (bool)$r['is_brand'], 'type' => $r['is_brand'] ? 'brand' : 'category'];
                    }
                    return pcNormalizeCategoriesConfig(['categories' => $cats]);
                }
            } catch (Throwable $e) { /* fall through to v1 config */ }
        }
    }
    return pcNormalizeCategoriesConfig($raw);
}

function pcEnsureCategoryPageFiles($baseDir, $cfg) {
    // Category pages at /home/categories/<slug> (and aliases) are routed via .htaccess to watches/category/index.html.
}

function pcSaveCategoriesConfig($pdo, $dataDir, $payload) {
    $previous = pcGetCategoriesConfig($pdo, $dataDir);
    $cfg = pcNormalizeCategoriesConfig($payload);
    $currentById = [];
    foreach ($cfg['categories'] ?? [] as $item) $currentById[(string)($item['id'] ?? '')] = $item;
    foreach ($previous['categories'] ?? [] as $old) {
        $oldSlug = pcSeoSlug($old['slug'] ?? $old['id'] ?? $old['name'] ?? '');
        if ($oldSlug === '') continue;
        $current = $currentById[(string)($old['id'] ?? '')] ?? null;
        if (is_array($current) && !empty($current['enabled'])) {
            $newSlug = pcSeoSlug($current['slug'] ?? $current['id'] ?? $current['name'] ?? '');
            pcSeoRemoveRedirect($pdo, $dataDir, '/home/categories/' . $newSlug);
            if ($oldSlug !== $newSlug) pcSeoRecordRedirect($pdo, $dataDir, '/home/categories/' . $oldSlug, '/home/categories/' . $newSlug, 'category', (string)($old['id'] ?? ''));
        } elseif (!empty($old['enabled'])) {
            pcSeoRecordRedirect($pdo, $dataDir, '/home/categories/' . $oldSlug, '/categories/', 'category', (string)($old['id'] ?? ''));
        }
    }
    $file = $dataDir . '/categories_config.json';
    jsonWrite($file, $cfg);
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('categories_config', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([json_encode($cfg, JSON_UNESCAPED_UNICODE)]);
        } catch (Exception $e) {}
    }
    pcEnsureCategoryPageFiles(dirname($dataDir), $cfg);
    pcV2SyncCategories($dataDir, $cfg['categories'] ?? []);
    return $cfg;
}

function pcFilterSlug($value) {
    return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string)($value ?? '')))), '-');
}

function pcCanonicalStrap($value) {
    $text = strtolower(trim((string)($value ?? '')));
    if ($text === '') return null;
    foreach (['leather', 'calfskin', 'lether'] as $word) {
        if (strpos($text, $word) !== false) return ['id' => 'leather', 'label' => 'Leather'];
    }
    if (strpos($text, 'rubber') !== false) return ['id' => 'rubber', 'label' => 'Rubber'];
    foreach (['silicone', 'silicon', 'pu strap'] as $word) {
        if (strpos($text, $word) !== false) return ['id' => 'silicone', 'label' => 'Silicone'];
    }
    foreach (['chain', 'bracelet', 'link', 'mesh', 'stainless', 'steel', 'metal'] as $word) {
        if (strpos($text, $word) !== false) return ['id' => 'chain', 'label' => 'Chain'];
    }
    foreach (['fabric', 'nato', 'canvas', 'textile'] as $word) {
        if (strpos($text, $word) !== false) return ['id' => 'fabric', 'label' => 'Fabric'];
    }
    return null;
}

function pcDefaultColorHex($optionId, $label) {
    $defaults = [
        'black' => '#1f2937', 'silver' => '#c6cbd1', 'gold' => '#c3a05e',
        'blue' => '#748da7', 'green' => '#76836d', 'white' => '#f5f5f4',
        'brown' => '#8b5a2b', 'rose-gold' => '#c98b76', 'red' => '#b91c1c', 'sand' => '#b8a17d'
    ];
    $idKey = strtolower(trim((string)$optionId));
    $labelKey = pcFilterSlug($label);
    return $defaults[$idKey] ?? ($defaults[$labelKey] ?? null);
}

function pcNormalizeFilterOptions($values, $kind = 'brands') {
    if ($values === null) $values = [];
    elseif (!is_array($values) || array_keys($values) !== range(0, count($values) - 1)) {
        $values = $values === '' ? [] : [$values];
    }
    $normalized = [];
    $seen = [];
    foreach ($values as $value) {
        $rawId = null;
        $rawLabel = '';
        $hexValue = null;
        if (is_array($value)) {
            $rawId = $value['id'] ?? null;
            $rawLabel = trim((string)($value['label'] ?? $value['name'] ?? $value['color'] ?? $rawId ?? ''));
            $hexValue = $value['hex'] ?? null;
        } else {
            $rawLabel = trim((string)($value ?? ''));
        }
        if ($rawLabel === '' && ($rawId === null || trim((string)$rawId) === '')) continue;

        $canonical = $kind === 'straps' ? pcCanonicalStrap($rawLabel) : null;
        if ($canonical) {
            $optionId = $canonical['id'];
            $label = $canonical['label'];
        } else {
            $label = trim((string)($rawLabel !== '' ? $rawLabel : $rawId));
            $optionId = pcFilterSlug($rawId ?: $label);
        }
        if ($optionId === '' || $label === '' || isset($seen[$optionId])) continue;

        $option = ['id' => $optionId, 'label' => $label];
        if ($kind === 'colors') {
            if (!$hexValue && is_array($value)) {
                $candidate = (string)($value['color'] ?? '');
                if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $candidate)) $hexValue = $candidate;
            }
            $option['hex'] = $hexValue ?: (pcDefaultColorHex($optionId, $label) ?: '#9ca3af');
        }
        $normalized[] = $option;
        $seen[$optionId] = true;
    }
    return $normalized;
}

function pcMergeFilterOptions($existing, $incoming, $kind) {
    $merged = pcNormalizeFilterOptions($existing, $kind);
    $indexById = [];
    foreach ($merged as $idx => $opt) $indexById[$opt['id']] = $idx;
    foreach (pcNormalizeFilterOptions($incoming, $kind) as $opt) {
        if (!isset($indexById[$opt['id']])) {
            $indexById[$opt['id']] = count($merged);
            $merged[] = $opt;
        } elseif ($kind === 'colors') {
            $incomingHex = strtolower(trim((string)($opt['hex'] ?? '')));
            $existingIdx = $indexById[$opt['id']];
            $existingHex = strtolower(trim((string)($merged[$existingIdx]['hex'] ?? '')));
            if ($incomingHex !== '' && $incomingHex !== '#9ca3af' && ($existingHex === '' || $existingHex === '#9ca3af')) {
                $merged[$existingIdx]['hex'] = $opt['hex'];
            }
        }
    }
    return $merged;
}

function pcCollectWatchFilterOptions($payload, $specs, $variants) {
    $strapValues = [];
    foreach (['strapOptions', 'strap_options', 'straps'] as $key) {
        if (!isset($payload[$key])) continue;
        $val = $payload[$key];
        if (is_array($val)) $strapValues = array_merge($strapValues, $val);
        elseif (is_string($val)) $strapValues = array_merge($strapValues, explode(',', $val));
    }
    $strapOptions = pcNormalizeFilterOptions($strapValues, 'straps');
    $strapIds = array_flip(array_column($strapOptions, 'id'));
    foreach (preg_split('/[\/,|]+/', (string)($specs['strap'] ?? '')) ?: [] as $part) {
        $canonical = pcCanonicalStrap($part);
        if ($canonical && !isset($strapIds[$canonical['id']])) {
            $strapOptions[] = $canonical;
            $strapIds[$canonical['id']] = true;
        }
    }

    $colorValues = [];
    if (is_array($variants)) {
        foreach ($variants as $variant) {
            if (!is_array($variant)) continue;
            $label = $variant['color'] ?? $variant['label'] ?? $variant['name'] ?? '';
            if (!$label) continue;
            $colorValues[] = ['label' => $label, 'hex' => $variant['hex'] ?? null];
        }
    }
    foreach (['colorOptions', 'color_options', 'colors'] as $key) {
        if (!isset($payload[$key])) continue;
        $val = $payload[$key];
        if (is_array($val)) $colorValues = array_merge($colorValues, $val);
        elseif (is_string($val)) $colorValues = array_merge($colorValues, explode(',', $val));
    }
    $colorOptions = pcNormalizeFilterOptions($colorValues, 'colors');
    return [$strapOptions, $colorOptions];
}

function pcLoadFilterConfig($pdo, $dataDir, $dbMode) {
    $filterFile = $dataDir . '/filter_config.json';
    $cfg = [];
    if ($dbMode === 'pdo' && $pdo) {
        try {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'filter_config'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['value_json'])) {
                $decoded = json_decode($row['value_json'], true);
                if (is_array($decoded)) $cfg = $decoded;
            }
        } catch (Exception $e) {}
    }
    if (!$cfg) $cfg = jsonRead($filterFile, []);
    if (pcV2Enabled('settings')) {
        $v2Filters = pcV2Setting($dataDir, 'filter_config');
        if (is_array($v2Filters) && $v2Filters) $cfg = $v2Filters;
    }
    if (!is_array($cfg)) $cfg = [];
    foreach (['brands', 'categories', 'straps', 'colors'] as $key) {
        if (!isset($cfg[$key]) || !is_array($cfg[$key])) $cfg[$key] = [];
    }
    return $cfg;
}

function pcSaveFilterConfig($pdo, $dataDir, $dbMode, $cfg) {
    jsonWrite($dataDir . '/filter_config.json', $cfg);
    pcV2SyncSetting($dataDir, 'filter_config', is_array($cfg) ? $cfg : []);
    if ($dbMode === 'pdo' && $pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('filter_config', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([json_encode($cfg, JSON_UNESCAPED_UNICODE)]);
        } catch (Exception $e) {}
    }
}

// 2. Filters (/api/filters)
if ($path === '/api/filters') {
    $filterFile = $dataDir . '/filter_config.json';
    if ($method === 'GET') {
        if ($dbMode === 'pdo') {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'filter_config'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $filters = $row ? json_decode($row['value_json'], true) : jsonRead($filterFile, []);
        } else {
            $filters = jsonRead($filterFile, []);
        }
        echo json_encode(['success' => true, 'filters' => $filters]);
        exit;
    }

    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        jsonWrite($filterFile, $payload);
        pcV2SyncSetting($dataDir, 'filter_config', is_array($payload) ? $payload : []);
        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('filter_config', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute([json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            } catch (Exception $e) {}
        }
        echo json_encode(['success' => true, 'filters' => $payload]);
        exit;
    }
}

if ($path === '/api/categories' && $method === 'GET') {
    $cfg = pcGetCategoriesConfig($pdo, $dataDir);
    echo json_encode(['success' => true, 'categories' => $cfg['categories'] ?? []]);
    exit;
}

if ($path === '/api/admin/categories') {
    requireAdmin($baseDir);
    if ($method === 'GET') {
        $cfg = pcGetCategoriesConfig($pdo, $dataDir);
        echo json_encode(['success' => true, 'categories' => $cfg['categories'] ?? []]);
        exit;
    }
    if ($method === 'POST') {
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $cfg = pcSaveCategoriesConfig($pdo, $dataDir, $payload);
        echo json_encode(['success' => true, 'categories' => $cfg['categories'] ?? []]);
        exit;
    }
}

// 3. Settings (/api/settings)
if ($path === '/api/settings') {
    $settingsFile = $dataDir . '/store_settings.json';
    if ($method === 'GET') {
        if ($dbMode === 'pdo') {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'store_settings'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $settings = $row ? json_decode($row['value_json'], true) : jsonRead($settingsFile, []);
        } else {
            $settings = jsonRead($settingsFile, []);
        }
        if (!is_array($settings)) $settings = [];
        if (isAdminAuthorized($baseDir)) {
            echo json_encode(['success' => true, 'settings' => pcStoreSettings($pdo, $dataDir)]);
        } else {
            $publicSettings = publicStoreSettings($settings);
            if (is_array($publicSettings['coupons'] ?? null)) {
                foreach ($publicSettings['coupons'] as $code => $coupon) {
                    if (is_array($coupon)) {
                        $publicSettings['coupons'][$code]['usageCount'] = pcCouponUsageCount($pdo, $dataDir, $code);
                    }
                }
            }
            $freeCoupon = $publicSettings['free_delivery_coupon'] ?? null;
            if (is_array($freeCoupon) && !empty($freeCoupon['code'])) {
                $publicSettings['free_delivery_coupon']['usageCount'] = pcCouponUsageCount($pdo, $dataDir, $freeCoupon['code']);
            }
            echo json_encode(['success' => true, 'settings' => $publicSettings]);
        }
        exit;
    }

    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        foreach (['delivery_inside_dhaka', 'delivery_outside_dhaka', 'free_shipping_threshold'] as $feeKey) {
            if (array_key_exists($feeKey, $payload) && (!is_numeric($payload[$feeKey]) || (float)$payload[$feeKey] < 0)) {
                pcSendApiError('INVALID_SETTINGS', "Setting {$feeKey} must be 0 or greater.", 400);
                exit;
            }
        }
        if (isset($payload['coupons']) && is_array($payload['coupons'])) {
            foreach ($payload['coupons'] as $code => $rule) {
                if (!is_array($rule)) continue;
                $cType = strtolower(trim((string)($rule['type'] ?? 'flat')));
                $cAmt = $rule['amount'] ?? ($rule['value'] ?? 0);
                if (!is_numeric($cAmt) || (float)$cAmt < 0 || ($cType === 'percent' && (float)$cAmt > 100)) {
                    pcSendApiError('INVALID_COUPON', "Coupon {$code} has an invalid discount amount.", 400);
                    exit;
                }
            }
        }
        jsonWrite($settingsFile, $payload);
        pcV2SyncSetting($dataDir, 'store_settings', is_array($payload) ? $payload : []);
        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('store_settings', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute([json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            } catch (Exception $e) {}
        }
        echo json_encode(['success' => true, 'settings' => $payload]);
        exit;
    }
}

// 4. Site Content (/api/site-content)
if ($path === '/api/site-content') {
    $contentFile = $dataDir . '/site_content.json';
    if ($method === 'GET') {
        if ($dbMode === 'pdo') {
            $stmt = $pdo->prepare("SELECT value_json FROM store_settings WHERE key = 'site_content'");
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $content = $row ? json_decode($row['value_json'], true) : jsonRead($contentFile, []);
        } else {
            $content = jsonRead($contentFile, []);
        }
        echo json_encode(['success' => true, 'content' => $content]);
        exit;
    }

    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        jsonWrite($contentFile, $payload);
        pcV2SyncSetting($dataDir, 'site_content', is_array($payload) ? $payload : []);
        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('site_content', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute([json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            } catch (Exception $e) {}
        }
        echo json_encode(['success' => true, 'content' => $payload]);
        exit;
    }
}

// 5. Catalog (/api/catalog)
if ($path === '/api/catalog' || strpos($path, '/api/catalog/') === 0) {
    $catalogFile = $dataDir . '/watches.json';
    $watches = pcLoadCatalogWatches($pdo, $dataDir);

    foreach ($watches as &$watch) {
        $specs = is_array($watch['specs'] ?? null) ? $watch['specs'] : [];
        $watch['assurances'] = poricroma_assurance_flags($watch['assurances'] ?? ($specs['assurances'] ?? null));
        $specs['assurances'] = $watch['assurances'];
        $watch['specs'] = $specs;
    }
    unset($watch);

    // GET /api/catalog
    if ($path === '/api/catalog' && $method === 'GET') {
        $salesAnalytics = pcBuildProductSalesAnalytics($pdo, $dataDir, $watches);
        $watches = $salesAnalytics['ranked_watches'];
        if (!isAdminAuthorized($baseDir)) $watches = array_map('pcPublicWatch', $watches);
        echo json_encode(['success' => true, 'count' => count($watches), 'watches' => $watches]);
        exit;
    }

    // GET /api/catalog/<id>
    if (strpos($path, '/api/catalog/') === 0 && $method === 'GET') {
        $watchId = urldecode(substr($path, strlen('/api/catalog/')));
        $salesAnalytics = pcBuildProductSalesAnalytics($pdo, $dataDir, $watches);
        $found = null;
        foreach ($salesAnalytics['ranked_watches'] as $candidate) {
            if ((string)($candidate['id'] ?? '') === $watchId) {
                $found = $candidate;
                break;
            }
        }
        if (!$found) {
            pcSendApiError('NOT_FOUND', 'Watch not found', 404);
            exit;
        }
        if (!isAdminAuthorized($baseDir)) $found = pcPublicWatch($found);
        echo json_encode(['success' => true, 'watch' => $found]);
        exit;
    }

    // POST /api/catalog (add/edit watch)
    if ($path === '/api/catalog' && $method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(5 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $price = (float)($payload['price'] ?? 0);
        if ($price < 10) {
            pcSendApiError('INVALID_WATCH_PRICE', 'Watch price must be at least ৳10.', 400);
            exit;
        }
        $catalogLock = @fopen($dataDir . '/.catalog.lock', 'c+');
        if (!$catalogLock || !flock($catalogLock, LOCK_EX)) {
            if (is_resource($catalogLock)) fclose($catalogLock);
            pcSendApiError('CATALOG_LOCK_FAILED', 'Catalog is temporarily busy. Please try again.', 503, true);
            exit;
        }
        $releaseCatalogLock = static function () use (&$catalogLock): void {
            if (is_resource($catalogLock)) { @flock($catalogLock, LOCK_UN); @fclose($catalogLock); $catalogLock = null; }
        };
        $watches = pcLoadCatalogWatches($pdo, $dataDir);
        $id = trim((string)($payload['id'] ?? ''));
        $foundIndex = -1;
        if ($id !== '') {
            foreach ($watches as $idx => $w) {
                if (strcasecmp((string)($w['id'] ?? ''), $id) === 0) {
                    $foundIndex = $idx;
                    $id = (string)$w['id'];
                    break;
                }
            }
        }
        $isNew = ($foundIndex < 0);
        $existing = $foundIndex >= 0 ? $watches[$foundIndex] : [];
        $incomingSpecs = is_array($payload['specs'] ?? null) ? $payload['specs'] : [];
        $specs = array_merge(is_array($existing['specs'] ?? null) ? $existing['specs'] : [], $incomingSpecs);
        $assuranceSource = $payload['assurances'] ?? ($specs['assurances'] ?? ($existing['assurances'] ?? null));
        $warrantyMetaWatch = array_merge(is_array($existing) ? $existing : [], $payload);
        $warrantyMetaWatch['specs'] = $specs;
        $warrantyMetaWatch['assurances'] = $assuranceSource;
        $warrantyMeta = pcWatchWarrantyMetadata($warrantyMetaWatch);
        $warrantyConfig = pcWarrantyConfigFromMetadata($warrantyMeta);
        $inBox = pcNormalizeInBox($payload, $existing);
        $flags = poricroma_assurance_flags($assuranceSource);
        $flags['warranty'] = (bool)$warrantyMeta['hasWarranty'];
        $specs['assurances'] = $flags;
        $specs['warranty'] = $warrantyConfig;
        $specs['inBox'] = $inBox;
        $specs['inBoxItems'] = $inBox['items'];
        $payload['specs'] = $specs;
        $payload['assurances'] = $flags;
        $payload['warranty'] = $warrantyConfig;
        $payload['warrantyInfo'] = $warrantyMeta;
        $payload['inBox'] = $inBox;
        $payload['inBoxItems'] = $inBox['items'];
        $payload['category'] = $payload['category'] ?? $payload['categories'] ?? ($existing['category'] ?? []);
        $payload['variants'] = $payload['variants'] ?? ($existing['variants'] ?? []);
        $payload['colors'] = $payload['colors'] ?? ($existing['colors'] ?? []);
        $payload['badgeType'] = $payload['badgeType'] ?? $payload['badge_type'] ?? ($existing['badgeType'] ?? ($existing['badge_type'] ?? 'bestseller'));
        $discount = pcNormalizeWatchDiscount($payload, $existing, $payload['originalPrice'] ?? $payload['original_price'] ?? null);
        $specs['discountType'] = $discount['discountType'];
        $specs['discountValue'] = $discount['discountValue'];
        $payload['specs'] = $specs;
        $payload['assurances'] = $flags;
        $payload['originalPrice'] = $discount['original_price'];
        $payload['original_price'] = $discount['original_price'];
        $payload['discountType'] = $discount['discountType'];
        $payload['discountValue'] = $discount['discountValue'];
        $originalPrice = $discount['original_price'];

        foreach (['brand' => 'casio', 'name' => 'Timepiece', 'ref' => $id, 'series' => 'PORICROMA LUXURY',
            'image' => '', 'badge' => '', 'badgeType' => 'bestseller', 'shortSpec' => ''] as $key => $fallback) {
            if (array_key_exists($key, $payload)) continue;
            $alias = $key === 'badgeType' ? 'badge_type' : ($key === 'shortSpec' ? 'short_spec' : null);
            if ($alias && array_key_exists($alias, $payload)) {
                $payload[$key] = $payload[$alias];
            } else {
                $payload[$key] = $existing[$key] ?? ($alias ? ($existing[$alias] ?? $fallback) : $fallback);
            }
        }
        if (!array_key_exists('inStock', $payload)) {
            $payload['inStock'] = array_key_exists('inStock', $existing) ? (bool)$existing['inStock'] : true;
        }
        if (!array_key_exists('gallery', $payload)) {
            $payload['gallery'] = $existing['gallery'] ?? ($payload['image'] ? [$payload['image']] : []);
        }
        $inventory = pcNormalizeInventory($payload, $existing);
        $previousInStock = !array_key_exists('inStock', $existing) || !empty($existing['inStock']);
        if (!empty($payload['inStock']) && !$previousInStock && $inventory['restockAlertEnabled'] && $inventory['lastRestockedAt'] === '') {
            $inventory['lastRestockedAt'] = gmdate('c');
        }
        foreach ($inventory as $key => $value) $payload[$key] = $value;

        [$strapOptions, $colorOptions] = pcCollectWatchFilterOptions($payload, $specs, $payload['variants']);
        $specs['strapTypes'] = array_values(array_map(static function ($o) { return $o['id']; }, $strapOptions));
        $specs['colors'] = array_values(array_map(static function ($o) { return $o['id']; }, $colorOptions));
        $payload['specs'] = $specs;
        $payload['colors'] = $colorOptions;

        $catList = $payload['category'] ?? ($payload['categories'] ?? ($existing['category'] ?? []));
        if (is_string($catList)) {
            $catList = array_values(array_filter(array_map('trim', explode(',', $catList))));
        } elseif (!is_array($catList)) {
            $catList = [];
        } else {
            $catList = array_values(array_filter(array_map('trim', array_map('strval', $catList))));
        }
        $bSlug = strtolower(trim((string)($payload['brand'] ?? ($existing['brand'] ?? 'casio'))));
        if ($bSlug !== '') {
            $lowerCats = array_map('strtolower', $catList);
            if (!in_array($bSlug, $lowerCats, true)) {
                array_unshift($catList, $bSlug);
            }
        }
        $payload['category'] = $catList;
        $payload['categories'] = $catList;

        $id = $id ?: ('pc-' . time() . '-' . bin2hex(random_bytes(3)));
        $payload['id'] = $id;
        $newSlug = pcSeoProductSlug($payload);
        pcSeoRemoveRedirect($pdo, $dataDir, '/watches/' . $newSlug);

        if ($foundIndex >= 0) {
            $oldSlug = pcSeoProductSlug($watches[$foundIndex]);
            $newSlug = pcSeoProductSlug(array_merge($watches[$foundIndex], $payload));
            if ($oldSlug !== $newSlug) {
                pcSeoRecordRedirect($pdo, $dataDir, '/watches/' . $oldSlug, '/watches/' . $newSlug, 'product', $id);
            }
            $watches[$foundIndex] = array_merge($watches[$foundIndex], $payload);
        } else {
            $watches[] = $payload;
        }

        if ($dbMode === 'pdo') {
            try {
                pcBeginImmediate($pdo);
                $stmt = $pdo->prepare("INSERT INTO watches (id, brand, name, ref, series, price, original_price, image, badge, badge_type, short_spec, in_stock, categories_json, specs_json, gallery_json, variants_json, colors_json, stock_quantity, cost_price, low_stock_threshold, restock_alert_enabled, last_restocked_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) ON CONFLICT(id) DO UPDATE SET brand=excluded.brand, name=excluded.name, ref=excluded.ref, series=excluded.series, price=excluded.price, original_price=excluded.original_price, image=excluded.image, badge=excluded.badge, badge_type=excluded.badge_type, short_spec=excluded.short_spec, in_stock=excluded.in_stock, categories_json=excluded.categories_json, specs_json=excluded.specs_json, gallery_json=excluded.gallery_json, variants_json=excluded.variants_json, colors_json=excluded.colors_json, stock_quantity=excluded.stock_quantity, cost_price=excluded.cost_price, low_stock_threshold=excluded.low_stock_threshold, restock_alert_enabled=excluded.restock_alert_enabled, last_restocked_at=excluded.last_restocked_at, updated_at=CURRENT_TIMESTAMP");
                $stmt->execute([
                    $id,
                    $payload['brand'] ?? 'casio',
                    $payload['name'] ?? 'Timepiece',
                    $payload['ref'] ?? $id,
                    $payload['series'] ?? 'PORICROMA LUXURY',
                    (float)($payload['price'] ?? 0),
                    (float)($payload['original_price'] ?? 0),
                    $payload['image'] ?? '',
                    $payload['badge'] ?? '',
                    $payload['badgeType'] ?? '',
                    $payload['shortSpec'] ?? ($payload['short_spec'] ?? ''),
                    !empty($payload['inStock']) ? 1 : 0,
                    json_encode($payload['category'] ?? []),
                    json_encode($payload['specs'] ?? []),
                    json_encode($payload['gallery'] ?? []),
                    json_encode($payload['variants'] ?? []),
                    json_encode($payload['colors'] ?? ($payload['specs']['colors'] ?? [])),
                    $inventory['stockQuantity'],
                    $inventory['costPrice'],
                    $inventory['lowStockThreshold'],
                    !empty($inventory['restockAlertEnabled']) ? 1 : 0,
                    $inventory['lastRestockedAt']
                ]);
                $mark = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('watches_initialized', '\"true\"', CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
                $mark->execute();
                if (pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $releaseCatalogLock();
                error_log('Poricroma catalog create/update failed: ' . $e->getMessage());
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not save timepiece.', 500, true);
                exit;
            }
        }
        jsonWrite($catalogFile, $watches); pcV2SyncCatalogFromFile($dataDir, $pdo);

        $filterConfig = pcLoadFilterConfig($pdo, $dataDir, $dbMode);
        $filterConfig['straps'] = pcMergeFilterOptions($filterConfig['straps'] ?? [], $strapOptions, 'straps');
        $filterConfig['colors'] = pcMergeFilterOptions($filterConfig['colors'] ?? [], $colorOptions, 'colors');
        pcSaveFilterConfig($pdo, $dataDir, $dbMode, $filterConfig);
        $releaseCatalogLock();
        pcLogAdminAction($pdo, $dataDir, $isNew ? 'catalog.create' : 'catalog.update', 'catalog', $id, [
            'price' => (float)($payload['price'] ?? 0),
            'inStock' => !empty($payload['inStock']),
            'fields' => array_map('strval', array_keys($payload))
        ]);
        if (!empty($payload['inStock']) && !$previousInStock) {
            $alerts = pcLoadAlerts($pdo, $dataDir);
            $reminders = pcLoadReminders($pdo, $dataDir);
            pcQueueBackInStockAlerts($alerts, $reminders, $payload, $dataDir, $pdo);
        }

        echo json_encode(['success' => true, 'watch' => $payload, 'filters' => $filterConfig]);
        exit;
    }

    // PATCH /api/catalog/<id>
    if (strpos($path, '/api/catalog/') === 0 && $method === 'PATCH') {
        requireAdmin($baseDir);
        $watchId = urldecode(substr($path, strlen('/api/catalog/')));
        [$payload, $perr] = readLimitedJsonBody(1 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        if (array_key_exists('price', $payload) && (!is_numeric($payload['price']) || (float)$payload['price'] < 10)) {
            pcSendApiError('INVALID_WATCH_PRICE', 'Watch price must be at least ৳10.', 400);
            exit;
        }
        $catalogLock = @fopen($dataDir . '/.catalog.lock', 'c+');
        if (!$catalogLock || !flock($catalogLock, LOCK_EX)) {
            if (is_resource($catalogLock)) fclose($catalogLock);
            pcSendApiError('CATALOG_LOCK_FAILED', 'Catalog is temporarily busy. Please try again.', 503, true);
            exit;
        }
        $watches = pcLoadCatalogWatches($pdo, $dataDir);
        $existing = null;
        foreach ($watches as $w) {
            if (strcasecmp((string)($w['id'] ?? ''), $watchId) === 0) {
                $existing = $w;
                $watchId = (string)$w['id'];
                break;
            }
        }
        if (!$existing) {
            flock($catalogLock, LOCK_UN);
            fclose($catalogLock);
            pcSendApiError('NOT_FOUND', 'Watch not found', 404);
            exit;
        }

        $next = $existing;
        $inventory = pcNormalizeInventory($payload, $existing);
        $nextInStock = array_key_exists('inStock', $payload)
            ? !empty($payload['inStock'])
            : (array_key_exists('in_stock', $payload) ? !empty($payload['in_stock']) : !empty($existing['inStock']));
        if ($nextInStock && empty($existing['inStock']) && $inventory['restockAlertEnabled'] && $inventory['lastRestockedAt'] === '') {
            $inventory['lastRestockedAt'] = gmdate('c');
        }
        $next['inStock'] = $nextInStock;
        $next['in_stock'] = $nextInStock ? 1 : 0;
        foreach ($inventory as $key => $value) $next[$key] = $value;
        if (array_key_exists('price', $payload)) {
            $next['price'] = (float)$payload['price'];
        }
        if (array_key_exists('badge', $payload)) {
            $next['badge'] = trim((string)$payload['badge']);
        }
        foreach (['colors' => 'colors', 'gallery' => 'gallery', 'variants' => 'variants'] as $payloadKey => $targetKey) {
            if (array_key_exists($payloadKey, $payload) && is_array($payload[$payloadKey])) {
                $next[$targetKey] = $payload[$payloadKey];
            }
        }
        $specs = is_array($existing['specs'] ?? null) ? $existing['specs'] : [];
        if (array_key_exists('specs', $payload) && is_array($payload['specs'])) {
            $specs = array_merge($specs, $payload['specs']);
        }
        if (array_key_exists('assurances', $payload) || array_key_exists('specs', $payload)) {
            $source = array_key_exists('assurances', $payload)
                ? $payload['assurances']
                : ($specs['assurances'] ?? null);
            $flags = poricroma_assurance_flags($source);
            $specs['assurances'] = $flags;
            $next['assurances'] = $flags;
        }
        $next['specs'] = $specs;
        $target = pcEnrichWatch($next);

        foreach ($watches as &$w) {
            if ($w['id'] === $watchId) { $w = $target; break; }
        }
        unset($w);

        $dbSpecs = $specs;
        if ($dbMode === 'pdo') {
            try {
                pcBeginImmediate($pdo);
                $stmt = $pdo->prepare("UPDATE watches SET price = ?, in_stock = ?, badge = ?, stock_quantity = ?, cost_price = ?, low_stock_threshold = ?, restock_alert_enabled = ?, last_restocked_at = ?, colors_json = ?, gallery_json = ?, variants_json = ?, specs_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $stmt->execute([
                    (float)($next['price'] ?? 0),
                    $nextInStock ? 1 : 0,
                    (string)($next['badge'] ?? ''),
                    $inventory['stockQuantity'],
                    $inventory['costPrice'],
                    $inventory['lowStockThreshold'],
                    !empty($inventory['restockAlertEnabled']) ? 1 : 0,
                    $inventory['lastRestockedAt'],
                    json_encode($next['colors'] ?? []),
                    json_encode($next['gallery'] ?? []),
                    json_encode($next['variants'] ?? []),
                    json_encode($dbSpecs),
                    $watchId
                ]);
                if (pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                flock($catalogLock, LOCK_UN);
                fclose($catalogLock);
                error_log('Poricroma catalog patch failed: ' . $e->getMessage());
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not update timepiece.', 500, true);
                exit;
            }
        }
        jsonWrite($catalogFile, $watches); pcV2SyncCatalogFromFile($dataDir, $pdo);
        flock($catalogLock, LOCK_UN);
        fclose($catalogLock);
        pcLogAdminAction($pdo, $dataDir, 'catalog.patch', 'catalog', $watchId, [
            'fields' => array_map('strval', array_keys($payload))
        ]);
        if ($nextInStock && empty($existing['inStock'])) {
            $alerts = pcLoadAlerts($pdo, $dataDir);
            $reminders = pcLoadReminders($pdo, $dataDir);
            pcQueueBackInStockAlerts($alerts, $reminders, $target, $dataDir, $pdo);
        }

        echo json_encode(['success' => true, 'watch' => $target]);
        exit;
    }

    // DELETE /api/catalog/<id>
    if (strpos($path, '/api/catalog/') === 0 && $method === 'DELETE') {
        requireAdmin($baseDir);
        $watchId = urldecode(substr($path, strlen('/api/catalog/')));
        $catalogLock = @fopen($dataDir . '/.catalog.lock', 'c+');
        if (!$catalogLock || !flock($catalogLock, LOCK_EX)) {
            if (is_resource($catalogLock)) fclose($catalogLock);
            pcSendApiError('CATALOG_LOCK_FAILED', 'Catalog is temporarily busy. Please try again.', 503, true);
            exit;
        }
        $watches = pcLoadCatalogWatches($pdo, $dataDir);
        $matchedWatch = null;
        foreach ($watches as $watch) {
            if (strcasecmp((string)($watch['id'] ?? ''), $watchId) === 0) {
                $matchedWatch = $watch;
                $watchId = (string)$watch['id'];
                break;
            }
        }
        if (!$matchedWatch) {
            flock($catalogLock, LOCK_UN);
            fclose($catalogLock);
            pcSendApiError('NOT_FOUND', 'Watch not found.', 404);
            exit;
        }
        pcSeoRecordRedirect($pdo, $dataDir, '/watches/' . pcSeoProductSlug($matchedWatch), '/watches/', 'product', $watchId);
        $watches = array_values(array_filter($watches, function($w) use ($watchId) { return strcasecmp((string)($w['id'] ?? ''), $watchId) !== 0; }));

        if ($dbMode === 'pdo') {
            try {
                pcBeginImmediate($pdo);
                $stmt = $pdo->prepare("DELETE FROM watches WHERE id = ?");
                $stmt->execute([$watchId]);
                $mark = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('watches_initialized', '\"true\"', CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
                $mark->execute();
                if (pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                flock($catalogLock, LOCK_UN);
                fclose($catalogLock);
                error_log('Poricroma catalog delete failed: ' . $e->getMessage());
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not delete timepiece.', 500, true);
                exit;
            }
        }
        jsonWrite($catalogFile, $watches); pcV2SyncCatalogFromFile($dataDir, $pdo);
        flock($catalogLock, LOCK_UN);
        fclose($catalogLock);
        pcLogAdminAction($pdo, $dataDir, 'catalog.delete', 'catalog', $watchId, ['deleted' => true]);

        echo json_encode(['success' => true, 'deleted' => $watchId]);
        exit;
    }
}

// 6. Orders (/api/orders)
if ($path === '/api/orders' || strpos($path, '/api/orders/') === 0) {
    $ordersFile = $dataDir . '/orders.json';
    $orders = array_map('pcOrderWithCodMeta', jsonRead($ordersFile, []));

    if ($dbMode === 'pdo') {
        try {
            $stmt = $pdo->query("SELECT * FROM orders ORDER BY rowid DESC");
            $dbOrders = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $row['items'] = json_decode($row['items_json'] ?? '[]', true) ?: [];
                $row['timeline'] = json_decode($row['timeline_json'] ?? '[]', true) ?: [];
                $dbOrders[] = pcOrderWithCodMeta($row);
            }
            if (!empty($dbOrders)) $orders = $dbOrders;
        } catch (Exception $e) {}
    }

    // DELETE /api/orders (clear all orders)
    if (in_array($path, ['/api/orders', '/api/orders/'], true) && $method === 'DELETE') {
        requireAdmin($baseDir);
        $orderLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if ($orderLock) @flock($orderLock, LOCK_EX);
        $orders = pcLoadAllOrders($pdo, $dataDir);
        foreach ($orders as $ord) {
            if (!empty($ord['id'])) pcOrderInventoryChange($pdo, $dataDir, (string)$ord['id'], [], true);
        }
        $deleted = count($orders);
        jsonWrite($ordersFile, []);
        pcV2RebuildOrders($dataDir, []);
        jsonWrite($dataDir . '/order_idempotency.json', []);
        if ($dbMode === 'pdo') {
            try {
                pcBeginImmediate($pdo);
                $pdo->exec('DELETE FROM orders');
                $pdo->exec('DELETE FROM order_idempotency');
                $stmt = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES ('orders_initialized', '\"true\"', CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute();
                if (pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
            }
        }
        if (is_resource($orderLock)) { @flock($orderLock, LOCK_UN); @fclose($orderLock); }
        pcLogAdminAction($pdo, $dataDir, 'order.clear_all', 'order', '', ['deleted_count' => $deleted]);
        echo json_encode([
            'success' => true,
            'message' => 'All order data cleared successfully (' . $deleted . ' orders removed)',
            'deleted_count' => $deleted
        ]);
        exit;
    }

    // GET /api/orders
    if ($path === '/api/orders' && $method === 'GET') {
        if (!pcRateLimit($dataDir, 'lookup', 120, 60)) exit;
        $phoneQuery = trim($_GET['phone'] ?? '');
        $idQuery = trim($_GET['id'] ?? '');
        $refQuery = trim($_GET['ref'] ?? '');
        $isAdmin = isAdminAuthorized($baseDir);
        $trackingToken = pcRequestTrackingToken();
        $allowPublicNotes = pcPublicNotesAllowed($pdo, $dataDir);
        $publicOrderView = function ($order) use ($allowPublicNotes) {
            return pcPublicOrderProjection($order, $allowPublicNotes);
        };
        $publicFullOrderView = function ($order) use ($allowPublicNotes) {
            return $allowPublicNotes ? $order : pcPublicOrderWithoutNotes($order);
        };

        if ($phoneQuery) {
            $normQuery = pcNormalizePhoneDigits($phoneQuery);
            if (strlen($normQuery) < 11) {
                echo json_encode(['success' => true, 'count' => 0, 'orders' => []]);
                exit;
            }
            $matched = array_values(array_filter($orders, function($o) use ($normQuery) {
                return pcNormalizePhoneDigits($o['phone'] ?? '') === $normQuery;
            }));
            pcRecordSecurityEvent($dataDir, 'order_lookup', 'phone lookup', $path, ['found' => count($matched), 'authorized' => $isAdmin]);
            $result = $isAdmin ? $matched : array_map($publicOrderView, $matched);
            echo json_encode(['success' => true, 'count' => count($result), 'orders' => $result]);
            exit;
        }

        if ($idQuery || $refQuery) {
            $cleanId = strtoupper(trim($idQuery ?: $refQuery));
            $matched = array_values(array_filter($orders, function($o) use ($cleanId) {
                return strtoupper((string)($o['id'] ?? '')) === $cleanId || strtoupper((string)($o['ref'] ?? '')) === $cleanId;
            }));
            $authorizedMatches = $trackingToken !== ''
                ? array_values(array_filter($matched, function($o) use ($trackingToken) { return pcVerifyTrackingToken($trackingToken, $o); }))
                : [];
            $tokenAuthorized = count($authorizedMatches) > 0;
            if ($isAdmin) {
                $result = $matched;
            } elseif ($tokenAuthorized) {
                $result = array_map($publicFullOrderView, $authorizedMatches);
            } else {
                $result = array_map($publicOrderView, $matched);
            }
            pcRecordSecurityEvent($dataDir, 'order_lookup', 'id lookup', $path, ['found' => count($matched), 'authorized' => (bool)($isAdmin || $tokenAuthorized)]);
            echo json_encode(['success' => true, 'count' => count($result), 'orders' => $result]);
            exit;
        }

        requireAdmin($baseDir);
        echo json_encode(['success' => true, 'count' => count($orders), 'orders' => $orders]);
        exit;
    }

    // GET /api/orders/<id>
    if (preg_match('#^/api/orders/([^/]+)$#', $path, $matches) && $method === 'GET') {
        $orderId = strtoupper(urldecode($matches[1]));
        if (in_array($orderId, ['BULK-STATUS'], true)) {
            pcSendApiError('NOT_FOUND', 'Order not found', 404);
            exit;
        }
        if (!pcRateLimit($dataDir, 'lookup', 120, 60)) exit;
        $found = null;
        foreach ($orders as $o) {
            if (strtoupper((string)($o['id'] ?? '')) === $orderId || strtoupper((string)($o['ref'] ?? '')) === $orderId) {
                $found = $o;
                break;
            }
        }
        if (!$found) {
            pcSendApiError('NOT_FOUND', 'Order not found', 404);
            exit;
        }
        $isAdmin = isAdminAuthorized($baseDir);
        $tokenAuthorized = pcVerifyTrackingToken(pcRequestTrackingToken(), $found);
        pcRecordSecurityEvent($dataDir, 'order_lookup', 'single order lookup', $path, ['found' => 1, 'authorized' => (bool)($isAdmin || $tokenAuthorized)]);
        $authorized = $isAdmin || $tokenAuthorized;
        if ($isAdmin) {
            $visibleOrder = $found;
        } elseif ($authorized) {
            $visibleOrder = pcPublicNotesAllowed($pdo, $dataDir) ? $found : pcPublicOrderWithoutNotes($found);
        } else {
            $visibleOrder = pcPublicOrderProjection($found, pcPublicNotesAllowed($pdo, $dataDir));
        }
        echo json_encode(['success' => true, 'order' => $visibleOrder]);
        exit;
    }

    // POST /api/orders (create order)
    if ($path === '/api/orders' && $method === 'POST') {
        $orderIsAdmin = isAdminAuthorized($baseDir);
        if (!$orderIsAdmin && !pcRateLimit($dataDir, 'checkout', 10, 900)) exit;
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        if (!$orderIsAdmin) {
            $honeypot = $payload['website'] ?? null;
            if (!is_string($honeypot) || trim($honeypot) !== '') {
                pcSendApiError('BOT_CHECK_FAILED', 'The order could not be verified. Please refresh and try again.', 400);
                exit;
            }
            $phoneKey = pcNormalizePhoneDigits($payload['phone'] ?? '');
            if (!pcRateLimit($dataDir, 'checkout_phone', 3, 3600, $phoneKey)) exit;
            unset($payload['website']);
        }
        $showPublicNotes = pcPublicNotesAllowed($pdo, $dataDir);
        $rawIdempotencyKey = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ($payload['idempotencyKey'] ?? ($payload['idempotency_key'] ?? ''));
        if (!is_scalar($rawIdempotencyKey)) {
            pcSendApiError('INVALID_IDEMPOTENCY_KEY', 'Checkout key is invalid.', 400);
            exit;
        }
        $idempotencyKey = trim((string)$rawIdempotencyKey);
        if (strlen($idempotencyKey) > 200) {
            pcSendApiError('INVALID_IDEMPOTENCY_KEY', 'Checkout key is too long.', 400);
            exit;
        }
        $orderLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if (!$orderLock || !flock($orderLock, LOCK_EX)) {
            if (is_resource($orderLock)) fclose($orderLock);
            pcSendApiError('ORDER_LOCK_FAILED', 'Orders are temporarily unavailable. Please try again.', 503, true);
            exit;
        }
        $releaseOrderLock = static function () use (&$orderLock): void {
            if (is_resource($orderLock)) {
                @flock($orderLock, LOCK_UN);
                @fclose($orderLock);
                $orderLock = null;
            }
        };
        $orders = pcLoadAllOrders($pdo, $dataDir);
        $idempotencyFile = $dataDir . '/order_idempotency.json';
        $idempotencyMap = jsonRead($idempotencyFile, []);
        if ($idempotencyKey !== '') {
            $existingId = null;
            if ($dbMode === 'pdo') {
                $stmt = $pdo->prepare('SELECT order_id FROM order_idempotency WHERE key = ?');
                $stmt->execute([$idempotencyKey]);
                $existingId = $stmt->fetchColumn() ?: null;
            } else {
                $existingId = $idempotencyMap[$idempotencyKey] ?? null;
            }
            if ($existingId !== null) {
                foreach ($orders as $candidate) {
                    if (strtoupper((string)($candidate['id'] ?? '')) === strtoupper((string)$existingId)) {
                        $visibleOrder = ($orderIsAdmin || $showPublicNotes) ? $candidate : pcPublicOrderWithoutNotes($candidate);
                        $releaseOrderLock();
                        echo json_encode(['success' => true, 'order' => $visibleOrder, 'duplicate' => true]);
                        exit;
                    }
                }
                $releaseOrderLock();
                pcSendApiError('IDEMPOTENCY_CONFLICT', 'This checkout key was already used for a removed order. Refresh checkout to place a new order.', 409);
                exit;
            }
        }
        if (isset($payload['phone'])) {
            $normPhone = pcNormalizePhone($payload['phone']);
            if (!$orderIsAdmin && !pcIsValidBdPhone($normPhone)) {
                $releaseOrderLock();
                pcSendApiError('INVALID_PHONE', 'Enter a valid Bangladesh mobile number (01XXXXXXXXX).', 400);
                exit;
            }
            $payload['phone'] = $normPhone;
        }
        $submittedId = trim((string)($payload['id'] ?? ($payload['ref'] ?? '')));
        $id = $orderIsAdmin && $submittedId !== ''
            ? $submittedId
            : 'PC-' . strtoupper(bin2hex(random_bytes(6)));
        $payload['id'] = $id;
        $payload['ref'] = $orderIsAdmin && !empty($payload['ref']) ? $payload['ref'] : $id;
        $payload['status'] = $orderIsAdmin ? ($payload['status'] ?? 'processing') : 'processing';
        $payload['step'] = $orderIsAdmin ? (int)($payload['step'] ?? 0) : 0;
        if (!$orderIsAdmin) {
            foreach (['payment_status', 'payment_reference', 'verified_at', 'verified_by'] as $protectedKey) unset($payload[$protectedKey]);
        }
        $payload['deliveryZone'] = $payload['deliveryZone'] ?? ($payload['delivery_zone'] ?? '');
        $payload['delivery_zone'] = $payload['deliveryZone'];
        $payload['paymentMethod'] = $payload['paymentMethod'] ?? ($payload['payment_method'] ?? 'Cash on Delivery');
        $payload['payment_method'] = $payload['paymentMethod'];
        if (!$orderIsAdmin && !preg_match('/online|bkash|nagad|card|gateway|zini/i', (string)$payload['paymentMethod'])) {
            $payCfg = pcPaySettings($pdo, $dataDir);
            if (($payCfg['methods']['cod'] ?? true) === false) {
                $releaseOrderLock();
                pcSendApiError('PAYMENT_METHOD_DISABLED', 'Cash on Delivery is currently unavailable. Please choose Online Payment.', 400);
                exit;
            }
        }
        $payload['deliveryNote'] = $payload['deliveryNote'] ?? ($payload['delivery_note'] ?? '');
        $payload['delivery_note'] = $payload['deliveryNote'];
        $payload['source'] = pcNormalizeOrderSource($payload);
        $attribution = pcNormalizeAdAttribution($payload['attribution'] ?? []);
        $metaPixelEventId = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($payload['metaPixelEventId'] ?? ($attribution['metaPixelEventId'] ?? '')));
        if ($metaPixelEventId !== '') $attribution['metaPixelEventId'] = substr($metaPixelEventId, 0, 100);
        $payload['attribution'] = $attribution;
        $payload['metaPixelEventId'] = $attribution['metaPixelEventId'] ?? '';
        $orderIsAdmin = isAdminAuthorized($baseDir);
        $payload['placedAt'] = $payload['placedAt'] ?? ($payload['placed_at'] ?? date('c'));
        $payload['placed_at'] = $payload['placedAt'];
        $payload['expectedDelivery'] = $payload['expectedDelivery'] ?? ($payload['expected_delivery'] ?? date('c', time() + 172800));
        $payload['expected_delivery'] = $payload['expectedDelivery'];
        [$totals, $pricingError] = pcAuthoritativeOrderPricing($pdo, $dataDir, $payload, !$orderIsAdmin);
        if ($pricingError) {
            $releaseOrderLock();
            pcSendApiError('INVALID_ORDER_TOTALS', $pricingError, 400);
            exit;
        }
        $payload['items'] = $totals['items'];
        $payload['subtotal'] = $totals['subtotal'];
        $payload['deliveryFee'] = $totals['deliveryFee'];
        $payload['delivery_fee'] = $totals['deliveryFee'];
        $payload['deliveryZone'] = $totals['deliveryZone'] ?? $payload['deliveryZone'];
        $payload['delivery_zone'] = $payload['deliveryZone'];
        $payload['discount'] = $totals['discount'];
        $payload['total'] = $totals['total'];
        $payload['freeShipping'] = $totals['freeShipping'];
        $payload['pricingSnapshot'] = $totals['pricing_snapshot'];
        $payload['pricing_snapshot_json'] = json_encode($totals['pricing_snapshot']);
        $discountCode = pcCouponCodeFromSource($payload);
        $payload['discountCode'] = $discountCode;
        $payload['discount_code'] = $discountCode;
        $payload['codMeta'] = pcNormalizeCodMeta($payload['codMeta'] ?? []);
        $payload['location'] = pcNormalizeOrderLocation($payload);
        $payload['location_json'] = json_encode($payload['location']);

        $inventoryReserved = false;
        if ($dbMode !== 'pdo' && !in_array(strtolower((string)$payload['status']), ['cancelled', 'canceled', 'returned', 'refused'], true)) {
            $inventoryError = pcOrderInventoryChange($pdo, $dataDir, (string)$id, $payload['items'] ?? []);
            if ($inventoryError !== '') {
                flock($orderLock, LOCK_UN);
                fclose($orderLock);
                pcSendApiError('INVENTORY_UNAVAILABLE', $inventoryError, 409);
                exit;
            }
            $inventoryReserved = true;
        }

        if ($dbMode === 'pdo') {
            try {
                pcBeginImmediate($pdo);
                if ($idempotencyKey !== '') {
                    $stmt = $pdo->prepare('SELECT order_id FROM order_idempotency WHERE key = ?');
                    $stmt->execute([$idempotencyKey]);
                    $existingId = $stmt->fetchColumn();
                    if ($existingId) {
                        pcRollbackTransaction($pdo);
                        $allOrders = pcLoadAllOrders($pdo, $dataDir);
                        foreach ($allOrders as $candidate) {
                            if (strtoupper((string)($candidate['id'] ?? '')) === strtoupper((string)$existingId)) {
                                $visibleOrder = ($orderIsAdmin || $showPublicNotes) ? $candidate : pcPublicOrderWithoutNotes($candidate);
                                $releaseOrderLock();
                                echo json_encode(['success' => true, 'order' => $visibleOrder, 'duplicate' => true]);
                                exit;
                            }
                        }
                        $releaseOrderLock();
                        pcSendApiError('IDEMPOTENCY_CONFLICT', 'This checkout key is already in use.', 409);
                        exit;
                    }
                }
                if (!in_array(strtolower((string)$payload['status']), ['cancelled', 'canceled', 'returned', 'refused'], true)) {
                    $inventoryError = pcOrderInventoryChange($pdo, $dataDir, (string)$id, $payload['items'] ?? []);
                    if ($inventoryError !== '') {
                        pcRollbackTransaction($pdo);
                        flock($orderLock, LOCK_UN);
                        fclose($orderLock);
                        pcSendApiError('INVENTORY_UNAVAILABLE', $inventoryError, 409);
                        exit;
                    }
                    $inventoryReserved = true;
                }
                $stmt = $pdo->prepare("INSERT INTO orders (id, ref, customer, phone, email, destination, address, delivery_zone, status, step, placed_at, expected_delivery, delivery_fee, discount, subtotal, total, payment_method, delivery_note, discount_code, source, cod_meta_json, location_json, attribution_json, pricing_snapshot_json, items_json, timeline_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([
                    $id,
                    $payload['ref'],
                    $payload['customer'] ?? ($payload['name'] ?? ''),
                    $payload['phone'] ?? '',
                    $payload['email'] ?? '',
                    $payload['destination'] ?? ($payload['city'] ?? ''),
                    $payload['address'] ?? '',
                    $payload['delivery_zone'],
                    $payload['status'],
                    $payload['step'],
                    $payload['placed_at'],
                    $payload['expected_delivery'],
                    $payload['delivery_fee'],
                    $payload['discount'],
                    $payload['subtotal'],
                    $payload['total'],
                    $payload['payment_method'],
                    $payload['delivery_note'],
                    $discountCode,
                    $payload['source'],
                    json_encode($payload['codMeta']),
                    json_encode($payload['location']),
                    json_encode($attribution),
                    $payload['pricing_snapshot_json'],
                    json_encode($payload['items'] ?? []),
                    json_encode($payload['timeline'] ?? [])
                ]);
                if ($idempotencyKey !== '') {
                    $stmt = $pdo->prepare('INSERT INTO order_idempotency (key, order_id) VALUES (?, ?)');
                    $stmt->execute([$idempotencyKey, $id]);
                }
                pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                if ($idempotencyKey !== '') {
                    $stmt = $pdo->prepare('SELECT order_id FROM order_idempotency WHERE key = ?');
                    $stmt->execute([$idempotencyKey]);
                    $existingId = $stmt->fetchColumn();
                    if ($existingId) {
                        foreach (pcLoadAllOrders($pdo, $dataDir) as $candidate) {
                            if (strtoupper((string)($candidate['id'] ?? '')) === strtoupper((string)$existingId)) {
                                $visibleOrder = ($orderIsAdmin || $showPublicNotes) ? $candidate : pcPublicOrderWithoutNotes($candidate);
                                flock($orderLock, LOCK_UN);
                                fclose($orderLock);
                                echo json_encode(['success' => true, 'order' => $visibleOrder, 'duplicate' => true]);
                                exit;
                            }
                        }
                    }
                }
                flock($orderLock, LOCK_UN);
                fclose($orderLock);
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not save the order. Please try again.', 500, true);
                exit;
            }
        }

        if ($idempotencyKey !== '') {
            $idempotencyMap[$idempotencyKey] = $id;
        }
        array_unshift($orders, $payload);
        $ordersWritten = jsonWrite($ordersFile, $orders);
        $idemWritten = $idempotencyKey === '' || jsonWrite($idempotencyFile, $idempotencyMap);
        if ($dbMode !== 'pdo' && (!$ordersWritten || !$idemWritten)) {
            if ($inventoryReserved) pcOrderInventoryChange($pdo, $dataDir, (string)$id, [], true);
            $releaseOrderLock();
            pcSendApiError('DATABASE_WRITE_FAILED', 'Could not save the order. Please try again.', 500, true);
            exit;
        }
        pcV2RebuildOrders($dataDir, $orders);
        $releaseOrderLock();

        $consents = pcLoadConsents($pdo, $dataDir);
        $reminders = pcLoadReminders($pdo, $dataDir);
        pcQueueOrderUpdate($consents, $reminders, $payload, 'order_placed', (string)($payload['status'] ?? 'processing'), (string)($payload['placed_at'] ?? ''), $dataDir, $pdo);

        if ($orderIsAdmin) {
            pcLogAdminAction($pdo, $dataDir, 'order.created', 'order', (string)$id, [
                'status' => (string)($payload['status'] ?? 'processing'),
                'source' => (string)($payload['source'] ?? 'Website'),
                'total' => (float)($payload['total'] ?? 0),
                'item_count' => is_array($payload['items'] ?? null) ? count($payload['items']) : 0
            ]);
        }
        $receiptEmail = pcSendOrderReceiptEmail($payload, $pdo, $dataDir, pcPayPublicOrigin());
        $adminEmail = pcSendAdminNewOrderEmail($payload, $pdo, $dataDir, pcPayPublicOrigin());
        $visibleOrder = ($orderIsAdmin || $showPublicNotes) ? $payload : pcPublicOrderWithoutNotes($payload);
        echo json_encode(['success' => true, 'order' => $visibleOrder, 'receiptEmail' => $receiptEmail, 'adminEmail' => $adminEmail]);
        exit;
    }

    // POST /api/orders/<id>/send-receipt (admin only)
    if (preg_match('#^/api/orders/([^/]+)/send-receipt$#', $path, $matches) && in_array($method, ['POST', 'GET'], true)) {
        requireAdmin($baseDir);
        $orderId = strtoupper(urldecode($matches[1]));
        $found = null;
        foreach ($orders as $candidate) {
            if (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId) {
                $found = $candidate;
                break;
            }
        }
        if (!$found) {
            pcSendApiError('NOT_FOUND', 'Order not found', 404);
            exit;
        }
        if (strtolower((string)($found['status'] ?? '')) === 'confirmed' && (
            strtolower((string)($found['payment_status'] ?? '')) === 'paid'
            || preg_match('/online|bkash|nagad|card|gateway|zini/i', (string)($found['payment_method'] ?? ''))
        )) {
            $receiptEmail = pcSendOrderStatusEmail($found, 'confirmed', '', 1, $pdo, $dataDir, pcPayPublicOrigin(), 'Poricroma Online Payment System', true, true);
        } else {
            $receiptEmail = pcSendOrderReceiptEmail($found, $pdo, $dataDir, pcPayPublicOrigin(), true);
        }
        echo json_encode(['success' => (bool)($receiptEmail['sent'] ?? false), 'receiptEmail' => $receiptEmail]);
        exit;
    }

    // POST /api/orders/<id>/status
    if (preg_match('#^/api/orders/([^/]+)/status$#', $path, $matches) && $method === 'POST') {
        requireAdmin($baseDir);
        $orderId = urldecode($matches[1]);
        [$payload, $perr] = readLimitedJsonBody(512 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $newStatus = pcNormalizeOrderStatus($payload['status'] ?? 'processing');
        $note = $payload['note'] ?? '';

        $canonicalStep = ['processing' => 0, 'confirmed' => 1, 'in_transit' => 2, 'delivered' => 3, 'cancelled' => 1, 'returned' => 3];
        if (!isset($canonicalStep[$newStatus])) { pcSendApiError('INVALID_STATUS', 'The selected order status is not supported.', 400); exit; }
        $newStep = isset($payload['step']) ? (int)$payload['step'] : $canonicalStep[$newStatus];
        if ($newStep !== $canonicalStep[$newStatus]) { pcSendApiError('INVALID_STATUS_STEP', 'The order step does not match the selected status.', 400); exit; }

        $orderLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if (!$orderLock || !flock($orderLock, LOCK_EX)) {
            if (is_resource($orderLock)) fclose($orderLock);
            pcSendApiError('ORDER_LOCK_FAILED', 'Orders are temporarily unavailable. Please try again.', 503, true);
            exit;
        }
        if ($dbMode === 'pdo') {
            pcBeginImmediate($pdo);
        }
        $orders = pcLoadAllOrders($pdo, $dataDir);
        $targetOrder = null;
        $foundCurrentOrder = false;
        $inventoryOrderId = '';
        foreach ($orders as $candidate) {
            if (strtoupper((string)($candidate['id'] ?? '')) === strtoupper($orderId) || strtoupper((string)($candidate['ref'] ?? '')) === strtoupper($orderId)) {
                $foundCurrentOrder = true;
                $inventoryOrderId = (string)($candidate['id'] ?? $orderId);
                if (!pcOrderStatusTransitionAllowed($candidate['status'] ?? '', $newStatus)) {
                    if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                    if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                    pcSendApiError('INVALID_STATUS_TRANSITION', 'The order cannot move to the selected status from its current state.', 409);
                    exit;
                }
                break;
            }
        }
        if (!$foundCurrentOrder) {
            if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
            if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
            pcSendApiError('NOT_FOUND', 'Order not found.', 404);
            exit;
        }
        if (in_array($newStatus, ['cancelled', 'returned'], true)) {
            $inventoryError = pcOrderInventoryChange($pdo, $dataDir, $inventoryOrderId, [], true);
            if ($inventoryError !== '') {
                if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                pcSendApiError('INVENTORY_RESTORE_FAILED', $inventoryError, 409);
                exit;
            }
        }
        foreach ($orders as &$o) {
            if (strtoupper((string)($o['id'] ?? '')) !== strtoupper($orderId) && strtoupper((string)($o['ref'] ?? '')) !== strtoupper($orderId)) continue;
            if (is_array($payload['codMeta'] ?? null)) {
                $currentCodMeta = pcNormalizeCodMeta($o['codMeta'] ?? []);
                $mergedCodMeta = $currentCodMeta;
                foreach (['courier', 'awb', 'trackingLink', 'attempts', 'ndrReason', 'ndrNote', 'codStatus', 'reconciliationNote', 'reconciledAt'] as $field) {
                    if (array_key_exists($field, $payload['codMeta'])) $mergedCodMeta[$field] = $payload['codMeta'][$field];
                }
                $o['codMeta'] = pcNormalizeCodMeta($mergedCodMeta);
            }
            $o['status'] = $newStatus;
            $o['step'] = $newStep;
            if ($note) $o['delivery_note'] = $note;
            $timeline = is_array($o['timeline'] ?? null) ? $o['timeline'] : [];
            $timeline[] = [
                'status' => $newStatus,
                'step' => (int)$newStep,
                'title' => pcOrderStatusTitle($newStatus),
                'time' => gmdate('c'),
                'note' => substr((string)$note, 0, 240)
            ];
            $o['timeline'] = $timeline;
            $o['updated_at'] = gmdate('c');
            $targetOrder = $o;
            break;
        }
        unset($o);
        pcLogAdminAction($pdo, $dataDir, 'order.status', 'order', (string)($targetOrder['id'] ?? $orderId), ['status' => $newStatus, 'step' => $newStep, 'note' => $note]);

        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("UPDATE orders SET status = ?, step = ?, delivery_note = ?, cod_meta_json = ?, timeline_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?");
                $stmt->execute([
                    $newStatus,
                    $newStep,
                    (string)($targetOrder['delivery_note'] ?? ''),
                    json_encode($targetOrder['codMeta'] ?? pcNormalizeCodMeta([])),
                    json_encode($targetOrder['timeline'] ?? []),
                    strtoupper((string)($targetOrder['id'] ?? $orderId))
                ]);
                pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not update the order status.', 500, true);
                exit;
            }
        } elseif (!jsonWrite($ordersFile, $orders)) {
            if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
            pcSendApiError('DATABASE_WRITE_FAILED', 'Could not update the order status.', 500, true);
            exit;
        }
        if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
        pcV2RebuildOrders($dataDir, $orders);
        if ($targetOrder) {
            $consents = pcLoadConsents($pdo, $dataDir);
            $reminders = pcLoadReminders($pdo, $dataDir);
            pcQueueOrderUpdate($consents, $reminders, $targetOrder, 'order_status', (string)$newStatus, (string)$newStep, $dataDir, $pdo);
        }
        $statusEmail = $targetOrder ? pcSendOrderStatusEmail($targetOrder, (string)$newStatus, $note, $newStep, $pdo, $dataDir, pcPayPublicOrigin(), (string)($payload['confirmed_by'] ?? $payload['confirmedBy'] ?? '')) : null;

        echo json_encode([
            'success' => true,
            'status' => $newStatus,
            'step' => $newStep,
            'order' => $targetOrder,
            'statusEmail' => $statusEmail
        ]);
        exit;
    }

    // POST /api/orders/bulk-status
    if ($path === '/api/orders/bulk-status' && $method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(512 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $ids = array_values(array_filter(array_map('strtoupper', array_map('trim', (array)($payload['ids'] ?? [])))));
        $newStatus = pcNormalizeOrderStatus($payload['status'] ?? 'processing');
        $canonicalStep = ['processing' => 0, 'confirmed' => 1, 'in_transit' => 2, 'delivered' => 3, 'cancelled' => 1, 'returned' => 3];
        if (!isset($canonicalStep[$newStatus])) { pcSendApiError('INVALID_STATUS', 'The selected order status is not supported.', 400); exit; }
        $newStep = isset($payload['step']) ? (int)$payload['step'] : $canonicalStep[$newStatus];
        if ($newStep !== $canonicalStep[$newStatus]) { pcSendApiError('INVALID_STATUS_STEP', 'The order step does not match the selected status.', 400); exit; }
        $note = trim((string)($payload['note'] ?? '')) ?: ('Bulk status update: ' . $newStatus);

        $orderLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if (!$orderLock || !flock($orderLock, LOCK_EX)) {
            if (is_resource($orderLock)) fclose($orderLock);
            pcSendApiError('ORDER_LOCK_FAILED', 'Orders are temporarily unavailable. Please try again.', 503, true);
            exit;
        }
        if ($dbMode === 'pdo') {
            pcBeginImmediate($pdo);
        }
        $orders = pcLoadAllOrders($pdo, $dataDir);
        $matchedOrders = [];
        foreach ($orders as $candidate) {
            $candidateId = strtoupper((string)($candidate['id'] ?? ''));
            $candidateRef = strtoupper((string)($candidate['ref'] ?? ''));
            if (!in_array($candidateId, $ids, true) && !in_array($candidateRef, $ids, true)) continue;
            if (!pcOrderStatusTransitionAllowed($candidate['status'] ?? '', $newStatus)) {
                if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                pcSendApiError('INVALID_STATUS_TRANSITION', 'At least one order cannot move to the selected status.', 409);
                exit;
            }
            $matchedOrders[] = $candidate;
        }
        if (in_array($newStatus, ['cancelled', 'returned'], true)) {
            foreach ($matchedOrders as $candidate) {
                $inventoryError = pcOrderInventoryChange($pdo, $dataDir, (string)($candidate['id'] ?? ''), [], true);
                if ($inventoryError !== '') {
                    if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                    if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                    pcSendApiError('INVENTORY_RESTORE_FAILED', $inventoryError, 409);
                    exit;
                }
            }
        }
        $updatedIds = [];
        foreach ($orders as &$o) {
            if (!in_array(strtoupper((string)($o['id'] ?? '')), $ids, true)
                && !in_array(strtoupper((string)($o['ref'] ?? '')), $ids, true)) continue;
            $o['status'] = $newStatus;
            $o['step'] = $newStep;
            $o['delivery_note'] = $note;
            $timeline = is_array($o['timeline'] ?? null) ? $o['timeline'] : [];
            $timeline[] = ['status' => $newStatus, 'step' => $newStep, 'title' => pcOrderStatusTitle($newStatus), 'time' => gmdate('c'), 'note' => $note];
            $o['timeline'] = $timeline;
            $o['updated_at'] = gmdate('c');
            $updatedIds[] = strtoupper((string)$o['id']);
        }
        unset($o);
        if ($updatedIds) {
            if ($dbMode === 'pdo') {
                try {
                    $stmt = $pdo->prepare("UPDATE orders SET status = ?, step = ?, delivery_note = ?, timeline_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?");
                    foreach ($orders as $o) {
                        $orderId = strtoupper((string)($o['id'] ?? ''));
                        if (!in_array($orderId, $updatedIds, true)) continue;
                        $stmt->execute([$newStatus, $newStep, (string)($o['delivery_note'] ?? ''), json_encode($o['timeline'] ?? []), $orderId]);
                    }
                    pcCommitTransaction($pdo);
                } catch (Exception $e) {
                    if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                    if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                    pcSendApiError('DATABASE_WRITE_FAILED', 'Could not update the selected order statuses.', 500, true);
                    exit;
                }
            } elseif (!jsonWrite($ordersFile, $orders)) {
                if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not update the selected order statuses.', 500, true);
                exit;
            }
            pcV2RebuildOrders($dataDir, $orders);
            pcLogAdminAction($pdo, $dataDir, 'order.bulk_status', 'order', '', ['count' => count($updatedIds), 'status' => $newStatus, 'ids' => $updatedIds]);
            $consents = pcLoadConsents($pdo, $dataDir);
            $reminders = pcLoadReminders($pdo, $dataDir);
            foreach ($orders as $o) {
                if (!in_array(strtoupper((string)($o['id'] ?? '')), $updatedIds, true)) continue;
                pcQueueOrderUpdate($consents, $reminders, $o, 'order_status', $newStatus, (string)$newStep, $dataDir, $pdo);
                pcSendOrderStatusEmail($o, (string)$newStatus, $note, $newStep, $pdo, $dataDir, pcPayPublicOrigin(), (string)($payload['confirmed_by'] ?? $payload['confirmedBy'] ?? ''));
            }
        } elseif ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) {
            pcCommitTransaction($pdo);
        }
        if (is_resource($orderLock)) { flock($orderLock, LOCK_UN); fclose($orderLock); }
        echo json_encode(['success' => true, 'updated_count' => count($updatedIds), 'updated' => $updatedIds]);
        exit;
    }

    // PATCH /api/orders/<id>/cod - structured COD exception and reconciliation fields
    if (preg_match('#^/api/orders/([^/]+)/cod$#', $path, $matches) && $method === 'PATCH') {
        requireAdmin($baseDir);
        $orderId = urldecode($matches[1]);
        [$payload, $perr] = readLimitedJsonBody(512 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $incoming = is_array($payload['codMeta'] ?? null) ? $payload['codMeta'] : $payload;
        $fields = ['courier', 'awb', 'trackingLink', 'attempts', 'ndrReason', 'ndrNote', 'codStatus', 'reconciliationNote', 'reconciledAt'];
        $labels = [
            'courier' => 'Courier', 'awb' => 'AWB', 'trackingLink' => 'Courier tracking link', 'attempts' => 'Delivery attempts',
            'ndrReason' => 'NDR reason', 'ndrNote' => 'NDR note', 'codStatus' => 'COD status',
            'reconciliationNote' => 'Reconciliation note', 'reconciledAt' => 'Reconciled at'
        ];
        $savedOrder = null;
        $changes = [];
        foreach ($orders as &$o) {
            if (strtoupper((string)($o['id'] ?? '')) !== strtoupper($orderId) && strtoupper((string)($o['ref'] ?? '')) !== strtoupper($orderId)) continue;
            $current = pcNormalizeCodMeta($o['codMeta'] ?? []);
            $merged = $current;
            foreach ($fields as $field) {
                if (array_key_exists($field, $incoming)) $merged[$field] = $incoming[$field];
            }
            $updated = pcNormalizeCodMeta($merged);
            if ($updated['codStatus'] === 'reconciled' && $updated['reconciledAt'] === '') $updated['reconciledAt'] = date('c');
            foreach ($fields as $field) {
                if (array_key_exists($field, $incoming) && (string)$updated[$field] !== (string)$current[$field]) {
                    $changes[] = $labels[$field] . ': ' . ($updated[$field] !== '' ? $updated[$field] : '—');
                }
            }
            $o['codMeta'] = $updated;
            if ($changes) {
                $timeline = is_array($o['timeline'] ?? null) ? $o['timeline'] : [];
                $timeline[] = [
                    'status' => $o['status'] ?? 'processing',
                    'step' => (int)($o['step'] ?? 0),
                    'title' => 'COD details updated',
                    'time' => date('c'),
                    'note' => implode('; ', $changes)
                ];
                $o['timeline'] = $timeline;
            }
            $savedOrder = $o;
            break;
        }
        unset($o);
        if (!$savedOrder) { pcSendApiError('NOT_FOUND', 'Order not found', 404); exit; }
        jsonWrite($ordersFile, $orders);
        pcV2RebuildOrders($dataDir, $orders);
        pcLogAdminAction($pdo, $dataDir, 'order.cod_update', 'order', strtoupper((string)($savedOrder['id'] ?? $orderId)), ['fields' => array_values(array_intersect($fields, array_keys($incoming))), 'changes' => $changes]);

        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("UPDATE orders SET cod_meta_json = ?, timeline_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?");
                $stmt->execute([
                    json_encode($savedOrder['codMeta']),
                    json_encode($savedOrder['timeline'] ?? []),
                    strtoupper((string)($savedOrder['id'] ?? $orderId))
                ]);
            } catch (Exception $e) {}
        }

        echo json_encode(['success' => true, 'order' => $savedOrder]);
        exit;
    }

    // PUT /api/orders/<id> - full order edit
    if (preg_match('#^/api/orders/([^/]+)$#', $path, $matches) && $method === 'PUT') {
        requireAdmin($baseDir);
        $orderId = strtoupper(urldecode($matches[1]));
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $orders = pcLoadAllOrders($pdo, $dataDir);

        if (array_key_exists('status', $payload)) {
            $targetStatus = pcNormalizeOrderStatus($payload['status']);
            $statusSteps = ['processing' => 0, 'confirmed' => 1, 'in_transit' => 2, 'delivered' => 3, 'cancelled' => 1, 'returned' => 3];
            if (!isset($statusSteps[$targetStatus])) { pcSendApiError('INVALID_STATUS', 'The selected order status is not supported.', 400); exit; }
            $currentOrder = null;
            foreach ($orders as $candidate) {
                if (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId) {
                    $currentOrder = $candidate;
                    break;
                }
            }
            if (!$currentOrder) { pcSendApiError('NOT_FOUND', 'Order not found.', 404); exit; }
            if (!pcOrderStatusTransitionAllowed($currentOrder['status'] ?? '', $targetStatus)) {
                pcSendApiError('INVALID_STATUS_TRANSITION', 'The order cannot move to the selected status from its current state.', 409);
                exit;
            }
            if (isset($payload['step']) && (int)$payload['step'] !== $statusSteps[$targetStatus]) {
                pcSendApiError('INVALID_STATUS_STEP', 'The order step does not match the selected status.', 400);
                exit;
            }
            $payload['status'] = $targetStatus;
            $payload['step'] = $statusSteps[$targetStatus];
        }

        $savedOrder = null;
        $previousOrder = null;
        foreach ($orders as &$o) {
            if (strtoupper((string)($o['id'] ?? '')) !== $orderId && strtoupper((string)($o['ref'] ?? '')) !== $orderId) continue;
            $previousOrder = $o;
            if (array_key_exists('customer', $payload)) $o['customer'] = trim((string)$payload['customer']);
            if (array_key_exists('phone', $payload)) $o['phone'] = pcNormalizePhone($payload['phone']);
            if (array_key_exists('email', $payload)) $o['email'] = trim((string)$payload['email']);
            if (array_key_exists('address', $payload)) $o['address'] = trim((string)$payload['address']);
            if (array_key_exists('destination', $payload)) $o['destination'] = trim((string)$payload['destination']);
            if (array_key_exists('deliveryZone', $payload) || array_key_exists('delivery_zone', $payload)) {
                $zone = trim((string)($payload['deliveryZone'] ?? $payload['delivery_zone']));
                $o['deliveryZone'] = $zone;
                $o['delivery_zone'] = $zone;
            }
            if (array_key_exists('total', $payload)) $o['total'] = (float)$payload['total'];
            if (array_key_exists('deliveryFee', $payload) || array_key_exists('delivery_fee', $payload)) {
                $fee = (float)($payload['deliveryFee'] ?? $payload['delivery_fee']);
                $o['deliveryFee'] = $fee;
                $o['delivery_fee'] = $fee;
            }
            if (array_key_exists('status', $payload)) $o['status'] = strtolower(trim((string)$payload['status']));
            if (array_key_exists('step', $payload)) $o['step'] = (int)$payload['step'];
            if (array_key_exists('deliveryNote', $payload) || array_key_exists('delivery_note', $payload) || array_key_exists('note', $payload)) {
                $noteValue = trim((string)($payload['deliveryNote'] ?? $payload['delivery_note'] ?? $payload['note']));
                $o['deliveryNote'] = $noteValue;
                $o['delivery_note'] = $noteValue;
            }
            if (array_key_exists('discountCode', $payload) || array_key_exists('discount_code', $payload) || array_key_exists('couponCode', $payload) || array_key_exists('coupon_code', $payload) || array_key_exists('coupon', $payload)) {
                $code = pcCouponCodeFromSource($payload);
                $o['discountCode'] = $code;
                $o['discount_code'] = $code;
            }
            if (array_key_exists('source', $payload) || array_key_exists('orderSource', $payload) || array_key_exists('order_source', $payload) || array_key_exists('attribution_source', $payload) || array_key_exists('attributionSource', $payload)) {
                $o['source'] = pcNormalizeOrderSource($payload, 'Website');
            }
            $locationKeys = ['address', 'destination', 'district', 'division', 'thana', 'upazila', 'area', 'union', 'village', 'location', 'location_json'];
            if (array_intersect_key(array_flip($locationKeys), $payload)) {
                $locationInput = is_array($previousOrder) ? $previousOrder : [];
                foreach ($locationKeys as $locationKey) {
                    if (array_key_exists($locationKey, $payload)) $locationInput[$locationKey] = $payload[$locationKey];
                }
                $o['location'] = pcNormalizeOrderLocation($locationInput);
                $o['location_json'] = json_encode($o['location']);
            }
            foreach (['placed_at', 'expected_delivery', 'confirmed_at', 'dispatched_at', 'delivered_at', 'cancelled_at'] as $timestampKey) {
                if (array_key_exists($timestampKey, $payload) && $payload[$timestampKey]) {
                    $o[$timestampKey] = trim((string)$payload[$timestampKey]);
                }
            }
            if (array_key_exists('items', $payload) && is_array($payload['items'])) {
                $o['items'] = $payload['items'];
            }
            $editNote = substr(trim((string)($payload['editNote'] ?? $payload['note'] ?? 'Order details updated')), 0, 240);
            $timeline = is_array($o['timeline'] ?? null) ? $o['timeline'] : [];
            $timeline[] = [
                'status' => $o['status'] ?? 'processing',
                'step' => (int)($o['step'] ?? 0),
                'title' => 'Order details updated',
                'time' => gmdate('c'),
                'note' => $editNote
            ];
            $o['timeline'] = $timeline;
            $o['updated_at'] = gmdate('c');
            $savedOrder = $o;
            break;
        }
        unset($o);
        if (!$savedOrder) { pcSendApiError('NOT_FOUND', 'Order not found', 404); exit; }
        $previousStatus = strtolower((string)($previousOrder['status'] ?? ''));
        $nextStatus = strtolower((string)($savedOrder['status'] ?? ''));
        if (in_array($nextStatus, ['cancelled', 'returned'], true)
            && !in_array($previousStatus, ['cancelled', 'returned'], true)) {
            $inventoryError = pcOrderInventoryChange(
                $pdo, $dataDir, (string)($savedOrder['id'] ?? $orderId), [], true
            );
            if ($inventoryError !== '') {
                pcSendApiError('INVENTORY_RESTORE_FAILED', $inventoryError, 409);
                exit;
            }
        }
        jsonWrite($ordersFile, $orders);
        pcV2RebuildOrders($dataDir, $orders);

        $dbUpdates = [];
        $dbParams = [];
        $addUpdate = function ($column, $value) use (&$dbUpdates, &$dbParams) {
            $dbUpdates[] = $column . ' = ?';
            $dbParams[] = $value;
        };
        if (array_key_exists('customer', $payload)) $addUpdate('customer', $savedOrder['customer']);
        if (array_key_exists('phone', $payload)) $addUpdate('phone', $savedOrder['phone']);
        if (array_key_exists('email', $payload)) $addUpdate('email', $savedOrder['email']);
        if (array_key_exists('address', $payload)) $addUpdate('address', $savedOrder['address']);
        if (array_key_exists('destination', $payload)) $addUpdate('destination', $savedOrder['destination']);
        if (array_key_exists('deliveryZone', $payload) || array_key_exists('delivery_zone', $payload)) $addUpdate('delivery_zone', $savedOrder['delivery_zone'] ?? '');
        if (array_key_exists('total', $payload)) $addUpdate('total', (float)$savedOrder['total']);
        if (array_key_exists('deliveryFee', $payload) || array_key_exists('delivery_fee', $payload)) $addUpdate('delivery_fee', (float)($savedOrder['delivery_fee'] ?? 0));
        if (array_key_exists('status', $payload)) $addUpdate('status', $savedOrder['status']);
        if (array_key_exists('step', $payload)) $addUpdate('step', (int)$savedOrder['step']);
        if (array_key_exists('deliveryNote', $payload) || array_key_exists('delivery_note', $payload) || array_key_exists('note', $payload)) $addUpdate('delivery_note', $savedOrder['delivery_note'] ?? '');
        if (array_key_exists('discountCode', $payload) || array_key_exists('discount_code', $payload) || array_key_exists('couponCode', $payload) || array_key_exists('coupon_code', $payload) || array_key_exists('coupon', $payload)) $addUpdate('discount_code', $savedOrder['discount_code'] ?? '');
        if (array_key_exists('source', $payload) || array_key_exists('orderSource', $payload) || array_key_exists('order_source', $payload) || array_key_exists('attribution_source', $payload) || array_key_exists('attributionSource', $payload)) $addUpdate('source', $savedOrder['source'] ?? 'Website');
        if (array_intersect_key(array_flip($locationKeys), $payload)) $addUpdate('location_json', $savedOrder['location_json'] ?? '{}');
        foreach (['placed_at', 'expected_delivery', 'confirmed_at', 'dispatched_at', 'delivered_at', 'cancelled_at'] as $timestampKey) {
            if (array_key_exists($timestampKey, $payload) && $payload[$timestampKey]) $addUpdate($timestampKey, $savedOrder[$timestampKey]);
        }
        if (array_key_exists('items', $payload) && is_array($payload['items'])) $addUpdate('items_json', json_encode($savedOrder['items']));
        $addUpdate('timeline_json', json_encode($savedOrder['timeline'] ?? []));

        if ($dbMode === 'pdo') {
            try {
                $dbUpdates[] = 'updated_at = CURRENT_TIMESTAMP';
                $dbParams[] = strtoupper((string)($savedOrder['id'] ?? $orderId));
                $stmt = $pdo->prepare("UPDATE orders SET " . implode(', ', $dbUpdates) . " WHERE UPPER(id) = ?");
                $stmt->execute($dbParams);
            } catch (Exception $e) {}
        }
        $nextStatus = strtolower((string)($savedOrder['status'] ?? 'processing'));
        if ($previousOrder && $nextStatus !== strtolower((string)($previousOrder['status'] ?? ''))) {
            $consents = pcLoadConsents($pdo, $dataDir);
            $reminders = pcLoadReminders($pdo, $dataDir);
            pcQueueOrderUpdate($consents, $reminders, $previousOrder, 'order_status', $nextStatus, (string)($savedOrder['step'] ?? 0), $dataDir, $pdo);
            pcSendOrderStatusEmail($savedOrder, $nextStatus, (string)($payload['note'] ?? $payload['deliveryNote'] ?? ''), $savedOrder['step'] ?? 0, $pdo, $dataDir, pcPayPublicOrigin(), (string)($payload['confirmed_by'] ?? $payload['confirmedBy'] ?? ''));
        }
        pcLogAdminAction($pdo, $dataDir, 'order.put', 'order', strtoupper((string)($savedOrder['id'] ?? $orderId)), [
            'fields' => array_map('strval', array_keys($payload)),
            'status' => $nextStatus
        ]);
        echo json_encode(['success' => true, 'order' => $savedOrder]);
        exit;
    }

    // PATCH /api/orders/<id> - lightweight edit (status/note/step)
    if (preg_match('#^/api/orders/([^/]+)$#', $path, $matches) && $method === 'PATCH') {
        requireAdmin($baseDir);
        $orderId = strtoupper(urldecode($matches[1]));
        [$payload, $perr] = readLimitedJsonBody(512 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $orderLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if (!$orderLock || !flock($orderLock, LOCK_EX)) {
            if (is_resource($orderLock)) fclose($orderLock);
            pcSendApiError('ORDER_LOCK_FAILED', 'Orders are temporarily unavailable. Please try again.', 503, true);
            exit;
        }
        $releasePatchLock = static function () use (&$orderLock): void {
            if (is_resource($orderLock)) { @flock($orderLock, LOCK_UN); @fclose($orderLock); $orderLock = null; }
        };
        if ($dbMode === 'pdo') pcBeginImmediate($pdo);
        $orders = pcLoadAllOrders($pdo, $dataDir);
        if (array_key_exists('status', $payload)) {
            $targetStatus = pcNormalizeOrderStatus($payload['status']);
            $statusSteps = ['processing' => 0, 'confirmed' => 1, 'in_transit' => 2, 'delivered' => 3, 'cancelled' => 1, 'returned' => 3];
            if (!isset($statusSteps[$targetStatus])) {
                if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $releasePatchLock();
                pcSendApiError('INVALID_STATUS', 'The selected order status is not supported.', 400);
                exit;
            }
            $currentOrder = null;
            foreach ($orders as $candidate) {
                if (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId) {
                    $currentOrder = $candidate;
                    break;
                }
            }
            if (!$currentOrder) {
                if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $releasePatchLock();
                pcSendApiError('NOT_FOUND', 'Order not found.', 404);
                exit;
            }
            if (!pcOrderStatusTransitionAllowed($currentOrder['status'] ?? '', $targetStatus)) {
                if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $releasePatchLock();
                pcSendApiError('INVALID_STATUS_TRANSITION', 'The order cannot move to the selected status from its current state.', 409);
                exit;
            }
            if (isset($payload['step']) && (int)$payload['step'] !== $statusSteps[$targetStatus]) {
                if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $releasePatchLock();
                pcSendApiError('INVALID_STATUS_STEP', 'The order step does not match the selected status.', 400);
                exit;
            }
            if (in_array($targetStatus, ['cancelled', 'returned'], true)) {
                $invErr = pcOrderInventoryChange($pdo, $dataDir, (string)($currentOrder['id'] ?? $orderId), [], true);
                if ($invErr !== '') {
                    if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                    $releasePatchLock();
                    pcSendApiError('INVENTORY_RESTORE_FAILED', $invErr, 409);
                    exit;
                }
            }
            $payload['status'] = $targetStatus;
            $payload['step'] = $statusSteps[$targetStatus];
        }
        $savedOrder = null;
        $previousStatus = null;
        foreach ($orders as &$o) {
            if (strtoupper((string)($o['id'] ?? '')) !== $orderId && strtoupper((string)($o['ref'] ?? '')) !== $orderId) continue;
            $previousStatus = strtolower((string)($o['status'] ?? ''));
            if (array_key_exists('status', $payload)) $o['status'] = (string)$payload['status'];
            if (array_key_exists('step', $payload)) $o['step'] = (int)$payload['step'];
            if (array_key_exists('note', $payload)) $o['delivery_note'] = (string)$payload['note'];
            $o['updated_at'] = gmdate('c');
            $timeline = is_array($o['timeline'] ?? null) ? $o['timeline'] : [];
            $timeline[] = ['status' => $o['status'] ?? 'processing', 'step' => (int)($o['step'] ?? 0), 'title' => 'Order details updated', 'time' => gmdate('c'), 'note' => (string)($payload['note'] ?? 'Admin order edit')];
            $o['timeline'] = $timeline;
            $savedOrder = $o;
            break;
        }
        unset($o);
        if (!$savedOrder) {
            if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
            $releasePatchLock();
            pcSendApiError('NOT_FOUND', 'Order not found', 404);
            exit;
        }
        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("UPDATE orders SET status = ?, step = ?, delivery_note = ?, timeline_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?");
                $stmt->execute([$savedOrder['status'] ?? 'processing', (int)($savedOrder['step'] ?? 0), $savedOrder['delivery_note'] ?? '', json_encode($savedOrder['timeline'] ?? []), strtoupper((string)($savedOrder['id'] ?? $orderId))]);
                if (pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                $releasePatchLock();
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not update order.', 500, true);
                exit;
            }
        }
        jsonWrite($ordersFile, $orders);
        pcV2RebuildOrders($dataDir, $orders);
        $releasePatchLock();
        pcLogAdminAction($pdo, $dataDir, 'order.patch', 'order', strtoupper((string)($savedOrder['id'] ?? $orderId)), ['fields' => array_keys($payload)]);
        if (array_key_exists('status', $payload) && strtolower((string)($savedOrder['status'] ?? '')) !== $previousStatus) {
            pcSendOrderStatusEmail($savedOrder, (string)$savedOrder['status'], (string)($payload['note'] ?? ''), $savedOrder['step'] ?? 0, $pdo, $dataDir, pcPayPublicOrigin(), (string)($payload['confirmed_by'] ?? $payload['confirmedBy'] ?? ''));
        }
        echo json_encode(['success' => true, 'order' => $savedOrder]);
        exit;
    }

    // DELETE /api/orders/<id>
    if (preg_match('#^/api/orders/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
        requireAdmin($baseDir);
        $orderId = urldecode($matches[1]);
        $orderLock = @fopen($dataDir . '/.order-create.lock', 'c+');
        if (!$orderLock || !flock($orderLock, LOCK_EX)) {
            if (is_resource($orderLock)) fclose($orderLock);
            pcSendApiError('ORDER_LOCK_FAILED', 'Orders are temporarily unavailable. Please try again.', 503, true);
            exit;
        }
        if ($dbMode === 'pdo') pcBeginImmediate($pdo);
        $orders = pcLoadAllOrders($pdo, $dataDir);
        $targetDeleteId = '';
        foreach ($orders as $candidate) {
            if (strtoupper((string)($candidate['id'] ?? '')) === strtoupper($orderId) || strtoupper((string)($candidate['ref'] ?? '')) === strtoupper($orderId)) {
                $targetDeleteId = (string)($candidate['id'] ?? $orderId);
                break;
            }
        }
        if ($targetDeleteId === '') {
            if ($dbMode === 'pdo' && pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
            flock($orderLock, LOCK_UN);
            fclose($orderLock);
            pcSendApiError('NOT_FOUND', 'Order not found.', 404);
            exit;
        }
        pcOrderInventoryChange($pdo, $dataDir, $targetDeleteId, [], true);
        $orders = array_values(array_filter($orders, function($o) use ($targetDeleteId) {
            return strtoupper((string)($o['id'] ?? '')) !== strtoupper($targetDeleteId);
        }));
        if ($dbMode === 'pdo') {
            try {
                $stmt = $pdo->prepare("DELETE FROM orders WHERE UPPER(id) = ?");
                $stmt->execute([strtoupper($targetDeleteId)]);
                if (pcTransactionIsActive($pdo)) pcCommitTransaction($pdo);
            } catch (Exception $e) {
                if (pcTransactionIsActive($pdo)) pcRollbackTransaction($pdo);
                flock($orderLock, LOCK_UN);
                fclose($orderLock);
                pcSendApiError('DATABASE_WRITE_FAILED', 'Could not delete order.', 500, true);
                exit;
            }
        }
        jsonWrite($ordersFile, $orders);
        pcV2RebuildOrders($dataDir, $orders);
        flock($orderLock, LOCK_UN);
        fclose($orderLock);
        pcLogAdminAction($pdo, $dataDir, 'order.delete', 'order', strtoupper($targetDeleteId), ['deleted' => true]);

        echo json_encode(['success' => true, 'deleted' => $targetDeleteId]);
        exit;
    }
}

// 7. Stats (/api/stats)
if ($path === '/api/stats') {
    requireAdmin($baseDir);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $watches = pcLoadCatalogWatches($pdo, $dataDir);

    $total = count($orders);
    $processing = 0; $confirmed = 0; $in_transit = 0; $delivered = 0; $cancelled = 0; $revenue = 0; $confirmedRevenue = 0;

    foreach ($orders as $o) {
        $st = strtolower(trim((string)($o['status'] ?? '')));
        if ($st === 'processing') $processing++;
        elseif ($st === 'confirmed') $confirmed++;
        elseif (in_array($st, ['in_transit', 'transit', 'handed_over'], true)) $in_transit++;
        elseif ($st === 'delivered') { $delivered++; $revenue += (float)($o['total'] ?? 0); }
        elseif (in_array($st, ['cancelled', 'canceled', 'returned', 'refused'], true)) $cancelled++;
        else $processing++;
        if (in_array($st, ['confirmed', 'in_transit', 'transit', 'handed_over', 'delivered'], true)) $confirmedRevenue += (float)($o['total'] ?? 0);
    }

    $inStock = count(array_filter($watches, function($w) { return !empty($w['inStock']); }));
    $totalWatches = count($watches);

    echo json_encode([
        'success' => true,
        'stats' => [
            'total_orders' => $total,
            'processing' => $processing,
            'confirmed' => $confirmed,
            'in_transit' => $in_transit,
            'delivered' => $delivered,
            'cancelled' => $cancelled,
            'total_revenue' => $revenue,
            'delivered_revenue' => $revenue,
            'confirmed_revenue' => $confirmedRevenue,
            'in_stock_watches' => $inStock,
            'out_of_stock_watches' => $totalWatches - $inStock,
            'total_watches' => $totalWatches
        ]
    ]);
    exit;
}

// 8. Product Sales Analytics (/api/analytics/sales)
if ($path === '/api/analytics/sales') {
    requireAdmin($baseDir);
    $salesAnalytics = pcBuildProductSalesAnalytics($pdo, $dataDir);
    $ranked = $salesAnalytics['ranked_watches'];
    $totalUnits = $salesAnalytics['total_units'];
    $totalRevenue = $salesAnalytics['total_revenue'];
    $catTally = $salesAnalytics['cat_tally'];
    $regionTally = $salesAnalytics['region_tally'];

    $champ = $ranked[0] ?? null;
    $least = count($ranked) > 1 ? end($ranked) : null;
    $topRev = $ranked[0] ?? null;
    foreach ($ranked as $rw) {
        if ($rw['revenue'] > ($topRev['revenue'] ?? 0)) $topRev = $rw;
    }

    $categoriesList = [];
    foreach ($catTally as $catName => $u) {
        $categoriesList[] = [
            'name' => ucfirst($catName),
            'units' => $u,
            'pct' => $totalUnits > 0 ? round(($u / $totalUnits) * 100) : 0
        ];
    }
    usort($categoriesList, function($a, $b) { return $b['units'] - $a['units']; });

    $totalReg = $regionTally['Inside Dhaka'] + $regionTally['Outside Dhaka'];
    $regionsList = [
        ['region' => 'Inside Dhaka', 'units' => $regionTally['Inside Dhaka'], 'pct' => $totalReg > 0 ? round(($regionTally['Inside Dhaka'] / $totalReg) * 100) : 0],
        ['region' => 'Outside Dhaka', 'units' => $regionTally['Outside Dhaka'], 'pct' => $totalReg > 0 ? round(($regionTally['Outside Dhaka'] / $totalReg) * 100) : 0]
    ];

    echo json_encode([
        'success' => true,
        'analytics' => [
            'total_units_sold' => $totalUnits,
            'total_gross_revenue' => $totalRevenue,
            'total_revenue' => $totalRevenue,
            'delivered_units' => $totalUnits,
            'delivered_revenue' => $totalRevenue,
            'champion_watch' => $champ,
            'least_watch' => $least,
            'top_revenue_watch' => $topRev,
            'price_sweet_spot' => $totalUnits > 0 ? 'Around ৳' . number_format($totalRevenue / $totalUnits) : 'Not enough sales data',
            'ranked_watches' => $ranked,
            'categories' => $categoriesList,
            'regions' => $regionsList,
            'search_trends' => pcSearchTrends($dataDir . '/analytics_events.json')
        ]
    ]);
    exit;
}

// 9. Store Traffic Analytics (/api/analytics/store)
if ($path === '/api/analytics/store') {
    requireAdmin($baseDir);
    try {
        $analytics = pcBuildStoreAnalytics($dataDir, pcLoadAllOrders($pdo, $dataDir), $_GET);
        $insights = pcBuildSearchInsights($dataDir, $pdo);
        $analytics['search_insights'] = $insights;
        $analytics['attribution'] = $insights['attribution'];
        echo json_encode(['success' => true, 'analytics' => $analytics]);
    } catch (Exception $e) {
        pcSendApiError('ANALYTICS_FAILED', 'Analytics could not be generated.', 400);
    }
    exit;
}

// Authenticated CSV exports
if ($path === '/api/export/orders.csv') {
    requireAdmin($baseDir);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    usort($orders, function ($a, $b) { return strcmp((string)($b['placed_at'] ?? ''), (string)($a['placed_at'] ?? '')); });
    $rows = [['Order Reference', 'Customer Name', 'Phone', 'Address', 'Destination', 'Status', 'Step', 'Total BDT',
        'Delivery Fee', 'Payment Method', 'Order Source', 'Placed Date/Time', 'Confirmed Date/Time', 'Dispatched Date/Time',
        'Delivered Date/Time', 'Courier Note', 'Courier', 'AWB', 'Attempts', 'NDR Reason', 'COD Status', 'Reconciled At']];
    $ndrLabels = pcCodNdrLabels();
    foreach ($orders as $o) {
        $cod = pcNormalizeCodMeta($o['codMeta'] ?? []);
        $ndrReason = $cod['ndrReason'] !== '' ? ($ndrLabels[$cod['ndrReason']] ?? 'Other') : '';
        $rows[] = [
            $o['id'] ?? '', $o['customer'] ?? '', $o['phone'] ?? '', $o['address'] ?? '',
            $o['destination'] ?? '', $o['status'] ?? '', $o['step'] ?? 0, $o['total'] ?? 0, $o['delivery_fee'] ?? 0,
            $o['payment_method'] ?? '', pcNormalizeOrderSource($o), $o['placed_at'] ?? '', $o['confirmed_at'] ?? '',
            $o['dispatched_at'] ?? '', $o['delivered_at'] ?? '', $o['delivery_note'] ?? '',
            $cod['courier'], $cod['awb'], $cod['attempts'], $ndrReason, $cod['codStatus'], $cod['reconciledAt']
        ];
    }
    pcSendCsv('poricroma_orders.csv', $rows);
}

if ($path === '/api/export/sales.csv') {
    requireAdmin($baseDir);
    $sales = [];
    foreach (pcLoadAllOrders($pdo, $dataDir) as $o) {
        $status = strtolower((string)($o['status'] ?? ''));
        $isDelivered = $status === 'delivered';
        $isCancelled = in_array($status, ['cancelled', 'canceled', 'returned', 'refused'], true);
        if (!$isDelivered && !$isCancelled) continue;
        $items = $o['items'] ?? [];
        if (!is_array($items)) $items = json_decode((string)($o['items_json'] ?? '[]'), true) ?: [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $key = (string)($item['id'] ?? ($item['ref'] ?? ($item['name'] ?? '')));
            if ($key === '') continue;
            if (!isset($sales[$key])) $sales[$key] = [
                'id' => $key, 'name' => $item['name'] ?? '', 'ref' => $item['ref'] ?? '', 'brand' => $item['brand'] ?? '',
                'price' => $item['price'] ?? 0, 'units' => 0, 'cancelled' => 0, 'revenue' => 0, 'orders' => 0
            ];
            $qty = max(1, (int)($item['quantity'] ?? 1));
            if ($isCancelled) {
                $sales[$key]['cancelled'] += $qty;
                continue;
            }
            $sales[$key]['units'] += $qty;
            $sales[$key]['revenue'] += (float)($item['price'] ?? 0) * $qty;
            $sales[$key]['orders']++;
        }
    }
    usort($sales, function ($a, $b) { return ($b['units'] <=> $a['units']) ?: ($b['revenue'] <=> $a['revenue']); });
    $inventoryByWatch = [];
    foreach (pcLoadCatalogWatches($pdo, $dataDir) as $catalogWatch) {
        $inventoryByWatch[(string)($catalogWatch['id'] ?? '')] = $catalogWatch;
    }
    $rows = [['Sales Rank', 'Watch Model', 'Reference ID', 'Brand', 'Price BDT', 'Delivered Units',
        'Cancelled Units', 'Delivered Revenue BDT', 'Orders Count', 'Stock Status', 'Stock Qty',
        'Low Stock Threshold', 'Cost BDT', 'Margin BDT', 'Margin %', 'Stock State']];
    foreach ($sales as $rank => $row) {
        $inventory = $inventoryByWatch[(string)($row['id'] ?? '')] ?? [];
        $rows[] = ['#' . ($rank + 1), $row['name'], $row['ref'], strtoupper((string)$row['brand']),
            $row['price'], $row['units'], $row['cancelled'], round($row['revenue']), $row['orders'],
            !empty($inventory['inStock']) ? 'In Stock' : 'Out of Stock',
            $inventory['stockQuantity'] ?? '', $inventory['lowStockThreshold'] ?? '',
            $inventory['costPrice'] ?? '', $inventory['marginAmount'] ?? '',
            $inventory['marginPercent'] ?? '', $inventory['stockState'] ?? ''];
    }
    pcSendCsv('poricroma_product_sales_analytics.csv', $rows);
}

if ($path === '/api/export/analytics.csv') {
    requireAdmin($baseDir);
    try {
        $report = pcBuildStoreAnalytics($dataDir, pcLoadAllOrders($pdo, $dataDir), $_GET);
    } catch (Exception $e) {
        pcSendApiError('ANALYTICS_FAILED', 'Analytics could not be generated.', 400);
        exit;
    }
    $rows = [['Section', 'Label', 'Current', 'Previous']];
    $previousRange = $report['previous_range'] ?? [];
    $rows[] = ['Period', 'Start', $report['current_range']['start'], $previousRange['start'] ?? ''];
    $rows[] = ['Period', 'End', $report['current_range']['end'], $previousRange['end'] ?? ''];
    foreach ([['Delivered revenue', 'delivered_revenue'], ['Confirmed revenue', 'confirmed_revenue'],
        ['Average delivered order', 'aov'], ['Delivery rate', 'delivery_rate'],
        ['Cancellation rate', 'cancel_rate'], ['Online payment share', 'online_payment_share']] as $pair) {
        $rows[] = ['KPI', $pair[0], $report['kpis'][$pair[1]] ?? 0, $report['previous_kpis'][$pair[1]] ?? 0];
    }
    foreach ([['Page views', 'page_views'], ['Product views', 'product_views'], ['Quick views', 'quick_views'],
        ['Add-to-cart actions', 'cart_add_events'], ['Checkout starts', 'checkout_starts'],
        ['Orders placed', 'orders_placed'], ['Payments verified', 'payment_verified'],
        ['Delivered orders', 'successful_orders'], ['Cancelled orders', 'cancelled_orders']] as $pair) {
        $rows[] = ['Metric', $pair[0], $report['current'][$pair[1]] ?? 0, $report['previous'][$pair[1]] ?? 0];
    }
    foreach ($report['funnel'] ?? [] as $stage) {
        $rows[] = ['Funnel', $stage['label'], $stage['count'], ''];
    }
    $previousTrend = [];
    foreach ($report['previous_trend'] ?? [] as $trendRow) $previousTrend[$trendRow['label']] = $trendRow;
    foreach ($report['trend'] ?? [] as $trendRow) {
        $currentValue = (int)($trendRow['page_views'] ?? 0) + (int)($trendRow['cart_adds'] ?? 0) +
            (int)($trendRow['sales'] ?? 0) + (int)($trendRow['cancelled'] ?? 0);
        $prior = $previousTrend[$trendRow['label']] ?? [];
        $previousValue = (int)($prior['page_views'] ?? 0) + (int)($prior['cart_adds'] ?? 0) +
            (int)($prior['sales'] ?? 0) + (int)($prior['cancelled'] ?? 0);
        $rows[] = ['Period trend', $trendRow['label'], $currentValue, $previousValue];
    }
    $searchTrends = $report['search_trends'] ?? [];
    if ($searchTrends) {
        foreach ($searchTrends as $trendRow) $rows[] = ['Search trend', $trendRow['term'], $trendRow['count'], ''];
    } else {
        $rows[] = ['Search trend', 'No recorded searches', 0, ''];
    }
    pcSendCsv('poricroma_period_report.csv', $rows);
}

// 10. Analytics Events (/api/analytics/event, /api/analytics/events)
if ($path === '/api/analytics/event' || $path === '/api/analytics/events') {
    if ($method !== 'POST') { pcSendApiError('METHOD_NOT_ALLOWED', 'Method not allowed', 405); exit; }
    if (!pcRateLimit($dataDir, 'analytics', 300, 60)) exit;
    [$payload, $perr] = readLimitedJsonBody(8192);
    if ($perr) { pcSendApiError('BODY_TOO_LARGE', 'Request body is too large.', 413); exit; }
    $acceptedEvents = [];
    $recorded = pcRecordAnalyticsEvents($dataDir . '/analytics_events.json', $payload, $acceptedEvents);
    $metaEvents = [
        'product_view' => 'ViewContent', 'quick_view' => 'ViewContent',
        'add_to_cart' => 'AddToCart', 'checkout_start' => 'InitiateCheckout',
        'order_placed' => 'Purchase'
    ];
    foreach ($acceptedEvents as $event) {
        $type = strtolower((string)($event['eventType'] ?? $event['event_type'] ?? $event['type'] ?? ''));
        if (!isset($metaEvents[$type])) continue;
        if ($type === 'order_placed' && !pcMetaPurchaseVerified($pdo, $dataDir, $event)) continue;
        $attribution = pcNormalizeAdAttribution($event['attribution'] ?? []);
        pcMetaCapiSend(
            $metaEvents[$type],
            $event['clientEventId'] ?? '',
            $event['page'] ?? '/',
            $event['value'] ?? 0,
            $event['itemId'] ?? ($event['id'] ?? ''),
            $attribution,
            $event['email'] ?? '',
            $event['phone'] ?? ''
        );
    }
    http_response_code(201);
    echo json_encode(['success' => true, 'recorded' => $recorded]);
    exit;
}

// Customer profiles, consent, stock alerts, and phone-free reminder outbox.
if ($path === '/api/export/customers.csv' && $method === 'GET') {
    requireAdmin($baseDir);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $derived = pcDeriveCustomers($orders, $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $rows = [];
    usort($derived, function ($a, $b) { return strcmp($b['last_order_at'] ?? '', $a['last_order_at'] ?? ''); });
    foreach ($derived as $customer) {
        $flags = pcConsentFlags($consents, $customer['customerKey']);
        $rows[] = [
            $customer['customerKey'], $customer['name'] ?? '', $customer['phone'] ?? '', $customer['email'] ?? '',
            $customer['order_count'] ?? 0, $customer['delivered_orders'] ?? 0, $customer['confirmed_orders'] ?? 0,
            !empty($customer['is_repeat']) ? 'Yes' : 'No', $customer['delivered_revenue'] ?? 0,
            $customer['confirmed_revenue'] ?? 0, $flags['order_updates'] ? 'Yes' : 'No',
            $flags['stock_alerts'] ? 'Yes' : 'No', $customer['last_order_at'] ?? ''
        ];
    }
    pcSendCsv('poricroma_customers.csv', array_merge([[
        'Customer Key', 'Name', 'Phone', 'Email', 'Orders', 'Delivered Orders', 'Confirmed Orders',
        'Repeat Customer', 'Delivered Revenue BDT', 'Confirmed Revenue BDT',
        'Order Updates Consent', 'Stock Alerts Consent', 'Last Order'
    ]], $rows));
}

if ($path === '/api/customers/metrics' && $method === 'GET') {
    requireAdmin($baseDir);
    $derived = pcDeriveCustomers(pcLoadAllOrders($pdo, $dataDir), $dataDir);
    echo json_encode(['success' => true, 'metrics' => pcCustomerMetrics($derived)]);
    exit;
}

if ($path === '/api/customers' && $method === 'GET') {
    requireAdmin($baseDir);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $derived = pcDeriveCustomers($orders, $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $customers = [];
    foreach ($derived as $key => $customer) {
        $view = pcAdminCustomerView($key, $derived, $consents, true);
        unset($view['orders']);
        $customers[] = $view;
    }
    usort($customers, function ($a, $b) { return strcmp($b['last_order_at'] ?? '', $a['last_order_at'] ?? ''); });
    echo json_encode(['success' => true, 'customers' => $customers, 'metrics' => pcCustomerMetrics($derived)]);
    exit;
}

if (preg_match('#^/api/customers/([^/]+)(?:/orders)?$#', $path, $customerMatch) && $method === 'GET') {
    requireAdmin($baseDir);
    $key = urldecode($customerMatch[1]);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $derived = pcDeriveCustomers($orders, $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    if (!isset($derived[$key])) {
        pcSendApiError('NOT_FOUND', 'Customer not found', 404);
        exit;
    }
    $view = pcAdminCustomerView($key, $derived, $consents, true);
    if (substr($path, -7) === '/orders') {
        echo json_encode(['success' => true, 'customerKey' => $key, 'orders' => $view['orders'] ?? []]);
    } else {
        $fullOrders = array_values(array_filter($orders, function ($order) use ($key, $dataDir) {
            return pcCustomerKey($order['phone'] ?? ($order['customer_phone'] ?? ''), $dataDir) === $key;
        }));
        $view['orders'] = $fullOrders;
        echo json_encode(['success' => true, 'customer' => $view]);
    }
    exit;
}

if ($path === '/api/warranty' && $method === 'GET') {
    requireAdmin($baseDir);
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $watches = pcLoadCatalogWatches($pdo, $dataDir);
    $records = pcBuildWarrantyRecords($orders, $watches);
    echo json_encode([
        'success' => true,
        'records' => $records,
        'summary' => pcWarrantySummary($records)
    ]);
    exit;
}

if ($path === '/api/warranty/claim' && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $payloadError] = readLimitedJsonBody(64 * 1024);
    if ($payloadError || !is_array($payload)) {
        pcSendBodyError($payloadError);
        exit;
    }
    $orderId = strtoupper(trim((string)($payload['orderId'] ?? ($payload['orderRef'] ?? ''))));
    $itemIndex = $payload['itemIndex'] ?? null;
    if ($orderId === '' || !is_numeric($itemIndex) || (int)$itemIndex < 0) {
        pcSendApiError('INVALID_REQUEST', 'Order and item are required', 400);
        exit;
    }
    $itemIndex = (int)$itemIndex;
    $rawClaimed = $payload['claimed'] ?? true;
    if (is_string($rawClaimed)) $claimed = in_array(strtolower(trim($rawClaimed)), ['1', 'true', 'yes', 'claimed'], true);
    else $claimed = !empty($rawClaimed);
    $claimType = strtolower(trim((string)($payload['type'] ?? 'full')));
    if (!in_array($claimType, ['full', 'machine', 'color'], true)) $claimType = 'full';
    $note = function_exists('mb_substr') ? mb_substr(trim((string)($payload['note'] ?? '')), 0, 240) : substr(trim((string)($payload['note'] ?? '')), 0, 240);
    $now = gmdate('c');
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $savedOrder = null;
    foreach ($orders as &$order) {
        if (!is_array($order)) continue;
        if (strtoupper((string)($order['id'] ?? '')) !== $orderId && strtoupper((string)($order['ref'] ?? '')) !== $orderId) continue;
        $claims = pcNormalizeWarrantyClaims($order['warrantyClaims'] ?? []);
        $key = (string)$itemIndex;
        $previous = $claims[$key] ?? [];
        if ($claimed) {
            $claims[$key] = [
                'claimed' => true,
                'claimedAt' => $previous['claimedAt'] ?? $now,
                'type' => $claimType,
                'note' => $note ?: ($previous['note'] ?? '')
            ];
        } else {
            unset($claims[$key]);
        }
        $order['warrantyClaims'] = $claims;
        $order['warranty_meta_json'] = json_encode($claims);
        $order['updated_at'] = $now;
        $savedOrder = $order;
        break;
    }
    unset($order);
    if (!$savedOrder) {
        pcSendApiError('NOT_FOUND', 'Order not found', 404);
        exit;
    }
    jsonWrite($dataDir . '/orders.json', $orders);
    if ($dbMode === 'pdo') {
        try {
            $stmt = $pdo->prepare('UPDATE orders SET warranty_meta_json = ?, updated_at = CURRENT_TIMESTAMP WHERE UPPER(id) = ?');
            $stmt->execute([json_encode($savedOrder['warrantyClaims']), strtoupper((string)($savedOrder['id'] ?? $orderId))]);
        } catch (Exception $e) {}
    }
    pcLogAdminAction($pdo, $dataDir, 'warranty.claim', 'order', strtoupper((string)($savedOrder['id'] ?? $orderId)), [
        'itemIndex' => $itemIndex, 'claimed' => $claimed, 'type' => $claimType
    ]);
    echo json_encode(['success' => true, 'claims' => $savedOrder['warrantyClaims']]);
    exit;
}

if ($path === '/api/consents' && $method === 'GET') {
    requireAdmin($baseDir);
    $derived = pcDeriveCustomers(pcLoadAllOrders($pdo, $dataDir), $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    foreach ($consents as &$record) {
        $record['customer'] = pcAdminCustomerView($record['customer_key'] ?? '', $derived, $consents);
    }
    unset($record);
    echo json_encode(['success' => true, 'consents' => $consents]);
    exit;
}

if ($path === '/api/stock-alerts/config' && $method === 'GET') {
    $watchId = trim((string)($_GET['watch'] ?? ''));
    $settings = pcStoreSettings($pdo, $dataDir);
    $result = [
        'success' => true,
        'enabled' => pcSettingEnabled($settings, 'customer_stock_alerts_enabled', true),
        'watchId' => $watchId,
        'inStock' => null,
        'name' => ''
    ];
    if ($watchId !== '') {
        foreach (pcLoadCatalogWatches($pdo, $dataDir) as $watch) {
            if (($watch['id'] ?? '') !== $watchId) continue;
            $result['inStock'] = !empty($watch['inStock']);
            $result['name'] = $watch['name'] ?? '';
            $result['variants'] = [];
            foreach ($watch['variants'] ?? [] as $variant) {
                if (!is_array($variant)) continue;
                $result['variants'][] = [
                    'id' => $variant['id'] ?? ($variant['sku'] ?? ($variant['ref'] ?? '')),
                    'name' => $variant['name'] ?? ($variant['label'] ?? ''),
                    'inStock' => $variant['inStock'] ?? true
                ];
            }
            break;
        }
    }
    echo json_encode($result);
    exit;
}

if ($path === '/api/stock-alerts' && $method === 'GET') {
    requireAdmin($baseDir);
    $derived = pcDeriveCustomers(pcLoadAllOrders($pdo, $dataDir), $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $alerts = pcLoadAlerts($pdo, $dataDir);
    $watches = pcLoadCatalogWatches($pdo, $dataDir);
    foreach ($alerts as &$alert) {
        $alert['customer'] = pcAdminCustomerView($alert['customer_key'] ?? '', $derived, $consents);
        $alert['watchName'] = $alert['watch_id'] ?? '';
        foreach ($watches as $watch) {
            if (($watch['id'] ?? '') === ($alert['watch_id'] ?? '')) {
                $alert['watchName'] = $watch['name'] ?? ($watch['ref'] ?? $alert['watch_id']);
                break;
            }
        }
    }
    unset($alert);
    echo json_encode(['success' => true, 'alerts' => $alerts]);
    exit;
}

if ($path === '/api/reminders' && $method === 'GET') {
    requireAdmin($baseDir);
    $derived = pcDeriveCustomers(pcLoadAllOrders($pdo, $dataDir), $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $reminders = pcLoadReminders($pdo, $dataDir);
    foreach ($reminders as &$reminder) {
        $reminder['customer'] = pcAdminCustomerView($reminder['customer_key'] ?? '', $derived, $consents);
    }
    unset($reminder);
    echo json_encode(['success' => true, 'reminders' => $reminders]);
    exit;
}

if (preg_match('#^/api/admin/consents/([^/]+)/(grant|withdraw|consented|set)$#', $path, $consentMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $action = $consentMatch[2];
    if (array_key_exists('consented', $payload)) {
        $consented = !in_array($payload['consented'], [false, 0, '0', 'false', 'no', ''], true);
    } elseif ($action === 'grant') {
        $consented = true;
    } elseif ($action === 'withdraw') {
        $consented = false;
    } else {
        pcSendApiError('CONSENT_REQUIRED', 'Provide a consented value or choose grant/withdraw', 400);
        exit;
    }
    $recordId = urldecode($consentMatch[1]);
    $consents = pcLoadConsents($pdo, $dataDir);
    $found = false;
    $purpose = '';
    foreach ($consents as &$record) {
        if (($record['id'] ?? '') !== $recordId) continue;
        $purpose = (string)($record['purpose'] ?? '');
        $record['consented'] = $consented;
        $record['source'] = 'admin';
        $record['updated_at'] = gmdate('c');
        $record['withdrawn_at'] = $consented ? '' : gmdate('c');
        $found = true;
        break;
    }
    unset($record);
    if (!$found) { pcSendApiError('NOT_FOUND', 'Consent record not found', 404); exit; }
    pcSaveConsents($pdo, $dataDir, $consents);
    pcLogAdminAction($pdo, $dataDir, 'admin.consent.' . ($consented ? 'grant' : 'withdraw'), 'consent', $recordId, ['purpose' => $purpose]);
    $rows = pcAdminOperationalRows($pdo, $dataDir);
    $view = null;
    foreach ($rows['consents'] as $record) {
        if (($record['id'] ?? '') === $recordId) { $view = pcAdminConsentView($record, $rows['derived'], $rows['consents']); break; }
    }
    $response = ['success' => true, 'consent' => $view];
    foreach ((is_array($view) ? $view : []) as $key => $value) $response[$key] = $value;
    echo json_encode($response);
    exit;
}

if (preg_match('#^/api/admin/stock-alerts/([^/]+)/fulfill$#', $path, $alertMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    $recordId = urldecode($alertMatch[1]);
    $alerts = pcLoadAlerts($pdo, $dataDir);
    $found = null;
    foreach ($alerts as &$alert) {
        if (($alert['id'] ?? '') !== $recordId) continue;
        $metadata = is_array($alert['metadata'] ?? null) ? $alert['metadata'] : [];
        $metadata['fulfilled_by'] = 'admin';
        $alert['metadata'] = $metadata;
        $alert['status'] = 'fulfilled';
        $alert['fulfilled_at'] = gmdate('c');
        $found = $alert;
        break;
    }
    unset($alert);
    if (!$found) { pcSendApiError('NOT_FOUND', 'Stock alert not found', 404); exit; }
    pcSaveAlerts($pdo, $dataDir, $alerts);
    pcQueueAlertFulfillment($found, $dataDir, $pdo);
    pcLogAdminAction($pdo, $dataDir, 'admin.stock_alert.fulfill', 'stock_alert', $recordId, [
        'watch_id' => $found['watch_id'] ?? '', 'variant_id' => $found['variant_id'] ?? ''
    ]);
    $rows = pcAdminOperationalRows($pdo, $dataDir);
    $view = null;
    foreach ($rows['alerts'] as $alert) {
        if (($alert['id'] ?? '') === $recordId) {
            $view = pcAdminStockAlertView($alert, $rows['derived'], $rows['consents'], $pdo, $dataDir);
            break;
        }
    }
    $response = ['success' => true, 'alert' => $view];
    foreach ((is_array($view) ? $view : []) as $key => $value) $response[$key] = $value;
    echo json_encode($response);
    exit;
}

$outboxAction = null;
if (preg_match('#^/api/admin/outbox/([^/]+)/(sent|failed|queued)$#', $path, $outboxMatch) && $method === 'POST') {
    $outboxAction = ['id' => urldecode($outboxMatch[1]), 'status' => $outboxMatch[2]];
} elseif (preg_match('#^/api/reminders/([^/]+)$#', $path, $outboxMatch) && $method === 'POST') {
    [$outboxPayload, $outboxError] = readLimitedJsonBody(65536);
    if ($outboxError || !is_array($outboxPayload)) { pcSendBodyError($outboxError); exit; }
    $outboxStatus = strtolower(trim((string)($outboxPayload['status'] ?? '')));
    if (!in_array($outboxStatus, ['sent', 'failed', 'queued'], true)) $outboxStatus = 'sent';
    $outboxAction = ['id' => urldecode($outboxMatch[1]), 'status' => $outboxStatus];
}
if ($outboxAction) {
    requireAdmin($baseDir);
    if (!isset($outboxPayload)) {
        [$outboxPayload, $outboxError] = readLimitedJsonBody(65536);
        if ($outboxError || !is_array($outboxPayload)) { pcSendBodyError($outboxError); exit; }
    }
    $recordId = $outboxAction['id'];
    $status = $outboxAction['status'];
    $reminders = pcLoadReminders($pdo, $dataDir);
    $found = false;
    $template = '';
    foreach ($reminders as &$reminder) {
        if (($reminder['id'] ?? '') !== $recordId) continue;
        $reminder['status'] = $status;
        $reminder['sent_at'] = $status === 'sent' ? gmdate('c') : '';
        $reminder['error'] = $status === 'failed' ? substr((string)($outboxPayload['error'] ?? ''), 0, 300) : '';
        $template = (string)($reminder['template'] ?? '');
        $found = true;
        break;
    }
    unset($reminder);
    if (!$found) { pcSendApiError('NOT_FOUND', 'Outbox record not found', 404); exit; }
    pcSaveReminders($pdo, $dataDir, $reminders);
    pcLogAdminAction($pdo, $dataDir, 'admin.outbox.' . $status, 'outbox', $recordId, ['template' => $template]);
    $rows = pcAdminOperationalRows($pdo, $dataDir);
    $view = null;
    foreach ($rows['reminders'] as $reminder) {
        if (($reminder['id'] ?? '') === $recordId) { $view = pcAdminOutboxView($reminder, $rows['derived'], $rows['consents']); break; }
    }
    $response = ['success' => true, 'reminder' => $view];
    foreach ((is_array($view) ? $view : []) as $key => $value) $response[$key] = $value;
    echo json_encode($response);
    exit;
}

if ($path === '/api/customers/consent' && $method === 'POST') {
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    [$evidence, $consentError] = pcValidateConsentEvidence($payload);
    if ($consentError !== '') {
        $messages = [
            'CONSENT_REQUIRED' => 'Explicit consent is required. Send consented as true or false.',
            'CONSENT_TEXT_REQUIRED' => 'The consent statement is required when granting consent.',
            'CONSENT_VERSION_REQUIRED' => 'The consent version is required when granting consent.'
        ];
        pcSendApiError($consentError, $messages[$consentError] ?? 'Valid consent proof is required.', 400);
        exit;
    }
    $phone = $payload['phone'] ?? ($payload['customer_phone'] ?? '');
    $purpose = strtolower(trim((string)($payload['purpose'] ?? '')));
    if (!pcIsValidBdPhone($phone)) { pcSendApiError('INVALID_REQUEST', 'Enter a valid 11-digit Bangladeshi mobile number.', 400); exit; }
    if (!in_array($purpose, ['order_updates', 'stock_alerts'], true)) { pcSendApiError('UNSUPPORTED', 'Unsupported notification purpose.', 400); exit; }
    $consented = $evidence['consented'];
    $channel = strtolower(trim((string)($payload['channel'] ?? 'whatsapp')));
    if (!in_array($channel, ['whatsapp', 'email', 'sms'], true)) $channel = 'whatsapp';
    $key = pcCustomerKey($phone, $dataDir);
    $consents = pcLoadConsents($pdo, $dataDir);
    $existing = null;
    foreach ($consents as $candidate) {
        if (($candidate['customer_key'] ?? '') === $key && ($candidate['channel'] ?? 'whatsapp') === $channel && ($candidate['purpose'] ?? '') === $purpose) {
            $existing = $candidate;
            break;
        }
    }
    if (!$consented && is_array($existing)) {
        if ($evidence['consent_text'] === '') $evidence['consent_text'] = (string)($existing['consent_text'] ?? '');
        if ($evidence['consent_version'] === '') $evidence['consent_version'] = (string)($existing['consent_version'] ?? '');
    }
    $now = $evidence['captured_at'];
    $found = false;
    foreach ($consents as &$record) {
        if (($record['customer_key'] ?? '') !== $key || ($record['channel'] ?? 'whatsapp') !== $channel || ($record['purpose'] ?? '') !== $purpose) continue;
        $record['consented'] = $consented;
        $record['source'] = $evidence['method'];
        $record['consent_text'] = $evidence['consent_text'];
        $record['consent_version'] = $evidence['consent_version'];
        $record['captured_at'] = $now;
        $record['method'] = $evidence['method'];
        $record['updated_at'] = $now;
        $record['withdrawn_at'] = $consented ? '' : $now;
        $found = true;
        break;
    }
    unset($record);
    if (!$found) {
        $consents[] = pcNormalizeConsent([
            'id' => 'CNS-' . strtoupper(bin2hex(random_bytes(8))),
            'customer_key' => $key, 'channel' => $channel, 'purpose' => $purpose,
            'consented' => $consented, 'source' => $evidence['method'],
            'consent_text' => $evidence['consent_text'], 'consent_version' => $evidence['consent_version'],
            'captured_at' => $now, 'method' => $evidence['method'],
            'created_at' => $now, 'updated_at' => $now, 'withdrawn_at' => $consented ? '' : $now
        ]);
    }
    pcSaveConsents($pdo, $dataDir, $consents);
    echo json_encode(['success' => true, 'purpose' => $purpose, 'channel' => $channel, 'consented' => $consented]);
    exit;
}

if ($path === '/api/stock-alerts/subscribe' && $method === 'POST') {
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $phone = $payload['phone'] ?? ($payload['customer_phone'] ?? '');
    $watchId = trim((string)($payload['watchId'] ?? ($payload['watch_id'] ?? '')));
    $variantId = trim((string)($payload['variantId'] ?? ($payload['variant_id'] ?? '')));
    if (!pcIsValidBdPhone($phone)) { pcSendApiError('INVALID_REQUEST', 'Enter a valid 11-digit Bangladeshi mobile number.', 400); exit; }
    if ($watchId === '') { pcSendApiError('INVALID_REQUEST', 'Choose a timepiece to follow.', 400); exit; }
    [$grant, $consentError] = pcConsentDecisionFrom($payload, true);
    if ($consentError !== '' || $grant !== true) {
        pcSendApiError('CONSENT_REQUIRED', 'Explicit consent is required for restock alerts. Include consented: true with the consent statement and version.', 400);
        exit;
    }
    [$evidence, $consentError] = pcValidateConsentEvidence($payload, true);
    if ($consentError !== '') {
        $messages = [
            'CONSENT_TEXT_REQUIRED' => 'The consent statement is required for restock alerts.',
            'CONSENT_VERSION_REQUIRED' => 'The consent version is required for restock alerts.'
        ];
        pcSendApiError($consentError, $messages[$consentError] ?? 'Valid consent proof is required.', 400);
        exit;
    }
    $evidence['method'] = 'stock_alert';
    $settings = pcStoreSettings($pdo, $dataDir);
    if (!pcSettingEnabled($settings, 'customer_stock_alerts_enabled', true)) {
        pcSendApiError('INVALID_REQUEST', 'Back-in-stock alerts are currently unavailable.', 400); exit;
    }
    $watches = pcLoadCatalogWatches($pdo, $dataDir);
    $selected = null;
    foreach ($watches as $watch) {
        if (($watch['id'] ?? '') === $watchId) { $selected = $watch; break; }
    }
    if (!$selected) { pcSendApiError('NOT_FOUND', 'Timepiece not found.', 404); exit; }
    if ($variantId !== '') {
        $variant = null;
        foreach ($selected['variants'] ?? [] as $candidate) {
            if (!is_array($candidate)) continue;
            if ((string)($candidate['id'] ?? ($candidate['sku'] ?? ($candidate['ref'] ?? ''))) === $variantId) { $variant = $candidate; break; }
        }
        if (!$variant) { pcSendApiError('NOT_FOUND', 'Variant not found.', 404); exit; }
        $available = !empty($variant['inStock']);
    } else {
        $available = !empty($selected['inStock']);
    }
    if ($available) {
        echo json_encode(['success' => true, 'subscribed' => false, 'already_available' => true, 'message' => 'This timepiece is already available.']);
        exit;
    }
    $key = pcCustomerKey($phone, $dataDir);
    $now = $evidence['captured_at'];
    $consents = pcLoadConsents($pdo, $dataDir);
    $consentFound = false;
    foreach ($consents as &$record) {
        if (($record['customer_key'] ?? '') !== $key || ($record['purpose'] ?? '') !== 'stock_alerts') continue;
        $record['consented'] = true;
        $record['source'] = 'stock_alert';
        $record['consent_text'] = $evidence['consent_text'];
        $record['consent_version'] = $evidence['consent_version'];
        $record['captured_at'] = $now;
        $record['method'] = 'stock_alert';
        $record['updated_at'] = $now;
        $record['withdrawn_at'] = '';
        $consentFound = true;
        break;
    }
    unset($record);
    if (!$consentFound) {
        $consents[] = pcNormalizeConsent([
            'id' => 'CNS-' . strtoupper(bin2hex(random_bytes(8))),
            'customer_key' => $key, 'channel' => 'whatsapp', 'purpose' => 'stock_alerts',
            'consented' => true, 'source' => 'stock_alert',
            'consent_text' => $evidence['consent_text'], 'consent_version' => $evidence['consent_version'],
            'captured_at' => $now, 'method' => 'stock_alert',
            'created_at' => $now, 'updated_at' => $now, 'withdrawn_at' => ''
        ]);
    }
    pcSaveConsents($pdo, $dataDir, $consents);
    $alerts = pcLoadAlerts($pdo, $dataDir);
    $alertFound = false;
    foreach ($alerts as &$alert) {
        if (($alert['customer_key'] ?? '') !== $key || ($alert['watch_id'] ?? '') !== $watchId || ($alert['variant_id'] ?? '') !== $variantId) continue;
        $alert['status'] = 'active';
        $alert['fulfilled_at'] = '';
        $metadata = is_array($alert['metadata'] ?? null) ? $alert['metadata'] : [];
        $metadata['source'] = pcCleanConsentEvidence($payload['source'] ?? 'quick_view', 60);
        $alert['metadata'] = $metadata;
        $alertFound = true;
        break;
    }
    unset($alert);
    if (!$alertFound) {
        $alerts[] = pcNormalizeAlert([
            'id' => 'ALR-' . strtoupper(bin2hex(random_bytes(8))),
            'customer_key' => $key, 'watch_id' => $watchId, 'variant_id' => $variantId,
            'channel' => 'whatsapp', 'status' => 'active', 'created_at' => $now,
            'metadata' => ['source' => pcCleanConsentEvidence($payload['source'] ?? 'quick_view', 60)]
        ]);
    }
    pcSaveAlerts($pdo, $dataDir, $alerts);
    echo json_encode(['success' => true, 'subscribed' => true, 'message' => 'We will message you when it is back.']);
    exit;
}

if ($path === '/api/stock-alerts/unsubscribe' && $method === 'POST') {
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $phone = $payload['phone'] ?? ($payload['customer_phone'] ?? '');
    $watchId = trim((string)($payload['watchId'] ?? ($payload['watch_id'] ?? '')));
    $variantId = trim((string)($payload['variantId'] ?? ($payload['variant_id'] ?? '')));
    if (!pcIsValidBdPhone($phone) || $watchId === '') {
        pcSendApiError('INVALID_REQUEST', 'Valid phone and timepiece are required.', 400); exit;
    }
    $key = pcCustomerKey($phone, $dataDir);
    $alerts = pcLoadAlerts($pdo, $dataDir);
    foreach ($alerts as &$alert) {
        if (($alert['customer_key'] ?? '') === $key && ($alert['watch_id'] ?? '') === $watchId && ($alert['variant_id'] ?? '') === $variantId && ($alert['status'] ?? 'active') === 'active') {
            $alert['status'] = 'cancelled';
        }
    }
    unset($alert);
    pcSaveAlerts($pdo, $dataDir, $alerts);
    echo json_encode(['success' => true, 'unsubscribed' => true]);
    exit;
}

if (preg_match('#^/api/reminders/([^/]+)/status$#', $path, $reminderMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $status = strtolower(trim((string)($payload['status'] ?? '')));
    if (!in_array($status, ['queued', 'sent', 'failed', 'skipped'], true)) {
        pcSendApiError('UNSUPPORTED', 'Unsupported reminder status.', 400); exit;
    }
    $id = urldecode($reminderMatch[1]);
    $reminders = pcLoadReminders($pdo, $dataDir);
    $updated = false;
    $saved = null;
    foreach ($reminders as &$reminder) {
        if (($reminder['id'] ?? '') !== $id) continue;
        $reminder['status'] = $status;
        $reminder['sent_at'] = $status === 'sent' ? gmdate('c') : '';
        $reminder['error'] = substr((string)($payload['error'] ?? ''), 0, 300);
        $saved = $reminder;
        $updated = true;
        break;
    }
    unset($reminder);
    if ($updated) pcSaveReminders($pdo, $dataDir, $reminders);
    echo json_encode(['success' => $updated, 'reminder' => $saved]);
    exit;
}

// 11. Database Backup & Restore (/api/backup, /api/restore)
if ($path === '/api/admin/restore-preview' && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(25 * 1024 * 1024);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    try {
        echo json_encode(pcBackupPreview($payload));
    } catch (Exception $e) {
        pcSendApiError('INVALID_RESTORE_PAYLOAD', 'Backup payload is invalid.', 400);
    }
    exit;
}

if ($path === '/api/admin/rotate-key' && $method === 'POST') {
    requireAdmin($baseDir);
    pcSendApiError('LEGACY_AUTH_DISABLED', 'Admin-key rotation is no longer supported. Change your account password instead.', 410);
    exit;
}

if ($path === '/api/backup') {
    requireAdmin($baseDir);
    $uploadsManifest = [];
    if (is_dir($uploadDir)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;
            $uploadsManifest[] = [
                'path' => 'uploads/' . str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($uploadDir, '/')) + 1)),
                'size' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getPathname())
            ];
        }
    }
    $backupData = [
        'exported_at' => date('c'),
        'version' => '2.3',
        'watches' => pcLoadCatalogWatches($pdo, $dataDir),
        'orders' => pcLoadAllOrders($pdo, $dataDir),
        'filters' => jsonRead($dataDir . '/filter_config.json', []),
        'settings' => pcRedactSettingsForBackup(pcStoreSettings($pdo, $dataDir)),
        'content' => jsonRead($dataDir . '/site_content.json', []),
        'payments' => pcPayLoad($pdo, $dataDir . '/payments.json', 'payments'),
        'payment_settings' => pcRedactSettingsForBackup(['payment_settings' => pcPaySettings($pdo, $dataDir)])['payment_settings'],
        'analytics_events' => jsonRead($dataDir . '/analytics_events.json', []),
        'consent_records' => pcLoadConsents($pdo, $dataDir),
        'stock_alerts' => pcLoadAlerts($pdo, $dataDir),
        'notification_outbox' => pcLoadReminders($pdo, $dataDir),
        'uploads_manifest' => $uploadsManifest
    ];
    header('Content-Disposition: attachment; filename="poricroma_backup_' . date('Ymd_His') . '.json"');
    echo json_encode(pcRedactBackupValue($backupData), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($path === '/api/restore' && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(25 * 1024 * 1024);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    foreach (['watches', 'orders', 'payments', 'consent_records', 'stock_alerts', 'notification_outbox', 'analytics_events', 'filters', 'content'] as $sectionKey) {
        if (array_key_exists($sectionKey, $payload) && !is_array($payload[$sectionKey])) {
            pcSendApiError('INVALID_RESTORE_PAYLOAD', "Backup section '{$sectionKey}' must be an array/object.", 400);
            exit;
        }
    }
    $currentSettings = pcStoreSettings($pdo, $dataDir);
    $currentPaymentSettings = pcPaySettings($pdo, $dataDir);
    if (!empty($payload['payment_settings']) && is_array($payload['payment_settings'])) {
        $restoredPaymentSettings = pcMergeRedactedSettings($currentPaymentSettings, $payload['payment_settings']);
        $urlProblems = pcGatewayConfigUrlProblems($restoredPaymentSettings);
        if ($urlProblems) {
            pcSendApiError('INVALID_GATEWAY_URL', $urlProblems[0]['message'], 400);
            exit;
        }
    }

    $mergedSettings = !empty($payload['settings']) && is_array($payload['settings'])
        ? pcMergeRedactedSettings($currentSettings, $payload['settings'])
        : null;
    $mergedPaymentSettings = !empty($payload['payment_settings']) && is_array($payload['payment_settings'])
        ? pcMergeRedactedSettings($currentPaymentSettings, $payload['payment_settings'])
        : null;

    if ($dbMode === 'pdo') {
        try {
            pcBeginImmediate($pdo);
            if (isset($payload['watches']) && is_array($payload['watches'])) {
                $pdo->exec('DELETE FROM watches');
                $watchStmt = $pdo->prepare(
                    "INSERT OR REPLACE INTO watches (id, brand, name, ref, series, price, original_price, image, badge, badge_type, short_spec, in_stock, categories_json, specs_json, gallery_json, variants_json, colors_json, stock_quantity, cost_price, low_stock_threshold, restock_alert_enabled, last_restocked_at, created_at, updated_at) "
                    . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)"
                );
                foreach ($payload['watches'] as $w) {
                    if (!is_array($w) || empty($w['id'])) continue;
                    $inv = pcNormalizeInventory($w);
                    $watchStmt->execute([
                        (string)$w['id'],
                        (string)($w['brand'] ?? 'casio'),
                        (string)($w['name'] ?? 'Timepiece'),
                        (string)($w['ref'] ?? $w['id']),
                        (string)($w['series'] ?? 'PORICROMA LUXURY'),
                        (float)($w['price'] ?? 0),
                        (float)($w['original_price'] ?? ($w['originalPrice'] ?? ($w['price'] ?? 0))),
                        (string)($w['image'] ?? ''),
                        (string)($w['badge'] ?? ''),
                        (string)($w['badgeType'] ?? ($w['badge_type'] ?? '')),
                        (string)($w['shortSpec'] ?? ($w['short_spec'] ?? '')),
                        !empty($w['inStock']) ? 1 : 0,
                        json_encode($w['category'] ?? ($w['categories'] ?? []), JSON_UNESCAPED_UNICODE),
                        json_encode($w['specs'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($w['gallery'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($w['variants'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($w['colors'] ?? ($w['specs']['colors'] ?? []), JSON_UNESCAPED_UNICODE),
                        $inv['stockQuantity'],
                        $inv['costPrice'],
                        $inv['lowStockThreshold'],
                        !empty($inv['restockAlertEnabled']) ? 1 : 0,
                        (string)($inv['lastRestockedAt'] ?? ''),
                        (string)($w['created_at'] ?? gmdate('Y-m-d H:i:s'))
                    ]);
                }
            }
            if (isset($payload['orders']) && is_array($payload['orders'])) {
                $pdo->exec('DELETE FROM orders');
                $orderStmt = $pdo->prepare(
                    "INSERT OR REPLACE INTO orders (id, ref, customer, phone, email, destination, address, delivery_zone, status, step, placed_at, expected_delivery, delivery_fee, discount, subtotal, total, payment_method, payment_status, payment_reference, delivery_note, discount_code, source, cod_meta_json, location_json, attribution_json, pricing_snapshot_json, warranty_meta_json, items_json, timeline_json, updated_at) "
                    . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)"
                );
                foreach ($payload['orders'] as $o) {
                    if (!is_array($o) || empty($o['id'])) continue;
                    $orderStmt->execute([
                        (string)$o['id'],
                        (string)($o['ref'] ?? $o['id']),
                        (string)($o['customer'] ?? ($o['name'] ?? '')),
                        (string)($o['phone'] ?? ''),
                        (string)($o['email'] ?? ''),
                        (string)($o['destination'] ?? ($o['city'] ?? '')),
                        (string)($o['address'] ?? ''),
                        (string)($o['delivery_zone'] ?? ''),
                        (string)($o['status'] ?? 'processing'),
                        (int)($o['step'] ?? 1),
                        (string)($o['placed_at'] ?? ''),
                        (string)($o['expected_delivery'] ?? ''),
                        (float)($o['delivery_fee'] ?? 0),
                        (float)($o['discount'] ?? 0),
                        (float)($o['subtotal'] ?? 0),
                        (float)($o['total'] ?? 0),
                        (string)($o['payment_method'] ?? 'Cash on Delivery'),
                        (string)($o['payment_status'] ?? 'unpaid'),
                        (string)($o['payment_reference'] ?? ''),
                        (string)($o['delivery_note'] ?? ''),
                        (string)($o['discount_code'] ?? ''),
                        (string)($o['source'] ?? 'Website'),
                        json_encode($o['codMeta'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($o['location'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($o['attribution'] ?? [], JSON_UNESCAPED_UNICODE),
                        is_string($o['pricing_snapshot_json'] ?? null) ? $o['pricing_snapshot_json'] : json_encode($o['pricing_snapshot'] ?? [], JSON_UNESCAPED_UNICODE),
                        is_string($o['warranty_meta_json'] ?? null) ? $o['warranty_meta_json'] : json_encode($o['warrantyMeta'] ?? ($o['warrantyClaims'] ?? []), JSON_UNESCAPED_UNICODE),
                        json_encode($o['items'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($o['timeline'] ?? [], JSON_UNESCAPED_UNICODE)
                    ]);
                }
            }
            if (isset($payload['payments']) && is_array($payload['payments'])) {
                $pdo->exec('DELETE FROM payments');
                $payStmt = $pdo->prepare("INSERT OR REPLACE INTO payments (id, order_id, method, provider, amount, currency, status, trx_id, sender_number, receiver_number, gateway_reference, reference, checkout_url, note, verified_at, verified_by, callback_json, meta_json, timeline_json, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)");
                foreach ($payload['payments'] as $p) {
                    if (!is_array($p) || empty($p['id'])) continue;
                    $payStmt->execute([
                        (string)$p['id'], (string)($p['order_id'] ?? ''), (string)($p['method'] ?? ''), (string)($p['provider'] ?? ''),
                        (float)($p['amount'] ?? 0), (string)($p['currency'] ?? 'BDT'), (string)($p['status'] ?? 'pending_verification'),
                        (string)($p['trx_id'] ?? ''), (string)($p['sender_number'] ?? ''), (string)($p['receiver_number'] ?? ''),
                        (string)($p['gateway_reference'] ?? ''), (string)($p['reference'] ?? ''), (string)($p['checkout_url'] ?? ''),
                        (string)($p['note'] ?? ''), (string)($p['verified_at'] ?? ''), (string)($p['verified_by'] ?? ''),
                        json_encode($p['callback'] ?? [], JSON_UNESCAPED_UNICODE), json_encode($p['meta'] ?? [], JSON_UNESCAPED_UNICODE),
                        json_encode($p['timeline'] ?? [], JSON_UNESCAPED_UNICODE), (string)($p['created_at'] ?? gmdate('c'))
                    ]);
                }
            }
            $settingUpsert = $pdo->prepare("INSERT INTO store_settings (key, value_json, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value_json = excluded.value_json, updated_at = CURRENT_TIMESTAMP");
            if ($mergedSettings !== null) $settingUpsert->execute(['store_settings', json_encode($mergedSettings, JSON_UNESCAPED_UNICODE)]);
            if (isset($payload['filters']) && is_array($payload['filters'])) $settingUpsert->execute(['filter_config', json_encode($payload['filters'], JSON_UNESCAPED_UNICODE)]);
            if (isset($payload['content']) && is_array($payload['content'])) $settingUpsert->execute(['site_content', json_encode($payload['content'], JSON_UNESCAPED_UNICODE)]);
            pcCommitTransaction($pdo);
        } catch (Exception $e) {
            try { pcRollbackTransaction($pdo); } catch (Exception $ignore) {}
            pcSendApiError('INVALID_RESTORE_PAYLOAD', 'Restore could not update the local database.', 500);
            exit;
        }
    }

    if (isset($payload['watches']) && is_array($payload['watches'])) jsonWrite($dataDir . '/watches.json', $payload['watches']);
    if (isset($payload['orders']) && is_array($payload['orders'])) jsonWrite($dataDir . '/orders.json', $payload['orders']);
    if (isset($payload['filters']) && is_array($payload['filters'])) jsonWrite($dataDir . '/filter_config.json', $payload['filters']);
    if ($mergedSettings !== null) jsonWrite($dataDir . '/store_settings.json', $mergedSettings);
    if (isset($payload['content']) && is_array($payload['content'])) jsonWrite($dataDir . '/site_content.json', $payload['content']);
    if (isset($payload['payments']) && is_array($payload['payments'])) pcPaySavePayments($pdo, $dataDir . '/payments.json', $payload['payments']);
    if ($mergedPaymentSettings !== null) pcPaySaveSettings($pdo, $dataDir, $mergedPaymentSettings);
    if (isset($payload['analytics_events'])) jsonWrite($dataDir . '/analytics_events.json', $payload['analytics_events']);
    if (isset($payload['consent_records'])) pcSaveConsents($pdo, $dataDir, $payload['consent_records']);
    if (isset($payload['stock_alerts'])) pcSaveAlerts($pdo, $dataDir, $payload['stock_alerts']);
    if (isset($payload['notification_outbox'])) pcSaveReminders($pdo, $dataDir, $payload['notification_outbox']);

    echo json_encode(['success' => true, 'message' => 'Database restored from backup']);
    exit;
}

// 11. Image Upload (/api/upload)
if ($path === '/api/upload' && $method === 'POST') {
    requireAdmin($baseDir);
    $uploadedFiles = [];
    foreach ($_FILES as $entry) {
        if (!is_array($entry) || !isset($entry['name'])) continue;
        if (is_array($entry['name'])) {
            foreach ($entry['name'] as $idx => $name) {
                if (($entry['error'][$idx] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                $uploadedFiles[] = [
                    'name' => $name,
                    'type' => $entry['type'][$idx] ?? '',
                    'tmp_name' => $entry['tmp_name'][$idx] ?? '',
                    'error' => $entry['error'][$idx] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $entry['size'][$idx] ?? 0,
                ];
            }
        } elseif (($entry['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $uploadedFiles[] = $entry;
        }
    }
    if (empty($uploadedFiles)) {
        $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > 0 && empty($_POST)) {
            pcSendApiError('UPLOAD_TOO_LARGE', 'Upload payload exceeds server post_max_size limit', 413);
        } else {
            pcSendApiError('INVALID_UPLOAD', 'No valid file uploaded', 400);
        }
        exit;
    }
    if (count($uploadedFiles) > 10) {
        pcSendApiError('UPLOAD_LIMIT_EXCEEDED', 'Too many files (max 10)', 400);
        exit;
    }

    // Phase 4: route by kind into products/<id>/, branding/ or avatars/.
    // No kind (legacy clients) defaults to products/pending — never flat root.
    $mediaKindDir = pcMediaKindDir($_POST['kind'] ?? '', $_POST['product_id'] ?? ($_POST['productId'] ?? ''));
    if ($mediaKindDir === null) {
        pcSendApiError('INVALID_MEDIA_KIND', 'Unknown upload kind.', 400);
        exit;
    }
    $kindDestDir = rtrim($uploadDir, '/') . '/' . $mediaKindDir;
    if (!is_dir($kindDestDir)) @mkdir($kindDestDir, 0750, true);

    $savedUrls = [];
    $savedKeys = [];
    $savedFiles = [];
    $savedDestinations = [];
    $totalBytes = 0;
    $cleanupSaved = static function () use (&$savedDestinations): void {
        foreach ($savedDestinations as $dest) {
            @unlink($dest);
        }
    };

    foreach ($uploadedFiles as $file) {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $cleanupSaved();
            pcSendApiError('UPLOAD_TOO_LARGE', 'Image too large (exceeds server upload limit)', 413);
            exit;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $cleanupSaved();
            pcSendApiError('INVALID_UPLOAD', 'No valid file uploaded', 400);
            exit;
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            $cleanupSaved();
            pcSendApiError('UPLOAD_TOO_LARGE', 'Image too large (max 5 MB)', 413);
            exit;
        }
        $totalBytes += $size;
        if ($totalBytes > 20 * 1024 * 1024) {
            $cleanupSaved();
            pcSendApiError('UPLOAD_TOO_LARGE', 'Upload payload too large (max 20 MB)', 413);
            exit;
        }
        $realExt = detectUploadImageExt($file['tmp_name'] ?? '');
        if (!$realExt) {
            $cleanupSaved();
            pcSendApiError('INVALID_UPLOAD', 'Only valid JPG, PNG, WEBP, or GIF images are allowed', 400);
            exit;
        }
        $rawBytes = @file_get_contents($file['tmp_name'], false, null, 0, $size + 1);
        if ($rawBytes === false || strlen($rawBytes) !== $size) {
            $cleanupSaved();
            pcSendApiError('INVALID_UPLOAD', 'Uploaded image could not be read', 400);
            exit;
        }
        $cleanBytes = pcStripImageMetadata($rawBytes, $realExt);
        if ($cleanBytes === false || $cleanBytes === '') {
            $cleanupSaved();
            pcSendApiError('INVALID_UPLOAD', 'Uploaded image could not be verified or safely cleaned', 400);
            exit;
        }
        $fileName = bin2hex(random_bytes(14)) . '_' . time() . '.' . $realExt;
        $destination = $kindDestDir . '/' . $fileName;
        $staging = $kindDestDir . '/.pc-' . bin2hex(random_bytes(12)) . '.tmp';
        if (@file_put_contents($staging, $cleanBytes, LOCK_EX) === false) {
            $cleanupSaved();
            pcSendApiError('UPLOAD_FAILED', 'Failed to save uploaded file', 500);
            exit;
        }
        @chmod($staging, 0644);
        if (!@rename($staging, $destination)) {
            @unlink($staging);
            $cleanupSaved();
            pcSendApiError('UPLOAD_FAILED', 'Failed to save uploaded file', 500);
            exit;
        }
        $savedDestinations[] = $destination;
        $savedUrls[] = '/uploads/' . $mediaKindDir . '/' . $fileName;
        $savedKeys[] = $mediaKindDir . '/' . $fileName;
        // Phase 4 thumbnails (400/800 WebP when GD is available)
        $thumbByWidth = pcMediaMakeThumbs($cleanBytes, $realExt, $kindDestDir, pathinfo($fileName, PATHINFO_FILENAME));
        $thumbUrls = [];
        foreach ($thumbByWidth as $tw => $tpath) {
            $savedDestinations[] = $tpath;
            $thumbUrls[(string)$tw] = '/uploads/' . $mediaKindDir . '/thumbs/' . basename($tpath);
        }
        $srcImg = function_exists('imagecreatefromstring') ? @imagecreatefromstring($cleanBytes) : false;
        $savedFiles[] = [
            'url' => $savedUrls[count($savedUrls) - 1],
            'key' => $savedKeys[count($savedKeys) - 1],
            'width' => $srcImg ? imagesx($srcImg) : null,
            'height' => $srcImg ? imagesy($srcImg) : null,
            'thumbs' => $thumbUrls,
        ];
        if ($srcImg) imagedestroy($srcImg);
    }

    echo json_encode([
        'success' => true,
        'path' => $savedUrls[0],
        'url' => $savedUrls[0],
        'urls' => $savedUrls,
        'key' => $savedKeys[0],
        'keys' => $savedKeys,
        'kind' => $mediaKindDir,
        'files' => $savedFiles,
        'thumbs' => array_values($savedFiles[0]['thumbs'] ?? []),
        'count' => count($savedUrls)
    ]);
    exit;
}

// ---------------------------------------------------------------------------
// Phase 4: media report + safe orphan deletion (admin only)
// ---------------------------------------------------------------------------
if ($path === '/api/admin/media-report' && $method === 'GET') {
    requireAdmin($baseDir);
    $mediaRoot = pcMediaRoot();
    $referenced = pcMediaCollectReferencedKeys($pdo, $dataDir);
    $byFolder = []; $totalFiles = 0; $totalSize = 0; $thumbFiles = 0;
    $files = [];
    if (is_dir($mediaRoot)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mediaRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($mediaRoot, '/')) + 1));
            if ($rel === '.htaccess' || $rel === '.gitkeep') continue;
            $isThumb = strpos($rel, '/thumbs/') !== false;
            $folder = $isThumb ? 'thumbs' : (strpos($rel, '/') === false ? '(root legacy)' : explode('/', $rel)[0]);
            if (!isset($byFolder[$folder])) $byFolder[$folder] = ['files' => 0, 'bytes' => 0];
            $byFolder[$folder]['files']++;
            $byFolder[$folder]['bytes'] += (int)$file->getSize();
            $totalFiles++; $totalSize += (int)$file->getSize();
            if ($isThumb) $thumbFiles++;
            $files[$rel] = ['path' => $rel, 'size' => (int)$file->getSize(),
                'modified_at' => gmdate('c', (int)$file->getMTime()), 'folder' => $folder, 'thumb' => $isThumb];
        }
    }
    $missing = [];
    foreach ($referenced as $key => $unused) {
        if (!isset($files[$key])) $missing[] = $key;
    }
    sort($missing);
    $orphans = [];
    foreach ($files as $rel => $meta) {
        if ($meta['thumb'] || isset($referenced[$rel])) continue;
        $orphans[] = $meta;
    }
    usort($orphans, function ($a, $b) { return strcmp($a['path'], $b['path']); });
    echo json_encode([
        'success' => true,
        'media_mode' => pcPrivateRoot() !== '' ? 'private' : 'legacy',
        'total_files' => $totalFiles,
        'total_bytes' => $totalSize,
        'thumb_files' => $thumbFiles,
        'referenced_files' => count($referenced),
        'by_folder' => $byFolder,
        'missing' => array_slice($missing, 0, 500),
        'missing_truncated' => count($missing) > 500,
        'orphans' => array_slice($orphans, 0, 500),
        'orphans_truncated' => count($orphans) > 500,
    ]);
    exit;
}

if ($path === '/api/admin/media-delete' && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(16384);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $key = trim((string)($payload['path'] ?? ($payload['key'] ?? '')));
    $key = preg_replace('#^/uploads/#', '', $key);
    if (!pcMediaKeyIsSafe($key) || strpos($key, '/thumbs/') !== false) {
        pcSendApiError('INVALID_MEDIA_PATH', 'Invalid media path.', 400);
        exit;
    }
    $referenced = pcMediaCollectReferencedKeys($pdo, $dataDir);
    if (isset($referenced[$key])) {
        pcSendApiError('MEDIA_REFERENCED', 'This file is still used by a product, branding asset or avatar. Unlink it first.', 409);
        exit;
    }
    $mediaReal = realpath(pcMediaRoot());
    $target = pcMediaRoot() . '/' . $key;
    $targetReal = realpath($target);
    if (!$mediaReal || !$targetReal || strpos($targetReal, $mediaReal) !== 0 || !is_file($targetReal)) {
        pcSendApiError('NOT_FOUND', 'Media file not found.', 404);
        exit;
    }
    if (!@unlink($targetReal)) {
        pcSendApiError('DELETE_FAILED', 'Could not delete the media file.', 500, true);
        exit;
    }
    $thumbsRemoved = 0;
    $thumbDir = dirname($targetReal) . '/thumbs';
    $baseNoExt = pathinfo($targetReal, PATHINFO_FILENAME);
    if (is_dir($thumbDir)) {
        foreach (glob($thumbDir . '/' . $baseNoExt . '-*.*') ?: [] as $thumbFile) {
            if (@unlink($thumbFile)) $thumbsRemoved++;
        }
    }
    pcLogAdminAction($pdo, $dataDir, 'media.delete', 'media', $key, ['thumbs_removed' => $thumbsRemoved]);
    echo json_encode(['success' => true, 'deleted' => $key, 'thumbs_removed' => $thumbsRemoved]);
    exit;
}

// ---------------------------------------------------------------------------
// Phase 6: schema-v2 diagnostics (v1 vs v2 counts/sums per domain, admin only)
// ---------------------------------------------------------------------------
if ($path === '/api/admin/schema-diagnostics' && $method === 'GET') {
    requireAdmin($baseDir);
    $v1Orders = jsonRead($dataDir . '/orders.json', []);
    $v1Watches = jsonRead($dataDir . '/watches.json', []);
    $v1Payments = jsonRead($dataDir . '/payments.json', []);
    if ($pdo) {
        try {
            $rows = $pdo->query('SELECT COUNT(*) c, COALESCE(SUM(total),0) s FROM orders')->fetch(PDO::FETCH_ASSOC);
            if ($rows && (int)$rows['c'] > 0) { $v1Orders = ['__db_count__' => (int)$rows['c'], '__sum__' => (float)$rows['s']]; }
            $rows = $pdo->query('SELECT COUNT(*) c, COALESCE(SUM(COALESCE(stock_quantity,0)),0) s FROM watches')->fetch(PDO::FETCH_ASSOC);
            if ($rows && (int)$rows['c'] > 0) { $v1Watches = ['__db_count__' => (int)$rows['c'], '__sum__' => (float)$rows['s']]; }
            $rows = $pdo->query('SELECT COUNT(*) c, COALESCE(SUM(amount),0) s FROM payments')->fetch(PDO::FETCH_ASSOC);
            if ($rows && (int)$rows['c'] > 0) { $v1Payments = ['__db_count__' => (int)$rows['c'], '__sum__' => (float)$rows['s']]; }
        } catch (Throwable $e) {}
    }
    $sumField = function ($rows, $field, $alt = null) {
        if (isset($rows['__sum__'])) return (float)$rows['__sum__'];
        $s = 0.0;
        foreach ((array)$rows as $r) if (is_array($r)) $s += (float)($r[$field] ?? ($alt ? ($r[$alt] ?? 0) : 0));
        return round($s, 2);
    };
    $countRows = function ($rows) { return isset($rows['__db_count__']) ? (int)$rows['__db_count__'] : count((array)$rows); };
    $v2 = ['connected' => false];
    $db2 = pcV2Db($dataDir);
    if ($db2) {
        $v2['connected'] = true;
        try {
            $v2['orders'] = ['count' => (int)$db2->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
                'total_sum' => round((float)$db2->query('SELECT COALESCE(SUM(total),0) FROM orders')->fetchColumn(), 2),
                'items' => (int)$db2->query('SELECT COUNT(*) FROM order_items')->fetchColumn()];
            $v2['products'] = ['count' => (int)$db2->query('SELECT COUNT(*) FROM products')->fetchColumn(),
                'stock_sum' => (int)$db2->query('SELECT COALESCE(SUM(COALESCE(stock_quantity,0)),0) FROM products')->fetchColumn(),
                'variants' => (int)$db2->query('SELECT COUNT(*) FROM product_variants')->fetchColumn(),
                'images' => (int)$db2->query('SELECT COUNT(*) FROM product_images')->fetchColumn()];
            $v2['payments'] = ['count' => (int)$db2->query('SELECT COUNT(*) FROM payments')->fetchColumn(),
                'amount_sum' => round((float)$db2->query('SELECT COALESCE(SUM(amount),0) FROM payments')->fetchColumn(), 2)];
            $v2['settings_keys'] = (int)$db2->query('SELECT COUNT(*) FROM settings')->fetchColumn();
            $v2['categories'] = (int)$db2->query('SELECT COUNT(*) FROM categories')->fetchColumn();
        } catch (Throwable $e) { $v2['connected'] = false; $v2['error'] = $e->getMessage(); }
    }
    $v1 = [
        'orders' => ['count' => $countRows($v1Orders), 'total_sum' => $sumField($v1Orders, 'total')],
        'products' => ['count' => $countRows($v1Watches), 'stock_sum' => (int)round($sumField($v1Watches, 'stockQuantity', 'stock_quantity'))],
        'payments' => ['count' => $countRows($v1Payments), 'amount_sum' => $sumField($v1Payments, 'amount')],
    ];
    $eq = function ($a, $b) { return abs((float)$a - (float)$b) < 0.01; };
    // Phase 8 ops summary: integrity, sizes, media, outbox, stale payments, backup freshness, disk
    $ops = ['integrity_v1' => null, 'integrity_v2' => null, 'db_files' => [], 'table_counts_v1' => []];
    if ($pdo) {
        try { $ops['integrity_v1'] = $pdo->query('PRAGMA integrity_check')->fetchColumn(); } catch (Throwable $e) {}
        foreach (['orders', 'watches', 'payments', 'admin_users', 'admin_audit'] as $t) {
            try { $ops['table_counts_v1'][$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(); } catch (Throwable $e) {}
        }
    }
    foreach (['orders.db', 'poricroma.db'] as $dbn) {
        $p = $dataDir . '/' . $dbn;
        if (is_file($p)) $ops['db_files'][$dbn] = ['bytes' => filesize($p), 'modified_at' => gmdate('c', filemtime($p))];
    }
    $db2ops = pcV2Db($dataDir);
    if ($db2ops) {
        try { $ops['integrity_v2'] = $db2ops->query('PRAGMA integrity_check')->fetchColumn(); } catch (Throwable $e) {}
    }
    $mediaRootOps = pcMediaRoot();
    $referencedOps = pcMediaCollectReferencedKeys($pdo, $dataDir);
    $mediaFiles = [];
    if (is_dir($mediaRootOps)) {
        $itOps = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mediaRootOps, FilesystemIterator::SKIP_DOTS));
        foreach ($itOps as $f) {
            if (!$f->isFile()) continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim($mediaRootOps, '/')) + 1));
            if ($rel === '.htaccess' || $rel === '.gitkeep') continue;
            $mediaFiles[$rel] = true;
        }
    }
    $missingOps = 0;
    foreach ($referencedOps as $k => $unused) if (!isset($mediaFiles[$k])) $missingOps++;
    $orphanOps = 0;
    foreach ($mediaFiles as $rel => $unused) {
        if (strpos($rel, '/thumbs/') === false && !isset($referencedOps[$rel])) $orphanOps++;
    }
    $ops['media'] = ['files' => count($mediaFiles), 'referenced' => count($referencedOps), 'missing' => $missingOps, 'orphans' => $orphanOps];
    $secOps = jsonRead($dataDir . '/security_events.json', []);
    $nowTs = time(); $sec24 = 0; $webhook24 = 0; $auth24 = 0;
    foreach ((array)$secOps as $ev) {
        if (!is_array($ev)) continue;
        $ts = strtotime((string)($ev['timestamp'] ?? ($ev['created_at'] ?? '')));
        if ($ts === false || $ts < $nowTs - 86400) continue;
        $sec24++;
        if (in_array($ev['action'] ?? '', ['webhook_rejected', 'webhook_binding_failed', 'webhook_unknown_ref'], true)) $webhook24++;
        if (($ev['action'] ?? '') === 'admin_auth_failed') $auth24++;
    }
    $ops['security_24h'] = ['total' => $sec24, 'webhook_failures' => $webhook24, 'auth_failures' => $auth24];
    $outboxOps = pcLoadReminders($pdo, $dataDir);
    $queuedStale = 0; $emailFailed7d = 0;
    foreach ((array)$outboxOps as $rec) {
        if (!is_array($rec)) continue;
        $ts = strtotime((string)($rec['created_at'] ?? ''));
        $ageH = $ts === false ? 9999 : ($nowTs - $ts) / 3600;
        if (($rec['status'] ?? '') === 'queued' && $ageH > 24) $queuedStale++;
        if (($rec['channel'] ?? '') === 'email' && ($rec['status'] ?? '') === 'failed' && $ageH <= 24 * 7) $emailFailed7d++;
    }
    $ops['outbox'] = ['total' => count((array)$outboxOps), 'queued_stale_24h' => $queuedStale, 'email_failed_7d' => $emailFailed7d];
    $pendingStale = [];
    foreach (pcPayLoad($pdo, $dataDir . '/payments.json', 'payments') as $pay) {
        if (!is_array($pay) || !in_array($pay['status'] ?? '', ['pending_verification', 'pending', 'awaiting_details', 'awaiting_payment', 'amount_mismatch'], true)) continue;
        $ts = strtotime((string)($pay['created_at'] ?? ''));
        $ageH = $ts === false ? 9999 : ($nowTs - $ts) / 3600;
        if ($ageH > 12) $pendingStale[] = ['id' => $pay['id'] ?? '', 'status' => $pay['status'], 'age_hours' => round($ageH, 1)];
    }
    $ops['stale_pending_payments'] = array_slice($pendingStale, 0, 10);
    $backupDirs = array_filter([
        pcPrivateRoot() !== '' ? pcPrivateRoot() . '/backups' : null,
        dirname($baseDir) . '/poricroma-backups',
        $baseDir . '/backups',
    ]);
    $latestBackup = null; $latestBackupTs = 0;
    foreach ($backupDirs as $bd) {
        if (!is_dir($bd)) continue;
        foreach (glob($bd . '/20*') ?: [] as $cand) {
            if (is_dir($cand) && filemtime($cand) > $latestBackupTs) { $latestBackupTs = filemtime($cand); $latestBackup = $cand; }
        }
    }
    $ops['last_backup'] = $latestBackup ? ['path' => basename($latestBackup), 'age_hours' => round(($nowTs - $latestBackupTs) / 3600, 1)] : null;
    $freeBytes = @disk_free_space($dataDir); $totalBytes = @disk_total_space($dataDir);
    $ops['disk'] = ['free_bytes' => $freeBytes ?: null, 'total_bytes' => $totalBytes ?: null,
        'free_pct' => ($freeBytes && $totalBytes) ? round($freeBytes * 100 / $totalBytes, 1) : null];
    echo json_encode([
        'success' => true,
        'flags' => ['settings' => pcV2Enabled('settings'), 'catalog' => pcV2Enabled('catalog'),
            'orders' => pcV2Enabled('orders'), 'payments' => pcV2Enabled('payments'),
            'cutover' => in_array(strtolower(trim((string)(getenv('PC_V2_CUTOVER') ?: ''))), ['1', 'true', 'on', 'yes'], true),
            'db_mode' => $GLOBALS['dbMode'] ?? 'json'],
        'v1' => $v1,
        'v2' => $v2,
        'ops' => $ops,
        'equal' => [
            'orders' => isset($v2['orders']) && $v2['orders']['count'] === $v1['orders']['count'] && $eq($v2['orders']['total_sum'], $v1['orders']['total_sum']),
            'products' => isset($v2['products']) && $v2['products']['count'] === $v1['products']['count'],
            'payments' => isset($v2['payments']) && $v2['payments']['count'] === $v1['payments']['count'] && $eq($v2['payments']['amount_sum'], $v1['payments']['amount_sum']),
        ],
    ]);
    exit;
}

// ---------------------------------------------------------------------------
// Server-side payment drafts (PII stays off the browser and out of payment meta)
// ---------------------------------------------------------------------------
if ($path === '/api/payment-drafts' && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'payment_draft', 60, 60)) exit;
    [$rawBody, $bodyError] = readLimitedBody(262144);
    if ($bodyError) { pcSendBodyError($bodyError); exit; }
    $payload = ($rawBody !== null && $rawBody !== '') ? json_decode($rawBody, true) : [];
    if (!is_array($payload)) { pcSendApiError('INVALID_JSON', 'Invalid payment draft payload.', 400); exit; }
    $orderData = (isset($payload['order']) && is_array($payload['order'])) ? $payload['order'] : $payload;
    if (!is_array($orderData) || empty($orderData)) {
        pcSendApiError('INVALID_REQUEST', 'A valid order draft is required.', 400);
        exit;
    }
    $orderData['attribution'] = pcNormalizeAdAttribution($orderData['attribution'] ?? []);
    $metaPixelEventId = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($orderData['metaPixelEventId'] ?? ($orderData['attribution']['metaPixelEventId'] ?? '')));
    if ($metaPixelEventId !== '') $orderData['attribution']['metaPixelEventId'] = substr($metaPixelEventId, 0, 100);
    $draft = pcCreatePaymentDraft($pdo, $dataDir, $orderData);
    echo json_encode([
        'success' => true, 'draft_id' => $draft['id'], 'draft_token' => $draft['token'],
        'expires_at' => $draft['expires_at']
    ]);
    exit;
}

if ($path === '/api/payment-drafts' && $method === 'GET') {
    requireAdmin($baseDir);
    $drafts = pcActivePaymentDraftSummaries($pdo, $dataDir);
    echo json_encode(['success' => true, 'count' => count($drafts), 'drafts' => $drafts, 'payment_drafts' => $drafts]);
    exit;
}

if (preg_match('#^/api/payment-drafts/([^/]+)$#', $path, $draftMatch)) {
    $draftId = strtoupper(urldecode($draftMatch[1]));
    $draftToken = pcRequestPaymentDraftToken();
    if ($method === 'GET') {
        if (!pcRateLimit($dataDir, 'lookup', 120, 60)) exit;
        $draft = pcReadPaymentDraft($pdo, $dataDir, $draftId, $draftToken);
        if (!$draft) {
            pcSendApiError('PAYMENT_DRAFT_INVALID', 'The payment draft is missing, expired or invalid.', $draftToken === '' ? 401 : 404);
            exit;
        }
        echo json_encode(['success' => true, 'order' => $draft['data'], 'expires_at' => $draft['expires_at']]);
        exit;
    }
    if ($method === 'DELETE') {
        if (!pcRateLimit($dataDir, 'payment_draft', 60, 60)) exit;
        if ($draftToken !== '') {
            $draft = pcReadPaymentDraft($pdo, $dataDir, $draftId, $draftToken);
        } elseif (isAdminAuthorized($baseDir)) {
            $draft = pcFindPaymentDraft($pdo, $dataDir, $draftId);
            if ($draft && !pcPaymentDraftUsable($draft)) $draft = null;
        } else {
            $draft = null;
        }
        if (!$draft) {
            pcSendApiError('PAYMENT_DRAFT_INVALID', 'The payment draft is missing, expired or invalid.', 401);
            exit;
        }
        pcConsumePaymentDraft($pdo, $dataDir, $draftId);
        echo json_encode(['success' => true, 'deleted' => true]);
        exit;
    }
}

// ---------------------------------------------------------------------------
// Poricroma Pay: storefront config, admin settings, ledger and gateway callbacks
// ---------------------------------------------------------------------------
$paymentsFile = $dataDir . '/payments.json';
$payOrdersFile = $dataDir . '/orders.json';

if ($path === '/api/payments/config' && $method === 'GET') {
    echo json_encode(['success' => true, 'config' => pcPayPublic(pcPaySettings($pdo, $dataDir))]);
    exit;
}

if ($path === '/api/payment-settings') {
    if ($method === 'GET') {
        requireAdmin($baseDir);
        echo json_encode(['success' => true, 'settings' => pcPayMask(pcPaySettings($pdo, $dataDir))]);
        exit;
    }
    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $cfg = pcPayMerge(pcPaySettings($pdo, $dataDir), $payload);
        $urlProblems = pcGatewayConfigUrlProblems($cfg);
        if ($urlProblems) {
            pcSendApiError('INVALID_GATEWAY_URL', $urlProblems[0]['message'], 400);
            exit;
        }
        pcPaySaveSettings($pdo, $dataDir, $cfg);
        echo json_encode(['success' => true, 'settings' => pcPayMask($cfg)]);
        exit;
    }
}

if ($path === '/api/email-settings') {
    if ($method === 'GET') {
        requireAdmin($baseDir);
        echo json_encode(['success' => true, 'settings' => pcEmailMask(pcEmailSettings($pdo, $dataDir))]);
        exit;
    }
    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $cfg = pcEmailMerge(pcEmailSettings($pdo, $dataDir), $payload);
        pcEmailSaveSettings($pdo, $dataDir, $cfg);
        echo json_encode(['success' => true, 'settings' => pcEmailMask($cfg)]);
        exit;
    }
}

if ($path === '/api/payments/stats' && $method === 'GET') {
    requireAdmin($baseDir);
    $all = pcPayLoad($pdo, $paymentsFile, 'payments');
    $stats = ['total' => count($all), 'pending' => 0, 'paid' => 0, 'rejected' => 0, 'collected' => 0, 'today_count' => 0, 'today_total' => 0];
    foreach ($all as $p) {
        $status = $p['status'] ?? '';
        if (in_array($status, ['pending_verification', 'pending', 'awaiting_details', 'amount_mismatch'], true)) $stats['pending']++;
        if ($status === 'paid') {
            $stats['paid']++;
            $stats['collected'] += (float)($p['amount'] ?? 0);
            if (substr((string)($p['verified_at'] ?? ''), 0, 10) === date('Y-m-d')) {
                $stats['today_count']++;
                $stats['today_total'] += (float)($p['amount'] ?? 0);
            }
        }
        if (in_array($status, ['rejected', 'failed'], true)) $stats['rejected']++;
    }
    $stats['collected'] = round($stats['collected'], 2);
    $stats['today_total'] = round($stats['today_total'], 2);
    echo json_encode(['success' => true, 'stats' => $stats]);
    exit;
}

if ($path === '/api/payments' && $method === 'GET') {
    requireAdmin($baseDir);
    $all = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orderFilter = strtoupper(trim($_GET['order'] ?? ''));
    $statusFilter = strtolower(trim($_GET['status'] ?? ''));
    $methodFilter = trim($_GET['method'] ?? '');
    if ($orderFilter) $all = array_values(array_filter($all, function($p) use ($orderFilter) { return strtoupper((string)($p['order_id'] ?? '')) === $orderFilter; }));
    if ($statusFilter) $all = array_values(array_filter($all, function($p) use ($statusFilter) { return strtolower((string)($p['status'] ?? '')) === $statusFilter; }));
    if ($methodFilter) {
        $wanted = pcPayMethod($methodFilter);
        $all = array_values(array_filter($all, function($p) use ($wanted) { return ($p['method'] ?? '') === $wanted; }));
    }
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));
    $all = array_slice($all, 0, $limit);
    echo json_encode(['success' => true, 'count' => count($all), 'payments' => $all]);
    exit;
}

if ($path === '/api/payments/initiate' && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'payment_write', 60, 60)) exit;
    [$rawBody, $payloadError] = readLimitedBody(262144);
    $payload = (!$payloadError && $rawBody !== '') ? json_decode($rawBody, true) : [];
    if ($payloadError || !is_array($payload)) { pcSendBodyError($payloadError); exit; }
    $draft = null;
    $draftId = trim((string)($payload['draft_id'] ?? ($payload['draftId'] ?? '')));
    $draftToken = trim((string)($payload['draft_token'] ?? ($payload['draftToken'] ?? '')));
    if ($draftId !== '' || $draftToken !== '') {
        if ($draftId === '' || $draftToken === '') {
            pcSendApiError('PAYMENT_DRAFT_INVALID', 'Both draft id and draft token are required.', 401);
            exit;
        }
        $draft = pcReadPaymentDraft($pdo, $dataDir, $draftId, $draftToken);
        if (!$draft) {
            pcSendApiError('PAYMENT_DRAFT_INVALID', 'The payment draft is missing, expired or invalid.', 401);
            exit;
        }
        $orderData = $draft['data'];
    } else {
        $orderData = (isset($payload['order']) && is_array($payload['order'])) ? $payload['order'] : null;
    }
    $orderId = '';
    $order = null;
    $orderIndex = null;
    $pricingSnapshot = null;
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');

    if ($orderData) {
        $orderData['attribution'] = pcNormalizeAdAttribution($orderData['attribution'] ?? []);
        $metaPixelEventId = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($orderData['metaPixelEventId'] ?? ($orderData['attribution']['metaPixelEventId'] ?? '')));
        if ($metaPixelEventId !== '') $orderData['attribution']['metaPixelEventId'] = substr($metaPixelEventId, 0, 100);
        $orderId = strtoupper(trim((string)($orderData['id'] ?? ($orderData['ref'] ?? ''))));
        if ($orderId === '') {
            $orderId = 'PC-' . date('is') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $orderData['id'] = $orderId;
            $orderData['ref'] = $orderId;
        }
        if (!isAdminAuthorized($baseDir)) {
            foreach (['status', 'step', 'payment_status', 'payment_reference', 'verified_at', 'verified_by'] as $protectedKey) unset($orderData[$protectedKey]);
        }
        [$totals, $pricingError] = pcAuthoritativeOrderPricing($pdo, $dataDir, $orderData, !isAdminAuthorized($baseDir));
        if ($pricingError) {
            pcSendApiError('INVALID_ORDER_TOTALS', $pricingError, 400);
            exit;
        }
        $orderData['items'] = $totals['items'];
        $pricingSnapshot = $totals['pricing_snapshot'];
        $orderData['subtotal'] = $totals['subtotal'];
        $orderData['deliveryFee'] = $totals['deliveryFee'];
        $orderData['delivery_fee'] = $totals['deliveryFee'];
        $orderData['deliveryZone'] = $totals['deliveryZone'] ?? ($orderData['deliveryZone'] ?? '');
        $orderData['delivery_zone'] = $orderData['deliveryZone'];
        $orderData['discount'] = $totals['discount'];
        $orderData['total'] = $totals['total'];
        $orderData['freeShipping'] = $totals['freeShipping'];
        $orderData['source'] = pcNormalizeOrderSource($orderData);
        $amount = $totals['total'];
        $customer = trim((string)($orderData['customer'] ?? ''));
        $phone = trim((string)($orderData['phone'] ?? ''));
        $email = trim((string)($orderData['email'] ?? ''));
    } else {
        $orderId = strtoupper(trim((string)($payload['orderId'] ?? ($payload['order_id'] ?? ''))));
        foreach ($orders as $i => $o) {
            if (strtoupper((string)($o['id'] ?? '')) === $orderId || strtoupper((string)($o['ref'] ?? '')) === $orderId) {
                $orderIndex = $i;
                $order = $o;
                break;
            }
        }
        if ($orderIndex === null) {
            pcSendApiError('NOT_FOUND', 'Order not found. Place the order first.', 404);
            exit;
        }
        $trackingToken = pcRequestTrackingToken($payload);
        if (!isAdminAuthorized($baseDir) && !pcVerifyTrackingToken($order, $trackingToken)) {
            pcSendApiError('UNAUTHORIZED', 'Valid order tracking token required.', 401);
            exit;
        }
        $existingPayStatus = strtolower((string)($order['payment_status'] ?? ''));
        $existingOrderStatus = strtolower((string)($order['status'] ?? ''));
        if ($existingPayStatus === 'paid' || in_array($existingOrderStatus, ['cancelled', 'canceled', 'returned', 'delivered'], true)) {
            pcSendApiError('ORDER_NOT_PAYABLE', 'This order can no longer accept a new payment.', 409);
            exit;
        }
        $amount = (float)($order['total'] ?? 0);
        $customer = (string)($order['customer'] ?? '');
        $phone = (string)($order['phone'] ?? '');
        $email = (string)($order['email'] ?? '');
    }

    $method = pcPayMethod($payload['method'] ?? '');
    $gatewayMeta = ['customer' => $customer, 'phone' => $phone, 'email' => $email];
    if ($draft) $gatewayMeta['order_summary'] = pcPaymentOrderSummary($orderData);
    else $gatewayMeta['order_data'] = $orderData;
    $cfg = pcPaySettings($pdo, $dataDir);
    $methodsCfg = is_array($cfg['methods'] ?? null) ? $cfg['methods'] : [];
    $isGatewayLike = in_array($method, ['online_payment', 'zinipay', 'gateway_online', 'gateway_card', 'gateway_bkash', 'gateway_nagad', 'sandbox'], true);
    if ((array_key_exists($method, $methodsCfg) && $methodsCfg[$method] === false) || ($isGatewayLike && ($methodsCfg['online_payment'] ?? true) === false)) {
        pcSendApiError('PAYMENT_METHOD_DISABLED', 'This payment method is currently disabled.', 400);
        exit;
    }

    if ($amount <= 0) {
        pcSendApiError('INVALID_REQUEST', 'This order has no payable amount.', 400);
        exit;
    }

    $id = 'PAY-' . strtoupper(bin2hex(random_bytes(5)));
    $sessionToken = pcIssuePaymentToken(['id' => $id, 'order_id' => $orderId, 'amount' => $amount]);
    $checkoutUrl = '';
    $gatewayRef = '';
    $trxId = '';
    $sender = '';
    $receiver = '';
    $provider = 'poricroma_pay';
    $status = 'pending';
    $gatewayCfg = is_array($cfg['providers']['gateway'] ?? null) ? $cfg['providers']['gateway'] : [];
    $gatewayEnabled = !empty($gatewayCfg['api_key']) || !empty($gatewayCfg['secret']) || ($cfg['mode'] ?? 'sandbox') === 'sandbox';
    $gatewayMode = strtolower(trim((string)($cfg['gateway_mode'] ?? 'auto')));
    if (!in_array($gatewayMode, ['auto', 'manual'], true)) $gatewayMode = 'auto';
    $gatewayAuto = $gatewayEnabled && $gatewayMode === 'auto';

    if ($method === 'online_payment' || $method === 'gateway_online' || $method === 'zinipay') {
        $gwOrder = $order ?: [
            'id' => $orderId,
            'customer' => $customer,
            'phone' => $phone,
            'email' => $email,
            'total' => $amount
        ];
        $gwRes = pcPayCreateGatewayCheckout($cfg, ['id' => $id, 'amount' => $amount, 'method' => $method, '_session_token' => $sessionToken, 'meta' => $gatewayMeta], $gwOrder);
        if (!empty($gwRes['checkout_url'])) {
            $checkoutUrl = $gwRes['checkout_url'];
            $gatewayRef = $gwRes['gateway_reference'];
            $status = 'awaiting_payment';
            $provider = 'zinipay';
        } else {
            if ($gatewayAuto) {
                pcSendApiError('GATEWAY_UNAVAILABLE', 'Automatic payment is temporarily unavailable. Please try again or choose Cash on Delivery.', 502);
                exit;
            }
            $status = 'awaiting_details';
            $checkoutUrl = '/payment/index.html?token=' . urlencode($id) . '&session=' . urlencode($sessionToken);
        }
    } elseif (in_array($method, ['bkash_personal', 'nagad_personal'], true)) {
        $provider = 'personal';
        $status = 'pending_verification';
        $receiver = trim((string)($cfg['personal'][$method === 'bkash_personal' ? 'bkash' : 'nagad'] ?? ''));
        $sender = preg_replace('/\D/', '', (string)($payload['senderNumber'] ?? $payload['sender_number'] ?? ''));
        $trxId = pcNormalizeTrxId($payload['trxId'] ?? $payload['trx_id']);
        if ($receiver === '') {
            pcSendApiError('PAYMENT_CONFIG_MISSING', 'The collection number for this method is not configured yet.', 400);
            exit;
        }
        if (!preg_match('/^01[3-9]\d{8}$/', $sender)) {
            pcSendApiError('INVALID_SENDER_NUMBER', 'Enter the 11-digit bKash/Nagad sender number.', 400);
            exit;
        }
        if (strlen($trxId) < 6) {
            pcSendApiError('INVALID_TRANSACTION_ID', 'Enter the Transaction ID from your payment confirmation.', 400);
            exit;
        }
        $paymentsExisting = pcPayLoad($pdo, $paymentsFile, 'payments');
        foreach ($paymentsExisting as $existing) {
            if (($existing['provider'] ?? '') === 'personal' && ($existing['trx_id'] ?? '') === $trxId) {
                pcSendApiError('DUPLICATE_TRANSACTION', 'This Transaction ID has already been submitted.', 409);
                exit;
            }
        }
    } else {
        $gwOrder = $order ?: [
            'id' => $orderId,
            'customer' => $customer,
            'phone' => $phone,
            'email' => $email,
            'total' => $amount
        ];
        $gwRes = pcPayCreateGatewayCheckout($cfg, ['id' => $id, 'amount' => $amount, 'method' => $method, '_session_token' => $sessionToken, 'meta' => $gatewayMeta], $gwOrder);
        if (!empty($gwRes['error'])) {
            pcSendApiError('GATEWAY_CHECKOUT_FAILED', 'The payment gateway could not start checkout.', 502, true);
            exit;
        }
        $checkoutUrl = $gwRes['checkout_url'];
        $gatewayRef = $gwRes['gateway_reference'];
    }

    $now = date('c');
    $reference = $gatewayRef ?: ($trxId ?: $id);
    $payment = [
        'id' => $id, 'order_id' => $orderId, 'method' => $method, 'provider' => $provider,
        'amount' => $amount, 'currency' => 'BDT', 'status' => $status, 'trx_id' => $trxId,
        'sender_number' => $sender, 'receiver_number' => $receiver, 'gateway_reference' => $gatewayRef,
        'reference' => $reference, 'checkout_url' => $checkoutUrl,
        'note' => (strpos(strtolower($checkoutUrl), 'zinipay') !== false ? 'Redirecting to ZiniPay hosted payment portal.' : ($method === 'online_payment' ? 'Choose bKash or Nagad and submit your payment details.' : 'Awaiting payment verification from the customer.')),
        'verified_at' => '', 'verified_by' => '',
        'callback' => [],
        'meta' => [
            'customer' => $customer,
            'phone' => $phone,
            'email' => $email,
            'source' => $payload['source'] ?? 'checkout',
            'pricing_snapshot' => $pricingSnapshot,
            'require_session_token' => true,
            'session_token_hash' => hash('sha256', $sessionToken)
        ],
        'timeline' => [['status' => $status, 'title' => 'Payment initiated', 'time' => $now, 'note' => (strpos(strtolower($checkoutUrl), 'zinipay') !== false ? 'Redirecting to ZiniPay hosted payment portal.' : ($method === 'online_payment' ? 'Choose bKash or Nagad and submit your payment details.' : 'Awaiting payment verification from the customer.'))]],
        'created_at' => $now
    ];
    if ($draft) {
        $payment['meta']['draft_id'] = $draft['id'];
        $payment['meta']['draft_token_hash'] = $draft['token_hash'];
        $payment['meta']['order_summary'] = pcPaymentOrderSummary($orderData);
    } else {
        $payment['meta']['order_data'] = $orderData;
    }
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    array_unshift($payments, $payment);
    pcPaySavePayments($pdo, $paymentsFile, $payments);

    if ($orderIndex !== null) {
        $orders[$orderIndex]['payment_status'] = $status;
        $orders[$orderIndex]['payment_reference'] = $reference;
        pcPaySaveOrders($pdo, $payOrdersFile, $orders, (string)($order['id'] ?? ''));
    }

    echo json_encode([
        'success' => true, 'payment' => pcPublicPaymentView($payment, $orderIndex !== null), 'checkout_url' => $checkoutUrl,
        'amount' => $amount, 'status' => $status, 'order_id' => $orderId, 'session_token' => $sessionToken,
        'instructions' => (string)($cfg['personal']['instructions'] ?? '')
    ]);
    exit;
}

if (preg_match('#^/api/payments/([^/]+)/submit$#', $path, $submitMatch) && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'payment_write', 60, 60)) exit;
    $paymentId = strtoupper(urldecode($submitMatch[1]));
    $payload = getJsonPayload();
    $cfg = pcPaySettings($pdo, $dataDir);
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');
    $index = null;
    foreach ($payments as $i => $p) {
        if (strtoupper((string)($p['id'] ?? '')) === $paymentId || strtoupper((string)($p['reference'] ?? '')) === $paymentId) { $index = $i; break; }
    }
    if ($index === null) {
        pcSendApiError('NOT_FOUND', 'Payment not found.', 404);
        exit;
    }
    if (in_array($payments[$index]['status'] ?? '', ['paid', 'rejected'], true)) {
        pcSendApiError('CONFLICT', 'This payment is already completed.', 409);
        exit;
    }
    if (!isAdminAuthorized($baseDir) && !pcPaymentSessionOk($payments[$index], pcRequestPaymentToken($payload))) {
        pcSendApiError('PAYMENT_SESSION_INVALID', 'This payment session is invalid or expired.', 401);
        exit;
    }
    $method = pcPayMethod($payload['method'] ?? '');
    if (!in_array($method, ['bkash_personal', 'nagad_personal'], true)) {
        pcSendApiError('INVALID_REQUEST', 'Choose bKash or Nagad to continue.', 400);
        exit;
    }
    $methodsCfg = is_array($cfg['methods'] ?? null) ? $cfg['methods'] : [];
    if (!isAdminAuthorized($baseDir) && array_key_exists($method, $methodsCfg) && $methodsCfg[$method] === false) {
        pcSendApiError('PAYMENT_METHOD_DISABLED', 'This payment method is currently disabled.', 400);
        exit;
    }
    $sender = preg_replace('/\D/', '', (string)($payload['senderNumber'] ?? $payload['sender_number'] ?? ''));
    $trxId = pcNormalizeTrxId($payload['trxId'] ?? $payload['trx_id']);
    $amountRaw = $payload['amountSent'] ?? $payload['amount_sent'] ?? ($payments[$index]['amount'] ?? 0);
    if (!is_numeric($amountRaw)) {
        pcSendApiError('INVALID_AMOUNT_SENT', 'Enter a valid amount sent.', 400);
        exit;
    }
    $amountSent = (float)$amountRaw;
    $expected = (float)($payments[$index]['amount'] ?? 0);
    $receiver = trim((string)($cfg['personal'][$method === 'bkash_personal' ? 'bkash' : 'nagad'] ?? ''));
    if ($receiver === '') {
        pcSendApiError('PAYMENT_CONFIG_MISSING', 'The collection number for this method is not configured yet.', 400);
        exit;
    }
    if (!preg_match('/^01[3-9]\d{8}$/', $sender)) {
        pcSendApiError('INVALID_REQUEST', 'Enter the 11-digit number you paid from.', 400);
        exit;
    }
    if (strlen($trxId) < 6) {
        pcSendApiError('INVALID_TRANSACTION_ID', 'Enter the valid Transaction ID from your confirmation message.', 400);
        exit;
    }
    foreach ($payments as $i => $existing) {
        if ($i !== $index && ($existing['provider'] ?? '') === 'personal' && strtoupper((string)($existing['trx_id'] ?? '')) === strtoupper($trxId)) {
            pcSendApiError('DUPLICATE_TRANSACTION', 'This Transaction ID has already been submitted.', 409);
            exit;
        }
    }
    $mismatch = abs($amountSent - $expected) > 0.01;
    $status = $mismatch ? 'amount_mismatch' : 'pending_verification';
    $note = pcPayAmountNote($amountSent, $expected, $status);
    $payment = $payments[$index];
    $meta = is_array($payment['meta'] ?? null) ? $payment['meta'] : [];
    $meta = array_merge($meta, ['amount_sent' => round($amountSent, 2), 'expected_amount' => round($expected, 2), 'amount_mismatch' => $mismatch, 'submitted_method' => $method]);
    $timeline = is_array($payment['timeline'] ?? null) ? $payment['timeline'] : [];
    $timeline[] = ['status' => $status, 'title' => 'Payment details submitted', 'time' => date('c'), 'note' => $note . ' · TrxID ' . $trxId];
    $payment['method'] = $method;
    $payment['provider'] = 'personal';
    $payment['trx_id'] = $trxId;
    $payment['sender_number'] = $sender;
    $payment['receiver_number'] = $receiver;
    $payment['reference'] = $trxId;
    $payment['status'] = $status;
    $payment['note'] = $note;
    $payment['meta'] = $meta;
    $payment['timeline'] = $timeline;
    $payments[$index] = $payment;
    pcPaySavePayments($pdo, $paymentsFile, $payments);
    $label = pcPayMethodLabel($method) . ' · ' . $trxId;
    $orderId = strtoupper((string)($payment['order_id'] ?? ''));
    $orderFound = false;
    foreach ($orders as &$order) {
        if (strtoupper((string)($order['id'] ?? '')) !== $orderId) continue;
        $orderFound = true;
        $order['payment_status'] = $status;
        $order['payment_reference'] = $trxId;
        $order['payment_method'] = $label;
        break;
    }
    unset($order);
    if ($orderFound) pcPaySaveOrders($pdo, $payOrdersFile, $orders, $orderId);
    echo json_encode([
        'success' => true, 'payment' => pcPublicPaymentView($payment, $orderFound), 'mismatch' => $mismatch,
        'amount_sent' => round($amountSent, 2), 'expected_amount' => round($expected, 2),
        'collection_number' => $receiver, 'message' => $note
    ]);
    exit;
}

if (preg_match('#^/api/payments/webhook/([^/]+)$#', $path, $webhookMatch) && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'webhook', 300, 60)) exit;
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        pcSendApiError('INVALID_CALLBACK', 'Invalid callback payload.', 400);
        exit;
    }
    $cfg = pcPaySettings($pdo, $dataDir);
    $gateway = is_array($cfg['providers']['gateway'] ?? null) ? $cfg['providers']['gateway'] : [];
    $secrets = array_values(array_filter([$cfg['webhook_secret'] ?? '', $gateway['secret'] ?? '', $gateway['api_key'] ?? '']));
    $secrets = array_map('strval', $secrets);
    $signature = $_SERVER['HTTP_X_PORICROMA_SIGNATURE'] ?? $_SERVER['HTTP_X_GATEWAY_SIGNATURE'] ?? $_SERVER['HTTP_X_ZINIPAY_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? ($data['signature'] ?? null);
    $signed = $data;
    unset($signed['signature']);
    $liveMode = strtolower((string)($cfg['mode'] ?? 'sandbox')) === 'live';
    $providerRoute = strtolower((string)($webhookMatch[1] ?? ''));
    if ($providerRoute === 'sandbox' && $liveMode) {
        pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'sandbox webhook disabled in live mode', $path);
        pcSendApiError('SANDBOX_DISABLED', 'Sandbox webhook is disabled in live mode.', 403);
        exit;
    }
    $isSandboxRoute = ($providerRoute === 'sandbox' && !$liveMode);
    $isZinipayRoute = ($providerRoute === 'zinipay');
    $hmacVerified = false;
    if ($liveMode && !$isSandboxRoute && !$isZinipayRoute && !$secrets) {
        pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'callback secret not configured', $path);
        pcSendApiError('WEBHOOK_SECRET_NOT_CONFIGURED', 'Payment callback secret is not configured.', 400);
        exit;
    }
    if ($liveMode && !$isSandboxRoute && !$isZinipayRoute && !$signature) {
        pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'missing signature', $path);
        pcSendApiError('MISSING_SIGNATURE', 'Missing payment signature.', 400);
        exit;
    }
    if ($signature && $secrets) {
        $provided = strtolower((string)$signature);
        if (strpos($provided, 'sha256=') === 0) $provided = substr($provided, 7);
        $rawOk = false;
        foreach ($secrets as $secret) {
            $mac = strtolower(hash_hmac('sha256', $raw ?: '', $secret));
            $macB64 = strtolower(base64_encode(hash_hmac('sha256', $raw ?: '', $secret, true)));
            if (hash_equals($mac, $provided) || hash_equals($macB64, $provided)) { $rawOk = true; break; }
        }
        if ($rawOk || pcPayValidSig($signed, $provided, $secrets)) {
            $hmacVerified = true;
        } elseif ($liveMode && !$isSandboxRoute) {
            pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'invalid signature', $path);
            pcSendApiError('INVALID_SIGNATURE', 'Invalid payment signature.', 400);
            exit;
        }
    }

    $rawStatus = strtolower((string)($data['status'] ?? $data['result'] ?? ''));
    if (in_array($rawStatus, ['paid', 'success', 'succeeded', 'completed', 'approved', 'successful'], true)) $status = 'paid';
    elseif (in_array($rawStatus, ['failed', 'failure', 'cancel', 'cancelled', 'canceled', 'rejected', 'expired', 'declined'], true)) $status = 'failed';
    else {
        pcSendApiError('UNSUPPORTED_PAYMENT_STATUS', 'Unknown payment status.', 400);
        exit;
    }

    $identifiers = [];
    foreach (['val_id', 'invoice_id', 'payment_id', 'reference', 'gateway_reference', 'order_id', 'smsRef'] as $key) {
        $value = strtoupper(trim((string)($data[$key] ?? '')));
        if ($value !== '' && !in_array($value, $identifiers, true)) $identifiers[] = $value;
        if (!empty($data['metadata'][$key])) {
            $mval = strtoupper(trim((string)$data['metadata'][$key]));
            if ($mval !== '' && !in_array($mval, $identifiers, true)) $identifiers[] = $mval;
        }
    }
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');
    $index = null;
    foreach ($identifiers as $identified) {
        foreach ($payments as $i => $p) {
            foreach (['id', 'reference', 'gateway_reference', 'order_id'] as $key) {
                if (strtoupper((string)($p[$key] ?? '')) === $identified) { $index = $i; break 3; }
            }
        }
    }
    if ($index === null) {
        pcRecordSecurityEvent($dataDir, 'webhook_unknown_ref', 'payment reference not found', $path);
        pcSendApiError('PAYMENT_NOT_FOUND', 'Payment reference not found.', 404);
        exit;
    }
    $providerName = strtolower((string)($webhookMatch[1] ?? 'gateway'));
    $eventId = pcProviderEventId($raw, [], $data, $providerName);
    $eventsFile = $dataDir . '/provider_events.json';
    $eventLock = @fopen($dataDir . '/.provider-events.lock', 'c+');
    if ($eventLock) @flock($eventLock, LOCK_EX);
    $seenEvents = jsonRead($eventsFile, []);
    if (in_array($eventId, $seenEvents, true)) {
        if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
        echo json_encode(['success' => true, 'duplicate' => true, 'message' => 'Event already processed.']);
        exit;
    }
    [$bound, $bindError] = pcProviderResultMatchesPayment($data, $payments[$index], $status === 'paid');
    if (!$bound) {
        if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
        pcRecordSecurityEvent($dataDir, 'webhook_binding_failed', $bindError, $path, ['payment_id' => $payments[$index]['id'] ?? '']);
        pcSendApiError('PAYMENT_MISMATCH', $bindError, 400);
        exit;
    }
    if ($liveMode && !$isSandboxRoute && !$hmacVerified) {
        $valId = (string)($data['val_id'] ?? ($data['invoice_id'] ?? ($payments[$index]['gateway_reference'] ?? '')));
        $invoiceId = (string)($data['invoice_id'] ?? '');
        [$verifyData, $verifyErr] = pcPayVerifyZiniPay($cfg, $valId, $invoiceId);
        if ($verifyErr || !is_array($verifyData)) {
            if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
            pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'zinipay server verification failed', $path);
            pcSendApiError('VERIFICATION_FAILED', $verifyErr ?: 'Payment could not be verified with ZiniPay.', 400, true);
            exit;
        }
        [$vBound, $vBindErr] = pcProviderResultMatchesPayment($verifyData, $payments[$index], $status === 'paid');
        if (!$vBound) {
            if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
            pcRecordSecurityEvent($dataDir, 'webhook_binding_failed', $vBindErr, $path, ['payment_id' => $payments[$index]['id'] ?? '']);
            pcSendApiError('PAYMENT_MISMATCH', $vBindErr, 400);
            exit;
        }
        $vStatus = strtoupper((string)($verifyData['status'] ?? ''));
        if ($status === 'paid' && $vStatus !== 'COMPLETED') {
            if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
            pcSendApiError('PAYMENT_NOT_COMPLETED', 'Gateway reported status ' . ($vStatus ?: 'PENDING'), 409, true);
            exit;
        }
        $data = array_merge($data, $verifyData);
    }

    $trx = trim((string)($data['transaction_id'] ?? ($data['trx_id'] ?? '')));
    if ($trx !== '' && strtoupper($trx) !== 'N/A') $payments[$index]['trx_id'] = $trx;
    if (!empty($data['senderNumber']) || !empty($data['sender_number'])) {
        $payments[$index]['sender_number'] = (string)($data['senderNumber'] ?? $data['sender_number']);
    }
    $payments[$index]['provider'] = $providerName;
    $payments[$index]['callback'] = $data;

    $reference = (string)($data['reference'] ?? ($trx ?: ''));
    $note = (string)($data['note'] ?? 'Gateway webhook update.') . ($reference ? ' · Ref: ' . $reference : '');
    $decisionError = null;
    $decided = pcPayDecide($pdo, $paymentsFile, $payOrdersFile, $payments, $orders, $index, $status, $note, $cfg, 'webhook', $decisionError);
    if ($decisionError) {
        if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
        pcSendPaymentDecisionError($decisionError);
        exit;
    }
    if ($decided) {
        $seenEvents[] = $eventId;
        jsonWrite($eventsFile, array_slice($seenEvents, -1000));
    }
    if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
    echo json_encode(['success' => true, 'payment' => pcPublicPaymentView($payments[$index], pcPaymentOrderCommitted($orders, $payments[$index]))]);
    exit;
}

if (preg_match('#^/api/payments/([^/]+)/create_gateway_session$#', $path, $sessionMatch) && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'payment_write', 60, 60)) exit;
    $paymentId = strtoupper(urldecode($sessionMatch[1]));
    $payload = getJsonPayload();
    $cfg = pcPaySettings($pdo, $dataDir);
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');
    $index = null;
    foreach ($payments as $i => $p) {
        if (strtoupper((string)($p['id'] ?? '')) === $paymentId || strtoupper((string)($p['reference'] ?? '')) === $paymentId) { $index = $i; break; }
    }
    if ($index === null) {
        pcSendApiError('NOT_FOUND', 'Payment not found.', 404);
        exit;
    }
    $payment = $payments[$index];
    $reqSession = pcRequestPaymentToken($payload);
    if (!isAdminAuthorized($baseDir) && !pcPaymentSessionOk($payment, $reqSession)) {
        pcSendApiError('PAYMENT_SESSION_INVALID', 'This payment session is invalid or expired.', 401);
        exit;
    }
    if (in_array($payment['status'] ?? '', ['paid', 'rejected'], true)) {
        pcSendApiError('CONFLICT', 'This payment is already finalized.', 409);
        exit;
    }
    if ($reqSession !== '') $payment['_session_token'] = $reqSession;
    $order = null;
    foreach ($orders as $o) {
        if (strtoupper((string)($o['id'] ?? '')) === strtoupper((string)($payment['order_id'] ?? ''))) { $order = $o; break; }
    }
    $gwRes = pcPayCreateGatewayCheckout($cfg, $payment, $order ?: []);
    if (!empty($gwRes['error'])) {
        pcSendApiError('GATEWAY_CHECKOUT_FAILED', 'The payment gateway could not start checkout.', 502, true);
        exit;
    }
    $payments[$index]['checkout_url'] = $gwRes['checkout_url'];
    if (!empty($gwRes['gateway_reference'])) $payments[$index]['gateway_reference'] = $gwRes['gateway_reference'];
    $payments[$index]['provider'] = 'zinipay';
    pcPaySavePayments($pdo, $paymentsFile, $payments);
    echo json_encode([
        'success' => true,
        'payment_url' => $gwRes['checkout_url'],
        'checkout_url' => $gwRes['checkout_url'],
        'gateway_reference' => $gwRes['gateway_reference'],
        'payment' => pcPublicPaymentView($payments[$index])
    ]);
    exit;
}

if (preg_match('#^/api/payments/([^/]+)/verify_gateway$#', $path, $verifyMatch) && $method === 'POST') {
    $paymentId = strtoupper(urldecode($verifyMatch[1]));
    $payload = getJsonPayload();
    $cfg = pcPaySettings($pdo, $dataDir);
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');
    $index = null;
    foreach ($payments as $i => $p) {
        if (strtoupper((string)($p['id'] ?? '')) === $paymentId || strtoupper((string)($p['reference'] ?? '')) === $paymentId || strtoupper((string)($p['gateway_reference'] ?? '')) === $paymentId) {
            $index = $i; break;
        }
    }
    if ($index === null) {
        pcSendApiError('NOT_FOUND', 'Payment not found.', 404);
        exit;
    }
    $payment = $payments[$index];
    if (!isAdminAuthorized($baseDir) && !pcPaymentSessionOk($payment, pcRequestPaymentToken($payload))) {
        pcSendApiError('PAYMENT_SESSION_INVALID', 'This payment session is invalid or expired.', 401);
        exit;
    }
    if (($payment['status'] ?? '') === 'paid') {
        echo json_encode(['success' => true, 'status' => 'paid', 'payment' => pcPublicPaymentView($payment, pcPaymentOrderCommitted($orders, $payment)), 'message' => 'Payment already verified.']);
        exit;
    }

    $valId = (string)($payload['val_id'] ?? ($payload['invoice_id'] ?? ($payment['gateway_reference'] ?? '')));
    $invoiceId = (string)($payload['invoice_id'] ?? '');
    list($verifyData, $err) = pcPayVerifyZiniPay($cfg, $valId, $invoiceId);
    if ($err || !is_array($verifyData)) {
        pcSendApiError('VERIFICATION_FAILED', $err ?: 'Verification failed.', 400, true);
        exit;
    }
    [$bound, $bindError] = pcProviderResultMatchesPayment($verifyData, $payment);
    if (!$bound) {
        pcRecordSecurityEvent($dataDir, 'verify_binding_failed', $bindError, $path, ['payment_id' => $payment['id'] ?? '']);
        pcSendApiError('PAYMENT_MISMATCH', $bindError, 400);
        exit;
    }

    $vStatus = strtoupper((string)($verifyData['status'] ?? ''));
    if ($vStatus === 'COMPLETED') {
        $methodName = strtoupper((string)($verifyData['payment_method'] ?? 'online'));
        $trx = trim((string)($verifyData['transaction_id'] ?? ''));
        if ($trx === 'N/A' || $trx === '') $trx = (string)($verifyData['val_id'] ?? ($verifyData['invoice_id'] ?? ''));
        $note = "Online payment verified via ZiniPay ({$methodName}). TrxID: {$trx}";
        $payments[$index]['trx_id'] = $trx;
        $payments[$index]['sender_number'] = (string)($verifyData['senderNumber'] ?? '');
        $payments[$index]['provider'] = 'zinipay';
        $payments[$index]['callback'] = $verifyData;
        $decisionError = null;
        pcPayDecide($pdo, $paymentsFile, $payOrdersFile, $payments, $orders, $index, 'paid', $note, $cfg, 'zinipay_verify', $decisionError);
        if ($decisionError) { pcSendPaymentDecisionError($decisionError); exit; }
        echo json_encode(['success' => true, 'status' => 'paid', 'payment' => pcPublicPaymentView($payments[$index], pcPaymentOrderCommitted($orders, $payments[$index])), 'message' => $note]);
        exit;
    } elseif ($vStatus === 'FAILED') {
        $decisionError = null;
        pcPayDecide($pdo, $paymentsFile, $payOrdersFile, $payments, $orders, $index, 'rejected', 'Payment cancelled or failed on ZiniPay.', $cfg, 'zinipay_verify', $decisionError);
        if ($decisionError) { pcSendPaymentDecisionError($decisionError); exit; }
        echo json_encode(['success' => false, 'error_code' => 'PAYMENT_FAILED', 'retryable' => false,
            'status' => 'failed', 'payment' => pcPublicPaymentView($payments[$index], pcPaymentOrderCommitted($orders, $payments[$index])),
            'error' => 'Payment failed or cancelled.']);
        exit;
    } else {
        echo json_encode(['success' => true, 'status' => 'pending', 'payment' => pcPublicPaymentView($payment, false), 'message' => 'Payment is still pending on ZiniPay.']);
        exit;
    }
}

if (preg_match('#^/api/payments/([^/]+)/(verify|reject|mismatch|mismatch_less|mismatch_more)$#', $path, $actionMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    $paymentId = strtoupper(urldecode($actionMatch[1]));
    $action = $actionMatch[2];
    [$payload, $perr] = readLimitedJsonBody(512 * 1024);
    $payload = is_array($payload) ? $payload : [];
    $note = trim((string)($payload['note'] ?? ''));
    if ($note === '') {
        $note = [
            'verify' => 'Payment verified against the collection account by store admin.',
            'reject' => 'Payment rejected by store admin.',
            'mismatch' => 'Payment amount does not match the bill. Customer care will contact the customer.',
            'mismatch_less' => 'Payment received but the amount is less than the bill. Customer care will call you, or contact us on WhatsApp.',
            'mismatch_more' => 'Payment received but the amount is more than the bill. Customer care will call you, or contact us on WhatsApp.'
        ][$action];
    }
    $cfg = pcPaySettings($pdo, $dataDir);
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');
    $index = null;
    foreach ($payments as $i => $p) {
        if (strtoupper((string)($p['id'] ?? '')) === $paymentId || strtoupper((string)($p['reference'] ?? '')) === $paymentId) { $index = $i; break; }
    }
    if ($index === null) {
        pcSendApiError('NOT_FOUND', 'Payment not found.', 404);
        exit;
    }
    $targetStatus = [
        'verify' => 'paid', 'reject' => 'rejected',
        'mismatch' => 'amount_mismatch', 'mismatch_less' => 'amount_mismatch', 'mismatch_more' => 'amount_mismatch'
    ][$action];
    $decisionError = null;
    $changed = pcPayDecide($pdo, $paymentsFile, $payOrdersFile, $payments, $orders, $index, $targetStatus, $note, $cfg, 'admin', $decisionError);
    if ($decisionError) { pcSendPaymentDecisionError($decisionError); exit; }
    echo json_encode(['success' => $changed, 'payment' => $payments[$index]]);
    exit;
}

if (preg_match('#^/api/payments/([^/]+)$#', $path, $paymentMatch) && $method === 'GET') {
    if (!pcRateLimit($dataDir, 'payment_lookup', 120, 60)) exit;
    $paymentId = strtoupper(urldecode($paymentMatch[1]));
    $payments = pcPayLoad($pdo, $paymentsFile, 'payments');
    $orders = pcPayLoad($pdo, $payOrdersFile, 'orders');
    foreach ($payments as $i => $p) {
        if (strtoupper((string)($p['id'] ?? '')) === $paymentId || strtoupper((string)($p['reference'] ?? '')) === $paymentId || strtoupper((string)($p['gateway_reference'] ?? '')) === $paymentId) {
            $isAdminReq = isAdminAuthorized($baseDir);
            if (!$isAdminReq && !pcPaymentSessionOk($p, pcRequestPaymentToken())) {
                pcSendApiError('PAYMENT_SESSION_INVALID', 'This payment session is invalid or expired.', 401);
                exit;
            }
            $valId = (string)($_GET['val_id'] ?? ($_GET['invoice_id'] ?? ($p['gateway_reference'] ?? '')));
            if ((!empty($_GET['return']) || !empty($_GET['check']) || !empty($_GET['val_id'])) && !empty($valId) && ($p['status'] ?? '') !== 'paid' && ($p['status'] ?? '') !== 'rejected') {
                $cfg = pcPaySettings($pdo, $dataDir);
                list($verifyData, $err) = pcPayVerifyZiniPay($cfg, $valId);
                [$bound, $bindError] = pcProviderResultMatchesPayment($verifyData, $p);
                if (!$bound) {
                    pcRecordSecurityEvent($dataDir, 'verify_binding_failed', $bindError, $path, ['payment_id' => $p['id'] ?? '']);
                    $verifyData = null;
                }
                if (is_array($verifyData) && strtoupper((string)($verifyData['status'] ?? '')) === 'COMPLETED') {
                    $methodName = strtoupper((string)($verifyData['payment_method'] ?? 'online'));
                    $trx = trim((string)($verifyData['transaction_id'] ?? ''));
                    if ($trx === 'N/A' || $trx === '') $trx = (string)($verifyData['val_id'] ?? ($verifyData['invoice_id'] ?? ''));
                    $note = "Online payment verified via ZiniPay ({$methodName}). TrxID: {$trx}";
                    $payments[$i]['trx_id'] = $trx;
                    $payments[$i]['sender_number'] = (string)($verifyData['senderNumber'] ?? '');
                    $payments[$i]['provider'] = 'zinipay';
                    $payments[$i]['callback'] = $verifyData;
                    $decisionError = null;
                    pcPayDecide($pdo, $paymentsFile, $payOrdersFile, $payments, $orders, $i, 'paid', $note, $cfg, 'zinipay_verify', $decisionError);
                    if ($decisionError) { pcSendPaymentDecisionError($decisionError); exit; }
                    $p = $payments[$i];
                }
            }
            $visiblePayment = $isAdminReq ? $p : pcPublicPaymentView($p, pcPaymentOrderCommitted($orders, $p));
            echo json_encode(['success' => true, 'payment' => $visiblePayment]);
            exit;
        }
    }
    pcSendApiError('NOT_FOUND', 'Payment not found.', 404);
    exit;
}

// ---------------------------------------------------------------------------
// Phase 9: notification settings, outbox dispatch, receipts, courier, funnel
// ---------------------------------------------------------------------------
if ($path === '/api/notification-settings') {
    if ($method === 'GET') {
        requireAdmin($baseDir);
        echo json_encode(['success' => true, 'settings' => pcNotificationMask(pcNotificationSettings($pdo, $dataDir))]);
        exit;
    }
    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $cfg = pcNotificationMerge(pcNotificationSettings($pdo, $dataDir), $payload);
        pcNotificationSaveSettings($pdo, $dataDir, $cfg);
        pcLogAdminAction($pdo, $dataDir, 'settings.notification.update', 'settings', '/api/notification-settings', []);
        echo json_encode(['success' => true, 'settings' => pcNotificationMask($cfg)]);
        exit;
    }
}

if ($path === '/api/courier-settings') {
    if ($method === 'GET') {
        requireAdmin($baseDir);
        echo json_encode(['success' => true, 'settings' => pcCourierMask(pcCourierSettings($pdo, $dataDir))]);
        exit;
    }
    if ($method === 'POST') {
        requireAdmin($baseDir);
        [$payload, $perr] = readLimitedJsonBody(2 * 1024 * 1024);
        if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
        $cfg = pcCourierMerge(pcCourierSettings($pdo, $dataDir), $payload);
        pcCourierSaveSettings($pdo, $dataDir, $cfg);
        pcLogAdminAction($pdo, $dataDir, 'settings.courier.update', 'settings', '/api/courier-settings', []);
        echo json_encode(['success' => true, 'settings' => pcCourierMask($cfg)]);
        exit;
    }
}

if ($path === '/api/admin/outbox/dispatch' && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $result = pcOutboxDispatchBatch($pdo, $dataDir, (int)($payload['limit'] ?? 50),
        trim((string)($payload['id'] ?? '')), !empty($payload['force']));
    pcLogAdminAction($pdo, $dataDir, 'admin.outbox.dispatch', 'outbox', (string)($payload['id'] ?? ''), [
        'processed' => $result['processed'] ?? 0, 'sent' => $result['sent'] ?? 0, 'failed' => $result['failed'] ?? 0
    ]);
    echo json_encode($result);
    exit;
}

if (preg_match('#^/api/admin/outbox/([^/]+)/retry$#', $path, $outboxRetryMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    $recordId = urldecode($outboxRetryMatch[1]);
    $reminder = pcOutboxRetryRecord($pdo, $dataDir, $recordId);
    if (!$reminder) { pcSendApiError('NOT_FOUND', 'Outbox record not found', 404); exit; }
    pcLogAdminAction($pdo, $dataDir, 'admin.outbox.retry', 'outbox', $recordId, ['template' => $reminder['template'] ?? '']);
    echo json_encode(['success' => true, 'reminder' => $reminder]);
    exit;
}

if ($path === '/api/notifications/webhook' && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'webhook', 300, 60)) exit;
    $raw = (string)file_get_contents('php://input');
    $payload = json_decode($raw !== '' ? $raw : '{}', true);
    if (!is_array($payload)) { pcSendApiError('INVALID_JSON', 'Invalid webhook payload.', 400); exit; }
    $settings = pcNotificationSettings($pdo, $dataDir);
    $secret = trim((string)($settings['webhook_secret'] ?? ''));
    if ($secret !== '') {
        $signature = $_SERVER['HTTP_X_PORICROMA_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? '';
        $provided = strtolower(trim((string)$signature));
        if (strpos($provided, 'sha256=') === 0) $provided = substr($provided, 7);
        if ($provided === '') {
            pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'missing notification receipt signature', $path);
            pcSendApiError('MISSING_SIGNATURE', 'Missing webhook signature.', 400);
            exit;
        }
        if (!hash_equals(strtolower(hash_hmac('sha256', $raw, $secret)), $provided)) {
            pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'invalid notification receipt signature', $path);
            pcSendApiError('INVALID_SIGNATURE', 'Invalid webhook signature.', 400);
            exit;
        }
    }
    [$receipt, $receiptError] = pcOutboxApplyReceipt($pdo, $dataDir, $payload);
    if ($receiptError !== '') { pcSendApiError($receiptError, 'Unsupported receipt status.', 400); exit; }
    if (!$receipt) { pcSendApiError('NOT_FOUND', 'Outbox record not found.', 404); exit; }
    echo json_encode(['success' => true, 'reminder' => $receipt]);
    exit;
}

if ($path === '/api/admin/courier/board' && $method === 'GET') {
    requireAdmin($baseDir);
    echo json_encode(['success' => true] + pcCourierBoard($pdo, $dataDir));
    exit;
}

if (preg_match('#^/api/orders/([^/]+)/courier$#', $path, $courierMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $orderId = strtoupper(urldecode($courierMatch[1]));
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $index = null;
    foreach ($orders as $i => $candidate) {
        if (!is_array($candidate)) continue;
        if (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId) {
            $index = $i;
            break;
        }
    }
    if ($index === null) { pcSendApiError('ORDER_NOT_FOUND', 'Order not found.', 404); exit; }
    $order = $orders[$index];
    $currentStatus = pcNormalizeOrderStatus($order['status'] ?? 'processing');
    if (in_array($currentStatus, ['cancelled', 'returned'], true)) {
        pcSendApiError('ORDER_NOT_DISPATCHABLE', 'Cancelled or returned orders cannot be booked with a courier.', 409);
        exit;
    }
    $cfg = pcCourierSettings($pdo, $dataDir);
    $provider = pcCourierProviderKey($payload['provider'] ?? ($cfg['default_provider'] ?? 'steadfast'));
    if ($provider === '') { pcSendApiError('UNSUPPORTED_PROVIDER', 'Unsupported courier provider.', 400); exit; }
    $cod = pcNormalizeCodMeta($order['codMeta'] ?? []);
    if ($cod['awb'] !== '' && empty($payload['force'])) {
        pcSendApiError('ALREADY_BOOKED', 'This order already has a courier consignment (' . $cod['awb'] . ').', 409);
        exit;
    }
    $booking = pcCourierCreateConsignment($cfg, $provider, $order);
    if (empty($booking['success'])) {
        pcSendApiError('COURIER_BOOKING_FAILED', (string)($booking['error'] ?? 'Courier booking failed.'), 502);
        exit;
    }
    $cod['courier'] = (string)($booking['label'] ?? ($cfg['providers'][$provider]['label'] ?? $provider));
    $cod['awb'] = pcCodText((string)($booking['awb'] ?? ''), 80);
    $cod['trackingLink'] = pcCodText((string)($booking['tracking_link'] ?? ''), 500);
    if (in_array($cod['codStatus'], ['', 'pending', 'exception'], true)) $cod['codStatus'] = 'with_courier';
    $order['codMeta'] = pcNormalizeCodMeta($cod);
    $statusChanged = false;
    if ($currentStatus === 'processing') {
        $order['status'] = 'confirmed';
        $order['step'] = 1;
        $order['confirmed_at'] = gmdate('c');
        $statusChanged = true;
    }
    $timeline = is_array($order['timeline'] ?? null) ? $order['timeline'] : [];
    $timeline[] = [
        'status' => (string)($order['status'] ?? 'confirmed'),
        'step' => (int)($order['step'] ?? 0),
        'title' => 'Courier consignment booked',
        'time' => gmdate('c'),
        'note' => substr($cod['courier'] . ' · AWB ' . $cod['awb'] . (!empty($booking['mocked']) ? ' (mock)' : ''), 0, 240),
        'source' => 'courier:' . $provider
    ];
    $order['timeline'] = $timeline;
    $order['updated_at'] = gmdate('c');
    $orders[$index] = $order;
    pcSaveOrderAfterCourier($pdo, $dataDir, $orders, $order);
    if ($statusChanged) {
        $consents = pcLoadConsents($pdo, $dataDir);
        $reminders = pcLoadReminders($pdo, $dataDir);
        pcQueueOrderUpdate($consents, $reminders, $order, 'order_status', (string)$order['status'], (string)$order['step'], $dataDir, $pdo);
    }
    pcLogAdminAction($pdo, $dataDir, 'order.courier.book', 'order', (string)($order['id'] ?? $orderId), [
        'provider' => $provider, 'awb' => $cod['awb'], 'mocked' => !empty($booking['mocked'])
    ]);
    echo json_encode([
        'success' => true, 'mocked' => !empty($booking['mocked']), 'provider' => $provider,
        'awb' => $cod['awb'], 'tracking_link' => $cod['trackingLink'], 'order' => $order
    ]);
    exit;
}

if (preg_match('#^/api/orders/([^/]+)/courier/sync$#', $path, $courierSyncMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    $orderId = strtoupper(urldecode($courierSyncMatch[1]));
    $orders = pcLoadAllOrders($pdo, $dataDir);
    $found = null;
    foreach ($orders as $candidate) {
        if (!is_array($candidate)) continue;
        if (strtoupper((string)($candidate['id'] ?? '')) === $orderId || strtoupper((string)($candidate['ref'] ?? '')) === $orderId) {
            $found = $candidate;
            break;
        }
    }
    if (!$found) { pcSendApiError('ORDER_NOT_FOUND', 'Order not found.', 404); exit; }
    $cfg = pcCourierSettings($pdo, $dataDir);
    $cod = pcNormalizeCodMeta($found['codMeta'] ?? []);
    $provider = pcCourierProviderKey($cod['courier'] ?? '') ?: (string)($cfg['default_provider'] ?? 'steadfast');
    // shortcut: provider pull-sync is not wired to live courier credentials yet; mock mode reports stored state.
    $configured = pcCourierProviderConfigured($cfg, $provider);
    echo json_encode([
        'success' => true, 'mocked' => !$configured, 'provider' => $provider,
        'awb' => $cod['awb'], 'tracking_link' => $cod['trackingLink'], 'cod_status' => $cod['codStatus'],
        'synced_at' => gmdate('c'), 'order' => $found
    ]);
    exit;
}

if (preg_match('#^/api/courier/webhook/([^/]+)$#', $path, $courierHookMatch) && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'webhook', 300, 60)) exit;
    $raw = (string)file_get_contents('php://input');
    $payload = json_decode($raw !== '' ? $raw : '{}', true);
    if (!is_array($payload)) { pcSendApiError('INVALID_JSON', 'Invalid courier webhook payload.', 400); exit; }
    $provider = pcCourierProviderKey(urldecode($courierHookMatch[1]));
    if ($provider === '') { pcSendApiError('UNSUPPORTED_PROVIDER', 'Unsupported courier provider.', 400); exit; }
    $settings = pcCourierSettings($pdo, $dataDir);
    $secret = trim((string)($settings['webhook_secret'] ?? ''));
    if ($secret !== '') {
        $signature = $_SERVER['HTTP_X_PORICROMA_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? '';
        $provided = strtolower(trim((string)$signature));
        if (strpos($provided, 'sha256=') === 0) $provided = substr($provided, 7);
        if ($provided === '') {
            pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'missing courier signature', $path);
            pcSendApiError('MISSING_SIGNATURE', 'Missing courier webhook signature.', 400);
            exit;
        }
        if (!hash_equals(strtolower(hash_hmac('sha256', $raw, $secret)), $provided)) {
            pcRecordSecurityEvent($dataDir, 'webhook_rejected', 'invalid courier signature', $path);
            pcSendApiError('INVALID_SIGNATURE', 'Invalid courier webhook signature.', 400);
            exit;
        }
    }
    $explicitEvent = trim((string)($payload['event_id'] ?? ($payload['id'] ?? '')));
    $eventKey = 'courier:' . $provider . ':' . substr($explicitEvent !== '' ? $explicitEvent : hash('sha256', $raw), 0, 180);
    $eventsFile = $dataDir . '/provider_events.json';
    $eventLock = @fopen($dataDir . '/.provider-events.lock', 'c+');
    if ($eventLock) @flock($eventLock, LOCK_EX);
    $seenEvents = jsonRead($eventsFile, []);
    if (in_array($eventKey, $seenEvents, true)) {
        if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
        echo json_encode(['success' => true, 'duplicate' => true]);
        exit;
    }
    $result = pcCourierApplyEvent($pdo, $dataDir, $provider, $payload, $eventKey);
    if (empty($result['success'])) {
        if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
        pcSendApiError((string)($result['code'] ?? 'COURIER_WEBHOOK_FAILED'), (string)($result['error'] ?? 'Courier webhook failed.'), (int)($result['status'] ?? 400));
        exit;
    }
    $seenEvents[] = $eventKey;
    jsonWrite($eventsFile, array_slice($seenEvents, -1000));
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT OR IGNORE INTO provider_events (event_key, provider, payment_id, received_at) VALUES (?, ?, '', ?)");
            $stmt->execute([$eventKey, $provider, gmdate('c')]);
        } catch (Exception $e) {}
    }
    $v2db = pcV2Db($dataDir);
    if ($v2db) {
        try {
            $stmt = $v2db->prepare("INSERT OR IGNORE INTO provider_events (event_key, provider, payment_id, received_at) VALUES (?, ?, '', ?)");
            $stmt->execute([$eventKey, $provider, gmdate('c')]);
        } catch (Throwable $e) {}
    }
    if (is_resource($eventLock)) { @flock($eventLock, LOCK_UN); @fclose($eventLock); }
    echo json_encode([
        'success' => true, 'duplicate' => false, 'order' => $result['order'],
        'status_changed' => !empty($result['status_changed'])
    ]);
    exit;
}

if ($path === '/api/admin/checkout-funnel' && $method === 'GET') {
    requireAdmin($baseDir);
    $funnel = pcCheckoutFunnelData($pdo, $dataDir, (int)($_GET['days'] ?? 30));
    echo json_encode(['success' => true] + $funnel);
    exit;
}

if ($path === '/api/admin/abandoned-checkouts' && $method === 'GET') {
    requireAdmin($baseDir);
    $minutes = isset($_GET['minutes']) && $_GET['minutes'] !== '' ? (int)$_GET['minutes'] : null;
    echo json_encode(['success' => true] + pcAbandonedDraftsList($pdo, $dataDir, $minutes));
    exit;
}

if (preg_match('#^/api/admin/abandoned-checkouts/([^/]+)/remind$#', $path, $abandonedMatch) && $method === 'POST') {
    requireAdmin($baseDir);
    $draftId = urldecode($abandonedMatch[1]);
    $queued = pcCreateAbandonedReminder($pdo, $dataDir, $draftId);
    if (empty($queued['ok'])) {
        pcSendApiError((string)($queued['code'] ?? 'REMINDER_FAILED'), (string)($queued['message'] ?? 'Could not queue reminder.'), (int)($queued['status'] ?? 400));
        exit;
    }
    pcLogAdminAction($pdo, $dataDir, 'admin.abandoned_checkout.remind', 'payment_draft', strtoupper($draftId), [
        'queued' => !empty($queued['queued']), 'channel' => $queued['channel'] ?? ''
    ]);
    echo json_encode($queued);
    exit;
}

if ($path === '/api/payment-drafts/resume' && $method === 'POST') {
    if (!pcRateLimit($dataDir, 'payment_draft', 60, 60)) exit;
    [$payload, $perr] = readLimitedJsonBody(65536);
    if ($perr || !is_array($payload)) { pcSendBodyError($perr); exit; }
    $draftId = strtoupper(trim((string)($payload['id'] ?? ($payload['draft_id'] ?? ''))));
    $resumeToken = trim((string)($payload['rt'] ?? ($payload['resume_token'] ?? ($payload['token'] ?? ''))));
    $draft = pcReadPaymentDraftResume($pdo, $dataDir, $draftId, $resumeToken);
    if (!$draft) { pcSendApiError('PAYMENT_DRAFT_INVALID', 'The payment draft link is invalid or expired.', 401); exit; }
    $newToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $drafts = pcLoadPaymentDrafts($pdo, $dataDir);
    foreach ($drafts as &$candidate) {
        if (strtoupper((string)($candidate['id'] ?? '')) !== $draftId) continue;
        $candidate['token_hash'] = hash('sha256', $newToken);
        break;
    }
    unset($candidate);
    pcSavePaymentDrafts($pdo, $dataDir, $drafts);
    echo json_encode([
        'success' => true, 'draft_id' => $draftId, 'draft_token' => $newToken,
        'order' => $draft['data'], 'expires_at' => $draft['expires_at']
    ]);
    exit;
}

// Fallback for unknown /api routes
pcSendApiError('NOT_FOUND', "API route {$path} not found", 404);
