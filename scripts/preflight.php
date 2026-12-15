<?php
/**
 * Phase 2 server preflight — run ONCE on the production server (and preview):
 *   php preflight.php [/path/to/site/root]
 * Reports counts/sizes, DB mode, orphan uploads, open_basedir + symlink
 * capability for the Phase 3 private-dir move. Prints key NAMES only (no values).
 * Read-only except two temp files it creates and immediately deletes.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

function pcPreLocateRoot($arg) {
    $candidates = [];
    if ($arg) $candidates[] = $arg;
    $env = trim((string)(getenv('PORICROMA_STOREFRONT_ROOT') ?: ''));
    if ($env !== '') $candidates[] = $env;
    $candidates[] = __DIR__; $candidates[] = dirname(__DIR__); $candidates[] = getcwd();
    foreach ($candidates as $c) {
        $c = rtrim((string)$c, '/');
        if ($c !== '' && (is_file("$c/.env") || is_dir("$c/data"))) return $c;
    }
    return $arg ? rtrim($arg, '/') : getcwd();
}
function pcPreCount($dir) {
    $n = 0; $size = 0;
    if (!is_dir($dir)) return [0, 0];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { if ($f->isFile()) { $n++; $size += $f->getSize(); } }
    return [$n, $size];
}
function pcPreJsonCount($file) {
    if (!is_file($file)) return null;
    $d = json_decode((string)file_get_contents($file), true);
    return is_array($d) ? count($d) : null;
}

$root = pcPreLocateRoot($argv[1] ?? '');
// Phase 3: honor PORICROMA_PRIVATE_ROOT (env or site .env)
$privateRoot = rtrim((string)(getenv('PORICROMA_PRIVATE_ROOT') ?: ''), '/');
if ($privateRoot === '' && is_file($root . '/.env')) {
    foreach (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if (strpos($line, 'PORICROMA_PRIVATE_ROOT=') === 0) {
            $privateRoot = rtrim(trim(substr($line, strlen('PORICROMA_PRIVATE_ROOT=')), " \t\"'"), '/');
            break;
        }
    }
}
if ($privateRoot === '' || $privateRoot[0] !== '/') $privateRoot = '';
$dataDir = $privateRoot !== '' ? $privateRoot . '/database' : $root . '/data';
$uploadDir = $privateRoot !== '' ? $privateRoot . '/media' : $root . '/uploads';
echo "== Poricroma preflight ==\n";
echo "site root: $root\n";
echo "data mode: " . ($privateRoot !== '' ? "private ($privateRoot)" : 'legacy in-tree') . "\n";
echo "data dir: $dataDir\nuploads dir: $uploadDir\n";
echo "PHP: " . PHP_VERSION . "\n";
echo "PDO sqlite driver: " . (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true) ? 'yes' : 'NO (JSON fallback mode)') . "\n";
echo "open_basedir: " . (ini_get('open_basedir') ?: '(none)') . "\n";

foreach (['data' => $dataDir, 'uploads' => $uploadDir] as $label => $dir) {
    [$n, $size] = pcPreCount($dir);
    echo "$label/: $n files, " . number_format($size) . " bytes\n";
}
echo "orders.json count: " . var_export(pcPreJsonCount($dataDir . '/orders.json'), true) . "\n";
echo "watches.json count: " . var_export(pcPreJsonCount($dataDir . '/watches.json'), true) . "\n";
echo "payments.json count: " . var_export(pcPreJsonCount($dataDir . '/payments.json'), true) . "\n";
echo "admin_users.json exists: " . (is_file($dataDir . '/admin_users.json') ? 'yes' : 'no') . "\n";
echo ".customer_key_secret exists: " . (is_file($dataDir . '/.customer_key_secret') ? 'yes' : 'no') . "\n";
$dbFile = $dataDir . '/orders.db';
if (is_file($dbFile) && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $counts = [];
        foreach (['orders', 'watches', 'payments', 'admin_users'] as $t) {
            try { $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(); }
            catch (Throwable $e) { $counts[$t] = 'no-table'; }
        }
        echo "sqlite orders.db rows: " . json_encode($counts) . "\n";
        echo "sqlite integrity: " . $pdo->query('PRAGMA integrity_check')->fetchColumn() . "\n";
    } catch (Throwable $e) { echo "sqlite error: " . $e->getMessage() . "\n"; }
} else {
    echo "sqlite orders.db: " . (is_file($dbFile) ? 'file exists (no PDO driver to read)' : 'absent') . "\n";
}

// .env key names only
$envFile = $root . '/.env';
if (is_file($envFile)) {
    $keys = [];
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        $keys[] = trim(explode('=', $line, 2)[0]);
    }
    echo ".env keys present: " . implode(', ', $keys) . "\n";
} else { echo ".env: MISSING\n"; }

// orphan uploads: files in uploads/ not referenced by catalog JSON
$referenced = [];
$watches = json_decode((string)@file_get_contents($dataDir . '/watches.json'), true) ?: [];
$walk = function ($v) use (&$walk, &$referenced) {
    if (is_string($v) && strpos($v, '/uploads/') === 0) $referenced[substr($v, strlen('/uploads/'))] = true;
    if (is_array($v)) foreach ($v as $item) $walk($item);
};
$walk($watches);
$orphans = [];
if (is_dir($uploadDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($uploadDir) + 1));
        if (!isset($referenced[$rel]) && $rel !== '.htaccess' && $rel !== '.gitkeep') $orphans[] = $rel;
    }
}
echo "orphan uploads (not in watches.json): " . count($orphans) . "\n";
foreach (array_slice($orphans, 0, 20) as $o) echo "  - $o\n";

// capability tests for Phase 3
$token = bin2hex(random_bytes(4));
$insideOk = @file_put_contents($dataDir . '/.preflight-' . $token, 'ok') !== false;
if ($insideOk) @unlink($dataDir . '/.preflight-' . $token);
echo "write inside data/: " . ($insideOk ? 'yes' : 'NO') . "\n";
$sibling = dirname($root) . '/.preflight-' . $token;
$siblingOk = @file_put_contents($sibling, 'ok') !== false;
if ($siblingOk) { $readBack = @file_get_contents($sibling); @unlink($sibling); }
echo "write/read sibling dir " . dirname($root) . "/: " . ($siblingOk && ($readBack ?? '') === 'ok' ? 'yes (Phase 3 private dir viable)' : 'NO — check open_basedir') . "\n";
$linkOk = false;
if (is_dir($uploadDir)) {
    $link = $dataDir . '/_preflight_link_' . $token;
    if (@symlink($uploadDir, $link)) { $linkOk = is_dir($link); @unlink($link); }
}
echo "symlink creation tested: " . ($linkOk ? 'yes' : 'no') . "\n";
echo "done.\n";
