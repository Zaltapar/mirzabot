# Duplicate-receipt detection — design and roadmap

- **Status:** revision 2 (2026-12-15) — builder-check findings applied; awaiting Gemini review. **Design only — no product code, schema, dependency, or test changes yet.** Files live under gitignored `docs/` (`.gitignore:21`); commit uses `git add -f` for these two files only.
- **App:** `/root/mirzabot` — PHP >= 8.2, MySQL/PDO, no framework, AGPL-3.0-or-later (`composer.json:1-21`).
- **Binding owner decisions (unchanged):** approach 2 (exact + visual **flag-only** with admin approval/override); approach 3 kept as Phase 3 OCR adapter only; text receipts supported now; hybrid reuse (built-in SHA-256/Telegram IDs + pinned `jenssegers/imagehash` 0.11.0 + future `thiagoalessio/tesseract_ocr` MIT); global match scope; all paid paths gated; no unique fingerprint constraint; fail-open; admin duplicate warning + explicit override; roadmap Phases 1–3 below.
- **Owner-correctable calls settled as defaults** (see §9): digit-required Phase 1 text guard; ≤500-char preview + Telegram `file_id` stored with inherited row retention; current-bot-token-only preview; vpnbot `waiting` claim; receipt rows excluded from `override_deposit_`.

![Duplicate-receipt detection flow](assets/2026-12-15-receipt-duplicate-flow.svg)

---

## 1. Intent / why

Card-to-card and crypto-offline deposits are approved manually by admins after a user sends a receipt photo, and crypto already also accepts text. There is currently **no cross-order duplicate detection**: a user can send the same screenshot, forwarded photo, or copied receipt text for multiple orders (or shared across accounts), and every admin sees a normal approval card. Existing defences are only per-update dedup (`update_id` TTL 120s, `botapi.php:383-445`, called at `index.php:30`), per-order uniqueness (`uniq_payreport_order`, migration `db/migrations/020_agent_sale_and_deposit_settings.php:59-72`), and atomic "waiting" claims (`index.php:6317-6318`, `index.php:6441-6442`). None compares receipt content between orders.

We want a fraud **signal** that surfaces probable re-used receipts to admins, never silently rejects a user at intake, never lets a flagged duplicate be paid without explicit admin override, and never leaks receipt fingerprints/previews through public APIs.

---

## 2. Goals / non-goals / anti-goals / constraints

**Goals (Phase 1)**

- Capture a receipt fingerprint at intake for **photo and text** receipts in:
  - main-bot card-to-card (`index.php:6426-6545`, armed at `index.php:6249-6280`);
  - main-bot crypto-offline (`index.php:6301-6425`, armed at `index.php:6281-6300`);
  - vpnbot card-to-card (`vpnbot/Default/index.php:1315-1358`, `vpnbot/update/index.php:1315-1358`; files are identical).
- Support **text receipts in the card-to-card flow now** (currently rejects anything that is not a single photo at `index.php:6428-6431`), with guards so commands/menu labels/unrelated messages are not swallowed as receipts. Apply the same text guard and the **same single-photo/media-group guard on all receipt paths** (crypto and vpnbot currently lack the media-group/document guard; require it there too).
- Detect duplicates with two tiers:
  1. **exact**: Telegram `file_unique_id`/`file_id` (bot-scoped for `file_id`), SHA-256 of downloaded photo bytes, and SHA-256 of normalized receipt text;
  2. **visual**: 64-bit dHash (perceptual hash) behind an internal adapter.
- **Flag only**: store match metadata on the row and show a warning + prior preview to admins; require explicit second confirmation to approve a flagged row. Reject flow unchanged.
- Gate **all** paid transitions for manual receipts: main admin `Confirm_pay_`, manual credit (`admin_manual_payment_credit`), auto-confirm cron, `override_deposit_` → `credit_topup`, and both vpnbot admin copies. Cron never auto-pays a flagged duplicate; `credit_topup()` refuses flagged rows unless through a guarded override flow.
- **Fail open**: download/hash/detection errors are logged and never block receipt submission or payment, but lock/infrastructure errors must not bypass an already-persisted flag.
- **Privacy**: strip/suppress all new receipt/duplicate columns from public API responses (`api/payment.php` currently `SELECT *` and returns the row).
- Keep clean interfaces/schema/config for future OCR (Phase 3), without installing or calling OCR now.

**Non-goals (Phase 1)**

- No OCR/Tesseract, no amount/date/card extraction from images, no semantic text parsing.
- No hard block, auto-reject, user penalty/ban, or delayed submission at intake.
- No receipt blob storage in MySQL or `storage/`.
- No changes to gateway callback payments (they carry no receipt fingerprints); `claimPaymentPaid()` is also called by gateway callbacks (`payment/nowpayment.php:21`, `payment/zarinpal.php:66`, etc.) and stays unchanged for those rows.
- No web-panel redesign (`panel/payment.php` stays metadata-only; optional duplicate badge out of scope).

**Anti-goals (would make this a failure)**

- A false-positive flag that blocks a legitimate user until an admin acts (intake never blocks; clean rows pay normally).
- A unique constraint on a fingerprint that prevents inserting a duplicate receipt row and breaks submission/notifications.
- Reusing `dec_not_confirmed` for fingerprints: it is overwritten by reject (`admin.php:2346`) and auto-confirm (`cronbot/croncard.php:84-85`) and holds legacy gateway/reason data.
- Storing raw receipt images long-term or exposing receipt text/hashes to users via `api/payment.php`, panel, or miniapp APIs.
- Swallowing `/start`, back, menu buttons, or arbitrary chatter as a receipt.

**Constraints**

- MySQL/PDO, PHP >= 8.2 platform 8.2.0 (`composer.json:7-17`); GD must be present on target PHP (verify at implementation/deploy; local CLI here has no `php` binary).
- Schema changes follow the existing bootstrap: `db/bootstrap.php:15-17` runs `applyTables` (auto-adds `columns` declarations via `db/Schema.php:66-72,96-112`), then `runMigrations` (sorted `db/migrations/*.php`, caught/logged per file, `db/Schema.php:143-158`), then `applyIndexes` (`db/Schema.php:160-177; db/indexes.php:10-14`). Bootstrap runs from `install/index.php:244` and `table.php:10`, not on every request.
- Highest migration is `db/migrations/028_widget_oauth_state.php`; pattern is `NNN_snake_case.php`; every migration re-runs on each bootstrap, so it **must be idempotent**.
- Package versions pinned exactly; AGPL-3.0-or-later compatibility required.

---

## 3. Verified current state (line refs checked against repository)

| Claim | Verified |
|---|---|
| Card receipt arm (`sendresidcart-`) checks owner/status, 120s cooldown, deletes prompt, sets `step('cart_to_cart_user')` + `Processing_value=id_order` | `index.php:6249-6280` |
| Card receipt handler accepts **only** a single photo; any non-photo (including documents/PDF) or `media_group_id` gets `onlyOneImage` (with `null` keyboard) and returns with step still armed | `index.php:6426-6431` |
| Card handler claims row to `waiting`, builds standard `Confirm_pay_`/`reject_pay_` keyboard, forwards photo via direct `telegram('sendphoto', …)` + admin text/buttons | `index.php:6441-6442`, `6456-6467`, `6534-6545` |
| Crypto arm checks owner/status then sets `step('getresidcurrency')` | `index.php:6281-6300` |
| Crypto handler accepts photo **or** any non-empty text (`$hasReceipt`), clears step, claims `waiting`, forwards photo, stores `"$text $caption"` in `dec_not_confirmed`; no command/menu guard and no media-group/document guard | `index.php:6301-6306`, `6308`, `6317-6318`, `6406-6419`, `6425` |
| Incoming text already passes Persian-digit conversion once: `$text = convertPersianNumbersToEnglish($text)` | `botapi.php:529`, helper `botapi.php:376-381`; vpnbot `Default/botapi.php:141`, helper `130-135` |
| Helper converts Persian digits only; Arabic-Indic digits handled elsewhere in `lib/amounts.php:26-33` | verified |
| Telegram update parser keeps only `end($photo)['file_id']`; `file_unique_id`/dimensions discarded; document `file_id` parsed but unused for receipts | `botapi.php:532-535` (doc at `533-534`); vpnbot `Default/botapi.php:144-147` |
| Receipt step branches sit inside the long `if/elseif` chain: earlier handlers win (`/start` `368-379`, back `382-391`, wallet `3893`), but several menu/command handlers appear **after** the receipt branch: `6600`, `6605`, `6950`, `6956`, `6967`, `7071`, `7073`, `7164`, `7172`, `7180` | `index.php` lines verified |
| Main keyboard labels are translated from raw keys via `$replacements` + `applyKeyboardLabels`; raw keys like `text_sell` live in `keyboardmain` and must not be treated as receipts | `keyboard.php:25-39`, `130-145`; helper `function.php:4625` |
| vpnbot menu labels come from `text.json` `btn_keyboard` values and hardcoded back label `"🏠 بازگشت به منوی اصلی"` | `vpnbot/Default/text.json:2-8`; `vpnbot/Default/keyboard.php:47`; `vpnbot/Default/index.php:152` |
| No dedicated receipt storage today: `Payment_report` has no receipt columns (`db/tables/Payment_report.php:6-17,20-30`); only legacy `dec_not_confirmed` (crypto text at `index.php:6425`; overwritten at `admin.php:2346` and `cronbot/croncard.php:84-85`); `panel/payment.php:148-167` renders metadata only; `storage/` contains `cache/` + `log.txt` | verified |
| `getFile` helper exists; main download pattern uses `file_path` + `https://api.telegram.org/file/bot$APIKEY/$filePath`; main `telegram()` sets 10s total / 5s connect timeouts | `botapi.php:354-358`, `admin.php:8547-8553`, `botapi.php:199-202` |
| vpnbot `telegram()` has **no cURL timeouts**; `getFileddire` is unbounded `getFile` | `vpnbot/Default/botapi.php:17-43`, `108-112` |
| Main approval: `Confirm_pay_` requires admin/Seller; terminal/refund/status check `2220-2231`; claims with `claimPaymentPaid($order_id)` at `2232`, calls `DirectPayment`, sets `paid`; no duplicate gate | `admin.php:2178-2306`; `function.php:2284-2297`; `DirectPayment` `function.php:3182` (topup calls `credit_topup` at `3905`) |
| Main reject: `reject_pay_` sets `reject`, `reject-dec` overwrites `dec_not_confirmed` with reason | `admin.php:2307-2359` (reason at `2346`) |
| Seller limited-role callback prefix allowlist gates non-administrator roles | `admin.php:512-520`, `527-531` |
| Manual credit path: `addbalamceuser_` callback → amount → reason → `admin_manual_payment_credit($id,...,$actor)`; function atomically sets `paid`/`reconciled='manual'` | `admin.php:4822-4861`, `4862-4997`; `admin.php:259-314` (credit UPDATE `268-274`) |
| **Missing paid path:** `override_deposit_` callback validates `admin_deposit_override_recoverable`, asks reason, calls `credit_topup($id_order, true)`; `credit_topup()` updates `reconciled='delivered', payment_Status='paid'` and accepts `waiting`/held rows; offered for topup rows via `admin.php:4367-4368` | `admin.php:5121-5234` (call at `5213`), `function.php:2608`, `2687-2692`; `admin.php:60-83`, `4367-4368` |
| Main topup purpose rows are created by bot card checkout and miniapp: `create_payment_report(..., 'topup', ...)` | `index.php:5374`, `5463`; `api/miniapp.php:2846` |
| **Privacy leak:** public `api/payment.php` selects `*` from `Payment_report` and returns the full row | `api/payment.php:69`, `73` |
| Auto-confirm cron: requires `autoconfirmcart=onauto`, selects waiting `cart to cart` / `arze digital offline` rows, updates `payment_Status='paid'` **and overwrites `dec_not_confirmed`**, then calls `DirectPayment`; no duplicate check | `cronbot/croncard.php:19-21`, `39-48`, `84-90` |
| Explicit lock release pattern exists (`GET_LOCK`/`RELEASE_LOCK`); main per-user lock at `index.php:68-75` never releases | `cronbot/agent_payg.php:316-340` (release `332`) |
| Pending list uses standard `Confirm_pay_`/`reject_pay_` buttons | `admin.php:8960-8988` (buttons `8975-8976`) |
| vpnbot receipts: `get_price` inserts `Payment_report` `payment_Status='Unpaid'`, `bottype=$ApiToken`; `getresidcart` handler selects row **by id only** (no owner/bottype/status check), no `hasReceipt`/media-group guard, forwards photo + raw unescaped `$caption $text`, does not claim `waiting` | `vpnbot/Default/index.php:1315-1319`, `1323-1358` (line `1325` id-only select, `1343` raw interpolation); identical `vpnbot/update/index.php` |
| Unpaid rows older than 24h are auto-expired; changing vpnbot pending to `waiting` stops this (same as main waiting rows) | `cronbot/payment_expire.php:18`, `21` |
| vpnbot admin confirm/reject are separate handlers scoped by `bottype = $ApiToken`; confirm conditionally updates paid (`73-136`, claim `98-104`), calls `DirectPaymentbot`, rolls back on failure; reject overwrites `dec_not_confirmed`; reject message interpolates raw `$text` at `190-191` | `vpnbot/Default/admin.php:73-136`, `157-190`; same in `vpnbot/update/admin.php`; files differ only from `264+` and `447+` (handler region 73–190 is identical) |
| Main-bot admin rows have blank `bottype`; main admin flows must not act on vpnbot rows | `admin.php:51-54`, `admin.php:2190` |
| Test constraints: `Confirm_pay_` branch sliced to 7000 chars; vpnbot confirm test expects exact regex needle and claim-before-`DirectPaymentbot` order | `tests/admin_deposit_settings_regression.php:176` (branch ~7460 chars; `paymentApproved` offset ~6698, ~302 chars headroom); `tests/vpnbot_payment_confirm_regression.php:111-168` |
| Existing dedupe is per-update/per-attempt only; fingerprint uniqueness is absent | `botapi.php:383-445`, migration 020 `59-72`, `index.php:6317-6318`, `6441-6442`, `function.php:2284-2297` |

---

## 4. Approaches considered

| # | Approach | Tradeoffs | Decision |
|---|---|---|---|
| 1 | **Exact-only** — Telegram `file_unique_id`/`file_id` + SHA-256 bytes + normalized-text SHA-256 | Cheap, deterministic, very low false-positive rate, no new dependencies. Misses the common evasion: screenshot of a photo, recompression, resize, crop, or slightly edited receipt image (different bytes/IDs), and text layout changes. | Rejected as complete solution; exact tier is still built first as the fastest/strongest signal. |
| 2 | **Exact + visual duplicate, flag-only + admin approval** — add perceptual dHash behind an adapter; flag on either tier; admin sees warning/prior preview and explicitly overrides; all paid transitions re-check; fail open | Catches recompressed/re-shot/cropped images while keeping a human decision. Some visual false positives are possible (threshold needs calibration), so flag-only + override is essential. Small dependency (`jenssegers/imagehash` + transitive `intervention/image`), no OCR runtime. | **Chosen (owner-approved).** Best signal-to-risk for Phase 1; supports text via exact normalized hash now and leaves clean Phase 3 extension. |
| 3 | **Full OCR receipt-data matching** — extract amount/date/card/ref with Tesseract (`fas`+`eng`) and compare normalized fields | Catches retyped/reformatted receipts and data-level reuse, strongest semantic match. But heavy system dependency, Persian OCR accuracy unknown, threshold/labeling work, image preprocessing, latency and false positives; too much risk to ship before measuring on a corpus. | **Deferred to Phase 3.** Reserve schema/interface/config now; do not install or call OCR in Phase 1/2. |

Why #2 now: #1 is too easy to bypass with screenshots/recompression; #3 is a separate accuracy project. Flag-only keeps false positives as a review prompt instead of denial of service, and re-checking at paid transitions closes the "admin approved before duplicate appeared" gap.

---

## 5. Decided design (the how)

### 5.1 Shared module and integration points

Create one shared, fail-open service (suggested path `lib/receipt_dedupe.php`, required from root `function.php` beside `lib/amounts.php` so main bot, admin, cron, and vpnbot all load it; vpnbot requires root `function.php` at `vpnbot/Default/index.php:12`, and admin is included from `index.php:7788` / `vpnbot/Default/index.php:2024`). It owns:

1. `receipt_normalize_text()` — normalize and hash text receipts.
2. `receipt_build_fingerprint()` — assemble exact + visual + text fingerprints; **never throws to callers** (catch/log/return partial).
3. `receipt_visual_hash_adapter()` — internal adapter around `jenssegers/imagehash` 0.11.0 (`dhash64` v1) with `hash(bytes)` and `hamming(hexA, hexB)`; validates stored phash with `^[0-9a-f]{16}$` before comparison.
4. `receipt_find_duplicate()` — query eligible prior rows and return best match (exact priority, then visual).
5. `receipt_flag_duplicate()` — persist duplicate metadata on `Payment_report`.
6. `receipt_paid_gate()` — pure gate/fresh-recheck helper (does not acquire or release the lock itself) plus a lock helper (`receipt_lock_acquire()`/`receipt_lock_release()`). The **paid-path handler** acquires one named lock and wraps the full critical section in `try/finally`: gate + fresh recheck + atomic status UPDATE/claim + credit/delivery; release in `finally`.
7. `receipt_render_duplicate_warning()` — escaped HTML warning + current-bot-only prior preview sender with metadata/text fallback.
8. `ReceiptOcrAdapter` interface (Phase 1: `NullReceiptOcrAdapter`, config disabled) so Phase 3 can plug in Tesseract without changing lookup/notification/gates.

Phase 1 integration files (builder implements): `index.php`, `admin.php`, `admin_deposit_override_recoverable`/`credit_topup` in root helpers (`function.php`, `admin.php`), `api/payment.php` (privacy projection), `cronbot/croncard.php`, `botapi.php` + `vpnbot/*/botapi.php` (photo metadata + bounded vpnbot timeouts), `vpnbot/Default/index.php`, `vpnbot/update/index.php`, `vpnbot/Default/admin.php`, `vpnbot/update/admin.php`, `db/tables/Payment_report.php`, `db/indexes.php`, new migration `db/migrations/029_receipt_duplicate_detection.php`, `composer.json`/`composer.lock`, and language strings (`lang/{fa,en,ru,zh}.php`, e.g. prompts near `lang/fa.php:302-306`; vpnbot `text.json` if new labels are added).

### 5.2 Intake, text support, and guards

Applies to main card, crypto offline, and both vpnbot copies.

- **Photo receipt**: accept **only a single photo** with optional caption on every path. Reject `media_group_id` and non-photo media (documents/PDF/video/sticker) with the existing receipt prompt using `$backuser` keyboard and keep the step armed — main card currently sends bare `onlyOneImage` with `null` keyboard (`index.php:6429`); use the arming keyboard (`index.php:6278`, `6298`) instead. Crypto (`index.php:6302`) and vpnbot (`1323-1325`) do not currently reject media groups/docs; add the same single-photo/media-group guard there before claiming/notifying. Capture from the largest photo entry in the update (`botapi.php:532-535` currently discards everything except `file_id`; expose/parse `file_unique_id`, `file_id`, dimensions or read directly from `$update['message']['photo']`).
- **Text receipt (new in card-to-card; already accepted in crypto at `index.php:6302` and vpnbot `getresidcart`)**:
  - Accept **only** when message is plain text (no photo/document/video/sticker/contact), trimmed text is non-empty, and shared `receipt_text_guard()` accepts it.
  - Guard rules: reject text starting with `/`; reject exact matches against **all** navigation/menu labels after normalizing both sides: resolve `$setting['keyboardmain']` language keys through the same `$replacements`/`$textbotlang['textbot']` map as `keyboard.php:25-39`, `130-145`; also reject raw keys (`text_sell`, etc.), `$textbotlang['users']['backbtn']`, all `vpnbot/Default/text.json` `btn_keyboard` values (`vpnbot/Default/text.json:2-8`), and the hardcoded back label `"🏠 بازگشت به منوی اصلی"` (`vpnbot/Default/keyboard.php:47`; `vpnbot/Default/index.php:152`); covers handlers later in the chain (`index.php:6600,6605,6950,6956,6967,7071,7073,7164,7172,7180`). **Call (default):** require at least one ASCII digit after Persian/Arabic digit normalization for Phase 1 (bank SMS/tracking/TXIDs contain digits; keeps "hello"/questions out); relax in Phase 2 only if the corpus shows false negatives. Cap accepted text at Telegram's 4096 chars.
  - On invalid input: send the receipt prompt with `$backuser` keyboard and keep the step armed; do not clear step, claim, store, notify, or flag. In **crypto**, run the guard **before** `step('home')` (`index.php:6308`), the waiting claim (`6317-6318`), and the `dec_not_confirmed` write (`6425`). In vpnbot, validate before claim/notification.
  - Update user-facing prompt copy so card users know photo **or** text is accepted (replace/augment `askReceiptImage` in the 4 lang files).
- **Order of operations after valid input**:
  1. Clear step (`step('home')`) and fetch the owned `Payment_report` row (existing `index.php:6432-6439` / `6307-6315`). For vpnbot, change `getresidcart` (`vpnbot/Default/index.php:1323-1358`): require owner `id_user = $from_id`, `bottype = $ApiToken`, non-terminal status, and `hasReceipt` guard (currently selects by id only at `1325`); avoid raw interpolation of receipt text (`1343`) — HTML-escape previews (`htmlspecialchars ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'`) and also escape touched reject text (`vpnbot/Default/admin.php:190-191`).
  2. Keep the atomic claim to `payment_Status='waiting'` (main card `6441-6442`, crypto `6317-6318`). **Settle vpnbot claim (default):** after validation, atomically claim vpnbot's `Unpaid` row (`get_price` insert `1315-1319`) to `waiting` so pending vpnbot receipts join the `paid + waiting` match scope. Note this stops `cronbot/payment_expire.php:18,21` from auto-expiring unreviewed vpnbot receipts older than 24h — acceptable, same as main waiting rows. (Alternative if expiry must be preserved: leave `Unpaid` and include receipt-bearing `Unpaid` rows in eligible scope; default is the waiting claim.)
  3. Best-effort fingerprint capture + persist on the row (row is already `waiting`; failures logged, submission continues).
  4. Lookup prior eligible receipts; if matched persist duplicate metadata.
  5. Send admin notifications (existing recipients/keyboards `index.php:6534-6545`, `6406-6419`, vpnbot `1345-1356`) with duplicate warning + prior preview when flagged, and show the submitted text excerpt for text receipts. Keep `Confirm_pay_`/`reject_pay_` conventions unchanged. Notify user as today (`6532`, `6420-6424`, vpnbot `1358`).
  6. Never include full raw image/text in logs; keep `dec_not_confirmed` behavior as-is (not used for fingerprints).
- **Fail-open rule**: wrap capture/download/hash/lookup/persist in `try/catch (Throwable)`; log order id + stage + short message to `error_log`; continue notification/submission. Capture failure leaves `receipt_fp_status='failed'` or `'partial'` (exact IDs available) and row unflagged unless exact IDs match. Detection query failure logs and proceeds unflagged.
- **vpnbot timeout requirement**: `vpnbot/Default/botapi.php:17-43` `telegram()` sets no cURL timeouts and `getFileddire` at `108-112` is unbounded. Add bounded `CURLOPT_CONNECTTIMEOUT`/`CURLOPT_TIMEOUT` in vpnbot `telegram()` (mirroring main `botapi.php:199-202` 10s/5s or tighter for getFile) or a dedicated bounded getFile/download helper; apply download timeout to both `vpnbot/Default` and `vpnbot/update`.

### 5.3 Fingerprinting details and privacy

**Photo exact tier**

- `receipt_file_unique_id` (VARCHAR 191 nullable): Telegram's stable file identifier where provided; usable without downloading; match **global**.
- `receipt_file_id` (VARCHAR 512 nullable): bot-scoped, used for admin previews; exact fallback within the owning bot only. Filter `file_id` matches by owning bot (`bottype` blank/main vs matching vpnbot token; main bot vs specific vpnbot) while `file_unique_id`/`receipt_sha256`/`receipt_text_hash` stay global.
- `receipt_sha256` (CHAR(64) nullable): `hash('sha256', $bytes)` of downloaded original file bytes. Exact byte-level match across re-uploads/forwards with identical bytes.
- Download via existing `getFileddire($fileId)` (`botapi.php:354-358`) → `result.file_path` → `https://api.telegram.org/file/bot<owning-token>/<file_path>` (pattern `admin.php:8547-8553`; use owning bot token: main `$APIKEY`, vpnbot's configured token such as `$ApiToken`). Enforce short HTTP timeout (3–5s stream context; vpnbot bounded helper per §5.2) in try/catch; never stall receipt handling beyond bounded timeout. Keep bytes in memory/temp; **delete temp file in `finally`**; never write to `storage/` or DB.

**Photo visual tier**

- Internal adapter calls `jenssegers/imagehash` 0.11.0 default dHash (64-bit, 16 hex chars). Store `receipt_phash` CHAR(16), `receipt_phash_algo` (e.g. `dhash64`), `receipt_phash_version` (e.g. `1`). Compare only rows with same algo/version and validate both stored and incoming `receipt_phash` as lowercase hex `^[0-9a-f]{16}$` before comparison. Hamming distance computed in PHP/MySQL; **provisional threshold default 8/64**, configurable and calibrated in Phase 2. Any exception (GD missing, corrupt/unsupported image) → log, leave phash null, continue with exact/text.

**Text tier**

- `receipt_normalize_text($text): ?string`: valid UTF-8; normalize CRLF/CR to LF; reuse `convertPersianNumbersToEnglish()` (`botapi.php:376-381`) and add Arabic-Indic digit mapping `٠-٩` (same map pattern in `lib/amounts.php:26-33`); `mb_strtolower(..., 'UTF-8')`; collapse all Unicode whitespace runs to one space; trim. (Incoming text already converted Persian digits at `botapi.php:529`; idempotent and adds Arabic-Indic/direct-call coverage.)
- Hash: `receipt_text_hash = hash('sha256', $normalized)`. Empty/invalid UTF-8 → no hash (fail-open, no flag).
- **Call (default):** `receipt_text_preview` = `mb_substr($normalized, 0, 500, 'UTF-8')` for admin comparison; store preview + Telegram `file_id` on `Payment_report` with inherited row retention; revisit preview/file_id purge in Phase 2 if retention policy requires. Store no second full raw copy; `dec_not_confirmed` continues only where written today (crypto `6425`) and is never read/used as a fingerprint. Photo captions are display/preview only and are not mixed into the text hash.
- No OCR in Phase 1; `receipt_ocr_hash` and `ReceiptOcrAdapter` are reserved/disabled.

**Privacy / retention**

- No original image bytes retained; only Telegram `file_id` (opaque handle retrievable by the bot), file_unique_id, hashes, and short text preview.
- Fingerprint/preview columns remain admin-only via bot notifications/preview; **public APIs must not return them**. Specifically `api/payment.php:69` does `select("Payment_report", "*", …)` and returns the row at `73`: change to an explicit safe-column list (or strip all new receipt/duplicate columns before response) and test it. Do not add these columns to miniapp/panel responses. No raw receipts/text in error logs. Phase 2 corpus work uses anonymized/opt-in data outside repo.

### 5.4 Data model and migration

Add to `db/tables/Payment_report.php` `columns` array (`:20-30`; Schema auto-adds missing columns via `db/Schema.php:66-72,96-112`) and idempotent `db/migrations/029_receipt_duplicate_detection.php` (guards via `SHOW COLUMNS`/`SHOW INDEX`/`IF NOT EXISTS`, logging per-scope like `028_widget_oauth_state.php`; no backfill possible). Add normal indexes to `db/indexes.php` (after `:10-14`). **Do not add UNIQUE** on any fingerprint column; keep existing `uniq_payreport_order` untouched. Do not use `dec_not_confirmed`.

| Column | Type | Purpose |
|---|---|---|
| `receipt_type` | VARCHAR(10) NULL | `photo` / `text` |
| `receipt_fp_status` | VARCHAR(16) NULL | `ok` / `partial` (exact IDs only) / `failed` / null legacy |
| `receipt_file_unique_id` | VARCHAR(191) NULL | Telegram stable file ID |
| `receipt_file_id` | VARCHAR(512) NULL | Telegram bot file ID for preview/fallback exact |
| `receipt_sha256` | CHAR(64) NULL | SHA-256 of photo bytes |
| `receipt_phash` | CHAR(16) NULL | 64-bit dHash lowercase hex |
| `receipt_phash_algo` | VARCHAR(32) NULL | e.g. `dhash64` |
| `receipt_phash_version` | VARCHAR(16) NULL | adapter version, e.g. `1` |
| `receipt_text_hash` | CHAR(64) NULL | SHA-256 of normalized text |
| `receipt_text_preview` | VARCHAR(512) NULL | truncated normalized text (≤500 chars) for admin preview |
| `receipt_duplicate_of_order_id` | VARCHAR(80) NULL | best prior matched order (null = unflagged) |
| `receipt_duplicate_match_type` | VARCHAR(20) NULL | `file_unique_id` / `file_id` / `sha256` / `text_sha256` / `phash` |
| `receipt_duplicate_distance` | INT NULL | Hamming distance for phash; 0 for exact matches |
| `receipt_duplicate_detected_at` | VARCHAR(200) NULL | `date('Y/m/d H:i:s')` matching existing row date style |
| `receipt_duplicate_override_by` | VARCHAR(64) NULL | admin Telegram id |
| `receipt_duplicate_override_at` | VARCHAR(200) NULL | explicit override timestamp |
| `receipt_ocr_hash` | CHAR(64) NULL | **reserved Phase 3**, always null in Phase 1 |

Normal indexes: `idx_payreport_receipt_file_unique` (`receipt_file_unique_id`), `idx_payreport_receipt_file_id` (`receipt_file_id`(100)), `idx_payreport_receipt_sha256` (`receipt_sha256`), `idx_payreport_receipt_text_hash` (`receipt_text_hash`), `idx_payreport_receipt_phash` (`receipt_phash`) and optionally `(receipt_phash_algo, receipt_phash_version)` prefilter. Use prefix `(100)` on `receipt_file_id` per repo convention (`db/indexes.php:10-14`) to avoid full VARCHAR(512) utf8mb4 index/767-byte compatibility issues. **A phash index alone does not index Hamming distance**; treat visual matching as a bounded unindexed scan over eligible rows filtered by status/algo/version (add candidate cap/window config in Phase 2 if volume needs it).

Optional config defaults in shared service (env/constant overrides; no new admin UI in Phase 1): `phash_max_distance = 8`, `match_statuses = ['paid','waiting']`, `phash_algo = 'dhash64'`, `phash_version = '1'`, `preview_len = 500`, `ocr_enabled = false`.

### 5.5 Match scope and lookup

- **Global across users, orders, and bots** for `file_unique_id`, `sha256`, `text_sha256`, and `phash` (fraud can cross accounts/bots); **`file_id` exact matches are filtered to the owning bot** (`bottype` main/blank or matching vpnbot token) because `file_id` is bot-scoped. Prior candidates must have non-null receipt fingerprint; exclude current row; include statuses `paid` and `waiting`; **exclude** `reject`, `rejected`, `expire` so a retry after rejection is not noisy. Default statuses configurable in the service; vpnbot pending rows join via the waiting claim (§5.2).
- Query exact keys with indexed equality first (`receipt_sha256`, `receipt_file_unique_id`, `receipt_file_id` constrained by owner bot, `receipt_text_hash`); if none, scan eligible rows with matching `receipt_phash_algo`/`version` and valid 16-hex phash, compute Hamming distance, choose minimum ≤ threshold. Apply the status/algo/version/16-hex filter early and select only the narrow fingerprint columns needed for the scan (`id_order`, `receipt_phash`, algo/version, owner bot fields) — never load `TEXT`/preview/legacy columns (`receipt_text_preview`, `dec_not_confirmed`) during candidate scans. Match by `text_sha256` requires exact normalized text equality; no OCR/fuzzy text in Phase 1.
- Writes at intake are non-blocking: duplicate rows are still inserted/claimed/notified normally; only metadata fields are set.

### 5.6 Lock lifecycle, race handling, and fail-open semantics

No unique constraint is used because duplicates must be insertable and flag-only. Simultaneous submissions can both look clean at intake if neither committed yet. Therefore the **authoritative check happens at every paid transition**:

- **Single lock contract (unambiguous):** `receipt_paid_gate()` performs only the fresh read/recheck/flag decision and returns allow/blocked; it never acquires or releases the lock. Each paid-path handler is the lock owner:
  ```php
  if (!receipt_lock_acquire('mirza_receipt_gate', 5)) { /* log; continue fail-open */ }
  try {
      // receipt_paid_gate() fresh read + recheck + flag check
      // atomic claim/UPDATE (claimPaymentPaid / conditional UPDATE /
      // manual-credit transaction / cron UPDATE / credit_topup)
      // credit/delivery call (DirectPayment / DirectPaymentbot / credit)
  } finally {
      receipt_lock_release('mirza_receipt_gate'); // SELECT RELEASE_LOCK(?)
  }
  ```
  The lock must stay held through the claim **and** the credit/delivery call so two approvals cannot both pass against the pre-paid state. Release pattern follows `cronbot/agent_payg.php:316-340` (`RELEASE_LOCK` at `332`); note `index.php:68-75` acquires without releasing and must not be copied for this gate. Do not use a gate helper that releases the lock before returning to the handler.
- `receipt_paid_gate($orderId, $overrideAuthorized=false)`:
  1. Caller owns the single named lock described above spanning gate + fresh recheck + atomic status UPDATE/claim + credit/delivery (`claimPaymentPaid` + `DirectPayment`, vpnbot conditional UPDATE + `DirectPaymentbot`, `admin_manual_payment_credit`, `credit_topup`, cron UPDATE + `DirectPayment`).
  2. Load fresh `Payment_report` row (`cache => false`); skip if no receipt fingerprint (gateway/manual balance rows pass through).
  3. If row already has `receipt_duplicate_of_order_id` and has no override: block (return duplicate info), **unless** this is the explicit admin override path. If override is authorized, record `receipt_duplicate_override_by/at` **only** when the row is still flagged and non-terminal, and require the guarded claim (`claimPaymentPaid`/conditional UPDATE/manual-credit/credit claim) to report rowCount success before proceeding; do not treat a lost claim as approved.
  4. If not yet flagged, run fresh lookup excluding self; if a match exists, persist flag metadata and block (even if clean at intake). A match against a newly paid row is caught even if that first submission landed after this row.
  5. Lock timeout/failure (`GET_LOCK` != 1): log and **continue fail-open** — still do the fresh read/lookup and flag check and rely on the unchanged atomic claim predicate (`claimPaymentPaid`, cron/vpnbot conditional UPDATE, manual-credit `rowCount`, `credit_topup` claim) so an already-persisted flag is never bypassed. A lock error must not bypass a persisted flag.
- Fail-open: if lookup/detection throws a DB/runtime error, log and treat as unflagged so payment is not blocked; only a persisted flag (or successful match at gate time) requires override. Detection errors never block submission; flagged rows always require explicit override at paid paths.

### 5.7 Admin notification and UX

- **Intake notification** (main card `index.php:6534-6545`, crypto `6406-6419`, vpnbot `1345-1356`):
  - Keep standard `Confirm_pay_<order>` / `reject_pay_<order>` callbacks (and existing extra buttons) unchanged.
  - If flagged, append HTML-escaped warning (new lang keys): prior order id, prior user id, prior status, match type, distance for phash, detected time. Escape all interpolated receipt/preview text in HTML (vpnbot notification currently raw at `vpnbot/Default/index.php:1343`; vpnbot reject raw at `vpnbot/Default/admin.php:190-191`). Send **prior receipt preview**:
    - prior photo: best-effort `sendphoto` using stored prior `receipt_file_id` **only with the current admin bot's token**; if the prior row belongs to another bot or `sendPhoto` fails/missing, fall back to warning metadata/text. **Never use another bot's token from `botsaz` for preview.** Catch Throwable; never block notification.
    - prior text: include prior `receipt_text_preview` escaped (`htmlspecialchars ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'`) in warning.
  - For current **text** receipt, include escaped excerpt in notification (photo keeps existing photo forward). Existing `dec_not_confirmed` display semantics unchanged.
- **Confirm gate** (main `admin.php:2178-2306`; vpnbot `admin.php:73-136`):
  - Place main gate **after** terminal/refund/status checks (`admin.php:2220-2231`) and **before** `claimPaymentPaid($order_id)` (`admin.php:2232`). Hold the named lock across gate + fresh recheck + `claimPaymentPaid` + `DirectPayment`, release in `finally`. If blocked: do not claim; answer callback alert ("possible duplicate — override required"); send warning + prior preview + inline buttons: explicit override `dup_override_<order>` and existing `reject_pay_<order>`.
  - New callback prefix `dup_override_` (must not collide with unanchored `/Confirm_pay_(\w+)/` at `admin.php:2178`). Handle `dup_override_credit_<order>` **before** generic `dup_override_<order>` (or distinct anchored regexes). Keep credit override **admin-only** even though `dup_override_` is added to `$limitedRoleCallbackPrefixes` (`admin.php:512-520`) for Seller confirm override. Override handler rechecks admin role, main-bot/bottype scope, fresh non-terminal status; records override metadata only when still flagged/non-terminal; relies on guarded claim rowCount; then executes the existing approval (`claimPaymentPaid` + `DirectPayment`) preserving static test needles (`claimPaymentPaid($order_id)`/`DirectPayment($order_id)`). Keep `dup_override_` prefix in Seller allowlist only for confirm path; don't let it authorize credit for Sellers.
  - `reject_pay_` / `reject-dec` unchanged (`admin.php:2307-2359`); reject reason still overwrites `dec_not_confirmed`; fingerprint columns stay, but excluded statuses (`reject`, `rejected`, `expire`) do not match future receipts.
  - Recommended: mark flagged rows in pending list (`admin.php:8960-8988`) and `showinfopay_` (`8995-9008`) with duplicate marker/metadata; standard buttons unchanged.
- **vpnbot confirm** (`vpnbot/Default/admin.php:73-136`, `vpnbot/update/admin.php:73-136`): identical handler region 73–190 in both copies; **patch only that region in each file — do not overwrite `update/admin.php` with Default** (files differ at `264+` and `447+`). Gate before the conditional UPDATE claim (`vpnbot/Default/admin.php:98-104`), bottype-scoped, owner checks, explicit override callback admin-only, hold lock across gate + recheck + conditional UPDATE + `DirectPaymentbot`, release in `finally`. Keep existing exact regex needle `/Confirm_pay_(\w+)/` and claim-before-`DirectPaymentbot` order to satisfy `tests/vpnbot_payment_confirm_regression.php:111-168`.
- **Manual credit** (`admin.php:4822-4861`, `4895-5008`, `admin.php:259-314`):
  - Gate at `addbalamceuser_` callback before starting flow if flagged/fresh match: warning/preview + explicit override button (e.g. `dup_override_credit_<order>`), admin-only; on override continue prompt.
  - Defense-in-depth inside `admin_manual_payment_credit()` before `UPDATE ... paid` at `admin.php:268`: if receipt row flagged or fresh recheck matches without explicit override authorization, return `['ok'=>false,'code'=>'duplicate']` without changing status; caller shows override prompt. Explicit override passes parameter and records override metadata only in guarded flow, requiring claim rowCount success; hold lock across gate + claim/credit transaction and release in `finally`.
- **`override_deposit_` / `credit_topup` missing paid path** (`admin.php:5121-5234`, `function.php:2608,2687-2692`):
  - **Call (default):** make `admin_deposit_override_recoverable()` (`admin.php:60-83`) return `false` for receipt-bearing rows (any `receipt_type`/fingerprint/duplicate metadata present), so `override_deposit_` is not offered (`admin.php:4367-4368`) and rejects them as not recoverable; route receipt-bearing topups through `Confirm_pay_` (which handles topup via `DirectPayment` → `credit_topup` at `function.php:3905`) or manual credit, both of which have duplicate gates/overrides.
  - Add defense-in-depth in `credit_topup()` before its UPDATE (`function.php:2687-2692`): extend its signature backward-compatibly with an explicit auth flag, e.g. `credit_topup(string $paymentId, bool $allowLimitOverride = false, bool $allowDuplicateOverride = false)`. Default `false`: if the row carries a persisted duplicate flag (or fresh match) and `$allowDuplicateOverride` is false, return `['ok'=>false,'code'=>'duplicate']` without crediting. `$allowDuplicateOverride=true` is accepted only from a guarded flow that already verified explicit admin override and recorded valid `receipt_duplicate_override_by/at` metadata on a non-terminal row while holding the gate lock; otherwise `credit_topup()` still returns `'duplicate'`. For topup approvals via `Confirm_pay_` (which reaches `credit_topup` through `DirectPayment` at `function.php:3905`), add an optional override pass-through on `DirectPayment`/its topup branch (e.g. `$duplicateOverrideAuthorized = false` forwarded to `credit_topup`) set true only by the guarded `dup_override_` flow; normal gateway/cron `DirectPayment`/`credit_topup` calls keep default false. Gateway topups have no fingerprints and pass unchanged; `override_deposit_` never passes duplicate override and is excluded for receipt rows by `admin_deposit_override_recoverable()`. Include tests for both `admin_deposit_override_recoverable` and `credit_topup` default/override paths.
- **Cron auto-confirm** (`cronbot/croncard.php:39-90`): before `UPDATE ... paid` at `84`, acquire lock, run gate/recheck; if flagged or current match (or override fields present), **skip** (`continue`), log warning/error (context `croncard`), leave row `waiting` for admin review. Guard conditional update with `receipt_duplicate_of_order_id IS NULL`. Hold lock across gate + recheck + UPDATE + `DirectPayment`, release in `finally`. Cron never auto-pays a duplicate-flagged row.

### 5.8 Test-window and existing-test constraints (builder notes)

- `tests/admin_deposit_settings_regression.php:176` slices the `Confirm_pay_` branch to 7000 chars. Existing branch is ~7460 chars; `paymentApproved` offset is ~6698 (~302 chars headroom). Adding gate/override code before that point will push assertions past the window; update the test slice/window **intentionally** (do not compress away validation) and keep required needles (`claimPaymentPaid($order_id)`, `DirectPayment($order_id)`, failure gates, refund/status checks).
- `tests/vpnbot_payment_confirm_regression.php:111-168` slices between exact needles `preg_match('/Confirm_pay_(\w+)/'` and `preg_match('/reject_pay_(\w+)/'`, requires exact claim predicate, `rowCount() !== 1`, `clearSelectCache` >= 2, previous status rollback, and claim-before-`DirectPaymentbot` order. Keep those invariants when adding gate/override/lock.

---

## 6. Roadmap

### Phase 1 — now (implementation plan after approval)

1. Schema + migration: `Payment_report` columns, normal indexes (including prefix `receipt_file_id`(100)), idempotent `029_receipt_duplicate_detection.php`; update `db/tables/Payment_report.php` + `db/indexes.php`; no unique fingerprint keys.
2. Dependency: pin `jenssegers/imagehash` exact `0.11.0` in `composer.json`/lock (MIT; requires `php ^8.2` + transitive `intervention/image ^3.3`); verify GD on target; wrap in internal adapter; build `lib/receipt_dedupe.php` with normalization, fingerprint capture, lookup, override/gate + lock helper, warning/preview, `ReceiptOcrAdapter` null interface/config; bounded vpnbot telegram/getFile timeouts.
3. Intake capture + text support:
   - parse photo `file_unique_id`/`file_id` in `botapi.php` and both `vpnbot/*/botapi.php`;
   - main card-to-card: guarded text + single-photo guard, prompt with `$backuser` keyboard on invalid input, capture/persist/flag, notify with warning/preview, keep `dec_not_confirmed` untouched;
   - crypto-offline: apply same guard **before** `step('home')`, claim, or `dec_not_confirmed` write; capture/flag/preview;
   - vpnbot handlers: owner/bottype/status + hasReceipt/single-photo/text guard, atomic `waiting` claim, escaped HTML previews; keep both copies consistent;
   - fail-open on network/hash/detection failures; bounded download timeout; temp cleanup; vpnbot telegram timeout.
4. Admin UX + paid gates:
   - duplicate warning + current-bot-only prior preview (metadata/text fallback) in notifications;
   - `Confirm_pay_` gate after status checks + explicit `dup_override_` second confirm; distinct anchored credit override admin-only; reject unchanged; Seller allowlist prefix; pending/showinfo marker optional;
   - manual credit gate + override; `override_deposit_`/`admin_deposit_override_recoverable` exclusion for receipt rows + `credit_topup` duplicate defense; cron duplicate skip/log under lock (never auto-pay flagged); vpnbot confirm gate/override both copies (patch 73–190 only);
   - caller-held single named lock across gate + fresh recheck + atomic claim + credit/delivery, released in finally; fail-open on lock failure but never bypass persisted flag; override metadata only when flagged/non-terminal + claim rowCount success.
5. Public API privacy: `api/payment.php:69,73` explicit safe columns or strip new receipt/duplicate columns; test it.
6. Language strings in `lang/{fa,en,ru,zh}.php` and vpnbot `text.json` for new prompts/warnings/buttons; escape all touched HTML previews.
7. Tests (builder; no tests run in this docs-only step): normalization (Persian/Arabic digits, whitespace, case, UTF-8); text guard rejects commands/raw keys/resolved menu labels/back labels/vpnbot labels/empty/no-digit; single-photo/media-group guard on card+crypto+vpnbot; exact/file-IDs/SHA-256/text hash lookup scope excludes rejected/expired, file_id bot-scoped; phash regex validation/threshold/adapter failure; no unique constraint; `dec_not_confirmed` untouched by fingerprints; fail-open exception paths; `Confirm_pay_` flagged blocks claim until `dup_override_` (main + vpnbot), credit override admin-only, manual credit duplicate code + override, `override_deposit_`/`credit_topup` blocked for receipt rows and duplicate-flagged rows, cron skips flagged/duplicate match, lock timeout fail-open doesn't bypass flag, override metadata + claim rowCount, reject unchanged; `api/payment.php` strips columns; preview fallback/current-token-only; existing test-window updates as §5.8.

### Phase 2 — calibration, tuning, monitoring

- Build anonymized, admin-approved real receipt corpus (duplicate pairs, near-duplicate screenshots/recompressions, hard negatives like same-bank templates/generic text) outside repo; measure precision/recall per match type; tune dHash threshold (starting 8/64), candidate cap/window, status scope; add bucketing if row counts grow.
- Revisit owner-correctable calls with data: digit-less text receipts (relax if false negatives), preview/file_id purge or retention policy. Monitor flag/override rates and detection errors; keep flag-only.
- **Backfill impossibility:** historical rows have no receipt images/text/fingerprints (only legacy `dec_not_confirmed` and metadata), so pre-deploy receipts cannot be fingerprinted/matched. Detection begins at deploy; existing pending rows stay unflagged/unknown; document for admins.

### Phase 3 — OCR adapter (deferred, not now)

- Implement `ReceiptOcrAdapter` using `thiagoalessio/tesseract_ocr` (MIT) + system Tesseract with `fas`+`eng`; preprocess transient bytes; extract canonical receipt data (amount, card/ref/tracking, date) and hash into reserved `receipt_ocr_hash`; config flag off by default.
- Same lookup pipeline, flag-only warning/prior preview, admin override, and paid-path gates; fail-open; gated on measured accuracy before enabling; never auto-pay.

---

## 7. Reuse check (hybrid, already approved)

| Component / need | Candidate / source | License / constraint | Decision |
|---|---|---|---|
| Exact hashing | PHP built-in `hash('sha256', …)`; Telegram `file_unique_id`/`file_id` from update | Core PHP / Telegram API | **Adopt** |
| Perceptual photo hash | `jenssegers/imagehash` **0.11.0** (Packagist verified 2026-12-15: MIT, requires `php ^8.2`, `intervention/image ^3.3`) | MIT, fits PHP 8.2; adds transitive package | **Wrap** behind internal adapter; pin exact version; isolated for swap/OCR later |
| Alternative visual hash | `intervention/imagehash` 1.0.0 | MIT but requires `php ^8.3`, conflicts platform 8.2 (`composer.json:15-17`) | Rejected |
| Alternative visual hash | Python `imagehash`/PIL sidecar | New runtime/language + process boundary; operational complexity | Rejected |
| Alternative visual hash | GPLv3 pHash implementation | License/review concern for AGPL distribution policy | Rejected |
| Future OCR | `thiagoalessio/tesseract_ocr` 2.13.0 (MIT) + Tesseract binary `fas`/`eng` | Needs system binary; accuracy unproven; Phase 3 only | **Documented future adapter**, not installed/called in Phase 1 |
| Text digit normalization | Existing `convertPersianNumbersToEnglish()` (`botapi.php:376-381`) + digit map precedent `lib/amounts.php:26-33`; wrap with whitespace/case/Arabic-Indic normalization in new service | In-repo | **Reuse** helper/pattern |
| Keyboard label map | `keyboard.php:25-39`, `130-145` (`applyKeyboardLabels` `function.php:4625`); vpnbot `text.json` `btn_keyboard`; vpnbot back label | In-repo | **Reuse** for guard; reject raw keys too |
| Telegram file download | `getFileddire()` (`botapi.php:354-358`) + URL pattern (`admin.php:8547-8553`); main timeouts `botapi.php:199-202` | In-repo | **Reuse** pattern, add timeout/try-catch/temp cleanup; add vpnbot bounded timeout |
| Lock lifecycle | `cronbot/agent_payg.php:316-340` (`GET_LOCK`/`RELEASE_LOCK` at `332`) | In-repo | **Reuse** pattern with `finally` release |
| Schema migration | `db/Schema.php` columns/indexes/migrations (`66-72,96-112,143-158,160-177`), bootstrap `db/bootstrap.php:15-17`, idempotent migration style `028_widget_oauth_state.php`, prefix index style `db/indexes.php:10-14` | In-repo | **Reuse** framework |
| Admin conventions | `Confirm_pay_`/`reject_pay_` callbacks (`admin.php:2178,2307`), Seller prefix allowlist (`512-520`), sendphoto/keyboard patterns | In-repo | **Reuse**; add non-colliding `dup_override_` prefix with credit admin-only guard |

No existing in-repo duplicate-receipt/OCR code found (`grep` over PHP/config sources; `composer.lock` has only existing endroid/phpoffice deps).

---

## 8. What is left to the builder

- Implement shared service + adapter per §5.1–§5.7; choose exact function names/file layout inside `lib/` keeping fail-open, pure normalization/visual adapter boundaries, and single lock helper.
- Pin/install `jenssegers/imagehash` 0.11.0 and update lock (implementation step only).
- Wire schema: columns in `db/tables/Payment_report.php` + indexes in `db/indexes.php` (incl. `receipt_file_id`(100)) + idempotent `029_receipt_duplicate_detection.php`; verify fresh + existing DB bootstrap.
- Wire intake (main card, crypto, both vpnbot copies with owner/bottype/status + guards + waiting claim + escaped previews), all paid gates (main confirm + override, manual credit, override_deposit/credit_topup with explicit `$allowDuplicateOverride` pass-through contract, cron, vpnbot confirm both copies), API projection in `api/payment.php`, vpnbot timeouts, language strings; add/update tests per §5.8.
- Builder-decisions left open (sensible defaults): override callback spelling (`dup_override_<order>`, `dup_override_credit_<order>`), pending/showinfo marker, threshold constant names/env override, candidate cap now vs Phase 2, navigation-label ignore vs route behavior; keep tests/needles intact or update intentionally.

---

## 9. Calls settled and remaining risks for builder review

**Owner-correctable calls (settled defaults; override if desired):**

1. **Digit-required normalized text guard** kept for Phase 1; relax in Phase 2 only if corpus shows false negatives.
2. **≤500-char text preview + Telegram `file_id`** stored on `Payment_report` with inherited row retention; revisit purge in Phase 2.
3. **Cross-bot preview**: attempt prior preview only with the current admin bot token; cross-bot failure falls back to metadata/text; never use another bot's token from `botsaz`.
4. **vpnbot waiting claim**: `Unpaid → waiting` on valid receipt; stops `cronbot/payment_expire.php:18,21` auto-expiring unreviewed vpnbot receipts (same as main waiting rows; accepted). Alternative if expiry must be preserved: include receipt-bearing `Unpaid` rows in eligible scope.
5. **`override_deposit_`/`credit_topup`**: exclude receipt-bearing rows from `admin_deposit_override_recoverable`, route through `Confirm_pay_`/manual credit, plus `credit_topup()` duplicate defense-in-depth. (Alternative: gate `override_deposit_` with explicit duplicate override; default is exclusion + defense.)

**Remaining risks / builder checks:**

- **Test windows**: `tests/admin_deposit_settings_regression.php:176` 7000-char slice (branch ~7460; ~302 chars headroom before `paymentApproved` assertion) and `tests/vpnbot_payment_confirm_regression.php:111-168` exact regex/order needles — update tests intentionally or place gate code carefully; preserve required needles.
- **vpnbot admin copies differ** at `264+` and `447+`; patch handler region `73-190` in both independently; never copy Default over update.
- **GD/network**: target host needs GD and bounded outbound `api.telegram.org` downloads; missing GD/hash failure stays fail-open with exact IDs only. Local design environment has Python only (no PHP), so no runtime PHP tests were run.
- **Performance**: pHash Hamming comparison is a bounded unindexed scan (index only filters algo/version); table volume/candidate cap to tune in Phase 2; exact lookups indexed.
- **Manual credit/Confirm_pay_ lock duration**: named lock stays held through delivery/credit call to prevent two approvals racing; keep timeout short and release in `finally`; lock failure logs and continues fail-open without bypassing persisted flags.
- **HTML escaping**: existing vpnbot preview interpolation is raw (`vpnbot/Default/index.php:1343`; `vpnbot/Default/admin.php:190-191`); escape all touched/new preview strings with `htmlspecialchars ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'`.
