#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the representative console.
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives a representative user through: home/account entry -> /agent ->
 * overview (limits, sales bot, stats) -> customers (search, load more, wallet
 * sheet, pull-to-refresh) -> deposits (totals, status chips, load more) ->
 * settings (naming + price saves), in English (LTR) and Persian (RTL), then
 * checks that a normal user never sees the entry.
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-agent-console.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import { fileURLToPath } from 'node:url'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const PORT = 5197
const BASE_URL = `http://127.0.0.1:${PORT}`
/** Simulated server page size for the customer and deposit lists. */
const PAGE_SIZE = 2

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
// Mock API state (mutated by the mutation actions, like the PHP handlers).
// ---------------------------------------------------------------------------
const state = {
  isAgent: true,
  agent: 'n',
  naming: 'none',
  prices: { pricevolume: 500, pricetime: 300, minpricevolume: 100, minpricetime: 50 },
  customers: [
    { customer_id: '111222333', orders: 3, paid_sum: 240000, last_activity: 1765000000 },
    { customer_id: '444555666', orders: 1, paid_sum: 80000, last_activity: 1764000000 },
    { customer_id: '777888999', orders: 2, paid_sum: 150000, last_activity: null },
  ],
  deposits: [
    {
      id_order: 'DEP-0001',
      price: 100000,
      payment_Status: 'paid',
      time: '2026/12/01 10:00:00',
      Payment_Method: 'zarinpal',
    },
    {
      id_order: 'DEP-0002',
      price: 50000,
      payment_Status: 'waiting',
      time: '2026/12/02 11:00:00',
      Payment_Method: 'cart to cart',
    },
    {
      id_order: 'DEP-0003',
      price: 20000,
      payment_Status: 'Unpaid',
      time: '2026/12/03 12:00:00',
      Payment_Method: 'variza',
    },
  ],
  requests: [],
}

function userInfo() {
  return {
    status: true,
    msg: 'Successful',
    obj: {
      codeInvitation: 'invite123',
      balance: '900000',
      phone: '09120000000',
      count_order: 4,
      count_payment: 2,
      // A localized label: the console must never be gated on this.
      group_type: state.isAgent ? 'Representative' : 'Normal',
      agent: state.agent,
      is_agent: state.isAgent,
      time_join: '1403/01/01',
      affiliatescount: 0,
    },
  }
}

function salesSeries() {
  return Array.from({ length: 14 }, (_, index) => {
    const date = new Date(Date.now() - (13 - index) * 86400000)
    return {
      date: date.toISOString().slice(0, 10),
      orders: index % 4,
      amount: index * 10000,
    }
  })
}

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return userInfo()
    case 'feature_status':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          toggle_service: true,
          edit_note: true,
          report_issue: true,
          delete_expired: true,
          change_link: true,
          ticket_status: true,
          channel_check: false,
          usertest: false,
          terms_required: false,
          terms_accepted: true,
          test_account_available: false,
        },
      }
    case 'invoices':
      return { status: true, msg: 'Successful', obj: [], meta: { currentPage: 1, totalPages: 0, totalItems: 0, limit: 10 } }
    case 'agent_overview':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          agent: state.agent,
          is_agent: true,
          balance: 1250000,
          expire: 1790000000,
          pricediscount: 10,
          maxbuyagent: 500000,
          namecustom: state.naming,
          register: 1700000000,
          botsaz: {
            username: 'mirza_sales_bot',
            exists: true,
            webhook_configured: true,
            time: 1700000000,
          },
          sale_limits: {
            min: 10000,
            max: 500000,
            period: 'monthly',
            cap: 5000000,
            current: 1200000,
            remaining: 3800000,
          },
        },
      }
    case 'agent_stats':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          period: 'monthly',
          turnover: 1234000,
          orders: 12,
          active_services: 8,
          customers: state.customers.length,
          deposits: { confirmed_sum: 400000, pending_count: 1, pending_sum: 50000 },
          series: salesSeries(),
        },
      }
    case 'agent_customers': {
      const q = String(params.q ?? '')
      const page = Math.max(1, Number(params.page) || 1)
      const filtered = state.customers.filter((item) => item.customer_id.startsWith(q))
      const start = (page - 1) * PAGE_SIZE
      return {
        status: true,
        msg: 'Successful',
        obj: {
          q,
          page,
          limit: PAGE_SIZE,
          total: filtered.length,
          total_pages: Math.ceil(filtered.length / PAGE_SIZE),
          items: filtered.slice(start, start + PAGE_SIZE),
        },
      }
    }
    case 'agent_customer': {
      const customerId = String(params.customer_id ?? '')
      return {
        status: true,
        msg: 'Successful',
        obj: {
          customer_id: customerId,
          balance: 48000,
          invoices: [
            {
              id_invoice: 'INV-1',
              username: 'svc_one',
              status: 'active',
              location: 'panel-a',
              time_sell: '1765000000',
              note: 'first service',
              volume: '30',
              service_time: '30',
              price: 120000,
            },
            {
              id_invoice: 'INV-2',
              username: 'svc_two',
              status: 'end_of_time',
              location: 'panel-a',
              time_sell: '1403/09/01 12:00:00',
              note: '',
              volume: '10',
              service_time: '30',
              price: 80000,
            },
          ],
        },
      }
    }
    case 'agent_deposits': {
      const page = Math.max(1, Number(params.page) || 1)
      const start = (page - 1) * PAGE_SIZE
      const pending = state.deposits.filter((item) =>
        ['Unpaid', 'waiting'].includes(item.payment_Status),
      )
      return {
        status: true,
        msg: 'Successful',
        obj: {
          page,
          limit: PAGE_SIZE,
          total: state.deposits.length,
          total_pages: Math.ceil(state.deposits.length / PAGE_SIZE),
          totals: {
            confirmed_sum: state.deposits
              .filter((item) => item.payment_Status === 'paid')
              .reduce((sum, item) => sum + item.price, 0),
            pending_count: pending.length,
            pending_sum: pending.reduce((sum, item) => sum + item.price, 0),
          },
          items: state.deposits.slice(start, start + PAGE_SIZE),
        },
      }
    }
    case 'agent_naming_get':
      return {
        status: true,
        msg: 'Successful',
        obj: { name: state.naming, valid: state.naming !== 'none' },
      }
    case 'agent_naming_set':
      state.naming = String(params.name ?? '')
      return { status: true, msg: 'Successful', obj: { name: state.naming } }
    case 'agent_prices_get':
      return { status: true, msg: 'Successful', obj: { ...state.prices } }
    case 'agent_prices_set': {
      for (const key of ['pricevolume', 'pricetime', 'minpricevolume', 'minpricetime']) {
        if (params[key] !== undefined) state.prices[key] = Number(params[key])
      }
      return { status: true, msg: 'Successful', obj: { ...state.prices } }
    }
    default:
      return { status: false, msg: `Unmocked action: ${action}`, obj: {} }
  }
}

// ---------------------------------------------------------------------------
// Telegram WebApp mock injected before the app bundle runs.
// ---------------------------------------------------------------------------
function mockTelegram() {
  window.__test = { copied: [], openedLinks: [], haptics: [], swipes: [] }
  window.Telegram = {
    WebApp: {
      initData:
        'query_id=smoke&user=%7B%22id%22%3A12345%2C%22first_name%22%3A%22Test%22%7D&hash=smoke',
      initDataUnsafe: { user: { id: 12345, first_name: 'Test' } },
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
      close() {},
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
      BackButton: {
        show() {},
        hide() {},
        onClick() {},
        offClick() {},
      },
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
  try {
    Object.defineProperty(navigator, 'clipboard', {
      configurable: true,
      value: {
        writeText: async (text) => {
          window.__test.copied.push(text)
        },
      },
    })
  } catch {
    // The app falls back to execCommand.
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
        return route.fulfill({ json: handleAction(action, params) })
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
    // English / LTR representative
    // ------------------------------------------------------------------
    const { context: enContext, page: en } = await openContext('en')
    await en.goto(`${BASE_URL}/`)

    await step('representative entry appears on home and opens the console', async () => {
      assert.equal(await en.evaluate(() => document.documentElement.dir), 'ltr')
      const entry = en.getByRole('link', { name: /Representative/ }).first()
      await entry.waitFor()
      await entry.click()
      await en.waitForURL('**/agent')
      await en.getByRole('heading', { name: 'Representative', exact: true }).waitFor()
      await en.getByRole('tab', { name: 'Overview' }).waitFor()
      await snap(en, 'agent-overview-en')
    })

    await step('overview shows role, limits, bot health and stats', async () => {
      await en.getByText('Sale limits', { exact: true }).waitFor()
      await en.getByText('Remaining', { exact: true }).waitFor()
      await en.getByText('3,800,000', { exact: false }).first().waitFor()
      await en.getByText('Monthly', { exact: true }).first().waitFor()
      await en.getByText('@mirza_sales_bot', { exact: true }).waitFor()
      await en.getByText('Healthy', { exact: true }).waitFor()
      await en.getByText('Turnover', { exact: true }).waitFor()
      await en.getByText('1,234,000', { exact: false }).first().waitFor()
      await en.getByText('Last 14 days', { exact: false }).waitFor()
      assert.ok(state.requests.some((request) => request.action === 'agent_overview'))
      assert.ok(state.requests.some((request) => request.action === 'agent_stats'))
    })

    await step('customers list searches, loads more and opens the wallet sheet', async () => {
      await en.getByRole('tab', { name: 'Customers' }).click()
      await en.getByText('111222333', { exact: true }).waitFor()
      await en.getByText('3 orders', { exact: true }).waitFor()
      await en.getByRole('button', { name: /Load more/ }).click()
      await en.getByText('777888999', { exact: true }).waitFor()

      const search = en.getByPlaceholder('Search customer ID…')
      await search.fill('444')
      await en.getByText('444555666', { exact: true }).waitFor()
      await en.getByText('111222333', { exact: true }).waitFor({ state: 'detached' })
      await search.fill('')
      await en.getByText('111222333', { exact: true }).waitFor()

      await en.getByText('111222333', { exact: true }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByText('Wallet balance', { exact: true }).waitFor()
      await dialog.getByText('48,000', { exact: false }).waitFor()
      await dialog.getByText('svc_one', { exact: true }).waitFor()
      assert.ok(
        state.requests.some(
          (request) =>
            request.action === 'agent_customer' && request.params.customer_id === '111222333',
        ),
        'agent_customer was not called with the selected id',
      )
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('customers list supports pull-to-refresh', async () => {
      await en.evaluate(() => window.scrollTo(0, 0))
      const client = await en.context().newCDPSession(en)
      const before = state.requests.filter((request) => request.action === 'agent_customers').length
      await client.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [{ x: 195, y: 350 }],
      })
      for (const y of [390, 430, 470, 510, 550]) {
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
        state.requests.filter((request) => request.action === 'agent_customers').length > before,
        'pull-to-refresh did not refetch agent_customers',
      )
      await client.detach()
    })

    await step('deposits tab shows totals, status chips and pagination', async () => {
      await en.getByRole('tab', { name: 'Deposits' }).click()
      await en.getByText('DEP-0001', { exact: true }).waitFor()
      await en.getByText('Paid', { exact: true }).waitFor()
      await en.getByText('Waiting', { exact: true }).waitFor()
      await en.getByText('3 deposits', { exact: true }).waitFor()
      await en.getByRole('button', { name: /Load more/ }).click()
      await en.getByText('DEP-0003', { exact: true }).waitFor()
      assert.ok(
        state.requests.some(
          (request) => request.action === 'agent_deposits' && request.params.page === '2',
        ),
        'agent_deposits page 2 was not requested',
      )
    })

    await step('settings saves naming and prices through the right actions', async () => {
      await en.getByRole('tab', { name: 'Settings' }).click()

      const naming = en.locator('#agent-naming')
      await naming.waitFor()
      await naming.fill('bad name!')
      await en.getByText('The prefix is not valid.', { exact: true }).waitFor()
      assert.equal(await en.getByRole('button', { name: 'Save prefix' }).isDisabled(), true)

      await naming.fill('mirza_rep')
      await en.getByRole('button', { name: 'Save prefix' }).click()
      await en.getByText('Name prefix saved', { exact: true }).waitFor()
      assert.ok(
        state.requests.some(
          (request) => request.action === 'agent_naming_set' && request.params.name === 'mirza_rep',
        ),
        'agent_naming_set was not called with the new prefix',
      )

      await en.locator('#agent-price-volume').fill('700')
      await en.locator('#agent-min-price-volume').fill('150')
      await en.locator('#agent-price-time').fill('400')
      await en.locator('#agent-min-price-time').fill('60')
      await en.getByRole('button', { name: 'Save prices' }).click()
      await en.getByText('Prices saved', { exact: true }).waitFor()
      const priceRequest = state.requests.find((request) => request.action === 'agent_prices_set')
      assert.ok(priceRequest, 'agent_prices_set was not called')
      assert.equal(Number(priceRequest.params.pricevolume), 700)
      assert.equal(Number(priceRequest.params.minpricetime), 60)
      assert.equal(state.prices.pricevolume, 700)
    })
    await enContext.close()

    // ------------------------------------------------------------------
    // Persian / RTL
    // ------------------------------------------------------------------
    const { context: faContext, page: fa } = await openContext('fa')
    await fa.goto(`${BASE_URL}/agent`)

    await step('agent console renders RTL with Persian digits', async () => {
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      assert.equal(await fa.evaluate(() => document.documentElement.lang), 'fa')
      await fa.getByText('نمایندگی', { exact: true }).first().waitFor()
      await fa.getByText('محدودیت فروش', { exact: true }).waitFor()
      assert.match(await fa.locator('body').innerText(), /[۰-۹]/, 'expected Persian digits')
      await fa.getByRole('tab', { name: 'واریزها' }).click()
      await fa.getByText('DEP-0001', { exact: true }).waitFor()
      await snap(fa, 'agent-deposits-fa')
    })
    await faContext.close()

    // ------------------------------------------------------------------
    // Normal customer: no entry, no console
    // ------------------------------------------------------------------
    state.isAgent = false
    state.agent = 'f'
    const { context: customerContext, page: customer } = await openContext('en')
    await customer.goto(`${BASE_URL}/`)

    await step('non-representative sees no entry and no console', async () => {
      await customer.getByText('Wallet', { exact: true }).waitFor()
      assert.equal(await customer.locator('a[href$="/agent"]').count(), 0)
      await customer.goto(`${BASE_URL}/account`)
      await customer.getByText('Normal', { exact: true }).waitFor()
      assert.equal(await customer.locator('a[href$="/agent"]').count(), 0)
      await customer.goto(`${BASE_URL}/agent`)
      await customer.getByText('This area is for representatives', { exact: true }).waitFor()
    })
    await customerContext.close()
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
