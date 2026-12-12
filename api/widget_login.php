<?php

// POST /api/widget_login — Telegram OIDC redirect-flow endpoints (browser
// mode). Two actions in one JSON body:
//
//   {action: 'start'}   → {status, msg, auth_url}
//       Mints a PKCE pair + CSRF state, persists state+verifier for 10
//       minutes, and returns the Telegram authorize URL. The SPA navigates
//       the WHOLE tab to it (same-tab redirect — no popup, no postMessage).
//   {action: 'bridge', bridge: '<id>'}
//       → {status, msg, token, user_id}
//       Atomically consumes (SELECT + DELETE) the one-time row the
//       callback left behind, so the bearer token never travels in a URL
//       or a JS-readable cookie. A bridge id can be exchanged once only.
//
// Kill-switch + Origin gating mirror api/widget_verify.php exactly
// (browser_login_enabled=1 AND oidc_client_id non-empty, same-origin only,
// no CORS headers ever). The 'start' action additionally needs the stored
// client secret (server-side only; never echoed).

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../lib/rate_limit.php';
require_once __DIR__ . '/utils.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', 'error_log');

if (!function_exists('widget_login_respond')) {
    function widget_login_respond(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// 0. POST only.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    widget_login_respond(405, ['status' => false, 'msg' => 'Method invalid; must be POST']);
}

// 1. Kill switch (identical to widget_verify): browser login default-off,
// and it needs an OIDC client id. Either missing => feature off.
$setting = select('setting', '*');
if ((string) ($setting['browser_login_enabled'] ?? '0') !== '1') {
    widget_login_respond(403, ['status' => false, 'msg' => 'feature off']);
}
$oidcClientId = preg_replace('/\D+/', '', (string) ($setting['oidc_client_id'] ?? ''));
if ($oidcClientId === '') {
    widget_login_respond(403, ['status' => false, 'msg' => 'feature off']);
}

// 2. Origin/Referer host must match the install domain (same-origin only).
$expectedHost = parse_url('//' . $domainhosts, PHP_URL_HOST) ?: $domainhosts;
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin === '') {
    $origin = (string) ($_SERVER['HTTP_REFERER'] ?? '');
}
$originHost = parse_url($origin, PHP_URL_HOST) ?: '';
if ($originHost === '' || strcasecmp($originHost, $expectedHost) !== 0) {
    widget_login_respond(403, ['status' => false, 'msg' => 'Origin invalid']);
}

// 3. Action dispatch.
$rawBody = file_get_contents('php://input');
$payload = $rawBody === false ? null : json_decode($rawBody, true);
if (!is_array($payload)) {
    widget_login_respond(400, ['status' => false, 'msg' => 'Payload invalid']);
}
$action = isset($payload['action']) && is_scalar($payload['action']) ? (string) $payload['action'] : '';

if ($action === 'start') {
    $oidcClientSecret = (string) ($setting['oidc_client_secret'] ?? '');
    if ($oidcClientSecret === '') {
        widget_login_respond(403, ['status' => false, 'msg' => 'feature off']);
    }
    $ipLimit = rate_limit_check($pdo, 'widget_login_ip', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 10, 300);
    if (!$ipLimit['allowed']) {
        widget_login_respond(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $ipLimit['retry_after']]);
    }
    $pair = oidc_pkce_pair();
    $state = bin2hex(random_bytes(16));
    oidc_store_state($pdo, $state, $pair['verifier'], time());
    $authUrl = oidc_build_auth_url(
        (int) $oidcClientId,
        oidc_callback_url($domainhosts),
        ['openid', 'profile', 'telegram:bot_access'],
        $state,
        $pair['challenge']
    );
    widget_login_respond(200, ['status' => true, 'msg' => 'auth_url', 'auth_url' => $authUrl]);
}

if ($action === 'bridge') {
    $bridgeId = isset($payload['bridge']) && is_string($payload['bridge']) ? trim($payload['bridge']) : '';
    if ($bridgeId === '' || !preg_match('/\A[0-9a-f]{32}\z/', $bridgeId)) {
        widget_login_respond(400, ['status' => false, 'msg' => 'bridge invalid']);
    }
    $ipLimit = rate_limit_check($pdo, 'widget_bridge_ip', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 300);
    if (!$ipLimit['allowed']) {
        widget_login_respond(429, ['status' => false, 'msg' => 'Too many requests', 'retry_after' => $ipLimit['retry_after']]);
    }
    $row = oidc_consume_bridge($pdo, $bridgeId, time());
    if ($row === null) {
        widget_login_respond(400, ['status' => false, 'msg' => 'bridge invalid']);
    }
    widget_login_respond(200, [
        'status' => true,
        'msg' => 'User verified',
        'token' => $row['token'],
        'user_id' => $row['user_id'],
    ]);
}

widget_login_respond(400, ['status' => false, 'msg' => 'action invalid']);
