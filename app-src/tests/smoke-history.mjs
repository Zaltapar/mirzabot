#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the History screen.
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives: the orders tab (chips, merged rows, load more, empty, error + retry,
 * pull-to-refresh), the payments tab (chips, load more, refunded state) and
 * both languages (fa RTL with Persian digits, en LTR).
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-history.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const PORT = 5196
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
  throw new Error(
    'Playwright not found. Install it in app-src or set PLAYWRIGHT_MODULE to its index.mjs.',
  )
}

// ---------------------------------------------------------------------------
// Mock API state
// ---------------------------------------------------------------------------
const state = {
  requests: [],
  orderFail: false,
  duplicateOrders: false,
  orders: Array.from({ length: 12 }, (_, index) => {
    const i = index + 1
    const status = i === 1 ? 'unpaid' : i === 2 ? 'expired' : i === 3 ? 'removed' : i === 4 ? 'on_hold' : 'active'
    return {
      kind: i % 3 === 0 ? 'service' : 'invoice',
      id: i % 3 === 0 ? String(100 + i) : `INV-${i}`,
      username: `order_user_${i}`,
      product: i % 3 === 0 ? 'extend_user' : `Plan ${i}`,
      price: i * 10000,
      status,
      // A numeric Unix timestamp and legacy text dates must render in the
      // same English order (year/month/day).
      time: i === 7 ? '1717230600' : '2024/06/01 12:00:00',
      pending: status === 'unpaid',
    }
  }),
  payments: Array.from({ length: 12 }, (_, index) => {
    const i = index + 1
    const status = i === 1 ? 'paid' : i === 2 ? 'Unpaid' : i === 3 ? 'waiting' : i === 4 ? 'reject' : i === 5 ? 'paid' : 'paid'
    return {
      id_order: `PAY-${i}`,
      price: String(i * 5000),
      Payment_Method: i % 2 === 0 ? 'cart to cart' : 'zarinpal',
      payment_Status: status,
      time: '2024/06/01 12:00:00',
      reconciled: null,
      refunded_at: i === 5 ? '2024/06/02 12:00:00' : null,
    }
  }),
}

function paginate(rows, params, duplicateFirstRow = false) {
  const page = Math.max(1, Number(params.page) || 1)
  const limit = Math.min(10, Math.max(1, Number(params.limit) || 10))
  const slice = rows.slice((page - 1) * limit, page * limit)
  // Simulates an offset page over a list that re-sorted: the last row of the
  // previous page appears again at the top of this one.
  if (duplicateFirstRow && page > 1 && slice.length > 0) {
    const previous = rows[(page - 1) * limit - 1]
    if (previous) slice.unshift(previous)
  }
  return {
    slice,
    meta: {
      currentPage: page,
      totalPages: rows.length > 0 ? Math.ceil(rows.length / limit) : 0,
      totalItems: rows.length,
      limit,
    },
  }
}

function handleAction(action, params) {
  switch (action) {
    case 'order_history': {
      if (state.orderFail) {
        return { httpStatus: 500, body: { status: false, msg: 'Server error', obj: [] } }
      }
      const status = String(params.status ?? '')
      const rows =
        status === ''
          ? state.orders
          : status === 'pending'
            ? state.orders.filter((row) => row.pending)
            : state.orders.filter((row) => row.status === status)
      const { slice, meta } = paginate(rows, params, state.duplicateOrders)
      return { body: { status: true, msg: 'Successful', obj: slice, meta } }
    }
    case 'payment_history': {
      const status = String(params.status ?? '')
      const isRefunded = (row) => Boolean(String(row.refunded_at ?? '').trim())
      const lower = (row) => row.payment_Status.toLowerCase()
      const rows =
        status === ''
          ? state.payments
          : status === 'pending'
            ? state.payments.filter((row) => ['unpaid', 'waiting'].includes(lower(row)) && !isRefunded(row))
            : status === 'paid'
              ? state.payments.filter((row) => lower(row) === 'paid' && !isRefunded(row))
              : status === 'failed'
                ? state.payments.filter((row) => ['reject', 'rejected', 'expire'].includes(lower(row)))
                : status === 'refunded'
                  ? state.payments.filter(isRefunded)
                  : state.payments.filter((row) => lower(row) === status)
      const { slice, meta } = paginate(rows, params)
      return { body: { status: true, msg: 'Successful', obj: slice, meta } }
    }
    default:
      return { body: { status: false, msg: `Unmocked action: ${action}`, obj: {} } }
  }
}

// ---------------------------------------------------------------------------
// Telegram WebApp mock injected before the app bundle runs.
// ---------------------------------------------------------------------------
function mockTelegram() {
  window.__test = { copied: [], openedLinks: [], haptics: [], closed: false, swipes: [] }
  window.Telegram = {
    WebApp: {
      initData:
        'query_id=smoke&user=%7B%22id%22%3A12345%2C%22first_name%22%3A%22Test%22%2C%22last_name%22%3A%22User%22%2C%22username%22%3A%22testuser%22%7D&hash=smoke',
      initDataUnsafe: {
        user: { id: 12345, first_name: 'Test', last_name: 'User', username: 'testuser' },
      },
      themeParams: {
        bg_color: '#f4f6fb',
        text_color: '#0f172a',
        hint_color: '#64748b',
        link_color: '#2563eb',
        button_color: '#2563eb',
        button_text_color: '#ffffff',
        secondary_bg_color: '#ffffff',
        section_bg_color: '#ffffff',
        section_separator_color: '#e2e8f0',
        destructive_text_color: '#dc2626',
      },
      colorScheme: 'light',
      platform: 'android',
      version: '8.0',
      viewportHeight: 844,
      viewportStableHeight: 844,
      isExpanded: true,
      safeAreaInset: { top: 0, right: 0, bottom: 0, left: 0 },
      contentSafeAreaInset: { top: 0, right: 0, bottom: 0, left: 0 },
      ready() {},
      expand() {},
      close() {
        window.__test.closed = true
      },
      openLink(url) {
        window.__test.openedLinks.push(url)
      },
      openTelegramLink(url) {
        window.__test.openedLinks.push(url)
      },
      onEvent() {},
      offEvent() {},
      disableVerticalSwipes() {
        window.__test.swipes.push('disable')
      },
      enableVerticalSwipes() {
        window.__test.swipes.push('enable')
      },
      BackButton: { show() {}, hide() {}, onClick() {}, offClick() {} },
      MainButton: {
        setText() {},
        show() {},
        hide() {},
        enable() {},
        disable() {},
        showProgress() {},
        hideProgress() {},
        onClick() {},
        offClick() {},
      },
      HapticFeedback: {
        impactOccurred(style) {
          window.__test.haptics.push(`impact:${style}`)
        },
        notificationOccurred(type) {
          window.__test.haptics.push(`notification:${type}`)
        },
        selectionChanged() {
          window.__test.haptics.push('selection')
        },
      },
    },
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
  const screenshotDir = process.env.SMOKE_SCREENSHOTS
  if (screenshotDir) fs.mkdirSync(screenshotDir, { recursive: true })
  const snap = async (page, name) => {
    if (!screenshotDir) return
    await page.screenshot({ path: path.join(screenshotDir, `${name}.png`), fullPage: true })
  }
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

    const openContext = async (lang) => {
      const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
        locale: lang === 'fa' ? 'fa-IR' : 'en-US',
      })
      await context.addInitScript(mockTelegram)
      await context.addInitScript((value) => {
        try {
          localStorage.setItem('mirza.miniapp.lang.v2', value)
        } catch {
          // Opaque origins have no localStorage.
        }
      }, lang)
      await context.route('**/api/**', async (route) => {
        const request = route.request()
        const url = new URL(request.url())
        if (url.pathname.endsWith('/api/verify')) {
          return route.fulfill({ json: { status: true, token: 'smoke-token' } })
        }
        if (!url.pathname.endsWith('/api/miniapp')) {
          return route.fulfill({ status: 404, json: { status: false, msg: 'not mocked' } })
        }
        const isPost = request.method() === 'POST'
        const body = isPost ? (request.postDataJSON() ?? {}) : {}
        const action = isPost ? body.actions : url.searchParams.get('actions')
        const params = isPost ? body : Object.fromEntries(url.searchParams.entries())
        state.requests.push({ action, method: request.method(), params })
        const result = handleAction(action, params)
        return route.fulfill({
          status: result.httpStatus ?? 200,
          json: result.body,
        })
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
    // English / LTR
    // ------------------------------------------------------------------
    const { context: enContext, page: en } = await openContext('en')
    await en.goto(`${BASE_URL}/history`)

    await step('orders tab lists merged orders with chips and Gregorian dates', async () => {
      assert.equal(await en.evaluate(() => document.documentElement.dir), 'ltr')
      await en.getByRole('heading', { name: 'History' }).waitFor()
      await en.getByRole('tab', { name: 'Orders' }).waitFor()
      await en.getByRole('tab', { name: 'Payments' }).waitFor()
      assert.equal(await en.getByRole('tab', { name: 'Orders' }).getAttribute('aria-selected'), 'true')
      for (const chip of ['All', 'Pending', 'Active', 'Expired', 'Removed']) {
        await en.getByRole('group', { name: 'Orders' }).getByRole('button', { name: chip }).waitFor()
      }
      await en.getByText('order_user_1', { exact: true }).waitFor()
      await en.getByText('Plan 1', { exact: true }).waitFor()
      await en.getByText('Service renewal', { exact: true }).first().waitFor()
      await en.getByText('2024/06/01', { exact: false }).first().waitFor()
      // M5: the numeric timestamp and the legacy text date both render as
      // year/month/day in English, never a mixed day/month/year.
      await en.getByText('2024/06/01', { exact: true }).waitFor()
      assert.equal(await en.getByText(/01\/06\/2024/).count(), 0)
      // M10: the screen registers an in-page back affordance (and the native
      // Telegram BackButton through the same handler).
      await en.getByRole('button', { name: 'Back' }).waitFor()
      const list = en.locator('main ul')
      await list.getByText('Unpaid', { exact: true }).waitFor()
      await list.getByText('Expired', { exact: true }).waitFor()
      await list.getByText('Removed', { exact: true }).waitFor()
      assert.equal(await en.locator('bdi[dir="ltr"]').count() > 0, true)
      await snap(en, 'history-orders-en')
    })

    await step('orders chips re-query with the status filter', async () => {
      const group = en.getByRole('group', { name: 'Orders' })
      await group.getByRole('button', { name: 'Pending' }).click()
      await en.getByText('order_user_1', { exact: true }).waitFor()
      await en.getByText('order_user_2', { exact: true }).waitFor({ state: 'detached' })
      assert.ok(
        state.requests.some(
          (request) => request.action === 'order_history' && request.params.status === 'pending',
        ),
        'order_history was not called with status=pending',
      )
      assert.equal(await group.getByRole('button', { name: 'Pending' }).getAttribute('aria-pressed'), 'true')
    })

    await step('orders empty state for a filter without rows', async () => {
      const group = en.getByRole('group', { name: 'Orders' })
      state.orders = state.orders.filter((row) => row.status !== 'removed')
      await group.getByRole('button', { name: 'Removed' }).click()
      await en.getByText('Nothing with this status', { exact: true }).waitFor()
      await en.getByText('Change the status filter.', { exact: true }).waitFor()
      await en.getByRole('button', { name: 'All', exact: true }).last().click()
      await en.getByText('order_user_2', { exact: true }).waitFor()
    })

    await step('orders load more fetches the next page', async () => {
      // The removed row was dropped earlier, so 11 rows remain: page 1 has 10
      // and page 2 the last one.
      await en.reload()
      await en.getByRole('button', { name: 'Load more' }).waitFor()
      const before = await en.locator('main ul li').count()
      assert.equal(before, 10)
      // Page 2 repeats page 1's last row: the list must dedupe it instead of
      // rendering a duplicate key.
      state.duplicateOrders = true
      await en.getByRole('button', { name: 'Load more' }).click()
      await en.getByText('Everything is loaded', { exact: true }).waitFor()
      state.duplicateOrders = false
      assert.equal(await en.locator('main ul li').count(), 11)
      assert.ok(
        state.requests.some(
          (request) => request.action === 'order_history' && Number(request.params.page) === 2,
        ),
        'order_history page 2 was not requested',
      )
    })

    await step('orders error shows retry and recovers', async () => {
      state.orderFail = true
      await en.getByRole('group', { name: 'Orders' }).getByRole('button', { name: 'Expired' }).click()
      await en.getByRole('button', { name: 'Try again' }).waitFor()
      state.orderFail = false
      await en.getByRole('button', { name: 'Try again' }).click()
      await en.getByText('order_user_2', { exact: true }).waitFor()
    })

    await step('orders pull-to-refresh refetches', async () => {
      // Back to the full list: the pull target must be tall enough to touch.
      await en.getByRole('group', { name: 'Orders' }).getByRole('button', { name: 'All', exact: true }).click()
      await en.getByText('order_user_1', { exact: true }).waitFor()
      await en.evaluate(() => window.scrollTo(0, 0))
      const before = state.requests.filter((request) => request.action === 'order_history').length
      const client = await en.context().newCDPSession(en)
      await client.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [{ x: 195, y: 500 }],
      })
      for (const y of [540, 580, 620, 660, 700]) {
        await client.send('Input.dispatchTouchEvent', {
          type: 'touchMove',
          touchPoints: [{ x: 195, y }],
        })
        await delay(30)
      }
      await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] })
      await en.waitForFunction(() => window.__test.swipes.includes('enable'))
      await delay(200)
      assert.ok(
        state.requests.filter((request) => request.action === 'order_history').length > before,
        'pull-to-refresh did not refetch order_history',
      )
      await client.detach()
    })

    await step('payments tab lists payments with chips and load more', async () => {
      await en.getByRole('tab', { name: 'Payments' }).click()
      await en.waitForFunction(() => window.location.search.includes('tab=payments'))
      const group = en.getByRole('group', { name: 'Payments' })
      for (const chip of ['All', 'Pending', 'Paid', 'Failed', 'Refunded']) {
        await group.getByRole('button', { name: chip }).waitFor()
      }
      await en.getByText('PAY-1', { exact: true }).waitFor()
      await en.getByText('Refunded', { exact: true }).first().waitFor()
      await en.getByText('Load more', { exact: true }).waitFor()
      const before = await en.locator('main ul li').count()
      assert.equal(before, 10)
      await en.getByText('Load more', { exact: true }).click()
      await en.getByText('Everything is loaded', { exact: true }).waitFor()
      assert.equal(await en.locator('main ul li').count(), 12)
    })

    await step('payments refunded chip filters to refunded rows', async () => {
      const group = en.getByRole('group', { name: 'Payments' })
      await group.getByRole('button', { name: 'Refunded' }).click()
      await en.getByText('PAY-5', { exact: true }).waitFor()
      await en.getByText('PAY-1', { exact: true }).waitFor({ state: 'detached' })
      assert.ok(
        state.requests.some(
          (request) => request.action === 'payment_history' && request.params.status === 'refunded',
        ),
        'payment_history was not called with status=refunded',
      )
    })

    await enContext.close()

    // ------------------------------------------------------------------
    // Persian / RTL
    // ------------------------------------------------------------------
    const { context: faContext, page: fa } = await openContext('fa')
    // M11: add-on rows whose types need localized labels; custom_service is a
    // free subscription-link attachment, not an active paid order.
    state.orders.unshift(
      {
        kind: 'service',
        id: '200',
        username: 'link_attach_user',
        product: 'custom_service',
        price: 0,
        status: 'active',
        time: '2024/06/01 12:00:00',
        pending: false,
      },
      {
        kind: 'service',
        id: '201',
        username: 'extra_user',
        product: 'extra_not_user',
        price: 5000,
        status: 'active',
        time: '2024/06/01 12:00:00',
        pending: false,
      },
    )
    await fa.goto(`${BASE_URL}/history`)

    await step('orders render RTL in Persian with Persian digits', async () => {
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      assert.equal(await fa.evaluate(() => document.documentElement.lang), 'fa')
      await fa.getByRole('heading', { name: 'تاریخچه' }).waitFor()
      await fa.getByRole('tab', { name: 'سفارش‌ها' }).waitFor()
      await fa.getByRole('tab', { name: 'پرداخت‌ها' }).waitFor()
      await fa.getByRole('button', { name: 'همه', exact: true }).first().waitFor()
      await fa.getByText('order_user_1', { exact: true }).waitFor()
      // M11: add-on types are translated and the free sublink attachment is a
      // muted attachment instead of an active order.
      await fa.getByText('پیوست لینک اشتراک', { exact: true }).waitFor()
      await fa.getByText('حجم اضافه سرویس', { exact: true }).waitFor()
      await fa.getByText('پیوست', { exact: true }).waitFor()
      assert.match(await fa.locator('body').innerText(), /[۰-۹]/, 'expected Persian digits')
      assert.match(
        await fa.locator('body').innerText(),
        /[۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2}/,
        'expected a Jalali date',
      )
      await snap(fa, 'history-orders-fa')
    })

    await step('payments render RTL in Persian', async () => {
      await fa.getByRole('tab', { name: 'پرداخت‌ها' }).click()
      await fa.waitForFunction(() => window.location.search.includes('tab=payments'))
      await fa.getByText('PAY-1', { exact: true }).waitFor()
      await fa.getByText('زرین‌پال', { exact: true }).first().waitFor()
      assert.match(await fa.locator('body').innerText(), /[۰-۹]/)
      await snap(fa, 'history-payments-fa')
    })
    await faContext.close()
  } finally {
    if (browser) await browser.close()
    vite.kill('SIGTERM')
  }

  if (failures.length > 0) {
    console.error(`\n${failures.length} smoke step(s) failed.`)
    process.exitCode = 1
  } else {
    console.log('\nAll smoke steps passed.')
  }
}

run().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
