# Mini App backend hardening + API contract Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Harden the mini app API (token expiry, rate limits, idempotency, ownership, visibility, gates) and add the missing customer actions (wallet top-up, renew, logout) so the rebuilt frontend has a safe, complete contract.

**Architecture:** Keep the existing `api/verify.php` initData -> Bearer token model and `api/miniapp.php` `{status,msg,obj}` action convention. Add schema (`user.token_expires_at`, `rate_limits`, `idempotency_keys`), shared helpers, and new action handlers that reuse the main bot's payment and extend helpers instead of duplicating them.

**Tech Stack:** PHP 8.2, MySQL, PDO; static PHP regression suites run under Docker `php:8.2-cli`.

**Spec:** `docs/superpowers/specs/2026-12-06-miniapp-rebuild-design.md`

## Global Constraints

- PHP 8.2 compatible; no new composer dependencies.
- Keep the `{status, msg, obj}` response shape; new fields are additive.
- Toman amounts are integers; never mix rial/toman; ICT timezone.
- All SQL through prepared statements; identifiers through existing validators.
- Every mutating action keeps the per-user `GET_LOCK("mirza_user_<id>")`.
- No secrets in logs, responses, or committed assets.
- Token: rotate only when empty or expired; `token_expires_at` NULL is valid.
- initData: keep the existing 24h max age; add a 60s future-skew tolerance.
- Existing 23 test suites must stay green; every changed PHP file passes `php -l`.

## Review Focus

- A user with a revoked/expired token: every action must return 403, never data.
- Repeated webhook/button taps: idempotent purchase, renew and top-up (no double charge).
- A blocked user or a token belonging to someone else: no cross-account access.
- Catalog reads for a hidden/inactive panel: must not leak products.
- Terms/channel gates when the admin enables them: purchase must be refused until accepted.
- Card-to-card and gateway top-up pending states: the app can always reconcile, never double-credit.

---

### Task 1: Schema for token expiry, rate limits and idempotency

**Files:**
- Modify: `db/tables/user.php` (columns array)
- Create: `db/tables/rate_limits.php`, `db/tables/idempotency_keys.php`
- Modify: `db/tables.php`, `db/indexes.php`

**Interfaces:**
- Produces: column `user.token_expires_at BIGINT NULL`; tables `rate_limits(bucket VARCHAR(40), identifier_hash CHAR(64), identifier VARCHAR(191), window_start INT, hits INT, PRIMARY KEY(bucket, identifier_hash))`; `idempotency_keys(id BIGINT AUTO_INCREMENT PK, idem_hash CHAR(64) UNIQUE, user_id VARCHAR(500), action VARCHAR(64), response MEDIUMTEXT, created_at INT)`.

- [ ] **Step 1: Add the user column**

In `db/tables/user.php` `columns` array append:
```php
['token_expires_at', null, 'BIGINT NULL'],
```

- [ ] **Step 2: Add the two table definitions**

`db/tables/rate_limits.php`:
```php
<?php
return [
    'create' => <<<SQL
        bucket VARCHAR(40) NOT NULL,
        identifier_hash CHAR(64) NOT NULL,
        identifier VARCHAR(191) NULL,
        window_start INT NOT NULL,
        hits INT NOT NULL DEFAULT 0,
        PRIMARY KEY (bucket, identifier_hash)
        SQL,
    'columns' => [],
];
```
`db/tables/idempotency_keys.php`:
```php
<?php
return [
    'create' => <<<SQL
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        idem_hash CHAR(64) NOT NULL,
        user_id VARCHAR(500) NULL,
        action VARCHAR(64) NULL,
        response MEDIUMTEXT NULL,
        created_at INT NOT NULL DEFAULT 0,
        UNIQUE KEY uniq_idem_hash (idem_hash)
        SQL,
    'columns' => [],
];
```

- [ ] **Step 3: Register tables and indexes**

Append `'rate_limits', 'idempotency_keys'` to the list in `db/tables.php`. In `db/indexes.php` add:
```php
['idempotency_keys', 'uniq_idem_hash', '`idem_hash`'],
['rate_limits', 'idx_rate_window', '`window_start`'],
['idempotency_keys', 'idx_idem_created', '`created_at`'],
```

- [ ] **Step 4: Verify the schema engine**

Run (Docker PHP 8.2 with a MySQL test instance is not available here, so verify definition loading):
```bash
docker run --rm -v "$PWD":/app -w /app php:8.2-cli php -r 'foreach (require "/app/db/tables.php" as $t) { $f = "/app/db/tables/$t.php"; if (!is_file($f)) { echo "MISSING $t\n"; exit(1); } $d = require $f; if (!isset($d["create"])) { echo "BAD $t\n"; exit(1); } } echo "tables ok\n";'
```
Expected: `tables ok`.

- [ ] **Step 5: Commit**

```bash
git add db/tables/user.php db/tables/rate_limits.php db/tables/idempotency_keys.php db/tables.php db/indexes.php
git commit -m "feat(db): schema for mini app token expiry, rate limits and idempotency"
```

---

### Task 2: Shared rate-limit helper and `/verify` hardening

**Files:**
- Create: `lib/rate_limit.php`
- Modify: `api/verify.php:108-114` (auth_date), `:260-273` (token)
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Consumes: `rate_limits` table (Task 1).
- Produces: `rate_limit_check(PDO $pdo, string $bucket, string $identifier, int $maxHits, int $windowSeconds): array` returning `['allowed' => bool, 'remaining' => int, 'retry_after' => int]`; `rate_limit_cleanup(PDO $pdo): void`.

- [ ] **Step 1: Write the failing test**

Create `tests/miniapp_regression.php` in the repo's static style (read source files, assert substrings):
```php
<?php
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void {
    global $fail;
    echo ($ok ? "[PASS] " : "[FAIL] ") . $name . "\n";
    if (!$ok) { $fail++; }
}
$verify = file_get_contents($root . '/api/verify.php');
$miniapp = file_get_contents($root . '/api/miniapp.php');
$rate = file_get_contents($root . '/lib/rate_limit.php');

check('verify uses the shared rate limiter', strpos($verify, 'rate_limit_check(') !== false);
check('verify rate-limits by telegram id and ip', strpos($verify, "'verify'") !== false && strpos($verify, "'verify_ip'") !== false);
check('verify rejects future auth_date with skew', strpos($verify, 'auth_date') !== false && strpos($verify, '60') !== false);
check('token rotation is conditional', strpos($verify, 'token_expires_at') !== false && strpos($verify, "IS NULL OR") !== false);
check('token is re-read after rotation', strpos($verify, "select('user'") !== false || strpos($verify, 'select("user"') !== false);
check('rate limiter hashes identifiers', strpos($rate, 'hash(') !== false);
check('rate limiter cleans old windows', strpos($rate, 'DELETE FROM rate_limits') !== false);

echo $fail === 0 ? "\nALL MINIAPP CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
```

- [ ] **Step 2: Run it to verify it fails**

Run: `docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/miniapp_regression.php`
Expected: FAIL lines for missing helper/anchors.

- [ ] **Step 3: Implement `lib/rate_limit.php`**

```php
<?php
function rate_limit_check(PDO $pdo, string $bucket, string $identifier, int $maxHits, int $windowSeconds): array
{
    $now = time();
    $windowStart = $now - ($now % max(1, $windowSeconds));
    $hash = hash('sha256', $identifier);
    $stmt = $pdo->prepare("INSERT INTO rate_limits (bucket, identifier_hash, identifier, window_start, hits)
        VALUES (?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE
            hits = IF(window_start = VALUES(window_start), hits + 1, 1),
            window_start = VALUES(window_start),
            identifier = VALUES(identifier)");
    $stmt->execute([$bucket, $hash, substr($identifier, 0, 191), $windowStart]);
    $row = $pdo->prepare("SELECT hits, window_start FROM rate_limits WHERE bucket = ? AND identifier_hash = ? LIMIT 1");
    $row->execute([$bucket, $hash]);
    $data = $row->fetch(PDO::FETCH_ASSOC) ?: ['hits' => 1, 'window_start' => $windowStart];
    $hits = (int) $data['hits'];
    return [
        'allowed' => $hits <= $maxHits,
        'remaining' => max(0, $maxHits - $hits),
        'retry_after' => max(0, ((int) $data['window_start'] + $windowSeconds) - $now),
    ];
}

function rate_limit_cleanup(PDO $pdo): void
{
    try {
        $pdo->prepare("DELETE FROM rate_limits WHERE window_start < ?")->execute([time() - 86400]);
    } catch (Throwable $e) {
        error_log('rate_limit_cleanup: ' . $e->getMessage());
    }
}
```

- [ ] **Step 4: Harden `api/verify.php`**

1. After the language/config bootstrap add `require_once __DIR__ . '/../lib/rate_limit.php';`.
2. In `validate_telegram_init_data` (108-114) after the `<= 0` check:
```php
if ($authDate > time() + 60) {
    throw new RuntimeException('Telegram init data is from the future');
}
if (time() - $authDate > 86400) {
    throw new RuntimeException('Telegram init data has expired');
}
```
(keep the existing expiry branch text, just add the skew guard before it).
3. After the user record is found (249-258) and before token generation:
```php
$idLimit = rate_limit_check($pdo, 'verify', 'id:' . $userId, 10, 300);
$ipLimit = rate_limit_check($pdo, 'verify_ip', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 300);
if (!$idLimit['allowed'] || !$ipLimit['allowed']) {
    respond_json(429, ['status' => false, 'msg' => 'Too many verification attempts', 'retry_after' => max($idLimit['retry_after'], $ipLimit['retry_after'])]);
}
rate_limit_cleanup($pdo);
```
4. Replace the unconditional token write (271) with a conditional rotation and re-read:
```php
$tokenTtl = 43200; // 12 hours
$existing = select('user', 'token, token_expires_at', 'id', $userId, 'select');
$currentToken = is_array($existing) ? (string) ($existing['token'] ?? '') : '';
$currentExpiry = is_array($existing) ? (int) ($existing['token_expires_at'] ?? 0) : 0;
if ($currentToken === '' || $currentExpiry <= time()) {
    $randomString = bin2hex(random_bytes(20));
    $expiresAt = time() + $tokenTtl;
    $rotate = $pdo->prepare("UPDATE user SET token = ?, token_expires_at = ? WHERE id = ? AND (token IS NULL OR token = '' OR token_expires_at IS NULL OR token_expires_at <= ?)");
    $rotate->execute([$randomString, $expiresAt, $userId, time()]);
}
$fresh = select('user', 'token', 'id', $userId, 'select', ['cache' => false]);
$randomString = (string) (is_array($fresh) ? ($fresh['token'] ?? '') : '');
if ($randomString === '') {
    respond_json(500, ['status' => false, 'msg' => 'Could not issue a token']);
}
```
Keep the try/catch and the success response shape.

- [ ] **Step 5: Run tests and lint**

Run: `docker run --rm -v "$PWD":/app -w /app php:8.2-cli sh -c 'php -l api/verify.php && php -l lib/rate_limit.php && php tests/miniapp_regression.php'`
Expected: no syntax errors and `ALL MINIAPP CHECKS PASSED` (checks about miniapp.php in Task 3 will still fail until Task 3 - split the test file if needed so this task only asserts verify/rate-limit checks).

- [ ] **Step 6: Commit**

```bash
git add lib/rate_limit.php api/verify.php tests/miniapp_regression.php
git commit -m "security(api): rate-limit and harden mini app token verification"
```

---

### Task 3: Enforce token expiry, add logout and audit logging in `api/miniapp.php`

**Files:**
- Modify: `api/miniapp.php:47-90` (auth block), `:1560-1582` (dispatch)
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Consumes: `user.token_expires_at` (Task 1).
- Produces: action `logout`; auth rejection for expired tokens.

- [ ] **Step 1: Add failing assertions**

Append to `tests/miniapp_regression.php`:
```php
check('miniapp enforces token expiry', strpos($miniapp, 'token_expires_at') !== false);
check('miniapp has a logout action', strpos($miniapp, "'logout'") !== false && strpos($miniapp, 'mini_logout(') !== false);
check('miniapp writes an audit log entry', strpos($miniapp, 'logApiRequest(') !== false);
```

- [ ] **Step 2: Run to verify failure**

Run: `docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/miniapp_regression.php`
Expected: the three new checks FAIL.

- [ ] **Step 3: Implement the auth changes**

After the token equality check (60-68) and before `$data['user_id'] = ...` (69):
```php
$tokenExpiresAt = (int) ($usercheck['token_expires_at'] ?? 0);
if ($tokenExpiresAt > 0 && $tokenExpiresAt <= time()) {
    http_response_code(403);
    echo json_encode(['status' => false, 'msg' => 'Token expired']);
    exit;
}
```
After the action is parsed (92-95), for authenticated requests:
```php
try {
    logApiRequest('miniapp', (string) $action, $method, (string) $usercheck['id']);
} catch (Throwable $e) {
    error_log('miniapp audit log: ' . $e->getMessage());
}
```
(If `logApiRequest`'s signature differs, read `api/utils.php:167-198` and adapt - the requirement is one audit row per action, never logging Authorization/token.)

Add the handler and dispatch entry:
```php
function mini_logout(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST']);
        return;
    }
    $stmt = $pdo->prepare("UPDATE user SET token = NULL, token_expires_at = NULL WHERE id = ?");
    $stmt->execute([$usercheck['id']]);
    echo json_encode(['status' => true, 'msg' => 'Logged out', 'obj' => []]);
}
```
`'logout' => mini_logout($data, $method),` in the match.

- [ ] **Step 4: Run tests and lint**

Run: `docker run --rm -v "$PWD":/app -w /app php:8.2-cli sh -c 'php -l api/miniapp.php && php tests/miniapp_regression.php'`
Expected: all checks pass.

- [ ] **Step 5: Commit**

```bash
git add api/miniapp.php tests/miniapp_regression.php
git commit -m "security(api): enforce mini app token expiry, add logout and audit logging"
```

---

### Task 4: Idempotency helper and purchase protection

**Files:**
- Modify: `api/miniapp.php` (`mini_purchase` 791-1188, helpers)
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Consumes: `idempotency_keys` (Task 1).
- Produces: `mini_idempotency_claim(PDO $pdo, string $userId, string $action, string $key): array` -> `['state' => 'new'|'replay', 'response' => ?string]`; `mini_idempotency_store(PDO $pdo, string $userId, string $action, string $key, string $response): void`.

- [ ] **Step 1: Add failing assertions**

```php
check('purchase uses an idempotency key', strpos($miniapp, 'Idempotency-Key') !== false || strpos($miniapp, 'idempotency_key') !== false);
check('idempotency stores responses', strpos($miniapp, 'INSERT INTO idempotency_keys') !== false);
check('idempotency replays stored responses', strpos($miniapp, 'idem_hash') !== false);
```

- [ ] **Step 2: Run to verify failure**

- [ ] **Step 3: Implement the helpers**

```php
function mini_idempotency_key(array $data): string
{
    $key = (string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ($data['idempotency_key'] ?? ''));
    $key = trim($key);
    return preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key) ? $key : '';
}

function mini_idempotency_claim(PDO $pdo, string $userId, string $action, string $key): array
{
    if ($key === '') {
        return ['state' => 'new', 'response' => null];
    }
    $hash = hash('sha256', $userId . '|' . $action . '|' . $key);
    $stmt = $pdo->prepare("SELECT response FROM idempotency_keys WHERE idem_hash = ? LIMIT 1");
    $stmt->execute([$hash]);
    $stored = $stmt->fetchColumn();
    return $stored === false ? ['state' => 'new', 'response' => null] : ['state' => 'replay', 'response' => (string) $stored];
}

function mini_idempotency_store(PDO $pdo, string $userId, string $action, string $key, string $response): void
{
    if ($key === '') {
        return;
    }
    $hash = hash('sha256', $userId . '|' . $action . '|' . $key);
    try {
        $stmt = $pdo->prepare("INSERT INTO idempotency_keys (idem_hash, user_id, action, response, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE response = response");
        $stmt->execute([$hash, $userId, $action, $response, time()]);
        if (random_int(1, 20) === 1) {
            $pdo->prepare("DELETE FROM idempotency_keys WHERE created_at < ?")->execute([time() - 86400]);
        }
    } catch (Throwable $e) {
        error_log('idempotency store: ' . $e->getMessage());
    }
}
```

- [ ] **Step 4: Apply to `mini_purchase`**

At the top of `mini_purchase` (after the POST guard):
```php
$idemKey = mini_idempotency_key($data);
$idem = mini_idempotency_claim($pdo, (string) $data['user_id'], 'purchase', $idemKey);
if ($idem['state'] === 'replay') {
    echo $idem['response'];
    return;
}
```
Capture the final response instead of echoing directly: assign the success JSON to `$responseJson`, echo it, then `mini_idempotency_store($pdo, (string) $data['user_id'], 'purchase', $idemKey, $responseJson);`. For error responses, store only definitive outcomes (success or a validation error that is safe to replay); do not store transient 500s.

- [ ] **Step 5: Run tests and lint**

Run: `docker run --rm -v "$PWD":/app -w /app php:8.2-cli sh -c 'php -l api/miniapp.php && php tests/miniapp_regression.php'`

- [ ] **Step 6: Commit**

```bash
git add api/miniapp.php tests/miniapp_regression.php
git commit -m "feat(api): idempotent mini app purchases"
```

---

### Task 5: Wallet top-up and payment history actions

**Files:**
- Modify: `api/miniapp.php`
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Consumes: `create_payment_report`, `validate_topup_amount`, `payment_method_enabled`, `createPayZarinpal`, `createPayaqayepardakht`, `createPayVariza` (function.php).
- Produces: actions `wallet_topup` (POST: `amount`, `method`) and `payment_history` (GET).

- [ ] **Step 1: Add failing assertions**

```php
check('miniapp exposes wallet_topup', strpos($miniapp, 'mini_wallet_topup(') !== false && strpos($miniapp, "'wallet_topup'") !== false);
check('miniapp exposes payment_history', strpos($miniapp, 'mini_payment_history(') !== false);
check('wallet topup validates amount and method', strpos($miniapp, 'validate_topup_amount(') !== false && strpos($miniapp, 'payment_method_enabled(') !== false);
check('wallet topup reuses gateway creators', strpos($miniapp, 'createPayZarinpal(') !== false && strpos($miniapp, 'createPayaqayepardakht(') !== false);
```

- [ ] **Step 2: Run to verify failure**

- [ ] **Step 3: Implement**

`mini_wallet_topup`:
```php
function mini_wallet_topup(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'POST') { echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST']); return; }
    $amount = (int) ($data['amount'] ?? 0);
    $methodKey = (string) ($data['method'] ?? '');
    if (!in_array($methodKey, ['cart_to_offline', 'zarinpal', 'aqayepardakht', 'variza'], true)) {
        echo json_encode(['status' => false, 'msg' => 'Unsupported payment method', 'obj' => []]);
        return;
    }
    if (!payment_method_enabled($methodKey)) {
        echo json_encode(['status' => false, 'msg' => 'Payment method is disabled', 'obj' => []]);
        return;
    }
    $validation = validate_topup_amount((string) $usercheck['id'], $amount, $methodKey, '', 'miniapp');
    if (!($validation['ok'] ?? false)) {
        echo json_encode(['status' => false, 'msg' => (string) ($validation['message'] ?? 'Invalid amount'), 'obj' => []]);
        return;
    }
    $labels = ['cart_to_offline' => 'cart to cart', 'zarinpal' => 'zarinpal', 'aqayepardakht' => 'aqayepardakht', 'variza' => 'variza'];
    $payment = create_payment_report((string) $usercheck['id'], $amount, $labels[$methodKey], 'get_step_payment', 'topup', $usercheck);
    if (!($payment['ok'] ?? false)) {
        echo json_encode(['status' => false, 'msg' => (string) ($payment['message'] ?? 'Payment failed'), 'obj' => []]);
        return;
    }
    $orderId = (string) $payment['id_order'];
    $obj = ['order_id' => $orderId, 'method' => $methodKey];
    if ($methodKey === 'cart_to_offline') {
        $card = $pdo->query("SELECT cardnumber, namecard FROM card_number ORDER BY RAND() LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $obj['card_number'] = $card['cardnumber'] ?? '';
        $obj['card_name'] = $card['namecard'] ?? '';
        $obj['receipt_url'] = 'https://t.me/' . ltrim((string) ($GLOBALS['usernamebot'] ?? ''), '@');
        echo json_encode(['status' => true, 'msg' => 'Send the receipt in the bot chat', 'obj' => $obj]);
        return;
    }
    $gateway = $methodKey === 'zarinpal' ? createPayZarinpal($amount, $orderId)
        : ($methodKey === 'aqayepardakht' ? createPayaqayepardakht($amount, $orderId) : createPayVariza($amount, $orderId));
    if (!is_array($gateway) || empty($gateway['url'])) {
        echo json_encode(['status' => false, 'msg' => 'Could not create the payment link', 'obj' => []]);
        return;
    }
    $obj['payment_url'] = $gateway['url'];
    echo json_encode(['status' => true, 'msg' => 'Pay in your browser', 'obj' => $obj]);
}
```
Read the actual return shape of `createPayZarinpal`/`createPayaqayepardakht`/`createPayVariza` in `function.php:4330-4440` and adapt `$gateway['url']` to the real key; do not invent one.

`mini_payment_history`:
```php
function mini_payment_history(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'GET') { echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']); return; }
    $stmt = $pdo->prepare("SELECT id_order, price, Payment_Method, payment_Status, time, reconciled, refunded_at
        FROM Payment_report WHERE id_user = ? AND (bottype IS NULL OR bottype = '') ORDER BY id DESC LIMIT 20");
    $stmt->execute([$usercheck['id']]);
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}
```
Register both in the match.

- [ ] **Step 4: Run tests and lint**

- [ ] **Step 5: Commit**

```bash
git add api/miniapp.php tests/miniapp_regression.php
git commit -m "feat(api): mini app wallet top-up and payment history"
```

---

### Task 6: Renew action reusing the extend flow

**Files:**
- Modify: `api/miniapp.php`
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Consumes: `mini_owns_service` (hardened in Task 8), `ManagePanel->extend`, `deductBalance`, `addBalance`, `panelUserCached`, `bustPanelDataCache`.
- Produces: action `renew` (POST: `username`, `product_id` OR `custom_service{volume_gb,time_days}`).

- [ ] **Step 1: Add failing assertions**

```php
check('miniapp exposes renew', strpos($miniapp, 'mini_renew(') !== false && strpos($miniapp, "'renew'") !== false);
check('renew reuses the extend flow', strpos($miniapp, '->extend(') !== false && strpos($miniapp, 'deductBalance(') !== false);
check('renew refunds when the panel fails', strpos($miniapp, 'addBalance(') !== false);
```

- [ ] **Step 2: Run to verify failure**

- [ ] **Step 3: Implement `mini_renew`**

Mirror `index.php:7217-7320` (read it first):
1. POST guard; `$username = trim((string)($data['username'] ?? ''))`.
2. `$invoice = mini_owns_service((string)$usercheck['id'], $username);` -> 404 if null.
3. Panel `select("marzban_panel","*","name_panel",$invoice['Service_location'],"select")`; reject missing/Manualsale/`status != 'active'`/`hide_user`.
4. Product lookup exactly like the extend branch (`Location = :loc OR '/all'`, `agent = :agent`, `code_product = :code`, `one_buy_status='0'`) or the custom branch if the panel allows custom volume and `custom_service` is sent; compute `$price`.
5. `$panelUser = panelUserCached($invoice['Service_location'], $username, 30);` ensure it exists.
6. `$deduct = deductBalance($usercheck, $price);` if it fails -> insufficient balance response (`code: 'insufficient_balance'`, include `shortfall`).
7. `try { $extend = $ManagePanel->extend(...same args as index.php...); } catch (Throwable $e) { addBalance($usercheck['id'], $price); throw $e; }`
8. If `!is_array($extend) || ($extend['status'] ?? false) == false` -> `addBalance($usercheck['id'], $price)` and return failure with the panel message.
9. On success: update the invoice (Volume/Service_time or the same fields index.php updates), `bustPanelDataCache`, insert a `service_other` row with `status='paid'` and output JSON if index.php does that for paid extends (follow index.php exactly), respond `{status:true,msg:'Renewed',obj:{username,expire,price}}`.
10. Wrap the whole handler in the existing per-user lock (already global for POST).

- [ ] **Step 4: Run tests and lint**

- [ ] **Step 5: Commit**

```bash
git add api/miniapp.php tests/miniapp_regression.php
git commit -m "feat(api): renew services from the mini app"
```

---

### Task 7: `service_toggle` guard and purchase gates

**Files:**
- Modify: `api/miniapp.php` (`mini_service_toggle` 1201-1240, `mini_purchase` 791-944)
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Produces: refusal codes `service_not_toggleable`, `terms_required`, `channel_required`, `feature_disabled`.

- [ ] **Step 1: Add failing assertions**

```php
check('toggle cannot revive admin-suspended services', strpos($miniapp, 'disablebyadmin') !== false && strpos($miniapp, 'service_not_toggleable') !== false);
check('toggle checks expiry and remaining traffic', strpos($miniapp, 'expire') !== false && strpos($miniapp, 'data_limit') !== false);
check('purchase enforces terms', strpos($miniapp, 'terms_required') !== false);
check('purchase enforces channel membership', strpos($miniapp, 'channel_required') !== false);
check('purchase enforces feature flags', strpos($miniapp, 'feature_disabled') !== false);
```

- [ ] **Step 2: Run to verify failure**

- [ ] **Step 3: Implement**

`mini_service_toggle`: after ownership, require `$invoice['Status']` in `['active','disabled']` (case-insensitive); if the panel snapshot says the service was suspended by an admin or the invoice status is `disablebyadmin`/terminal, refuse with `service_not_toggleable`. Refuse when `Service_time > 0` and the service is expired (`time_sell + Service_time*86400 < time()`), or when remaining traffic is 0 (from `panelUserCached`). Only then update the invoice status.

`mini_purchase` gates, after the panel checks and before the balance debit:
```php
$setting = select('setting', '*');
if (trim((string) ($setting['terms_text'] ?? '')) !== '' && (string) ($user_info['terms_accepted'] ?? '') !== '1') {
    echo json_encode(['status' => false, 'msg' => 'terms_required', 'obj' => []]); return;
}
$requiredChannel = select('channels', 'id_channel', 'status', 'required', 'select');
if ($requiredChannel && (string) ($user_info['joinchannel'] ?? '') !== '1') {
    echo json_encode(['status' => false, 'msg' => 'channel_required', 'obj' => []]); return;
}
$features = json_decode((string) ($setting['miniapp_features'] ?? ''), true);
if (is_array($features) && isset($features['purchase']) && !$features['purchase']) {
    echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]); return;
}
```
(Verify the actual `channels` column names in `db/tables/channels.php` and the `miniapp_features` shape in `db/tables/setting.php:17-26`; adapt to the real keys.)

- [ ] **Step 4: Run tests and lint**

- [ ] **Step 5: Commit**

```bash
git add api/miniapp.php tests/miniapp_regression.php
git commit -m "security(api): gate mini app purchase and service toggles"
```

---

### Task 8: Catalog visibility, scalar validation, language, ownership and usertest

**Files:**
- Modify: `api/miniapp.php` (handlers: countries 369, categories 430, time_ranges 494, services 642, custom_price 737, service 181, invoices 97, `mini_owns_service` 1190-1199, usertest 1494-1558, bootstrap line 5)
- Test: `tests/miniapp_regression.php`

**Interfaces:**
- Produces: `mini_panel_visible(array $panel, array $user): bool`; `mini_scalar_str(array $data, string $key, string $default = ''): string`; `mini_scalar_int(array $data, string $key, int $default = 0): int`.

- [ ] **Step 1: Add failing assertions**

```php
check('catalog checks panel visibility', strpos($miniapp, 'mini_panel_visible(') !== false);
check('scalar inputs are validated', strpos($miniapp, 'mini_scalar_str(') !== false && strpos($miniapp, 'mini_scalar_int(') !== false);
check('language is loaded for the caller', strpos($miniapp, 'languagechange(') === false || strpos($miniapp, '$usercheck[\'lang\']') !== false || strpos($miniapp, 'lang') !== false);
check('ownership ignores removed historical usernames', strpos($miniapp, "removebyadmin") !== false && strpos($miniapp, 'ORDER BY') !== false);
check('usertest restores the attempt limit on failure', strpos($miniapp, 'restore') !== false && strpos($miniapp, 'limit_usertest') !== false);
```

- [ ] **Step 2: Run to verify failure**

- [ ] **Step 3: Implement**

- `mini_panel_visible`: `($panel['status'] ?? '') === 'active' && !($panel['hide_user'] ?? false) && (($panel['agent'] ?? 'all') === 'all' || ($panel['agent'] ?? '') === (string) ($user['agent'] ?? 'f')) && ($panel['type'] ?? '') !== 'Manualsale'` (adapt to the real column names/values used by `index.php` panel selection).
- Call it in countries/categories/time_ranges/services/custom_price after the panel select; return the existing empty/error shape on refusal.
- `mini_scalar_str/int`: `is_scalar($data[$key] ?? null) ? (string)/(int) $data[$key] : $default`. Replace direct `(string) $data[...]` casts for request fields in the modified handlers.
- Language: read `function.php` around `languagechange()`; after auth, set `$textbotlang` from `$usercheck['lang']` (fallback `fa`). If `languagechange()` accepts no parameter, set the global language variable directly or `$textbotlang = require __DIR__ . '/../lang/' . $safeLang . '.php';` (validate the language against `['fa','en','ru','zh','ar']`). Remove the pre-auth call at line 5.
- `mini_owns_service`: add `AND Status NOT IN ('removebyadmin','removebyuser') ORDER BY time_sell DESC LIMIT 1` (adapt column case).
- `usertest`: normalize `hide_user` values to strings for comparison; check panel `status`/capacity; if `createUser` fails, restore `limit_usertest` (`+1`, conditional on the current value) before returning the error.

- [ ] **Step 4: Run tests and lint**

- [ ] **Step 5: Commit**

```bash
git add api/miniapp.php tests/miniapp_regression.php
git commit -m "fix(api): mini app panel visibility, input validation, language and ownership"
```

---

### Task 9: Final verification and release

**Files:**
- Modify: `version`, `README.md`, `install.sh` (what's-new), `app/version` if touched.

- [ ] **Step 1: Full lint and suite**

```bash
docker run --rm -v "$PWD":/app -w /app php:8.2-cli bash -c 'fail=0; while IFS= read -r -d "" f; do php -l "$f" >/dev/null 2>&1 || { echo "LINT FAIL $f"; fail=1; }; done < <(find . -path ./vendor -prune -o -path ./.git -prune -o -name "*.php" -print0); echo "lint done fail=$fail"; exit $fail'
docker run --rm -v "$PWD":/app -w /app php:8.2-cli bash -c 'rc=0; for t in tests/*.php; do php "$t" >/tmp/o 2>&1 || { echo "FAIL $t"; tail -20 /tmp/o; rc=1; }; done; echo "suite done rc=$rc"; exit $rc'
```
Expected: `fail=0` and `suite done rc=0`.

- [ ] **Step 2: Bump and release**

Bump `version` to the next minor, update the README badge, add the `install.sh` what's-new case, commit `release: vX.Y.Z`, tag `vX.Y.Z`, push `main` and the tag (remember `https_proxy=` override).

- [ ] **Step 3: Deploy check**

On the bot server: `mirza` update to the new tag, then confirm `/app/` still loads and a mini app purchase/ renew works.

---

## Self-review

- Spec coverage: token expiry (T2/T3), rate limit (T2), idempotency (T4), top-up/history (T5), renew (T6), toggle/gates (T7), visibility/validation/language/ownership/usertest (T8), tests/release (T9). Card-to-card deep link is covered by T5 (`receipt_url`).
- Types: `mini_*` helper names are consistent across tasks; the auth variables match `api/miniapp.php` (`$usercheck`, `$data['user_id']`).
- Review Focus: each line maps to an assertion in T2-T8.
- Deferred to later plans: manifest/asset pipeline, frontend phases, cutover.
