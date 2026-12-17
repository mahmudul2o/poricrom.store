<?php
/**
 * Phase 9 cron wrapper — dispatch the notification outbox.
 *
 * Usage:
 *   php outbox-dispatch.php <siteRoot> [privateRoot] [--limit=50] [--force] [--id=NTF-...]
 *
 * Reads SITE_ROOT / PORICROMA_PRIVATE_ROOT from .env like watchdog.php, then
 * invokes the storefront API in CLI mode:
 *   php <siteRoot>/api/index.php outbox-dispatch ...
 *
 * Safe to run every 10 minutes from cron. Read-mostly: only touches the
 * notification outbox / payment drafts and writes results back.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$positional = array_values(array_filter($argv, function ($a, $i) { return $i > 0 && strpos($a, '--') !== 0; }, ARRAY_FILTER_USE_BOTH));
$siteRoot = rtrim((string)($positional[0] ?? ''), '/');
$privateArg = rtrim((string)($positional[1] ?? ''), '/');
if ($siteRoot === '') { fwrite(STDERR, "usage: php outbox-dispatch.php <siteRoot> [privateRoot] [--limit=50] [--force] [--id=NTF-...]\n"); exit(1); }

$env = [];
if (is_file($siteRoot . '/.env')) {
    foreach (file($siteRoot . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
}
$getEnv = function ($k, $default = '') use ($env) {
    $v = getenv($k);
    if (($v === false || $v === '') && isset($env[$k])) $v = $env[$k];
    return ($v === false || $v === '') ? $default : $v;
};
$privateRoot = $privateArg !== '' ? $privateArg : trim((string)$getEnv('PORICROMA_PRIVATE_ROOT'), '/');

$api = $siteRoot . '/api/index.php';
if (!is_file($api)) { fwrite(STDERR, "api/index.php not found at $api\n"); exit(1); }

$args = ['api/index.php', 'outbox-dispatch'];
foreach ($argv as $a) {
    if (in_array($a, ['--force'], true)) { $args[] = $a; continue; }
    if (strpos($a, '--limit=') === 0 || strpos($a, '--id=') === 0) { $args[] = $a; }
}
$cmd = 'php ' . escapeshellarg($api) . ' outbox-dispatch';
foreach (array_slice($args, 2) as $a) $cmd .= ' ' . escapeshellarg($a);

$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$proc = proc_open($cmd, $descriptors, $pipes, $siteRoot);
if (!is_resource($proc)) { fwrite(STDERR, "failed to start API dispatcher\n"); exit(1); }

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
$rc = proc_close($proc);

if ($rc !== 0) {
    fwrite(STDERR, "outbox dispatch failed (rc=$rc):\n$stderr\n");
    exit($rc);
}
echo $stdout;
exit(0);
