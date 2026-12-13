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
// Fail closed: a limiter DB failure rejects instead of opening the door.
$ipLimit = rate_limit_check($pdo, 'widget_verify_ip', 'ip:' . (api_client_ip() ?: 'unknown'), 30, 300, true);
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

// 6. Single-use claim: a presented id_token may be exchanged exactly
// once. The claim TTL covers the token's remaining lifetime (exp, plus
// the verifier's 60s exp leeway), so a captured token cannot be replayed
// after the first exchange. Fail closed on a store error.
$userId = $claims['id'];
$now = time();
$replayTtl = max(60, ((int) ($claims['exp'] ?? 0)) - $now + 120);
try {
    $firstUse = claim_widget_replay_once($pdo, $idToken, $now, $replayTtl);
} catch (Throwable $e) {
    error_log('widget_verify replay store: ' . $e->getMessage());
    $firstUse = false;
}
if (!$firstUse) {
    respond_json(400, ['status' => false, 'msg' => 'token replayed', 'token' => null]);
}

// 7. Per-Telegram-id rate limit (mirrors verify.php).
$idLimit = rate_limit_check($pdo, 'widget_verify_id', 'id:' . $userId, 10, 300, true);
if (!$idLimit['allowed']) {
    respond_json(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $idLimit['retry_after'], 'token' => null]);
}
rate_limit_cleanup($pdo);

// 8. User resolution + bearer issuance: shared with the redirect
// callback (oidc_upsert_and_issue in api/login_widget.php, extracted
// verbatim from the steps that used to live here). Blocked users are
// rejected inside the helper (InvalidArgumentException 'user blocked').
try {
    $token = oidc_upsert_and_issue($pdo, $setting, $claims);
} catch (InvalidArgumentException $e) {
    // Map only the blocked-identity rejection; any future invalid input
    // must not be misreported as "user blocked".
    respond_json(400, ['status' => false, 'msg' => $e->getMessage() === 'user blocked' ? 'user blocked' : 'verification failed', 'token' => null]);
} catch (RuntimeException $e) {
    respond_json(500, ['status' => false, 'msg' => $e->getMessage(), 'token' => null]);
}

// 9. Respond (audit row written by respond_json's tail for non-200s;
// user_id is additive to this endpoint only; verify.php's
// shape is untouched).
respond_json(200, [
    'status' => true,
    'msg' => 'User verified',
    'token' => $token,
    'user_id' => $userId,
]);
