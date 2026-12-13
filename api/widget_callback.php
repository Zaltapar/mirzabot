<?php

// GET /api/widget_callback — Telegram OIDC redirect-flow callback (browser
// mode). Telegram redirects the browser here after the user approves (or
// denies) on oauth.telegram.org:
//
//   ?code=<code>&state=<state>     approved — exchange + verify + issue
//   ?error=<error>&state=<state>   denied — bounce back to the app
//
// Success: the issued 12h bearer goes into a one-time bridge row and the
// browser is redirected to /app/?oidc_bridge=<id>; the SPA exchanges the id
// once via api/widget_login.php {action:'bridge'} (the token itself never
// travels in a URL or a JS-readable cookie).
// Failure: every path audits to widget_verify_log (oauth_state_bad /
// oauth_exchange_failed / oauth_verify_failed / oauth_error) and redirects
// to /app/?auth=failed&reason=<slug>, which the SPA surfaces once in the
// login card and strips from the URL.
//
// The code exchange uses the stored OIDC client secret server-side (Basic
// auth); the returned id_token is verified with the SAME RS256 verifier as
// api/widget_verify.php (verify_telegram_oidc_id_token, aud = client id).

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../lib/rate_limit.php';
require_once __DIR__ . '/utils.php';

date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', 'error_log');

if (!function_exists('widget_callback_audit')) {
    function widget_callback_audit(PDO $pdo, string $event, int $status, string $msg): void
    {
        try {
            $stmt = $pdo->prepare("INSERT INTO widget_verify_log (time, event, status, msg, token_prefix, ip) VALUES (?, ?, ?, ?, '', ?)");
            $stmt->execute([date('Y/m/d H:i:s'), $event, $status, mb_substr($msg, 0, 120), $_SERVER['REMOTE_ADDR'] ?? '']);
        } catch (Throwable $e) {
            error_log('widget_callback audit: ' . $e->getMessage());
        }
    }
}

$redirect = static function (array $query) use ($domainhosts): void {
    header('Location: ' . oidc_app_url($domainhosts, $query), true, 302);
    exit;
};

$fail = static function (string $event, string $msg, string $reason, int $status) use ($pdo, $redirect): void {
    widget_callback_audit($pdo, $event, $status, $msg);
    $redirect(['auth' => 'failed', 'reason' => $reason]);
};

// 0. GET only.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo 'Method invalid; must be GET';
    exit;
}

// 1. Kill switch (identical to widget_verify): browser login default-off,
// and it needs an OIDC client id (+ secret, for the code exchange).
$setting = select('setting', '*');
if ((string) ($setting['browser_login_enabled'] ?? '0') !== '1') {
    $fail('oauth_state_bad', 'feature off', 'feature_off', 403);
}
$oidcClientId = preg_replace('/\D+/', '', (string) ($setting['oidc_client_id'] ?? ''));
$oidcClientSecret = (string) ($setting['oidc_client_secret'] ?? '');
if ($oidcClientId === '' || $oidcClientSecret === '') {
    $fail('oauth_state_bad', 'feature off', 'feature_off', 403);
}

// 2. Telegram-side denial/error: no code to exchange.
$error = isset($_GET['error']) && is_scalar($_GET['error']) ? (string) $_GET['error'] : '';
if ($error !== '') {
    $fail('oauth_error', $error, 'oauth_error', 400);
}

$code = isset($_GET['code']) && is_scalar($_GET['code']) ? trim((string) $_GET['code']) : '';
$state = isset($_GET['state']) && is_scalar($_GET['state']) ? trim((string) $_GET['state']) : '';
if ($code === '' || $state === '' || !preg_match('/\A[0-9a-f]{32}\z/', $state)) {
    $fail('oauth_state_bad', 'missing code/state', 'state_bad', 400);
}

// 3. Per-IP rate limit before the token-point work (brute-force bound).
// Fail closed: a limiter DB failure rejects instead of opening the door.
$ipLimit = rate_limit_check($pdo, 'widget_callback_ip', 'ip:' . (api_client_ip() ?: 'unknown'), 30, 300, true);
if (!$ipLimit['allowed']) {
    $fail('oauth_state_bad', 'Too many requests', 'rate_limited', 429);
}

// 4. Consume the state exactly once (wrong/expired/replayed all lose here).
$verifier = oidc_consume_state($pdo, $state, time());
if ($verifier === null) {
    $fail('oauth_state_bad', 'state missing, expired, or already used', 'state_bad', 400);
}

// 5. Exchange the code server-side (Basic auth with the stored secret).
// The token URL is resolved AT CALL TIME (the regression harness's php -S
// router overrides it per request via MIRZA_OIDC_TOKEN_URL; note putenv()
// is per-request under php -S, so the router must set it in the SAME
// request that runs this file — the harness does).
$idToken = oidc_exchange_code($code, $verifier, $oidcClientId, $oidcClientSecret, oidc_callback_url($domainhosts), oidc_token_url());
if ($idToken === null) {
    $fail('oauth_exchange_failed', 'code exchange failed', 'code_exchange', 502);
}

// 6. Verify the id_token with the shared RS256 verifier (iss/aud/exp/iat).
$jwksKeys = load_telegram_oidc_jwks(__DIR__ . '/../storage/cache');
if ($jwksKeys === null) {
    $fail('oauth_verify_failed', 'jwks_unavailable', 'jwks_unavailable', 503);
}
try {
    $claims = verify_telegram_oidc_id_token($idToken, $oidcClientId, $jwksKeys);
} catch (InvalidArgumentException $e) {
    $fail('oauth_verify_failed', $e->getMessage(), 'verify_failed', 400);
}

// 7. Per-Telegram-id rate limit (mirrors widget_verify).
$userId = $claims['id'];
$idLimit = rate_limit_check($pdo, 'widget_verify_id', 'id:' . $userId, 10, 300, true);
if (!$idLimit['allowed']) {
    $fail('oauth_verify_failed', 'Too many requests', 'rate_limited', 429);
}
rate_limit_cleanup($pdo);

// 8. Upsert + issue the identical 12h bearer (shared helper), then park it
// behind a one-time bridge id and bounce to the app. Blocked users are
// rejected inside the helper and bounce back as verify_failed (the SPA's
// allow-list has no blocked slug; no bridge row is created).
try {
    $token = oidc_upsert_and_issue($pdo, $setting, $claims);
} catch (InvalidArgumentException $e) {
    // Map only the blocked-identity rejection; any future invalid input
    // must not be misreported as "user blocked".
    $blocked = $e->getMessage() === 'user blocked';
    $fail('oauth_verify_failed', $blocked ? 'user blocked' : 'verification failed', 'verify_failed', 400);
} catch (RuntimeException $e) {
    $fail('oauth_verify_failed', $e->getMessage(), 'issue_failed', 500);
}
$bridgeId = bin2hex(random_bytes(16));
oidc_store_bridge($pdo, $bridgeId, $token, $userId, time());
$redirect(['oidc_bridge' => $bridgeId]);
