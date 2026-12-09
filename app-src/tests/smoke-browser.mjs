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
            browser_login_enabled: true,
            bot_username: 'ZaltiVPNbot',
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
      }, seed)
      await context.route('**/api/**', async (route) => {
        const request = route.request()
        const url = new URL(request.url())
        if (url.pathname.endsWith('/api/widget_verify')) {
          const body = request.postDataJSON() ?? {}
          state.widgetCalls.push(body)
          return route.fulfill({
            json: { status: true, msg: 'User verified', token: 'browser-token', user_id: '4242' },
          })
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

    await step('simulated widget callback stores token + owner and flips to ready', async () => {
      await login.evaluate(() => {
        window.__zaltiOnTelegramAuth({
          id: 4242,
          first_name: 'Test',
          username: 'tester',
          auth_date: Math.floor(Date.now() / 1000),
          hash: 'deadbeefcafe',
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
      assert.equal(String(state.widgetCalls[0].id), '4242')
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
