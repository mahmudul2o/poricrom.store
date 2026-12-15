<?php
/**
 * Phase 6 migration: import v1 data (orders.db and/or JSON mirrors in the
 * data dir) into the normalized v2 schema (schema/schema-v2.sql) as
 * poricroma.db next to orders.db. Run ON THE SERVER (or any php+sqlite host):
 *
 *   php migrate-schema-v2.php <siteRoot> [privateRoot] [--rebuild]
 *
 * - Default: builds poricroma.db.tmp-<rand>, verifies, then renames into place.
 *   If poricroma.db already exists it VERIFIES only (no changes) unless --rebuild.
 * - One transaction for all inserts; verification report must PASS
 *   (counts + revenue/stock/payment sums old vs new) or nothing is replaced.
 * - Image refs rewritten per docs/SCHEMA-V2.md (seed/uploads/external).
 * Requires: PHP with pdo_sqlite. The schema file is looked up at
 *   <repo>/schema/schema-v2.sql, ./schema-v2.sql, or $SCHEMA_V2_SQL.
 * CLI only. See docs/SCHEMA-V2.md for the full mapping.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$args = array_values(array_filter($argv, function ($a, $i) { return $i > 0; }, ARRAY_FILTER_USE_BOTH));
$rebuild = in_array('--rebuild', $args, true);
$positional = array_values(array_filter($args, function ($a) { return strpos($a, '--') !== 0; }));
$siteRoot = rtrim((string)($positional[0] ?? ''), '/');
$privateArg = rtrim((string)($positional[1] ?? ''), '/');
if ($siteRoot === '') { fwrite(STDERR, "usage: php migrate-schema-v2.php <siteRoot> [privateRoot] [--rebuild]\n"); exit(1); }

// --- locate schema file ---
$schemaFile = '';
foreach (array_filter([
    getenv('SCHEMA_V2_SQL') ?: '',
    dirname(__DIR__) . '/schema/schema-v2.sql',
    __DIR__ . '/schema-v2.sql',
    getcwd() . '/schema/schema-v2.sql',
]) as $cand) {
    if (is_file($cand)) { $schemaFile = $cand; break; }
}
if ($schemaFile === '') { fwrite(STDERR, "schema-v2.sql not found (set SCHEMA_V2_SQL)\n"); exit(1); }
if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "PDO sqlite driver required on this PHP.\n"); exit(1);
}

// --- resolve data/media dirs ---
$privateRoot = '';
if ($privateArg !== '' && $privateArg[0] === '/') $privateRoot = $privateArg;
if ($privateRoot === '') {
    $envPriv = rtrim((string)(getenv('PORICROMA_PRIVATE_ROOT') ?: ''), '/');
    if ($envPriv !== '' && $envPriv[0] === '/') $privateRoot = $envPriv;
}
if ($privateRoot === '' && is_file($siteRoot . '/.env')) {
    foreach (file($siteRoot . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if (strpos($line, 'PORICROMA_PRIVATE_ROOT=') === 0) {
            $v = rtrim(trim(substr($line, strlen('PORICROMA_PRIVATE_ROOT=')), " \t\"'"), '/');
            if ($v !== '' && $v[0] === '/') $privateRoot = $v;
            break;
        }
    }
}
$dataDir = $privateRoot !== '' ? $privateRoot . '/database' : $siteRoot . '/data';
$mediaRoot = $privateRoot !== '' ? $privateRoot . '/media' : $siteRoot . '/uploads';
$destDb = $dataDir . '/poricroma.db';
if (!is_dir($dataDir)) { fwrite(STDERR, "data dir not found: $dataDir\n"); exit(1); }

function migTs($v, $fallbackNow = true) {
    $t = trim((string)($v ?? ''));
    if ($t === '') return $fallbackNow ? gmdate('c') : null;
    if (is_numeric($t)) return gmdate('c', (int)$t);
    $ts = strtotime(str_replace('Z', '+00:00', $t));
    return $ts === false ? ($fallbackNow ? gmdate('c') : null) : gmdate('c', $ts);
}
function migDateOrTs($v) {
    $t = trim((string)($v ?? ''));
    if ($t === '') return null;
    if (preg_match('#^\d{4}-\d{2}-\d{2}$#', $t)) return $t;
    return migTs($t, false);
}
function migMoney($v) { return round((float)($v ?? 0), 2); }
function migSlug($v) {
    $s = strtolower(trim((string)$v));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim((string)$s, '-');
}
function migBind($stmt, $values) {
    foreach ($values as $i => $v) {
        if ($v === null) { $stmt->bindValue($i + 1, null, PDO::PARAM_NULL); continue; }
        if (is_bool($v)) { $stmt->bindValue($i + 1, $v ? 1 : 0, PDO::PARAM_INT); continue; }
        if (is_int($v)) { $stmt->bindValue($i + 1, $v, PDO::PARAM_INT); continue; }
        $stmt->bindValue($i + 1, $v, PDO::PARAM_STR);
    }
    $stmt->execute();
}
function migMediaRef($url) {
    $t = trim((string)$url);
    if ($t === '') return [null, null];
    if (strpos($t, '/watches/images/') === 0) return ['products/seed/' . substr($t, strlen('/watches/images/')), null];
    if (strpos($t, '/uploads/') === 0) return [substr($t, strlen('/uploads/')), null];
    if (preg_match('#^(products|branding|avatars)/[A-Za-z0-9._/-]+$#', $t)) return [$t, null];
    return [null, $t];
}
function migReadJson($file, $default = []) {
    if (!is_file($file)) return $default;
    $d = json_decode((string)file_get_contents($file), true);
    return is_array($d) ? $d : $default;
}

// ---------- load v1 sources ----------
$v1db = null;
$v1DbFile = $dataDir . '/orders.db';
if (is_file($v1DbFile)) {
    try { $v1db = new PDO('sqlite:' . $v1DbFile); $v1db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
    catch (Throwable $e) { $v1db = null; }
}
function migTableRows($v1db, $table) {
    if (!$v1db) return [];
    try {
        $exists = $v1db->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $v1db->quote($table))->fetchColumn();
        if (!$exists) return [];
        return $v1db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}
function migSettingFromDb($v1db, $key) {
    if (!$v1db) return null;
    try {
        $st = $v1db->prepare("SELECT value_json FROM store_settings WHERE key = ?");
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) { $d = json_decode((string)$row['value_json'], true); return is_array($d) ? $d : null; }
    } catch (Throwable $e) {}
    return null;
}

// watches (DB preferred like pcLoadCatalogWatches, else JSON)
$srcWatches = [];
$dbWatches = migTableRows($v1db, 'watches');
if ($dbWatches) {
    foreach ($dbWatches as $row) {
        $row['category'] = json_decode((string)($row['categories_json'] ?? '[]'), true) ?: [];
        $row['specs'] = json_decode((string)($row['specs_json'] ?? '{}'), true) ?: [];
        $row['gallery'] = json_decode((string)($row['gallery_json'] ?? '[]'), true) ?: [];
        $row['variants'] = json_decode((string)($row['variants_json'] ?? '[]'), true) ?: [];
        $row['colors'] = json_decode((string)($row['colors_json'] ?? '[]'), true) ?: [];
        $srcWatches[] = $row;
    }
} else {
    $srcWatches = migReadJson($dataDir . '/watches.json', []);
}
// orders
$srcOrders = [];
$dbOrders = migTableRows($v1db, 'orders');
if ($dbOrders) {
    foreach ($dbOrders as $row) {
        $row['items'] = json_decode((string)($row['items_json'] ?? '[]'), true) ?: [];
        $row['timeline'] = json_decode((string)($row['timeline_json'] ?? '[]'), true) ?: [];
        $srcOrders[] = $row;
    }
} else {
    $srcOrders = migReadJson($dataDir . '/orders.json', []);
}
// payments
$srcPayments = [];
$dbPayments = migTableRows($v1db, 'payments');
if ($dbPayments) {
    foreach ($dbPayments as $row) {
        $row['meta'] = json_decode((string)($row['meta_json'] ?? '{}'), true) ?: [];
        $row['callback'] = json_decode((string)($row['callback_json'] ?? '{}'), true) ?: [];
        $row['timeline'] = json_decode((string)($row['timeline_json'] ?? '[]'), true) ?: [];
        $srcPayments[] = $row;
    }
} else {
    $srcPayments = migReadJson($dataDir . '/payments.json', []);
}
// settings documents
$srcSettings = [];
foreach ([
    'store_settings' => 'store_settings.json',
    'site_content' => 'site_content.json',
    'filter_config' => 'filter_config.json',
    'payment_settings' => 'payment_settings.json',
    'email_settings' => 'email_settings.json',
] as $key => $file) {
    $v = migSettingFromDb($v1db, $key);
    if ($v === null) {
        $f = migReadJson($dataDir . '/' . $file, null);
        $v = is_array($f) ? $f : null;
    }
    if (is_array($v)) $srcSettings[$key] = $v;
}
$srcCategoriesCfg = migSettingFromDb($v1db, 'categories_config');
if (!is_array($srcCategoriesCfg)) $srcCategoriesCfg = migReadJson($dataDir . '/categories_config.json', ['categories' => []]);
$srcAdmins = migTableRows($v1db, 'admin_users');
if (!$srcAdmins) {
    foreach (migReadJson($dataDir . '/admin_users.json', []) as $u) {
        if (is_array($u)) {
            $srcAdmins[] = [
                'username' => $u['username'] ?? '', 'password_hash' => $u['password_hash'] ?? '',
                'role' => $u['role'] ?? 'manager', 'permissions_json' => json_encode($u['permissions'] ?? []),
                'active' => $u['active'] ?? 1, 'must_change_password' => $u['must_change_password'] ?? 1,
                'session_version' => $u['session_version'] ?? 1, 'totp_secret' => $u['totp_secret'] ?? '',
                'totp_enabled' => $u['totp_enabled'] ?? 0, 'failed_login_count' => $u['failed_login_count'] ?? 0,
                'locked_until' => $u['locked_until'] ?? '', 'full_name' => $u['full_name'] ?? '',
                'phone' => $u['phone'] ?? '', 'avatar_url' => $u['avatar_url'] ?? '',
                'last_login' => $u['last_login'] ?? '', 'created_at' => $u['created_at'] ?? '',
                'updated_at' => $u['updated_at'] ?? '',
            ];
        }
    }
}

function migVerify($db, $srcWatches, $srcOrders, $srcPayments, $srcSettings, $srcAdmins, $mediaRoot, $siteRoot) {
    $q = function ($sql) use ($db) { try { return $db->query($sql)->fetchColumn(); } catch (Throwable $e) { return null; } };
    $srcStock = 0.0;
    foreach ($srcWatches as $w) $srcStock += (float)($w['stockQuantity'] ?? ($w['stock_quantity'] ?? 0));
    $srcRevenue = 0.0;
    foreach ($srcOrders as $o) $srcRevenue += (float)($o['total'] ?? 0);
    $srcPaySum = 0.0; $srcPayCount = 0;
    foreach ($srcPayments as $p) { $srcPaySum += (float)($p['amount'] ?? 0); $srcPayCount++; }
    $new = [
        'products' => (int)($q('SELECT COUNT(*) FROM products') ?? -1),
        'orders' => (int)($q('SELECT COUNT(*) FROM orders') ?? -1),
        'order_items' => (int)($q('SELECT COUNT(*) FROM order_items') ?? -1),
        'payments' => (int)($q('SELECT COUNT(*) FROM payments') ?? -1),
        'admin_users' => (int)($q('SELECT COUNT(*) FROM admin_users') ?? -1),
        'settings' => (int)($q('SELECT COUNT(*) FROM settings') ?? -1),
        'stock_sum' => (float)($q('SELECT COALESCE(SUM(COALESCE(stock_quantity,0)),0) FROM products') ?? -1),
        'revenue_sum' => round((float)($q('SELECT COALESCE(SUM(total),0) FROM orders') ?? -1), 2),
        'payments_sum' => round((float)($q('SELECT COALESCE(SUM(amount),0) FROM payments') ?? -1), 2),
    ];
    $srcItems = 0;
    foreach ($srcOrders as $o) $srcItems += count(is_array($o['items'] ?? null) ? $o['items'] : []);
    $equal = $new['products'] === count($srcWatches)
        && $new['orders'] === count($srcOrders)
        && $new['order_items'] === $srcItems
        && $new['payments'] === $srcPayCount
        && $new['admin_users'] === count(array_filter($srcAdmins, function ($u) { return trim((string)($u['username'] ?? '')) !== ''; }))
        && abs($new['stock_sum'] - $srcStock) < 0.01
        && abs($new['revenue_sum'] - round($srcRevenue, 2)) < 0.01
        && abs($new['payments_sum'] - round($srcPaySum, 2)) < 0.01;
    // image reference coverage
    $imgTotal = 0; $imgMapped = 0; $imgExternal = 0; $imgMissing = 0;
    $checkRef = function ($url) use (&$imgTotal, &$imgMapped, &$imgExternal, &$imgMissing, $mediaRoot, $siteRoot) {
        $t = trim((string)$url);
        if ($t === '') return;
        $imgTotal++;
        [$key, $ext] = migMediaRef($t);
        if ($key !== null) {
            $imgMapped++;
            $exists = false;
            if (strpos($key, 'products/seed/') === 0) {
                $exists = is_file($siteRoot . '/watches/images/' . substr($key, strlen('products/seed/')))
                    || is_file($mediaRoot . '/' . $key);
            } else {
                $exists = is_file($mediaRoot . '/' . $key);
            }
            if (!$exists) $imgMissing++;
        } elseif ($ext !== null) { $imgExternal++; }
    };
    foreach ($srcWatches as $w) {
        $checkRef($w['image'] ?? '');
        foreach ((is_array($w['gallery'] ?? null) ? $w['gallery'] : []) as $e) $checkRef(is_array($e) ? ($e['url'] ?? ($e['src'] ?? '')) : $e);
        foreach ((is_array($w['variants'] ?? null) ? $w['variants'] : []) as $v) {
            if (!is_array($v)) continue;
            foreach (['images', 'gallery'] as $gk) foreach ((is_array($v[$gk] ?? null) ? $v[$gk] : []) as $e) $checkRef(is_array($e) ? ($e['url'] ?? ($e['src'] ?? '')) : $e);
            if (!empty($v['image'])) $checkRef($v['image']);
        }
    }
    return ['equal' => $equal, 'new' => $new, 'images' => ['total' => $imgTotal, 'mapped' => $imgMapped, 'external' => $imgExternal, 'missing_files' => $imgMissing]];
}

// ---------- verify-only when dest exists ----------
if (is_file($destDb) && !$rebuild) {
    try {
        $db = new PDO('sqlite:' . $destDb);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $report = migVerify($db, $srcWatches, $srcOrders, $srcPayments, $srcSettings, $srcAdmins, $mediaRoot, $siteRoot);
        $ver = $db->query('SELECT MAX(version) FROM schema_version')->fetchColumn();
        echo "existing poricroma.db schema_version=$ver counts=" . json_encode($report['new']) . " images=" . json_encode($report['images']) . "\n";
        echo $report['equal'] ? "VERIFY: PASS (use --rebuild to re-import)\n" : "VERIFY: FAIL (counts/sums differ — use --rebuild after checking source)\n";
        exit($report['equal'] ? 0 : 1);
    } catch (Throwable $e) {
        fwrite(STDERR, "existing poricroma.db unreadable: " . $e->getMessage() . "\n"); exit(1);
    }
}

// ---------- build into temp DB, one transaction ----------
$tmpDb = $destDb . '.tmp-' . bin2hex(random_bytes(4));
@unlink($tmpDb);
$db = new PDO('sqlite:' . $tmpDb);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec((string)file_get_contents($schemaFile));

$now = gmdate('c');
try {
    $db->beginTransaction();

    // settings documents
    $insS = $db->prepare('INSERT INTO settings (key,value_json,updated_at) VALUES (?,?,?) ON CONFLICT(key) DO UPDATE SET value_json=excluded.value_json, updated_at=excluded.updated_at');
    foreach ($srcSettings as $k => $v) migBind($insS, [$k, json_encode($v, JSON_UNESCAPED_UNICODE), $now]);

    // categories from config first
    $insCat = $db->prepare('INSERT OR IGNORE INTO categories (id,slug,name,description,image_key,enabled,sort_order,match_type,match_value,is_brand,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $catList = is_array($srcCategoriesCfg['categories'] ?? null) ? $srcCategoriesCfg['categories'] : [];
    foreach ($catList as $cat) {
        if (!is_array($cat)) continue;
        $slug = migSlug($cat['slug'] ?? ($cat['id'] ?? ($cat['name'] ?? '')));
        if ($slug === '') continue;
        [$imgKey] = $cat['image'] ? migMediaRef($cat['image']) : [null];
        migBind($insCat, [(string)($cat['id'] ?? $slug), $slug, (string)($cat['name'] ?? $slug), (string)($cat['description'] ?? ''),
            $imgKey, !empty($cat['enabled']) ? 1 : 0, (int)($cat['order'] ?? ($cat['sort_order'] ?? 0)),
            (string)($cat['matchType'] ?? ($cat['match_type'] ?? 'brand')), (string)($cat['matchValue'] ?? ($cat['match_value'] ?? $slug)),
            !empty($cat['is_brand']) ? 1 : 0, $now, $now]);
    }
    $ensureCat = function ($db, $insCat, $name) use ($now) {
        $slug = migSlug($name);
        if ($slug === '') return null;
        $isBrandGuess = false;
        migBind($insCat, [$slug, $slug, ucwords(str_replace('-', ' ', $slug)), '', null, 1, 9999, 'category', $slug, 0, $now, $now]);
        return $slug;
    };

    // products / variants / images / links
    $insP = $db->prepare('INSERT INTO products (id,slug,brand,name,ref,series,price,original_price,cost_price,badge,badge_type,short_spec,in_stock,stock_quantity,low_stock_threshold,restock_alert_enabled,last_restocked_at,discount_type,discount_value,assurances_json,warranty_json,in_box_json,specs_json,active,sort_order,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $insV = $db->prepare('INSERT OR REPLACE INTO product_variants (product_id,id,label,color_hex,price_override,stock_quantity,in_stock,sort_order) VALUES (?,?,?,?,?,?,?,?)');
    $insI = $db->prepare('INSERT INTO product_images (product_id,variant_id,media_key,external_url,thumb_key,alt_text,width,height,sort_order,is_primary,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $insPC = $db->prepare('INSERT OR IGNORE INTO product_categories (product_id,category_id) VALUES (?,?)');
    $watchByRef = [];
    $sort = 0;
    foreach ($srcWatches as $watch) {
        if (!is_array($watch) || trim((string)($watch['id'] ?? '')) === '') continue;
        $sort++;
        $wid = (string)$watch['id'];
        foreach (['id', 'ref', 'sku'] as $rk) {
            $k = strtoupper(trim((string)($watch[$rk] ?? '')));
            if ($k !== '') $watchByRef[$k] = $watch;
        }
        $specs = is_array($watch['specs'] ?? null) ? $watch['specs'] : [];
        $assurances = $watch['assurances'] ?? ($specs['assurances'] ?? []);
        $warranty = $watch['warranty'] ?? ($specs['warranty'] ?? []);
        $inBox = $watch['inBox'] ?? ($specs['inBox'] ?? ['items' => $specs['inBoxItems'] ?? []]);
        $residual = $specs;
        foreach (['discountType', 'discountValue', 'assurances', 'warranty', 'inBox', 'inBoxItems'] as $rk) unset($residual[$rk]);
        $price = migMoney($watch['price'] ?? 0);
        $original = isset($watch['originalPrice']) ? migMoney($watch['originalPrice']) : (isset($watch['original_price']) ? migMoney($watch['original_price']) : null);
        $discType = (string)($specs['discountType'] ?? 'amount');
        $discVal = isset($specs['discountValue']) ? migMoney($specs['discountValue']) : ($original !== null && $original > $price ? round($original - $price, 2) : 0.0);
        $slug = migSlug($watch['name'] ?? ($watch['ref'] ?? $wid)) ?: migSlug($wid);
        $baseSlug = $slug; $n = 2;
        while (true) {
            $q = $db->prepare('SELECT COUNT(*) FROM products WHERE slug = ? AND id <> ?');
            $q->execute([$slug, $wid]);
            if ((int)$q->fetchColumn() === 0) break;
            $slug = $baseSlug . '-' . $n++;
        }
        $stockQ = $watch['stockQuantity'] ?? ($watch['stock_quantity'] ?? null);
        migBind($insP, [$wid, $slug, (string)($watch['brand'] ?? ''), (string)($watch['name'] ?? ''), (string)($watch['ref'] ?? ''),
            (string)($watch['series'] ?? ''), $price, $original,
            isset($watch['costPrice']) ? migMoney($watch['costPrice']) : (isset($watch['cost_price']) && $watch['cost_price'] !== null ? migMoney($watch['cost_price']) : null),
            (string)($watch['badge'] ?? ''), (string)($watch['badgeType'] ?? ($watch['badge_type'] ?? '')),
            (string)($watch['shortSpec'] ?? ($watch['short_spec'] ?? '')),
            !empty($watch['inStock'] ?? ($watch['in_stock'] ?? 1)) ? 1 : 0,
            $stockQ !== null && $stockQ !== '' ? (int)$stockQ : null,
            isset($watch['lowStockThreshold']) ? (int)$watch['lowStockThreshold'] : (isset($watch['low_stock_threshold']) && $watch['low_stock_threshold'] !== null ? (int)$watch['low_stock_threshold'] : null),
            !empty($watch['restockAlertEnabled'] ?? ($watch['restock_alert_enabled'] ?? false)) ? 1 : 0,
            !empty($watch['lastRestockedAt'] ?? ($watch['last_restocked_at'] ?? '')) ? migTs($watch['lastRestockedAt'] ?? $watch['last_restocked_at']) : null,
            $discType, $discVal,
            json_encode(is_array($assurances) ? $assurances : []), json_encode(is_array($warranty) ? $warranty : []),
            json_encode(is_array($inBox) ? $inBox : []), json_encode($residual, JSON_UNESCAPED_UNICODE),
            1, $sort, migTs($watch['created_at'] ?? ($watch['createdAt'] ?? '')), migTs($watch['updated_at'] ?? ($watch['updatedAt'] ?? ''))]);

        $vSort = 0;
        foreach ((is_array($watch['variants'] ?? null) ? $watch['variants'] : []) as $variant) {
            if (!is_array($variant)) continue;
            $vSort++;
            $vid = trim((string)($variant['id'] ?? ($variant['color'] ?? ('variant-' . $vSort))));
            if ($vid === '') continue;
            $vStock = $variant['stockQuantity'] ?? ($variant['stock_quantity'] ?? null);
            migBind($insV, [$wid, $vid, (string)($variant['color'] ?? ($variant['label'] ?? '')), $variant['hex'] ?? null,
                isset($variant['price']) && $variant['price'] !== '' && $variant['price'] !== null ? migMoney($variant['price']) : null,
                $vStock !== null && $vStock !== '' ? (int)$vStock : null,
                !empty($variant['inStock'] ?? true) ? 1 : 0, $vSort]);
        }
        $entries = [];
        $addEntry = function ($url, $variantId, $isMain) use (&$entries) {
            $url = trim((string)$url);
            if ($url === '') return;
            [$key, $ext] = migMediaRef($url);
            $dedupe = ($variantId ?? '') . '|' . ($key ?? $ext);
            foreach ($entries as $e) if ($e['dedupe'] === $dedupe) return;
            $entries[] = ['key' => $key, 'external' => $ext, 'variant' => $variantId, 'main' => $isMain, 'dedupe' => $dedupe];
        };
        $addEntry($watch['image'] ?? '', null, true);
        foreach ((is_array($watch['gallery'] ?? null) ? $watch['gallery'] : []) as $e) {
            $addEntry(is_array($e) ? ($e['url'] ?? ($e['src'] ?? ($e['path'] ?? ''))) : $e, null, false);
        }
        foreach ((is_array($watch['variants'] ?? null) ? $watch['variants'] : []) as $variant) {
            if (!is_array($variant)) continue;
            $vid = trim((string)($variant['id'] ?? ($variant['color'] ?? ''))) ?: null;
            $imgs = [];
            foreach (['images', 'gallery'] as $gk) if (is_array($variant[$gk] ?? null)) $imgs = array_merge($imgs, $variant[$gk]);
            if (!empty($variant['image'])) $imgs[] = $variant['image'];
            if (!empty($variant['imageUrl'])) $imgs[] = $variant['imageUrl'];
            foreach ($imgs as $e) $addEntry(is_array($e) ? ($e['url'] ?? ($e['src'] ?? ($e['path'] ?? ''))) : $e, $vid, false);
        }
        $iSort = 0; $hasPrimary = false;
        foreach ($entries as $e) {
            $iSort++;
            $isPrimary = ($e['main'] && !$hasPrimary) ? 1 : 0;
            if ($iSort === 1 && !$hasPrimary) { $isPrimary = 1; $hasPrimary = true; }
            migBind($insI, [$wid, $e['variant'], $e['key'], $e['external'], null, (string)($watch['name'] ?? ''), null, null, $iSort, $isPrimary, $now]);
        }
        $cats = [];
        foreach (['category', 'categories'] as $ck) {
            if (is_array($watch[$ck] ?? null)) $cats = array_merge($cats, $watch[$ck]);
            elseif (is_string($watch[$ck] ?? null) && trim((string)$watch[$ck]) !== '') $cats[] = $watch[$ck];
        }
        foreach (array_unique(array_map('strval', $cats)) as $catName) {
            $cs = $ensureCat($db, $insCat, $catName);
            if ($cs !== null) migBind($insPC, [$wid, $cs]);
        }
    }

    // coupons from store_settings document
    $insCoupon = $db->prepare('INSERT OR REPLACE INTO coupons (code,type,amount,minimum,expires_at,usage_limit,enabled,message,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $storeDoc = $srcSettings['store_settings'] ?? [];
    foreach ((is_array($storeDoc['coupons'] ?? null) ? $storeDoc['coupons'] : []) as $code => $coupon) {
        if (!is_array($coupon)) continue;
        migBind($insCoupon, [strtoupper((string)$code), (string)($coupon['type'] ?? 'flat'), migMoney($coupon['amount'] ?? ($coupon['value'] ?? 0)),
            migMoney($coupon['minimum'] ?? 0), migDateOrTs($coupon['expiresAt'] ?? ($coupon['expires_at'] ?? '')),
            (int)($coupon['usageLimit'] ?? ($coupon['usage_limit'] ?? 0)), 1, (string)($coupon['message'] ?? ''), $now, $now]);
    }
    $freeC = $storeDoc['free_delivery_coupon'] ?? null;
    if (is_array($freeC) && trim((string)($freeC['code'] ?? '')) !== '') {
        migBind($insCoupon, [strtoupper((string)$freeC['code']), 'free_delivery', 0, migMoney($freeC['minimum'] ?? 0),
            migDateOrTs($freeC['expiresAt'] ?? ($freeC['expires_at'] ?? '')), (int)($freeC['usageLimit'] ?? ($freeC['usage_limit'] ?? 0)),
            !empty($freeC['enabled']) ? 1 : 0, (string)($freeC['message'] ?? ''), $now, $now]);
    }

    // orders + items + events
    $insO = $db->prepare('INSERT INTO orders (id,ref,customer_name,phone,email,address,destination,delivery_zone,status,step,payment_status,payment_method,payment_reference,subtotal,delivery_fee,discount,total,discount_code,source,is_sample,delivery_note,expected_delivery,cod_meta_json,location_json,attribution_json,pricing_snapshot_json,warranty_meta_json,placed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $insOI = $db->prepare('INSERT INTO order_items (order_id,product_id,variant_id,product_name,variant_label,ref_snapshot,unit_price,quantity,line_total,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $insOE = $db->prepare('INSERT INTO order_events (order_id,status,step,title,note,source,created_at) VALUES (?,?,?,?,?,?,?)');
    foreach ($srcOrders as $order) {
        if (!is_array($order) || trim((string)($order['id'] ?? '')) === '') continue;
        $oid = (string)$order['id'];
        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        $subtotal = migMoney($order['subtotal'] ?? 0);
        if ($subtotal == 0.0) { foreach ($items as $it) if (is_array($it)) $subtotal += migMoney($it['price'] ?? 0) * max(1, (int)($it['quantity'] ?? 1)); $subtotal = migMoney($subtotal); }
        $pricingSnap = $order['pricingSnapshot'] ?? $order['pricing_snapshot'] ?? null;
        if ($pricingSnap === null && isset($order['pricing_snapshot_json'])) $pricingSnap = json_decode((string)$order['pricing_snapshot_json'], true);
        $created = migTs($order['created_at'] ?? ($order['placed_at'] ?? ($order['placedAt'] ?? '')));
        migBind($insO, [$oid, (string)($order['ref'] ?? $oid), (string)($order['customer'] ?? ($order['customer_name'] ?? ($order['name'] ?? ''))),
            (string)($order['phone'] ?? ''), (string)($order['email'] ?? ''), (string)($order['address'] ?? ''),
            (string)($order['destination'] ?? ''), (string)($order['delivery_zone'] ?? ($order['deliveryZone'] ?? '')),
            (string)($order['status'] ?? 'processing'), (int)($order['step'] ?? 0),
            (string)($order['payment_status'] ?? 'unpaid'), (string)($order['payment_method'] ?? ($order['paymentMethod'] ?? '')),
            (string)($order['payment_reference'] ?? ''), $subtotal,
            migMoney($order['delivery_fee'] ?? ($order['deliveryFee'] ?? 0)), migMoney($order['discount'] ?? 0), migMoney($order['total'] ?? 0),
            strtoupper(trim((string)($order['discount_code'] ?? ($order['discountCode'] ?? '')))),
            (string)($order['source'] ?? 'Website'), !empty($order['is_sample']) ? 1 : 0,
            (string)($order['delivery_note'] ?? ($order['deliveryNote'] ?? '')),
            migDateOrTs($order['expected_delivery'] ?? ($order['expectedDelivery'] ?? '')),
            json_encode(is_array($order['codMeta'] ?? null) ? $order['codMeta'] : (is_array($order['cod_meta'] ?? null) ? $order['cod_meta'] : [])),
            json_encode(is_array($order['location'] ?? null) ? $order['location'] : (isset($order['location_json']) ? (json_decode((string)$order['location_json'], true) ?: []) : [])),
            json_encode(is_array($order['attribution'] ?? null) ? $order['attribution'] : (isset($order['attribution_json']) ? (json_decode((string)$order['attribution_json'], true) ?: []) : [])),
            json_encode(is_array($pricingSnap) ? $pricingSnap : []),
            json_encode(is_array($order['warrantyMeta'] ?? null) ? $order['warrantyMeta'] : (isset($order['warranty_meta_json']) ? (json_decode((string)$order['warranty_meta_json'], true) ?: []) : [])),
            migTs($order['placed_at'] ?? ($order['placedAt'] ?? ($order['created_at'] ?? '')), false), $created,
            migTs($order['updated_at'] ?? ($order['updatedAt'] ?? ($order['created_at'] ?? '')))]);
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            $ref = strtoupper(trim((string)($it['id'] ?? ($it['watchId'] ?? ($it['ref'] ?? '')))));
            $watch = $watchByRef[$ref] ?? null;
            $pid = $watch ? (string)$watch['id'] : null;
            $vid = trim((string)($it['variantId'] ?? ($it['variant_id'] ?? ''))) ?: null;
            $vLabel = (string)($it['variantLabel'] ?? ($it['color'] ?? ($it['label'] ?? '')));
            if ($vLabel === '' && $watch && $vid) {
                foreach ((is_array($watch['variants'] ?? null) ? $watch['variants'] : []) as $wv) {
                    if (is_array($wv) && trim((string)($wv['id'] ?? '')) === $vid) { $vLabel = (string)($wv['color'] ?? ($wv['label'] ?? '')); break; }
                }
            }
            $qty = max(1, (int)($it['quantity'] ?? 1));
            $unit = migMoney($it['price'] ?? ($watch['price'] ?? 0));
            migBind($insOI, [$oid, $pid, $vid, (string)($it['name'] ?? ($watch['name'] ?? '')), $vLabel,
                (string)($it['ref'] ?? ($watch['ref'] ?? '')), $unit, $qty, migMoney($unit * $qty), $created]);
        }
        $addEv = function ($entry, $source) use ($insOE, $oid) {
            if (!is_array($entry)) return;
            migBind($insOE, [$oid, (string)($entry['status'] ?? ''), (int)($entry['step'] ?? 0),
                (string)($entry['title'] ?? ($entry['status'] ?? '')), (string)($entry['note'] ?? ($entry['message'] ?? '')),
                $source, migTs($entry['time'] ?? ($entry['created_at'] ?? ($entry['date'] ?? '')))]);
        };
        foreach ((is_array($order['timeline'] ?? null) ? $order['timeline'] : []) as $ev) $addEv($ev, 'timeline');
        foreach ((is_array($order['tracking_history'] ?? null) ? $order['tracking_history'] : []) as $ev) $addEv($ev, 'tracking_history');
    }

    // payments + events
    $insPay = $db->prepare('INSERT INTO payments (id,order_id,method,provider,amount,currency,status,trx_id,sender_number,receiver_number,gateway_reference,reference,checkout_url,note,verified_at,verified_by,callback_json,meta_json,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $insPE = $db->prepare('INSERT INTO payment_events (payment_id,status,title,note,created_at) VALUES (?,?,?,?,?)');
    foreach ($srcPayments as $p) {
        if (!is_array($p) || trim((string)($p['id'] ?? '')) === '') continue;
        // payments.order_id has no FK in v2: draft payments precede their order row.
        $oid = trim((string)($p['order_id'] ?? '')) !== '' ? (string)$p['order_id'] : null;
        migBind($insPay, [(string)$p['id'], $oid, (string)($p['method'] ?? ''), (string)($p['provider'] ?? ''),
            migMoney($p['amount'] ?? 0), (string)($p['currency'] ?? 'BDT'), (string)($p['status'] ?? 'pending_verification'),
            (string)($p['trx_id'] ?? ''), (string)($p['sender_number'] ?? ''), (string)($p['receiver_number'] ?? ''),
            (string)($p['gateway_reference'] ?? ''), (string)($p['reference'] ?? ''), (string)($p['checkout_url'] ?? ''),
            (string)($p['note'] ?? ''), isset($p['verified_at']) && trim((string)$p['verified_at']) !== '' ? migTs($p['verified_at']) : null,
            (string)($p['verified_by'] ?? ''), json_encode(is_array($p['callback'] ?? null) ? $p['callback'] : []),
            json_encode(is_array($p['meta'] ?? null) ? $p['meta'] : []),
            migTs($p['created_at'] ?? ''), migTs($p['updated_at'] ?? ($p['created_at'] ?? ''))]);
        foreach ((is_array($p['timeline'] ?? null) ? $p['timeline'] : []) as $ev) {
            if (!is_array($ev)) continue;
            migBind($insPE, [(string)$p['id'], (string)($ev['status'] ?? ''), (string)($ev['title'] ?? ($ev['status'] ?? '')),
                (string)($ev['note'] ?? ''), migTs($ev['time'] ?? ($ev['created_at'] ?? ''))]);
        }
    }

    // admin users
    $insU = $db->prepare('INSERT INTO admin_users (username,password_hash,role,permissions_json,active,must_change_password,session_version,totp_secret,totp_enabled,failed_login_count,locked_until,full_name,phone,avatar_url,last_login,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($srcAdmins as $u) {
        if (!is_array($u) || trim((string)($u['username'] ?? '')) === '') continue;
        migBind($insU, [strtolower(trim((string)$u['username'])), (string)($u['password_hash'] ?? ''),
            (($u['role'] ?? '') === 'admin') ? 'admin' : 'manager',
            (string)($u['permissions_json'] ?? json_encode($u['permissions'] ?? [])),
            !empty($u['active']) ? 1 : 0, !empty($u['must_change_password']) ? 1 : 0,
            max(1, (int)($u['session_version'] ?? 1)), (string)($u['totp_secret'] ?? ''),
            !empty($u['totp_enabled']) ? 1 : 0, (int)($u['failed_login_count'] ?? 0),
            isset($u['locked_until']) && trim((string)$u['locked_until']) !== '' ? migTs($u['locked_until']) : null,
            (string)($u['full_name'] ?? ''), (string)($u['phone'] ?? ''), (string)($u['avatar_url'] ?? ''),
            isset($u['last_login']) && trim((string)$u['last_login']) !== '' ? migTs($u['last_login']) : null,
            migTs($u['created_at'] ?? ''), migTs($u['updated_at'] ?? ($u['created_at'] ?? ''))]);
    }

    // internal tables copied where present in v1 DB
    $copyRows = function ($srcTable, $sql, $mapper) use ($db, $v1db) {
        foreach (migTableRows($v1db, $srcTable) as $row) {
            $vals = $mapper($row);
            if ($vals === null) continue;
            migBind($db->prepare($sql), $vals);
        }
    };
    $copyRows('consent_records',
        'INSERT OR IGNORE INTO consent_records (id,customer_key,channel,purpose,consented,source,consent_text,consent_version,captured_at,method,withdrawn_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
        function ($r) { return [(string)$r['id'], (string)($r['customer_key'] ?? ''), (string)($r['channel'] ?? 'whatsapp'), (string)($r['purpose'] ?? ''), (int)($r['consented'] ?? 1), (string)($r['source'] ?? ''), (string)($r['consent_text'] ?? ''), (string)($r['consent_version'] ?? ''), migTs($r['captured_at'] ?? '', false), (string)($r['method'] ?? ''), migTs($r['withdrawn_at'] ?? '', false), migTs($r['created_at'] ?? ''), migTs($r['updated_at'] ?? ($r['created_at'] ?? ''))]; });
    $copyRows('stock_alerts',
        'INSERT OR IGNORE INTO stock_alerts (id,customer_key,watch_id,variant_id,channel,status,metadata_json,fulfilled_at,created_at) VALUES (?,?,?,?,?,?,?,?,?)',
        function ($r) { return [(string)$r['id'], (string)($r['customer_key'] ?? ''), (string)($r['watch_id'] ?? ''), (string)($r['variant_id'] ?? ''), (string)($r['channel'] ?? 'whatsapp'), (string)($r['status'] ?? 'active'), (string)($r['metadata_json'] ?? '{}'), migTs($r['fulfilled_at'] ?? '', false), migTs($r['created_at'] ?? '')]; });
    $copyRows('payment_drafts',
        'INSERT OR IGNORE INTO payment_drafts (id,token_hash,data_json,status,expires_at,consumed_at,payment_id,created_at) VALUES (?,?,?,?,?,?,?,?)',
        function ($r) { return [(string)$r['id'], (string)($r['token_hash'] ?? ''), (string)($r['data_json'] ?? '{}'), (string)($r['status'] ?? 'active'), migTs($r['expires_at'] ?? '', false), migTs($r['consumed_at'] ?? '', false), (string)($r['payment_id'] ?? ''), migTs($r['created_at'] ?? '')]; });
    $copyRows('notification_outbox',
        'INSERT OR IGNORE INTO notification_outbox (id,customer_key,channel,template,context_json,dedupe_key,status,error,sent_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
        function ($r) { return [(string)$r['id'], (string)($r['customer_key'] ?? ''), (string)($r['channel'] ?? 'whatsapp'), (string)($r['template'] ?? ''), (string)($r['context_json'] ?? '{}'), (string)($r['dedupe_key'] ?? ''), (string)($r['status'] ?? 'queued'), (string)($r['error'] ?? ''), migTs($r['sent_at'] ?? '', false), migTs($r['created_at'] ?? '')]; });
    $copyRows('seo_redirects',
        'INSERT OR IGNORE INTO seo_redirects (source_path,target_path,entity_type,entity_id,created_at) VALUES (?,?,?,?,?)',
        function ($r) { return [(string)$r['source_path'], (string)($r['target_path'] ?? ''), (string)($r['entity_type'] ?? ''), (string)($r['entity_id'] ?? ''), migTs($r['created_at'] ?? '')]; });
    $copyRows('order_idempotency',
        'INSERT OR IGNORE INTO order_idempotency (key,order_id,created_at) VALUES (?,?,?)',
        function ($r) use ($db) {
            $q = $db->prepare('SELECT COUNT(*) FROM orders WHERE id = ?');
            $q->execute([(string)($r['order_id'] ?? '')]);
            return ((int)$q->fetchColumn() > 0) ? [(string)$r['key'], (string)$r['order_id'], migTs($r['created_at'] ?? '')] : null;
        });
    $copyRows('order_inventory',
        'INSERT OR IGNORE INTO inventory_ledger (order_id,items_json,status,restored_at,created_at) VALUES (?,?,?,?,?)',
        function ($r) use ($db) {
            $q = $db->prepare('SELECT COUNT(*) FROM orders WHERE id = ?');
            $q->execute([(string)($r['order_id'] ?? '')]);
            return ((int)$q->fetchColumn() > 0) ? [(string)$r['order_id'], (string)($r['items_json'] ?? '[]'), (string)($r['status'] ?? 'reserved'), migTs($r['restored_at'] ?? '', false), migTs($r['created_at'] ?? '')] : null;
        });
    $copyRows('admin_audit',
        'INSERT INTO audit_log (created_at,action,entity,entity_id,actor,detail_json) VALUES (?,?,?,?,?,?)',
        function ($r) { return [migTs($r['timestamp'] ?? ($r['created_at'] ?? '')), (string)($r['action'] ?? ''), (string)($r['entity'] ?? ''), (string)($r['entity_id'] ?? ''), (string)($r['actor'] ?? 'admin'), (string)($r['detail_json'] ?? '{}')]; });

    // JSON-only internal logs -> tables
    $insAn = $db->prepare('INSERT OR IGNORE INTO analytics_events (event_type,page,session_id,client_event_id,payload_json,created_at) VALUES (?,?,?,?,?,?)');
    foreach (migReadJson($dataDir . '/analytics_events.json', []) as $ev) {
        if (!is_array($ev)) continue;
        migBind($insAn, [(string)($ev['event_type'] ?? ($ev['eventType'] ?? ($ev['type'] ?? ''))), (string)($ev['page'] ?? ''),
            (string)($ev['session_id'] ?? ($ev['sessionId'] ?? '')), $ev['client_event_id'] ?? ($ev['clientEventId'] ?? null),
            json_encode($ev, JSON_UNESCAPED_UNICODE), migTs($ev['ts'] ?? ($ev['created_at'] ?? ($ev['timestamp'] ?? '')))]);
    }
    $insSec = $db->prepare('INSERT INTO security_events (created_at,action,reason,route,detail_json) VALUES (?,?,?,?,?)');
    foreach (migReadJson($dataDir . '/security_events.json', []) as $ev) {
        if (!is_array($ev)) continue;
        migBind($insSec, [migTs($ev['timestamp'] ?? ($ev['created_at'] ?? '')), (string)($ev['action'] ?? ''),
            (string)($ev['reason'] ?? ''), (string)($ev['route'] ?? ''), json_encode(is_array($ev['detail'] ?? null) ? $ev['detail'] : [], JSON_UNESCAPED_UNICODE)]);
    }
    $insProv = $db->prepare('INSERT OR IGNORE INTO provider_events (event_key,provider,payment_id,received_at) VALUES (?,?,?,?)');
    foreach (migReadJson($dataDir . '/provider_events.json', []) as $key) {
        if (!is_string($key) || $key === '') continue;
        $parts = explode(':', $key, 2);
        migBind($insProv, [$key, $parts[0] ?? '', null, $now]);
    }

    $db->exec("UPDATE schema_version SET applied_at = " . $db->quote($now) . " WHERE version = 2");
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    @unlink($tmpDb);
    fwrite(STDERR, "MIGRATION FAILED: " . $e->getMessage() . "\n");
    exit(1);
}

// verify temp DB, then swap into place
try {
    $report = migVerify($db, $srcWatches, $srcOrders, $srcPayments, $srcSettings, $srcAdmins, $mediaRoot, $siteRoot);
    $integrity = $db->query('PRAGMA integrity_check')->fetchColumn();
} catch (Throwable $e) {
    @unlink($tmpDb);
    fwrite(STDERR, "VERIFY ERROR: " . $e->getMessage() . "\n"); exit(1);
}
$report['applied_at'] = $now;
$report['db_integrity'] = $integrity;
$report['source'] = ['site_root' => $siteRoot, 'data_dir' => $dataDir, 'media_root' => $mediaRoot];
if (!$report['equal'] || $integrity !== 'ok') {
    @unlink($tmpDb);
    fwrite(STDERR, "MIGRATION VERIFY: FAIL counts=" . json_encode($report['new']) . " images=" . json_encode($report['images']) . " integrity=$integrity\n");
    exit(1);
}
if ($rebuild && is_file($destDb)) @unlink($destDb);
if (!@rename($tmpDb, $destDb)) { fwrite(STDERR, "FAILED to place $destDb\n"); exit(1); }
@file_put_contents($dataDir . '/schema-v2-migration-report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "MIGRATION VERIFY: PASS\n";
echo "dest: $destDb\n";
echo "counts: " . json_encode($report['new']) . "\n";
echo "images: " . json_encode($report['images']) . "\n";
echo "report: $dataDir/schema-v2-migration-report.json\n";
echo "Next: set PC_V2_* flags per domain (docs/PHASE3-RUNBOOK.md / SCHEMA-V2.md), check /api/admin/schema-diagnostics.\n";
exit(0);
