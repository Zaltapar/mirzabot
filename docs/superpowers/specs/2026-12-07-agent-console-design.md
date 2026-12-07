# Representative console in the mini app - design

Date: 2026-12-07
Status: awaiting approval

## Intent

Representatives (`user.agent` = `n` or `n2`) run a sales bot and sell configs, but the
main mini app is customer-only: they cannot see their turnover, limits, customers,
deposits or bot health, and their chosen custom name never reaches the configs their
sales bot creates. We want a rep console in the main mini app, read-only first, then a
small set of writes that are genuinely theirs.

Why now: the customer mini app is rebuilt and shipped; representatives are the next
audience and the data already exists (`botsaz`, `invoice.bottype`,
`Payment_report.bottype`, sale-limit columns on `user`).

## Goals

- Phase 1 (read-only): a "نمایندگی" area visible only to `n`/`n2` showing role,
  balance, expiry, discount, purchase cap, sale limits (min/max/period/cap/current/
  remaining), sales-bot identity and health, period sales stats, confirmed/pending
  customer deposits, and a searchable customer list with per-customer services and
  wallet balance.
- Phase 2 (own settings): edit the rep's custom naming prefix (`user.namecustom`)
  and base sales-bot volume/time prices (`botsaz.setting`), and make the rep's prefix
  actually apply to configs created by their sales bot.

## Non-goals

- Creating/removing/rotating the sales bot token.
- Editing sale limits, `maxbuyagent`, `pricediscount` or `expire` (administrator-only).
- Moving customer wallet money into the rep's main wallet (settlement/payout).
- Writing customer wallet balances.
- Any admin view of other representatives.

## Anti-goals

- Trusting a client-supplied representative or customer id.
- Exposing `botsaz.bot_token` or `webhook_secret` to the frontend.
- Reading arbitrary files from the customer-wallet path.
- Building a second admin panel for reps.

## Constraints

- PHP 8.2 + MySQL backend; per-user Bearer token from `api/verify.php`.
- Every action derives the rep from `$usercheck['id']`; ownership is
  `botsaz.id_user = caller`.
- Only `agent IN ('n','n2')` may use the console; `f` gets `not_agent`.
- Customer wallet balances live in JSON files under
  `vpnbot/{id_user}{username}/data/{customer_id}/{customer_id}.json` - read-only,
  with the customer id validated as a safe basename before any file access.
- No secrets in responses or logs.
- Existing 27 test suites stay green.

## Approaches

1. **Read-only console, then own settings** (chosen) - phased, low risk, delivers value
   immediately.
2. **Full management immediately** - rejected: bot tokens, limits and payouts are
   administrator-controlled and customer wallets are money-bearing files.
3. **No console, only naming fix** - too small; the owner asked for a rep console.

## Design

### API (`api/miniapp.php`)

New actions, all gated with `agent IN ('n','n2')` and scoped by the caller:

- `agent_overview` (GET): raw role code, is_agent, balance, expire, pricediscount,
  maxbuyagent, namecustom, register (member since), botsaz {username, exists,
  webhook_configured (bool only), time (sales bot since)}, sale limits
  {min,max,period,cap,current,remaining}.
- `agent_stats` (GET, optional `period=daily|monthly`): turnover for the current
  period, order count, active service count, customer count, confirmed deposit sum,
  pending deposit count/sum, recent daily series (last 14 days, from invoice.time_sell
  normalized for numeric/legacy formats).
- `agent_customers` (GET, `q`, `page`, `limit<=10`): distinct customers from
  `invoice.bottype` joined to `botsaz.bot_token` of the caller, with per-customer
  order count, paid sum, last activity.
- `agent_customer` (GET, `customer_id`): that customer's services (invoice list with
  status/expiry/note) and wallet balance read from the validated JSON path.
- `agent_deposits` (GET, `page`): `Payment_report` rows with the caller's bot token,
  status/price/time, plus totals.
- `agent_naming_get` / `agent_naming_set` (phase 2): read/validate/write
  `user.namecustom` with the same regex the bot's `selectname` flow uses
  (`~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i`); reject empty/`none`/non-matching values.
  `generateUsername` accepts a superset (`^\w{3,32}$`), so every saved value takes
  effect.
- `agent_prices_get` / `agent_prices_set` (phase 2): read/write the rep's base
  volume/time prices in `botsaz.setting` (numeric, non-negative, admin-reviewed
  bounds already enforced in the bot's own admin panel).

Response shape stays `{status,msg,obj}`; `not_agent` returns `status:false`.

### Naming fix (phase 2)

`vpnbot/Default|update/index.php` currently passes the **customer's** `namecustom`
(always `none`) to `generateUsername`, so the rep's prefix never appears. Pass the
**sales-bot owner's** (`$userbot`) `namecustom` instead when the method is
`agentCustomTextSequential`, keeping the customer's value elsewhere.

### Frontend (`app-src/`)

- Extend `user_info` with the raw `agent` code and an `is_agent` boolean (the
  existing `group_type` is a localized label and must not be matched).
- Add an "نمایندگی" entry on the home and account screens only when
  `is_agent` is true, routing to `/agent` (lazy chunk) with sub-tabs:
  **نمای کلی** (overview + limits + stats), **مشتریان** (customer list/detail),
  **واریزها** (deposits), **تنظیمات** (naming, prices - phase 2).
- Reuse the existing cards, stat rows, sheets, skeletons and i18n; RTL-first,
  Persian digits, `<bdi>` for ids/usernames.
- The sales-bot token is never displayed; show its username and a health badge only.

### Security

- Role check before any query; every query filtered by `botsaz.id_user = caller`.
- `customer_id` validated as `^[0-9]{1,20}$` before building a wallet path; path
  realpath-confined to the instance data dir.
- Read-only file access; no writes to customer wallets in phase 1/2.
- Limits, bot management and settlement remain administrator-only.

### Testing

- Static regression suite for: role gate, ownership scoping, no token/secret in
  responses, wallet path validation, naming regex reuse.
- Frontend smoke tests for the rep routes (mocked API), fa/en.
- Full PHP suite green; production build passes.

## Phases

1. API read-only actions + tests.
2. Frontend rep console (overview, stats, customers, deposits).
3. Naming fix + naming/prices settings UI.
4. Release.

## Decisions I made (correct me if wrong)

- A console inside the existing mini app, not a 4th bottom tab: entry points on
  home/account to keep the customer navigation clean.
- Daily series capped to 14 days to keep payloads small.
- Wallet balances are read-only; settlement stays admin-only.
- Rep detection uses the raw role from the API, never the localized `group_type`.
- No `agent_since`: the schema has no promotion date; `register` and `botsaz.time`
  are shown instead.
- Naming setter reuses the `selectname` regex, which is stricter than what
  `generateUsername` accepts.
