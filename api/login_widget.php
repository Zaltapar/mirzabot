<?php

// Pure helpers for the Telegram Login Widget (browser mode). This file has no
// requires of its own (no config.php / function.php bootstrap), so the test
// suite can include it in a bare CLI environment. api/utils.php loads it,
// which is how endpoint callers pick these functions up.

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

/**
 * Validate a legacy Telegram Login Widget callback (data-onauth object).
 *
 * Algorithm (core.telegram.org/widgets/login-legacy): the data-check-string
 * is the sorted `key=value` lines of every received field except `hash`,
 * joined with "\n" (0x0A); the secret key is the raw SHA-256 digest of the
 * bot token; `hash` must equal hex(HMAC-SHA256(data_check_string, key)).
 * This is intentionally NOT the mini-app key derivation
 * (HMAC-SHA256('WebAppData', $botToken)) used by api/verify.php.
 *
 * Only the official widget fields are considered (strict allow-list); extra
 * POST fields can neither break the signature nor smuggle parameters.
 * Non-scalar optional fields are dropped from both the canonical string and
 * the returned value (never cast), so callers never hit array-to-string
 * warnings. `id` from an unverified payload never escapes this function:
 * any failure throws before a return.
 *
 * Freshness: now - 300 <= auth_date <= now + 60 (5-minute window, 60s
 * future skew); the $now parameter exists so tests are deterministic.
 *
 * @return array the verified scalar allow-listed fields (id, auth_date, hash,
 *               and present scalar optional fields)
 * @throws InvalidArgumentException on any failure; a missing/invalid
 *         required field throws with the message prefix `missing: <field>`
 */
function validate_telegram_login_widget(array $payload, string $botToken, ?int $now = null): array
{
    $now = $now === null ? time() : $now;

    $allowed = ['id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date', 'hash'];
    $fields = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $payload)) {
            $fields[$key] = $payload[$key];
        }
    }

    if (!array_key_exists('id', $fields) || !is_numeric($fields['id'])) {
        throw new InvalidArgumentException('missing: id');
    }
    if (!array_key_exists('auth_date', $fields) || !is_numeric($fields['auth_date'])) {
        throw new InvalidArgumentException('missing: auth_date');
    }
    $receivedHash = isset($fields['hash']) && is_scalar($fields['hash']) ? (string) $fields['hash'] : '';
    if (!preg_match('/\A[0-9a-f]{64}\z/i', $receivedHash)) {
        throw new InvalidArgumentException('missing: hash');
    }

    $check = [];
    foreach ($fields as $key => $value) {
        if ($key === 'hash') {
            continue;
        }
        if (!is_scalar($value) || $value === null || $value === '') {
            continue; // parity with api/verify.php:87-90; non-scalar optionals are dropped
        }
        $check[$key] = (string) $value;
    }
    ksort($check);
    $lines = [];
    foreach ($check as $key => $value) {
        $lines[] = $key . '=' . $value;
    }
    $dataCheckString = implode("\n", $lines);

    $secretKey = hash('sha256', $botToken, true);
    $calculatedHash = hash_hmac('sha256', $dataCheckString, $secretKey);
    if (!hash_equals($calculatedHash, strtolower($receivedHash))) {
        throw new InvalidArgumentException('Telegram login widget signature is invalid');
    }

    $authDate = (int) $fields['auth_date'];
    if ($authDate < $now - 300) {
        throw new InvalidArgumentException('Telegram login widget auth_date is stale');
    }
    if ($authDate > $now + 60) {
        throw new InvalidArgumentException('Telegram login widget auth_date is from the future');
    }

    $verified = [];
    foreach ($fields as $key => $value) {
        if (is_scalar($value)) {
            $verified[$key] = $key === 'hash' ? strtolower((string) $value) : $value;
        }
    }

    return $verified;
}

/**
 * Issue (or reuse) the 12h mini-app bearer token for a user, with
 * conditional rotation. Extracted verbatim from api/verify.php:272-295;
 * the two failure responses there became RuntimeExceptions carrying the
 * same messages (`Failed to generate session token`,
 * `Could not issue a token`).
 *
 * @throws RuntimeException on random failure or an empty post-rotation read
 */
function issue_miniapp_token(PDO $pdo, string $userId): string
{
    $tokenTtl = 43200; // 12 hours
    $existing = select('user', 'token, token_expires_at', 'id', $userId, 'select');
    $currentToken = is_array($existing) ? (string) ($existing['token'] ?? '') : '';
    $currentExpiry = is_array($existing) ? (int) ($existing['token_expires_at'] ?? 0) : 0;
    if ($currentToken === '' || $currentExpiry <= time()) {
        try {
            $randomString = bin2hex(random_bytes(20));
        } catch (Exception $exception) {
            error_log('Failed to generate random token: ' . $exception->getMessage());
            throw new RuntimeException('Failed to generate session token');
        }
        $expiresAt = time() + $tokenTtl;
        $rotate = $pdo->prepare("UPDATE user SET token = ?, token_expires_at = ? WHERE id = ? AND (token IS NULL OR token = '' OR token_expires_at IS NULL OR token_expires_at <= ?)");
        $rotate->execute([$randomString, $expiresAt, $userId, time()]);
    }
    $fresh = select('user', 'token', 'id', $userId, 'select', ['cache' => false]);
    $randomString = (string) (is_array($fresh) ? ($fresh['token'] ?? '') : '');
    if ($randomString === '') {
        throw new RuntimeException('Could not issue a token');
    }

    return $randomString;
}

/**
 * Claim a credential as used (single-use replay store). Prunes expired
 * rows opportunistically, then INSERT IGNORE of sha256(credential) with
 * expires_at = $now + $ttlSeconds. Used by the legacy raw-id_token door
 * (api/widget_verify.php) with the TTL covering the token's exp.
 *
 * @return bool false when the row already existed (replay), true on first claim
 */
function claim_widget_replay_once(PDO $pdo, string $receivedHash, int $now, int $ttlSeconds = 300): bool
{
    $ttlSeconds = max(1, $ttlSeconds);
    $prune = $pdo->prepare('DELETE FROM widget_replay WHERE expires_at <= ?');
    $prune->execute([$now]);

    $claim = $pdo->prepare('INSERT IGNORE INTO widget_replay (hash, expires_at) VALUES (?, ?)');
    $claim->execute([hash('sha256', $receivedHash), $now + $ttlSeconds]);

    return $claim->rowCount() === 1;
}

// ---------------------------------------------------------------------------
// OIDC Login Widget (core.telegram.org/widgets/login): id_token verification.
//
// The new widget hands back a JWT id_token signed with an RSA key published
// at https://oauth.telegram.org/.well-known/jwks.json. Verification is
// pure public-key: no composer dependency, no secret needed.
// ---------------------------------------------------------------------------

/** Base64url-decode (JWT segments are unpadded); null when malformed. */
function oidc_b64url_decode(string $value): ?string
{
    $padded = strtr($value, '-_', '+/');
    $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
    $bin = base64_decode($padded, true);

    return $bin === false ? null : $bin;
}

/** Base64url-encode without padding. */
function oidc_b64url_encode(string $binary): string
{
    return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
}

/** DER length octets (up to 16-bit lengths, enough for 8192-bit RSA). */
function oidc_der_len(int $length): string
{
    if ($length < 0x80) {
        return chr($length);
    }
    if ($length < 0x100) {
        return chr(0x81) . chr($length);
    }

    return chr(0x82) . chr($length >> 8) . chr($length & 0xFF);
}

/**
 * Build a SubjectPublicKeyInfo PEM from JWKS RSA components (n, e are
 * base64url). OpenSSL public keys are SPKI (rsaEncryption OID + a BIT
 * STRING wrapping the RSAPublicKey), not the bare RSAPublicKey sequence.
 * Returns null when the components are not decodable.
 */
function oidc_rsa_public_pem(string $nB64, string $eB64): ?string
{
    $n = oidc_b64url_decode($nB64);
    $e = oidc_b64url_decode($eB64);
    if ($n === null || $n === '' || $e === null || $e === '') {
        return null;
    }
    // DER integers are signed two's-complement: pad when a component
    // carries the high bit (always possible for n, unusual for e).
    if (ord($n[0]) >= 0x80) {
        $n = "\x00" . $n;
    }
    if (ord($e[0]) >= 0x80) {
        $e = "\x00" . $e;
    }
    $intN = chr(0x02) . oidc_der_len(strlen($n)) . $n;
    $intE = chr(0x02) . oidc_der_len(strlen($e)) . $e;
    $rsaPub = chr(0x30) . oidc_der_len(strlen($intN . $intE)) . $intN . $intE;
    // SubjectPublicKeyInfo = SEQUENCE( AlgorithmIdentifier, BIT STRING )
    // where AlgorithmIdentifier = SEQUENCE( OID rsaEncryption, NULL ).
    $algId = chr(0x30) . chr(13)
        . chr(0x06) . chr(9) . "\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01" // 1.2.840.113549.1.1.1
        . chr(0x05) . chr(0);
    $bitString = chr(0x03) . oidc_der_len(strlen($rsaPub) + 1) . chr(0) . $rsaPub;
    $spki = chr(0x30) . oidc_der_len(strlen($algId . $bitString)) . $algId . $bitString;
    $pem = '-----BEGIN PUBLIC KEY-----' . "\n"
        . chunk_split(base64_encode($spki), 64, "\n")
        . '-----END PUBLIC KEY-----' . "\n";
    $key = @openssl_pkey_get_public($pem);

    return $key === false ? null : $pem;
}

/**
 * Fetch the Telegram OIDC JWKS into a 1h file cache and return its `keys`
 * array; null when the fetch failed and no usable cache exists.
 *
 * $url and $now are injected only by the test harness (the portable seam);
 * production calls pass nothing and use the canonical URL. The cache file
 * is `<cacheDir>/telegram_oidc_jwks.json` as {"fetched_at": int, "keys": []}.
 */
function load_telegram_oidc_jwks(string $cacheDir, ?string $url = null, ?int $now = null): ?array
{
    $url = $url ?? 'https://oauth.telegram.org/.well-known/jwks.json';
    $now = $now === null ? time() : $now;
    $cachePath = rtrim($cacheDir, '/') . '/telegram_oidc_jwks.json';
    $cacheTtl = 3600;

    $cached = @file_get_contents($cachePath);
    if ($cached !== false && $cached !== '') {
        $parsed = json_decode($cached, true);
        if (is_array($parsed) && isset($parsed['fetched_at'], $parsed['keys']) && is_array($parsed['keys'])
            && ($now - (int) $parsed['fetched_at']) < $cacheTtl
        ) {
            return $parsed['keys'];
        }
    }

    $context = stream_context_create([
        'http' => [
            'timeout' => 10,
            'ignore_errors' => true,
            'header' => "User-Agent: mirza-bot-widget/1.0\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false || $body === '') {
        return null;
    }
    $jwks = json_decode($body, true);
    if (!is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys']) || $jwks['keys'] === []) {
        return null;
    }
    if (!is_dir($cacheDir) && @mkdir($cacheDir, 0775, true)) {
        // best effort: an unwritable cache dir is not fatal
    }
    if (is_dir($cacheDir)) {
        @file_put_contents($cachePath, json_encode(['fetched_at' => $now, 'keys' => $jwks['keys']]));
    }

    return $jwks['keys'];
}

/**
 * Verify a Telegram OIDC id_token (RS256 only) against a JWKS `keys` array.
 *
 * Checks, in order: well-formed JWT; alg pinned to RS256 (any ES256/Ed25519
 * variant or "none" is rejected before signature work); a JWKS key with
 * matching kid (first key when the header has no kid); RSA signature via
 * openssl_verify(SHA256) over a public key rebuilt from the JWKS n/e;
 * iss === https://oauth.telegram.org; aud matching $expectedAud (string OR
 * int-cast compare; aud may be a string or an array); exp > now - 60;
 * iat present and <= now + 60; a numeric user id (`user.id` claim with a
 * top-level `id` fallback — real tokens carry the claims flat) and a
 * username (`user.username`, else the flat `preferred_username`).
 *
 * @return array{id: string, username: string, first_name: string, last_name: string}
 * @throws InvalidArgumentException on any failure
 */
function verify_telegram_oidc_id_token(string $jwt, string $expectedAud, array $jwks, ?int $now = null): array
{
    $now = $now === null ? time() : $now;

    $segments = explode('.', $jwt);
    if (count($segments) !== 3 || $segments[0] === '' || $segments[1] === '' || $segments[2] === '') {
        throw new InvalidArgumentException('JWT malformed');
    }
    [$headerB64, $payloadB64, $signatureB64] = $segments;
    $header = json_decode(oidc_b64url_decode($headerB64) ?? '', true);
    $payload = json_decode(oidc_b64url_decode($payloadB64) ?? '', true);
    if (!is_array($header) || !is_array($payload)) {
        throw new InvalidArgumentException('JWT malformed');
    }

    // Pin the algorithm: RS256 or nothing (ES*/Ed*/none would be forgery
    // vectors or unsupported key types).
    if ((string) ($header['alg'] ?? '') !== 'RS256') {
        throw new InvalidArgumentException('set RS256');
    }

    // Key selection: kid when present, otherwise the single key.
    $kid = isset($header['kid']) ? (string) $header['kid'] : '';
    $keys = is_array($jwks['keys'] ?? null) ? $jwks['keys'] : $jwks;
    $rsaKey = null;
    foreach ($keys as $candidate) {
        if (!is_array($candidate) || (string) ($candidate['kty'] ?? '') !== 'RSA') {
            continue;
        }
        if ($kid !== '' && (string) ($candidate['kid'] ?? '') !== $kid) {
            continue;
        }
        $rsaKey = $candidate;
        break;
    }
    if ($rsaKey === null) {
        throw new InvalidArgumentException('jwks key missing');
    }

    $signature = oidc_b64url_decode($signatureB64);
    if ($signature === null || $signature === '') {
        throw new InvalidArgumentException('JWT signature malformed');
    }
    $publicPem = oidc_rsa_public_pem((string) ($rsaKey['n'] ?? ''), (string) ($rsaKey['e'] ?? ''));
    $publicKey = $publicPem === null ? null : openssl_pkey_get_public($publicPem);
    if ($publicKey === null) {
        throw new InvalidArgumentException('jwks key invalid');
    }
    if (openssl_verify($headerB64 . '.' . $payloadB64, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
        throw new InvalidArgumentException('JWT signature invalid');
    }

    if ((string) ($payload['iss'] ?? '') !== 'https://oauth.telegram.org') {
        throw new InvalidArgumentException('issuer invalid');
    }

    // aud may be a string or an array; accept a string match or an
    // int-cast match (the client id is numeric).
    $audiences = (array) ($payload['aud'] ?? []);
    $audienceOk = false;
    foreach ($audiences as $audience) {
        $audience = (string) $audience;
        if ($audience === $expectedAud || (is_numeric($audience) && is_numeric($expectedAud) && (int) $audience === (int) $expectedAud)) {
            $audienceOk = true;
            break;
        }
    }
    if (!$audienceOk) {
        throw new InvalidArgumentException('audience invalid');
    }

    if (!is_numeric($payload['exp'] ?? null)) {
        throw new InvalidArgumentException('JWT exp missing');
    }
    if ((int) $payload['exp'] <= $now - 60) {
        throw new InvalidArgumentException('token expired');
    }
    if (!array_key_exists('iat', $payload) || !is_numeric($payload['iat'])) {
        throw new InvalidArgumentException('JWT iat missing');
    }
    if ((int) $payload['iat'] > $now + 60) {
        throw new InvalidArgumentException('token from the future');
    }

    // Real Telegram id_tokens carry the user claims flat (`id`,
    // `preferred_username`); the legacy widget shape nested them under
    // `user`. Both must resolve the same upsert values.
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $userId = $user['id'] ?? $payload['id'] ?? null;
    if (!is_numeric($userId) || (int) $userId <= 0) {
        throw new InvalidArgumentException('user id missing');
    }
    $username = $user['username'] ?? $payload['preferred_username'] ?? null;

    return [
        'id' => (string) $userId,
        'username' => is_scalar($username) ? (string) $username : '',
        'first_name' => is_scalar($user['first_name'] ?? null) ? (string) $user['first_name'] : '',
        'last_name' => is_scalar($user['last_name'] ?? null) ? (string) $user['last_name'] : '',
        // Expiry is exported so replay stores can size their TTL to it.
        'exp' => (int) $payload['exp'],
    ];
}

// ---------------------------------------------------------------------------
// OIDC redirect flow (Authorization Code + PKCE S256): the popup widget
// hand-back (telegram-login.js postMessage) proved unreliable in production,
// so browser login now navigates the WHOLE tab to oauth.telegram.org and
// returns through api/widget_callback.php. The id_token verification above
// (verify_telegram_oidc_id_token / load_telegram_oidc_jwks) is unchanged and
// reused verbatim by the callback.
// ---------------------------------------------------------------------------

/**
 * Canonical OIDC callback URL for the redirect flow (BotFather Redirect
 * URI). Extensionless on purpose: api/.htaccess canonicalizes .php URLs
 * to the extensionless form with a cacheable 301, and the internal
 * rewrite serves /api/widget_callback from widget_callback.php — so
 * login never depends on a 301 preserving the ?code&state query. This
 * single helper feeds BOTH the auth URL (widget_login 'start') and the
 * token-exchange redirect_uri (widget_callback), keeping them identical.
 */
function oidc_callback_url(string $domainhosts): string
{
    $host = parse_url('//' . $domainhosts, PHP_URL_HOST) ?: $domainhosts;

    return 'https://' . $host . '/api/widget_callback';
}

/** Absolute app URL (the shell at /app/index.php) with a query string. */
function oidc_app_url(string $domainhosts, array $query = []): string
{
    $host = parse_url('//' . $domainhosts, PHP_URL_HOST) ?: $domainhosts;
    $url = 'https://' . $host . '/app/';
    if ($query !== []) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    return $url;
}

/**
 * Fresh PKCE pair: `verifier` is 32 random bytes base64url-encoded (43
 * chars); `challenge` is base64url(sha256(verifier)) for S256.
 *
 * @return array{verifier: string, challenge: string}
 */
function oidc_pkce_pair(): array
{
    $verifier = oidc_b64url_encode(random_bytes(32));

    return [
        'verifier' => $verifier,
        'challenge' => oidc_b64url_encode(hash('sha256', $verifier, true)),
    ];
}

/**
 * Authorization URL for the Telegram OIDC endpoint. Scope is exactly
 * "openid profile telegram:bot_access" when the caller passes those scopes
 * (space-joined); no `phone` scope - we do not need the phone number, and
 * telegram:bot_access replaces the old widget's request-access=write ask.
 */
function oidc_build_auth_url(int $clientId, string $redirectUri, array $scope, string $state, string $challenge): string
{
    $params = [
        'client_id' => (string) $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => implode(' ', $scope),
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ];

    return 'https://oauth.telegram.org/auth?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Token endpoint URL; production default is Telegram's. The
 * MIRZA_OIDC_TOKEN_URL env var overrides it for the regression harness
 * (its php -S router stubs /oauth/token — same portable seam as the JWKS
 * cache seeding); it is never set in production.
 */
function oidc_token_url(?string $tokenUrl = null): string
{
    if ($tokenUrl !== null && $tokenUrl !== '') {
        return $tokenUrl;
    }
    // $_SERVER first: under `php -S`, `getenv()` does NOT see variables
    // putenv()'d by an earlier request (env is per-request), but $_SERVER
    // does carry process env. The harness sets MIRZA_OIDC_TOKEN_URL both
    // ways; production sets neither, so the Telegram default applies.
    // Hardened (Gemini review): the override is accepted ONLY for loopback
    // http URLs, so a production misconfiguration can never point the
    // client-secret exchange at an external/untrusted host.
    $serverVar = $_SERVER['MIRZA_OIDC_TOKEN_URL'] ?? null;
    if (is_string($serverVar) && preg_match('#\Ahttp://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?(/.*)?\z#', $serverVar)) {
        return $serverVar;
    }
    $env = getenv('MIRZA_OIDC_TOKEN_URL');
    if (is_string($env) && preg_match('#\Ahttp://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?(/.*)?\z#', $env)) {
        return $env;
    }

    return 'https://oauth.telegram.org/token';
}

/**
 * Exchange an authorization code for an id_token at the token endpoint
 * (Basic client credentials, per core.telegram.org/widgets/login). Returns
 * the id_token or null on any failure; nothing sensitive is logged.
 */
function oidc_exchange_code(string $code, string $verifier, string $clientId, string $clientSecret, string $redirectUri, ?string $tokenUrl = null): ?string
{
    $url = oidc_token_url($tokenUrl);
    $form = http_build_query([
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'client_id' => $clientId,
        'code_verifier' => $verifier,
    ]);
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n"
                . 'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret) . "\r\n"
                . "User-Agent: mirza-bot-widget/1.0\r\n",
            'content' => $form,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false || $body === '') {
        error_log('oidc_exchange_code: token endpoint unreachable or empty response');
        return null;
    }
    $payload = json_decode($body, true);
    $idToken = is_array($payload) ? ($payload['id_token'] ?? null) : null;
    if (!is_string($idToken) || $idToken === '') {
        // Log only the HTTP status / Telegram error code — never the raw
        // body head, which a misconfigured token URL could fill with
        // arbitrary (or sensitive) content.
        $errorCode = is_array($payload) && is_scalar($payload['error'] ?? null) ? (string) $payload['error'] : 'unknown';
        error_log('oidc_exchange_code: no id_token (telegram error: ' . $errorCode . ')');
        return null;
    }
    return $idToken;
}

/**
 * First-login user upsert + 12h bearer issuance for a verified OIDC claim
 * set. Extracted verbatim from api/widget_verify.php steps 7-8 so the
 * redirect callback and the legacy id_token endpoint share one
 * implementation (create-on-first-login copies the bot's first-contact
 * defaults; blocked users are rejected — see the parity note below).
 *
 * @param array{id: string, username: string} $claims
 * @throws RuntimeException from issue_miniapp_token()
 * @throws InvalidArgumentException when the resolved user is blocked
 */
function oidc_upsert_and_issue(PDO $pdo, array $setting, array $claims): string
{
    $userId = (string) $claims['id'];
    $userRecord = select('user', '*', 'id', $userId, 'select');
    if (!$userRecord) {
        $date = time();
        $valueverify = ($setting['verifystart'] ?? null) != 'onverify' ? 1 : 0;
        $codeInvitation = bin2hex(random_bytes(6));
        // NOT NULL columns without defaults (db/tables/user.php) get safe
        // values: limit_usertest falls back to '0' when the admin setting
        // is unset, cardpayment ('showcard') to '1' (the column default),
        // and the Processing_value_* / roll_Status columns the bot's
        // first-contact insert omits are seeded with the schema's
        // effective values ('' / '' / '' / '' / '0') so a strict-mode
        // schema no longer turns INSERT IGNORE into a silent no-op.
        $limitUsertest = $setting['limit_usertest_all'] ?? null;
        if ($limitUsertest === null || $limitUsertest === '') {
            $limitUsertest = '0';
        }
        $showcard = $setting['showcard'] ?? null;
        if ($showcard === null || $showcard === '') {
            $showcard = '1';
        }
        $stmt = $pdo->prepare("INSERT IGNORE INTO user (id, step, limit_usertest, roll_Status, username, Processing_value, Processing_value_one, Processing_value_tow, Processing_value_four, User_Status, number, Balance, pagenumber, agent, message_count, last_message_time, affiliates, affiliatescount, cardpayment, number_username, namecustom, register, verify, codeInvitation, pricediscount, maxbuyagent, joinchannel, score, status_cron) VALUES (?, 'none', ?, '0', ?, '', '', '', '', 'Active', 'none', '0', '1', 'f', '0', '0', '0', '0', ?, '100', 'none', ?, ?, ?, '0', '0', '0', '0', '1')");
        $stmt->execute([$userId, $limitUsertest, (string) ($claims['username'] ?? ''), $showcard, $date, $valueverify, $codeInvitation]);
        // INSERT IGNORE hides strict-mode/truncation errors as rowCount 0.
        // Re-read with a fresh cache: a concurrent insert shows up as the
        // existing row, a real failure as no row at all (distinct loud error
        // instead of issue_miniapp_token's generic 'Could not issue a token').
        clearSelectCache('user');
        $userRecord = select('user', '*', 'id', $userId, 'select');
        if (!$userRecord) {
            throw new RuntimeException('Could not create user');
        }
    }

    // Blocked users are rejected at the identity layer instead of being
    // issued a live bearer (miniapp.php still 402s per-request as defense
    // in depth). Parity note: api/verify.php (Telegram initData) has no
    // block check at issuance either — it rejects unknown users and the
    // miniapp gates every authenticated call. The OIDC path is where a
    // blocked identity would otherwise receive a fresh credential, so it
    // is rejected here; callers map this to their generic failure path.
    if (is_array($userRecord) && (string) ($userRecord['User_Status'] ?? '') === 'block') {
        throw new InvalidArgumentException('user blocked');
    }

    return issue_miniapp_token($pdo, $userId);
}

/** Prune expired rows, then persist one pending-login state + verifier (10 min TTL). */
function oidc_store_state(PDO $pdo, string $state, string $codeVerifier, int $now): void
{
    $prune = $pdo->prepare('DELETE FROM widget_oauth_state WHERE expires_at <= ?');
    $prune->execute([$now]);

    $insert = $pdo->prepare('INSERT INTO widget_oauth_state (state, code_verifier, expires_at) VALUES (?, ?, ?)');
    $insert->execute([$state, $codeVerifier, $now + 600]);
}

/**
 * Consume a state row exactly once: returns its code_verifier when the
 * state exists and is unexpired AND this call deleted the row (a replayed
 * state loses the delete race and returns null).
 */
function oidc_consume_state(PDO $pdo, string $state, int $now): ?string
{
    $prune = $pdo->prepare('DELETE FROM widget_oauth_state WHERE expires_at <= ?');
    $prune->execute([$now]);

    $select = $pdo->prepare('SELECT code_verifier FROM widget_oauth_state WHERE state = ? AND expires_at > ?');
    $select->execute([$state, $now]);
    $verifier = $select->fetchColumn();
    if (!is_string($verifier) || $verifier === '') {
        return null;
    }
    $delete = $pdo->prepare('DELETE FROM widget_oauth_state WHERE state = ?');
    $delete->execute([$state]);

    return $delete->rowCount() === 1 ? $verifier : null;
}

/** Persist a freshly issued bearer behind a one-time bridge id (10 min TTL). */
function oidc_store_bridge(PDO $pdo, string $bridgeId, string $token, string $userId, int $now): void
{
    $prune = $pdo->prepare('DELETE FROM widget_oidc_bridge WHERE expires_at <= ?');
    $prune->execute([$now]);

    $insert = $pdo->prepare('INSERT INTO widget_oidc_bridge (bridge, token, user_id, expires_at) VALUES (?, ?, ?, ?)');
    $insert->execute([$bridgeId, $token, $userId, $now + 600]);
}

/**
 * Consume a bridge row exactly once: returns {token, user_id} when the id
 * exists, is unexpired, and this call deleted the row.
 *
 * @return array{token: string, user_id: string}|null
 */
function oidc_consume_bridge(PDO $pdo, string $bridgeId, int $now): ?array
{
    $prune = $pdo->prepare('DELETE FROM widget_oidc_bridge WHERE expires_at <= ?');
    $prune->execute([$now]);

    $select = $pdo->prepare('SELECT token, user_id FROM widget_oidc_bridge WHERE bridge = ? AND expires_at > ?');
    $select->execute([$bridgeId, $now]);
    $row = $select->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !isset($row['token'], $row['user_id'])) {
        return null;
    }
    $delete = $pdo->prepare('DELETE FROM widget_oidc_bridge WHERE bridge = ?');
    $delete->execute([$bridgeId]);
    if ($delete->rowCount() !== 1) {
        return null;
    }

    return ['token' => (string) $row['token'], 'user_id' => (string) $row['user_id']];
}
