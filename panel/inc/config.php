<?php

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

require __DIR__ . '/../../config.php';
require __DIR__ . '/../../function.php';

date_default_timezone_set('Asia/Tehran');

// Panel UI language strings (loaded from lang/fa.php via languagechange())
$textbotlang = languagechange();

function db_query(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function db_fetch(PDO $pdo, string $sql, array $params = []): ?array
{
    return db_query($pdo, $sql, $params)->fetch() ?: null;
}

function db_fetchAll(PDO $pdo, string $sql, array $params = []): array
{
    return db_query($pdo, $sql, $params)->fetchAll();
}

function db_count(PDO $pdo, string $sql, array $params = []): int
{
    return (int) db_query($pdo, $sql, $params)->fetchColumn();
}

// Trusted reverse proxies for this panel. X-Forwarded-For is honored only when
// REMOTE_ADDR matches one of these IPs/CIDRs. Empty = never trust XFF.
$TRUSTED_PROXY_IPS = [];

function panel_ip_in_cidr(string $ip, string $entry): bool
{
    $ip = trim($ip);
    $entry = trim($entry);
    if ($ip === '' || $entry === '') {
        return false;
    }

    $bits = null;
    if (str_contains($entry, '/')) {
        [$entry, $bitsRaw] = explode('/', $entry, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;
    }

    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton(trim($entry));
    if ($ipBin === false || $netBin === false) {
        return false;
    }

    // Dual-stack servers report IPv4 clients as ::ffff:a.b.c.d. Treat that as
    // plain IPv4 so IPv4 allow-list entries and trusted proxies still match.
    $mappedPrefix = "\0\0\0\0\0\0\0\0\0\0\xff\xff";
    if (strlen($ipBin) === 16 && str_starts_with($ipBin, $mappedPrefix)) {
        $ipBin = substr($ipBin, 12);
    }
    if (strlen($netBin) === 16 && str_starts_with($netBin, $mappedPrefix) && ($bits === null || $bits >= 96)) {
        $netBin = substr($netBin, 12);
        if ($bits !== null) {
            $bits -= 96;
        }
    }
    if (strlen($ipBin) !== strlen($netBin)) {
        return false;
    }

    $maxBits = strlen($ipBin) * 8;
    if ($bits === null) {
        $bits = $maxBits;
    }
    if ($bits > $maxBits) {
        return false;
    }

    $fullBytes = intdiv($bits, 8);
    if ($fullBytes > 0 && strncmp($ipBin, $netBin, $fullBytes) !== 0) {
        return false;
    }
    $remaining = $bits % 8;
    if ($remaining === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $remaining)) & 0xFF;
    return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
}

function panel_valid_ip_entry(string $entry): bool
{
    $entry = trim($entry);
    if ($entry === '') {
        return false;
    }
    $bits = null;
    if (str_contains($entry, '/')) {
        [$entry, $bitsRaw] = explode('/', $entry, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;
    }
    $packed = @inet_pton(trim($entry));
    if ($packed === false) {
        return false;
    }
    return $bits === null || $bits <= strlen($packed) * 8;
}

function panel_ip_allowed(string $ip, string $list): bool
{
    $entries = preg_split('/[\s,]+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$entries) {
        return true;
    }
    foreach ($entries as $entry) {
        if (panel_ip_in_cidr($ip, $entry)) {
            return true;
        }
    }
    return false;
}

function panel_client_ip(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    global $TRUSTED_PROXY_IPS;
    $trusted = is_array($TRUSTED_PROXY_IPS ?? null) ? $TRUSTED_PROXY_IPS : [];
    if ($remote === '' || !$trusted) {
        return $remote;
    }

    $isTrusted = false;
    foreach ($trusted as $proxy) {
        if (panel_ip_in_cidr($remote, (string) $proxy)) {
            $isTrusted = true;
            break;
        }
    }
    if (!$isTrusted) {
        return $remote;
    }

    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if (!is_string($xff) || trim($xff) === '') {
        return $remote;
    }

    // Walk right to left: the right-most untrusted hop is the real client.
    $chain = preg_split('/[\s,]+/', trim($xff), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $candidate = trim($chain[$i]);
        if (@inet_pton($candidate) === false) {
            // A malformed hop means the chain cannot be trusted; never walk
            // further left into values the client could have supplied.
            return $remote;
        }
        $candidateTrusted = false;
        foreach ($trusted as $proxy) {
            if (panel_ip_in_cidr($candidate, (string) $proxy)) {
                $candidateTrusted = true;
                break;
            }
        }
        if (!$candidateTrusted) {
            return $candidate;
        }
    }
    return $remote;
}

/* ------------------------------------------------------------------ *
 * Optional web-panel IP allow-list. Empty list = allow everyone.
 * Enforced before any authentication or session work.
 * ------------------------------------------------------------------ */
try {
    $panelAllowedIps = (string) (db_fetch($pdo, "SELECT panel_allowed_ips FROM setting LIMIT 1")['panel_allowed_ips'] ?? '');
} catch (PDOException $e) {
    if ($e->getCode() === '42S22') {
        // Column not migrated yet: keep the pre-feature allow-everyone behavior.
        $panelAllowedIps = '';
    } else {
        // Never silently disable the access control on an unexpected DB error.
        error_log('Panel IP allow-list read failed: ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Internal Server Error';
        exit;
    }
}
if (trim($panelAllowedIps) !== '' && !panel_ip_allowed(panel_client_ip(), $panelAllowedIps)) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $panelDeniedMessage = htmlspecialchars($textbotlang['panel']['panelIpAccessDenied'] ?? 'Access denied.', ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>403</title></head><body><h1>403</h1><p>{$panelDeniedMessage}</p></body></html>";
    exit;
}

function move_display_order(PDO $pdo, string $table, int $id, int $position): void
{
    $current = $pdo->query("SELECT id, display_order FROM `$table` ORDER BY display_order, id FOR UPDATE")->fetchAll(PDO::FETCH_KEY_PAIR);
    $ids = array_keys($current);
    $from = array_search($id, $ids, true);
    $to = max(0, min(count($ids) - 1, $position - 1));
    if ($from === false || $from === $to) {
        return;
    }
    array_splice($ids, $from, 1);
    array_splice($ids, $to, 0, [$id]);
    $stmt = $pdo->prepare("UPDATE `$table` SET display_order = ? WHERE id = ?");
    foreach ($ids as $index => $rowId) {
        if ((int) $current[$rowId] !== $index + 1) {
            $stmt->execute([$index + 1, $rowId]);
        }
    }
}
function auth_denied_response(): void
{
    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    $requestedWith = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
    $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    $wantsJson = str_contains($accept, 'application/json')
        || $requestedWith === 'xmlhttprequest'
        || str_contains($contentType, 'application/json');

    if ($wantsJson) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'unauthenticated']);
        exit;
    }

    header('Location: login.php');
    exit;
}

/**
 * Record web-panel activity for the authenticated admin.
 *
 * cronbot/owner_inactive.php measures inactivity of ALL admin accounts
 * combined (the newest activity of any admin keeps the bot alive). That is
 * intentional: a managed bot is active if any admin is active. The main bot
 * writes user.last_message_time on every admin message; this function makes
 * web-panel use count as activity too, writing the same timestamp at most
 * once per 5 minutes per admin row.
 */
function record_admin_panel_activity(PDO $pdo, string $adminId): void
{
    $adminId = trim($adminId);
    if ($adminId === '') {
        return;
    }
    $now = time();
    try {
        // Conditional UPDATE: the row is only written when its stored
        // activity is older than the throttle window, so concurrent panel
        // requests cannot produce more than one write per window.
        $stmt = $pdo->prepare(
            "UPDATE user SET last_message_time = ?
             WHERE id = ? AND (last_message_time IS NULL OR CAST(last_message_time AS UNSIGNED) < ?)"
        );
        $stmt->execute([$now, $adminId, $now - 300]);
    } catch (Throwable $e) {
        // Activity tracking is best effort: never break the panel for it.
        error_log('panel activity update failed: ' . $e->getMessage());
    }
}

function require_auth(): void
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    global $pdo;
    if (empty($_SESSION['admin_user'])) {
        auth_denied_response();
    }
    try {
        $admin = db_fetch($pdo, "SELECT id_admin, rule FROM admin WHERE username = ?", [$_SESSION['admin_user']]);
        if (!$admin || $admin['rule'] !== 'administrator') {
            session_destroy();
            auth_denied_response();
        }
        record_admin_panel_activity($pdo, (string) $admin['id_admin']);
    } catch (Exception $e) {
        session_destroy();
        auth_denied_response();
    }
}

function csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check_value(string $token): bool
{
    $expected = $_SESSION['csrf'] ?? '';
    return $expected !== '' && $token !== '' && hash_equals($expected, $token);
}

function csrf_check_post(): void
{
    global $textbotlang;
    $token = $_POST['_csrf'] ?? null;
    if (!csrf_check_value(is_string($token) ? $token : '')) {
        http_response_code(403);
        die($textbotlang['panel']['configInvalidRequest']);
    }
}

function csrf_check_get(): void
{
    global $textbotlang;
    $token = $_GET['_csrf'] ?? null;
    if (!csrf_check_value(is_string($token) ? $token : '')) {
        http_response_code(403);
        die($textbotlang['panel']['configInvalidRequest']);
    }
}

function flash(string $key, string $msg): void
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    $_SESSION["flash_{$key}"] = $msg;
}

function get_flash(string $key): ?string
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    $msg = $_SESSION["flash_{$key}"] ?? null;
    unset($_SESSION["flash_{$key}"]);
    return $msg;
}

function trunc(string $str, int $max = 30): string
{
    return mb_strlen($str, 'UTF-8') > $max
        ? mb_substr($str, 0, $max, 'UTF-8') . '…'
        : $str;
}

function safe_date($ts, string $fmt = 'Y/m/d'): string
{
    if (!$ts)
        return '—';
    if (!is_numeric($ts))
        return htmlspecialchars((string) $ts);
    return date($fmt, (int) $ts);
}
function check_login_rate(string $ip): bool
{
    $file = sys_get_temp_dir() . '/panel_login_' . md5($ip);
    $data = @json_decode(@file_get_contents($file) ?: '{}', true) ?: [];
    $now = time();
    $data = array_filter($data, fn($t) => ($now - $t) < 900);
    if (count($data) >= 10)
        return false;
    $data[] = $now;
    @file_put_contents($file, json_encode(array_values($data)), LOCK_EX);
    return true;
}

function clear_login_rate(string $ip): void
{
    @unlink(sys_get_temp_dir() . '/panel_login_' . md5($ip));
}

function user_role_label(string $agent): string
{
    global $textbotlang;
    return match ($agent) {
        'n' => $textbotlang['panel']['configRoleN'],
        'n2' => $textbotlang['panel']['configRoleN2'],
        'all' => $textbotlang['panel']['configRoleAll'],
        default => $textbotlang['panel']['configRoleDefault'],
    };
}

function user_role_tag(string $agent): string
{
    return match ($agent) {
        'f' => 'tag-info',
        'n' => 'tag-info',
        'n2' => 'tag-warn',
        'all' => 'tag-ok',
        default => 'tag-plain',
    };
}
