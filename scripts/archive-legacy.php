<?php
/**
 * Phase 7: archive legacy v1 data before decommissioning mirrors.
 *   php archive-legacy.php <dataDir> <archiveRoot> [--apply]
 * Default is DRY-RUN (lists files). With --apply: copies legacy files
 * (orders.db*, *.json mirrors, .customer_key_secret — everything except the
 * live v2 poricroma.db) into <archiveRoot>/legacy-<timestamp>/files/ with a
 * sha256 manifest, verifies hashes, refuses to overwrite. Originals untouched.
 * CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$dataDir = rtrim((string)($argv[1] ?? ''), '/');
$archiveRoot = rtrim((string)($argv[2] ?? ''), '/');
$apply = in_array('--apply', $argv, true);
if ($dataDir === '' || $archiveRoot === '' || !is_dir($dataDir)) {
    fwrite(STDERR, "usage: php archive-legacy.php <dataDir> <archiveRoot> [--apply]\n"); exit(1);
}

$skip = ['poricroma.db' => true, 'schema-v2-migration-report.json' => true];
$files = [];
foreach (scandir($dataDir) ?: [] as $name) {
    if ($name === '.' || $name === '..' || isset($skip[$name])) continue;
    $p = $dataDir . '/' . $name;
    if (is_file($p)) $files[] = $name;
}
sort($files);
echo ($apply ? 'APPLY' : 'DRY-RUN') . ": $dataDir -> $archiveRoot/legacy-<timestamp>/\n";
foreach ($files as $f) echo "  $f (" . filesize($dataDir . '/' . $f) . " bytes)\n";
if (!$apply) { echo "Re-run with --apply to archive.\n"; exit(0); }

$stamp = date('Ymd_His') . '-' . bin2hex(random_bytes(2));
$dest = $archiveRoot . '/legacy-' . $stamp;
if (is_dir($dest)) { fwrite(STDERR, "ABORT: $dest exists\n"); exit(1); }
@mkdir($dest . '/files', 0750, true);
$manifest = []; $failed = [];
foreach ($files as $f) {
    $target = $dest . '/files/' . $f;
    if (@copy($dataDir . '/' . $f, $target)) {
        $manifest[] = ['path' => $f, 'size' => filesize($target), 'sha256' => hash_file('sha256', $target)];
        if (hash_file('sha256', $dataDir . '/' . $f) !== hash_file('sha256', $target)) $failed[] = $f . ' (hash mismatch after copy)';
    } else {
        $failed[] = $f;
    }
}
file_put_contents($dest . '/manifest.json', json_encode([
    'archived_at' => gmdate('c'), 'source_data_dir' => $dataDir,
    'files' => $manifest, 'failed' => $failed,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
if ($failed) { fwrite(STDERR, "ARCHIVE VERIFY: FAIL (" . implode(', ', $failed) . ")\n"); exit(1); }
echo "ARCHIVE VERIFY: PASS — $dest (" . count($manifest) . " files)\n";
echo "Originals untouched. Keep until Phase 7 soak ends, then it is the rollback copy.\n";
