<?php
/**
 * Phase 8 watchdog — run daily by cron on the server:
 *   php watchdog.php <siteRoot> [privateRoot] [--json] [--send]
 * Checks: webhook failures (24h), stale pending payments, email/outbox
 * failures, security-event spike + auth failures/lockouts, disk space,
 * backup freshness, DB integrity, restore-drill marker age (quarterly).
 * Exit: 0=OK, 1=warnings, 2=critical. --send emails the report to
 * $WATCHDOG_ALERT_EMAIL (PHP mail()) when alerts exist.
 * Thresholds (env): WATCHDOG_PENDING_HOURS=12 WATCHDOG_WEBHOOK_24H=5
 *   WATCHDOG_SECURITY_24H=50 WATCHDOG_AUTH_24H=10 WATCHDOG_DISK_FREE_PCT=10
 *   WATCHDOG_BACKUP_MAX_HOURS=36 WATCHDOG_DRILL_MAX_DAYS=90
 * CLI only. Read-only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$jsonOut = in_array('--json', $argv, true);
$send = in_array('--send', $argv, true);
$positional = array_values(array_filter($argv, function ($a, $i) { return $i > 0 && strpos($a, '--') !== 0; }, ARRAY_FILTER_USE_BOTH));
$siteRoot = rtrim((string)($positional[0] ?? ''), '/');
$privateArg = rtrim((string)($positional[1] ?? ''), '/');
if ($siteRoot === '') { fwrite(STDERR, "usage: php watchdog.php <siteRoot> [privateRoot] [--json] [--send]\n"); exit(1); }

$env = [];
if (is_file($siteRoot . '/.env')) {
    foreach (file($siteRoot . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
}
$toolEnv = [];
$toolEnvFile = dirname(__FILE__) . '/backup.env';
if (is_file($toolEnvFile)) {
    foreach (file($toolEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $toolEnv[trim($k)] = trim($v, " \t\"'");
    }
}
$getEnv = function ($k, $default = '') use ($env, $toolEnv) {
    $v = getenv($k);
    if (($v === false || $v === '') && isset($toolEnv[$k])) $v = $toolEnv[$k];
    if (($v === false || $v === '') && isset($env[$k])) $v = $env[$k];
    return ($v === false || $v === '') ? $default : $v;
};
$privateRoot = $privateArg !== '' ? $privateArg : trim((string)$getEnv('PORICROMA_PRIVATE_ROOT'), '/');
$dataDir = ($privateRoot !== '' && $privateRoot[0] === '/') ? $privateRoot . '/database' : $siteRoot . '/data';
$mediaRoot = ($privateRoot !== '' && $privateRoot[0] === '/') ? $privateRoot . '/media' : $siteRoot . '/uploads';

$thr = [
    'pending_hours' => (float)($getEnv('WATCHDOG_PENDING_HOURS', '12') ?: 12),
    'webhook_24h' => (int)($getEnv('WATCHDOG_WEBHOOK_24H', '5') ?: 5),
    'security_24h' => (int)($getEnv('WATCHDOG_SECURITY_24H', '50') ?: 50),
    'auth_24h' => (int)($getEnv('WATCHDOG_AUTH_24H', '10') ?: 10),
    'disk_free_pct' => (float)($getEnv('WATCHDOG_DISK_FREE_PCT', '10') ?: 10),
    'backup_max_hours' => (float)($getEnv('WATCHDOG_BACKUP_MAX_HOURS', '36') ?: 36),
    'drill_max_days' => (int)($getEnv('WATCHDOG_DRILL_MAX_DAYS', '90') ?: 90),
];

$alerts = []; // [level, label, detail]
$warn = function ($label, $detail = '') use (&$alerts) { $alerts[] = ['WARN', $label, $detail]; };
$crit = function ($label, $detail = '') use (&$alerts) { $alerts[] = ['CRIT', $label, $detail]; };
$now = time();

function wdRows($dataDir, $table, $jsonFile) {
    foreach (['poricroma.db', 'orders.db'] as $dbn) {
        $f = $dataDir . '/' . $dbn;
        if (!is_file($f) || !class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) continue;
        try {
            $db = new PDO('sqlite:' . $f);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $db->quote($table))->fetchColumn();
            if ($exists) return $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}
    }
    if (is_file($dataDir . '/' . $jsonFile)) {
        $d = json_decode((string)file_get_contents($dataDir . '/' . $jsonFile), true);
        return is_array($d) ? $d : [];
    }
    return [];
}
function wdTs($v) { $t = strtotime((string)($v ?? '')); return $t === false ? 0 : $t; }

// integrity
foreach (['poricroma.db', 'orders.db'] as $dbn) {
    $f = $dataDir . '/' . $dbn;
    if (!is_file($f)) continue;
    if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        try {
            $db = new PDO('sqlite:' . $f);
            $res = $db->query('PRAGMA integrity_check')->fetchColumn();
            if ($res !== 'ok') $crit("DB integrity $dbn", (string)$res);
        } catch (Throwable $e) { $crit("DB integrity $dbn", $e->getMessage()); }
    }
}

// security events (v2 table preferred via wdRows, else JSON)
$secRows = wdRows($dataDir, 'security_events', 'security_events.json');
$sec24 = 0; $webhook24 = 0; $auth24 = 0;
foreach ($secRows as $ev) {
    if (!is_array($ev)) continue;
    $ts = wdTs($ev['timestamp'] ?? ($ev['created_at'] ?? ''));
    if ($ts < $now - 86400) continue;
    $sec24++;
    if (in_array($ev['action'] ?? '', ['webhook_rejected', 'webhook_binding_failed', 'webhook_unknown_ref'], true)) $webhook24++;
    if (($ev['action'] ?? '') === 'admin_auth_failed') $auth24++;
}
if ($webhook24 >= max(20, $thr['webhook_24h'] * 4)) $crit('Webhook failures 24h', "$webhook24 events");
elseif ($webhook24 >= $thr['webhook_24h']) $warn('Webhook failures 24h', "$webhook24 events (threshold {$thr['webhook_24h']})");
if ($sec24 >= $thr['security_24h']) $warn('Security events spike 24h', "$sec24 events");
if ($auth24 >= $thr['auth_24h']) $warn('Auth failures 24h', "$auth24 events — check lockouts/brute force");

// locked accounts
$locked = 0;
foreach (wdRows($dataDir, 'admin_users', 'admin_users.json') as $u) {
    if (!is_array($u)) continue;
    $until = $u['locked_until'] ?? '';
    if ($until && wdTs($until) > $now) $locked++;
}
if ($locked > 0) $warn('Locked admin accounts', "$locked locked (until future time)");

// pending payments stale
$stale = [];
foreach (wdRows($dataDir, 'payments', 'payments.json') as $p) {
    if (!is_array($p) || !in_array($p['status'] ?? '', ['pending_verification', 'pending', 'awaiting_details', 'awaiting_payment', 'amount_mismatch'], true)) continue;
    $ageH = ($now - wdTs($p['created_at'] ?? '')) / 3600;
    if ($ageH > $thr['pending_hours']) $stale[] = ($p['id'] ?? '?') . " ({$p['status']}, " . round($ageH, 1) . "h)";
}
if ($stale) $warn('Stale pending payments', implode(', ', array_slice($stale, 0, 10)) . (count($stale) > 10 ? ' …' : ''));

// outbox: stuck queued + failed email
$queuedStale = 0; $emailFailed = [];
foreach (wdRows($dataDir, 'notification_outbox', 'notification_outbox.json') as $rec) {
    if (!is_array($rec)) continue;
    $ageH = ($now - wdTs($rec['created_at'] ?? '')) / 3600;
    $status = strtolower((string)($rec['status'] ?? ''));
    if ($status === 'queued' && $ageH > 24) $queuedStale++;
    if (($rec['channel'] ?? '') === 'email' && $status === 'failed' && $ageH <= 24 * 7) {
        $emailFailed[] = ($rec['dedupe_key'] ?? $rec['id'] ?? '?') . ' — ' . substr((string)($rec['error'] ?? ''), 0, 80);
    }
}
if ($queuedStale > 0) $warn('Stuck outbox queue', "$queuedStale queued >24h");
if ($emailFailed) $warn('Email delivery failures (7d)', implode('; ', array_slice($emailFailed, 0, 5)));

// backup freshness
$backupCandidates = array_filter([
    $privateRoot !== '' ? $privateRoot . '/backups' : null,
    dirname($siteRoot) . '/poricroma-backups',
    $siteRoot . '/backups',
    getenv('HOME') ? getenv('HOME') . '/poricroma-backups' : null,
]);
$latestTs = 0; $latestName = '';
foreach ($backupCandidates as $bd) {
    if (!is_dir($bd)) continue;
    foreach (glob($bd . '/20*') ?: [] as $cand) {
        if (is_dir($cand) && filemtime($cand) > $latestTs) { $latestTs = filemtime($cand); $latestName = basename($cand); }
    }
}
if (!$latestTs) $warn('Backups', 'no backup directory found — run backup-site.php / installer');
else {
    $ageH = ($now - $latestTs) / 3600;
    if ($ageH > $thr['backup_max_hours'] * 2) $crit('Backup stale', "$latestName is " . round($ageH, 1) . 'h old');
    elseif ($ageH > $thr['backup_max_hours']) $warn('Backup stale', "$latestName is " . round($ageH, 1) . 'h old');
}

// disk
$free = @disk_free_space($dataDir); $total = @disk_total_space($dataDir);
if ($free && $total) {
    $pct = $free * 100 / $total;
    if ($pct < $thr['disk_free_pct']) $crit('Disk almost full', round($pct, 1) . '% free');
    elseif ($pct < $thr['disk_free_pct'] * 2) $warn('Disk low', round($pct, 1) . '% free');
}

// quarterly restore drill marker
$marker = $getEnv('WATCHDOG_DRILL_MARKER', __DIR__ . '/.last-restore-drill');
if (!is_file($marker)) {
    $warn('Restore drill', 'never run — run scripts/server/restore-drill.sh (quarterly)');
} elseif (($now - filemtime($marker)) / 86400 > $thr['drill_max_days']) {
    $warn('Restore drill overdue', round(($now - filemtime($marker)) / 86400) . ' days since last drill');
}

$level = 0;
foreach ($alerts as $a) $level = max($level, $a[0] === 'CRIT' ? 2 : 1);
$report = [
    'checked_at' => gmdate('c'),
    'data_dir' => $dataDir,
    'status' => $level === 2 ? 'CRITICAL' : ($level === 1 ? 'WARNING' : 'OK'),
    'alerts' => array_map(function ($a) { return ['level' => $a[0], 'check' => $a[1], 'detail' => $a[2]]; }, $alerts),
    'summary' => [
        'webhook_failures_24h' => $webhook24, 'security_events_24h' => $sec24, 'auth_failures_24h' => $auth24,
        'stale_pending_payments' => count($stale), 'queued_stale' => $queuedStale,
        'email_failed_7d' => count($emailFailed), 'locked_accounts' => $locked,
        'last_backup' => $latestName ?: null,
        'disk_free_pct' => ($free && $total) ? round($free * 100 / $total, 1) : null,
    ],
];

if ($jsonOut) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo "Poricroma watchdog — {$report['checked_at']} — {$report['status']}\n";
    echo 'webhooks24h=' . $webhook24 . ' security24h=' . $sec24 . ' auth24h=' . $auth24
        . ' stalePayments=' . count($stale) . ' queuedStale=' . $queuedStale
        . ' emailFailed7d=' . count($emailFailed) . ' locked=' . $locked
        . ' lastBackup=' . ($latestName ?: 'none') . "\n";
    foreach ($alerts as $a) echo "[{$a[0]}] {$a[1]}" . ($a[2] !== '' ? " — {$a[2]}" : '') . "\n";
    if (!$alerts) echo "All checks passed.\n";
}

if ($send && $alerts) {
    $to = trim((string)$getEnv('WATCHDOG_ALERT_EMAIL'));
    if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $subject = "[Poricroma watchdog] {$report['status']} " . count($alerts) . ' alert(s)';
        $body = "Poricroma watchdog {$report['status']} at {$report['checked_at']}\n\n";
        foreach ($alerts as $a) $body .= "[{$a[0]}] {$a[1]} — {$a[2]}\n";
        $sent = @mail($to, $subject, $body, 'From: no-reply@poricroma.store' . "\r\nX-Mailer: PoricromaWatchdog");
        echo $sent ? "alert email sent to $to\n" : "WARN alert email FAILED (mail() returned false)\n";
        if (!$sent) $level = max($level, 1);
    } else {
        echo "WARN --send requested but WATCHDOG_ALERT_EMAIL unset/invalid; cron output mail (cPanel cron email) still applies.\n";
    }
}
exit($level);
