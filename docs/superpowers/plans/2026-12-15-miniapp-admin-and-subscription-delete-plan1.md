# Mini App Subscription Delete + Administrator Section (Plan 1: Part A + Admin Phase 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship (Part A) user self-delete of any own subscription behind a new fail-closed `delete_service` flag with a minimal web-panel toggle, and (admin Phase 1) an administrator-only `/admin` section in the existing mini app covering stats, users, services, and pending receipts — no bot `admin.php` behavior changes.

**Architecture:** Everything extends the single existing endpoint `api/miniapp.php` (envelope `{status,msg,obj}`, bearer `user.token`, per-user `GET_LOCK`, one audit row per action). Part A adds `mini_delete_service()` cloning the shipped `mini_delete_expired()` panel-first order with tighter owner+row pinning. Admin Phase 1 clones the agent pattern: `mini_admin_context()` fresh-reads the `admin` row and passes only `rule === 'administrator'`; every `admin_*` handler runs method-check → context (403 `not_admin`) → fresh-blocked (402) → inputs/idempotency. Logic from bot branches / Token API handlers is **adapted**, never called (they use global Token + `exit`). Frontend is additive in `app-src/`: new lazy `/admin` route mirroring the agent screen, `lib/admin-actions.ts` mutations, DTO-allow-listed reads. Reuse decision (binding): build inside the existing stack, zero external code — see `docs/reuse-decisions/2026-12-15-miniapp-admin-and-subscription-delete.md`.

**Tech Stack:** PHP >= 8.2 (CI pins 8.2), MySQL/PDO, React 19 + TypeScript + Vite + Tailwind v4 (`app-src/`, node >= 20), `@tanstack/react-query`. No new dependencies, services, or schema.

**Spec:** `/root/mirzabot/docs/superpowers/specs/2026-12-15-miniapp-admin-and-subscription-delete-design.md` (724 lines, binding; executors read both this plan and the spec). Reuse memo: `/root/mirzabot/docs/reuse-decisions/2026-12-15-miniapp-admin-and-subscription-delete.md`.

## Global Constraints

- Administrator-only v1: `rule === 'administrator'` in the `admin` table (`db/tables/admin.php:5-8,21`) is the only pass; Seller/support/representatives/customers get 403 `not_admin` on every `admin_*` action and no UI (spec §B.1, §6).
- Envelope is `{status,msg,obj}` everywhere (`api/miniapp.php`); success `{status:true,msg:'Successful',obj}`; validation 422, not-found 404, not-admin 403 `not_admin`, blocked 402, conditional-delete conflict 409, panel failure 502, lock busy 429 (existing).
- `delete_service` feature flag default is **`false`** (fail-closed) in code defaults (`api/miniapp.php` `mini_feature_status`, defaults at `:2476-2485`, function starts `:2464`) and in the seed (`db/tables/setting.php:17-26`); merge order is `array_merge($defaults, $features)` (`api/miniapp.php:2486`) — defaults base, stored JSON overriding (verified in code; spec §A.4/T1).
- **Never** add any action to `MINIAPP_PUBLIC_ACTIONS` (`api/miniapp.php:13`).
- No schema changes: `delete_service` is an additive JSON key in the single `TEXT` column `setting.miniapp_features` (`db/tables/setting.php:189`); idempotency reuses `idempotency_keys` (`db/tables/idempotency_keys.php:4-10`).
- No new dependencies, services, or second admin frontend; builds stay `npm run build` → `../app-next` and `npm run build:app` → `../app` (`app-src/package.json:9-10`), both regenerated and committed, never hand-edited.
- DTO secret bans (M13): admin reads never return `user.token`, `user.token_expires_at`, raw `url_panel`/`password_panel`, `botsaz.bot_token`/`webhook_secret`, `admin.username`/`admin.password`. The main bot key (`config.php:29`) is never exposed or editable through any `admin_*` action (spec §B.3).
- Money-moving/destructive POSTs 422 on an empty idempotency key (M7); store happens only on success; no mismatch-409 (hash covers `user|action|key` only, `api/miniapp.php:946,964`).
- Settings writes (the one Part A toggle in this plan) use prepared `UPDATE … SET <col>=?` per allow-listed field, never `update()` (M14, `function.php:423-442` auto-creates columns).
- Phase 3 note (not in this plan): XLSX exports keep the 50k row cap (`panel/export.php:6` `$maxRows = 50000`) and the T2 server-built `sendDocument`-to-acting-admin delivery (spec §B.4/T2) — Plan 1 adds no export action.
- `docs/` is gitignored (`.gitignore:21`): stage plan/spec/inventory docs with `git add -f`.
- Tests are static-regression PHP files run as `php tests/<name>.php` from repo root (pattern `src()`/`between()`/`check()`, `tests/miniapp_regression.php:9-33`); frontend gate is `cd app-src && npm run typecheck`.

## Review Focus

- **RF1 — Non-admin bearer calls `admin_*` directly** (Seller, support, customer, or a guest in browser mode): reasonable expectation is 403 `not_admin` with zero data, even with a well-formed payload and valid token. Pinned by the context/dispatch tests in Task 6 and the guest-rejection list in Task 20.
- **RF2 — Blocked-admin token whose cached `$usercheck` row lags the DB:** admin revoked/blocked in another surface mid-session; expectation is 402 on the fresh `$ctx['user']` row, not permission from the stale pre-dispatch row. Pinned in Task 6 (fresh-blocked assertion in `mini_admin_context` consumers) and Task 7.
- **RF3 — Panel `msg` shapes disagree across the 12 drivers on delete retry** (numeric `404`, `User not found`, transport-error strings): expectation is proceed only on success / `not found` substring / `404` in `msg` (M4), otherwise 502 and the local row survives for retry — never a silent orphan or a false success. Pinned per-driver in Task 3; reused by Task 12 hard delete.
- **RF4 — Remove+refund double-pay race** (two admins click concurrently, or a retry after a timeout): expectation is exactly one refund — the conditional claim `UPDATE … SET Status='removebyadmin'` with `rowCount() === 1` gates the refund, and a 200 stores its idempotency response for replay. Pinned in Task 12.
- **RF5 — DTO built with `SELECT *` leaks secrets** (`token`, `password_panel`, `bot_token`) into an admin read because the endpoint is "admin-only anyway": expectation is explicit allow-list DTOs with the banned keys absent, asserted by regression. Pinned in Tasks 8 and 10 (and swept in Task 20).

---

## File Structure

| File | Responsibility in this plan |
|---|---|
| `docs/superpowers/plans/2026-12-15-miniapp-admin-branch-inventory.md` (create, Task 0) | Branch→endpoint/phase table over all 786 `admin.php` `elseif` branches + `api/*.php` actions + `panel/*.php` pages. Gate artifact for Phase 1 completion and the source Phase 2/3 plans are written from. |
| `api/miniapp.php` (modify, **single-writer serial chain**) | `delete_service` defaults + handler + dispatch; `id_invoice` in `mini_invoices` (`:231`) and `mini_service` (`:319`) payloads; M11 GET-parser keys (`:24-40`); `mini_admin_context()`; `user_info` `is_admin`/`admin_rule` (`:441`, `is_agent` at `:494`); all Phase 1 `mini_admin_*` handlers; dispatch `match` (`:4086-4125`). |
| `db/tables/setting.php` (modify) | Seed only: add `'delete_service' => false` to `$miniappFeatures` (`:17-26`). No column change (`:189` untouched). |
| `panel/settings.php` (modify, Task 4 only) | T1 toggle: `save_miniapp_features` POST handler (clone `save_automation:61`/`save_switches:91` pattern; `require_auth()` at `:4`, `csrf_check_post()`, prepared JSON `UPDATE`, `clearSelectCache('setting')` as at `:109`) + one "Mini app features" card on the automation tab. |
| `app-src/src/lib/types.ts` (modify) | `InvoiceSummary.id_invoice` (`:67-73`), `ServiceDetail.id_invoice` (`:83`), `FeatureStatus.delete_service` (`:100`, next to `delete_expired`), `UserInfo.is_admin`/`admin_rule` (`:13-23`), admin DTO types (Task 15). |
| `app-src/src/lib/service-actions.ts` (modify) | Add `deleteService(username, idInvoice)` beside `deleteExpiredService` (`:82-89`); fresh `newIdempotencyKey()` (`buying.ts:115-128`) per attempt. |
| `app-src/src/lib/queries.ts` (modify) | `useAdmin*` read hooks beside `useAgent*` (`:339-359` pattern). |
| `app-src/src/lib/admin-actions.ts` (create, Task 16) | All Phase 1 admin mutations; idempotency keys via `newIdempotencyKey()` from `buying.ts:115-128`, fresh per payload, reused only for same-request retry. |
| `app-src/src/app.tsx` (modify) | Lazy `AdminScreen` route in the `AppLayout` block (`:67-113`), mirroring `AgentScreen` lazy import (`:30`) and route (`:103-110`). Route only; bottom nav unchanged. |
| `app-src/src/screens/admin.tsx` (create, Task 17) | Tab shell + gating mirroring `agent.tsx:51-67` (session-not-ready → `SessionNotice`; loading → `ListSkeleton`; error → `ErrorState`; not-admin → `EmptyState` + `ShieldAlert`). |
| `app-src/src/components/admin/*` (create, Task 18) | Phase 1 section components: stats cards, user list/detail sheets, service list/detail sheets, receipts list + destructive confirms via existing `ConfirmSheet` (`components/service/confirm-sheet.tsx:18-56`). |
| `app-src/src/screens/service-detail.tsx` (modify) | M2 `canDelete` formula (extends `:196-201`), delete mutation beside `remove` (`:276`), `ConfirmSheet` copy variants (`:816-825` delete sheet; rotate sheet at `:804`). |
| `app-src/src/screens/home.tsx` / `account.tsx` (modify) | Admin entry cards gated `userInfo.data?.is_admin === true`, mirroring `AgentEntry` gates (`home.tsx:405`, `account.tsx:703`). |
| `app-src/src/lib/i18n.tsx` (modify) | `service.delete*` copy variants + `admin.*` keys in all dictionaries (fa/en/ru/zh/ar), beside `agent.notAgentTitle` (`:555`,`:1182`). |
| `tests/miniapp_regression.php` (extend per task) | Static-regression assertions accumulated task-by-task (M1–M5, M7, M10, M11, M13, M14 subset, T1). |
| `tests/browser_mode_regression.php` (extend, Task 20) | Add Phase 1 `admin_*` reads + `delete_service` to the authed-actions list (`:525`). |
| `app-src/tests/smoke-admin.mjs` (create, Task 21) | Mirrors `smoke-agent-console.mjs`: non-admin state, admin sections, delete confirm flow (both flags), destructive pending/disabled. `app-src/tests/smoke.mjs` delete case (`:198,646`) extended for the new flag. |
| `app/`, `app-next/` (generated, Task 21) | Regenerated by `npm run build` + `npm run build:app`; never hand-edit. |

### Sequencing (binding for dispatch)

- **`api/miniapp.php` is single-writer serial.** Tasks 1, 2 (backend half), 3, 6, 7, 8, 9, 10, 11, 12, 13, 14 all edit it: run them **one at a time, in order**; never dispatch two of them in parallel and never two subagents on this file concurrently. Each starts from the previous task's Interfaces block.
- **Parallel-safe once their inputs are frozen in this plan:** Task 0 (docs only — can run first, in parallel with nothing that writes code; it gates Phase 1 *completion*, not Phase 1 *start*, because spec §B.4 already fixes Phase 1 scope); Task 4 (`panel/settings.php` only, after Task 1 freezes the defaults key list); Task 15 frontend types/queries (DTO field lists are frozen below, so it can run parallel to backend Tasks 7–14); Task 2 frontend-types half (parallel to Task 3's backend half once `id_invoice` field name is frozen here).
- **Strictly after backend contracts:** Task 5 (needs Task 2 types + Task 3 action contract), Task 16 (needs the `admin_*` action names/payloads frozen below), Tasks 17–19 (need Tasks 15–16), Task 21 (needs everything).
- Frontend admin tasks consume backend action contracts; if a backend task's payload differs from the frozen table below, that is a plan defect — fix this plan first, do not let the frontend guess.

### Frozen Phase 1 action contracts (Tasks 6–14 produce, Tasks 15–16 consume)

Envelope `{status,msg,obj}`; GET reads via the M11-extended parser; POST mutations check method **before** `mini_admin_context()` (spec §B.1 order). All ids are validated scalars (`mini_scalar_int`/`mini_scalar_str`, `api/miniapp.php:212,218`).

| Action | Method | Payload (scalars) | `obj` on success |
|---|---|---|---|
| `delete_service` (Part A) | POST | `username`, `id_invoice` (scalar-string token), `idempotency_key` | `{panel_removed: bool}` |
| `admin_stats_overview` | GET | — | `{users:int, orders:int, revenue:int, pending_receipts:int, services_active:int}` |
| `admin_users_list` | GET | `q?`, `page`, `limit`, lookups: `phone?`, `uuid?`, `target_user_id?` | `{items:[AdminUserSummary], total, page, pages}` |
| `admin_user_detail` | GET | `target_user_id` | `AdminUserDetail` |
| `admin_user_payments` | GET | `target_user_id`, `page`, `limit` | `{items:[AdminReceiptSummary], total, page, pages}` |
| `admin_user_balance_log` | GET | `target_user_id`, `page`, `limit` | `{items:[{time, amount, before, after, source, reason, actor_id, ref_id}], total, page, pages}` |
| `admin_user_balance_adjust` | POST | `target_user_id`, `direction:'add'\|'deduct'\|'zero'`, `amount` (>0; ignored for `zero`), `reason?`, `idempotency_key` | `{balance:int}` |
| `admin_balance_manual_credit` | POST | `target_user_id`, `amount` (>0), `reason` (required, ≤255), `idempotency_key` | `{balance:int, ref:string}` |
| `admin_user_block` | POST | `target_user_id`, `block:bool`, `idempotency_key` | `{user_status:string}` |
| `admin_user_verify` | POST | `target_user_id`, `verified:bool`, `idempotency_key` | `{number:string}` |
| `admin_user_confirm_phone` | POST | `target_user_id`, `idempotency_key` | `{number:string}` |
| `admin_user_affiliates_remove` | POST | `target_user_id`, `idempotency_key` | `{affiliatescount:int}` |
| `admin_user_location_limit` | POST | `target_user_id`, `limit:int` (>=0, column per Task 0 bot branch), `idempotency_key` | `{limit:int}` |
| `admin_user_hide_panel` | POST | `target_user_id`, `hidden:bool`, `idempotency_key` | `{hidden:bool}` |
| `admin_user_send_message` | POST | `target_user_id`, `text` (≤4096), `idempotency_key` | `{sent:true}` |
| `admin_services_list` | GET | `q?`, `status?`, `page`, `limit` | `{items:[AdminServiceSummary], total, page, pages}` |
| `admin_service_detail` | GET | `id_invoice` | `AdminServiceDetail` |
| `admin_service_extend` | POST | `id_invoice`, `volume_gb:int>=0`, `days:int>=0` (at least one >0), `idempotency_key` | `{id_invoice, status}` |
| `admin_service_disable` | POST | `id_invoice`, `disabled:bool`, `idempotency_key` | `{status}` |
| `admin_service_remove` | POST | `id_invoice`, `idempotency_key` | `{status:'removebyadmin'}` |
| `admin_service_remove_refund` | POST | `id_invoice`, `idempotency_key` | `{status:'removebyadmin', refunded:int}` |
| `admin_service_hard_delete` | POST | `id_invoice`, `idempotency_key` | `{deleted:true}` |
| `admin_remove_requests` | GET | `page`, `limit` | `{items:[…], total, page, pages}` (item shape fixed by Task 0 bot branch) |
| `admin_remove_request_decide` | POST | `id_invoice`, `decision:'approve'\|'reject'`, `refund:bool`, `idempotency_key` | `{status}` |
| `admin_receipts_list` | GET | `page`, `limit` | `{items:[AdminReceiptSummary], total, page, pages}` (waiting only) |
| `admin_receipt_confirm` | POST | `receipt_id` (= `id_order`), `idempotency_key` | `{delivered:bool}` |
| `admin_receipt_reject` | POST | `receipt_id`, `reason?`, `idempotency_key` | `{status:'reject'}` |
| `admin_receipt_override` | POST | `receipt_id`, `amount` (>0), `reason` (required ≤255), `idempotency_key` | `{delivered:bool}` |

**DTO allow-lists (M13, frozen — Task 8/10 executors verify each column exists in `db/tables/<table>.php` before emitting it; a column that does not exist is dropped from the DTO and the drop is recorded in the task report, never guessed):**

- `AdminUserSummary`: `id` (string), `username`, `balance` (user.Balance), `agent`, `user_status` (User_Status), `phone` (display `number`, sentinels passed through), `register` (int). Never `token`/`token_expires_at`.
- `AdminUserDetail`: summary + `affiliatescount`, `code_invitation` omitted, + the Task-0-verified fields for location-limit and hide-panel state (`null` if that bot field is a derived/panel value, recorded in Task 0).
- `AdminServiceSummary`: `id_invoice`, `username`, `id_user`, `status` (invoice.Status), `location` (Service_location), `product` (name_product), `price` (price_product), `time_sell`, `note`.
- `AdminServiceDetail`: summary + `volume` (Volume), `service_time` (Service_time), `bottype` omitted (bot token material — §B.3 inventory treats `bottype` as routing, never emitted).
- `AdminReceiptSummary`: `id_order`, `id_user`, `price`, `status` (payment_Status), `method` (Payment_Method), `time`, `id_invoice`.

### Phase 2/3 outline (detail plans written after Task 0 — NOT in this plan)

Phase 2 and Phase 3 get their **own plans**, written after the Task 0 inventory, from spec §B.4 + the inventory table. Summary only (spec §B.4 is binding):

- **Phase 2:** manual balance settings (`admin_deposit_settings_*`), forced-join/report channels, admin accounts CRUD with self-demotion/last-administrator guardrails, `admin_settings_*` per-group settings (incl. `delete_service` miniapp editing of the same JSON key), broadcast/smart messaging, support replies + departments, articles/bot-texts/app-buttons, products/categories/giftcodes/discounts CRUD, mass balance, shop/card settings, import requests, gateways list/toggle + non-credential ranges, agents, manual configs/orders, panels non-secret fields (`admin_panels_*`, `admin_panel_health`).
- **Phase 3:** gateway + panel credentials (§B.3 `configured/hint`, `clear_<field>` wins, mask-prefixed value → 422), nodes, cron (`admin_cron_fix` = exactly `activecron()`, A3), bot optimize, keyboard editor, XLSX exports (T2, 50k cap), panel-migrate (A8/M9, 20-row batches).
- No Phase 1 contract changes in Phase 2/3 (spec §B.4): later phases only add actions/screens behind the same `mini_admin_context()` gate.

### Anchor verification notes (this plan vs spec citations)

Verified by reading the code on 2026-12-15; corrections applied where the spec drifted:

- `mini_feature_status` defaults verified at `api/miniapp.php:2476-2485`, merge `array_merge($defaults, $features)` at `:2486` — spec §A.1/A.4 correct as amended.
- Withdraw semantics: spec M15 says "bot withdraw branch"; the actual current helpers are `admin_manual_balance_deduct()` (`admin.php:221`) over `deductBalance()` (`function.php:2124`), and credit is `admin_manual_balance_add()` (`admin.php:176`) over positive-only `addBalance()` (`function.php:2136-2142`). Tasks 9–10 cite these exact helpers.
- Receipt flow has moved since the spec's M6 list was written: the current root `Confirm_pay_` branch (`admin.php:2420-2585`) now also calls `receipt_paid_gate($order_id, false, '')` (`:2476`, from `lib/receipt_dedupe.php`) inside the lock, and the duplicate override credited path is `dup_override_credit_` (`admin.php:2202`) feeding the `addbalancemanual` step. Task 14 clones the **current** branch including the gate; the spec's M6 elements (lock, claim, `DirectPayment`, hold-for-review, main-bot predicate at `admin.php:51-54`, cashback only on delivered-ok at `:2565-2571`) are all still present and verified.
- `service-detail.tsx` delete `ConfirmSheet` is at `:816-825` (rotate sheet at `:804`); spec §A.3 range stands.
- `tests/browser_mode_regression.php:525` authed list verified; `app.tsx` lazy `AgentScreen` at `:30`, route at `:103-110` verified; `admin.php` has exactly 786 `elseif` occurrences (counted) — Task 0's denominator.

---

### Task 0: Admin branch inventory (gate artifact)

**Files:**
- Create: `docs/superpowers/plans/2026-12-15-miniapp-admin-branch-inventory.md`
- Read-only sources: `admin.php`, `api/*.php`, `panel/*.php`, `index.php` (only to classify `removebyuser` at `:1272` as out-of-scope), spec §B.4.

**Interfaces:**
- Consumes: spec §B.4 inventory table; `grep -c elseif admin.php` = 786 (verified).
- Produces: inventory table with columns `source file:line | bot branch/action | miniapp endpoint (or `out-of-scope:<reason>`) | phase (1/2/3) | notes`. Phase 1 tasks below consume rows for their domains; Phase 2/3 plans are written from this table later.

- [ ] **Step 1: Enumerate every branch**
  Run `grep -n "elseif" admin.php` (786 lines), list every action in `api/*.php` (`grep -n "\\$action\\|case '\\|actions" api/*.php` per file), and every page/POST action in `panel/*.php`. One inventory row per branch/action/page — no grouping that hides a branch.
- [ ] **Step 2: Classify each row**
  Map to the frozen Phase 1 contracts above, a named Phase 2/3 action from spec §B.4, or `out-of-scope:<reason>` (e.g. bot-only conversation steps that are not admin surface, `index.php` user flows). Known additions from spec M15 must appear explicitly: `sendmessageuser_` (`admin.php:1814`), phone/receipt/UUID lookups, per-panel user inspection, per-user test/config resets, affiliate payout/commission settings, `botsaz` sub-bot/settlement controls, zero-balance branch, remove-requests approve/reject branch (record its id field and storage), location-limit and hide-panel columns/behavior.
- [ ] **Step 3: Verify counts and gate**
  Row count for `admin.php` = 786 exactly; every row has an endpoint or an explicit out-of-scope reason and a phase. An unclassified branch blocks Phase 1 completion (spec M15). Record the two §11 minor builder choices as decided rows: export filter set (from `panel/export.php` kinds) and panel-migrate action names (Phase 3, mirrored 1:1 from `panel/panel_migrate.php` operations).
- [ ] **Step 4: Commit (docs are gitignored)**
  `git add -f docs/superpowers/plans/2026-12-15-miniapp-admin-branch-inventory.md && git commit -m "docs: admin branch inventory for miniapp admin phases"`

> Phase 2/3 bite-sized tasks are **not** written in this plan (see outline above). They are drafted after this inventory lands, referencing its rows.

---

### Task 1: `delete_service` flag defaults + seed (fail-closed)

**Files:**
- Modify: `api/miniapp.php:2476-2485` (defaults inside `mini_feature_status`, function at `:2464`)
- Modify: `db/tables/setting.php:17-26` (`$miniappFeatures` seed)
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: existing `array_merge($defaults, $features)` at `api/miniapp.php:2486`.
- Produces: `mini_feature_status` exposes `delete_service: bool` (default `false`); seed contains `'delete_service' => false`.

- [ ] **Step 1: Write the failing test** — add to `tests/miniapp_regression.php`:
  `check('delete_service default false fail-closed', strpos(between($miniapp,'function mini_feature_status','function mini_ticket_status'), "'delete_service' => false") !== false);`
  `check('delete_service merge order defaults-base', strpos($miniapp, 'array_merge($defaults, $features)') !== false);`
  `check('delete_service seed false', strpos(src($root.'/db/tables/setting.php'), "'delete_service' => false") !== false);`
- [ ] **Step 2: Run it, expect fail**
  Run: `php tests/miniapp_regression.php`
  Expected: new checks `[FAIL]`, exit 1.
- [ ] **Step 3: Implement**
  Add `'delete_service' => false` to the defaults array in `mini_feature_status` and to `$miniappFeatures` in `db/tables/setting.php`. Nothing else: no schema change, `delete_expired` default untouched.
- [ ] **Step 4: Run it, expect pass**
  Run: `php tests/miniapp_regression.php && php -l api/miniapp.php && php -l db/tables/setting.php`
  Expected: all `[PASS]`, exit 0.
- [ ] **Step 5: Commit**
  `git add api/miniapp.php db/tables/setting.php tests/miniapp_regression.php && git commit -m "feat(miniapp): add fail-closed delete_service feature default"`

---

### Task 2: `id_invoice` in payloads + types (M3)

**Files:**
- Modify: `api/miniapp.php` — `mini_invoices` (`:231`, SELECT at `:269`, row builder `:297-303`), `mini_service` (`:319`, its `obj` payload)
- Modify: `app-src/src/lib/types.ts` — `InvoiceSummary` (`:67-73`), `ServiceDetail` (`:83`), `FeatureStatus` (`:100`)
- Test: `tests/miniapp_regression.php` (extend); frontend typecheck

**Interfaces:**
- Consumes: Task 1 (`FeatureStatus.delete_service` next to `delete_expired`).
- Produces: `mini_invoices` rows carry `id_invoice`; `mini_service` `obj` carries `id_invoice`; TS `InvoiceSummary.id_invoice: string`, `ServiceDetail.id_invoice: string`, `FeatureStatus.delete_service: boolean`.

- [ ] **Step 1: Write the failing tests**
  PHP: assert the `mini_invoices` SELECT string contains `id_invoice`, the row builder emits `'id_invoice' =>`, and the `mini_service` payload emits `id_invoice` (source-slice via `between($miniapp,'function mini_invoices','function mini_service')` and `between(...'function mini_service','function mini_services'...)`).
  TS: typecheck must fail first because `service-detail.tsx` (Task 5) is not yet consuming them — instead pin with a grep-style regression check: `check('InvoiceSummary id_invoice', strpos($types, 'id_invoice') !== false)` on `app-src/src/lib/types.ts` (the regression already reads frontend sources; confirm the pattern by an existing `types.ts` check in the file before adding).
- [ ] **Step 2: Run, expect fail**
  Run: `php tests/miniapp_regression.php`
  Expected: new checks `[FAIL]`.
- [ ] **Step 3: Implement**
  Add `id_invoice` to the `mini_invoices` SELECT column list and `'id_invoice' => $invoice['id_invoice']` to each row; add `id_invoice` to the `mini_service` success payload from the fetched invoice row (`SELECT *` at `:334` already loads it — payload field only). TS: add the three fields above. Types are strings (existing rows emit strings; `mini_service` invoice values are DB strings).
- [ ] **Step 4: Run, expect pass**
  Run: `php tests/miniapp_regression.php && cd app-src && npm run typecheck`
  Expected: `[PASS]` × all; `tsc --noEmit` exit 0.
- [ ] **Step 5: Commit**
  `git add api/miniapp.php app-src/src/lib/types.ts tests/miniapp_regression.php && git commit -m "feat(miniapp): expose id_invoice in invoice and service payloads"`

---

### Task 3: `delete_service` backend action (Part A core)

**Files:**
- Modify: `api/miniapp.php` — new `mini_delete_service(array $data, string $method): void` beside `mini_delete_expired` (`:2398-2430`), dispatch `match` (`:4086-4125`)
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: `mini_owns_service(string $user_id, string $username): ?array` (`:1612-1621`); token-owner `$data['user_id']` (`:112`); `mini_scalar_str/int` (`:212,218`); `mini_idempotency_claim/store` (`:941,959`); defaults from Task 1; `ManagePanel::RemoveUser` (`panels.php:125`); `bustPanelDataCache`.
- Produces: action `delete_service` (POST-only, **not** in `MINIAPP_PUBLIC_ACTIONS`): `{status:true,msg:'Successful',obj:{panel_removed:bool}}`; errors: empty key 422, flag off 403 `feature_disabled`, mismatch/not-owned 404, `unpaid` 422, panel failure 502 `{panel_removed:false}`, `rowCount()!==1` 409.

- [ ] **Step 1: Write the failing tests** (all source assertions in `tests/miniapp_regression.php`, slice = `between($miniapp,'function mini_delete_service','function mini_change_link')`):
  - dispatch: `'delete_service' => mini_delete_service` present in `match`; `delete_service` absent from the `MINIAPP_PUBLIC_ACTIONS` line (`:13` slice between `const MINIAPP_PUBLIC_ACTIONS` and `];`).
  - method-first POST check; empty-key 422 (`mini_idempotency_key` result `=== ''` → 422 before claim); claim before work, `mini_idempotency_store($pdo,` only on the success path before final `echo` (reuse the file's `stores_before_echo` helper pattern on the slice).
  - flag enforcement: slice reads the same defaults/merge or `$setting['miniapp_features']` and returns 403 when `delete_service` is false.
  - M1: normalized status `strtolower(trim(...))`; `unpaid` → 422; no other status rejected (assert the only status comparisons in the slice are the `unpaid` and `removeby*` unreachable-via-`mini_owns_service` cases).
  - M5: `$ManagePanel->RemoveUser(` called unconditionally before any `DELETE` (position assert), including for Manualsale (`panels/Drivers/Manualsale.php:52-62` `remove()` exists — assert file contains `function remove`).
  - M4 proceed predicate present verbatim in substance: success branch OR `stripos(...'not found'...)` OR `stripos(...'404'...)`; else 502 with `obj:{panel_removed:false}` and no `DELETE` before it (position asserts).
  - Conditional delete pinned: `DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?` present; `rowCount() !== 1` → 409 present; `bustPanelDataCache` after delete.
  - **Per-driver msg shapes (spec §9/M4):** for each of the 12 `panels/Drivers/*.php` files (Hiddify, Ibsng, Manualsale, Marzban, Marzneshin, Mikrotik, MirzaAgent, Nexora, Rebeca, WGDashboard, WGMate, XuiSingle), assert its `remove()` success return and its not-found/404 `msg` shape satisfy one of the three proceed conditions (string-shape assertions on each driver source + the `Marzban.php:177-181` numeric-status-as-`msg` case asserted explicitly). A driver whose failure `msg` accidentally contains `not found`/`404` as substring of another word is recorded in the test comment and the predicate still only proceeds — test pins predicate, not driver intentions.
- [ ] **Step 2: Run, expect fail**
  Run: `php tests/miniapp_regression.php`
  Expected: new `[FAIL]` checks (handler does not exist yet).
- [ ] **Step 3: Implement `mini_delete_service(array $data, string $method): void`** — decisive order and values only (clone `mini_delete_expired:2398-2430`, tightened):
  1. `POST` only. 2. Idempotency key via `mini_idempotency_key($data)`; `''` → **422**. Claim via `mini_idempotency_claim($pdo,(string)$data['user_id'],'delete_service',$key)`; replay → echo stored response, return. 3. Flag: decode `setting.miniapp_features` with the Task 1 defaults merge; `delete_service !== true` → **403** `feature_disabled` (decisive value fixed by this plan — the spec fixes the fail-closed default, not this code; the `delete_expired` path and its expired-only eligibility are unaffected when the flag is off, and the frontend hides the button, so this is defense-in-depth). 4. `username = mini_scalar_str`, `id_invoice = trim(mini_scalar_str(...))` (scalar-string token; `''` else 404). `$invoice = mini_owns_service((string)$data['user_id'],$username)`; require `(string)$invoice['id_invoice'] === $idInvoice` else **404** (triple pin: `id_invoice` + token `id_user` + `username`). 5. `$norm = strtolower(trim((string)($invoice['Status'] ?? '')))`; `$norm === 'unpaid'` → **422**, row kept; `removebyuser`/`removebyadmin` unreachable (excluded at `:1615`) → 404 already handled. 6. Cheap live-row check (A2): re-`SELECT` by `id_invoice` exists before panel step (no FK-failure branch — none can occur, spec §A.1/A2 verified against migrations 013/018). 7. Always `$res = $ManagePanel->RemoveUser($panelName,$username)` (M5, no type skip). Proceed iff success (`!empty($res['status']) && $res['status']!=='Unsuccessful' && $res['status']!==false`, as `:2418`) **or** `stripos((string)($res['msg']??''),'not found')!==false` **or** `stripos((string)($res['msg']??''),'404')!==false` (M4). Else **502** `{panel_removed:false}`, row kept. 8. `DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?` with token user id; `rowCount() !== 1` → **409**. 9. `bustPanelDataCache($panelName,$username)`; store idempotency response; echo `{status:true,msg:'Successful',obj:{panel_removed:$removedPanel}}` (replay-safe on retry: panel step returns not-found, step 8 completes — spec §A.1). Audit comes from the existing per-action row (`:144-148`); no payload logging.
  Register `'delete_service' => mini_delete_service($data, $method),` in the dispatch `match`. Do **not** touch `MINIAPP_PUBLIC_ACTIONS`, `mini_delete_expired`, or the blocked-user pre-dispatch 402 (`:126-133` — blocked users cannot delete in v1, spec §A.2).
- [ ] **Step 4: Run, expect pass**
  Run: `php tests/miniapp_regression.php && php -l api/miniapp.php`
  Expected: all `[PASS]` including per-driver shapes.
- [ ] **Step 5: Commit**
  `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): add delete_service action with panel-first conditional delete"`

---

### Task 4: Panel toggle for `miniapp_features` (T1, `panel/settings.php` only)

**Files:**
- Modify: `panel/settings.php` — new `save_miniapp_features` handler at top beside `save_automation` (`:61-89`) / `save_switches` (`:91-121`), new automation-tab card beside the Runtime-switches/Bot-protection cards
- Test: `tests/miniapp_regression.php` (extend, T1 slice)

**Interfaces:**
- Consumes: Task 1 defaults key list (`toggle_service`, `edit_note`, `report_issue`, `delete_expired`, `change_link`, `ticket_status`, `channel_check`, `usertest`, `delete_service`); `require_auth()` (`panel/settings.php:4`), `csrf_check_post()`, `clearSelectCache('setting')` (pattern `:109`).
- Produces: form POST `action=save_miniapp_features` → redirect `settings.php?tab=automation`; writes prepared `UPDATE setting SET miniapp_features = ?`, preserving unknown JSON keys.

- [ ] **Step 1: Write the failing test** — slice `panel/settings.php` between `save_miniapp_features` and the next handler; assert: `csrf_check_post()` present, `require_auth` file guard present, key loop over the 9 allow-listed keys (assert each key name appears in the handler slice), decode-invalid→`[]`, `isset($_POST[key])` per key, prepared `UPDATE setting SET miniapp_features = ?` (and **no** `update("setting", "miniapp_features"`), `clearSelectCache('setting')`, redirect to `settings.php?tab=automation`.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php` → T1 checks `[FAIL]`.
- [ ] **Step 3: Implement** — handler mirrors `save_switches`: `csrf_check_post()`, read current `setting.miniapp_features` (near the other automation reads; invalid JSON → `[]`), for each allow-listed key set `$features[$key] = isset($_POST[$key])`, preserve every non-listed key byte-for-byte in structure, store via prepared `UPDATE setting SET miniapp_features = ?` inside try/catch with `flash('success'|'error', …)`, `clearSelectCache('setting')`, redirect. Card: one checkbox per key looped over the same allow-list; checked state from `array_merge($defaults, $storedJson)` (defaults base, stored overriding — same order as `api/miniapp.php:2486`, spec §A.4), plain-English in-file labels, no language file touched. No other file changes (bot `admin.php` toggle engine untouched, spec §A.4 rationale).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l panel/settings.php`.
- [ ] **Step 5: Commit** — `git add panel/settings.php tests/miniapp_regression.php && git commit -m "feat(panel): add miniapp feature toggles card with delete_service switch"`

---

### Task 5: Frontend delete flow (`service-actions` + `service-detail` + i18n)

**Files:**
- Modify: `app-src/src/lib/service-actions.ts` (`deleteExpiredService` at `:82-89` — add beside it, keep it)
- Modify: `app-src/src/screens/service-detail.tsx` (`canDelete` `:196-201`, `remove` mutation `:276`, delete sheet `:816-825`)
- Modify: `app-src/src/lib/i18n.tsx` (`service.delete*` keys, all five dictionaries)
- Test: `tests/miniapp_regression.php` (M2 verbatim assertion); `cd app-src && npm run typecheck`

**Interfaces:**
- Consumes: Task 2 (`InvoiceSummary.id_invoice`, `ServiceDetail.id_invoice`, `FeatureStatus.delete_service`); Task 3 action contract (`delete_service`, POST `{username, id_invoice, idempotency_key}` → `{panel_removed}`; errors 409/422/502/403); `newIdempotencyKey()` (`buying.ts:115-128`); `ConfirmSheet` (`components/service/confirm-sheet.tsx:18-56`); existing `remove` mutation success path (toast + `clearCachedSubscription` + invalidate `['invoices']` + navigate `/services`).
- Produces: `deleteService(username: unknown, idInvoice: unknown): Promise<DeleteExpiredResult>`; M2 `canDelete`; two copy variants (active vs expired).

- [ ] **Step 1: Write the failing tests**
  - PHP regression: assert `service-detail.tsx` contains the M2 formula substance verbatim: a `delete_service===true` clause combined with an allowlist check on normalized `invoiceStatus || panelStatus`, OR-ed with the unchanged second clause `delete_expired!==false && (invoice ? invoiceAllowsDelete : panelAllowsDelete)` (assert both substrings and the `||` join; pin today's `invoiceAllowsDelete`/`panelAllowsDelete` definitions unchanged).
  - Assert `service-actions.ts` contains `export async function deleteService`, `'delete_service'`, and `newIdempotencyKey()`; assert `deleteExpiredService` still present.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php` → new `[FAIL]`; `cd app-src && npm run typecheck` → fails on missing export if referenced first (write the TS test reference by wiring `service-detail` in Step 3 only; typecheck red is expected after the regression check is added and before implementation because the regression greps source, so run regression first).
- [ ] **Step 3: Implement**
  - `service-actions.ts`: `deleteService` coerces `username` via `requireUsername` and `idInvoice` to a scalar-string token (trimmed, non-empty, ≤200 chars → throw `ApiError` before any request, mirroring `requireUsername` guard style; legacy safe-integer numbers pass as `String(n)`), POSTs `{username, id_invoice, idempotency_key: newIdempotencyKey()}` — fresh key per call (M7); retry reuses only the same call's key by the mutation layer re-invoking with a stored key variable (keep per-attempt key in the mutation closure, regenerate on each new open of the sheet).
  - `service-detail.tsx`: client `allowlist(status)` mirrors M1 on `strtolower`-equivalent normalized `invoiceStatus || panelStatus` (everything except `unpaid`, `removebyuser`, `removebyadmin`; empty status allowed). `canDelete = (features.data?.delete_service === true && allowlist(...)) || (features.data?.delete_expired !== false && (invoice ? invoiceAllowsDelete : panelAllowsDelete))` — **exact M2**. The new-flag path uses `deleteService(username, invoice?.id_invoice ?? detail.id_invoice)`; the expired-only path keeps `deleteExpiredService`. Two `ConfirmSheet` variants share the component (props exactly as today: `title`, `description`, `confirmLabel`, `pending`, `destructive`, `onConfirm`, `onClose` — no fork, no new props): active copy states *permanent / remaining days lost / no refund / disappears from order history*, `destructive`, confirm label "Delete permanently"; expired copy keeps current wording. On 502/409/422: existing `showError`, sheet stays usable for retry (do not close on error — current expired path closes via `setDeleteOpen(false)` in `onError` at the existing mutation; the new-flag mutation keeps the sheet open on error per spec §A.3). Success mirrors existing `remove.onSuccess`.
  - i18n: add the new keys (e.g. `service.deleteTitleActive`, `service.deleteWarningActive`, `service.deleteConfirmActive`) to fa/en/ru/zh/ar dictionaries with the permanent/lost/no-refund/history wording (en values are the spec sketch §A.3 verbatim in substance).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && cd app-src && npm run typecheck`.
- [ ] **Step 5: Commit** — `git add app-src/src/lib/service-actions.ts app-src/src/screens/service-detail.tsx app-src/src/lib/i18n.tsx tests/miniapp_regression.php && git commit -m "feat(miniapp): user delete flow for any own subscription behind delete_service flag"`

---

### Task 6: Admin foundation — `mini_admin_context`, GET parser (M11), `user_info` flags

**Files:**
- Modify: `api/miniapp.php` — GET parser (`:24-40`), `mini_user_info` (`:441`, `is_agent` at `:494`), new `mini_admin_context()` beside `mini_agent_context` (`:3302-3322`)
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: agent fresh-read pattern (`api/miniapp.php:3306-3310`); `admin` table (`db/tables/admin.php:5-8`).
- Produces: `mini_admin_context(): ?array` returning `['user'=>…,'admin'=>…]` only when the token owner's fresh `admin` row has `rule === 'administrator'`; `user_info.obj.is_admin: bool`, `obj.admin_rule: string|null`; GET parser keys `target_user_id:int, id_invoice:string, receipt_id:string, id_admin:int, panel_name:string, gateway_name:string, lang:string, phone:string, uuid:string` (guarded like siblings: `is_numeric`→int, `is_string`→string, scalar-token keys `id_invoice`/`receipt_id`→string). **No dispatch registration in this task** — actions register in their own tasks; this task's regression asserts the public-list/dispatch invariants for the pattern.

- [ ] **Step 1: Write the failing tests** (slices: `between($miniapp,'function mini_admin_context','function mini_agent_overview'…)`, adjusted to actual neighbours at edit time):
  - `mini_admin_context` exists; reads `select('user', …, ['cache' => false])` keyed by token owner; reads `select('admin', … 'id_admin' …, ['cache' => false])`; compares `(string)($admin['rule'] ?? '') !== 'administrator'` → `null`; never assigns `$usercheck`.
  - `mini_user_info` performs its **own** admin select with `cache=>false` (assert the select is inside the `mini_user_info` slice, and `mini_admin_context(` does **not** appear in that slice); emits `'is_admin' =>` and `'admin_rule' =>`.
  - GET parser: each M11 key name appears in the `:24-40` region with its guard.
  - Invariants: `MINIAPP_PUBLIC_ACTIONS` line contains no `admin_` substring; dispatch `match` region contains no `admin_` yet (this task) — later tasks flip this to presence per action (Task 7 onward assert their own presence; Task 20 sweeps all).
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** `mini_admin_context()` exactly per spec §B.1 code block (clone `:3306-3310` fresh user read + fresh admin read; null on empty token id, non-array rows, or rule mismatch). Handler order for all later admin handlers is frozen: (1) method check, (2) `$ctx = mini_admin_context(); if (!$ctx) { http_response_code(403); echo {status:false,msg:'not_admin',obj:[]}; return; }`, (3) fresh-blocked on `$ctx['user']` → 402, (4) idempotency/inputs. `mini_user_info`: own fresh admin select by token user id; `is_admin = $adminRow && rule==='administrator'`, `admin_rule = is_array ? (string)rule : null`. Extend the GET parser array with the nine M11 keys.
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): mini_admin_context gate, user_info admin flags, extended GET parser"`

---

### Task 7: `admin_stats_overview` (first admin action, proves the gate)

**Files:**
- Modify: `api/miniapp.php` — new `mini_admin_stats_overview(array $data, string $method): void` + dispatch registration
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: Task 6 gate order (GET method → context 403 → fresh-blocked 402).
- Produces: GET `admin_stats_overview` → `{users, orders, revenue, pending_receipts, services_active}` (ints). Registered in `match`, absent from `MINIAPP_PUBLIC_ACTIONS`.

- [ ] **Step 1: Write the failing test** — slice asserts: handler exists, method check precedes `mini_admin_context()` (position), 403 `not_admin` block, fresh-blocked 402 on `$ctx['user']`, dispatch contains `'admin_stats_overview' => mini_admin_stats_overview`, public list still has no `admin_`.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — GET only; gate order as frozen; counts: `users = COUNT(*) user`, `orders = COUNT(*) invoice`, `revenue = COALESCE(SUM(price),0) Payment_report WHERE payment_Status='paid'`, `pending_receipts = COUNT(*) Payment_report WHERE payment_Status='waiting'`, `services_active = COUNT(*) invoice WHERE Status='active'` (values cast `int`). Envelope success.
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin_stats_overview behind mini_admin_context"`

---

### Task 8: Admin users reads — list/detail/payments/balance-log + lookups (M13 DTOs)

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_users_list`, `mini_admin_user_detail`, `mini_admin_user_payments`, `mini_admin_user_balance_log` + DTO builders + dispatch
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: Task 6 gate + M11 keys (`q`, `page`, `limit`, `target_user_id`, `phone`, `uuid`).
- Produces: the four GET actions with frozen DTOs above; list supports `q` (username/id substring), `phone` exact, `uuid` exact lookups folded into list (spec §B.4 completeness row) and `target_user_id` direct single-user result; detail lookup by `target_user_id` (receipt-id lookup folds into `admin_receipts_list`/`admin_user_payments` per Task 0 row — record the mapping in the inventory if the bot branch differs).

- [ ] **Step 1: Write the failing tests**
  - Each handler: gate order asserts as Task 7; dispatch registered; not in public list.
  - **DTO secret absence (RF5):** the DTO-builder slices (asserted by function name) contain no `'token'`, `token_expires_at`, `url_panel`, `password_panel`, `bot_token`, `webhook_secret` keys and no `SELECT *` feeding the response directly (builders map explicit fields). Builders named `mini_admin_user_summary(array $row): array` / `mini_admin_user_detail_dto(...)` so later tasks reuse them.
  - Paging: `page`/`limit` clamped (limit ≤ 50), `total`/`pages` in `obj`.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — explicit-column SELECTs; map rows through the DTO builders with exactly the frozen fields (verify columns against `db/tables/user.php` first; drop-and-record per File Structure note). Balance log reads the same store `log_balance_change` writes (`function.php:2814`) — Task 0 confirms the table/columns; if it is `Balance_log`-style rows, map them to the frozen item shape. Each money-affecting read is GET (no idempotency).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin user reads with DTO allow-lists"`

---

### Task 9: Admin user balance ops — adjust (add/deduct/zero) + manual credit

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_user_balance_adjust`, `mini_admin_balance_manual_credit` + dispatch
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: Task 6/8 gate + DTO existence check; helpers `addBalance($userId,$amount)` (`function.php:2136`, positive-only), `deductBalance($user,$amount): bool` (`function.php:2124`), `admin_manual_balance_add(string $targetId,int $amount,string $reason,string $actorId): array` (`admin.php:176`), `admin_manual_balance_deduct(...)` (`admin.php:221`), `log_balance_change(...)` (`function.php:2814`); M7 idempotency helpers.
- Produces: POST `admin_user_balance_adjust` `{target_user_id, direction, amount, reason?, idempotency_key}` → `{balance}`; POST `admin_balance_manual_credit` `{target_user_id, amount, reason, idempotency_key}` → `{balance, ref}`. Both 422 on empty key; store-on-success only.

- [ ] **Step 1: Write the failing tests**
  - Gate order + dispatch + not-public asserts (pattern as Task 7).
  - M7: empty-key → 422 present in both slices **before** any balance write; `mini_idempotency_store` only on success path (helper pattern); claim-replay returns stored response.
  - Withdraw correctness: slice contains `admin_manual_balance_deduct(` for `direction==='deduct'` and does **not** call `addBalance(` with a negative/computed-negative amount (assert no `addBalance(` in the deduct branch slice, and `addBalance` positive-only remains untouched in `function.php`).
  - Manual credit: slice calls `admin_manual_balance_add(` (which inserts the `Payment_report` 'add balance by admin' row + `log_balance_change`, `admin.php:176-210`) and requires non-empty `reason` → 422 otherwise.
  - Zero: `direction==='zero'` path computes delta from fresh balance and logs via `log_balance_change` (assert both present in slice); target-not-found → 404.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — validate `target_user_id` positive int, fresh user read exists else 404; `amount` int > 0 for add/deduct (422 otherwise), `direction` in allow-list else 422. Add = `addBalance` + `log_balance_change` inside the same flow the bot add branch uses (`admin.php:5230s` add path pattern: locked read via the `admin_manual_balance_add` helper is preferred — call the helper for `add` too when `reason` is present, `addBalance`+log when absent; record which in code comment via the Task 0 naming settlement: `admin_user_balance_adjust` = bot add/withdraw branch, `admin_balance_manual_credit` = manual credit with reason — **no overlap**). Deduct = `admin_manual_balance_deduct` (fails closed on insufficient balance per `deductBalance` min-balance predicate → 422 `invalid`). Zero = read fresh balance, if 0 return `{balance:0}` success, else deduct exact balance amount with reason `'zeroed by admin'` (or supplied reason) through the deduct path so the log row is written. Supplemental audit: `logApiRequest` (`api/utils.php:219`) with target id + delta only (spec §B.2). Idempotency claim/store per M7.
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin balance adjust (add/deduct/zero) and manual credit"`

---

### Task 10: Admin user ops — block/verify/confirm-phone/affiliates/location-limit/hide-panel/send-message

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_user_block`, `mini_admin_user_verify`, `mini_admin_user_confirm_phone`, `mini_admin_user_affiliates_remove`, `mini_admin_user_location_limit`, `mini_admin_user_hide_panel`, `mini_admin_user_send_message` + dispatch
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: Task 6 gate; Task 8 target-existence pattern; Task 0 rows for the exact bot columns/semantics of location-limit and hide-panel (if either is panel-derived rather than a `user` column, the handler returns the frozen shape with the derived value and Task 0 records why — do not invent a column).
- Produces: the seven POST actions with frozen payloads above; each 422-on-empty-key (destructive/state-changing set per M7), 404 unknown target, store-on-success.

- [ ] **Step 1: Write the failing tests** — per handler: gate order, dispatch, not-public, empty-key 422 (block/verify-send-message at minimum; assert for all seven for uniformity), target 404. Semantics pins: block writes `User_Status` (`'block'`/unblock value copied from the bot block branch cited in Task 0) via prepared UPDATE on `user.id = ?`; verify writes the bot's verified sentinel for `user.number` (bot branch value from Task 0, e.g. the confirmed-by-admin state `mini_user_info` already displays at `api/miniapp.php:459-461`); confirm-phone sets the confirmed number state from the bot `confirmnumber_` branch; send-message calls the bot's send helper with `text` ≤ 4096 (422 over) and never logs the body.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — one handler per action, gate order frozen, prepared `UPDATE user SET <col> = ? WHERE id = ?` with `rowCount() !== 1` → 404-after-read race guard, `clearSelectCache('user')` after writes (fresh reads in later actions must see them). Send-message last: `sendmessage($targetId, $text, null, 'HTML')` bot-helper semantics from `sendmessageuser_` (`admin.php:1814`) adapted to a JSON handler (no step state).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin user block/verify/phone/affiliates/limits/hide/message ops"`

---

### Task 11: Admin services reads + extend/disable

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_services_list`, `mini_admin_service_detail`, `mini_admin_service_extend`, `mini_admin_service_disable` + DTO builders + dispatch
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: Task 8 DTO pattern; bot extend flow `extendadmin_` (`admin.php:9448`) + step handler `gettimecustomvolomforextendadmin` (`:9475`); bot disable flows `disableconfig-`/`activeconfig-` (`admin.php:9098`, buttons `:3061`).
- Produces: GET `admin_services_list`/`admin_service_detail` (frozen DTOs); POST `admin_service_extend` `{id_invoice, volume_gb, days, idempotency_key}`; POST `admin_service_disable` `{id_invoice, disabled, idempotency_key}`.

- [ ] **Step 1: Write the failing tests**
  - Reads: gate order, dispatch, DTO secret absence (no `bottype`, no `*` passthrough), paging clamp as Task 8.
  - Extend: slice contains the panel modify call used by the bot extend completion (`ManagePanel` modify path from the `:9475` step handler — name the exact method Task 0 records; assert it appears in the miniapp slice), `volume_gb`/`days` both-zero → 422, unknown `id_invoice` → 404, panel failure → 502 with no local change claimed.
  - Disable: slice contains the bot's disable/activate panel operation (Task 0 name) keyed by the `disabled` bool; both directions tested by source shape (two distinct branches/calls).
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — reads mirror Task 8 (explicit columns, DTO builders `mini_admin_service_summary`/`mini_admin_service_detail_dto`). Extend: load invoice by `id_invoice` (404), reject already-removed statuses (`removeby*` → 404, mirroring `mini_owns_service` exclusion), apply volume/days through the same panel modify call + local `invoice` updates the bot step handler performs (fields per Task 0), `bustPanelDataCache`. Disable: panel operation first, then local status update only on panel success (502 otherwise) — mirroring bot order recorded in Task 0.
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin service reads, extend and disable"`

---

### Task 12: Admin service remove family — soft remove, remove+refund (atomic claim), hard delete

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_service_remove`, `mini_admin_service_remove_refund`, `mini_admin_service_hard_delete` + dispatch
- Test: `tests/miniapp_regression.php` (extend); existing `tests/admin_permission_refund_regression.php` must stay green

**Interfaces:**
- Consumes: bot `removeservice-` soft branch (`admin.php:4744`); bot `removeserviceandback-` (`admin.php:4753-4831`) with refundable set `['active','end_of_time','end_of_volume','sendedwarn','send_on_hold','disablebyadmin']` and regression `tests/admin_permission_refund_regression.php:124-179`; Task 3 M4/M5 panel-first predicate; `normalize_non_negative_amount`, `addBalance`, `log_balance_change`.
- Produces: POST `admin_service_remove` (soft claim, no refund), POST `admin_service_remove_refund` (claim-then-refund), POST `admin_service_hard_delete` (panel-first hard delete). All 422-on-empty-key, store-on-success.

- [ ] **Step 1: Write the failing tests**
  - Common: gate order, dispatch, not-public, empty-key 422.
  - Soft remove: panel `RemoveUser` (M4 predicate shared with Task 3 — assert same three proceed conditions) before conditional `UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ? AND Status IN (<refundable set>)`; `rowCount() !== 1` → 409; no `addBalance(` in slice.
  - Remove+refund (**RF4**): slice asserts relative order `beginTransaction` < claim `UPDATE … SET Status = 'removebyadmin'` < `RemoveUser(` < `addBalance(`; claim `rowCount() !== 1` → rollback + 409; panel failure → `rollBack()` before return; refund amount from `normalize_non_negative_amount(price_product)` with null → 422 pre-transaction; `log_balance_change(` present; scoped by `bottype` as the bot flow is (Task 0 records the exact scope predicate).
  - Hard delete: `RemoveUser(` unconditional (M5) + M4 predicate; panel failure → 502 row kept; `DELETE FROM invoice WHERE id_invoice = ?` after panel success; assert the bot orphaning variant (`removefull-`, `admin.php:10966`) is **not** cloned (no delete-without-RemoveUser path in slice).
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — soft remove: panel first (M4), then conditional soft-status UPDATE. Remove+refund: clone `removeserviceandback-` transaction shape 1:1 (refundable-set check normalized `strtolower(trim())`, `User not found`/`Unsuccessful` early-outs become 404/502 with rollback, claim, remove, `addBalance`, `log_balance_change`, commit; any throwable → rollback + 502). Hard delete: Task 3 steps 6–9 without the ownership/flag/idempotency-of-user parts (admin context instead), pinned `id_invoice`.
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php tests/admin_permission_refund_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin service soft-remove, atomic remove+refund, panel-first hard delete"`

---

### Task 13: Admin remove-requests list + decide

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_remove_requests`, `mini_admin_remove_request_decide` + dispatch
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: Task 0 row for the bot remove-requests branch (storage, id field, approve/reject/refund semantics — the frozen payload `{id_invoice, decision, refund}`)
- Produces: GET `admin_remove_requests` (pending list, paging), POST `admin_remove_request_decide`.

- [ ] **Step 1: Write the failing tests** — gate order/dispatch/not-public; decide: `decision` allow-list (`approve`/`reject` else 422), empty-key 422, approve+refund routes through the Task 12 claim logic (assert the decide slice reuses the same claim UPDATE shape or calls the shared internal path Task 12 actually created — name it in the test from Task 12's produced code, not invented here), reject leaves service untouched in source shape (no `RemoveUser`/`DELETE`/`addBalance` on the reject branch slice).
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — list from the Task 0 storage with the frozen paging envelope; decide per frozen payload: approve → Task 12 soft-claim (refund only when `refund === true`, via the atomic path), reject → request status update only. Supplemental `logApiRequest` with target ids (spec §B.2).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin remove-requests list and decide"`

---

### Task 14: Admin receipts — list, confirm, reject, override (root clone)

**Files:**
- Modify: `api/miniapp.php` — `mini_admin_receipts_list`, `mini_admin_receipt_confirm`, `mini_admin_receipt_reject`, `mini_admin_receipt_override` + dispatch
- Test: `tests/miniapp_regression.php` (extend)

**Interfaces:**
- Consumes: root `Confirm_pay_` branch (`admin.php:2420-2585`) **current** flow: `admin_payment_is_main_bot()` (`admin.php:51-54`, call inside branch), `receipt_lock_acquire('mirza_receipt_gate', 5)` (`:2474-2476`), `receipt_paid_gate($order_id, false, '')` (`:2476`), `claimPaymentPaid()` (`function.php:2285-2292`), `DirectPayment($order_id)` (`function.php:3213`), `hold_payment_for_review()` (`function.php:2585`) on failure, cashback only when `$deliveredOk` (`:2565-2571`); duplicate override path `dup_override_credit_` (`admin.php:2202`) + `addbalancemanual` step with `duplicate_credit_override:` context (`:5151` area); reject path from the same root branch family (Task 0 records its exact status write).
- Produces: GET `admin_receipts_list` (waiting only, `AdminReceiptSummary` DTO); POST confirm → `{delivered:bool}`; POST reject → `{status:'reject'}`; POST override (manual credit of `amount` for the receipt's user with duplicate-override authorized, reason required) → `{delivered:bool}`. All POSTs 422-on-empty-key, store-on-success.

- [ ] **Step 1: Write the failing tests** (slices per handler, relative-order asserts):
  - List: gate order, waiting-only predicate (`payment_Status` waiting value from root flow), DTO slice contains no banned keys.
  - Confirm: `admin_payment_is_main_bot(` present and failure → 422/404 before lock; `receipt_lock_acquire('mirza_receipt_gate'` < `receipt_paid_gate(` < `claimPaymentPaid(` < `DirectPayment(` order; catch → `hold_payment_for_review(`; lock released in `finally` (`receipt_lock_release`); cashback block (`addBalance(` for cashback) only under a `$deliveredOk`-equivalent condition (assert the cashback `addBalance` sits inside the delivered-ok branch slice, mirroring `:2565-2571`); duplicate-gate-blocked (`allowed === false`) → no claim/direct-payment calls before the return.
  - Reject: status write matches bot reject value (Task 0), no `DirectPayment(` in slice.
  - Override: `receipt_paid_gate(` with override authorized (`true` second arg) present; amount/reason validation (422); credit goes through the manual-credit path (`DirectPayment`/manual credit helper the `dup_override_credit_` flow uses — assert the exact helper name Task 0 records, present in slice); duplicate flag recorded only on the authorized path.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — adapt, do not include `admin.php`: load payment by `id_order = receipt_id` fresh (`cache=>false`), 404 if absent; main-bot predicate → 422 `invalid` when false (miniapp admin acts on main-bot receipts only, mirroring root). Confirm: acquire lock (timeout → 409), inside try: gate(false) blocked → release + 422 `duplicate` (UI offers override); `claimPaymentPaid` false → 409; `DirectPayment` in try/catch → catch: `hold_payment_for_review` + 502; delivered-ok computation and cashback clone `:2565-2571`; `finally` release. Idempotency on partial success is decisive: store the response **only** on the delivered-ok (or terminal hold) success envelope; a 502-hold stores nothing, so a same-key retry re-enters the handler — where `claimPaymentPaid` now fails its predicate (already-claimed/held row, `function.php:2285-2292`) and returns **409** with no second credit or delivery (the UI then offers override). Two concurrent confirms cannot both pass the claim: the receipt lock serializes them and the claim predicate admits exactly one. Reject: conditional status UPDATE pinned `id_order` + current waiting status, `rowCount()!==1` → 409. Override: gate(true), then the manual-credit-with-override flow for `amount` (the `addbalancemanual` completion logic), reason required ≤255, hold-for-review on failure. Supplemental `logApiRequest` with receipt id + amount (no bodies).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && php -l api/miniapp.php`.
- [ ] **Step 5: Commit** — `git add api/miniapp.php tests/miniapp_regression.php && git commit -m "feat(miniapp): admin receipts list/confirm/reject/override cloning root flow"`

---

### Task 15: Frontend types + queries for admin (DTO mirrors)

**Files:**
- Modify: `app-src/src/lib/types.ts` (`UserInfo` `:13-23`: add `is_admin?: boolean`, `admin_rule?: string | null` beside `is_agent` at `:23`)
- Modify: `app-src/src/lib/queries.ts` (after `useUserInfo` `:65` / agent hooks `:339-359` patterns)
- Test: `cd app-src && npm run typecheck`

**Interfaces:**
- Consumes: frozen DTOs + action table above (this plan) — no backend dependency for writing; field names must match Tasks 7–14 exactly.
- Produces: TS types `AdminStatsOverview`, `AdminUserSummary`, `AdminUserDetail`, `AdminUserPaymentsPage`, `AdminBalanceLogPage`, `AdminServiceSummary`, `AdminServiceDetail`, `AdminReceiptSummary`, `AdminPage<T>`; hooks `useAdminStats(enabled)`, `useAdminUsers(enabled, {q,page,limit,phone?,uuid?,targetUserId?})`, `useAdminUserDetail(enabled, targetUserId)`, `useAdminUserPayments(...)`, `useAdminUserBalanceLog(...)`, `useAdminServices(enabled, {q,status,page,limit})`, `useAdminServiceDetail(enabled, idInvoice)`, `useAdminReceipts(enabled, page, limit)`, `useAdminRemoveRequests(enabled, page, limit)` — query keys under `['admin', …]`, GET via existing `action()` helper with the M11 param names.

- [ ] **Step 1: Write the failing check** — add a `namespace`-free type-usage probe: temporarily reference `AdminUserSummary['token']` must be a type error… simpler decisive form: run typecheck after adding hooks that return the new types but before types exist is not possible in one step; instead the failing test is: grep-regression in `tests/miniapp_regression.php` asserting each hook name appears in `queries.ts` and each DTO interface in `types.ts` (source-shape, matching repo test style). Run → `[FAIL]`.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php` (new checks) and `cd app-src && npm run typecheck` baseline green.
- [ ] **Step 3: Implement** — types field-for-field from the frozen DTO lists (`id`/`id_invoice` as `string`, money/counts as `number`); hooks mirror `useAgentCustomersInfinite`/`useUserInfo` shapes (enabled-gated, `action(..., {method:'GET'})`). No mutations here (Task 16).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && cd app-src && npm run typecheck`.
- [ ] **Step 5: Commit** — `git add app-src/src/lib/types.ts app-src/src/lib/queries.ts tests/miniapp_regression.php && git commit -m "feat(miniapp): admin DTO types and read hooks"`

---

### Task 16: `admin-actions.ts` mutations

**Files:**
- Create: `app-src/src/lib/admin-actions.ts`
- Test: `tests/miniapp_regression.php` (source-shape asserts); `cd app-src && npm run typecheck`

**Interfaces:**
- Consumes: Task 15 types; frozen POST contracts; `action()` from `lib/api`; `newIdempotencyKey()` (`buying.ts:115-128`); `service-actions.ts` guard style (`requireUsername` coercion pattern).
- Produces: one exported async function per POST action (`adminUserBalanceAdjust`, `adminBalanceManualCredit`, `adminUserBlock`, `adminUserVerify`, `adminUserConfirmPhone`, `adminUserAffiliatesRemove`, `adminUserLocationLimit`, `adminUserHidePanel`, `adminUserSendMessage`, `adminServiceExtend`, `adminServiceDisable`, `adminServiceRemove`, `adminServiceRemoveRefund`, `adminServiceHardDelete`, `adminRemoveRequestDecide`, `adminReceiptConfirm`, `adminReceiptReject`, `adminReceiptOverride`), each: coerces scalars, sends `idempotency_key: newIdempotencyKey()` (fresh per call — the mutation layer in Task 18 owns per-attempt reuse), returns `response.obj`.

- [ ] **Step 1: Write the failing tests** — regression asserts: file exists; every function name above present; `newIdempotencyKey()` imported from `./buying` (not `crypto.randomUUID` — assert `crypto.randomUUID` absent from the file); each action string (`'admin_user_balance_adjust'` etc.) present exactly once as a dispatch literal.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — guards mirror `service-actions.ts` (`guardUsername`-style bounded coercion; positive-int ids throw `ApiError` pre-request). No UI, no toasts here.
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && cd app-src && npm run typecheck`.
- [ ] **Step 5: Commit** — `git add app-src/src/lib/admin-actions.ts tests/miniapp_regression.php && git commit -m "feat(miniapp): admin mutation actions with idempotency keys"`

---

### Task 17: `/admin` route + screen shell (agent-pattern gating)

**Files:**
- Create: `app-src/src/screens/admin.tsx`
- Modify: `app-src/src/app.tsx` (lazy import beside `AgentScreen` `:30`, route beside agent route `:103-110`, inside `AppLayout` block `:67-113`)
- Modify: `app-src/src/lib/i18n.tsx` (`admin.title`, `admin.subtitle`, `admin.notAdminTitle`, `admin.notAdminDesc`, tab labels — all five dictionaries)
- Test: `cd app-src && npm run typecheck`; regression source asserts

**Interfaces:**
- Consumes: Task 15 `useUserInfo` (already exists, `:65`); `agent.tsx:47-67` gating shape (`is_agent` → `is_admin`); `Page`, `SessionNotice`, `ListSkeleton`, `ErrorState`, `EmptyState`, `ShieldAlert` as used by `agent.tsx`.
- Produces: `AdminScreen` with tabs `overview | users | orders | payments` (Phase 1 domains only; later phases add tabs), exported named `AdminScreen` (lazy `.then(module => ({default: module.AdminScreen}))` like agent). Direct navigation by a non-admin renders the not-admin `EmptyState` — never children components' data.

- [ ] **Step 1: Write the failing tests** — regression: `admin.tsx` contains `is_admin === true` gate, `admin.notAdminTitle`, `ShieldAlert`; `app.tsx` contains `path="admin"` and lazy `screens/admin`; bottom-nav component file unchanged in this diff (assert via `git diff --stat` in the task report, not a test). Typecheck fails until screen exists (import error) once route is added — that is the red step order: assert-running order is regression `[FAIL]` first.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — shell only: gating exactly as `agent.tsx:51-67` (not-ready → `SessionNotice`; pending → `ListSkeleton`; error → `ErrorState`+retry; `!isAdmin` → `EmptyState` with `admin.notAdminTitle/Desc`), tab bar rendering section placeholders that Task 18 fills (mount points by tab key; empty sections render `EmptyState` with the tab's `admin.*` label until Task 18 — no fake data).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && cd app-src && npm run typecheck`.
- [ ] **Step 5: Commit** — `git add app-src/src/screens/admin.tsx app-src/src/app.tsx app-src/src/lib/i18n.tsx tests/miniapp_regression.php && git commit -m "feat(miniapp): /admin route and gated admin screen shell"`

---

### Task 18: Admin section components (Phase 1 domains)

**Files:**
- Create: `app-src/src/components/admin/admin-overview.tsx`, `admin-users.tsx`, `admin-user-detail.tsx`, `admin-services.tsx`, `admin-service-detail.tsx`, `admin-receipts.tsx`, `admin-remove-requests.tsx` (one responsibility each; destructive confirms reuse `ConfirmSheet`)
- Modify: `app-src/src/screens/admin.tsx` (mount Task 18 components per tab), `app-src/src/lib/i18n.tsx` (`admin.*` section keys, all dictionaries)
- Test: `cd app-src && npm run typecheck`; regression source asserts

**Interfaces:**
- Consumes: Task 15 hooks, Task 16 mutations, Task 17 shell mount points, frozen DTOs.
- Produces: Overview (stat cards from `admin_stats_overview` + pending-receipts count card linking to Payments tab); Users (search `q`/phone/uuid + paging list → detail sheet with balance adjust/manual credit/block/verify/confirm-phone/affiliates-remove/location-limit/hide-panel/send-message, each a `ConfirmSheet`-gated mutation where destructive/money-moving, invalidating `['admin', …]` keys + `queryKeys.userInfo`); Orders (services search/list → detail sheet with extend/disable/remove/remove+refund/hard-delete, every destructive op behind `ConfirmSheet destructive` with amount shown for refund); Payments (pending receipts list → confirm/reject/override sheets, override form requires amount+reason); remove-requests list+decide inside Orders or its own sub-section (decide sheet mirrors ConfirmSheet copy with refund amount when `refund`).

- [ ] **Step 1: Write the failing tests** — regression: each component file exists; `admin-overview.tsx` uses `useAdminStats`; receipts component uses `adminReceiptConfirm`/`adminReceiptReject`/`adminReceiptOverride`; every mutation call site passes an idempotency key from Task 16 (assert function imports, keys are generated inside `admin-actions.ts` — assert no `newIdempotencyKey` call in components, keeping key ownership in one layer); typecheck red until components exist.
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php` + typecheck.
- [ ] **Step 3: Implement** — copy, don't invent patterns: list/search/paging from `screens/services` + agent customers; detail sheets from existing sheet components; confirms via `ConfirmSheet` (pending disables buttons — smoke Task 21 asserts). Money inputs validated client-side as UX only (server re-validates). Error path: `showError` as in service-detail; sheet stays open on 409/422/502 for retry (same-request key reuse: Task 16 functions accept the mutation's stored key — wire `useMutation` so retry of the pending call reuses the key generated for that attempt; new attempt = new key).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && cd app-src && npm run typecheck`.
- [ ] **Step 5: Commit** — `git add app-src/src/components/admin app-src/src/screens/admin.tsx app-src/src/lib/i18n.tsx tests/miniapp_regression.php && git commit -m "feat(miniapp): admin overview/users/orders/payments sections"`

---

### Task 19: Admin entry points (Home/Account) + i18n completion

**Files:**
- Modify: `app-src/src/screens/home.tsx` (after `AgentEntry` gate `:405`), `app-src/src/screens/account.tsx` (beside agent section `:703`)
- Create: `app-src/src/components/admin/admin-entry.tsx` (mirrors `components/agent/agent-entry` shape)
- Modify: `app-src/src/lib/i18n.tsx` (remaining `admin.*` entry/section keys in all dictionaries)
- Test: `cd app-src && npm run typecheck`; regression source asserts

**Interfaces:**
- Consumes: Task 15 `UserInfo.is_admin`; Task 17 route `/admin`.
- Produces: Home card and Account section linking to `/admin`, rendered only when `userInfo.data?.is_admin === true` (visibility only — server re-checks, spec §B.1). Bottom nav unchanged (no edit to nav component).

- [ ] **Step 1: Write the failing tests** — regression: `home.tsx` and `account.tsx` contain `is_admin === true` gates with the admin entry; `admin-entry.tsx` links `to="/admin"`; assert no `admin` entry added to the bottom-nav source (grep the nav component for `/admin` absent).
- [ ] **Step 2: Run, expect fail** — `php tests/miniapp_regression.php`.
- [ ] **Step 3: Implement** — `AdminEntry` card mirroring `AgentEntry` props (`className`), `data-testid="admin-entry"` / account wrapper `data-testid="account-section-admin"` (smoke Task 21 keys). i18n: complete any `admin.*` keys referenced by Tasks 17–18 in fa/en/ru/zh/ar (checklist: grep `t('admin.` across `app-src/src` minus defined keys = empty — run as the verification in Step 4).
- [ ] **Step 4: Run, expect pass** — `php tests/miniapp_regression.php && cd app-src && npm run typecheck` + the i18n-completeness grep returns nothing.
- [ ] **Step 5: Commit** — `git add app-src/src/screens/home.tsx app-src/src/screens/account.tsx app-src/src/components/admin/admin-entry.tsx app-src/src/lib/i18n.tsx tests/miniapp_regression.php && git commit -m "feat(miniapp): admin entry points on home and account (is_admin gated)"`

---

### Task 20: Cross-cutting regression sweep + browser-mode authed list

**Files:**
- Modify: `tests/miniapp_regression.php` (final sweep asserts), `tests/browser_mode_regression.php` (authed list `:525`)
- Test: the suites themselves

**Interfaces:**
- Consumes: Tasks 1–19 outputs.
- Produces: (a) browser-mode: `delete_service` + every Phase 1 `admin_*` read added to `$authedActions` (`tests/browser_mode_regression.php:525`) so guests are asserted rejected (existing harness at `:605,650`); mutations asserted guest-rejected via the same list only if the harness drives POSTs for listed actions — if it is GET-only, add the reads and record mutations as covered by the static not-public asserts (do not fake coverage). (b) Final `miniapp_regression` sweep: every Phase 1 action present in dispatch and absent from `MINIAPP_PUBLIC_ACTIONS` (one loop over the frozen list); DTO banned-key absence across all admin DTO builder slices; allow-list subset assert for the one settings writer in this plan (T1 key loop ⊆ defaults keys) and `admin_*` handlers contain no generic `update("setting"` writer; M7 sweep (every money/destructive handler slice has empty-key 422 + store-on-success shape); RF1/RF2 sweep (every admin handler slice has method→403-not_admin→402 order). (c) Confirm `admin_permission_refund_regression` and existing suites still pass.

- [ ] **Step 1: Write the failing tests** — add the sweep asserts above; add the browser list entries.
- [ ] **Step 2: Run, expect fail/pass split** — `php tests/miniapp_regression.php` fails only on deliberately-added asserts for anything Tasks 1–19 missed (fix code in the owning task's file, not by weakening asserts — if an assert is wrong, correct it with a comment citing the spec section); `php tests/browser_mode_regression.php` expected green after list update (guests rejected), red before.
- [ ] **Step 3: Implement fixes** in owning files only (`api/miniapp.php` fixes return to the serial chain — if the sweep finds a backend defect, fix it as its own commit before proceeding).
- [ ] **Step 4: Run full local gates**
  Run: `php tests/miniapp_regression.php && php tests/browser_mode_regression.php && php tests/admin_permission_refund_regression.php`
  Expected: exit 0 for all three.
- [ ] **Step 5: Commit** — `git add tests/miniapp_regression.php tests/browser_mode_regression.php && git commit -m "test(miniapp): admin/delete regression sweep and browser authed list"`

---

### Task 21: Smoke tests + builds + CI gates

**Files:**
- Create: `app-src/tests/smoke-admin.mjs`
- Modify: `app-src/tests/smoke.mjs` (delete case `:198,646`)
- Generated: `app-next/`, `app/` (via npm scripts, committed)

**Interfaces:**
- Consumes: Tasks 5, 17–19 everything merged; `smoke-agent-console.mjs` harness pattern; `smoke.mjs` mock-API delete case (`case 'delete_expired'` at `:198`, assertion `:646`).
- Produces: smoke-admin covering: non-admin sees not-admin state on direct `/admin`; admin sees sections; delete confirm flow for both flags (active via `delete_service`, expired via `delete_expired`); destructive confirm pending/disabled states. `smoke.mjs` delete case extended: mock `delete_service` response + both-flags assertion.

- [ ] **Step 1: Write the failing smoke** — `smoke-admin.mjs` mirroring `smoke-agent-console.mjs` fixtures (mock `user_info` with/without `is_admin`, mock admin reads, mock mutations returning envelopes); extend `smoke.mjs` with a `delete_service` case beside `:198` and an assertion beside `:646`.
- [ ] **Step 2: Run, expect fail** — `cd app-src && node tests/smoke-admin.mjs` → fails before fixes (missing states/flows); `node tests/smoke.mjs` fails on the new case if Task 5 wiring is incomplete.
- [ ] **Step 3: Fix wiring** in owning frontend files only (no test-weakening).
- [ ] **Step 4: Run all gates (in order)**
  ```bash
  php -l on all PHP (CI sweep): find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
  php tests/miniapp_regression.php && php tests/browser_mode_regression.php && php tests/admin_permission_refund_regression.php
  php tools/check-sql-placeholders.php && php tools/test-callback-data.php && php tools/check-encoding.php
  composer validate --no-check-publish
  cd app-src && npm run typecheck && npm run build && npm run build:app
  node tests/smoke-admin.mjs && node tests/smoke.mjs
  ```
  Expected: all exit 0. CI references (`.github/workflows/ci.yml`): `composer validate --no-check-publish`, the `php -l` sweep, `php tools/check-sql-placeholders.php`, `php tools/test-callback-data.php`, `php tools/check-encoding.php`, shellcheck steps (`bash -n install*.sh` + ShellCheck — untouched by this plan, listed for completeness; run locally only if shell files changed, they do not). CI has no frontend job — typecheck/build/smoke are local gates by spec §9.
- [ ] **Step 5: Commit** — `git add app-src/tests/smoke-admin.mjs app-src/tests/smoke.mjs app app-next && git commit -m "test(miniapp): admin smoke coverage and regenerated app builds"` (verify `git status` shows only generated `app/`+`app-next/` outputs beyond the two smoke files; never hand-edit build output).

---

## Spec coverage checklist (self-review mapping)

- §A.1 semantics/eligibility/ownership/M1/M4/M5/M7 → Tasks 1, 3 (flag enforcement, triple pin, panel-first, 502/409, empty-key 422). §A.2 blocked 402 → Task 3 (no special-casing) + Task 20 RF sweep. §A.3 frontend/M2/M3 → Tasks 2, 5. §A.4/T1 → Task 4.
- §B.1 identity/M10 → Task 6. §B.2 conventions/M7/M11/M13/M14-audit → Tasks 6–14 (per-handler gate order; M14's prepared-UPDATE rule binds Task 4 in this plan — Phase 2 settings groups are out of scope here, see outline). §B.3 credentials → **Phase 2/3 only** (no credential reads/writes in Plan 1; stated in outline, RF5 covers the Phase-1-relevant DTO half).
- §B.4 Phase 1 rows: stats → Task 7; users reads → Task 8; user ops → Tasks 9–10 (incl. confirm-phone, affiliates-remove, location-limit, hide-panel, send-message, manual credit — spec table is authority where the task brief abbreviated); services reads/ops → Tasks 11–12; remove-requests → Task 13; receipts → Task 14; completeness/lookups → Tasks 0, 8 (list lookups) — per-panel inspection & per-user resets classified in Task 0 with phase recorded (if Task 0 finds them Phase 1 per spec row 423 "1 (message + lookups)", they fold into Tasks 8/10 by inventory amendment before those tasks start).
- §B.5 frontend → Tasks 15–19 (route, gating, tabs Phase-1-only, entry points, bottom nav unchanged). §6 visibility → Tasks 6, 17, 19, 20. §7 risks → RF1–RF5 + per-database pins. §8 schema → no task adds a column (Task 0 must flag any genuine column need as a plan amendment). §9 testing → Tasks 1–21 + Task 20 sweep + Task 21 gates (M12/M14-settings-groups/A3/A4/T2/A8-M9 asserts belong to Phase 2/3 plans; M1–M5, M7, M10, M11, M13, T1 asserts are in this plan). §10 file ownership → File Structure table. §11 minor choices → Task 0 Step 3.
- Review Focus coverage: RF1 → Tasks 6, 20; RF2 → Tasks 6–7; RF3 → Tasks 3, 12; RF4 → Task 12; RF5 → Tasks 8, 10(builder reuse), 20 sweep. Every RF line has an owning-task test.
