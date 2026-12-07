# Representative console Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give representatives (`n`/`n2`) a read-only console in the main mini app (overview, limits, stats, deposits, customers) and a small settings area (naming prefix, base prices), and make their naming prefix apply to configs their sales bot creates.

**Architecture:** New role-gated actions in `api/miniapp.php` scoped by `$usercheck['id']` and `botsaz.id_user`; a rep-only `/agent` area in `app-src` using the existing API client, cards, sheets and i18n. No admin-only data or writes.

**Tech Stack:** PHP 8.2 + MySQL; React 19 + Vite + TS + Tailwind v4; Vazirmatn.

**Spec:** `docs/superpowers/specs/2026-12-07-agent-console-design.md`

## Global Constraints

- Every action derives the rep from `$usercheck['id']`; never a client-supplied rep id.
- Ownership is `botsaz.id_user = caller`; only `agent IN ('n','n2')` may use the console.
- Never return `botsaz.bot_token` or `webhook_secret`.
- Customer wallet path: validate `^[0-9]{1,20}$` and realpath-confine under the instance data dir; read-only.
- Sale limits/bot management/settlement stay administrator-only.
- Prepared statements only; `{status,msg,obj}` shape; no secrets in logs.
- All existing test suites stay green; PHP files pass `php -l`.

## Review Focus

- A non-rep (`f`) calling any agent action: `not_agent`, no data.
- Rep A trying to read rep B's customers/wallet: nothing from B.
- Path traversal via `customer_id` (`../`, absolute, unicode): rejected before file access.
- Token/secret leakage in any agent response.
- Legacy `invoice.time_sell` formats in stats.
- Wallet JSON missing/corrupt: handled, not fatal.

---

### Task 1: Role fields and agent overview

**Files:** Modify `api/miniapp.php`, `tests/miniapp_regression.php`

**Interfaces:**
- Produces: `mini_agent_context(): ?array` (returns `['user'=>row,'botsaz'=>?row]` or null for non-reps), action `agent_overview`, and `user_info` fields `agent` (raw code) and `is_agent` (bool).

- [ ] **Step 1:** Add failing assertions: `agent_overview` exists in the match; `mini_agent_context` checks `in_array(... ['n','n2'])`; `user_info` includes `'is_agent'`; no `bot_token`/`webhook_secret` in the overview response.
- [ ] **Step 2:** Implement `mini_agent_context()`: load `$usercheck` fresh, return null unless `agent` is `n`/`n2`; load `SELECT * FROM botsaz WHERE id_user = ? LIMIT 1`.
- [ ] **Step 3:** Implement `mini_agent_overview()`: non-rep -> `{status:false,msg:'not_agent',obj:[]}`; else return balance, expire, pricediscount, maxbuyagent, namecustom, register, raw role/is_agent, botsaz `{username, exists, webhook_configured: webhook_secret !== '', time}`, and `agent_sale_limits_get($usercheck['id'], $pdo)` mapped to `{min,max,period,cap,current,remaining}`.
- [ ] **Step 4:** Add `agent`/`is_agent` to `mini_user_info`.
- [ ] **Step 5:** Register `'agent_overview'` in the match; run `docker run --rm -v "$PWD":/app -w /app php:8.2-cli sh -c 'php -l api/miniapp.php && php tests/miniapp_regression.php'`.
- [ ] **Step 6:** Commit.

### Task 2: Agent stats and deposits

**Files:** Modify `api/miniapp.php`, `tests/miniapp_regression.php`

- [ ] **Step 1:** Failing assertions for `agent_stats`/`agent_deposits` presence and bottype scoping.
- [ ] **Step 2:** `mini_agent_stats()`: resolve bot token from the caller's botsaz; count invoices and sum `price_product` for active-ish statuses in the current period (reuse `agent_sale_current_total` plus counts); active service count; distinct customer count; confirmed deposit sum and pending count/sum from `Payment_report` where `bottype = token`; last 14 days series normalizing `time_sell` (`ctype_digit` -> (int), else `strtotime`).
- [ ] **Step 3:** `mini_agent_deposits()`: paginated `Payment_report` rows with the caller's bot token (`id_order, price, payment_Status, time, Payment_Method`), plus totals; no token in the output.
- [ ] **Step 4:** Register both; run lint + test; commit.

### Task 3: Customers and customer detail

**Files:** Modify `api/miniapp.php`, `tests/miniapp_regression.php`

- [ ] **Step 1:** Failing assertions for `agent_customers`, `agent_customer`, and the customer-id validation helper.
- [ ] **Step 2:** `mini_agent_customers()`: `SELECT DISTINCT i.id_user ... FROM invoice i JOIN botsaz b ON i.bottype=b.bot_token WHERE b.id_user=?` with optional `q` (id prefix) and pagination (limit max 10); per customer order count, paid sum, last activity.
- [ ] **Step 3:** `mini_agent_customer()`: validate `customer_id` with `^[0-9]{1,20}$`; list that customer's invoices (only rows whose `bottype` is the caller's token); read the wallet JSON from `vpnbot/{botsaz.id_user}{botsaz.username}/data/{id}/{id}.json` with `realpath` confinement, returning `balance` or null on missing/corrupt.
- [ ] **Step 4:** Register both; run lint + test; commit.

### Task 4: Naming settings and sales-bot naming fix

**Files:** Modify `api/miniapp.php`, `vpnbot/Default/index.php`, `vpnbot/update/index.php`, `tests/miniapp_regression.php`, `tests/username_scheme_regression.php`

- [ ] **Step 1:** Failing assertions: naming regex constant reused; vpnbot passes `$userbot['namecustom']` for `agentCustomTextSequential`; no token in responses.
- [ ] **Step 2:** `agent_naming_get`/`agent_naming_set`: validate `~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i`, reject empty/`none`, save via `update('user','namecustom',...)`, return the saved value.
- [ ] **Step 3:** In both vpnbot index files, pass the sales-bot owner's `namecustom` as the 7th argument when the panel method is `agentCustomTextSequential` (keep the customer's value otherwise).
- [ ] **Step 4:** Run lint + full suite; commit.

### Task 5: Base price settings

**Files:** Modify `api/miniapp.php`, `tests/miniapp_regression.php`

- [ ] **Step 1:** Failing assertions for `agent_prices_get/set`, numeric validation and owner scoping.
- [ ] **Step 2:** Read/write `botsaz.setting` JSON keys `pricevolume`, `pricetime`, `minpricevolume`, `minpricetime` for the caller's botsaz; validate non-negative integers and `min <= price`; merge into the existing JSON without dropping other keys.
- [ ] **Step 3:** Register both; run lint + test; commit.

### Task 6: Frontend representative console

**Files:** Create/modify `app-src/src/**`, `app-src/tests/**`

- [ ] **Step 1:** Add API types/queries for the agent actions; gate the entry on `is_agent`.
- [ ] **Step 2:** `/agent` screen with sub-tabs: overview (limits + stats), customers (list + detail sheet with wallet), deposits, settings (naming + prices). Lazy chunk.
- [ ] **Step 3:** fa/en i18n keys, RTL-safe, skeletons/empty/error states, haptics on real outcomes.
- [ ] **Step 4:** Smoke test with a mocked `n` user: console visible; `f` user: no entry; overview/customers/deposits/settings render; customer detail shows wallet; naming save and price save call the right actions; fa RTL + en LTR.
- [ ] **Step 5:** `npm run build && npm run build:app`, all smoke tests, `php tests/miniapp_assets_regression.php`; commit.

### Task 7: Release

- [ ] Full PHP suite + frontend smokes; bump `version`, README badge, install.sh what's-new; commit `release: vX.Y.Z`; tag and push; deploy to the bot server with backups and verify.
