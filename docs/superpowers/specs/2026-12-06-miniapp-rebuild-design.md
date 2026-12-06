# Telegram Mini App rebuild for customers - design

Date: 2026-12-06
Status: awaiting approval

## Intent

The mini app is the customer-facing companion to the bot, but it is frozen compiled
output: no source tree exists in the repo, the UI ignores Telegram host APIs, and most
of the backend's capabilities have no screen. We want a maintainable, modern mini app
that covers the full ordinary-customer journey: buying, managing services, wallet,
support and referral.

Why now: the shipped bundle cannot be evolved without a full rebuild, and every
release so far only patched the bot side.

## Goals

- A real source tree for the mini app, built and committed into `app/`.
- Full customer journey in the UI: home, plans/buy, checkout, services, service
  detail, wallet, account, support, referral.
- Native Telegram feel: theme params, safe areas, MainButton/BackButton, haptics.
- Persian-first RTL UI with Vazirmatn.
- Reuse the existing `api/miniapp.php` actions and extend them where a flow is missing.
- Harden auth: server-side token expiry, rate limiting, audit logging, panel
  visibility checks, input type validation.

## Non-goals

- Representative/admin views inside the mini app (ordinary customers first; can be a
  later phase).
- Replacing the bot's payment gateways.
- Rebuilding the admin web panel.
- Changing the existing API response conventions for unrelated endpoints.

## Anti-goals

- Shipping a mini app that looks like a mobile website inside a chat.
- Editing the minified bundle instead of rebuilding.
- Duplicating the bot and mini app into two visual worlds.
- Client-side trust for payment success.
- Regressing the current flows while rebuilding.

## Constraints

- PHP 8.2 + MySQL backend; Apache with `.htaccess` routing.
- `api/miniapp.php` uses a per-user Bearer token issued by `api/verify.php` from
  validated Telegram `initData`.
- Node 22 exists on this host; npm must be installed (or corepack enabled).
- Committed build output must stay deployable without a build step on the server.
- Tests are static PHP regression suites run with Docker `php:8.2-cli` (no PHP on host).
- Keep ICT (Asia/Tehran) time and Toman amounts; never mix rial/toman.

## Approaches

1. **Full customer rebuild from source** (chosen)
   New `app-src/` Vite + React 19 + TypeScript + Tailwind v4 + shadcn/ui +
   `@tma.js/sdk-react` + Vazirmatn. Rebuild all customer screens; reuse and extend
   the PHP API; build output to `app/`.
   - Pros: maintainable, native-feeling, can evolve.
   - Cons: largest effort; delivered in phases.
2. **Backend hardening only** - keep the compiled UI, fix auth/correctness.
   - Pros: fast. Cons: no UI improvement; the app stays frozen.
3. **Patch the minified bundle** - rejected: unmaintainable and unsafe.

## Design

### Frontend

- `app-src/` (committed): Vite, React 19, TypeScript, Tailwind v4, shadcn/ui
  components (owned in-repo), `@tma.js/sdk-react`, TanStack Query, React Router,
  `qrcode.react`, `sonner`, `lucide-react`, Vazirmatn (OFL).
- Build: `npm run build` writes Vite output with `base: './'` and
  `build.manifest: 'manifest.json'` (explicit - Vite otherwise uses
  `.vite/manifest.json`) into `app-next/` during phases 2-5 and `app/` at cutover.
  `app/index.php` stays the PHP entry: it reads the manifest at runtime (from
  `app/`, or `app-next/` for tester IDs via `?next=1`, prepending that base path
  to script/CSS tags) and injects the hashed entry. The build wipes stale hashed
  assets while preserving `app/index.php`, `app/version` and `.htaccess`;
  `tests/miniapp_regression.php` checks `app-src/` against `app-next/` during
  phases 2-5 and against `app/` after cutover. `app/version` is bumped by the
  release. `package-lock.json` is committed and Node/npm engines pinned; the exact
  `@tma.js/sdk-react` version is locked. `.htaccess` must serve the shell and
  `version` with `no-store` while assets stay immutable.
- Shell: `<html lang="fa" dir="rtl">`, `viewport-fit=cover`, theme-color, Telegram
  theme tokens mapped to CSS variables (`--tg-theme-*` -> shadcn tokens), safe-area
  padding from both `--tg-safe-area-inset-*` and `--tg-content-safe-area-inset-*`,
  container sized from `--tg-viewport-stable-height` (fallback `100svh`),
  `ready()/expand()`, header/background/bottom bar colors, haptics, BackButton
  wired to history (never a custom in-app back arrow next to it), MainButton only
  in checkout. Left and right safe-area insets are applied symmetrically because
  Telegram positions its own chrome by client language, not `dir="rtl"`.
- Navigation: 3 bottom tabs - خانه / پلن‌ها / حساب. Secondary flows are bottom sheets.
- Screens:
  - **Home**: active subscription card (status dot, usage ring, days left), primary
    renew/connect action, quick actions (QR, copy sub link, plans), support row,
    empty state with trial CTA when no subscription.
  - **Plans**: panels ("countries") -> categories -> durations -> products, custom
    volume/time pricing, plan cards with traffic/days/price and monthly equivalent.
  - **Checkout**: order summary -> wallet payment; when the balance is short the
    top-up sheet opens pre-filled with `max(min_deposit, price - balance)`, then
    the purchase retries. Card-to-card receipts are sent in the bot chat (the
    mini app deep-links there and shows a pending banner); the app never loses
    an order to a closed WebView. Gateway payments open in the system browser
    (`openLink`), and the app reconciles on Telegram `activated` / visibility
    change plus an explicit "check status" button. Receipt kept in app and chat.
  - **Services**: searchable list with "Load more" pagination (not infinite
    scroll, which fights Telegram’s sheet gestures), status chips, pull-to-refresh
    (with vertical swipes temporarily disabled).
  - **Service detail**: usage bar, expiry, online state, subscription link and QR
    (local generation), config links/files, one-tap client import deep links
    (`v2rayng://`, `streisand://`, `hiddify://`, `sing-box://`) with copy and QR,
    clipboard with an `execCommand('copy')` fallback, edit note, enable/disable,
    rotate link (with an explicit "existing devices disconnect" confirmation),
    delete expired, report issue.
  - **Wallet**: balance, top-up sheet (enabled gateways and/or card-to-card with the
    bot receipt flow), payment history (re-checked on reopen so a gateway payment
    completed while the app was closed resolves), pending states.
  - **Account**: profile, group, referral code + share link, referred count,
    language toggle (fa/en in v1; ru/zh later with Persian fallback), terms/channel
    gates, support/tickets, logout (revokes the token, clears cached links, then
    closes the WebView).
- i18n: JSON dictionaries per language; Persian digits for prices/dates/traffic,
  Latin digits inside `<bdi dir="ltr">` for links/IPs/UUIDs; Jalali dates via
  `Intl.DateTimeFormat('fa-IR-u-ca-persian')`.
  - Persian is the complete launch language; English is the second complete one.
    Russian and Chinese ship later with Persian fallback, and any unknown
    language (including `ar`) falls back to Persian.
  - The language toggle also writes `user.lang` so bot messages and API errors
    match the UI. Direction is per language: `fa`/`ar` RTL, `en`/`ru`/`zh` LTR,
    implemented with logical CSS from phase 1.
- Offline: cache the last active subscription link/QR so the user can still connect.
- States: skeleton, empty, error, offline, pending for every screen.

### Backend (`api/miniapp.php`, `api/verify.php`, `api/utils.php`)

- Keep the existing action convention. Add/extend:
  - `wallet_topup` - create a `Payment_report` through the existing payment helpers
    and return either the enabled gateway URL or card-to-card details + receipt path;
    `payment_history` - list the caller's payments.
  - `renew` - reuse the extend flow (product/panel checks, pricing, atomic wallet
    debit, panel extend, rollback/refund on failure).
  - Idempotency: `purchase`, `renew`, `wallet_topup` and `usertest` accept a
    client-generated `Idempotency-Key` and return the original result on retry, so
    a double tap or a WebView reload cannot double-charge.
  - UI for existing actions: `service_toggle`, `edit_note`, `change_link`,
    `delete_expired`, `report_issue`, `ticket_status`, `usertest`, `terms`,
    `terms_accept`, `channel_check`, `feature_status`.
  - `service_toggle` may only flip a user-paused active service: the invoice must
    be active, unexpired, with remaining traffic, and no admin suspension flag.
  - Enforce terms/channel/feature gates on `purchase` where the setting requires it.
- Auth hardening:
  - Add `token_expires_at` to `user` (migration), set on `/verify`, checked and
    enforced in `miniapp.php`. Rotate the token only when it is empty or expired so
    several devices can share one valid token: update conditionally
    (`WHERE token IS NULL OR token = '' OR token_expires_at <= NOW()`) and re-read
    the row so two concurrent startup requests receive the same new token; add a
    logout endpoint that revokes it.
  - Add an `idempotency_keys` table (`UNIQUE(user_id, action, idempotency_key)`,
    stored JSON response, periodic TTL cleanup) in the same phase-1 migration as
    `rate_limits` and `user.token_expires_at`.
  - Rate limit `/verify` (per Telegram id + IP) using an indexed MySQL
    `rate_limits` table with periodic cleanup (APCu used when available); never
    trust `X-Forwarded-For` unless behind a configured proxy. Keep the existing
    24h `auth_date` max age and add a small future-clock-skew tolerance.
  - `logApiRequest()` in `miniapp.php` (secrets stripped).
  - Check panel `status`, `agent`, `hide_user` and type on all catalog reads.
  - Validate scalar types before use (reject arrays where strings/ints are expected).
  - Fix `languagechange()` being called before a user is known: load language per
    caller.
  - `mini_owns_service()` also filters invoice status to avoid duplicate historical
    usernames.
  - `usertest` restores `limit_usertest` if creation fails; strict hide_user compare.

### Phases

Backend hardening and the new API actions are phase 1 and ship to `main` as
backward-compatible PRs, so the frontend is never built against unhardened
endpoints.

1. Backend hardening + new API actions + tests (shipped early).
2. Foundation: `app-src` scaffold, theme/safe-area/host init, auth flow, layout and
   tabs, API client, i18n base.
3. Plans + Checkout (buying is the priority flow), including wallet-shortfall UX.
4. Services + Service detail + Home + Account (parity with today, better UX).
5. Wallet, support (one-way: submit + view status/admin answers; replying to a
   ticket is a later phase), referral, trial, terms/channel, language switch.
6. Cutover, final tests and release.

Each frontend phase ends with a verified build in `app-next/` and a green
regression suite.

### Rollout / cutover

- The current compiled app stays live for customers until the rebuild reaches
  parity. Frontend phases build to `app-next/` (served only for tester IDs via
  `?next=1`); the cutover swaps `app/` after phase 5. Safe backend changes ship
  independently first, keeping the old app API-compatible.
- Work happens on a `miniapp-rebuild` branch with one PR per phase; `main` keeps
  shipping bot fixes.

### Testing

- New `tests/miniapp_regression.php` (static) for auth expiry, gates, ownership,
  idempotency, action wiring, asset-manifest consistency (fails when `app-src/`
  changed without rebuilt `app/`) and no secrets in the bundle.
- Existing 23 suites must stay green; PHP lint for all changed files.
- Manual QA on Telegram iOS/Android/Desktop Web (RTL, safe areas, light/dark,
  external gateway return, card-to-card deep link).

## Migration / compatibility

- Existing tokens keep working: `token_expires_at` is NULL-tolerant (treated as
  valid until the next verify sets an expiry).
- The API keeps the `{status,msg,obj}` shape; new fields are additive.

## Decisions I made (correct me if wrong)

- Customer-flow priority: **buying first**, then managing, then wallet (you did not
  name one).
- shadcn/ui over Telegram UI (RTL-first, React 19, owned components).
- Dark-first but fully theme-driven.
- Rollout: keep the current app live; build to `app-next/`; cut over after phase 5
  (see Rollout / cutover).
- Languages: Persian complete, English complete, ru/zh best-effort with Persian
  fallback; the toggle writes `user.lang`.
- Support v1 is one-way (submit + read status/answers); ticket replies are later.
- Wallet top-up reuses the bot's already-enabled payment methods; no new gateway.
- **Checkout payment model (owner choice): wallet-first.** In-app purchase and
  renewal always pay from the wallet; when the balance is short, checkout opens the
  wallet top-up sheet (gateway or card-to-card) and then retries the purchase. No
  direct order payment, no order-status polling endpoint.

## Left to the builder

- Exact component inventory and sheet breakdowns.
- Which settings keys gate trial/terms/channel in the UI.
- Gateway URL construction details per provider.
- Icon set choices and motion timings.
- Wallet top-up pending reconciliation UX (how the app learns a gateway payment
  succeeded while it was closed: re-check on reopen via payment history).
