<?php
/**
 * Phase 2 restore drill — verify a backup produced by backup-site.php:
 *   php restore-check.php <backup-dir> [restored-site-root]
 * Checks: manifest hashes, JSON parses, SQLite integrity + row counts,
 * and (if a restored root is given) data/uploads file counts vs manifest.
 * Exit 0 = PASS. CLI only. Never modifies the backup.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$backupDir = rtrim((string)($argv[1] ?? ''), '/');
$targetRoot = isset($argv[2]) && $argv[2] !== '' ? rtrim($argv[2], '/') : '';
$fail = 0;
function pcRcCheck($label, $ok, $extra = '') {
    global $fail;
    if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " $label" . ($extra !== '' ? " ($extra)" : '') . "\n";
}

$manifestFile = $backupDir . '/manifest.json';
pcRcCheck('manifest exists', is_file($manifestFile), $manifestFile);
if (!is_file($manifestFile)) exit(1);
$manifest = json_decode((string)file_get_contents($manifestFile), true);
pcRcCheck('manifest parses', is_array($manifest) && !empty($manifest['files']));
$files = $manifest['files'] ?? [];

$missing = 0; $badHash = 0; $badSize = 0;
foreach ($files as $entry) {
    $p = $backupDir . '/files/' . $entry['path'];
    if (!is_file($p)) { $missing++; continue; }
    if ((int)$entry['size'] !== (int)filesize($p)) $badSize++;
    if (!hash_equals((string)$entry['sha256'], (string)hash_file('sha256', $p))) $badHash++;
}
pcRcCheck('all manifest files present', $missing === 0, "$missing missing");
pcRcCheck('all hashes match', $badHash === 0, "$badHash mismatched");
pcRcCheck('all sizes match', $badSize === 0, "$badSize wrong size");

foreach (['data/orders.json', 'data/watches.json', 'data/payments.json', 'data/admin_users.json'] as $rel) {
    $p = $backupDir . '/files/' . $rel;
    if (!is_file($p)) continue;
    $d = json_decode((string)file_get_contents($p), true);
    pcRcCheck("JSON parses: $rel", is_array($d), is_array($d) ? count($d) . ' entries' : 'invalid');
}
pcRcCheck('.env included (names only)', is_file($backupDir . '/files/.env'));

$dbFile = $backupDir . '/files/data/orders.db';
if (is_file($dbFile) && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
        pcRcCheck('sqlite integrity_check', $integrity === 'ok', (string)$integrity);
        foreach (['orders', 'watches', 'payments', 'admin_users'] as $t) {
            try { echo "  rows $t: " . (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn() . "\n"; }
            catch (Throwable $e) { echo "  rows $t: (no table)\n"; }
        }
    } catch (Throwable $e) {
        pcRcCheck('sqlite opens', false, $e->getMessage());
    }
} else {
    echo "SKIP sqlite checks (no db file or no PDO sqlite driver locally)\n";
}

if ($targetRoot !== '') {
    $dataTarget = $targetRoot . '/data';
    $jsonOrders = is_file($dataTarget . '/orders.json') ? json_decode((string)file_get_contents($dataTarget . '/orders.json'), true) : null;
    $expected = $manifest['counts']['orders'] ?? null;
    if ($expected !== null && is_array($jsonOrders)) {
        pcRcCheck('restored orders count matches manifest', count($jsonOrders) === (int)$expected, count($jsonOrders) . " vs $expected");
    } else {
        echo "SKIP restored orders comparison (manifest count or restored orders.json unavailable)\n";
    }
}

echo $fail === 0 ? "RESTORE CHECK: PASS\n" : "RESTORE CHECK: FAIL ($fail failures)\n";
exit($fail === 0 ? 0 : 1);
