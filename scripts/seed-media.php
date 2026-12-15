<?php
/**
 * Phase 4 seed copy — copy repo seed images into the media root:
 *   php seed-media.php <storefrontRoot> [mediaRoot]
 * Source: <storefrontRoot>/watches/images/** (images only, recursive)
 * Dest:   <mediaRoot>/products/seed/**   (mediaRoot defaults to
 *         $PORICROMA_PRIVATE_ROOT/media, else <storefrontRoot>/uploads)
 * Existing files with identical size are skipped; never overwrites different
 * content (reported as conflicts). CLI only. Does not rewrite DB image
 * references (Phase 5 schema migration maps /watches/images/* paths).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$root = rtrim((string)($argv[1] ?? ''), '/');
if ($root === '') { fwrite(STDERR, "usage: php seed-media.php <storefrontRoot> [mediaRoot]\n"); exit(1); }
$srcDir = $root . '/watches/images';
if (!is_dir($srcDir)) { fwrite(STDERR, "seed source not found: $srcDir\n"); exit(1); }

$mediaRoot = rtrim((string)($argv[2] ?? ''), '/');
if ($mediaRoot === '') {
    $private = rtrim((string)(getenv('PORICROMA_PRIVATE_ROOT') ?: ''), '/');
    if ($private === '' && is_file($root . '/.env')) {
        foreach (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if (strpos($line, 'PORICROMA_PRIVATE_ROOT=') === 0) {
                $private = rtrim(trim(substr($line, strlen('PORICROMA_PRIVATE_ROOT=')), " \t\"'"), '/');
                break;
            }
        }
    }
    $mediaRoot = ($private !== '' && $private[0] === '/') ? $private . '/media' : $root . '/uploads';
}
$destDir = $mediaRoot . '/products/seed';
@mkdir($destDir, 0750, true);

$allowed = ['jpg' => 1, 'jpeg' => 1, 'png' => 1, 'webp' => 1, 'gif' => 1, 'svg' => 1];
$copied = 0; $skipped = 0; $conflicts = []; $total = 0; $bytes = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $ext = strtolower(pathinfo($f->getFilename(), PATHINFO_EXTENSION));
    if (!isset($allowed[$ext])) continue;
    $total++;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(rtrim($srcDir, '/')) + 1));
    $target = $destDir . '/' . $rel;
    if (is_file($target)) {
        if ((int)filesize($target) === (int)$f->getSize()) { $skipped++; continue; }
        $conflicts[] = $rel;
        continue;
    }
    @mkdir(dirname($target), 0750, true);
    if (@copy($f->getPathname(), $target)) { $copied++; $bytes += (int)$f->getSize(); @chmod($target, 0644); }
    else $conflicts[] = $rel . ' (copy failed)';
}
echo "seed source: $srcDir\n";
echo "seed dest:   $destDir\n";
echo "total=$total copied=$copied skipped_identical=$skipped conflicts=" . count($conflicts) . " copied_bytes=$bytes\n";
foreach ($conflicts as $c) echo "CONFLICT: $c\n";
exit($conflicts ? 1 : 0);
