<?php
/**
 * One-time admin password reset — run ONCE on the server via cPanel Terminal:
 *
 *   cd ~/public_html        (or the admin site root, whichever holds .env)
 *   php reset-admin-password.php admin@poricroma.store
 *
 * - Generates a strong temporary password and prints it ONCE in the terminal.
 *   (Or pass one explicitly: php reset-admin-password.php <username> '<password>')
 * - Sets must_change_password=1 (owner must change it at first login)
 *   and bumps session_version (all old sessions are logged out).
 * - Updates the SQLite admin_users table and/or admin_users.json mirror,
 *   matching canonical/api/index.php hashing (bcrypt_sha256, cost 12).
 * - Preserves role/permissions/TOTP. To also clear TOTP (lost authenticator):
 *   PC_RESET_DISABLE_TOTP=1 php reset-admin-password.php <username>
 * - CLI only. Delete this file from the server after use.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$username = strtolower(trim((string)($argv[1] ?? 'admin@poricroma.store')));
$provided = (string)($argv[2] ?? '');

function pcResetValidUsername($value) {
    if (preg_match('/^[a-z0-9._-]{3,32}$/', $value)) return true;
    if (strlen($value) > 254 || !preg_match(
        '#^([a-z0-9_%+-]+(?:\.[a-z0-9_%+-]+)*)@((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)$#i',
        $value, $m
    )) return false;
    return strlen($m[1]) <= 64 && strlen($m[2]) <= 253;
}
function pcResetHash($password) {
    $material = hash('sha256', "poricroma-admin-password-v1\0" . $password);
    return 'bcrypt_sha256$' . password_hash($material, PASSWORD_BCRYPT, ['cost' => 12]);
}
function pcResetGenerate() {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < 20; $i++) $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $out;
}
function pcResetReadEnv($file) {
    $env = [];
    foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
    return $env;
}

if (!pcResetValidUsername($username)) { fwrite(STDERR, "Invalid username: $username\n"); exit(1); }
$password = $provided !== '' ? $provided : pcResetGenerate();
if (strlen($password) < 12) { fwrite(STDERR, "Password must be at least 12 characters.\n"); exit(1); }
$hash = pcResetHash($password);
$now = gmdate('c');
$disableTotp = getenv('PC_RESET_DISABLE_TOTP') === '1';

// --- locate storefront root (holds data/) ---
$candidates = [];
$envRoot = trim((string)(getenv('PORICROMA_STOREFRONT_ROOT') ?: ''));
if ($envRoot !== '') $candidates[] = $envRoot;
$candidates[] = __DIR__;
$candidates[] = dirname(__DIR__);
$candidates[] = getcwd();
$root = null;
foreach ($candidates as $c) {
    $c = rtrim((string)$c, '/');
    if ($c !== '' && (is_file("$c/.env") || is_dir("$c/data"))) { $root = $c; break; }
}
if ($root === null) $root = $envRoot !== '' ? rtrim($envRoot, '/') : __DIR__;
// .env in that root may point at the real storefront (admin site layout)
$privateRoot = rtrim((string)(getenv('PORICROMA_PRIVATE_ROOT') ?: ''), '/');
$dotenv = $root . '/.env';
if (is_file($dotenv)) {
    $e = pcResetReadEnv($dotenv);
    if ($privateRoot === '' && !empty($e['PORICROMA_PRIVATE_ROOT'])) {
        $privateRoot = rtrim((string)$e['PORICROMA_PRIVATE_ROOT'], '/');
    }
    if (!empty($e['PORICROMA_STOREFRONT_ROOT']) && is_dir($e['PORICROMA_STOREFRONT_ROOT'])) {
        $root = rtrim($e['PORICROMA_STOREFRONT_ROOT'], '/');
    }
}
if ($privateRoot === '' && is_file($root . '/.env')) {
    $e2 = pcResetReadEnv($root . '/.env');
    if (!empty($e2['PORICROMA_PRIVATE_ROOT'])) $privateRoot = rtrim((string)$e2['PORICROMA_PRIVATE_ROOT'], '/');
}
if ($privateRoot === '' || $privateRoot[0] !== '/') $privateRoot = '';
// Phase 3: users live in <private>/database after the flip, else legacy data/.
$dataDir = $privateRoot !== '' ? $privateRoot . '/database' : $root . '/data';
if (!is_dir($dataDir)) { fwrite(STDERR, "Data dir not found: $dataDir (run from the site root or set PORICROMA_STOREFRONT_ROOT)\n"); exit(1); }

$updatedDb = false; $updatedJson = false; $created = true;

// --- SQLite (primary store when PDO sqlite is available) ---
$dbFile = $dataDir . '/orders.db';
if (is_file($dbFile) && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE username = ? COLLATE NOCASE');
        $stmt->execute([$username]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $created = !$existing;
        $user = $existing ?: [
            'username' => $username, 'role' => 'admin', 'permissions_json' => '[]',
            'active' => 1, 'created_at' => $now, 'last_login' => '',
            'failed_login_count' => 0, 'locked_until' => '', 'totp_secret' => '',
            'totp_enabled' => 0, 'full_name' => '', 'phone' => '', 'avatar_url' => '',
            'session_version' => 0,
        ];
        $stmt = $pdo->prepare(
            'INSERT INTO admin_users (username,password_hash,role,permissions_json,active,must_change_password,session_version,created_at,updated_at,last_login,failed_login_count,locked_until,totp_secret,totp_enabled,full_name,phone,avatar_url) '
            . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(username) DO UPDATE SET '
            . 'password_hash=excluded.password_hash,role=excluded.role,permissions_json=excluded.permissions_json,active=excluded.active,'
            . 'must_change_password=excluded.must_change_password,session_version=excluded.session_version,updated_at=excluded.updated_at,'
            . 'failed_login_count=0,locked_until=\'\',totp_secret=excluded.totp_secret,totp_enabled=excluded.totp_enabled'
        );
        $stmt->execute([
            $username, $hash, $user['role'] ?: 'admin', $user['permissions_json'] ?: '[]', 1, 1,
            (int)($user['session_version'] ?? 0) + 1, $user['created_at'] ?: $now, $now,
            (string)($user['last_login'] ?? ''), 0, '',
            $disableTotp ? '' : (string)($user['totp_secret'] ?? ''),
            $disableTotp ? 0 : (int)($user['totp_enabled'] ?? 0),
            (string)($user['full_name'] ?? ''), (string)($user['phone'] ?? ''), (string)($user['avatar_url'] ?? ''),
        ]);
        $updatedDb = true;
        try {
            $pdo->prepare('INSERT INTO admin_audit (timestamp,action,entity,entity_id,detail_json,actor) VALUES (?,?,?,?,?,?)')
                ->execute([$now, 'admin.password_reset', 'user', $username, '{}', 'reset-script']);
        } catch (Throwable $e) { /* audit table optional */ }
    } catch (Throwable $e) {
        fwrite(STDERR, "DB update failed: " . $e->getMessage() . "\n");
    }
}

// --- JSON mirror / fallback (only touch if it already exists, or no DB) ---
$jsonFile = $dataDir . '/admin_users.json';
if (!$updatedDb || is_file($jsonFile)) {
    $users = [];
    if (is_file($jsonFile)) {
        $decoded = json_decode((string)file_get_contents($jsonFile), true);
        if (is_array($decoded)) {
            foreach ($decoded as $k => $u) {
                if (is_array($u) && !empty($u['username'])) $users[strtolower((string)$u['username'])] = $u;
                elseif (is_array($u)) $users[strtolower((string)$k)] = $u;
            }
        }
    }
    $existing = $users[$username] ?? null;
    if (!$updatedDb) $created = !$existing;
    $base = $existing ?: [
        'username' => $username, 'role' => 'admin', 'permissions' => [], 'active' => 1,
        'created_at' => $now, 'last_login' => '', 'failed_login_count' => 0, 'locked_until' => '',
        'totp_secret' => '', 'totp_enabled' => 0, 'full_name' => '', 'phone' => '', 'avatar_url' => '',
        'session_version' => 0,
    ];
    $base['username'] = $username;
    $base['password_hash'] = $hash;
    $base['role'] = ($base['role'] ?? 'admin') === 'manager' ? 'manager' : 'admin';
    $base['active'] = 1;
    $base['must_change_password'] = 1;
    $base['session_version'] = (int)($base['session_version'] ?? 0) + 1;
    $base['updated_at'] = $now;
    $base['failed_login_count'] = 0;
    $base['locked_until'] = '';
    if ($disableTotp) { $base['totp_secret'] = ''; $base['totp_enabled'] = 0; }
    $users[$username] = $base;
    $tmp = $jsonFile . '.tmp.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, json_encode(array_values($users), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
        @rename($tmp, $jsonFile);
        $updatedJson = true;
    }
}

if (!$updatedDb && !$updatedJson) { fwrite(STDERR, "FAILED: no user store was updated.\n"); exit(1); }

echo ($created ? "Created" : "Updated") . " admin user: $username\n";
echo "must_change_password=1 (change required at first login), old sessions invalidated.\n";
echo "Stores updated: DB=" . ($updatedDb ? 'yes' : 'no') . ", JSON=" . ($updatedJson ? 'yes' : 'no') . "\n";
if ($provided === '') {
    echo "ONE-TIME PASSWORD (copy now, shown once): $password\n";
} else {
    echo "Password was supplied via argument (not printed).\n";
}
echo "Now delete this script from the server and sign in at the admin panel.\n";
