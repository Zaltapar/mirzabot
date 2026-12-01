# Agent Sale Limits + Deposit Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add per-representative sale floor/ceiling and daily/monthly turnover settings, and close every known minimum-deposit bypass without touching `vpnbot/` in this phase.

**Architecture:** Four pure helpers in `lib/amounts.php`, a DB-backed agent-limit helper in `agent_sale_limits.php`, payment/idempotency helpers in `function.php`, and call-site changes in `index.php`, `admin.php`, cron/API/panel. Settings live on `user` and `PaySetting`; audit rows live in a new `BalanceLog` table. `vpnbot/` integration is deliberately deferred.

**Tech Stack:** PHP 8.2 (procedural), PDO/MySQL, Telegram webhook, standalone PHP regression scripts, existing `db/tables` + `db/migrations` schema system.

**Spec:** `docs/superpowers/specs/2026-11-30-agent-sale-limits-deposit-hardening-design.md`

## Global Constraints

- PHP 8.2, no framework, no new Composer dependencies.
- Do not modify anything under `vpnbot/` in this phase.
- `user.id` and `Payment_report.id_user` are strings (`VARCHAR`); never cast IDs to `int`.
- `user.Balance` is a 32-bit `INT`; the maximum wallet cap is `2,147,483,647`.
- All money values are integer Toman; normalize input with `normalize_amount_input()` before storage.
- Use prepared statements for every new query; never interpolate user input.
- Migrations must be idempotent and safe to re-run; `table.php` runs every migration on install/update.
- Persian UI strings go in `lang/fa.php`; add matching English keys in `lang/en.php`. Follow existing key naming.
- Tests are standalone PHP scripts: `check($name, $ok)` + `$failures` + `exit($failures ? 1 : 0)`. They must run without a DB unless explicitly gated by `MIRZA_TEST_DSN`.
- Do not change existing behavior for non-representative users except the security fixes explicitly listed.
- Keep every change inside the files named by the task; one writer per file set.

## Review Focus

- An order-linked payment must never be classified as a wallet top-up, including gateway failures between insert and link.
- Two concurrent approvals or a crash between credit and `reconciled` must not credit twice.
- A settled online gateway payment that fails a limit must become `held_limit`, not disappear or be silently rejected.
- A legacy scalar `minbalance`/`maxbalance` must never produce a `NULL` minimum.
- Persian/Arabic digits, separators, ZWNJ, decimals, negatives, and IDs larger than `INT` must behave exactly as specified.
- A demoted or non-agent user must get `not_agent`, and an expired agent must lose `pricediscount`/`maxbuyagent`.
- Seller/support must not be able to add or deduct arbitrary balance.
- Daily/monthly boundaries must use `Asia/Tehran`; monthly matches the existing Gregorian stats.

## File Structure

| File | Responsibility |
|---|---|
| `lib/amounts.php` (new) | Pure amount normalization, group-limit resolver, period bounds |
| `agent_sale_limits.php` (new) | Read rep limits, current turnover, evaluate a sale |
| `function.php` | Include helpers; deposit validation, `credit_topup`, `create_payment_report`, gateway registry, audit log, `DirectPayment` top-up branch |
| `index.php` | Deposit entry, gateway order creation, shortfall checks, receipt ownership, gateway enable check |
| `admin.php` | Rep sale-limit UI, deposit settings UI, manual-credit safety, permissions, balance history, override |
| `keyboard.php` | New admin buttons/menus; canonical gateway menu source |
| `lang/fa.php`, `lang/en.php` | New labels/messages |
| `db/tables/user.php` | Four new rep limit columns |
| `db/tables/Payment_report.php` | `purpose` column |
| `db/tables/PaySetting.php` | Seeds for new keys |
| `db/tables/BalanceLog.php` (new) | Audit table |
| `db/tables.php`, `db/indexes.php` | Register table/indexes |
| `db/migrations/019_agent_sale_and_deposit_settings.php` (new) | Idempotent schema repair + seeds + indexes |
| `cronbot/croncard.php` | Auto-approve cap, receipt check, amount match |
| `cronbot/payment_reconcile.php` | Top-up uses `credit_topup`, nested-tx safe |
| `cronbot/expireagent.php` | Reset discount/debt cap on expiry |
| `api/users.php`, `panel/user.php` | Validate/log manual balance changes |
| `tests/*_regression.php` (new) | Task-specific verification |

---

### Task 1: Amount normalization and period helpers

**Files:**
- Create: `lib/amounts.php`
- Create: `tests/amount_normalization_regression.php`
- Modify: `function.php` (add `require_once __DIR__ . '/lib/amounts.php';` near the top, after existing includes)

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `normalize_amount_input($value, bool $allowZero = false): ?int`
  - `normalize_non_negative_amount($value): ?int`
  - `resolve_group_limit($rawValue, string $role, ?int $default = null): ?int`
  - `deposit_period_bounds(string $period, string $timezone = 'Asia/Tehran'): array` → `[start, end]` as `Y/m/d H:i:s`
  - `sale_period_bounds(string $period, string $timezone = 'Asia/Tehran'): array` → `[startTs, endTs]` integers

- [ ] **Step 1: Write the failing test**

Create `tests/amount_normalization_regression.php` with:

```php
<?php
require_once __DIR__ . '/../lib/amounts.php';
$failures = 0;
function check(string $name, bool $ok): void { global $failures; if (!$ok) { $failures++; echo "FAIL: $name\n"; } }

check('persian digits', normalize_amount_input('۲۰,۰۰۰') === 20000);
check('arabic digits', normalize_amount_input('٢٠٠٠٠') === 20000);
check('ascii separators', normalize_amount_input('20,000') === 20000);
check('arabic separator', normalize_amount_input('20٬000') === 20000);
check('space separator', normalize_amount_input('20 000') === 20000);
check('zwnj separator', normalize_amount_input("20\u{200C}000") === 20000);
check('decimal rejected', normalize_amount_input('20000.5') === null);
check('exponent rejected', normalize_amount_input('2e4') === null);
check('negative rejected', normalize_amount_input('-20000') === null);
check('zero rejected', normalize_amount_input('0') === null);
check('zero allowed', normalize_amount_input('0', true) === 0);
check('huge rejected', normalize_amount_input('9999999999999999') === null);

$json = '{"f":"20000","n":"30000","n2":"40000"}';
check('role n', resolve_group_limit($json, 'n', 1) === 30000);
check('role fallback', resolve_group_limit($json, 'x', 7) === 7);
check('scalar', resolve_group_limit('50000', 'n', 1) === 50000);
check('allusers fallback', resolve_group_limit('{"allusers":"25000"}', 'n', 1) === 25000);
check('null fallback', resolve_group_limit(null, 'n', 9) === 9);

$daily = deposit_period_bounds('daily');
check('daily start', substr($daily[0], 11) === '00:00:00');
check('daily end', substr($daily[1], 11) === '23:59:59');
$monthly = deposit_period_bounds('monthly');
check('monthly first day', substr($monthly[0], 8, 2) === '01');

$range = sale_period_bounds('daily');
check('sale daily length', $range[1] - $range[0] === 86399);
$mrange = sale_period_bounds('monthly');
check('sale monthly range', $mrange[1] > $mrange[0]);

echo $failures === 0 ? "PASS\n" : "FAILURES: $failures\n";
exit($failures === 0 ? 0 : 1);
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/amount_normalization_regression.php`
Expected: FAIL with `Failed opening required .../lib/amounts.php` or undefined function.

- [ ] **Step 3: Implement `lib/amounts.php`**

Rules:
- Convert Persian `۰۱۲۳۴۵۶۷۸۹` and Arabic-Indic `٠١٢٣٤٥٦٧٨٩` to ASCII.
- Strip `,`, `٬`, `،`, ASCII spaces, `\x{200C}`, `\x{200E}`, `\x{200F}`.
- Accept only `/^[0-9]+$/`; reject empty, decimals, signs, exponents, `0x`.
- Strip leading zeros; reject more than 15 digits or value greater than `PHP_INT_MAX`.
- Return `null` for zero unless `$allowZero` is true.
- `resolve_group_limit`: if raw is a JSON array use `$role`, then `allusers`, then `$default`; if raw is a scalar numeric string/int use it; otherwise `$default`. Never emit a PHP warning for malformed JSON.
- `deposit_period_bounds`: `daily` = same Tehran date `00:00:00`–`23:59:59`; `monthly` = first/last day of the current Gregorian month; unknown period falls back to `daily`.
- `sale_period_bounds`: convert those strings to Unix timestamps with `DateTimeImmutable` and the given timezone.

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/amount_normalization_regression.php`
Expected: `PASS`

- [ ] **Step 5: Commit**

```bash
git add lib/amounts.php function.php tests/amount_normalization_regression.php
git commit -m "feat: add amount normalization and period helpers"
```

---

### Task 2: Schema, audit table, settings seeds, migration 019

**Files:**
- Modify: `db/tables/user.php` (append four columns to `columns`)
- Modify: `db/tables/Payment_report.php` (append `purpose`)
- Modify: `db/tables/PaySetting.php` (append seed keys)
- Create: `db/tables/BalanceLog.php`
- Modify: `db/tables.php` (append `BalanceLog` in dependency order)
- Modify: `db/indexes.php` only if the existing format supports prefix indexes; otherwise leave indexes to migration 019
- Create: `db/migrations/019_agent_sale_and_deposit_settings.php`
- Create: `tests/schema_limits_regression.php`

**Interfaces:**
- Consumes: nothing.
- Produces: columns `user.minsaleagent`, `user.maxsaleagent`, `user.saleperiodagent`, `user.salecapagent`; column `Payment_report.purpose`; table `BalanceLog`; PaySetting rows `dailydepositlimit`, `maxwalletbalance`, `autoconfirmmax`.

- [ ] **Step 1: Write the failing test**

Create `tests/schema_limits_regression.php` that reads source files and asserts:
- `db/tables/user.php` contains all four column names and `BIGINT`.
- `db/tables/Payment_report.php` contains `purpose`.
- `db/tables.php` contains `BalanceLog`.
- `db/tables/BalanceLog.php` contains `id_user` as `VARCHAR`, not `INT`, and `BIGINT` for `amount`.
- `db/migrations/019_agent_sale_and_deposit_settings.php` contains `minbalance`, `maxbalance`, `dailydepositlimit`, `maxwalletbalance`, `autoconfirmmax`, `purpose`, `ALTER TABLE`, and `uniq_payreport_order`.

Use the same `check()`/`$failures` pattern as Task 1.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/schema_limits_regression.php`
Expected: FAIL on missing files/strings.

- [ ] **Step 3: Implement the schema and migration**

`db/tables/user.php` columns:
```php
['minsaleagent', '0', 'BIGINT UNSIGNED NOT NULL DEFAULT 0'],
['maxsaleagent', '0', 'BIGINT UNSIGNED NOT NULL DEFAULT 0'],
['saleperiodagent', 'none', "VARCHAR(10) NOT NULL DEFAULT 'none'"],
['salecapagent', '0', 'BIGINT UNSIGNED NOT NULL DEFAULT 0'],
```
Match the exact array shape used by the file; do not invent a new format.

`db/tables/Payment_report.php`:
```php
['purpose', null, 'VARCHAR(10) NULL'],
```

`db/tables/BalanceLog.php`: same structure as other table definitions (`create`, `columns`, `seed`, `seedOnCreate` if used). DDL:
```sql
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
id_user VARCHAR(200) NOT NULL,
actor_id VARCHAR(200) NOT NULL DEFAULT '0',
amount BIGINT NOT NULL,
balance_before BIGINT NOT NULL,
balance_after BIGINT NOT NULL,
source VARCHAR(30) NOT NULL,
reason VARCHAR(255) NULL,
ref_id VARCHAR(80) NULL,
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
KEY idx_balancelog_user_time (id_user(100), created_at)
```

`db/tables/PaySetting.php` seed additions:
```php
'dailydepositlimit' => '{"f":"0","n":"0","n2":"0"}',
'maxwalletbalance' => '{"f":"0","n":"0","n2":"0"}',
'autoconfirmmax' => '0',
```

`db/migrations/019_agent_sale_and_deposit_settings.php` must be idempotent:
- Read `information_schema.COLUMNS`; build one `ALTER TABLE user ADD COLUMN ...` for the four missing columns (one ALTER for all missing). Note: `Schema::apply()` runs before migrations and may already have added them individually from `columns`; the batch ALTER is the fallback for installs where migrations run alone.
- Add `Payment_report.purpose` if missing.
- Insert missing `PaySetting` rows for the three keys; do not overwrite existing values.
- Normalize `minbalance` and `maxbalance`: decode JSON; if not an array, start with `[]`; fill `f/n/n2` from the scalar or defaults (`20000`/`1000000`); update only if changed.
- Add prefix indexes if missing:
  - `invoice`: `idx_invoice_bottype_time (bottype(64), time_sell(32))`
  - `Payment_report`: `idx_payreport_user_time (id_user(100), time(32))`, `idx_payreport_purpose (purpose)`
- Check for duplicate `Payment_report.id_order`; if none, add `uniq_payreport_order (id_order)`; if duplicates exist, do not add and write a warning to `error_log`.
- Follow the idempotent patterns in `db/migrations/018_id_payment_widen.php`.

- [ ] **Step 4: Run tests and lint**

Run:
```
php tests/schema_limits_regression.php
php -l db/migrations/019_agent_sale_and_deposit_settings.php
php -l db/tables/BalanceLog.php
```
Expected: `PASS` and no syntax errors.

- [ ] **Step 5: Commit**

```bash
git add db/tables/user.php db/tables/Payment_report.php db/tables/PaySetting.php db/tables/BalanceLog.php db/tables.php db/indexes.php db/migrations/019_agent_sale_and_deposit_settings.php tests/schema_limits_regression.php
git commit -m "feat: add agent sale limits and deposit audit schema"
```

---

### Task 3: Agent sale-limit helper

**Files:**
- Create: `agent_sale_limits.php`
- Create: `tests/agent_sale_limits_regression.php`
- Modify: `function.php` (add `require_once __DIR__ . '/agent_sale_limits.php';` after the amounts include)

**Interfaces:**
- Consumes: `deposit_period_bounds`/`sale_period_bounds` from `lib/amounts.php`.
- Produces:
  - `agent_sale_limits_get(string $repId, ?PDO $pdo = null): array`
  - `agent_sale_current_total(string $repId, string $period, ?PDO $pdo = null): int`
  - `agent_sale_evaluate(array $limits, int $amount): array`
  - `agent_sale_check(string $repId, int $amount, ?PDO $pdo = null): array`

- [ ] **Step 1: Write the failing test**

Create `tests/agent_sale_limits_regression.php`:
- Include `agent_sale_limits.php` and `lib/amounts.php`.
- Test `agent_sale_evaluate` with:
  - `['is_agent'=>false]` → `code === 'not_agent'`.
  - `['is_agent'=>true,'min'=>50000,'max'=>0,'cap'=>0,'current'=>0]`, amount `40000` → `min`.
  - min `0`, max `55000`, amount `60000` → `max`.
  - cap `100000`, current `90000`, amount `20000` → `cap`.
  - cap `100000`, current `90000`, amount `10000` → `ok`, `remaining` `0`.
- Static assertions: file contains `botsaz`, `time_sell BETWEEN`, `agent` check, `Status IN`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/agent_sale_limits_regression.php`
Expected: FAIL (missing file/function).

- [ ] **Step 3: Implement `agent_sale_limits.php`**

Add `require_once __DIR__ . '/lib/amounts.php';` at the top of `agent_sale_limits.php` so the file is self-contained when `vpnbot` later includes it directly.

`agent_sale_limits_get`:
- Use `$pdo ?: $GLOBALS['pdo']`.
- `SELECT id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent FROM user WHERE id = ?`.
- If not found or `agent` not in `['n','n2']`: return `['is_agent'=>false,'min'=>0,'max'=>0,'period'=>'none','cap'=>0,'current'=>0,'remaining'=>null]`.
- Otherwise compute `current` only when `period !== 'none'` and `cap > 0`.
- Return `['is_agent'=>true,'min'=>(int)...,'max'=>(int)...,'period'=>...,'cap'=>(int)...,'current'=>...,'remaining'=>max(0, cap-current)]`.

`agent_sale_current_total`:
- `SELECT bot_token FROM botsaz WHERE id_user = ? LIMIT 1`; if none return 0.
- Sum `invoice.price_product` where `bottype = :bot_token`, `Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')`, and `time_sell BETWEEN :start AND :end`.
- Bind start/end as strings (10-digit timestamps), not ints, so MySQL can use the VARCHAR index. Do not `CAST`.

`agent_sale_evaluate`:
- If `!is_agent` → `['ok'=>false,'code'=>'not_agent','message'=>'این کاربر نماینده نیست.','current'=>0,'remaining'=>null]`.
- Check min, max, cap in that order; return Persian messages with `number_format`.
- `ok` returns `remaining` = `cap > 0 ? max(0, cap-current-amount) : null`.

`agent_sale_check`:
- Call `agent_sale_limits_get`, then `agent_sale_evaluate`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/agent_sale_limits_regression.php`
Expected: `PASS`

- [ ] **Step 5: Commit**

```bash
git add agent_sale_limits.php function.php tests/agent_sale_limits_regression.php
git commit -m "feat: add representative sale limit helper"
```

---

### Task 4: Deposit core helpers and `DirectPayment`

**Files:**
- Modify: `function.php`
- Create: `tests/deposit_core_regression.php`

**Interfaces:**
- Consumes: `normalize_amount_input`, `resolve_group_limit`, `deposit_period_bounds`, `agent_sale_*`.
- Produces:
  - `deposit_limits_get(string $role): array` → `['min'=>int,'max'=>int]`
  - `deposit_method_limits_get(string $methodKey, string $role): array`
  - `validate_topup_amount(string $userId, int $amount, string $methodKey = '', string $excludePaymentId = ''): array`
  - `credit_topup(string $paymentId, bool $allowLimitOverride = false): array`
  - `log_balance_change(string $userId, int $amount, int $before, int $after, string $source, string $reason = '', string $actorId = '0', string $refId = ''): void`
  - `create_payment_report(string $userId, int $amount, string $method, string $step, string $purpose, array $user = []): array`
  - `get_payment_gateways_config(): array`
  - `payment_method_enabled(string $callback): bool`
  - `notify_payment_held(string $paymentId, string $reason): void`

- [ ] **Step 1: Write the failing test**

Create `tests/deposit_core_regression.php` that reads `function.php` and asserts:
- `deposit_limits_get`, `validate_topup_amount`, `credit_topup`, `create_payment_report`, `get_payment_gateways_config` exist as function definitions.
- `credit_topup` body contains `inTransaction`, `FOR UPDATE`, `reconciled='delivered'`, `held_limit`, `BalanceLog`.
- `create_payment_report` body contains `purpose`, `linkPaymentToOrder`.
- `get_payment_gateways_config` contains all 12 callbacks: `cart_to_offline`, `aqayepardakht`, `zarinpal`, `variza`, `plisio`, `nowpayment`, `iranpay1`, `iranpay2`, `iranpay3`, `iranpay4`, `digitaltron`, `startelegrams`.
- `DirectPayment` top-up branch calls `credit_topup`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/deposit_core_regression.php`
Expected: FAIL on missing definitions.

- [ ] **Step 3: Implement the helpers**

`deposit_limits_get($role)`:
- Read `PaySetting.ValuePay` for `minbalance`/`maxbalance` with `select(...)`.
- Use `resolve_group_limit($raw, $role, 20000)` and `resolve_group_limit($raw, $role, 1000000)`.
- Return ints; never `null`.

`deposit_method_limits_get($methodKey, $role)`:
- Map callback/method keys to the existing per-gateway min/max keys (copy the table from the spec).
- Read each scalar; if missing/0, fall back to `deposit_limits_get($role)`.
- Return `['min'=>int,'max'=>int]`.

`validate_topup_amount($userId, $amount, $methodKey = '', $excludePaymentId = '')`:
- `$amount = normalize_amount_input($amount)`; null → `['ok'=>false,'code'=>'invalid',...]`.
- Global min/max; method min/max.
- Load user `agent`, `Balance`; if missing → invalid.
- `dailydepositlimit` via `resolve_group_limit`; if > 0, sum today's paid top-ups + recent pending top-ups (last 30 minutes) and reject if `sum + amount > limit`. Exclude the row with `id_order = $excludePaymentId` when it is being credited, so the current payment is not counted twice.
  - Identify top-ups with `purpose='topup'` or legacy null purpose not linked to invoice/service.
  - `Payment_report.time` is `Y/m/d H:i:s`; use string `BETWEEN` bounds from `deposit_period_bounds('daily')`.
- `maxwalletbalance` via `resolve_group_limit`; if > 0 and `Balance + amount > max`, reject; cap the setting at `2147483647`.
- Return `['ok'=>true,'code'=>'ok','message'=>'']`.

`credit_topup($paymentId, $allowLimitOverride = false)`:
- Load `Payment_report` by `id_order`; return `not_found` if absent.
- If `payment_Status` in `reject/rejected/expire` or `refunded_at` non-empty → `already_closed`.
- Determine purpose: `purpose` column; if null, linked order check; if order → `not_topup`.
- Normalize `price`; if null → `invalid`.
- If `!$allowLimitOverride`, call `validate_topup_amount($userId, $amount, '', $paymentId)`; if not ok → update `reconciled='held_limit'`, call `notify_payment_held`, return the error. Do not begin a transaction before this hold update. Per-method limits are enforced at creation; at credit the global/daily/wallet limits are the defense-in-depth layer.
- `$ownTx = !$pdo->inTransaction(); if ($ownTx) $pdo->beginTransaction();`
- Claim. When `$allowLimitOverride` is true and the current `reconciled` is `held_limit`, allow it:
  ```sql
  UPDATE Payment_report SET reconciled='delivered', payment_Status='paid'
  WHERE id_order=?
    AND (reconciled IS NULL OR reconciled='' OR (? = 1 AND reconciled='held_limit'))
    AND (refunded_at IS NULL OR refunded_at='')
    AND payment_Status NOT IN ('reject','rejected','expire')
  ```
  Bind the override flag as an integer. If `rowCount() !== 1`: rollback if `$ownTx`, return `already`.
- `SELECT Balance FROM user WHERE id=? FOR UPDATE`; capture before.
- Re-check max wallet under lock (unless `$allowLimitOverride`); on failure roll back and set `held_limit` outside the transaction.
- Even with `$allowLimitOverride`, refuse if `Balance + amount > 2147483647` because `user.Balance` is a 32-bit `INT`; return `overflow` and do not credit.
- `addBalance($userId, $amount)`; capture after.
- `log_balance_change($userId, $amount, $before, $after, 'deposit', '', '0', $paymentId)`.
- Commit if `$ownTx`; on exception roll back and rethrow/return `error`.
- Return `['ok'=>true,'code'=>'ok','message'=>'']` on success; `held_limit` and `already` are not success.

`log_balance_change`: insert into `BalanceLog` with the new columns; swallow/log errors only if the surrounding transaction must not fail? Prefer propagate inside transaction.

`create_payment_report($userId, $amount, $method, $step, $purpose, $user = [])`:
- Normalize amount; reject null/<=0.
- `$purpose` must be `topup` or `order`; derive from `$step` if empty.
- For `order`:
  - `get_step_payment_buy`: require `Processing_value_one`; `SELECT id_invoice, id_user, payable_amount FROM invoice WHERE id_invoice=? AND id_user=?`; verify `intval(payable_amount) === $amount`.
  - `get_step_payment_service`: same for `service_other` (`id`, `id_user`, `payable_amount`).
  - Reject if missing/mismatch.
- For `topup`: call `validate_topup_amount($userId, $amount)` and reject if not ok. This is defense in depth even though `index.php` validates before calling.
- Generate `id_order` with the existing random-string pattern (read one gateway branch; use the same length/alphabet, e.g. `bin2hex(random_bytes(16))`).
- Insert `Payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,purpose)` with `time = date('Y/m/d H:i:s')`, status `Unpaid`.
- For `order`, call `linkPaymentToOrder($id_order, $user)` and verify it updated exactly one row. Change `linkPaymentToOrder` to return `rowCount() > 0`; existing callers may ignore the return.
- If link fails: update the row to `payment_Status='expire'`, return `['ok'=>false,'message'=>'...']`.
- Return `['ok'=>true,'id_order'=>$id_order]`.

`get_payment_gateways_config`: return the 12-entry map with `status_key`, `on_value`, `min_key`, `max_key`, `label`. Use the exact keys from the spec; `iranpay3` uses `minbalanceiranpay`/`maxbalanceiranpay`.

`payment_method_enabled($callback)`: look up config; read the status key; compare with `on_value`; missing key → false.

`notify_payment_held($paymentId, $reason)`:
- Load the payment/user and send a Telegram message to administrator IDs using the same admin-notification pattern as the card receipt handler in `index.php` (read that block; reuse `sendmessage`/`sendMessage` and the admin list query). Include the payment id, amount, user id, and reason. If no admin ids, write to `error_log`.

`DirectPayment` changes:
- After loading `$Payment_report`, determine `$purpose` (`purpose` column or linked order fallback).
- If `order`: compare `intval($Payment_report['price'])` with `payable_amount` of the linked invoice/service; mismatch → set `held_limit`, notify, return `['ok'=>false,'code'=>'amount_mismatch']`. Do not credit.
- If `topup`: call `credit_topup($order_id)` and return its result. Remove the old direct `addBalance` + separate `reconciled` updates.
- Order-delivery branches return `['ok'=>true,'code'=>'delivered']` after successful delivery, and `['ok'=>false,...]` on failure.
- Do not add a catch-and-compensate that can double-credit; if an exception occurs, let the caller/reconcile handle it.
- Callers (`Confirm_pay_`, `cronbot/croncard.php`) must only apply cashback when the returned `ok` is true; if `reconciled` is `held_limit`, skip cashback and leave it for the admin override.

- [ ] **Step 4: Run test and lint**

Run:
```
php tests/deposit_core_regression.php
php -l function.php
```
Expected: `PASS`, no syntax errors.

- [ ] **Step 5: Commit**

```bash
git add function.php tests/deposit_core_regression.php
git commit -m "feat: add hardened deposit helpers and idempotent credit"
```

---

### Task 5: Wire deposit hardening into `index.php`

**Files:**
- Modify: `index.php`
- Create: `tests/deposit_index_regression.php`

**Interfaces:**
- Consumes: Task 1/4 helpers.
- Produces: no new public functions; all gateway order creation goes through `create_payment_report`.

- [ ] **Step 1: Write the failing test**

Create `tests/deposit_index_regression.php` with source assertions:
- `index.php` contains `normalize_amount_input` in the `Add_Balance`/`getprice` area.
- No remaining raw `INSERT INTO Payment_report` inside `index.php` gateway branches; instead `create_payment_report`.
- Contains `payment_method_enabled`.
- Contains `validate_topup_amount`.
- Receipt handlers `getresidcurrency` and `cart_to_cart_user` contain `id_user` in their order lookup.
- Contains `purpose`/`get_step_payment_buy`/`get_step_payment_service` mapping.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/deposit_index_regression.php`
Expected: FAIL.

- [ ] **Step 3: Implement the `index.php` changes**

1. Deposit entry (around 5037–5083):
   - Replace `json_decode`/`is_numeric` with `normalize_amount_input($text)`.
   - Use `deposit_limits_get($user['agent'])` for min/max.
   - Use `validate_topup_amount($from_id, $amount)` for daily/wallet checks; show its message.
   - Store normalized amount in `Processing_value`.

2. Gateway selection (around 5084–5101):
   - Before branching, resolve the callback's config and call `payment_method_enabled`; reject disabled methods.
   - Require a valid payment step (`get_step_payment`, `get_step_payment_buy`, `get_step_payment_service`).
   - After loading `payable_amount`, normalize it; derive `$purpose` from the step.
   - For `get_step_payment` (top-up/shortfall), call `validate_topup_amount` with the method key; reject if not ok.
   - Replace each branch's `INSERT INTO Payment_report` with:
     ```php
     $payment = create_payment_report($from_id, $amount, $methodLabel, $user['step'], $purpose, $user);
     if (!$payment['ok']) { /* show message; return */ }
     $randomString = $payment['id_order'];
     ```
   - Remove the later `linkPaymentToOrder($randomString, $user)` calls; `create_payment_report` links order payments itself.
   - For gateways that call an HTTP API between insert and use, the helper already linked the order; the gateway call can proceed.
   - Keep `Payment_report` inserts outside `index.php` (admin/vpnbot) untouched.

3. Shortfall flows (around 2604–2608, 4915–4921, 6376–6379):
   - After setting the step and amount, call `validate_topup_amount`; if the gap is below min or above max/daily/wallet, show a clear message and route the user to `Add_Balance` instead of creating a gateway payment.
   - Do not change the rest of these flows (state loss is out of scope).

4. Receipt ownership:
   - `getresidcurrency` and `cart_to_cart_user`: add `id_user = $from_id` to the lookup.
   - `sendresidcart-<id>`: if it does not already check ownership/status before the 2-minute cooldown, add both checks.

5. Remove/ignore dead paths:
   - Do not add new handling for `iranpay3` `getvoocherx`; leave the existing dead path but ensure it cannot create a payment without the helper (it will fail the step check).

- [ ] **Step 4: Run test and lint**

Run:
```
php tests/deposit_index_regression.php
php -l index.php
```
Expected: `PASS`, no syntax errors.

- [ ] **Step 5: Commit**

```bash
git add index.php tests/deposit_index_regression.php
git commit -m "fix: route all deposit orders through hardened validation"
```

---

### Task 6: Representative sale-limit admin UI

**Files:**
- Modify: `admin.php`
- Modify: `keyboard.php`
- Modify: `lang/fa.php`, `lang/en.php`
- Create: `tests/admin_sale_limits_regression.php`

**Interfaces:**
- Consumes: `agent_sale_limits_get`, `agent_sale_evaluate`, `normalize_non_negative_amount`.
- Produces: admin callbacks/steps (internal), no public functions.

- [ ] **Step 1: Write the failing test**

Create `tests/admin_sale_limits_regression.php` with source assertions:
- `admin.php` contains `agentsale_`, `setminsale_`, `setmaxsale_`, `saleperiod_`, `setsalecap_`.
- Handlers contain `getminsaleagent`, `getmaxsaleagent`, `getsalecapagent`.
- `keyboard.php` contains the new menu labels.
- `lang/fa.php` contains the new labels.
- The handlers are guarded by `administrator`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/admin_sale_limits_regression.php`
Expected: FAIL.

- [ ] **Step 3: Implement the UI**

In `manageuser_<id>` keyboard (around 2366–2388), for `agent` in `['n','n2']`, add a `agentsale_<id>` button labeled «مدیریت فروش نماینده». The submenu has:
- `setminsale_<id>` → prompt, store target id in `Processing_value`, step `getminsaleagent`.
- `setmaxsale_<id>` → step `getmaxsaleagent`.
- `saleperiod_<id>` → inline keyboard with `saleperiod_set_none_<id>`, `saleperiod_set_daily_<id>`, `saleperiod_set_monthly_<id>`.
- `setsalecap_<id>` → step `getsalecapagent`.
- `agentsalestats_<id>` → show `agent_sale_limits_get` summary.

Handlers:
- Administrator-only (`$adminrulecheck['rule'] == 'administrator'`).
- Min/max: `normalize_non_negative_amount`; if both > 0 and max < min → error.
- Cap: `normalize_non_negative_amount`; if `saleperiodagent != none` and cap > 0 and cap < current sales → reject with current amount.
- Period: update `saleperiodagent`; if `none`, cap can stay.
- Show summary in `manageuser` text and in the submenu: min/max, period/cap, current sales, remaining.
- Add note: «اعمال در ربات فروش: فاز بعد».

Add lang keys in `lang/fa.php` and `lang/en.php` following existing naming; keep Persian copy consistent with the spec.

- [ ] **Step 4: Run test and lint**

Run:
```
php tests/admin_sale_limits_regression.php
php -l admin.php
php -l keyboard.php
php -l lang/fa.php
php -l lang/en.php
```
Expected: `PASS`, no syntax errors.

- [ ] **Step 5: Commit**

```bash
git add admin.php keyboard.php lang/fa.php lang/en.php tests/admin_sale_limits_regression.php
git commit -m "feat: add representative sale limit admin UI"
```

---

### Task 7: Deposit admin settings, permissions, override, balance history

**Files:**
- Modify: `admin.php`
- Modify: `keyboard.php`
- Modify: `lang/fa.php`, `lang/en.php`
- Create: `tests/admin_deposit_settings_regression.php`

**Interfaces:**
- Consumes: `normalize_amount_input`, `resolve_group_limit`, `credit_topup`, `log_balance_change`, `deposit_limits_get`.
- Produces: admin callbacks/steps for `dailydepositlimit`, `maxwalletbalance`, `autoconfirmmax`; override callback; balance history.

- [ ] **Step 1: Write the failing test**

Create `tests/admin_deposit_settings_regression.php` with source assertions:
- `admin.php` contains `dailydepositlimit`, `maxwalletbalance`, `autoconfirmmax`.
- Contains `override_deposit_` and `manual_override`.
- Contains explicit `administrator` checks around `addbalanceuser_`, `addbalanceusercurrent`, `lowbalanceuser_`, `addbalancemanual`.
- Contains `balancelog_` and `BalanceLog`.
- `keyboard.php` contains the new payment-settings buttons.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/admin_deposit_settings_regression.php`
Expected: FAIL.

- [ ] **Step 3: Implement the settings and safety changes**

1. Payment settings menu:
   - Add «سقف واریز روزانه» → role picker `f/n/n2/allusers` → amount step; save JSON to `PaySetting.dailydepositlimit`.
   - Add «سقف موجودی کیف پول» → same; validate max `2147483647`.
   - Add «سقف تأیید خودکار رسید» → numeric; save `PaySetting.autoconfirmmax`.
   - Fix existing `minbalance`/`maxbalance` handlers: use `normalize_amount_input`/`normalize_non_negative_amount`, support scalar values without fatal, and make `allusers` effective via the resolver.

2. Manual credit safety:
   - `addbalamceuser_`: administrator-only; prompt amount after validating the payment row; on submit, validate amount, atomically claim `payment_Status` (not read-then-write), use `addBalance`, write `BalanceLog` with source `manual`, and store the difference from `Payment_report.price` in `reason` if any.
   - `addbalanceuser_`, `addbalanceusercurrent`, `lowbalanceuser_`, `addbalancemanual`: add explicit `administrator` checks, normalize amounts, use `addBalance`/`deductBalance`, and log with source `manual`.
   - `Confirm_pay_`: keep `administrator || Seller`, remove the catch-and-compensate block that can double-credit, and rely on `credit_topup` idempotency. Apply cashback only when `DirectPayment` returns `ok` and `reconciled` is not `held_limit`.

3. Override:
   - Add `override_deposit_<id_order>` callback, administrator-only.
   - Show the payment/user/amount/current role limits, ask for a reason via step `override_deposit_reason`, then call `credit_topup($id_order, true)` (allowLimitOverride) and log `manual_override`. If `credit_topup` returns `already`, show that.
   - If the held payment was already marked `paid` by the gateway, keep that status; the override only changes `held_limit` → `delivered`.

4. Balance history:
   - Add `balancelog_<id>` button in `manageuser`; query `BalanceLog` for the user, last 10 rows; render one plain-text message with date, amount, source, actor, reason. Add a note that order deductions are not included.

5. Gateway menu:
   - Point `keyboard.php`'s gateway map at `get_payment_gateways_config()` or add the missing min/max/status keys so the menu and `index.php` agree. Fix `iranpay3` keys if the menu references them.

6. Lang keys for all new labels/messages.

- [ ] **Step 4: Run test and lint**

Run:
```
php tests/admin_deposit_settings_regression.php
php -l admin.php
php -l keyboard.php
```
Expected: `PASS`, no syntax errors.

- [ ] **Step 5: Commit**

```bash
git add admin.php keyboard.php lang/fa.php lang/en.php tests/admin_deposit_settings_regression.php
git commit -m "feat: harden admin deposit settings and balance controls"
```

---

### Task 8: Cron, API, panel, and agent expiry

**Files:**
- Modify: `cronbot/croncard.php`
- Modify: `cronbot/payment_reconcile.php`
- Modify: `cronbot/expireagent.php`
- Modify: `api/users.php`
- Modify: `panel/user.php`
- Create: `tests/payment_ops_regression.php`

**Interfaces:**
- Consumes: `credit_topup`, `normalize_amount_input`, `log_balance_change`, `get_payment_gateways_config`.
- Produces: no new public functions.

- [ ] **Step 1: Write the failing test**

Create `tests/payment_ops_regression.php` with source assertions:
- `croncard.php` contains `autoconfirmmax`, `message_id`, and a `payable_amount` comparison.
- `payment_reconcile.php` top-up branch calls `credit_topup` (or the shared helper) and has no duplicate credit path.
- `expireagent.php` resets `pricediscount` and `maxbuyagent`.
- `api/users.php` contains `normalize_amount_input` and `BalanceLog`/`log_balance_change` near `add_balance`.
- `panel/user.php` contains `normalize_amount_input` and `log_balance_change`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/payment_ops_regression.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

1. `cronbot/croncard.php`:
   - Read `autoconfirmmax`; skip if amount > cap.
   - Skip if `message_id` empty.
   - For a linked order, compare `Payment_report.price` to `invoice.payable_amount`/`service_other.payable_amount`; mismatch → skip and notify admin.
   - Keep the atomic status claim; let `DirectPayment` handle top-up idempotency.
   - Apply cashback only when `DirectPayment` returns `ok` and `reconciled` is not `held_limit`.

2. `cronbot/payment_reconcile.php`:
   - Top-up branch: call `credit_topup($order['id_order'])` instead of the manual claim+addBalance. Since `credit_topup` detects an open transaction, it will reuse the existing one.
   - Remove any duplicate `reconciled` claim for that branch; keep order-delivery claims unchanged.

3. `cronbot/expireagent.php`:
   - On expiry, set `agent='f'`, `expire=NULL`, `pricediscount='0'`, `maxbuyagent='0'`.

4. `api/users.php`:
   - `add_balance`: normalize amount, reject invalid/<=0, use `addBalance`, log source `api` with actor `0` and a reason.
   - Include the new rep limit fields in the user get/set endpoints if the existing endpoint already exposes `maxbuyagent`/`pricediscount`; otherwise add read/write support for `minsaleagent`, `maxsaleagent`, `saleperiodagent`, `salecapagent` with administrator-level API auth.
   - Do not change unrelated endpoints.

5. `panel/user.php`:
   - Normalize balance changes, use `addBalance`/`deductBalance`, log source `panel` with the admin session id if available.
   - If the panel exposes agent fields, add the four new fields with validation.

- [ ] **Step 4: Run test and lint**

Run:
```
php tests/payment_ops_regression.php
php -l cronbot/croncard.php
php -l cronbot/payment_reconcile.php
php -l cronbot/expireagent.php
php -l api/users.php
php -l panel/user.php
```
Expected: `PASS`, no syntax errors.

- [ ] **Step 5: Commit**

```bash
git add cronbot/croncard.php cronbot/payment_reconcile.php cronbot/expireagent.php api/users.php panel/user.php tests/payment_ops_regression.php
git commit -m "fix: harden cron, API, and panel payment operations"
```

---

### Task 9: Full verification and review

**Files:**
- No production files unless a failure requires a fix.
- Update: `docs/superpowers/specs/2026-11-30-agent-sale-limits-deposit-hardening-design.md` only if implementation reveals a design correction.

- [ ] **Step 1: Run all regression tests**

Run:
```
php tests/amount_normalization_regression.php
php tests/schema_limits_regression.php
php tests/agent_sale_limits_regression.php
php tests/deposit_core_regression.php
php tests/deposit_index_regression.php
php tests/admin_sale_limits_regression.php
php tests/admin_deposit_settings_regression.php
php tests/payment_ops_regression.php
```
Expected: every script prints `PASS`.

- [ ] **Step 2: Lint every changed PHP file**

Run `git diff --name-only` to list changed files, then `php -l` each. If `git diff` is empty because tasks committed, use `git diff --name-only HEAD~8..HEAD` or list the files explicitly.

- [ ] **Step 3: Run repository checks**

Run:
```
php tools/check-sql-placeholders.php
php tools/check-encoding.php
```
Expected: pass. If `tools/check-encoding.php` flags a new file, fix its encoding.

- [ ] **Step 4: Schema smoke (only if a MySQL test DB is configured)**

Run `php table.php` and verify:
- `user` has the four new columns.
- `Payment_report` has `purpose`.
- `BalanceLog` exists.
- `PaySetting` has the three new keys.
- Indexes exist; unique `id_order` is present only if no duplicates.
If no DB is configured (`config.php` placeholders), record that this step was skipped.

- [ ] **Step 5: Manual smoke checklist**

- Deposit below min from the normal path → rejected.
- Persian digits/separators accepted; decimal/negative/exponent rejected.
- Scalar `minbalance` in DB → still rejects below min.
- Shortfall below min → rejected and routed to wallet top-up.
- Two concurrent receipt approvals → one credit.
- Simulated crash between credit and `reconciled` → reconcile does not double-credit.
- Online settled payment above a limit → `held_limit` + admin message + override works.
- Disabled gateway callback → rejected.
- Rep sale limits save, display, and report correctly; note says enforcement is phase 2.
- Seller cannot add/deduct arbitrary balance; can approve a receipt.
- Expired agent has `pricediscount=0` and `maxbuyagent=0`.

- [ ] **Step 6: Gemini review**

Send the final diff to Gemini MCP (`ask_gemini_web`) with the spec, the changed files, and the verification output. Ask for correctness, regressions, missed requirements, and security issues. Apply only verified findings, re-run tests, and stop after one review round.

- [ ] **Step 7: Commit any verification fixes**

```bash
git add -A
git commit -m "test: verify agent limits and deposit hardening"
```
Only commit if there are changes.

---

## Self-Review Notes

- Spec coverage: rep limits (Tasks 2, 3, 6), deposit normalization/validation (Tasks 1, 4, 5), idempotency (Task 4, 8), permissions (Tasks 6, 7, 8), migration/settings (Task 2), tests (all tasks), vpnbot deferral (no task touches `vpnbot/`).
- Type consistency: `user.id`/`id_user` are strings; amounts are ints; `agent_sale_check` returns `ok/code/message/current/remaining`; `credit_topup` returns `ok/code/message`.
- Review Focus items each have a test or a manual smoke step.
- Scope trim: the audit UI is one plain-text message; `BalanceLog` is not wired into every bonus/refund path; state-resume for non-order shortfalls is explicitly deferred.
