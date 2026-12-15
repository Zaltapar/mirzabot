# Duplicate-Receipt Detection Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add flag-only duplicate-receipt detection (exact + visual) for photo and text receipts across the main bot, both vpnbot copies, manual-credit/override paths, cron auto-confirm, and admin approval, with explicit admin override and no intake blocking.

**Architecture:** One shared fail-open service `lib/receipt_dedupe.php` (loaded by root `function.php`, which main bot, admin, cron, and both vpnbots already load) owns text normalization/guarding, fingerprint build/persist/lookup/flag, the caller-owned named-lock gate contract, and warning/preview rendering. Receipt fingerprints and duplicate/override metadata live only on `Payment_report` (normal indexes, no unique key); every paid transition re-checks under one caller-held MySQL `GET_LOCK` spanning gate + fresh recheck + atomic claim + delivery, released in `finally`.

**Tech Stack:** PHP >= 8.2 (platform pinned 8.2.0), MySQL/PDO, GD (target host), Telegram Bot API, Composer. New dependency pinned exactly: `jenssegers/imagehash` 0.11.0 (MIT) behind an internal adapter. OCR (Phase 3) is reserved as a null interface only — no Tesseract, no OCR call in Phase 1.

**Spec:** `/root/mirzabot/docs/superpowers/specs/2026-12-15-duplicate-receipt-detection-design.md` (binding; executors read both this plan and the spec). Approved flow diagram: `/root/mirzabot/docs/superpowers/specs/assets/2026-12-15-receipt-duplicate-flow.svg`.

## Global Constraints

- Approach 2 only: exact tier + visual dHash tier, **flag-only** with explicit admin override. Intake never hard-blocks, auto-rejects, penalizes, or bans a user; clean rows pay normally.
- **No UNIQUE constraint** on any receipt fingerprint column; duplicate rows must remain insertable and notifiable. Existing `uniq_payreport_order` (migration 020) stays untouched.
- Never reuse `dec_not_confirmed` for fingerprints: it is overwritten by reject (`admin.php:2346`) and auto-confirm (`cronbot/croncard.php:84-85`). Fingerprints, flags, and overrides live only in the new `receipt_*` columns.
- Match scope is global across users/orders/bots for `file_unique_id`, `receipt_sha256`, `receipt_text_hash`, and `receipt_phash`, over statuses `paid` + `waiting` only (exclude `reject`/`rejected`/`expire`). **`file_id` matches are filtered to the owning bot** (`bottype` blank/null = main, else the vpnbot token) because `file_id` is bot-scoped.
- Visual tier: `jenssegers/imagehash` **0.11.0 exactly** (no caret), dHash64 v1, stored lowercase hex validated with `^[0-9a-f]{16}$` before any comparison; provisional `phash_max_distance = 8` of 64, configurable. Any GD/corrupt-image/download exception degrades to exact/IDs only.
- Text tier now (including card-to-card): plain text only, passed by `receipt_text_guard_accepts()` — non-empty after trim, ≤ 4096 chars, at least one ASCII digit after Persian/Arabic-Indic normalization (Phase 1 default), not starting with `/`, and not equal (after label normalization) to any resolved navigation/menu/back label or raw keyboard key.
- Single-photo rule on **every** receipt path (main card, main crypto, both vpnbots): reject `media_group_id`, documents/PDF/video/sticker/contact with the receipt prompt + `$backuser` keyboard, step stays armed; never claim/store/notify/flag invalid input. In crypto the guard runs **before** `step('home')` (`index.php:6308`), the waiting claim (`6317-6318`), and the `dec_not_confirmed` write (`6425`).
- Fail-open everywhere: capture/download/hash/lookup errors are logged (order id + stage + short message, never raw image/text) and never block submission or payment — **except** an already-persisted duplicate flag, which a lock timeout or detection error must never bypass.
- Single lock contract: paid-path handlers are the lock owners. `receipt_paid_gate()` never acquires/releases the lock; the handler acquires `mirza_receipt_gate` once and holds it across gate + fresh recheck + atomic claim/UPDATE + credit/delivery, releasing in `finally` (pattern: `cronbot/agent_payg.php:316-340`). Do not copy the never-released per-user lock at `index.php:68-75`. Lock timeout (`GET_LOCK != 1`) = log + fail-open via the unchanged atomic claim predicate.
- Override metadata (`receipt_duplicate_override_by/at`) is recorded **only** via `receipt_record_override()` when the row is still flagged and non-terminal, and only after the guarded claim reports rowCount success (or inside the same transaction after its claim UPDATE). A lost claim is never treated as approved.
- `credit_topup(string $paymentId, bool $allowLimitOverride = false, bool $allowDuplicateOverride = false)` and `DirectPayment($order_id, $image = 'images.jpg', bool $duplicateOverrideAuthorized = false)`: default `false` everywhere; `true` only from the guarded `dup_override_` flow. Gateway rows have no fingerprints and pass unchanged.
- `admin_deposit_override_recoverable()` returns `false` for any receipt-bearing row; `override_deposit_` is never offered and never passes duplicate override. Receipt topups route through `Confirm_pay_` or manual credit (both gated).
- `dup_override_credit_<order>` is handled **before** generic `dup_override_<order>` (anchored/distinct regexes) and is administrator-only even though `dup_override_` is added to the Seller `$limitedRoleCallbackPrefixes` allowlist (`admin.php:512-520`) for Seller confirm override.
- Privacy: no original image bytes in DB or `storage/` (in memory/temp only, temp deleted in `finally`); store only `file_id`, `file_unique_id`, hashes, and a ≤500-char normalized text preview with inherited row retention. `api/payment.php` `pay_payment` must select explicit safe columns — never `*`, never any `receipt_*`/`dec_not_confirmed` column. Prior-photo preview uses **only the current bot's token**; cross-bot prior falls back to metadata/text. Escape every touched HTML interpolation with `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
- Schema: columns declared in `db/tables/Payment_report.php` `columns` (`:20-30`, auto-added by `db/Schema.php:66-72`) **and** an idempotent `db/migrations/029_receipt_duplicate_detection.php` (highest existing migration is `028_widget_oauth_state.php`; migrations re-run every bootstrap via `db/bootstrap.php:15-17`, so guards are mandatory). Indexes go in `db/indexes.php` (normal indexes only; `receipt_file_id`(100) prefix per repo convention `:10-14`). Bootstrap runs from install/`table.php`, not per request.
- vpnbot: patch the identical handler region 73–190 in **each** of `vpnbot/Default/admin.php` and `vpnbot/update/admin.php` in place — never copy one file over the other (they differ at `264+`/`447+`: diff hunks 267-286, 290-293, 450-459). `vpnbot/Default/index.php` and `vpnbot/update/index.php` are currently identical, as are both `botapi.php` and both `text.json`; re-verify with `diff -q` before patching and keep them consistent.
- Test-window constraints are intentional-change points, not compression targets (spec §5.8): `tests/admin_deposit_settings_regression.php:176` slices `Confirm_pay_` to a fixed 7000 chars (~302 chars headroom) — Task 8 replaces that fixed window with extraction to the next branch (`reject_pay_`), the same segment pattern `tests/vpnbot_payment_confirm_regression.php:98-107` already uses, keeping needles `claimPaymentPaid($order_id)`, `DirectPayment($order_id)`, refunded/status checks, `paymentApproved` ordering (all presence/relative-order assertions, no absolute offsets). `tests/vpnbot_payment_confirm_regression.php:111-168` requires the exact `/Confirm_pay_(\w+)/` needle, claim predicate, `rowCount() !== 1`, ≥2 `clearSelectCache('Payment_report')`, previous-status rollback, and claim-before-`DirectPaymentbot` order.
- Language strings: new/changed keys in all four `lang/{fa,en,ru,zh}.php`; vpnbot literal Persian strings follow that file's existing style. Keep `Confirm_pay_`/`reject_pay_` callback conventions unchanged.
- AGPL-3.0-or-later; package versions pinned exactly. No framework, no new admin UI, no web-panel change (`panel/payment.php` stays metadata-only), gateway callback paths unchanged.

## Review Focus

- **RF1 — Menu/command text swallowed as a receipt:** a user taps a resolved menu label, raw key (`text_sell`), back button, or `/start` while a receipt step is armed (several such handlers sit *after* the receipt branch in `index.php`: 6600, 6605, 6950, 6956, 6967, 7071, 7073, 7164, 7172, 7180). Reasonable expectation: prompt again with the back keyboard, step stays armed, nothing claimed/stored/notified. Pinned by the guard tests in Task 2 and the intake tests in Tasks 6–7.
- **RF2 — Simultaneous duplicate submissions race at intake:** two identical receipts land before either is `paid`; both look clean. Expectation: intake flags later, but the authoritative recheck at every paid transition blocks the second payment without explicit override. Pinned by gate tests in Tasks 4, 8, 9, 10, 11.
- **RF3 — Lock timeout used to bypass a persisted flag:** `GET_LOCK` times out under contention on an already-flagged row. Expectation: fail-open still performs fresh read + flag check and the atomic claim predicate, so the flag is never bypassed. Pinned in Task 4 (gate contract) and Task 8.
- **RF4 — Cross-bot `file_id` collision / wrong-token preview:** the same `file_id` string on another bot, or a prior receipt belonging to a different bot, is shown/matched as if local. Expectation: `file_id` exact match is owner-bot-scoped, and prior preview is sent only with the current bot's token, else metadata/text fallback. Pinned in Tasks 3, 6, 7.
- **RF5 — Receipt fingerprints leaking through a public API:** `api/payment.php` returns `SELECT *`. Expectation: public responses contain no `receipt_*` column and no `dec_not_confirmed`. Pinned in Task 12.
- **RF6 — Visual false positive on a legitimate similar screenshot (same bank template):** dHash distance ≤ 8 for a genuine new payment. Expectation: flag-only — admin sees warning + prior preview and can override; intake and clean-path payment are never blocked by the match alone. Pinned in Tasks 4 and 8 (threshold + override flow); calibration is Phase 2.

## Execution prerequisites (verify before Task 1; do not skip)

This planning environment has **no `php` and no `composer` binary** (`php: command not found`, verified 2026-12-15) and `vendor/` contains no `jenssegers`/`intervention` — therefore no runtime test was run for this plan, and nothing may be installed as part of planning. The executing environment must first confirm, and stop if any check fails:

```bash
php -v            # expect PHP >= 8.2 (composer platform pins 8.2.0)
composer --version
php -m | grep -i gd   # GD required for the visual adapter; absence = fail-open exact-only, flag to owner
```

Tests in this repo are plain PHP scripts run from the repo root (`php tests/<name>_regression.php`, exit 0/1, `check()` helper; pure-unit tests `require_once` the lib directly, e.g. `tests/amount_normalization_regression.php:2`). DB bootstrap verification additionally needs a disposable MySQL database. Each task below ends with its test command(s); red step must fail for the stated reason before implementation.

## File map

| File | Responsibility in this plan |
|---|---|
| `lib/receipt_dedupe.php` (create) | Shared service: config, normalization, guard, fingerprint build/download/persist/lookup/flag, lock helpers, paid gate, override record, warning/preview, phash adapter, null OCR adapter. Standalone-includable (no load-time DB/Telegram/config side effects). |
| `function.php` (modify `:4`) | One `require_once __DIR__ . '/lib/receipt_dedupe.php';` beside `lib/amounts.php` so main/admin/cron/`api`/both vpnbots load it. |
| `db/tables/Payment_report.php`, `db/migrations/029_receipt_duplicate_detection.php` (create), `db/indexes.php` | 17 `receipt_*` columns, idempotent migration, normal indexes (no unique). |
| `composer.json` / `composer.lock` | Pin `jenssegers/imagehash` 0.11.0 exactly (pulls `intervention/image`). |
| `botapi.php`, `vpnbot/{Default,update}/botapi.php` | Expose largest-photo `file_unique_id`/`file_id`; bounded vpnbot cURL timeouts. |
| `index.php` | Card text support + guards, crypto guard reorder, capture/flag, admin notify with warning/preview. |
| `admin.php` | `Confirm_pay_` gate, `dup_override_` / `dup_override_credit_`, manual-credit gate + defense, `override_deposit_` exclusion, pending/`showinfopay_` markers. |
| `function.php` (`credit_topup:2608`, `DirectPayment:3182`) | `$allowDuplicateOverride` / `$duplicateOverrideAuthorized` pass-through + defense. |
| `cronbot/croncard.php` | Gate before auto-pay; never auto-pay flagged/matching rows. |
| `vpnbot/{Default,update}/index.php`, `admin.php`, `text.json` | Owner/bottype/status-guarded intake with `Unpaid→waiting` claim, escaped previews; confirm gate + override in each admin copy (region 73–190 only). |
| `api/payment.php` | `pay_payment` explicit safe-column projection. |
| `lang/{fa,en,ru,zh}.php` | `askReceiptImage` photo-or-text copy; duplicate warning/override keys. |
| `tests/receipt_duplicate_schema_regression.php`, `tests/receipt_dedupe_regression.php` (create); `tests/{admin_deposit_settings,vpnbot_payment_confirm,payment_ops,admin_permission_refund,deposit_core}_regression.php` (extend) | Static source-shape + pure-unit guards in repo style. |

## Frozen interfaces (Tasks 2–4 define; later tasks consume exactly these)

```php
// lib/receipt_dedupe.php — all functions never throw to callers unless noted.
receipt_dedupe_config(): array
  // ['phash_max_distance'=>int(8),'match_statuses'=>['paid','waiting'],'phash_algo'=>'dhash64',
  //  'phash_version'=>'1','preview_len'=>500,'download_timeout'=>5,'ocr_enabled'=>false]
  // env overrides: RECEIPT_PHASH_MAX_DISTANCE, RECEIPT_PREVIEW_LEN, RECEIPT_DOWNLOAD_TIMEOUT.
receipt_normalize_text(?string $text): ?string
  // null for null/empty/invalid-UTF-8; else CRLF/CR→LF, Persian digits via
  // convertPersianNumbersToEnglish() when loaded (internal map fallback), Arabic-Indic
  // U+0660..U+0669→ASCII, mb_strtolower UTF-8, collapse Unicode whitespace runs to one space, trim.
receipt_text_fingerprint(string $rawText): array{normalized:?string,text_hash:?string,text_preview:?string}
  // text_hash = hash('sha256', normalized) or null; text_preview = mb_substr(normalized,0,preview_len).
receipt_normalize_label(string $label): string   // receipt_normalize_text() ?? ''
receipt_text_guard_accepts(string $rawText, array $ignoredLabels, bool $isPlainText = true): bool
receipt_main_ignored_labels(): array             // raw keys + resolved $replacements values + backbtn, from globals when set
receipt_vpnbot_ignored_labels(string $vpnbotDir): array  // text.json btn_keyboard values + hardcoded back label
receipt_phash_is_valid(string $hash): bool       // /^[0-9a-f]{16}$/
receipt_phash_hamming(string $a, string $b): ?int // null unless both valid
final class ReceiptPhashAdapter { public function hashBytes(string $bytes): ?string; } // catch→log→null; lowercase output
receipt_visual_hash_adapter(): ReceiptPhashAdapter
interface ReceiptOcrAdapter { public function isEnabled(): bool; public function hashBytes(string $bytes): ?string; }
final class NullReceiptOcrAdapter implements ReceiptOcrAdapter // isEnabled=false, hashBytes=null (Phase 1 always)
receipt_ocr_adapter(): ReceiptOcrAdapter        // always NullReceiptOcrAdapter in Phase 1
receipt_download_photo_bytes(string $fileId, string $botToken, int $timeoutSeconds = 5): ?string
  // bounded getFile → file_path → https://api.telegram.org/file/bot<token>/<path>; null on any failure.
receipt_build_fingerprint(array $input): array
  // $input keys (optional): type('photo'|'text'), file_id, file_unique_id, photo_bytes, raw_text, bot_token
  // returns receipt_* column map incl. receipt_ocr_hash=null and receipt_fp_status ok|partial|failed.
receipt_persist_fingerprint(string $orderId, array $fingerprint): bool
receipt_find_duplicate(array $fingerprint, string $excludeOrderId, string $ownerBottype = ''): ?array
  // match: ['order_id','id_user','status','receipt_type','match_type','distance','file_id','text_preview','detected_at']
  // priority: file_unique_id > sha256 > text_sha256 > file_id(owner-bot) > phash(distance<=config)
receipt_flag_duplicate(string $orderId, array $match): bool
receipt_capture_and_flag(string $orderId, array $input, string $ownerBottype = ''): array{fingerprint:array,match:?array,flagged:bool}
receipt_lock_acquire(string $name = 'mirza_receipt_gate', int $timeoutSeconds = 5): bool   // SELECT GET_LOCK(?,?)
receipt_lock_release(string $name = 'mirza_receipt_gate'): void                            // SELECT RELEASE_LOCK(?), catch+log
receipt_paid_gate(string $orderId, bool $overrideAuthorized = false, string $ownerBottype = ''): array
  // ['allowed'=>bool,'code'=>'ok'|'duplicate'|'no_receipt'|'error','match'=>?array,'flagged'=bool]
  // NO lock acquire/release here. Persisted flag + no override → allowed=false,code=duplicate.
  // Detection exception after the flag check → allowed=true,code=error (fail-open).
  // WRITE BEHAVIOR (explicit): on a fresh (not yet persisted) match the gate itself calls
  // receipt_flag_duplicate() — one UPDATE, no transaction/lock management of its own.
  // If the caller already opened a transaction (admin_manual_payment_credit), that UPDATE
  // participates in it and rolls back with it; the next gate attempt re-persists the flag.
  // $ownerBottype is a deliberate third parameter beyond the spec §5.6 sketch (default ''
  // = derive scope from the row's normalized bottype); every plan call site passes 3 args.
receipt_record_override(string $orderId, string $actorId, string $ownerBottype = ''): bool
  // conditional UPDATE ... WHERE flagged AND non-terminal AND refunded empty [AND bottype scope]; rowCount===1
receipt_row_has_fingerprint(array $row): bool
receipt_row_is_flagged(array $row): bool        // receipt_duplicate_of_order_id non-empty
receipt_render_duplicate_warning(array $match, ?string $template = null): string
  // escaped HTML; placeholders in order: prior order, prior user, prior status, match type, distance, detected_at
receipt_send_prior_preview(string $chatId, array $priorRow, string $currentBotToken, string $currentBottypeScope = ''): bool
  // sendphoto with prior receipt_file_id ONLY when normalized prior bottype === scope; catch→false
receipt_normalize_bottype_scope(?string $bottype): string  // trim; null→'' (main-bot scope)
```

---

### Task 1: Schema — `Payment_report` columns, migration 029, indexes

**Files:**
- Modify: `db/tables/Payment_report.php:20-30` (`columns` array only — not the `create` body, matching `discount_code` precedent; `Schema.php:66-72` adds them on fresh and existing installs)
- Create: `db/migrations/029_receipt_duplicate_detection.php`
- Modify: `db/indexes.php` (after `:14`)
- Test: `tests/receipt_duplicate_schema_regression.php` (create)

**Interfaces:**
- Consumes: nothing.
- Produces: columns `receipt_type VARCHAR(10)`, `receipt_fp_status VARCHAR(16)`, `receipt_file_unique_id VARCHAR(191)`, `receipt_file_id VARCHAR(512)`, `receipt_sha256 CHAR(64)`, `receipt_phash CHAR(16)`, `receipt_phash_algo VARCHAR(32)`, `receipt_phash_version VARCHAR(16)`, `receipt_text_hash CHAR(64)`, `receipt_text_preview VARCHAR(512)`, `receipt_duplicate_of_order_id VARCHAR(80)`, `receipt_duplicate_match_type VARCHAR(20)`, `receipt_duplicate_distance INT`, `receipt_duplicate_detected_at VARCHAR(200)`, `receipt_duplicate_override_by VARCHAR(64)`, `receipt_duplicate_override_at VARCHAR(200)`, `receipt_ocr_hash CHAR(64)` (all NULL); indexes `idx_payreport_receipt_file_unique`, `idx_payreport_receipt_file_id` on `` `receipt_file_id`(100) ``, `idx_payreport_receipt_sha256`, `idx_payreport_receipt_text_hash`, `idx_payreport_receipt_phash`, `idx_payreport_receipt_phash_algover` on `` `receipt_phash_algo`, `receipt_phash_version` ``. No unique index on any receipt column.

- [ ] **Step 1: Write the failing test**

Create `tests/receipt_duplicate_schema_regression.php` in repo `check()` style asserting: every column name+type above appears in `db/tables/Payment_report.php`; migration file exists, returns `static function (PDO $pdo, Schema $schema)`, contains `SHOW COLUMNS` guard and per-column `ALTER TABLE ... ADD` (028 scope-logging style), and contains **no** `UNIQUE` on any `receipt_` column; `db/indexes.php` contains the six index entries verbatim (incl. `` `receipt_file_id`(100) ``) and no `true` (unique) flag on a receipt index; `dec_not_confirmed` unchanged in the table definition.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/receipt_duplicate_schema_regression.php`
Expected: FAIL — column/migration/index checks fail (files/entries absent).

- [ ] **Step 3: Implement**

1. Append the 17 `['name', null, 'TYPE NULL']` entries to `columns` in `Payment_report.php`.
2. Create migration 029: closure looping a `column => type` map, `SHOW COLUMNS FROM Payment_report LIKE ?` per column, `ALTER TABLE Payment_report ADD \`col\` TYPE` only when absent, each statement wrapped with a scoped `error_log('[db:migration:receipt_duplicate_detection:<scope>] ...')` like `028_widget_oauth_state.php:25-31`. Columns only — indexes are applied by `applyIndexes` after migrations (`db/bootstrap.php:17`). No backfill (impossible: historical rows have no fingerprints).
3. Append the six index rows to `db/indexes.php` after `idx_payreport_status`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/receipt_duplicate_schema_regression.php && php -l db/tables/Payment_report.php && php -l db/migrations/029_receipt_duplicate_detection.php && php -l db/indexes.php`
Expected: PASS / exit 0; no syntax errors. If a disposable MySQL is available, also run bootstrap twice (`php -r 'require "table.php";'` equivalent used by `table.php:10`) and confirm second run is a no-op — otherwise note as pending-env in the task report, do not block the commit on the static test.

- [ ] **Step 5: Commit**

```bash
git add db/tables/Payment_report.php db/migrations/029_receipt_duplicate_detection.php db/indexes.php tests/receipt_duplicate_schema_regression.php
git commit -m "feat(db): add receipt duplicate-detection columns, migration 029, indexes"
```

### Task 2: Dependency pin + shared lib core (config, normalization, guard, phash adapter, OCR null)

**Files:**
- Modify: `composer.json:7-11`, `composer.lock` (via Composer only)
- Create: `lib/receipt_dedupe.php`
- Modify: `function.php:4` (add require after `lib/amounts.php`)
- Test: `tests/receipt_dedupe_regression.php` (create; this task creates it, later tasks extend it)

**Interfaces:**
- Consumes: Task 1 columns (names only; no DB use here).
- Produces: `receipt_dedupe_config()`, `receipt_normalize_text()`, `receipt_text_fingerprint()`, `receipt_normalize_label()`, `receipt_text_guard_accepts()`, `receipt_main_ignored_labels()`, `receipt_vpnbot_ignored_labels()`, `receipt_phash_is_valid()`, `receipt_phash_hamming()`, `ReceiptPhashAdapter`/`receipt_visual_hash_adapter()`, `ReceiptOcrAdapter`/`NullReceiptOcrAdapter`/`receipt_ocr_adapter()`, `receipt_row_has_fingerprint()`, `receipt_row_is_flagged()` — exact signatures in the Frozen interfaces block.

- [ ] **Step 1: Write the failing test**

`tests/receipt_dedupe_regression.php` requires only `lib/receipt_dedupe.php` (proves standalone-includable; lib must not require config/DB/botapi at load — Persian-digit helper is resolved at call time with an internal map fallback, because `function.php` loads before `botapi.php` in vpnbot/api contexts). Assertions:

```php
check('persian+arabic digits', receipt_normalize_text('مبلغ ۱۲٣') === 'مبلغ 123');
check('case+whitespace', receipt_normalize_text("  AB\tCD\r\nEF  ") === 'ab cd ef');
check('invalid utf8 null', receipt_normalize_text("\xFF\xFE") === null);
check('text hash stable', receipt_text_fingerprint('کد ۱۲۳')['text_hash'] === hash('sha256', 'کد 123'));
check('preview capped 500', mb_strlen(receipt_text_fingerprint(str_repeat('x9 ', 400))['text_preview']) === 500);
// guard (RF1):
check('slash rejected', receipt_text_guard_accepts('/start 123', []) === false);
check('no digit rejected', receipt_text_guard_accepts('hello world', []) === false);
check('raw key label rejected', receipt_text_guard_accepts('text_sell', ['text_sell']) === false);
check('resolved label rejected', receipt_text_guard_accepts('خرید', ['خرید ']) === false);
check('valid receipt accepted', receipt_text_guard_accepts('TX 99213 ref 88', ['خرید']) === true);
check('non-plain rejected', receipt_text_guard_accepts('TX 99213', [], false) === false);
check('over 4096 rejected', receipt_text_guard_accepts(str_repeat('9', 4097), []) === false);
// phash:
check('hex16 valid', receipt_phash_is_valid('0123456789abcdef') === true);
check('upper invalid', receipt_phash_is_valid('0123456789ABCDEF') === false);
check('hamming 0', receipt_phash_hamming('0000000000000000', '0000000000000000') === 0);
check('hamming 4', receipt_phash_hamming('0000000000000000', '000000000000000f') === 4);
check('hamming invalid null', receipt_phash_hamming('xyz', '0000000000000000') === null);
check('ocr null adapter', receipt_ocr_adapter()->isEnabled() === false && receipt_ocr_adapter()->hashBytes('x') === null);
check('config defaults', receipt_dedupe_config()['phash_max_distance'] === 8 && receipt_dedupe_config()['ocr_enabled'] === false);
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/receipt_dedupe_regression.php`
Expected: FAIL — `lib/receipt_dedupe.php` does not exist / functions undefined.

- [ ] **Step 3: Implement**

1. Dependency (execution environment only): edit `composer.json` to add `"jenssegers/imagehash": "0.11.0"` exactly, then `composer update jenssegers/imagehash intervention/image --with-all-dependencies`. Read the installed `vendor/jenssegers/imagehash` API (README + `src/`) and write `ReceiptPhashAdapter::hashBytes()` against the **installed** API only: decode bytes via Intervention (in-memory; temp file only if the installed API demands a path, created with `tempnam` and deleted in `finally`), call dHash, cast to string, `strtolower`, validate `^[0-9a-f]{16}$`, return null on any `Throwable` (log stage only). Contract above does not change if the vendor call shape differs.
2. `lib/receipt_dedupe.php`: config (constant/env overrides listed in Frozen interfaces), normalization (reuse `convertPersianNumbersToEnglish()` when `function_exists`, else identical internal map; add Arabic-Indic map mirroring `lib/amounts.php:26-33`; invalid UTF-8 → null via `mb_check_encoding`), label helpers, guard (digit = ASCII `0-9` present **after** normalization; label equality after `receipt_normalize_label` on both sides), `receipt_main_ignored_labels()` (globals `$setting['keyboardmain']` keys → `$replacements` values when present + raw key list from `keyboard.php:25-39` + `$textbotlang['users']['backbtn']`), `receipt_vpnbot_ignored_labels($dir)` (decode `$dir/text.json` `btn_keyboard` values + literal `🏠 بازگشت به منوی اصلی`), hamming (hex → 64-bit string, `substr_count(strxor(...))` equivalent — pick one, no GMP dependency), OCR null adapter, row helpers.
3. `function.php:4`: add `require_once __DIR__ . '/lib/receipt_dedupe.php';` after the amounts require.

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/receipt_dedupe_regression.php && php -l lib/receipt_dedupe.php && php -l function.php && composer validate --no-check-publish`
Expected: PASS / exit 0; `composer.lock` contains `jenssegers/imagehash` version `0.11.0` (`grep -A2 '"name": "jenssegers/imagehash"' composer.lock`).

- [ ] **Step 5: Commit**

```bash
git add composer.json composer.lock lib/receipt_dedupe.php function.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): pin jenssegers/imagehash 0.11.0, add receipt dedupe core lib"
```

### Task 3: Fingerprint build/download, persist, lookup, flag

**Files:**
- Modify: `lib/receipt_dedupe.php` (append Task 3 section)
- Test: `tests/receipt_dedupe_regression.php` (extend), `tests/receipt_duplicate_schema_regression.php` (extend: lib never references `dec_not_confirmed`, no `UNIQUE` introduced)

**Interfaces:**
- Consumes: Task 2 normalization/phash/config; Task 1 columns.
- Produces: `receipt_download_photo_bytes()`, `receipt_build_fingerprint()`, `receipt_persist_fingerprint()`, `receipt_find_duplicate()`, `receipt_flag_duplicate()`, `receipt_capture_and_flag()` (Frozen interfaces signatures).

- [ ] **Step 1: Write the failing test**

Extend `receipt_dedupe_regression.php` with pure `receipt_build_fingerprint()` cases (bytes passed in — no network):

```php
$fp = receipt_build_fingerprint(['type'=>'text','raw_text'=>'کد ۱۲۳ ABC']);
check('text fp', $fp['receipt_type']==='text' && $fp['receipt_text_hash']===hash('sha256','کد 123 abc') && $fp['receipt_fp_status']==='ok' && $fp['receipt_ocr_hash']===null);
$fp = receipt_build_fingerprint(['type'=>'photo','file_id'=>'F1','file_unique_id'=>'U1','photo_bytes'=>"\xFF\xD8\xFF\xE0bad"]);
check('photo partial without phash', $fp['receipt_sha256']===hash('sha256',"\xFF\xD8\xFF\xE0bad") && $fp['receipt_phash']===null && $fp['receipt_fp_status']==='partial');
$fp = receipt_build_fingerprint(['type'=>'photo','file_id'=>'F1','file_unique_id'=>'U1']);
check('photo ids-only partial', $fp['receipt_fp_status']==='partial' && $fp['receipt_sha256']===null); // no download attempted without bytes/token
$fp = receipt_build_fingerprint(['type'=>'text','raw_text'=>'   ']);
check('empty text failed', $fp['receipt_text_hash']===null && $fp['receipt_fp_status']==='failed');
```

Plus static checks: `receipt_find_duplicate` source contains status filter `paid`/`waiting`, excludes self, `file_id` branch contains a bottype owner condition, phash branch filters `receipt_phash_algo`/`receipt_phash_version` and validates hex16 before distance, candidate `SELECT` lists only narrow fingerprint columns (assert the scan string does not contain `dec_not_confirmed` or `receipt_text_preview`); download helper source contains `CURLOPT_TIMEOUT` (or stream-context `timeout`) and a `finally` with temp cleanup if a temp file is used.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/receipt_dedupe_regression.php`
Expected: FAIL — Task 3 functions undefined.

- [ ] **Step 3: Implement**

1. `receipt_download_photo_bytes($fileId,$botToken,$timeout)`: POST `getFile` to `https://api.telegram.org/bot<token>/getFile` with connect/total timeout = `$timeout` (default 5s from config), read `result.file_path`, fetch `https://api.telegram.org/file/bot<token>/<path>` with stream-context timeout; return bytes or null; catch `Throwable`, log stage+file_id-never-path-token, never throw. (Pattern: `botapi.php:354-358` + `admin.php:8547-8553`; explicit token makes it work for main `$APIKEY` and vpnbot `$ApiToken` alike.)
2. `receipt_build_fingerprint`: text → `receipt_text_fingerprint()`; photo → if `photo_bytes` absent and `file_id`+`bot_token` present, call download helper; `receipt_sha256 = hash('sha256',$bytes)` when bytes present; phash via adapter when bytes present; status: `ok` = sha256+phash (photo) or text_hash (text); `partial` = any exact key present (ids/sha256/text_hash) but not `ok`; `failed` = nothing captured. `receipt_ocr_hash` always null. Wrap whole body in `try/catch (Throwable)` returning best-effort partial.
3. `receipt_persist_fingerprint($orderId,$fp)`: single prepared `UPDATE Payment_report SET <receipt_* cols> WHERE id_order=?`, then `clearSelectCache('Payment_report')` when available; return rowCount≥0 success bool; never touch `dec_not_confirmed`.
4. `receipt_find_duplicate($fp,$excludeOrderId,$ownerBottype)`: exact phase — prepared equality queries in priority order `receipt_file_unique_id`, `receipt_sha256`, `receipt_text_hash` (global), then `receipt_file_id` with owner condition (`($bottype IS NULL OR $bottype='')` when owner `''`, else `$bottype=?`); every query: `id_order<>? AND payment_Status IN ('paid','waiting') AND <key> IS NOT NULL`, `LIMIT 1`. Visual phase (only if exact misses and `receipt_phash` valid): select narrow fingerprint columns only (`id_order,id_user,payment_Status,receipt_type,receipt_phash,receipt_phash_algo,receipt_phash_version,bottype`) filtered by status/algo/version + non-null phash — never `receipt_text_preview`/`dec_not_confirmed` during the scan — PHP-filter hex16, compute hamming, keep minimum ≤ config threshold; after choosing the winner, fetch its `receipt_file_id`/`receipt_text_preview` in one by-id query to complete the match shape (`distance=0` for exact hits). DB errors → log + return null (fail-open).
5. `receipt_flag_duplicate($orderId,$match)`: prepared UPDATE setting `receipt_duplicate_of_order_id/match_type/distance/detected_at` (`date('Y/m/d H:i:s')` — existing row-date style), `clearSelectCache`, return bool.
6. `receipt_capture_and_flag($orderId,$input,$ownerBottype)`: build → persist → find (exclude self) → flag if match; whole body `try/catch`, returns shape above with `match['detected_at']` set on flag; on exception returns partial fingerprint, `match=null`, `flagged=false`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/receipt_dedupe_regression.php && php tests/receipt_duplicate_schema_regression.php`
Expected: PASS / both exit 0.

- [ ] **Step 5: Commit**

```bash
git add lib/receipt_dedupe.php tests/receipt_dedupe_regression.php tests/receipt_duplicate_schema_regression.php
git commit -m "feat(receipts): fingerprint build/persist/lookup/flag service"
```

### Task 4: Paid-gate contract + lock helpers + warning/preview rendering

**Files:**
- Modify: `lib/receipt_dedupe.php` (append Task 4 section)
- Create: lang keys consumed here — `duplicateWarning` in `lang/{fa,en,ru,zh}.php` under `Admin.Payment` (place beside the other `Admin.Payment` keys; executors mirror fa/en phrasing into ru/zh)
- Test: `tests/receipt_dedupe_regression.php` (extend)

**Interfaces:**
- Consumes: Tasks 2–3 (`receipt_find_duplicate`, `receipt_flag_duplicate`, row helpers, custom-emoji-safe `telegram()`).
- Produces: `receipt_lock_acquire()`, `receipt_lock_release()`, `receipt_paid_gate()`, `receipt_record_override()`, `receipt_render_duplicate_warning()`, `receipt_send_prior_preview()` (Frozen interfaces). This task defines the lock contract every later paid-path task must follow verbatim.

- [ ] **Step 1: Write the failing test**

Extend the unit test with rendering/validation cases that need no DB, plus static contract checks:

```php
check('warning escapes html', strpos(receipt_render_duplicate_warning(['order_id'=>'<b>1</b>','id_user'=>'2','status'=>'paid','match_type'=>'phash','distance'=>3,'detected_at'=>'2026/01/01 00:00:00']), '<b>1</b>') === false);
check('warning shows distance for phash', strpos(receipt_render_duplicate_warning(['order_id'=>'A','id_user'=>'2','status'=>'paid','match_type'=>'phash','distance'=>3,'detected_at'=>'x']), '3') !== false);
$src = file_get_contents(__DIR__.'/../lib/receipt_dedupe.php');
check('gate never acquires lock', strpos($src, 'function receipt_paid_gate') !== false && substr_count($src, 'receipt_lock_acquire(') === 1); // definition only
check('lock release in finally pattern available', strpos($src, 'SELECT RELEASE_LOCK(?)') !== false);
check('preview scope guard', strpos($src, 'receipt_send_prior_preview') !== false && strpos($src, 'currentBottypeScope') !== false);
check('override conditional on flagged+nonterminal', strpos($src, 'receipt_duplicate_of_order_id IS NOT NULL') !== false);
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/receipt_dedupe_regression.php`
Expected: FAIL — Task 4 functions undefined.

- [ ] **Step 3: Implement**

1. `receipt_lock_acquire($name,$timeout)`: `SELECT GET_LOCK(?,?)`, return `(int)fetchColumn()===1`; catch→log→`false` (caller still proceeds fail-open, RF3). `receipt_lock_release($name)`: `SELECT RELEASE_LOCK(?)` in try/catch+log (pattern `cronbot/agent_payg.php:325-341`). ~5s default timeouts.
2. `receipt_paid_gate($orderId,$overrideAuthorized,$ownerBottype)` — order is normative:
   1. Fresh load narrow+needed columns `cache=>false` (use `select(...,['cache'=>false])` when available, else prepared SELECT); row missing → `allowed=true,code=error` logged (fail-open, existing claim predicates still guard).
   2. `!receipt_row_has_fingerprint($row)` → `allowed=true,code=no_receipt` (gateway/manual-balance pass-through).
   3. `receipt_row_is_flagged($row)`: `overrideAuthorized` → `allowed=true,code=ok` with stored-flag match shape (incl. `detected_at` from row); else persist nothing, `allowed=false,code=duplicate,flagged=true`.
   4. Else fresh `receipt_find_duplicate(rowFingerprint, self, normalized row bottype)` inside try: match → `receipt_flag_duplicate()` (the gate's only write; participates in any caller-open transaction per Frozen interfaces) then `allowed=false,code=duplicate`; no match → `allowed=true,code=ok`; exception → log, `allowed=true,code=error`. This persist-on-fresh-match is spec §5.6 step 4 verbatim.
   Owner scope: `''` passed by a caller means "derive scope from the row's normalized `bottype`" — main rows stay `''`, vpnbot rows resolve to their token; vpnbot callers may still pass `$ApiToken` explicitly (same value). Define `receipt_normalize_bottype_scope(?string)` in this task and use it in Tasks 3/8/11 call sites too.
3. `receipt_record_override($orderId,$actorId,$ownerBottype)`: prepared UPDATE `receipt_duplicate_override_by=?, receipt_duplicate_override_at=?` WHERE `id_order=? AND receipt_duplicate_of_order_id IS NOT NULL AND payment_Status NOT IN ('paid','reject','rejected','expire') AND (refunded_at IS NULL OR refunded_at='')` (+ bottype scope when non-empty argument after normalization differs—specify: empty scope = main-bot condition `(bottype IS NULL OR bottype='')`, non-empty = `bottype=?`); return `rowCount()===1`; `clearSelectCache`.
4. `receipt_render_duplicate_warning($match,$template=null)`: template = `$template ?? $textbotlang['Admin']['Payment']['duplicateWarning'] ?? <built-in English fallback with %s placeholders>`; every interpolated value escaped `htmlspecialchars(...,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')`; distance rendered `-` for non-phash.
5. `receipt_send_prior_preview($chatId,$priorRow,$currentBotToken,$currentBottypeScope='')`: return false unless prior `receipt_file_id` non-empty and normalized prior bottype === scope; `telegram('sendphoto',[...photo=>file_id...], $currentBotToken)` (3rd-arg token exists in both `botapi.php:157` and vpnbot `botapi.php:17`); note vpnbot `telegram()` assigns the passed token to global `$ApiToken` — callers pass the *current* token, so this is a no-op assignment; catch→false.
6. Lang: add `duplicateWarning` (one `%s`-ordered string: prior order, prior user, prior status, match type, distance, detected time) to all four lang files.

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/receipt_dedupe_regression.php && php -l lib/receipt_dedupe.php`
Expected: PASS / exit 0.

- [ ] **Step 5: Commit**

```bash
git add lib/receipt_dedupe.php lang/fa.php lang/en.php lang/ru.php lang/zh.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): paid-gate + lock contract, override record, warning/preview helpers"
```

### Task 5: Photo metadata parsing (main + both vpnbot botapi) and vpnbot bounded timeouts

**Files:**
- Modify: `botapi.php:532-535`
- Modify: `vpnbot/Default/botapi.php:17-43` (timeouts), `:144-147` (parse); `vpnbot/update/botapi.php` (identical file — same two edits)
- Test: extend `tests/receipt_dedupe_regression.php` with static checks over all three botapi files

**Interfaces:**
- Consumes: nothing.
- Produces: globals available to every handler: `$photo` (unchanged), `$photoid` (unchanged, largest entry `file_id`), **`$photoFileUniqueId`** (largest entry `file_unique_id` or `''`), `$photoWidth`/`$photoHeight` (largest entry dims or 0). vpnbot `telegram()` gains `CURLOPT_CONNECTTIMEOUT=5`, `CURLOPT_TIMEOUT=10` (mirroring main `botapi.php:200-201`).

- [ ] **Step 1: Write the failing test**

Static checks: each of the three botapi files contains `$photoFileUniqueId` derived from the **last** photo entry (assert needle `end($photo)` reuse or `[count($photo) - 1]`), and both vpnbot files contain `CURLOPT_CONNECTTIMEOUT` and `CURLOPT_TIMEOUT` inside `telegram()`; main `botapi.php` untouched timeout values remain 10/5.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/receipt_dedupe_regression.php`
Expected: FAIL — `$photoFileUniqueId`/vpnbot timeouts absent.

- [ ] **Step 3: Implement**

In each parser, after the existing `$photoid = $photo ? end($photo)["file_id"] : '';` line, add (using a `$largestPhoto = $photo ? $photo[count($photo)-1] : []` snapshot taken **before** any `end()` pointer use to avoid order bugs):

```php
$photoFileUniqueId = $largestPhoto['file_unique_id'] ?? '';
$photoWidth  = (int) ($largestPhoto['width'] ?? 0);
$photoHeight = (int) ($largestPhoto['height'] ?? 0);
```

In both vpnbot `telegram()` bodies add the two `curl_setopt` timeouts next to `CURLOPT_RETURNTRANSFER`. Before editing, `diff -q vpnbot/Default/botapi.php vpnbot/update/botapi.php` must be empty; if it is not, stop and patch each diverged region separately (report divergence in the task report).

- [ ] **Step 4: Run test to verify it passes**

Run: `php tests/receipt_dedupe_regression.php && php -l botapi.php && php -l vpnbot/Default/botapi.php && php -l vpnbot/update/botapi.php && diff -q vpnbot/Default/botapi.php vpnbot/update/botapi.php`
Expected: PASS; diff empty (both copies patched identically).

- [ ] **Step 5: Commit**

```bash
git add botapi.php vpnbot/Default/botapi.php vpnbot/update/botapi.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): expose photo file_unique_id, bound vpnbot telegram timeouts"
```

### Task 6: Main intake — card text support + guards, crypto guard reorder, capture/flag/notify

**Files:**
- Modify: `index.php` crypto branch `:6301-6425`, card branch `:6426-6545`
- Modify: `lang/{fa,en,ru,zh}.php` `askReceiptImage` (photo **or** text wording; key name unchanged)
- Test: `tests/payment_ops_regression.php` (extend receipt section `:470-509`), `tests/receipt_dedupe_regression.php` (static handler checks)

**Interfaces:**
- Consumes: Tasks 2–5 (`receipt_text_guard_accepts`, `receipt_main_ignored_labels`, `receipt_capture_and_flag`, `receipt_render_duplicate_warning`, `receipt_send_prior_preview`, `$photoFileUniqueId`, `$backuser`).
- Produces: both main handlers persist fingerprint + flag before admin notification; notifications include escaped warning + prior preview when flagged and the current text excerpt for text receipts.

- [ ] **Step 1: Write the failing tests**

In `tests/payment_ops_regression.php` receipt section, replace the two needles that this task intentionally supersedes — `$hasReceipt = !empty($photo) || trim((string) $text) !== '';` (`:470`) and `if (!$photo or isset($update['message']['media_group_id']))` (`:508`) — with new checks (keep claim-before-notify and lost-claim checks `:480-505` verbatim):

- crypto branch: `receipt_text_guard_accepts(` position < `step('home'` position < claim UPDATE position < `dec_not_confirmed` update position; guard call passes `receipt_main_ignored_labels()`.
- card branch: contains `receipt_text_guard_accepts(`; invalid-media branch sends `onlyOneImage` **with `$backuser`** (assert needle `$textbotlang['users']['Balance']['onlyOneImage'], $backuser`); invalid-text branch sends `askReceiptImage` with `$backuser`; no `step('home'` before the guard in either branch.
- both branches: `receipt_capture_and_flag(` position is after claim `rowCount() !== 1` block and before the `foreach ($admin_ids as $notifyAdmin)` loop; branch contains `receipt_render_duplicate_warning(` and `receipt_send_prior_preview(`; card branch no longer sends photo unconditionally (assert `if ($photo)` guard around its `sendphoto`).

In `receipt_dedupe_regression.php` add: all four lang files' `askReceiptImage` differs from the old photo-only string (assert non-empty and, for fa/en, contains the text-receipt wording token the executor chose — pin the exact en substring `or text`).

- [ ] **Step 2: Run tests to verify they fail**

Run: `php tests/payment_ops_regression.php; php tests/receipt_dedupe_regression.php`
Expected: FAIL on the new checks only (old needles still present at this point).

- [ ] **Step 3: Implement**

Common per-handler sequence (spec §5.2 order), applied in both branches:

1. **Validate first, before any state change.** Photo path: single photo = `$photo` truthy AND no `media_group_id` in `$update['message']` AND no document/video/contact present (`$document/$video/$contact_id` empty — globals from Task 5). Invalid media → `sendmessage(..., onlyOneImage, $backuser,'HTML'); return;` (step stays armed; note main card currently passes `null` keyboard at `:6429` — this replaces it). Text path (plain text only: no photo/document/video/sticker/contact): `receipt_text_guard_accepts((string)$text, receipt_main_ignored_labels(), true)`; invalid → `sendmessage(..., askReceiptImage, $backuser,'HTML'); return;`.
2. Existing row fetch + atomic `waiting` claim unchanged (`:6317-6318` crypto, `:6441-6442` card, incl. `clearSelectCache` + lost-claim messages).
3. Immediately after successful claim: build capture input and call capture/flag once:

```php
// photo: ['type'=>'photo','file_id'=>$photoid,'file_unique_id'=>$photoFileUniqueId,'bot_token'=>$APIKEY]
// text:  ['type'=>'text','raw_text'=>$text]
// main bot owner scope is '' (blank bottype)
$capture = receipt_capture_and_flag($PaymentReport['id_order'], $captureInput, '');
$duplicateWarning = $capture['flagged'] ? receipt_render_duplicate_warning($capture['match']) : '';
$priorRow = $capture['flagged'] ? select("Payment_report", "id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview,bottype", "id_order", $capture['match']['order_id'], "select", ['cache'=>false]) : null;
```

4. Notification loops: keep existing recipients/keyboards/texts; append `$duplicateWarning` (with preceding newline) to `$textsendrasid` when flagged; for text receipts the excerpt is already in `$textsendrasid` via `$text` sprintf args (crypto) — for card text receipts append escaped excerpt `htmlspecialchars(mb_substr((string)$text,0,500),...)` when flagged or not (admin comparison); in card loop, branch `if ($photo) { existing sendphoto }` and, when flagged, call `receipt_send_prior_preview($notifyAdmin, $priorRow, $APIKEY, '')` before the text message (failure silently falls back to warning text — RF4). Crypto loop already branches on `$photo` (`:6410`); add the same flagged preview call there.
5. Crypto only: keep the final `update("Payment_report","dec_not_confirmed","$text $caption",...)` (`:6425`) exactly as-is, after notifications; card branch still writes nothing to `dec_not_confirmed`. Caption is display-only, never mixed into the text hash (input `raw_text` is `$text` only).
6. Update `askReceiptImage` in the 4 lang files to photo-or-text wording (en must contain `or text`).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/payment_ops_regression.php && php tests/receipt_dedupe_regression.php && php -l index.php`
Expected: PASS / exit 0. Also run `php tests/deposit_index_regression.php` (receipt reopening guards) — must still pass unchanged.

- [ ] **Step 5: Commit**

```bash
git add index.php lang/fa.php lang/en.php lang/ru.php lang/zh.php tests/payment_ops_regression.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): main card text receipts, intake guards, capture+flag, warning notify"
```

### Task 7: vpnbot intake (both copies) — owner/bottype/status guard, `Unpaid→waiting` claim, escaped previews

**Files:**
- Modify: `vpnbot/Default/index.php:1323-1358` and `vpnbot/update/index.php:1323-1358` (identical today — patch both, verify `diff -q` empty after)
- Modify: `vpnbot/Default/admin.php:190-204` reject text and `vpnbot/update/admin.php:190-204` reject text (escape `$text` interpolations)
- Modify: `vpnbot/Default/text.json` + `vpnbot/update/text.json` (add `receipt_prompt` and `only_one_image` strings under a new `receipt` object)
- Test: extend `tests/receipt_dedupe_regression.php` (both-copies checks, like `vpnbot_payment_confirm_regression.php` loops)

**Interfaces:**
- Consumes: Tasks 2–5 (`receipt_vpnbot_ignored_labels(__DIR__)`, capture/flag with owner scope `bottype=$ApiToken`, token `$ApiToken`).
- Produces: vpnbot receipts join the `paid+waiting` match scope via an atomic claim; notifications escaped and flagged-aware. **Expiry note (required comment in code at the claim):** `Unpaid→waiting` stops `cronbot/payment_expire.php:18,21` from auto-expiring unreviewed vpnbot receipts older than 24h — accepted, same as main waiting rows (spec §9 default 4).

- [ ] **Step 1: Write the failing test**

For each of `vpnbot/Default/index.php`, `vpnbot/update/index.php`, slice the `getresidcart` branch (`$user['step'] == "getresidcart"` → next `} elseif`) and assert: contains `receipt_text_guard_accepts(` with `receipt_vpnbot_ignored_labels(`; contains owner+bottype scoped fetch (`id_user = ?` and `bottype = ?` in the branch, or `bottype` predicate on the claim UPDATE); contains single-photo/media-group guard (`media_group_id`); contains atomic claim `payment_Status='waiting'` with `payment_Status = 'Unpaid'` predicate and `rowCount() !== 1`; guard position < claim position < `receipt_capture_and_flag(` position < `foreach ($admin_ids`; branch does **not** contain raw `$caption $text` interpolation (assert needle `توضیحات: $caption $text` absent) and contains `htmlspecialchars(`. For each vpnbot admin copy assert reject branch contains `htmlspecialchars(` on `$text` and not raw `✍️ $text`.
Run: `php tests/receipt_dedupe_regression.php` Expected: FAIL (current handler has none of these).

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/receipt_dedupe_regression.php`
Expected: FAIL on the vpnbot intake checks.

- [ ] **Step 3: Implement** (identical edit in both index copies)

Replace the `getresidcart` branch body with, in order:

1. Decode `Processing_value` → `id_order` (existing `:1324`); fetch row by prepared `SELECT ... WHERE id_order=? AND id_user=? AND bottype=?` (`$from_id`, `$ApiToken`); missing → prompt with `receipt_prompt` text.json string + `$backuser`, `return` (step stays armed; current code crashes on missing row — this replaces that).
2. Non-terminal check: status in `paid/reject/rejected/expire` → same prompt+return.
3. Validate receipt: photo = `$photo` && no `media_group_id` in `$update['message']` && empty `$document/$video/$contact_id`; text = plain && `receipt_text_guard_accepts($text, receipt_vpnbot_ignored_labels(__DIR__), true)`; neither → `only_one_image` prompt (media) or `receipt_prompt` (text) with `$backuser`, return. Guard runs before any claim/notify.
4. Atomic claim: `UPDATE Payment_report SET payment_Status='waiting', at_updated=? WHERE id_order=? AND id_user=? AND bottype=? AND payment_Status='Unpaid'`; `clearSelectCache('Payment_report')`; `rowCount() !== 1` → prompt+return (with the expiry comment from Interfaces above placed at this statement).
5. Capture/flag: `receipt_capture_and_flag($id_order, <photo|text input with bot_token=$ApiToken>, $ApiToken)`; build warning via `receipt_render_duplicate_warning($match, <Persian template literal>)` when flagged (vpnbot has no lang key for this — literal template with same `%s` order, matching file style).
6. Notification: escaped text — build `$textsendrasid` with `htmlspecialchars` on `$caption`, `$text`, `$username`; text-receipt excerpt included; per admin: photo branch sends current photo (existing), flagged → `receipt_send_prior_preview($id_admin,$priorRow,$ApiToken,$ApiToken)`; append warning. Keep `Confirm_pay_`/`reject_pay_` keyboard and user confirmation message.
7. Reject escaping in both admin copies: `htmlspecialchars((string)$text, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')` at the two `$text` interpolations (`:191`, `:203` region); `dec_not_confirmed` write itself unchanged.
8. `text.json` (both copies): add `"receipt": {"prompt": ..., "only_one_image": ...}` Persian strings (photo-or-text prompt; single-image refusal).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/receipt_dedupe_regression.php && php -l vpnbot/Default/index.php && php -l vpnbot/update/index.php && php -l vpnbot/Default/admin.php && php -l vpnbot/update/admin.php && diff -q vpnbot/Default/index.php vpnbot/update/index.php && diff -q vpnbot/Default/text.json vpnbot/update/text.json`
Expected: PASS; both diffs empty.

- [ ] **Step 5: Commit**

```bash
git add vpnbot/Default/index.php vpnbot/update/index.php vpnbot/Default/admin.php vpnbot/update/admin.php vpnbot/Default/text.json vpnbot/update/text.json tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): vpnbot guarded intake, Unpaid->waiting claim, escaped previews"
```

### Task 8: Main `Confirm_pay_` gate + `dup_override_` (confirm) — lock-held, test window widened

**Files:**
- Modify: `admin.php:512-520` (allowlist), `:2178-2306` (Confirm branch), insert `dup_override_` branch immediately **before** `:2178`
- Modify: `function.php:2608,3182,3905` — signatures/pass-through only (Step 3.0); defense bodies land in Task 9
- Modify: `lang/{fa,en,ru,zh}.php` `Admin.Payment` keys: `duplicateOverrideBtn`, `duplicateOverrideAlert`
- Test: `tests/admin_deposit_settings_regression.php` (replace `:176` fixed 7000 window with Confirm→`reject_pay_` segment extraction; add gate checks), `tests/receipt_dedupe_regression.php` (branch-order checks)

**Interfaces:**
- Consumes: Task 4 gate/lock/record/render/preview; Task 9's `DirectPayment(..., $duplicateOverrideAuthorized)` pass-through and `credit_topup(..., $allowDuplicateOverride)` (this task calls them; Task 9 implements the signatures — **execute Task 9's `function.php` signature edits before this task's final green run if sequencing requires; the commit order is 8 then 9, so implement the two signature lines in Task 8 Step 3.0 below if Task 9 has not landed**).
- Produces: `Confirm_pay_` blocked path (no claim; alert + warning + prior preview + `dup_override_<order>`/`reject_pay_<order>` buttons); `dup_override_<order>` handler (administrator or Seller) executing claim → record override → `DirectPayment($order_id, 'images.jpg', true)` → approved report.

- [ ] **Step 1: Write the failing tests**

In `admin_deposit_settings_regression.php`: replace the fixed-window call at `:176` (`branch_segment($admin, '} elseif (preg_match(\'/Confirm_pay_(\w+)/\'', 7000)`) with segment extraction between that Confirm needle and the following `preg_match('/reject_pay_(\w+)/'` needle (inline `strpos` pair, mirroring `segment()` at `tests/vpnbot_payment_confirm_regression.php:98-107`) — no arbitrary char bump; every existing assertion then runs on the extracted segment unchanged (they are presence + relative-order checks, so the inserted outer `try/finally` and gate lines cannot break them by offset shift; the outer `try {` coexists with the existing inner `try { $directPaymentResult = DirectPayment($order_id); } catch` — assert the **catch** needle, not bare `try {` count). Add checks: segment contains `receipt_paid_gate(` **before** `claimPaymentPaid($order_id)`, `receipt_lock_acquire(` before the gate, `receipt_lock_release(` inside a `finally`, all before `DirectPayment($order_id)`; segment contains `dup_override_` button construction; source contains an anchored `dup_override_credit_` branch positioned **before** the generic `dup_override_` branch (position assert in `receipt_dedupe_regression.php`); `$limitedRoleCallbackPrefixes` segment contains `"dup_override_"`; dup-override (confirm) branch contains `receipt_record_override(` before `DirectPayment(` and passes `true` as third `DirectPayment` arg; existing needles (`catch (Throwable $directPaymentError)`, `paymentApproved` after `if (!$deliveredOk)`, refunded/status predicate) still pass.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php tests/admin_deposit_settings_regression.php; php tests/receipt_dedupe_regression.php`
Expected: FAIL on new gate checks (existing checks still pass on the extracted segment).

- [ ] **Step 3: Implement**

0. If Task 9 has not landed yet, land only the two signature/default changes now (`credit_topup(..., bool $allowDuplicateOverride = false)`, `DirectPayment(..., bool $duplicateOverrideAuthorized = false)` with topup branch forwarding) so this task compiles; Task 9 adds the defense bodies.
1. Allowlist: add `"dup_override_"` to `$limitedRoleCallbackPrefixes` (`:512-520`). This admits Seller clicks at the gate (`:528-531`); branch-level checks below still enforce roles (credit stays administrator-only — Task 9).
2. Confirm branch restructure: keep everything through the terminal/refund/status check (`:2220-2231`) byte-identical. After it, wrap the remainder (gate → claim → `DirectPayment` try/catch → deliveredOk determination) in:

```php
$receiptGateLockHeld = receipt_lock_acquire('mirza_receipt_gate', 5);
try {
    $receiptGate = receipt_paid_gate($order_id, false, '');
    if (!($receiptGate['allowed'] ?? false)) {
        // answerCallbackQuery alert duplicateOverrideAlert (show_alert)
        // sendmessage: receipt_render_duplicate_warning($receiptGate['match'])
        //   + receipt_send_prior_preview($from_id, <prior row fetch>, $APIKEY, '')
        // keyboard: dup_override_<order> (duplicateOverrideBtn) + reject_pay_<order>
        return;
    }
    if (!claimPaymentPaid($order_id)) { ...existing 2233-2241 body... return; }
    try { $directPaymentResult = DirectPayment($order_id); } catch (...) { ...existing... return; }
} finally {
    if ($receiptGateLockHeld) { receipt_lock_release('mirza_receipt_gate'); }
}
```

Then the existing deliveredOk/cashback/report tail (`:2259-2306`) runs unchanged after the `finally` (returns inside `try` still release the lock — PHP semantics). Normal path keeps the literal `DirectPayment($order_id)` needle and single-arg call (override flag defaults false; `credit_topup` defense passes because gate already cleared the row under the same lock).
3. New branch immediately before Confirm (must not contain the literal Confirm needle string): `preg_match('/^dup_override_(\w+)$/', $datain, $dataget) && (administrator || Seller)`. Body: fetch row (missing → transactionDeleted alert, existing pattern); `!admin_payment_is_main_bot` → reviewedPayment alert; terminal/refund check (mirror `:2220-2221`) → reviewedPayment alert; acquire lock; `receipt_paid_gate($order_id, true, '')` — still block if code is `duplicate` for a non-flag reason (should not happen with override=true; if `allowed` false → alert + return inside try); `claimPaymentPaid($order_id)` — false → existing approvedByOther edit + return; `receipt_record_override($order_id, (string)$from_id, '')` — false → alert, return (claim already made; do **not** deliver); `DirectPayment($order_id, 'images.jpg', true)` in try/catch mirroring existing failure handling (`hold_payment_for_review` on throwable/not-delivered); on success mirror the cashback + `paymentApproved` report tail minimally (`:2282-2306` minus the redundant final paid UPDATE is optional — keep behavior identical: cashback if deliveredOk, channel report). Release lock in `finally`. Deliberate small duplication of the approval tail is accepted to preserve the Confirm slice needles (spec §5.7).
4. Lang keys `duplicateOverrideBtn`, `duplicateOverrideAlert` in all four files.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/admin_deposit_settings_regression.php && php tests/receipt_dedupe_regression.php && php -l admin.php`
Expected: PASS / exit 0. Also run `php tests/admin_permission_refund_regression.php` (override/manual-credit needles) — must still pass; if its windows break, widen intentionally there too and note it.

- [ ] **Step 5: Commit**

```bash
git add admin.php function.php lang/fa.php lang/en.php lang/ru.php lang/zh.php tests/admin_deposit_settings_regression.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): gate Confirm_pay_ under lock, add dup_override_ confirm flow"
```

### Task 9: Manual credit gate + `dup_override_credit_`, `override_deposit_` exclusion, `credit_topup`/`DirectPayment` defense

**Files:**
- Modify: `admin.php:60-83` (`admin_deposit_override_recoverable`), `:259-314` (`admin_manual_payment_credit`), `:4822-4861` (`addbalamceuser_`), `:4862-4894` (amount step context), `:4895-5008` (reason step call + `duplicate` handling), `:4997` call site; insert `dup_override_credit_` branch before generic `dup_override_` (Task 8)
- Modify: `function.php:2608` (`credit_topup` signature+defense), `:3182` (`DirectPayment` signature), `:3905` (topup forwarding)
- Test: extend `tests/admin_deposit_settings_regression.php` (manual-credit + override sections), `tests/deposit_core_regression.php` (credit_topup needles — update signature needle if present), `tests/receipt_dedupe_regression.php`

**Interfaces:**
- Consumes: Tasks 4, 8 (gate/lock/record, branch placement).
- Produces: `admin_manual_payment_credit(string $paymentId, int $amount, string $reason, string $actorId, bool $allowDuplicateOverride = false): array` with `['ok'=>false,'code'=>'duplicate']` path; `credit_topup(string $paymentId, bool $allowLimitOverride = false, bool $allowDuplicateOverride = false): array`; `DirectPayment($order_id, $image = 'images.jpg', bool $duplicateOverrideAuthorized = false)` forwarding to `credit_topup($id, false, $duplicateOverrideAuthorized)` at `:3905`; `dup_override_credit_<order>` administrator-only branch continuing the manual flow with override state carried in `Processing_value_one='duplicate_credit_override'` (set by the branch, consumed+cleared into the reason-step JSON context key `manual_duplicate_override` at amount step `:4886-4891`).

- [ ] **Step 1: Write the failing tests**

- `admin_deposit_settings_regression.php`: `admin_deposit_override_recoverable` segment contains a receipt-bearing rejection (`receipt_row_has_fingerprint` needle) before its `held_limit` return; override button check (`:249`) still passes. `admin_manual_payment_credit` segment contains `$allowDuplicateOverride`, `'code' => 'duplicate'` (or `"code"=>"duplicate"`), `receipt_paid_gate(` before the claim UPDATE needle `SET payment_Status='paid', reconciled='manual'`, and `receipt_record_override(` after `rowCount() !== 1` claim check. `addbalamceuser_` segment contains `receipt_paid_gate(` before `step('addbalancemanual'`. Reason-step segment contains `manual_duplicate_override` and passes it to `admin_manual_payment_credit(`. Source order: `dup_override_credit_` branch start < generic `dup_override_` branch start < `Confirm_pay_` branch start.
- `deposit_core_regression.php`: `credit_topup` body contains `$allowDuplicateOverride`, `'duplicate'`, and a `receipt_paid_gate(` or `receipt_row_is_flagged(` check before its claim UPDATE (`reconciled='delivered'` needle); `DirectPayment` body contains `$duplicateOverrideAuthorized` forwarded at the topup call.
- Credit-admin-only: `dup_override_credit_` branch segment contains `== "administrator"` and does **not** contain `"Seller"`; generic `dup_override_` segment contains `"Seller"`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php tests/admin_deposit_settings_regression.php; php tests/deposit_core_regression.php; php tests/receipt_dedupe_regression.php`
Expected: FAIL on the new checks.

- [ ] **Step 3: Implement**

1. `admin_deposit_override_recoverable()` (`admin.php:60`): after the manual-method check, `if (receipt_row_has_fingerprint($payment)) { return false; }` (any `receipt_type`/fingerprint/duplicate metadata) — this alone un-offers the button (`:4367-4368`) and makes both `override_deposit_` checks (`:5133`, `:5192`) reject receipt rows. Existing test needles (`held_limit`, `['unpaid','waiting']`, settled list) stay.
2. `admin_manual_payment_credit(..., bool $allowDuplicateOverride = false)`: inside the existing transaction, **before** the claim UPDATE (`:268`): `$gate = receipt_paid_gate($paymentId, $allowDuplicateOverride, ''); if (!allowed) { rollback-if-own; return ['ok'=>false,'code'=>'duplicate']; }` (`receipt_paid_gate` with override=true only returns allowed for flagged rows; recording happens after claim. The gate's fresh-match flag UPDATE participates in this transaction per the Frozen-interfaces write-behavior note — a rollback discards it and the next attempt re-persists; no nested transaction is begun.) After claim `rowCount()===1` (`:276`): if `$allowDuplicateOverride` and row is flagged (re-read narrow row or track from gate `flagged`) → `receipt_record_override($paymentId,$actorId,'')`; false → rollback + return `duplicate`. Locking is the **caller's** (branch acquires `mirza_receipt_gate` around the credit call — see 4); the function itself never acquires (document in docblock). Widen the test's 4000-char helper window if needles fall out (intentional, note in commit body).
3. `credit_topup(...)`: **exact override sequence (normative, no other ordering is valid):** caller holds `mirza_receipt_gate` → `receipt_paid_gate(id,true,scope)` allowed → guarded claim succeeds (`claimPaymentPaid` in the `dup_override_` Confirm flow, Task 8) → `receipt_record_override()` succeeds → **only then** `DirectPayment($order_id,'images.jpg',true)` → `credit_topup($id,false,true)`. `credit_topup` never records override itself. Implementation: after existing closed/already/purpose/amount checks and before the claim transaction: fresh narrow read inside try — if `receipt_row_is_flagged` (or gate fresh-match via `receipt_paid_gate($paymentId,$allowDuplicateOverride,'')` not allowed): when `!$allowDuplicateOverride` return `['ok'=>false,'code'=>'duplicate',...]`; when `true`, require non-empty `receipt_duplicate_override_by` **and** `receipt_duplicate_override_at` on the fresh row (proving the sequence above already ran) else return `duplicate`. The manual-credit path never calls `credit_topup`. Never acquires lock (caller-held; docblock). Existing return shapes/messages preserved.
4. `DirectPayment(..., bool $duplicateOverrideAuthorized = false)`: topup branch `credit_topup($Payment_report['id_order'], false, $duplicateOverrideAuthorized)` (`:3905`). All other callers (gateway, cron) keep default false — gateway rows have no fingerprints so the defense passes them.
5. Manual-credit UI flow:
   - `addbalamceuser_` (`:4822`): after main-bot + status checks, before `update Processing_value/step`: acquire lock briefly? No — gate is read-only here: `$gate = receipt_paid_gate($id_order,false,''); if (!allowed) { send warning+preview (current token $APIKEY, scope '') + keyboard with `dup_override_credit_<order>` button (lang `duplicateCreditBtn`) + `reject_pay_`; return; }` (no lock needed for a read-only pre-check; authoritative check is inside the credit function under the branch lock in step 4895).
   - New `dup_override_credit_` branch (placed before generic `dup_override_`; condition `preg_match('/^dup_override_credit_(\w+)$/',...) && rule=="administrator"` only — Seller passes the allowlist gate but this branch must refuse Seller with an alert): fetch+main-bot+non-terminal checks; `update("user","Processing_value",$id_order,...)`, `update("user","Processing_value_one","duplicate_credit_override",...)`, send `addBalanceUserDesc` prompt, `step('addbalancemanual')` — i.e. continue exactly where the normal branch (`:4858-4861`) continues.
   - Amount step (`:4886-4891` context json): add `'manual_duplicate_override' => (($user['Processing_value_one'] ?? '') === 'duplicate_credit_override')`, then clear `Processing_value_one` to `'none'` via `update("user","Processing_value_one","none","id",$from_id)`.
   - Reason step payment path (`:4997`): `$allowDup = !empty($context['manual_duplicate_override']);` acquire `mirza_receipt_gate` around the `admin_manual_payment_credit(..., $allowDup)` call, release in `finally`; on `code==='duplicate'` → send warning+preview+`dup_override_credit_<id>` button message, `step('home')`, return (new branch beside existing `already`/`overflow` handling `:4998-5007`).
6. Lang key `duplicateCreditBtn` in all four files.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/admin_deposit_settings_regression.php && php tests/deposit_core_regression.php && php tests/receipt_dedupe_regression.php && php tests/admin_permission_refund_regression.php && php -l admin.php && php -l function.php`
Expected: PASS / exit 0. Existing assertion `credit_topup($id_order, true)` (`admin_deposit_settings_regression.php:220`) still passes — `override_deposit_` call site unchanged (it never passes duplicate override, and receipt rows are excluded by step 1).

- [ ] **Step 5: Commit**

```bash
git add admin.php function.php lang/fa.php lang/en.php lang/ru.php lang/zh.php tests/admin_deposit_settings_regression.php tests/deposit_core_regression.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): manual-credit duplicate gate, dup_override_credit_, credit_topup defense"
```

### Task 10: Cron auto-confirm — never auto-pay flagged rows

**Files:**
- Modify: `cronbot/croncard.php:84-94` (claim UPDATE + `DirectPayment` block)
- Test: `tests/payment_ops_regression.php` (cron section), `tests/receipt_dedupe_regression.php` (static order check)

**Interfaces:**
- Consumes: Task 4 gate/lock.
- Produces: per-row flow — acquire lock → `receipt_paid_gate(id,false,'')` → blocked: log (`mirzaReportCriticalError('croncard', 'order=... duplicate receipt skipped')`), `continue` leaving row `waiting`; allowed: conditional UPDATE additionally guarded `AND receipt_duplicate_of_order_id IS NULL`, `rowCount()===0` → continue; `DirectPayment` inside the same lock; release in `finally` on every path.

- [ ] **Step 1: Write the failing test**

Static checks on `cronbot/croncard.php`: contains `receipt_paid_gate(`; its position < the `SET payment_Status = 'paid', dec_not_confirmed` UPDATE position < `DirectPayment($Payment_report['id_order']` position; UPDATE string contains `receipt_duplicate_of_order_id IS NULL`; contains `receipt_lock_acquire(` and `receipt_lock_release(` with `finally`; blocked path contains `continue` and `croncard` log context.

- [ ] **Step 2: Run test to verify it fails**

Run: `php tests/payment_ops_regression.php; php tests/receipt_dedupe_regression.php`
Expected: FAIL on new cron checks.

- [ ] **Step 3: Implement**

Wrap `:84-94` per row (the loop's earlier guards unchanged): acquire lock (5s); try { gate; blocked → log via `mirzaReportCriticalError('croncard', ...)` and set a `$skipRow=true` flag (do not `continue` inside try without releasing — `finally` releases either way, but structure with flag for clarity); allowed → existing prepared UPDATE with added `AND receipt_duplicate_of_order_id IS NULL`, `clearSelectCache`, rowCount 0 → skip; else existing try/catch `DirectPayment` } finally { release if held }. After the block, `if ($skipRow) continue;` before cashback/report code (`:95+` unchanged, runs only when paid). Note `dec_not_confirmed` overwrite at `:84-85` stays for allowed rows (existing auto-confirm semantics).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/payment_ops_regression.php && php tests/receipt_dedupe_regression.php && php -l cronbot/croncard.php`
Expected: PASS / exit 0.

- [ ] **Step 5: Commit**

```bash
git add cronbot/croncard.php tests/payment_ops_regression.php tests/receipt_dedupe_regression.php
git commit -m "fix(cron): never auto-confirm duplicate-flagged receipts"
```

### Task 11: vpnbot admin confirm gate + override (both copies, region 73–190 only)

**Files:**
- Modify: `vpnbot/Default/admin.php:73-190` region and `vpnbot/update/admin.php:73-190` region — in place in each file; diff hunks outside 73–190 must be byte-identical to before (verify with `git diff`)
- Test: `tests/vpnbot_payment_confirm_regression.php` (extend; keep all existing checks), `tests/receipt_dedupe_regression.php`

**Interfaces:**
- Consumes: Task 4 gate/lock/record/render/preview with owner scope `$ApiToken`, current token `$ApiToken`.
- Produces: in each copy — `Confirm_pay_` gate before the conditional UPDATE claim (`:98-104`) under lock; new `dup_override_<order>` branch before Confirm (anchored regex, must not contain the literal `preg_match('/Confirm_pay_(\w+)/'` needle string) executing gate(override) → claim → `receipt_record_override(..., $ApiToken)` → `DirectPaymentbot($order_id)` with existing rollback semantics.

- [ ] **Step 1: Write the failing tests**

Extend `vpnbot_payment_confirm_regression.php` per-copy loop: confirm segment (existing slice between the two regex needles) contains `receipt_paid_gate(` before `UPDATE Payment_report SET payment_Status = 'paid'`, contains `receipt_lock_acquire(` before the gate and `receipt_lock_release(` inside a `finally`, and still satisfies every existing assertion (claim predicate string, `rowCount() !== 1`, ≥2 `clearSelectCache`, `$previousPaymentStatus` capture, rollback UPDATE, claim < `DirectPaymentbot($order_id)` order). Segment for `dup_override_`: contains `receipt_record_override(` before `DirectPaymentbot($order_id)` and `receipt_paid_gate(` with override `true`. In `receipt_dedupe_regression.php`: `git diff`-style static check is out of scope for the script — instead assert both admin files contain `dup_override_` and that the two files' regions outside 73–190 are untouched is verified manually in Step 4 via `git diff -U0`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php tests/vpnbot_payment_confirm_regression.php; php tests/receipt_dedupe_regression.php`
Expected: FAIL on new gate checks; all pre-existing vpnbot checks pass.

- [ ] **Step 3: Implement** (apply the same edit independently in each file)

1. Insert `dup_override_` branch immediately before the Confirm branch (`:73`): anchored `/^dup_override_(\w+)$/`; fetch bottype-scoped row (missing → existing `تراکنش حذف شده است` alert pattern); terminal check (`paid/reject/rejected/expire` → reviewedPayment alert); acquire lock; try { gate with `overrideAuthorized=true`, scope `$ApiToken`; not allowed → alert+return; existing conditional claim UPDATE (predicate unchanged); `rowCount() !== 1` → existing reviewed branch+return; `receipt_record_override($order_id,(string)$from_id,$ApiToken)` false → alert+return (no delivery); capture `$previousPaymentStatus` **before** claim (existing `:97` pattern); `DirectPaymentbot($order_id)`; failure → existing rollback UPDATE + `mirzaReportCriticalError` + alert+return } finally { release }. Success tail mirrors existing `:137-156` (report channel + processing resets).
2. Confirm branch: after `$previousPaymentStatus` capture (`:97`) and before the claim UPDATE (`:98`), insert lock acquire + try wrapper: gate(scope `$ApiToken`, no override); blocked → answerCallbackQuery alert (Persian literal duplicate-required text matching file style) + send warning (`receipt_render_duplicate_warning` with Persian template) + `receipt_send_prior_preview($from_id,$priorRow,$ApiToken,$ApiToken)` + keyboard with `dup_override_<order>` + `reject_pay_<order>`; return (lock released by finally). Allowed → existing claim/rollback/DirectPaymentbot flow unchanged inside the try; release in `finally` after the delivered/rolled-back determination. Keep the exact regex needle line at `:73` byte-identical and keep `$directPaymentResult = DirectPaymentbot($order_id);` literal.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/vpnbot_payment_confirm_regression.php && php tests/receipt_dedupe_regression.php && php -l vpnbot/Default/admin.php && php -l vpnbot/update/admin.php && git diff -U0 -- vpnbot/Default/admin.php vpnbot/update/admin.php | grep '^@@'`
Expected: PASS / exit 0; every diff hunk header lies within lines 60–210 of its file (region 73–190 plus inserted lines) — if any hunk touches 264+ or 447+ regions, revert that hunk.

- [ ] **Step 5: Commit**

```bash
git add vpnbot/Default/admin.php vpnbot/update/admin.php tests/vpnbot_payment_confirm_regression.php tests/receipt_dedupe_regression.php
git commit -m "feat(receipts): vpnbot confirm gate + dup_override_ in both admin copies"
```

### Task 12: API privacy projection + pending/`showinfopay_` duplicate markers

**Files:**
- Modify: `api/payment.php:69` (`pay_payment` only; `pay_payments` list at `:38` already projects safe columns — leave it)
- Modify: `admin.php:8960-8988` (pending list marker), `:8995-9008` (`showinfopay_` detail)
- Test: `tests/payment_ops_regression.php` (API section), `tests/receipt_dedupe_regression.php`

**Interfaces:**
- Consumes: row columns from Task 1; `receipt_row_is_flagged`.
- Produces: `pay_payment` selects exactly `id_order,id_user,time,price,payment_Status,Payment_Method,purpose` (no `receipt_*`, no `dec_not_confirmed`, no `bottype` change of behavior beyond projection); pending list marks flagged rows; `showinfopay_` appends escaped duplicate metadata (match type, distance, prior order, detected/override times). Standard `Confirm_pay_`/`reject_pay_` buttons unchanged.

- [ ] **Step 1: Write the failing tests**

API section: `pay_payment` function body (extract via existing `functionBody` helper pattern in `payment_ops_regression.php`) must not contain `select("Payment_report", "*"` and must contain a `SELECT id_order,id_user,time,price,payment_Status,Payment_Method,purpose` (allow whitespace variance via regex); assert body contains no `receipt_` column name. Pending/showinfo: admin source segment at `showinfopay_` contains `receipt_duplicate_match_type` and `htmlspecialchars(`; pending-list segment contains `receipt_row_is_flagged(`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php tests/payment_ops_regression.php; php tests/receipt_dedupe_regression.php`
Expected: FAIL on new privacy/marker checks (RF5).

- [ ] **Step 3: Implement**

1. `pay_payment`: replace `select("Payment_report", "*", ...)` (`:69`) with a prepared `SELECT id_order,id_user,time,price,payment_Status,Payment_Method,purpose FROM Payment_report WHERE id_order = ?` + `fetch(PDO::FETCH_ASSOC)`; keep not-found/success responses identical (`:70-73`).
2. Pending list (`:8970-8983` loop): when `receipt_row_is_flagged($payment)`, prefix the user-id button text with `⚠️ ` (and/or append a marker row) — buttons/callbacks unchanged.
3. `showinfopay_` (`:9007-9008`): when flagged, append escaped lines: match type, distance, prior order id, detected_at, and override_by/at when present — all via `htmlspecialchars(...,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')`.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php tests/payment_ops_regression.php && php tests/receipt_dedupe_regression.php && php -l api/payment.php && php -l admin.php`
Expected: PASS / exit 0.

- [ ] **Step 5: Commit**

```bash
git add api/payment.php admin.php tests/payment_ops_regression.php tests/receipt_dedupe_regression.php
git commit -m "fix(api): project safe payment columns, mark flagged rows in admin lists"
```

### Task 13: Full verification sweep + audit greps

**Files:** none modified (test-only fixes allowed if a window widening is discovered — commit them with the sweep and note why).

**Interfaces:** Consumes all prior tasks. Produces the final evidence block for the branch.

- [ ] **Step 1: Run every affected suite**

```bash
php tests/receipt_duplicate_schema_regression.php
php tests/receipt_dedupe_regression.php
php tests/admin_deposit_settings_regression.php
php tests/vpnbot_payment_confirm_regression.php
php tests/payment_ops_regression.php
php tests/deposit_index_regression.php
php tests/deposit_core_regression.php
php tests/admin_permission_refund_regression.php
php tests/card_checkout_regression.php
php tests/amount_normalization_regression.php
for f in lib/receipt_dedupe.php index.php admin.php function.php botapi.php api/payment.php cronbot/croncard.php vpnbot/Default/index.php vpnbot/Default/admin.php vpnbot/Default/botapi.php vpnbot/update/index.php vpnbot/update/admin.php vpnbot/update/botapi.php db/tables/Payment_report.php db/migrations/029_receipt_duplicate_detection.php db/indexes.php lang/fa.php lang/en.php lang/ru.php lang/zh.php; do php -l "$f" || exit 1; done
```

Expected: all exit 0, no syntax errors.

- [ ] **Step 2: Audit greps (must return only the stated hits)**

```bash
grep -rn "receipt_" db/indexes.php db/migrations/029_receipt_duplicate_detection.php | grep -i unique   # expect: no output
grep -n "dec_not_confirmed" lib/receipt_dedupe.php                                                        # expect: no output
grep -rn "tesseract\|ReceiptOcrAdapter" lib/receipt_dedupe.php composer.json | grep -v Null          # expect: interface/null only, no package/binary
grep -rn "SELECT \* FROM Payment_report" api/payment.php                                                # expect: no output anywhere in the file after Task 12 (both endpoints project explicit columns; the old select("*") in pay_payment is gone)
grep -rn "receipt_lock_acquire(" index.php admin.php cronbot/croncard.php vpnbot/Default/admin.php vpnbot/update/admin.php lib/receipt_dedupe.php
# expect: definition (lib) + one call site per paid handler (admin Confirm, dup_override_, manual-credit reason step, cron, both vpnbot confirms, vpnbot dup_override_)
grep -rn "create_payment_report\|purpose.*topup" api/miniapp.php index.php | head                       # sanity: topup creation unchanged
```

- [ ] **Step 3: Environment-dependent checks (run only if php/MySQL/GD available; otherwise record as pending)**

Fresh-DB and existing-DB bootstrap twice (idempotent migration + indexes), upload same photo bytes twice via a disposable test bot order and confirm second row flagged `sha256` with intake still notified; confirm `php -m | grep -i gd`.

- [ ] **Step 4: Commit (only if Step 1 forced a test-window fix)**

```bash
git add tests/
git commit -m "test(receipts): widen gate-affected regression windows"
```

---

## Spec coverage map (for reviewers)

| Spec section | Task(s) |
|---|---|
| §5.1 shared module, adapters, OCR null interface | 2, 3, 4 |
| §5.2 intake guards, text support, ordering, vpnbot claim+timeouts | 5, 6, 7 |
| §5.3 fingerprint tiers, download bounds, privacy/retention | 2, 3, 12 |
| §5.4 schema/migration/indexes/config | 1, 2 |
| §5.5 match scope/lookup | 3 |
| §5.6 lock lifecycle, gate, fail-open | 4, 8, 9, 10, 11 |
| §5.7 admin UX, all paid paths incl. `override_deposit_`/`credit_topup` | 6, 7, 8, 9, 10, 11, 12 |
| §5.8 test windows | 8, 9, 11 |
| §6 Phase 1 steps 1–7 | 1–13 |
| §9 owner-correctable defaults (digit guard, preview/file_id retention, current-token preview, vpnbot waiting claim, receipt-row exclusion) | 2, 3, 4, 7, 9 (each default is the implemented behavior; changing one is a spec-level decision, not a builder tweak) |

## Roadmap — explicitly NOT implemented by this plan

- **Phase 2 (calibration):** anonymized corpus outside the repo, precision/recall per match type, dHash threshold/candidate-cap tuning (start 8/64), relaxing the digit guard or adding preview/`file_id` purge only if data demands it, flag/override-rate monitoring. Historical pre-deploy rows cannot be backfilled (no stored images/fingerprints) — admins must be told detection starts at deploy.
- **Phase 3 (OCR):** implement `ReceiptOcrAdapter` with `thiagoalessio/tesseract_ocr` (MIT) + system Tesseract `fas`+`eng`, canonical amount/card/ref/date extraction into reserved `receipt_ocr_hash`, behind `ocr_enabled=false` default, same flag-only gates. No OCR package, binary, or call is added in Phase 1.
