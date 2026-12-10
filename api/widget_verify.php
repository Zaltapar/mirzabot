<?php

// POST /api/widget_verify — Telegram OIDC Login Widget (browser mode)
// verification. The only server-side trust root for browser logins: an
// id_token is authenticated exclusively by its RS256 signature against the
// Telegram JWKS public keys (api/login_widget.php::
// verify_telegram_oidc_id_token / load_telegram_oidc_jwks). Everything
// here is behind the default-off browser_login_enabled setting AND a
// non-empty oidc_client_id; with either unset the response shape and
// behavior are indistinguishable from pre-feature.
//
// The legacy HMAC widget (data-telegram-login iframe) is retired: payloads
// carrying auth_date/hash are answered 400 'legacy widget retired'.

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../lib/rate_limit.php';
require_once __DIR__ . '/utils.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', 'error_log');

// verify.php defines its own respond_json() and executes on include, so this
// file ships a guarded local copy (identical shape, spec correction 4).
if (!function_exists('respond_json')) {
    /**
     * Widget-flow audit trail: one row per attempt so login failures are
     * server-visible. The id_token prefix is logged truncated to 32 chars
     * (never the full token); the rest of the payload is msg + status only.
     */
    function widget_audit(PDO $pdo, string $event, int $status, string $msg, string $tokenPrefix): void
    {
        try {
            $stmt = $pdo->prepare("INSERT INTO widget_verify_log (time, event, status, msg, token_prefix, ip) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([date('Y/m/d H:i:s'), $event, $status, mb_substr($msg, 0, 120), $tokenPrefix, $_SERVER['REMOTE_ADDR'] ?? '']);
        } catch (Throwable $e) {
            error_log('widget_verify audit: ' . $e->getMessage());
        }
    }

    function respond_json(int $statusCode, array $payload): void
    {
        global $pdo, $widgetTokenPrefix;
        $event = (string) ($payload['msg'] ?? '');
        http_response_code($statusCode);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (isset($pdo) && $statusCode !== 200) {
            widget_audit($pdo, $event, $statusCode, $event, (string) ($widgetTokenPrefix ?? ''));
        }
        exit;
    }
}

// 0. POST only. (Prefix defaults to ''; set once the body is parsed.)
$widgetTokenPrefix = '';
if ((($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')) {
    respond_json(405, ['status' => false, 'msg' => 'Method invalid; must be POST', 'token' => null]);
}

// 1. Kill switch: browser login is default-off, and it needs an OIDC client
// id to verify anything. Either missing => the public catalog is closed and
// this endpoint rejects everything (rollback story).
$setting = select("setting", "*");
if ((string) ($setting['browser_login_enabled'] ?? '0') !== '1') {
    respond_json(403, ['status' => false, 'msg' => 'feature off', 'token' => null]);
}
$oidcClientId = preg_replace('/\D+/', '', (string) ($setting['oidc_client_id'] ?? ''));
if ($oidcClientId === '') {
    respond_json(403, ['status' => false, 'msg' => 'feature off', 'token' => null]);
}

// 2. Origin/Referer host must match the install domain (same-origin only;
// no CORS headers are ever added). Absent Origin falls back to Referer.
$expectedHost = parse_url('//' . $domainhosts, PHP_URL_HOST) ?: $domainhosts;
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$originSource = $origin;
if ($origin === '') {
    $originSource = (string) ($_SERVER['HTTP_REFERER'] ?? '');
}
$originHost = parse_url($originSource, PHP_URL_HOST) ?: '';
if ($originHost === '' || strcasecmp($originHost, $expectedHost) !== 0) {
    respond_json(403, ['status' => false, 'msg' => 'Origin invalid', 'token' => null]);
}

// 3. Callback body: the JSON object the widget's data-onauth handler
// forwards ({id_token}). The legacy HMAC shape ({auth_date, hash, ...})
// is retired on purpose.
$rawBody = file_get_contents('php://input');
$payload = $rawBody === false ? null : json_decode($rawBody, true);
if (!is_array($payload)) {
    respond_json(400, ['status' => false, 'msg' => 'Payload invalid', 'token' => null]);
}
$widgetTokenPrefix = isset($payload['id_token']) && is_string($payload['id_token'])
    ? substr(str_replace(['.', ''], '', $payload['id_token']), 0, 32)
    : '';
if (array_key_exists('auth_date', $payload) || array_key_exists('hash', $payload)) {
    respond_json(400, ['status' => false, 'msg' => 'legacy widget retired', 'token' => null]);
}
$idToken = isset($payload['id_token']) && is_string($payload['id_token']) ? trim($payload['id_token']) : '';
if ($idToken === '') {
    respond_json(400, ['status' => false, 'msg' => 'Payload invalid', 'token' => null]);
}

// 4. Per-IP rate limit before the token check (brute-force bound).
$ipLimit = rate_limit_check($pdo, 'widget_verify_ip', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 300);
if (!$ipLimit['allowed']) {
    respond_json(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $ipLimit['retry_after'], 'token' => null]);
}

// 5. JWKS (1h file cache; fail closed to 503 without a token) + RS256
// signature/claim verification. Any claim failure is a 400: a signed
// token that does not match this install's client id is simply unusable.
$jwksKeys = load_telegram_oidc_jwks(__DIR__ . '/../storage/cache');
if ($jwksKeys === null) {
    respond_json(503, ['status' => false, 'msg' => 'jwks_unavailable', 'token' => null]);
}
try {
    $claims = verify_telegram_oidc_id_token($idToken, $oidcClientId, $jwksKeys);
} catch (InvalidArgumentException $e) {
    respond_json(400, ['status' => false, 'msg' => $e->getMessage(), 'token' => null]);
}

// 6. Per-Telegram-id rate limit (mirrors verify.php). An id_token is a
// long-lived signed claim (no single-use store): the 12h bearer rotation
// plus this per-id bound limits abuse of a captured token.
$userId = $claims['id'];
$idLimit = rate_limit_check($pdo, 'widget_verify_id', 'id:' . $userId, 10, 300);
if (!$idLimit['allowed']) {
    respond_json(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $idLimit['retry_after'], 'token' => null]);
}
rate_limit_cleanup($pdo);

// 7. User resolution. Create-on-first-login copies the bot's first-contact
// defaults (index.php insert) so a widget-created user is indistinguishable
// from a bot-created one. No block check and no channel check at issuance
// (parity with verify.php: block is enforced per-request in miniapp, the
// channel gate is a purchase gate).
$userRecord = select("user", "*", "id", $userId, "select");
if (!$userRecord) {
    $date = time();
    $valueverify = $setting['verifystart'] != "onverify" ? 1 : 0;
    $codeInvitation = bin2hex(random_bytes(6));
    $stmt = $pdo->prepare("INSERT IGNORE INTO user (id, step, limit_usertest, User_Status, number, Balance, pagenumber, username, agent, message_count, last_message_time, affiliates, affiliatescount, cardpayment, number_username, namecustom, register, verify, codeInvitation, pricediscount, maxbuyagent, joinchannel, score, status_cron) VALUES (?, 'none', ?, 'Active', 'none', '0', '1', ?, 'f', '0', '0', '0', '0', ?, '100', 'none', ?, ?, ?, '0', '0', '0', '0', '1')");
    $stmt->execute([$userId, $setting['limit_usertest_all'], $claims['username'], $setting['showcard'], $date, $valueverify, $codeInvitation]);
    if ($stmt->rowCount() > 0) {
        clearSelectCache('user');
    }
}

// 8. The identical 12h bearer token as the Telegram flow (reuse-if-valid;
// conditional rotation).
try {
    $token = issue_miniapp_token($pdo, $userId);
} catch (RuntimeException $e) {
    respond_json(500, ['status' => false, 'msg' => $e->getMessage(), 'token' => null]);
}

// 9. Respond (user_id is additive to this endpoint only; verify.php's
// shape is untouched).
respond_json(200, [
    'status' => true,
    'msg' => 'User verified',
    'token' => $token,
    'user_id' => $userId,
]);
