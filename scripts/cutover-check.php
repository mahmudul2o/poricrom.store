<?php
/**
 * Phase 7 go/no-go check — run ON THE SERVER before enabling PC_V2_CUTOVER:
 *   php cutover-check.php <siteRoot> [privateRoot]
 * Verifies: poricroma.db present + integrity, v1 vs v2 counts/sums equal,
 * all PC_V2_* flags + cutover present in env/.env, mirror freshness.
 * Exit 0 = GO, 1 = NO-GO (reasons listed). Read-only. CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$siteRoot = rtrim((string)($argv[1] ?? ''), '/');
$privateArg = rtrim((string)($argv[2] ?? ''), '/');
if ($siteRoot === '') { fwrite(STDERR, "usage: php cutover-check.php <siteRoot> [privateRoot]\n"); exit(1); }

$env = [];
foreach (file($siteRoot . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim($v, " \t\"'");
}
$get = function ($k) use ($env) {
    $v = getenv($k);
    return ($v === false || $v === '') ? ($env[$k] ?? '') : $v;
};
$privateRoot = $privateArg !== '' ? $privateArg : trim((string)$get('PORICROMA_PRIVATE_ROOT'), '/');
$dataDir = ($privateRoot !== '' && $privateRoot[0] === '/') ? $privateRoot . '/database' : $siteRoot . '/data';
$reasons = [];
$on = function ($v) { return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true); };

echo "== Phase 7 cutover check ==\ndata dir: $dataDir\n";
foreach (['PC_V2_SETTINGS', 'PC_V2_CATALOG', 'PC_V2_ORDERS', 'PC_V2_PAYMENTS', 'PC_V2_CUTOVER'] as $flag) {
    $ok = $on($get($flag));
    echo ($ok ? 'PASS' : 'FAIL') . " flag $flag=" . ($get($flag) ?: '(unset)') . "\n";
    if (!$ok) $reasons[] = "$flag not enabled";
}
if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "FAIL PDO sqlite driver missing\n"; $reasons[] = 'no pdo_sqlite driver';
    echo "CUTOVER: NO-GO (" . count($reasons) . " reasons)\n"; exit(1);
}
$v2File = $dataDir . '/poricroma.db';
if (!is_file($v2File)) {
    echo "FAIL poricroma.db missing (run migrate-schema-v2.php first)\n";
    echo "CUTOVER: NO-GO (1 reasons)\n"; exit(1);
}
$v2 = new PDO('sqlite:' . $v2File);
$v2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$integrity = $v2->query('PRAGMA integrity_check')->fetchColumn();
echo ($integrity === 'ok' ? 'PASS' : 'FAIL') . " poricroma.db integrity ($integrity)\n";
if ($integrity !== 'ok') $reasons[] = 'v2 integrity failed';

$v1 = null;
if (is_file($dataDir . '/orders.db')) {
    try { $v1 = new PDO('sqlite:' . $dataDir . '/orders.db'); $v1->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
    catch (Throwable $e) { $v1 = null; }
}
$cmp = function ($label, $v1sql, $v2sql) use ($v1, $v2, &$reasons) {
    $a = null; $b = null;
    if ($v1) { try { $a = $v1->query($v1sql)->fetchColumn(); } catch (Throwable $e) {} }
    try { $b = $v2->query($v2sql)->fetchColumn(); } catch (Throwable $e) {}
    $ok = $a !== null && $b !== null && abs((float)$a - (float)$b) < 0.01;
    echo ($ok ? 'PASS' : 'FAIL') . " $label v1=" . var_export($a, true) . " v2=" . var_export($b, true) . "\n";
    if (!$ok) $reasons[] = "$label differs (v1 vs v2)";
};
$cmp('orders count', 'SELECT COUNT(*) FROM orders', 'SELECT COUNT(*) FROM orders');
$cmp('orders total sum', 'SELECT COALESCE(SUM(total),0) FROM orders', 'SELECT COALESCE(SUM(total),0) FROM orders');
$cmp('payments count', 'SELECT COUNT(*) FROM payments', 'SELECT COUNT(*) FROM payments');
$cmp('payments amount sum', 'SELECT COALESCE(SUM(amount),0) FROM payments', 'SELECT COALESCE(SUM(amount),0) FROM payments');
$cmp('products count', 'SELECT COUNT(*) FROM watches', 'SELECT COUNT(*) FROM products');
$cmp('stock sum', 'SELECT COALESCE(SUM(COALESCE(stock_quantity,0)),0) FROM watches', 'SELECT COALESCE(SUM(COALESCE(stock_quantity,0)),0) FROM products');

// mirror freshness: with cutover on, mirror JSON should not be newer than poricroma.db
if ($on($get('PC_V2_CUTOVER'))) {
    $v2mtime = filemtime($v2File);
    foreach (['orders.json', 'watches.json', 'payments.json'] as $mirror) {
        $p = $dataDir . '/' . $mirror;
        if (is_file($p) && filemtime($p) > $v2mtime + 5) {
            echo "WARN mirror $mirror newer than poricroma.db (a write path may not be hooked)\n";
        }
    }
}
if (!$reasons) {
    echo "CUTOVER: GO\n";
    exit(0);
}
echo "CUTOVER: NO-GO (" . count($reasons) . " reasons: " . implode('; ', $reasons) . ")\n";
exit(1);
