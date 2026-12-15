<?php
/**
 * Phase 2 verified backup — run ON THE SERVER via cPanel Terminal:
 *   php backup-site.php [/path/to/site/root] [/path/to/backup-dir]
 *
 * Creates <backup-dir>/<timestamp>/ containing:
 *   files/data/...      (orders.db replaced by a consistent VACUUM INTO copy)
 *   files/uploads/...   files/.env
 *   manifest.json       per-file sha256 + counts (no file contents/ever secrets)
 * Download the whole folder off-server (File Manager → compress → download),
 * then verify with restore-check.php. CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

function pcBakLocateRoot($arg) {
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
function pcBakCopyTree($src, $dst, $skipDbFiles) {
    if (!is_dir($src)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
        if ($skipDbFiles && preg_match('#(^|/)orders\.db(-wal|-shm)?$#', $rel)) continue;
        if (strpos($rel, '.tmp.') !== false || strpos(basename($rel), '.pc-') === 0) continue;
        $target = $dst . '/' . $rel;
        if ($f->isDir()) { @mkdir($target, 0750, true); continue; }
        if (!$f->isFile()) continue;
        @mkdir(dirname($target), 0750, true);
        if (!@copy($f->getPathname(), $target)) {
            fwrite(STDERR, "WARN could not copy $rel\n");
        }
    }
}
function pcBakJsonCount($file) {
    if (!is_file($file)) return null;
    $d = json_decode((string)file_get_contents($file), true);
    return is_array($d) ? count($d) : null;
}

$root = rtrim(pcBakLocateRoot($argv[1] ?? ''), '/');
// Phase 3: honor PORICROMA_PRIVATE_ROOT (env or site .env) for data/media sources.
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
$srcDataDir = $privateRoot !== '' ? $privateRoot . '/database' : $root . '/data';
$srcUploadDir = $privateRoot !== '' ? $privateRoot . '/media' : $root . '/uploads';
$stamp = date('Ymd_His') . '-' . bin2hex(random_bytes(2)); // unique even for same-second reruns
$destRoot = isset($argv[2]) && $argv[2] !== '' ? rtrim($argv[2], '/') : dirname($root) . '/poricroma-backups';
$dest = $destRoot . '/' . $stamp;
$tmp = $dest . '.tmp';
if (is_dir($tmp)) { fwrite(STDERR, "Temp dest exists: $tmp\n"); exit(1); }
@mkdir($tmp . '/files/data', 0750, true);
@mkdir($tmp . '/files/uploads', 0750, true);

$warnings = [];
// data/ + uploads/ (excluding live DB files — replaced below by a consistent snapshot)
// Sources honor Phase 3 private root: <private>/database + <private>/media.
pcBakCopyTree($srcDataDir, $tmp . '/files/data', true);
pcBakCopyTree($srcUploadDir, $tmp . '/files/uploads', false);
if ($privateRoot !== '' && !is_dir($srcDataDir)) $warnings[] = "Private data dir missing: $srcDataDir";
if (is_file($root . '/.env')) @copy($root . '/.env', $tmp . '/files/.env');

// consistent SQLite snapshot via VACUUM INTO (safe while live)
$dbFile = $srcDataDir . '/orders.db';
$targetDb = $tmp . '/files/data/orders.db';
if (is_file($dbFile)) {
    $done = false;
    if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        try {
            $pdo = new PDO('sqlite:' . $dbFile);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec("VACUUM INTO " . $pdo->quote($targetDb));
            $done = is_file($targetDb);
        } catch (Throwable $e) { $warnings[] = 'VACUUM INTO failed: ' . $e->getMessage(); }
    }
    if (!$done) {
        $warnings[] = 'No PDO sqlite driver — copied orders.db file directly (stop traffic or accept WAL risk).';
        @copy($dbFile, $targetDb);
        foreach (['-wal', '-shm'] as $suffix) {
            if (is_file($dbFile . $suffix)) @copy($dbFile . $suffix, $targetDb . $suffix);
        }
    }
}

// manifest: hashes + counts (filenames/sizes only, no contents, no secret values)
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp . '/files', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($tmp . '/files') + 1));
    $files[] = ['path' => $rel, 'size' => $f->getSize(), 'sha256' => hash_file('sha256', $f->getPathname())];
}
usort($files, function ($a, $b) { return strcmp($a['path'], $b['path']); });
$manifest = [
    'created_at' => gmdate('c'),
    'site_root' => $root,
    'php' => PHP_VERSION,
    'counts' => [
        'orders' => pcBakJsonCount($tmp . '/files/data/orders.json'),
        'watches' => pcBakJsonCount($tmp . '/files/data/watches.json'),
        'payments' => pcBakJsonCount($tmp . '/files/data/payments.json'),
        'uploads_files' => count(array_filter($files, function ($f) { return strpos($f['path'], 'uploads/') === 0; })),
        'data_files' => count(array_filter($files, function ($f) { return strpos($f['path'], 'data/') === 0; })),
    ],
    'files' => $files,
    'warnings' => $warnings,
];
file_put_contents($tmp . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
@mkdir($destRoot, 0750, true);
if (!@rename($tmp, $dest)) { fwrite(STDERR, "FAILED to finalize $dest\n"); exit(1); }

echo "Backup created: $dest\n";
echo "Files: " . count($files) . " | orders=" . var_export($manifest['counts']['orders'], true)
    . " watches=" . var_export($manifest['counts']['watches'], true)
    . " payments=" . var_export($manifest['counts']['payments'], true) . "\n";
foreach ($warnings as $w) echo "WARN: $w\n";
echo "Next: download this folder off-server, then verify: php restore-check.php $dest\n";
