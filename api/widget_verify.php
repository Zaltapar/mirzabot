<?php

// POST /api/widget_verify — Telegram Login Widget (browser mode) verification.
// The only server-side trust root for browser logins: a payload is
// authenticated exclusively by its HMAC signature over the widget fields
// (api/login_widget.php::validate_telegram_login_widget). Everything here is
// behind the default-off browser_login_enabled setting; with it off the
// response shape and behavior are indistinguishable from pre-feature.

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
    function respond_json(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// 0. POST only.
if ((($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')) {
    respond_json(405, ['status' => false, 'msg' => 'Method invalid; must be POST', 'token' => null]);
}

// 1. Kill switch: browser login is default-off. With it off the public
// catalog is closed and this endpoint rejects everything (rollback story).
$setting = select("setting", "*");
if ((string) ($setting['browser_login_enabled'] ?? '0') !== '1') {
    respond_json(403, ['status' => false, 'msg' => 'Browser login disabled', 'token' => null]);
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

// 3. Widget callback body: the JSON object the widget's data-onauth
// callback receives (id, first_name?, last_name?, username?, photo_url?,
// auth_date, hash).
$rawBody = file_get_contents('php://input');
$payload = $rawBody === false ? null : json_decode($rawBody, true);
if (!is_array($payload)) {
    respond_json(400, ['status' => false, 'msg' => 'Payload invalid', 'token' => null]);
}

// 4. Per-IP rate limit before the hash check (brute-force bound).
$ipLimit = rate_limit_check($pdo, 'widget_verify_ip', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 300);
if (!$ipLimit['allowed']) {
    respond_json(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $ipLimit['retry_after'], 'token' => null]);
}

// 5. Signature + freshness via the shared validator (strict field
// allow-list; only verified fields may escape this point).
try {
    $verified = validate_telegram_login_widget($payload, $APIKEY);
} catch (InvalidArgumentException $e) {
    $statusCode = strpos($e->getMessage(), 'missing: ') === 0 ? 400 : 403;
    respond_json($statusCode, ['status' => false, 'msg' => $e->getMessage(), 'token' => null]);
}

// 6. Single-use replay store: a captured payload cannot mint repeated
// tokens. A network retry with the same payload fails closed — the user
// clicks the widget again for a fresh payload.
if (!claim_widget_replay_once($pdo, (string) $verified['hash'], time())) {
    respond_json(403, ['status' => false, 'msg' => 'Payload already used', 'token' => null]);
}

// 7. Per-Telegram-id rate limit (mirrors verify.php).
$idLimit = rate_limit_check($pdo, 'widget_verify_id', 'id:' . $verified['id'], 10, 300);
if (!$idLimit['allowed']) {
    respond_json(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $idLimit['retry_after'], 'token' => null]);
}
rate_limit_cleanup($pdo);

// 8. User resolution. Create-on-first-login copies the bot's first-contact
// defaults (index.php insert) so a widget-created user is indistinguishable
// from a bot-created one. No block check and no channel check at issuance
// (parity with verify.php: block is enforced per-request in miniapp, the
// channel gate is a purchase gate).
$userId = (string) $verified['id'];
$userRecord = select("user", "*", "id", $userId, "select");
if (!$userRecord) {
    $date = time();
    $valueverify = $setting['verifystart'] != "onverify" ? 1 : 0;
    $codeInvitation = bin2hex(random_bytes(6));
    $widgetUsername = isset($verified['username']) && is_scalar($verified['username']) ? (string) $verified['username'] : '';
    $stmt = $pdo->prepare("INSERT IGNORE INTO user (id, step, limit_usertest, User_Status, number, Balance, pagenumber, username, agent, message_count, last_message_time, affiliates, affiliatescount, cardpayment, number_username, namecustom, register, verify, codeInvitation, pricediscount, maxbuyagent, joinchannel, score, status_cron) VALUES (?, 'none', ?, 'Active', 'none', '0', '1', ?, 'f', '0', '0', '0', '0', ?, '100', 'none', ?, ?, ?, '0', '0', '0', '0', '1')");
    $stmt->execute([$userId, $setting['limit_usertest_all'], $widgetUsername, $setting['showcard'], $date, $valueverify, $codeInvitation]);
    if ($stmt->rowCount() > 0) {
        clearSelectCache('user');
    }
}

// 9. The identical 12h bearer token as the Telegram flow (reuse-if-valid;
// conditional rotation).
try {
    $token = issue_miniapp_token($pdo, $userId);
} catch (RuntimeException $e) {
    respond_json(500, ['status' => false, 'msg' => $e->getMessage(), 'token' => null]);
}

// 10. Respond (user_id is additive to this endpoint only; verify.php's
// shape is untouched).
respond_json(200, [
    'status' => true,
    'msg' => 'User verified',
    'token' => $token,
    'user_id' => $userId,
]);
