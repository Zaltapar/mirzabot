<?php
/**
 * Representative (agent) web-console helpers.
 *
 * The rep area is a self-scoped part of the admin panel: the representative id
 * always comes from the PHP session, and every owned row is reached through
 * `botsaz.id_user = <session id>` (or a bot token resolved from that row inside
 * this file). Nothing here ever accepts a representative id from GET/POST.
 *
 * Agency expiry policy: an expired `user.expire` still allows read-only pages
 * (overview, customers, deposits) so the representative can see their history,
 * but settings writes are blocked by the pages. The role itself stays valid
 * until the bot's expire-agent cron downgrades it, matching the mini app.
 */

require_once __DIR__ . '/config.php';

/** One-time login code lifetime, in seconds (10 minutes). */
const AGENT_OTP_TTL = 600;
/** Wrong-code attempts allowed for a single issued code. */
const AGENT_OTP_MAX_ATTEMPTS = 5;
/** Issuance rate-limit window, in seconds (15 minutes). */
const AGENT_OTP_RATE_WINDOW = 900;
/** Max codes per Telegram id + IP inside the window. */
const AGENT_OTP_RATE_MAX = 3;
/** Max codes per Telegram id inside the window (IP-rotation guard). */
const AGENT_OTP_RATE_MAX_ID = 10;
/** Max codes per IP across all Telegram ids inside the window (id-rotation guard). */
const AGENT_OTP_RATE_MAX_IP = 10;

/** Escape a value for HTML output with a consistent policy. */
function agent_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Validate a Telegram/customer id: digits only, at most 20 of them. */
function agent_id_valid($value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $id = (string) $value;
    return preg_match('/^[0-9]{1,20}$/D', $id) === 1 ? $id : null;
}

/** True only for the representative roles (n = agent, n2 = advanced agent). */
function agent_is_agent(?array $user): bool
{
    return is_array($user) && in_array((string) ($user['agent'] ?? 'f'), ['n', 'n2'], true);
}

/** True when the agency expiry timestamp is set and in the past. */
function agent_expired(array $user): bool
{
    $expire = trim((string) ($user['expire'] ?? ''));
    return $expire !== '' && is_numeric($expire) && (int) $expire > 0 && (int) $expire < time();
}

function agent_session_start(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

/**
 * Gate for every rep page.
 *
 * The session id is re-read from the user row on every request (no select
 * cache), so a downgraded role or a deleted user loses access immediately.
 * The sales-bot row is returned sanitized: token and webhook secret never
 * leave this function.
 */
function require_agent(): array
{
    global $pdo;

    agent_session_start();
    $id = agent_id_valid($_SESSION['agent_user'] ?? null);
    if ($id === null) {
        header('Location: ../agent-login.php');
        exit;
    }

    $user = db_fetch($pdo, 'SELECT * FROM user WHERE id = ?', [$id]);
    if (!is_array($user) || !agent_is_agent($user)) {
        unset($_SESSION['agent_user'], $_SESSION['agent_login_time']);
        header('Location: ../agent-login.php');
        exit;
    }
    // Same policy as the bot: blocked users get no representative console.
    if (strtolower(trim((string) ($user['User_Status'] ?? ''))) === 'block') {
        unset($_SESSION['agent_user'], $_SESSION['agent_login_time']);
        header('Location: ../agent-login.php');
        exit;
    }

    $bot = db_fetch(
        $pdo,
        'SELECT username, setting, time, webhook_secret FROM botsaz WHERE id_user = ? ORDER BY id LIMIT 1',
        [$id]
    );

    return [
        'rep_id' => $id,
        'user' => $user,
        'botsaz' => is_array($bot) ? [
            'username' => (string) ($bot['username'] ?? ''),
            'setting' => (string) ($bot['setting'] ?? ''),
            'time' => (string) ($bot['time'] ?? ''),
            'webhook_configured' => (string) ($bot['webhook_secret'] ?? '') !== '',
        ] : null,
        'expired' => agent_expired($user),
    ];
}

/* ------------------------------------------------------------------ *
 * One-time login codes
 * ------------------------------------------------------------------ */

/** Hash a six-digit code; only this slow one-way hash is stored. */
function agent_otp_hash(string $code): string
{
    return password_hash($code, PASSWORD_BCRYPT, ['cost' => 10]);
}

/** Constant-time (bcrypt) check of a submitted code against the stored hash. */
function agent_otp_verify_hash(string $code, string $hash): bool
{
    return $hash !== '' && $code !== '' && password_verify($code, $hash);
}

/** Rate limit by id+IP, a wider per-id ceiling and a global per-IP ceiling. */
function agent_otp_rate_limited(PDO $pdo, string $telegramId, string $ip): bool
{
    $since = time() - AGENT_OTP_RATE_WINDOW;

    // Global per-IP cap: one host cannot rotate Telegram ids to mint codes.
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agent_login_codes WHERE ip = ? AND created_at >= ?');
    $stmt->execute([$ip, $since]);
    if ((int) $stmt->fetchColumn() >= AGENT_OTP_RATE_MAX_IP) {
        return true;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agent_login_codes WHERE user_id = ? AND ip = ? AND created_at >= ?');
    $stmt->execute([$telegramId, $ip, $since]);
    if ((int) $stmt->fetchColumn() >= AGENT_OTP_RATE_MAX) {
        return true;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agent_login_codes WHERE user_id = ? AND created_at >= ?');
    $stmt->execute([$telegramId, $since]);
    return (int) $stmt->fetchColumn() >= AGENT_OTP_RATE_MAX_ID;
}

/**
 * Issue a new code for a representative.
 *
 * Returns the plain code (to be sent once through Telegram) or null when the
 * rate limit is hit. Older unused codes are retired so only one code can ever
 * be valid at a time.
 */
function agent_otp_issue(PDO $pdo, string $telegramId, string $ip): ?string
{
    if (agent_otp_rate_limited($pdo, $telegramId, $ip)) {
        return null;
    }

    $now = time();
    $stmt = $pdo->prepare('UPDATE agent_login_codes SET used_at = ? WHERE user_id = ? AND used_at IS NULL');
    $stmt->execute([$now, $telegramId]);

    // Opportunistic retention cleanup: codes are useless after a week anyway.
    $stmt = $pdo->prepare('DELETE FROM agent_login_codes WHERE created_at < ?');
    $stmt->execute([$now - 7 * 86400]);

    $code = (string) random_int(100000, 999999);
    $stmt = $pdo->prepare(
        'INSERT INTO agent_login_codes (user_id, ip, code_hash, attempts, expires_at, created_at)
         VALUES (?, ?, ?, 0, ?, ?)'
    );
    $stmt->execute([$telegramId, $ip, agent_otp_hash($code), $now + AGENT_OTP_TTL, $now]);

    return $code;
}

/**
 * Verify a submitted code: expiry, attempt cap, constant-time hash compare and
 * single use. Returns ['ok' => bool, 'error' => 'expired'|'attempts'|'invalid'|''].
 */
function agent_otp_verify(PDO $pdo, string $telegramId, string $code): array
{
    $now = time();
    $stmt = $pdo->prepare(
        'SELECT id, code_hash FROM agent_login_codes
         WHERE user_id = ? AND used_at IS NULL AND expires_at > ?
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$telegramId, $now]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'expired'];
    }

    $id = (int) $row['id'];

    // Count the attempt atomically BEFORE the expensive hash compare: the
    // WHERE clause enforces the cap even when several guesses run in parallel.
    $stmt = $pdo->prepare(
        'UPDATE agent_login_codes SET attempts = attempts + 1 WHERE id = ? AND attempts < ? AND used_at IS NULL'
    );
    $stmt->execute([$id, AGENT_OTP_MAX_ATTEMPTS]);
    if ($stmt->rowCount() !== 1) {
        // No attempt was counted: the cap is already reached (or the row was
        // consumed). Do NOT mark it used here - a parallel request may be in
        // the middle of verifying the last allowed attempt.
        return ['ok' => false, 'error' => 'attempts'];
    }

    if (!agent_otp_verify_hash($code, (string) $row['code_hash'])) {
        // Retire the code only when this attempt reached the cap.
        $stmt = $pdo->prepare(
            'UPDATE agent_login_codes SET used_at = ? WHERE id = ? AND attempts >= ? AND used_at IS NULL AND expires_at > ?'
        );
        $stmt->execute([$now, $id, AGENT_OTP_MAX_ATTEMPTS, $now]);
        return ['ok' => false, 'error' => $stmt->rowCount() === 1 ? 'attempts' : 'invalid'];
    }

    // Single use: only the first successful verification claims the row, and
    // an expired code is never redeemed even if the hash check outlived it.
    $stmt = $pdo->prepare('UPDATE agent_login_codes SET used_at = ? WHERE id = ? AND used_at IS NULL AND expires_at > ?');
    $stmt->execute([$now, $id, $now]);
    if ($stmt->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'invalid'];
    }

    return ['ok' => true, 'error' => ''];
}

/** The sales bot token of a representative, or the main bot token as fallback. */
function agent_otp_bot_token(PDO $pdo, string $repId): string
{
    global $APIKEY;

    $token = agent_bot_token($pdo, $repId);

    return $token !== '' ? $token : (string) $APIKEY;
}

/**
 * Deliver a login code through Telegram using the bot's sendmessage().
 *
 * The representative's sales bot is preferred; the main bot is the fallback
 * when the sales bot is missing or Telegram rejects the message (for example
 * because the representative never started their own sales bot).
 */
function agent_send_otp(PDO $pdo, string $repId, string $telegramId, string $code): bool
{
    global $APIKEY, $textbotlang;

    require_once dirname(__DIR__, 2) . '/botapi.php';

    $text = str_replace(
        '{code}',
        $code,
        (string) ($textbotlang['panel']['agentOtpMessage'] ?? 'Login code: {code}')
    );
    $botToken = agent_otp_bot_token($pdo, $repId);

    $result = sendmessage($telegramId, $text, null, 'HTML', $botToken);
    if (is_array($result) && !empty($result['ok'])) {
        return true;
    }
    if ($botToken !== (string) $APIKEY) {
        $result = sendmessage($telegramId, $text, null, 'HTML', (string) $APIKEY);
    }

    return is_array($result) && !empty($result['ok']);
}

/* ------------------------------------------------------------------ *
 * Representative data (mirrors the mini app agent console queries)
 * ------------------------------------------------------------------ */

/** Invoice statuses counted as a live sale (same list as the mini app). */
function agent_active_status_sql(): string
{
    return "('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')";
}

/** Resolve the representative's sales bot token server-side (never from input). */
function agent_bot_token(PDO $pdo, string $repId): string
{
    $stmt = $pdo->prepare('SELECT bot_token FROM botsaz WHERE id_user = ? ORDER BY id LIMIT 1');
    $stmt->execute([$repId]);
    $token = $stmt->fetchColumn();

    return is_string($token) ? $token : '';
}

/**
 * Normalize invoice.time_sell (VARCHAR) to a Unix timestamp.
 *
 * New rows store a numeric timestamp, legacy rows a datetime string. Empty or
 * unparseable values return null so callers can skip them.
 */
function agent_invoice_time_ts($value): ?int
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }
    $ts = ctype_digit($raw) ? (int) $raw : strtotime($raw);
    return ($ts === false || $ts <= 0) ? null : (int) $ts;
}

/**
 * Last-14-days order count and turnover series for a representative's bot.
 *
 * time_sell is a VARCHAR with two formats, so the day bucket is resolved in
 * PHP and the SQL prefilter branches on the stored format.
 */
function agent_sales_series(PDO $pdo, string $repId): array
{
    $today = strtotime('today');
    $days = [];
    for ($i = 13; $i >= 0; $i--) {
        $key = date('Y-m-d', $today - $i * 86400);
        $days[$key] = ['date' => $key, 'orders' => 0, 'amount' => 0];
    }

    $botToken = agent_bot_token($pdo, $repId);
    if ($botToken === '') {
        return array_values($days);
    }

    $cutoff = $today - 13 * 86400;
    $stmt = $pdo->prepare(
        "SELECT time_sell, price_product FROM invoice
         WHERE bottype = :bot_token
           AND Status IN " . agent_active_status_sql() . "
           AND (
               (time_sell REGEXP '^[0-9]+$' AND CAST(time_sell AS UNSIGNED) >= :numeric_cutoff)
               OR (time_sell NOT REGEXP '^[0-9]+$' AND time_sell >= :datetime_cutoff)
           )"
    );
    $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
    $stmt->bindValue(':numeric_cutoff', (string) $cutoff, PDO::PARAM_STR);
    $stmt->bindValue(':datetime_cutoff', date('Y/m/d H:i:s', $cutoff), PDO::PARAM_STR);
    $stmt->execute();

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ts = agent_invoice_time_ts($row['time_sell'] ?? '');
        if ($ts === null) {
            continue;
        }
        $key = date('Y-m-d', $ts);
        if (!isset($days[$key])) {
            continue;
        }
        $days[$key]['orders']++;
        $days[$key]['amount'] += (int) ($row['price_product'] ?? 0);
    }

    return array_values($days);
}

/**
 * Confirmed and pending deposit totals for a representative's sales bot.
 *
 * Pending matches the open-payment statuses used by the deposit flows
 * (Unpaid until a receipt is sent, waiting while it is reviewed).
 */
function agent_deposit_totals(PDO $pdo, string $repId): array
{
    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN p.payment_Status = 'paid' THEN p.price ELSE 0 END), 0) AS confirmed_sum,
            COALESCE(SUM(CASE WHEN p.payment_Status IN ('Unpaid', 'waiting') THEN 1 ELSE 0 END), 0) AS pending_count,
            COALESCE(SUM(CASE WHEN p.payment_Status IN ('Unpaid', 'waiting') THEN p.price ELSE 0 END), 0) AS pending_sum
         FROM Payment_report p
         JOIN botsaz b ON p.bottype = b.bot_token
         WHERE b.id_user = ?"
    );
    $stmt->execute([$repId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return [
        'confirmed_sum' => (int) ($row['confirmed_sum'] ?? 0),
        'pending_count' => (int) ($row['pending_count'] ?? 0),
        'pending_sum' => (int) ($row['pending_sum'] ?? 0),
    ];
}

/* ------------------------------------------------------------------ *
 * Customer wallet and representative settings
 * ------------------------------------------------------------------ */

/**
 * Validate a customer id before it is ever used to build a wallet path.
 * Anything else - traversal, separators, whitespace, arrays, >20 digits - is
 * rejected here, never at the filesystem layer.
 */
function agent_customer_id($value): ?string
{
    return agent_id_valid($value);
}

/**
 * Read a customer's wallet balance from the representative's data directory.
 *
 * The path is built only from server-side values plus an already validated
 * customer id. The vpnbot root is resolved with realpath; the instance
 * directory must be its direct child and its basename must be exactly
 * `{id_user}{botsaz.username}` (the same rule PAYG settlement uses). The data
 * directory, the customer directory and the wallet file are each resolved and
 * must remain the direct child of their parent, so symlinks or crafted names
 * cannot escape. Read-only: the file is never written and the resolved path
 * never leaves this function.
 */
function agent_wallet_balance(string $webRoot, string $repId, string $username, string $customerId): ?int
{
    if (
        agent_customer_id($customerId) === null
        || agent_id_valid($repId) === null
        || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $username) !== 1
    ) {
        return null;
    }
    $vpnbotRoot = realpath($webRoot . '/vpnbot');
    if ($vpnbotRoot === false || !is_dir($vpnbotRoot)) {
        return null;
    }
    $instanceName = $repId . $username;
    $instance = realpath($vpnbotRoot . DIRECTORY_SEPARATOR . $instanceName);
    if ($instance === false || !is_dir($instance)) {
        return null;
    }
    // The instance must be the direct child we asked for, never a symlink
    // that resolves to another rep's directory or outside the root.
    if (dirname($instance) !== $vpnbotRoot || basename($instance) !== $instanceName) {
        return null;
    }
    $dataDir = realpath($instance . DIRECTORY_SEPARATOR . 'data');
    if ($dataDir === false || !is_dir($dataDir) || dirname($dataDir) !== $instance || basename($dataDir) !== 'data') {
        return null;
    }
    $customerDir = realpath($dataDir . DIRECTORY_SEPARATOR . $customerId);
    if ($customerDir === false || !is_dir($customerDir) || dirname($customerDir) !== $dataDir || basename($customerDir) !== $customerId) {
        return null;
    }
    $walletPath = realpath($customerDir . DIRECTORY_SEPARATOR . $customerId . '.json');
    if ($walletPath === false || !is_file($walletPath) || dirname($walletPath) !== $customerDir || basename($walletPath) !== $customerId . '.json') {
        return null;
    }
    $raw = @file_get_contents($walletPath);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $wallet = json_decode($raw, true);
    if (!is_array($wallet) || !isset($wallet['Balance']) || !is_numeric($wallet['Balance'])) {
        return null;
    }

    return (int) $wallet['Balance'];
}

/** Naming prefix rule, identical to the bot's selectname flow and the mini app. */
function agent_namecustom_pattern(): string
{
    return '~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i';
}

/** A usable prefix: matches the bot rule and is not the 'none' unset default. */
function agent_namecustom_valid($value): bool
{
    if (!is_scalar($value)) {
        return false;
    }
    $name = (string) $value;
    if ($name === '' || strcasecmp($name, 'none') === 0) {
        return false;
    }

    return preg_match(agent_namecustom_pattern(), $name) === 1;
}

/** The four base price keys the representative console may read or write. */
function agent_price_keys(): array
{
    return ['pricevolume', 'pricetime', 'minpricevolume', 'minpricetime'];
}

/** Decode a botsaz.setting JSON value; missing or corrupt values become []. */
function agent_setting_decode($raw): array
{
    if (!is_scalar($raw)) {
        return [];
    }
    $setting = json_decode((string) $raw, true);

    return is_array($setting) ? $setting : [];
}

/**
 * Normalize one requested price.
 *
 * Only non-negative integers are accepted, either as integers or as all-digit
 * strings coming from a form field. Floats, negatives, booleans, arrays and
 * mixed text are rejected with null.
 */
function agent_price_value($value): ?int
{
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }
    if (is_string($value) && $value !== '' && ctype_digit($value)) {
        return (int) $value;
    }

    return null;
}

/** Merge validated price updates into a setting, preserving every other key. */
function agent_prices_merge(array $setting, array $updates): array
{
    foreach ($updates as $key => $value) {
        $setting[$key] = $value;
    }

    return $setting;
}

/** Public price snapshot: the four known keys as integers, 0 when unset. */
function agent_prices_public(array $setting): array
{
    $prices = [];
    foreach (agent_price_keys() as $key) {
        $value = $setting[$key] ?? null;
        $prices[$key] = is_numeric($value) ? max(0, (int) $value) : 0;
    }

    return $prices;
}

/** True when a price and its minimum are both known and the price is lower. */
function agent_price_below_min(array $setting): bool
{
    foreach ([['minpricevolume', 'pricevolume'], ['minpricetime', 'pricetime']] as [$minKey, $priceKey]) {
        if (
            isset($setting[$minKey], $setting[$priceKey])
            && is_numeric($setting[$minKey]) && is_numeric($setting[$priceKey])
            && (int) $setting[$minKey] > (int) $setting[$priceKey]
        ) {
            return true;
        }
    }

    return false;
}
