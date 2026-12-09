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
 * Claim a widget payload hash as used (single-use replay store). Prunes
 * expired rows opportunistically, then INSERT IGNORE of sha256(hash) with
 * expires_at = now + 300.
 *
 * @return bool false when the row already existed (replay), true on first claim
 */
function claim_widget_replay_once(PDO $pdo, string $receivedHash, int $now): bool
{
    $prune = $pdo->prepare('DELETE FROM widget_replay WHERE expires_at <= ?');
    $prune->execute([$now]);

    $claim = $pdo->prepare('INSERT IGNORE INTO widget_replay (hash, expires_at) VALUES (?, ?)');
    $claim->execute([hash('sha256', $receivedHash), $now + 300]);

    return $claim->rowCount() === 1;
}
