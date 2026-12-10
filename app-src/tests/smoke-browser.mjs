#!/usr/bin/env node
/**
 * Headless browser-mode smoke for the standalone-website feature.
 *
 * Same harness pattern as smoke.mjs (Vite dev server + mocked API routes),
 * but NO Telegram WebApp mock is injected: the app must boot as a normal
 * browser guest, log in through the (simulated) Login Widget callback, and
 * survive expiry/logout without leaving tokens in localStorage.
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-browser.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const PORT = 5199
const BASE_URL = `http://127.0.0.1:${PORT}`

async function loadPlaywright() {
  const candidates = [
    process.env.PLAYWRIGHT_MODULE,
    'playwright',
    '/root/3xui/frontend/node_modules/playwright/index.mjs',
  ].filter(Boolean)
  for (const candidate of candidates) {
    try {
      const module = await import(candidate)
      if (module.chromium) return module.chromium
    } catch {
      // Try the next candidate.
    }
  }
  throw new Error('Playwright not found. Install it in app-src or set PLAYWRIGHT_MODULE to its index.mjs.')
}

// ---------------------------------------------------------------------------
// Mock API state (shared, like smoke.mjs).
// ---------------------------------------------------------------------------
const state = {
  requests: [],
  widgetCalls: [],
  /** When set, miniapp answers requests carrying this bearer with 403. */
  expiredToken: null,
  /** When true, feature_status reports browser_login_enabled: false. */
  featureDisabled: false,
  /** When true, feature_status (enabled) omits the OIDC client id, so the
   *  widget must fall back to the t.me link. */
  oidcClientIdMissing: false,
  /** Gateway payment_url for the wallet_topup mock. */
  gatewayUrl: null,
}

function handleMiniapp(action, params, authorization) {
  // An expired/invalid bearer must be rejected with the exact auth 403 the
  // real server sends (api.ts re-verifies only on these two messages).
  if (authorization && state.expiredToken && authorization === `Bearer ${state.expiredToken}`) {
    return { status: 403, json: { status: false, msg: 'Token expired', obj: [] } }
  }
  switch (action) {
    case 'countries':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          obj: [{ id: 'p1', name: 'Iran', is_custom: false, is_username: true, is_note: true }],
        },
      }
    case 'categories':
      return {
        status: 200,
        json: { status: true, msg: 'Successful', obj: [{ id: 1, name: 'General' }] },
      }
    case 'time_ranges':
      return {
        status: 200,
        json: { status: true, msg: 'Successful', obj: [{ id: 0, name: '30 days', day: 30 }] },
      }
    case 'services':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          discount_entry: false,
          obj: [
            {
              id: 's1',
              name: 'Plan 30GB',
              description: null,
              price: '50000',
              traffic_gb: '30',
              time_days: 30,
              category_id: '1',
              country_id: 'p1',
              time_range_id: '30',
            },
          ],
        },
      }
    case 'custom_price':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          obj: { price: false, traffic_min: 0, traffic_max: 0, time_min: 0, time_max: 0 },
        },
      }
    case 'feature_status':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          obj: {
            toggle_service: true,
            edit_note: true,
            report_issue: true,
            delete_expired: true,
            change_link: true,
            ticket_status: true,
            channel_check: true,
            usertest: true,
            terms_required: false,
            terms_accepted: false,
            test_account_available: false,
            browser_login_enabled: !state.featureDisabled,
            bot_username: 'ZaltiVPNbot',
            // The OIDC client id is public (the Login Widget script tag
            // needs it in data-client-id). Present and non-empty when the
            // feature is enabled, unless the flag forces the missing case.
            browser_oidc_client_id: state.featureDisabled || state.oidcClientIdMissing
              ? ''
              : '998877665',
          },
        },
      }
    case 'terms':
      return {
        status: 200,
        json: { status: true, msg: 'Successful', obj: { text: '', required: false, accepted: false } },
      }
    case 'user_info':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          obj: {
            codeInvitation: '',
            balance: '125000',
            phone: null,
            count_order: 0,
            count_payment: 0,
            group_type: 'normal',
            time_join: '1403/01/01',
            affiliatescount: 0,
          },
        },
      }
    case 'logout':
      return { status: 200, json: { status: true, msg: 'Successful', obj: {} } }
    case 'wallet_topup':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          obj: {
            order_id: 'topup-order-1',
            method: 'zarinpal',
            payment_url: String(state.gatewayUrl ?? 'https://zarinpal.example/pay/123'),
            receipt_url: 'https://t.me/ZaltiVPNbot',
          },
        },
      }
    case 'purchase': {
      if (params.pay_method === 'card') {
        return {
          status: 200,
          json: {
            status: true,
            msg: 'Successful',
            obj: {
              order_id: 'card-order-1',
              invoice_id: 'inv-card-1',
              card_number: '6037991234567890',
              card_name: 'Mirza Support',
              amount: Number(params.price) || 50000,
              receipt_url: 'https://t.me/ZaltiVPNbot',
            },
          },
        }
      }
      return { status: 200, json: { status: true, msg: 'Successful', obj: { service: {} } } }
    }
    case 'order_status':
      return {
        status: 200,
        json: {
          status: true,
          msg: 'Successful',
          obj: {
            order_id: String(params.order_id ?? 'card-order-1'),
            invoice_id: 'inv-card-1',
            price: 50000,
            payment_status: 'pending',
            invoice_status: 'unpaid',
          },
        },
      }
    default:
      return { status: 200, json: { status: true, msg: 'Successful', obj: [] } }
  }
}

// ---------------------------------------------------------------------------
// Test runner
// ---------------------------------------------------------------------------
async function waitForServer(url, timeoutMs = 30_000) {
  const started = Date.now()
  while (Date.now() - started < timeoutMs) {
    try {
      const response = await fetch(url)
      if (response.ok) return
    } catch {
      // Not up yet.
    }
    await delay(250)
  }
  throw new Error(`Vite dev server did not start at ${url}`)
}

async function run() {
  const chromium = await loadPlaywright()
  const vite = spawn(
    path.join(appRoot, 'node_modules', '.bin', 'vite'),
    ['--host', '127.0.0.1', '--port', String(PORT), '--strictPort'],
    { cwd: appRoot, stdio: 'ignore' },
  )

  let browser
  const failures = []
  try {
    await waitForServer(`${BASE_URL}/`)
    browser = await chromium.launch({
      executablePath: process.env.CHROME_PATH ?? '/usr/bin/google-chrome',
      headless: true,
      args: ['--no-sandbox'],
    })

    const openContext = async (seed = {}) => {
      state.requests = []
      state.widgetCalls = []
      state.expiredToken = seed.expiredToken ?? null
      const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
        locale: 'en-US',
      })
      // No WebApp mock: the app must boot as a plain browser guest.
      await context.addInitScript((seeded) => {
        try {
          if (seeded.token) localStorage.setItem('mirza.miniapp.token', seeded.token)
          if (seeded.tokenOwner) localStorage.setItem('mirza.miniapp.token.owner', seeded.tokenOwner)
          localStorage.setItem('mirza.miniapp.lang.v2', 'en')
        } catch {
          // Opaque origins have no localStorage.
        }
        // Record window.open calls (the browser arms of openPaymentUrl /
        // openTelegramLink use it for t.me links). Override BEFORE any app
        // code runs so we capture the target without actually opening a tab.
        window.__opened = []
        const realOpen = window.open.bind(window)
        window.open = (url, target, features) => {
          window.__opened.push({ url: String(url ?? ''), target: String(target ?? ''), features: String(features ?? '') })
          // Do not actually open a real tab in the headless run.
          return null
        }
        // Keep the reference reachable for teardown if needed.
        window.__realOpen = realOpen
      }, seed)
      await context.route('**/api/**', async (route) => {
        const request = route.request()
        const url = new URL(request.url())
        if (url.pathname.endsWith('/api/widget_verify')) {
          // The OIDC widget_verify endpoint accepts {id_token} and nothing
          // else: the mock mirrors the server's 400 for a missing/empty
          // id_token so a regression to the legacy payload shape is caught.
          const body = request.postDataJSON() ?? {}
          state.widgetCalls.push(body)
          if (typeof body.id_token !== 'string' || body.id_token.trim() === '') {
            return route.fulfill({
              status: 400,
              json: { status: false, msg: 'Payload invalid', token: null },
            })
          }
          return route.fulfill({
            status: 200,
            json: { status: true, msg: 'User verified', token: 'browser-token', user_id: '4242' },
          })
        }
        if (url.pathname.endsWith('/api/widget_audit')) {
          // v1.10.5 lifecycle tracer: the login card fires fire-and-forget
          // POSTs (boot/click/callback/fetch/message/error). Record them so
          // the tracer itself is regression-covered; a 202 keeps the
          // swallow-on-error path quiet.
          state.widgetAuditCalls = state.widgetAuditCalls ?? []
          state.widgetAuditCalls.push(request.postDataJSON() ?? {})
          return route.fulfill({ status: 202, json: { status: true } })
        }
        if (url.pathname.endsWith('/api/verify')) {
          // Browser mode must never fall back to the Telegram initData flow.
          return route.fulfill({ status: 400, json: { status: false, msg: 'not mocked', token: null } })
        }
        if (!url.pathname.endsWith('/api/miniapp')) {
          return route.fulfill({ status: 404, json: { status: false, msg: 'not mocked' } })
        }
        const isPost = request.method() === 'POST'
        const body = isPost ? (request.postDataJSON() ?? {}) : {}
        const action = isPost ? body.actions : url.searchParams.get('actions')
        const params = isPost ? body : Object.fromEntries(url.searchParams.entries())
        state.requests.push({
          action,
          method: request.method(),
          params,
          authorization: request.headers()['authorization'] ?? null,
        })
        const result = handleMiniapp(action, params, request.headers()['authorization'] ?? null)
        return route.fulfill({ status: result.status, json: result.json })
      })
      const page = await context.newPage()
      return { context, page }
    }

    const step = async (name, fn) => {
      try {
        await fn()
        console.log(`ok   ${name}`)
      } catch (error) {
        failures.push({ name, error })
        console.log(`FAIL ${name}: ${error.message}`)
      }
    }

    // ------------------------------------------------------------------
    // 1. Guest boot: no token anywhere, no Telegram WebApp.
    // ------------------------------------------------------------------
    const { context: guestContext, page: guest } = await openContext()
    await guest.goto(`${BASE_URL}/`)

    await step('session boots to guest with no token, no WebApp', async () => {
      assert.equal(await guest.evaluate(() => Boolean(window.Telegram?.WebApp?.initData)), false)
      await guest.waitForFunction(() => window.__zaltiSession?.status === 'guest', null, {
        timeout: 15_000,
      })
      const session = await guest.evaluate(() => window.__zaltiSession)
      assert.equal(session.mode, 'browser')
      assert.equal(session.sessionExpired, false)
      // 'guest' is not the Telegram 'unauthenticated' arm: the open-in-
      // Telegram copy must not show on the public screens.
      const bodyText = await guest.locator('body').innerText()
      assert.ok(
        !/inside Telegram/i.test(bodyText),
        'open-in-Telegram copy leaked on / in browser guest mode',
      )
      await guest.goto(`${BASE_URL}/plans`)
      await guest.waitForFunction(() => window.__zaltiSession?.status === 'guest', null, {
        timeout: 15_000,
      })
      const plansText = await guest.locator('body').innerText()
      assert.ok(
        !/inside Telegram/i.test(plansText),
        'open-in-Telegram copy leaked on /plans in browser guest mode',
      )
    })
    await guestContext.close()

    // ------------------------------------------------------------------
    // 2. Simulated widget callback stores the token + owner.
    // ------------------------------------------------------------------
    const { context: loginContext, page: login } = await openContext()
    await login.goto(`${BASE_URL}/`)
    await login.waitForFunction(() => window.__zaltiOnTelegramAuth !== undefined, null, {
      timeout: 15_000,
    })

    await step('widget error callback shows the failure state and stores nothing', async () => {
      await login.evaluate(() => {
        window.__zaltiOnTelegramAuth({ error: 'popup_closed' })
      })
      await login.getByTestId('browser-auth-error').waitFor({ timeout: 15_000 })
      const stored = await login.evaluate(() => ({
        token: localStorage.getItem('mirza.miniapp.token'),
        status: window.__zaltiSession?.status,
      }))
      assert.equal(stored.token, null, 'an errored callback must not store a token')
      assert.equal(stored.status, 'guest', 'an errored callback must keep the guest session')
    })

    await step('simulated widget callback stores token + owner and flips to ready', async () => {
      // The OIDC callback shape: {id_token, user}. Only the id_token is
      // forwarded to the server; `user` is the decoded token (untrusted).
      await login.evaluate(() => {
        window.__zaltiOnTelegramAuth({
          id_token: 'simulated-id-token',
          user: { id: 4242, name: 'Test', preferred_username: 'tester' },
        })
      })
      await login.waitForFunction(() => window.__zaltiSession?.status === 'ready', null, {
        timeout: 15_000,
      })
      const stored = await login.evaluate(() => ({
        token: localStorage.getItem('mirza.miniapp.token'),
        owner: localStorage.getItem('mirza.miniapp.token.owner'),
      }))
      assert.equal(stored.token, 'browser-token')
      assert.equal(stored.owner, '4242')
      assert.equal(state.widgetCalls.length, 1)
      assert.equal(state.widgetCalls[0].id_token, 'simulated-id-token')
      // v1.10.5 lifecycle tracer: the card fires fire-and-forget POSTs the
      // moment the widget mounts (boot) and when the callback fires. The
      // mock records them in state.widgetAuditCalls; keepalive POSTs can
      // land a moment after the assertions above, so poll that array.
      const deadline = Date.now() + 5_000
      const auditEvents = () => (state.widgetAuditCalls ?? []).map((c) => c.event)
      while (
        !auditEvents().includes('boot') ||
        !auditEvents().includes('callback') ||
        Date.now() < deadline
      ) {
        if (auditEvents().includes('boot') && auditEvents().includes('callback')) break
        await new Promise((r) => setTimeout(r, 150))
      }
      assert.ok(auditEvents().includes('boot'), 'boot tracer event missing')
      assert.ok(auditEvents().includes('callback'), 'callback tracer event missing')
      assert.equal('hash' in state.widgetCalls[0], false, 'legacy HMAC fields must not be sent')
      assert.equal('auth_date' in state.widgetCalls[0], false, 'legacy HMAC fields must not be sent')
    })

    // ------------------------------------------------------------------
    // 4. Account logout clears both storage keys and returns to guest.
    // ------------------------------------------------------------------
    await step('account logout clears storage and returns to guest', async () => {
      await login.goto(`${BASE_URL}/account`)
      await login.getByTestId('account-section-logout').click()
      await login.getByRole('dialog').getByRole('button', { name: 'Log out' }).click()
      await login.waitForFunction(
        () =>
          localStorage.getItem('mirza.miniapp.token') === null &&
          localStorage.getItem('mirza.miniapp.token.owner') === null &&
          window.__zaltiSession?.status === 'guest',
        null,
        { timeout: 15_000 },
      )
    })
    await loginContext.close()

    // ------------------------------------------------------------------
    // 3. Expired token on a public screen: no reload, no loop.
    // ------------------------------------------------------------------
    const { context: expiredContext, page: expired } = await openContext({
      token: 'expired-token',
      expiredToken: 'expired-token',
    })
    await expired.goto(`${BASE_URL}/plans`)

    await step('expired-token 403 clears storage, refetches as guest, no loop', async () => {
      // Optimistic ready (stored token) turns into guest after the 403.
      await expired.waitForFunction(
        () =>
          window.__zaltiSession?.status === 'guest' && window.__zaltiSession?.sessionExpired === true,
        null,
        { timeout: 15_000 },
      )
      const stored = await expired.evaluate(() => ({
        token: localStorage.getItem('mirza.miniapp.token'),
        owner: localStorage.getItem('mirza.miniapp.token.owner'),
      }))
      assert.equal(stored.token, null, 'stale token must be removed from localStorage')
      assert.equal(stored.owner, null, 'stale owner must be removed from localStorage')
      // No request loop: the request count must settle and stop growing.
      await delay(1500)
      const first = state.requests.filter((request) => request.action === 'countries').length
      assert.ok(first <= 3, `countries was requested ${first} times (loop?)`)
      await delay(2000)
      const second = state.requests.filter((request) => request.action === 'countries').length
      assert.equal(second, first, 'countries requests kept growing (request loop)')
    })
    await expiredContext.close()

    // ------------------------------------------------------------------
    // Task 7: guest catalog, login wall, widget script, purchase gating.
    // ------------------------------------------------------------------
    const { context: catalogContext, page: catalog } = await openContext()
    await catalog.goto(`${BASE_URL}/plans`)

    await step('guest /plans renders prices header-less, no required login wall', async () => {
      await catalog.getByText('Iran').first().click()
      await catalog.getByText('Plan 30GB').waitFor()
      assert.ok(
        state.requests.some((request) => request.action === 'countries' && request.authorization === null),
        'guest countries request was not sent header-less',
      )
      assert.ok(
        state.requests.every((request) => request.authorization === null),
        'a guest request carried an Authorization header',
      )
      const text = await catalog.locator('body').innerText()
      assert.ok(!/Login required/i.test(text), 'login wall copy leaked on the guest catalog')
    })

    await step('guest purchase CTA surfaces the login wall and sends no purchase', async () => {
      await catalog.getByText('Plan 30GB').click()
      await catalog.getByText('Login required', { exact: true }).waitFor()
      assert.equal(
        state.requests.filter((request) => request.action === 'purchase').length,
        0,
        'guest purchase request was sent',
      )
    })

    await step('wallet shows the login wall, not the open-in-Telegram copy', async () => {
      await catalog.goto(`${BASE_URL}/wallet`)
      await catalog.getByText('Login required', { exact: true }).waitFor()
      const text = await catalog.locator('body').innerText()
      assert.ok(
        !/Open this app inside Telegram/i.test(text),
        'open-in-Telegram copy leaked in browser guest mode',
      )
    })

    await step('widget script is injected once and re-injected after remount', async () => {
      // The OIDC script tag: data-client-id from feature_status, the app's
      // callback global, write access, and the current locale.
      const widgetTag = 'script[data-client-id="998877665"][data-request-access="write"][data-lang="en"][src="https://telegram.org/js/telegram-login.js"]'
      // A <script> tag never has a layout box: wait for attachment, not visibility.
      await catalog.locator(widgetTag).waitFor({ state: 'attached' })
      assert.equal(await catalog.locator(widgetTag).count(), 1)
      // The global the widget emits must be the one the app registered, and
      // the legacy misspelled spelling must not exist at all.
      const onauth = await catalog.locator(widgetTag).getAttribute('data-onauth')
      assert.equal(onauth, 'window.__zaltiOnTelegramAuth')
      const registered = await catalog.evaluate(() => ({
        emitsGlobal: typeof window.__zaltiOnTelegramAuth === 'function',
        legacyGlobal: typeof window.__zalliOnTelegramAuth === 'undefined',
      }))
      assert.ok(registered.emitsGlobal, 'registered global is not the one the widget emits')
      assert.ok(registered.legacyGlobal, 'legacy misspelled global is still registered')
      // The library wires document-level click delegation to a
      // `.tg-auth-button` element; the wall must provide it in the slot.
      const widgetButton = catalog.locator('[data-testid="browser-widget-slot"] .tg-auth-button')
      await widgetButton.waitFor({ state: 'attached' })
      assert.equal(await widgetButton.count(), 1, 'the login button is missing from the slot')
      assert.equal(await widgetButton.first().textContent(), 'Sign in with Telegram')
      // Unmount (plans CTA) -> another mount (wallet wall) -> re-injected.
      await catalog.goto(`${BASE_URL}/plans`)
      await catalog.getByText('Iran').first().waitFor()
      await catalog.goto(`${BASE_URL}/wallet`)
      await catalog.getByText('Login required', { exact: true }).waitFor()
      await catalog.locator(widgetTag).waitFor({ state: 'attached' })
      assert.equal(await catalog.locator(widgetTag).count(), 1, 'stale widget flag blocked re-injection')
      assert.equal(await catalog.locator('[data-testid="browser-widget-slot"] .tg-auth-button').count(), 1, 'stale button left behind on remount')
    })

    await step('after the widget callback the catalog refetches personalized, route kept', async () => {
      // The catalog must be observed when the callback fires: run it on /plans.
      await catalog.goto(`${BASE_URL}/plans`)
      await catalog.getByText('Iran').first().waitFor()
      await catalog.evaluate(() => {
        window.__zaltiOnTelegramAuth({
          id_token: 'simulated-id-token',
          user: { id: 4242, name: 'Test', preferred_username: 'tester' },
        })
      })
      await catalog.waitForFunction(() => window.__zaltiSession?.status === 'ready', null, {
        timeout: 15_000,
      })
      assert.equal(catalog.url(), `${BASE_URL}/plans`, 'login navigated away from the current route')
      // The invalidated catalog refetch must now carry the bearer token.
      const start = Date.now()
      let personalized = false
      while (Date.now() - start < 15_000) {
        const countriesCalls = state.requests.filter((request) => request.action === 'countries')
        personalized = countriesCalls.some((request) => request.authorization === 'Bearer browser-token')
        if (personalized) break
        await delay(200)
      }
      assert.ok(personalized, 'catalog did not refetch with the widget token')
    })
    await catalogContext.close()

    await step('disabled feature_status renders the t.me fallback instead of the widget', async () => {
      state.featureDisabled = true
      const { context: disabledContext, page: disabled } = await openContext()
      await disabled.goto(`${BASE_URL}/wallet`)
      await disabled.getByTestId('browser-bot-fallback').waitFor()
      assert.equal(
        await disabled.getByTestId('browser-bot-fallback').getAttribute('href'),
        'https://t.me/ZaltiVPNbot',
      )
      assert.equal(
        await disabled.locator('script[data-client-id]').count(),
        0,
        'widget script injected while the feature is disabled',
      )
      assert.equal(
        await disabled.locator('.tg-auth-button').count(),
        0,
        'widget button rendered while the feature is disabled',
      )
      await disabledContext.close()
      state.featureDisabled = false
    })

    await step('enabled without an OIDC client id falls back to t.me, no script', async () => {
      state.oidcClientIdMissing = true
      const { context: noClientContext, page: noClient } = await openContext()
      await noClient.goto(`${BASE_URL}/wallet`)
      await noClient.getByTestId('browser-bot-fallback').waitFor()
      assert.equal(
        await noClient.getByTestId('browser-bot-fallback').getAttribute('href'),
        'https://t.me/ZaltiVPNbot',
      )
      assert.equal(
        await noClient.locator('script[data-client-id]').count(),
        0,
        'widget script injected without a client id',
      )
      assert.equal(
        await noClient.locator('.tg-auth-button').count(),
        0,
        'widget button rendered without a client id',
      )
      await noClientContext.close()
      state.oidcClientIdMissing = false
    })

    // ------------------------------------------------------------------
    // Task 8: browser checkout — same-tab gateway, direct t.me, DOM button.
    // ------------------------------------------------------------------
    // openPaymentUrl (browser arm) accepts only absolute https: URLs, so the
    // stub gateway must be https and is served by a route (no real network).
    state.gatewayUrl = 'https://gateway-stub.example/pay/123'
    const { context: checkoutContext, page: checkout } = await openContext({
      token: 'browser-token',
      tokenOwner: '4242',
    })
    await checkoutContext.route('https://gateway-stub.example/**', (route) =>
      route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><html><head><title>gateway stub</title></head><body>gateway-stub</body></html>',
      }),
    )

    await step('wallet top-up navigates the gateway same-tab (no _blank)', async () => {
      await checkout.goto(`${BASE_URL}/wallet`)
      await checkout.getByRole('button', { name: 'Top up', exact: true }).click()
      await checkout.locator('#topup-amount').fill('50000')
      await checkout.getByRole('button', { name: 'Continue to payment' }).click()
      // openPaymentUrl (browser arm) sets location.href -> same-tab navigation.
      await checkout.waitForURL(/gateway-stub\.example/, { timeout: 15_000 })
      assert.equal(checkoutContext.pages().length, 1, 'a popup opened instead of same-tab navigation')
    })
    await checkoutContext.close()

    const { context: cardContext, page: card } = await openContext({
      token: 'browser-token',
      tokenOwner: '4242',
    })
    // Spy on WebApp MainButton methods (no-op while no shim is present, but
    // pins "MainButton is never touched" if a host ever loads the shim).
    await cardContext.addInitScript(() => {
      window.__mainButtonCalls = 0
      const webApp = window.Telegram?.WebApp
      if (webApp?.MainButton) {
        for (const method of ['show', 'hide', 'setText', 'enable', 'disable', 'showProgress', 'hideProgress', 'onClick']) {
          const original = webApp.MainButton[method]
          webApp.MainButton[method] = (...args) => {
            window.__mainButtonCalls += 1
            return original?.apply(webApp.MainButton, args)
          }
        }
      }
    })

    await step('card receipt button opens t.me via window.open; order_status polls in-page', async () => {
      await card.goto(`${BASE_URL}/plans`)
      await card.getByText('Iran').first().click()
      await card.getByText('Plan 30GB').click()
      // The browser renders the in-page DOM primary button (not a MainButton).
      await card.getByRole('dialog').waitFor()
      await card.getByRole('button', { name: /Pay .*card-to-card/ }).click()
      const cardDialog = card.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Continue and get card details' }).click()
      await cardDialog.getByText('6037 9912 3456 7890', { exact: true }).waitFor()
      await cardDialog.getByRole('button', { name: 'Send receipt in bot' }).click()
      const opened = await card.evaluate(() => window.__opened)
      const featureList = (entry) => String(entry.features ?? '').split(',').map((part) => part.trim())
      assert.ok(
        opened.some(
          (entry) =>
            entry.url === 'https://t.me/ZaltiVPNbot' &&
            entry.target === '_blank' &&
            featureList(entry).includes('noopener') &&
            featureList(entry).includes('noreferrer'),
        ),
        't.me receipt link was not opened via window.open(_blank, noopener+noreferrer)',
      )
      // "Check status" drives the in-page order_status poll.
      await cardDialog.getByRole('button', { name: 'Check status' }).click()
      const sawStatus = Date.now()
      while (
        !state.requests.some((request) => request.action === 'order_status') &&
        Date.now() - sawStatus < 10_000
      ) {
        await delay(100)
      }
      assert.ok(
        state.requests.some((request) => request.action === 'order_status'),
        'order_status poll was not observed in-page',
      )
    })

    await step('browser checkout DOM button is wired and MainButton is never touched', async () => {
      // The card flow above drove the in-page DOM buttons. The WebApp MainButton
      // (used in Telegram mode) must never have been touched in browser mode.
      const mainButtonCalls = await card.evaluate(() => window.__mainButtonCalls ?? 0)
      assert.equal(mainButtonCalls, 0, 'WebApp MainButton was touched in browser mode')
      // The in-page DOM primary/secondary buttons rendered (correction 2):
      // no production change to checkout-sheet.tsx was needed.
      assert.ok(
        state.requests.some((request) => request.action === 'purchase' && request.params?.pay_method === 'card'),
        'card purchase was not driven through the DOM checkout',
      )
    })
    await cardContext.close()
  } finally {
    if (browser) await browser.close()
    vite.kill('SIGTERM')
  }

  if (failures.length > 0) {
    console.error(`\n${failures.length} browser smoke step(s) failed.`)
    process.exitCode = 1
  } else {
    console.log('\nAll browser smoke steps passed.')
  }
}

run().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
