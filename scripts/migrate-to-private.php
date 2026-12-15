<?php
/**
 * Phase 3 migration — copy live data/ + uploads/ into a private root OUTSIDE
 * the web roots. Run ON THE SERVER via cPanel Terminal:
 *
 *   php migrate-to-private.php <storefrontRoot> <privateRoot>            (dry-run report)
 *   php migrate-to-private.php <storefrontRoot> <privateRoot> --apply    (copy + verify)
 *
 * Example: php migrate-to-private.php ~/public_html ~/poricroma_private --apply
 *
 * What --apply does:
 *   - refuses if <privateRoot>/database already has files (never overwrites)
 *   - copies data/*          -> <privateRoot>/database/   (incl. .customer_key_secret)
 *   - copies uploads/*       -> <privateRoot>/media/      (flat legacy layout, Phase 4 reorganises)
 *   - orders.db is copied via consistent VACUUM INTO snapshot when PDO sqlite exists
 *   - verifies sha256 of every copied file + counts, writes migration-report.json
 * Afterwards (manual, see docs/PHASE3-RUNBOOK.md): symlink uploads, add
 * PORICROMA_PRIVATE_ROOT to both .env files, run UAT. Rollback = remove env line.
 * CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$srcRoot = rtrim((string)($argv[1] ?? ''), '/');
$privateRoot = rtrim((string)($argv[2] ?? ''), '/');
$apply = in_array('--apply', $argv, true);
if ($srcRoot === '' || $privateRoot === '') {
    fwrite(STDERR, "usage: php migrate-to-private.php <storefrontRoot> <privateRoot> [--apply]\n");
    exit(1);
}
if ($privateRoot[0] !== '/') { fwrite(STDERR, "privateRoot must be an absolute path\n"); exit(1); }
if (!is_dir($srcRoot . '/data')) { fwrite(STDERR, "source data dir not found: $srcRoot/data\n"); exit(1); }
if (strpos($privateRoot . '/', $srcRoot . '/') === 0) {
    fwrite(STDERR, "ABORT: private root must be OUTSIDE the storefront root\n"); exit(1);
}

function pcMigList($dir) {
    $out = [];
    if (!is_dir($dir)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim($dir, '/')) + 1));
    }
    sort($out);
    return $out;
}
function pcMigJsonCount($file) {
    if (!is_file($file)) return null;
    $d = json_decode((string)file_get_contents($file), true);
    return is_array($d) ? count($d) : null;
}

$srcData = pcMigList($srcRoot . '/data');
$srcUploads = pcMigList($srcRoot . '/uploads');
$destDbDir = $privateRoot . '/database';
$existingDest = pcMigList($destDbDir);
$dbPresent = (bool)array_filter($srcData, function ($r) { return preg_match('#(^|/)orders\.db(-wal|-shm)?$#', $r); });

echo "== Poricroma Phase 3 migration ==\n";
echo "mode: " . ($apply ? 'APPLY (copy + verify)' : 'DRY-RUN (no changes)') . "\n";
echo "source: $srcRoot (data files=" . count($srcData) . ", uploads files=" . count($srcUploads) . ")\n";
echo "dest:   $privateRoot (database existing files=" . count($existingDest) . ")\n";
echo "orders.db present: " . ($dbPresent ? 'yes' : 'no') . " | .customer_key_secret: "
    . (is_file($srcRoot . '/data/.customer_key_secret') ? 'yes' : 'no') . "\n";
echo "counts: orders=" . var_export(pcMigJsonCount($srcRoot . '/data/orders.json'), true)
    . " watches=" . var_export(pcMigJsonCount($srcRoot . '/data/watches.json'), true)
    . " payments=" . var_export(pcMigJsonCount($srcRoot . '/data/payments.json'), true) . "\n";
foreach (['database', 'media'] as $d) {
    @mkdir($privateRoot . '/' . $d, 0750, true);
}
if (!$apply) {
    echo "\nDry-run only. Re-run with --apply to copy.\n";
    echo "After apply, add to BOTH .env files:\nPORICROMA_PRIVATE_ROOT=$privateRoot\n";
    exit(0);
}
if (count($existingDest) > 0) {
    fwrite(STDERR, "ABORT: $destDbDir already contains files — refusing to overwrite an existing private dir.\n");
    exit(1);
}

// copy uploads -> media (flat), then data -> database (db snapshot separately)
$copied = 0; $failed = [];
foreach ($srcUploads as $rel) {
    $target = $privateRoot . '/media/' . $rel;
    @mkdir(dirname($target), 0750, true);
    if (@copy($srcRoot . '/uploads/' . $rel, $target)) $copied++; else $failed[] = 'uploads/' . $rel;
}
foreach ($srcData as $rel) {
    if (preg_match('#(^|/)orders\.db(-wal|-shm)?$#', $rel)) continue;
    $target = $destDbDir . '/' . $rel;
    @mkdir(dirname($target), 0750, true);
    if (@copy($srcRoot . '/data/' . $rel, $target)) $copied++; else $failed[] = 'data/' . $rel;
}
// consistent DB snapshot
$dbMode = 'none';
$srcDb = $srcRoot . '/data/orders.db';
if (is_file($srcDb)) {
    $targetDb = $destDbDir . '/orders.db';
    if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        try {
            $pdo = new PDO('sqlite:' . $srcDb);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('VACUUM INTO ' . $pdo->quote($targetDb));
            $dbMode = 'vacuum-into';
        } catch (Throwable $e) { $failed[] = 'orders.db snapshot: ' . $e->getMessage(); }
    }
    if ($dbMode === 'none' && is_file($targetDb) === false) {
        if (@copy($srcDb, $targetDb)) { $dbMode = 'file-copy (WAL risk — verify immediately)'; $copied++; }
        else $failed[] = 'orders.db';
    }
    if ($dbMode !== 'none') $copied++;
}

// verify: hashes for copied trees (excluding snapshot db), counts for db/json
$mismatches = [];
foreach ($srcUploads as $rel) {
    $a = $srcRoot . '/uploads/' . $rel; $b = $privateRoot . '/media/' . $rel;
    if (!is_file($b) || hash_file('sha256', $a) !== hash_file('sha256', $b)) $mismatches[] = 'uploads/' . $rel;
}
foreach ($srcData as $rel) {
    if (preg_match('#(^|/)orders\.db(-wal|-shm)?$#', $rel)) continue;
    $a = $srcRoot . '/data/' . $rel; $b = $destDbDir . '/' . $rel;
    if (!is_file($b) || hash_file('sha256', $a) !== hash_file('sha256', $b)) $mismatches[] = 'data/' . $rel;
}
$integrity = null;
if ($dbMode === 'vacuum-into' && class_exists('PDO')) {
    try {
        $pdo = new PDO('sqlite:' . $destDbDir . '/orders.db');
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
    } catch (Throwable $e) { $integrity = 'error: ' . $e->getMessage(); }
}
$report = [
    'applied_at' => gmdate('c'),
    'source_root' => $srcRoot,
    'private_root' => $privateRoot,
    'db_mode' => $dbMode,
    'copied_files' => $copied,
    'failed' => $failed,
    'hash_mismatches' => $mismatches,
    'sqlite_integrity' => $integrity,
    'counts' => [
        'orders' => pcMigJsonCount($destDbDir . '/orders.json'),
        'watches' => pcMigJsonCount($destDbDir . '/watches.json'),
        'payments' => pcMigJsonCount($destDbDir . '/payments.json'),
        'uploads_files' => count(pcMigList($privateRoot . '/media')),
        'data_files' => count(pcMigList($destDbDir)),
    ],
];
@file_put_contents($privateRoot . '/migration-report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "copied=$copied failed=" . count($failed) . " hash_mismatches=" . count($mismatches)
    . " db_mode=$dbMode integrity=" . var_export($integrity, true) . "\n";
foreach ($failed as $f) echo "FAILED: $f\n";
foreach ($mismatches as $m) echo "MISMATCH: $m\n";
if ($failed || $mismatches || ($integrity !== null && $integrity !== 'ok')) {
    fwrite(STDERR, "MIGRATION VERIFY: FAIL (report: $privateRoot/migration-report.json) — do NOT flip env yet.\n");
    exit(1);
}
echo "MIGRATION VERIFY: PASS\n";
echo "Next (docs/PHASE3-RUNBOOK.md): symlink uploads, add PORICROMA_PRIVATE_ROOT=$privateRoot to both .env files, UAT.\n";
