#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the extra volume/time purchase flow.
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives a service detail: add-on entries -> amount sheet with range, price and
 * shortfall -> confirm -> server insufficient balance -> success (idempotency
 * key sent) -> panel failure with the refund message, then a Persian RTL pass.
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-extra.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const PORT = 5197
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
  balance: 5000,
  /** Global sale percent, mirrored by the sheet's price preview. */
  sale: 0,
  /** Raw role code from user_info; n2 agents have a credit line. */
  agent: 'f',
  /** 'insufficient' | 'success' | 'failure' | 'bookkeeping' */
  extraMode: 'insufficient',
  extraDisabled: false,
  /** Panel-configured volume max; 0 means "no panel limit". */
  volumeMax: 100,
  extraOptionsError: false,
  requests: [],
  purchases: [],
}

function envelope(obj, meta) {
  return { status: true, msg: 'Successful', obj, ...(meta ? { meta } : {}) }
}

function servicePayload(username) {
  return {
    status: 'active',
    username,
    product_name: 'Plan 30GB',
    total_traffic_gb: 30,
    used_traffic_gb: 12.5,
    remaining_traffic_gb: 17.5,
    expiration_time: '1403/12/29',
    last_subscription_update: '1403/09/01 12:00:00',
    online_at: 'online',
    service_output: [{ type: 'link', value: `https://sub.example.com/${username}` }],
  }
}

function invoicesPayload(params) {
  const q = String(params.q ?? '').toLowerCase()
  const rows = ['alpha']
    .filter((username) => !q || username.includes(q))
    .map((username) => ({
      username,
      status: 'active',
      expire: '1403/12/29',
      note: null,
      cached: false,
    }))
  return envelope(rows, { currentPage: 1, totalPages: 1, totalItems: rows.length, limit: 10 })
}

function extraOptionsPayload(username) {
  const enabled = !state.extraDisabled
  return {
    username,
    balance: state.balance,
    discount: 0,
    sale: state.sale,
    volume: { enabled, unit_price: enabled ? 4000 : 0, min: 1, max: enabled ? state.volumeMax : 0 },
    time: { enabled, unit_price: enabled ? 5000 : 0, min: 1, max: enabled ? 30 : 0 },
  }
}

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return {
        body: envelope({
          codeInvitation: 'invite123',
          balance: String(state.balance),
          phone: '09120000000',
          count_order: 1,
          count_payment: 0,
          group_type: 'normal',
          agent: state.agent,
          time_join: '1403/01/01',
          affiliatescount: 0,
        }),
      }
    case 'feature_status':
      return {
        body: envelope({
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
        }),
      }
    case 'invoices':
      return { body: invoicesPayload(params) }
    case 'service': {
      const username = String(params.username ?? '')
      return username === 'alpha'
        ? { body: envelope(servicePayload(username)) }
        : { body: { status: false, msg: 'Service Not Found', obj: {} } }
    }
    case 'extra_options':
      if (state.extraOptionsError) {
        return { httpStatus: 500, body: { status: false, msg: 'Server error', obj: {} } }
      }
      return { body: envelope(extraOptionsPayload(String(params.username ?? ''))) }
    case 'extra_purchase': {
      const type = String(params.type ?? 'volume')
      const amount = Math.max(1, Number(params.amount) || 1)
      const unitPrice = type === 'time' ? 5000 : 4000
      // Mirror the server: sale first, then the account discount (0 here).
      let price = unitPrice * amount
      if (state.sale > 0) price = Math.round(price - (price * state.sale) / 100)
      if (state.extraMode === 'insufficient') {
        return {
          httpStatus: 402,
          body: {
            status: false,
            msg: 'insufficient_balance',
            obj: { shortfall: Math.max(0, price - state.balance) },
          },
        }
      }
      if (state.extraMode === 'failure') {
        return {
          httpStatus: 502,
          body: {
            status: false,
            msg: 'extra_purchase_failed',
            obj: { refunded: true, reason: 'panel timeout' },
          },
        }
      }
      const bookkeeping = state.extraMode !== 'bookkeeping'
      state.balance -= price
      state.purchases.push({ type, amount, price })
      const service = servicePayload('alpha')
      service.remaining_traffic_gb = Math.max(0, service.remaining_traffic_gb - amount)
      return {
        body: envelope({
          type,
          amount,
          unit_price: unitPrice,
          price,
          balance: state.balance,
          service: {
            username: service.username,
            product_name: service.product_name,
            status: service.status,
            total_traffic_gb: service.total_traffic_gb,
            used_traffic_gb: service.used_traffic_gb,
            remaining_traffic_gb: service.remaining_traffic_gb,
            expiration_time: service.expiration_time,
          },
          bookkeeping,
          ...(bookkeeping ? {} : { warning: 'bookkeeping_failed' }),
        }),
      }
    }
    default:
      return { body: { status: false, msg: `Unmocked action: ${action}`, obj: {} } }
  }
}

// ---------------------------------------------------------------------------
// Telegram WebApp mock injected before the app bundle runs.
// ---------------------------------------------------------------------------
function mockTelegram() {
  const listeners = new Map()
  window.__test = { copied: [], openedLinks: [], haptics: [] }
  const webApp = {
    initData: 'query_id=smoke&user=%7B%22id%22%3A1%2C%22first_name%22%3A%22Test%22%7D&hash=smoke',
    initDataUnsafe: { user: { id: 1, first_name: 'Test' } },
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
    onEvent(event, callback) {
      if (!listeners.has(event)) listeners.set(event, [])
      listeners.get(event).push(callback)
    },
    offEvent(event, callback) {
      const list = listeners.get(event) ?? []
      listeners.set(event, list.filter((item) => item !== callback))
    },
    disableVerticalSwipes() {},
    enableVerticalSwipes() {},
    BackButton: {
      isVisible: false,
      callback: null,
      show() {
        this.isVisible = true
      },
      hide() {
        this.isVisible = false
      },
      onClick(callback) {
        this.callback = callback
      },
      offClick() {
        this.callback = null
      },
    },
    MainButton: {
      text: '',
      isVisible: false,
      isActive: true,
      isProgressVisible: false,
      callback: null,
      setText(text) {
        this.text = text
      },
      setParams(params) { (window.__mainButtonParams ??= []).push(params) },
      show() {
        this.isVisible = true
      },
      hide() {
        this.isVisible = false
      },
      enable() {
        this.isActive = true
      },
      disable() {
        this.isActive = false
      },
      showProgress() {
        this.isProgressVisible = true
      },
      hideProgress() {
        this.isProgressVisible = false
      },
      onClick(callback) {
        this.callback = callback
      },
      offClick() {
        this.callback = null
      },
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
  }
  window.Telegram = { WebApp: webApp }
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

const pressMainButton = async (page) => {
  await page.waitForFunction(() => window.Telegram?.WebApp?.MainButton?.isActive === true)
  await page.evaluate(() => window.Telegram?.WebApp?.MainButton?.callback?.())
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
      if (process.env.SMOKE_FORCE_DARK === '1') {
        await context.addInitScript((value) => {
          try { localStorage.setItem('mirza.miniapp.theme.v2', value) } catch { /* opaque origin */ }
        }, 'dark')
      }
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
        state.requests.push({
          action,
          method: request.method(),
          params,
          idempotencyKey: request.headers()['idempotency-key'] ?? null,
        })
        const result = handleAction(action, params)
        return route.fulfill({ status: result.httpStatus ?? 200, json: result.body })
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
    await en.goto(`${BASE_URL}/services/alpha`)

    await step('service detail offers the extra volume and time entries', async () => {
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      await en.getByText('Service add-ons', { exact: true }).waitFor()
      await en.getByRole('button', { name: /Buy extra volume/ }).waitFor()
      await en.getByRole('button', { name: /Buy extra time/ }).waitFor()
      await snap(en, 'detail-extra-en')
    })

    await step('extra time sheet shows its own range and unit price', async () => {
      await en.getByRole('button', { name: /Buy extra time/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByText('From 1 to 30').waitFor()
      await dialog.getByText('5,000').first().waitFor()
      await en.waitForFunction(() => (window.__mainButtonParams?.length ?? 0) > 0)
      const mainParams = await en.evaluate(() => window.__mainButtonParams?.at(-1))
      assert.deepEqual(mainParams, { color: '#F5E303', text_color: '#1C1B20' })
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('extra volume sheet computes price and shortfall', async () => {
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByText('From 1 to 100').waitFor()
      await en.locator('#extra-amount').fill('2')
      await dialog.getByText('8,000').first().waitFor()
      await dialog.getByText('Shortfall').waitFor()
      await dialog.getByText('3,000').first().waitFor()
      await snap(en, 'extra-sheet-en')
    })

    await step('server insufficient balance is shown on confirm', async () => {
      state.extraMode = 'insufficient'
      const dialog = en.getByRole('dialog')
      await en.waitForFunction(() => window.Telegram?.WebApp?.MainButton?.text === 'Continue')
      await pressMainButton(en)
      await en.waitForFunction(
        () => window.Telegram?.WebApp?.MainButton?.text === 'Pay from wallet',
      )
      await snap(en, 'extra-sheet-step2-en')
      await pressMainButton(en)
      await dialog.getByText('Your wallet balance is not enough.').waitFor()
      await dialog.getByText('Confirm purchase').waitFor()
    })

    await step('successful purchase closes the sheet and sends an idempotency key', async () => {
      const dialog = en.getByRole('dialog')
      await dialog.getByRole('button', { name: 'Back' }).click()
      await en.locator('#extra-amount').fill('1')
      await dialog.getByText('Shortfall').waitFor({ state: 'detached' })
      state.extraMode = 'success'
      await pressMainButton(en)
      await pressMainButton(en)
      await en.getByText('Extra volume purchased', { exact: true }).waitFor()
      await dialog.waitFor({ state: 'detached' })
      const request = state.requests.find((item) => item.action === 'extra_purchase')
      assert.ok(request, 'extra_purchase was not called')
      assert.ok(request.idempotencyKey, 'extra_purchase must send an Idempotency-Key')
      assert.deepEqual(state.purchases.at(-1), { type: 'volume', amount: 1, price: 4000 })
    })

    await step('panel failure keeps the sheet open with the refund message', async () => {
      state.extraMode = 'failure'
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await en.locator('#extra-amount').fill('1')
      await pressMainButton(en)
      await pressMainButton(en)
      await dialog.getByText('Purchase failed; your money was refunded.').waitFor()
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('sale-aware preview matches the server price order', async () => {
      state.sale = 10
      state.balance = 5000
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      // The per-unit hint is post-sale: 4,000 -> 3,600.
      await dialog.getByText('3,600').first().waitFor()
      await en.locator('#extra-amount').fill('2')
      await dialog.getByText('7,200').first().waitFor()
      await dialog.getByText('Shortfall').waitFor()
      await dialog.getByText('2,200').first().waitFor()
      await pressMainButton(en)
      await dialog.getByText('10% sale discount applied').first().waitFor()
      await dialog.getByText('7,200').first().waitFor()
      await snap(en, 'extra-sheet-sale-en')
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('amount fields reject decimals, separators and signs', async () => {
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      const input = en.locator('#extra-amount')
      for (const bad of ['1.5', '1,5', '1٫5', '-2']) {
        await input.fill(bad)
        await dialog.getByText('The amount is not valid.').waitFor()
        assert.equal(
          await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.isActive),
          false,
          `${bad} must not be accepted`,
        )
      }
      await input.fill('2')
      await dialog.getByText('The amount is not valid.').waitFor({ state: 'detached' })
      await en.waitForFunction(() => window.Telegram?.WebApp?.MainButton?.isActive === true)
      assert.equal(
        await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.isActive),
        true,
      )
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
      state.sale = 0
    })

    await step('a short wallet offers the top-up path', async () => {
      state.balance = 5000
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await en.locator('#extra-amount').fill('2')
      await dialog.getByText('Shortfall').waitFor()
      await dialog.getByRole('button', { name: 'Top up wallet' }).click()
      await en.locator('#topup-amount').waitFor()
      assert.equal(
        await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.isVisible),
        false,
        'MainButton must hide while the nested top-up sheet is open',
      )
      await snap(en, 'extra-sheet-topup-en')
      // Escape closes only the nested top-up sheet, leaving the extra sheet open.
      await en.keyboard.press('Escape')
      await en.locator('#topup-amount').waitFor({ state: 'detached' })
      assert.equal(
        await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.isVisible),
        true,
        'MainButton must be restored after the nested top-up sheet closes',
      )
      await en.locator('#extra-amount').waitFor()
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('bookkeeping failure warns the user to contact support', async () => {
      state.balance = 50_000
      state.extraMode = 'bookkeeping'
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await en.locator('#extra-amount').fill('1')
      await pressMainButton(en)
      await pressMainButton(en)
      await en
        .getByText(
          'The add-on was applied, but its payment record could not be saved. Please contact support.',
        )
        .waitFor()
      await en.getByText(/Order info: alpha · 1 GB · 4,000 Toman/).waitFor()
      await snap(en, 'extra-bookkeeping-warning-en')
      await dialog.waitFor({ state: 'detached' })
      state.extraMode = 'success'
    })

    await step('extra options failure shows a retry state and retries once', async () => {
      state.extraOptionsError = true
      const before = state.requests.filter((request) => request.action === 'extra_options').length
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      const retry = en.getByRole('button', { name: 'Try again' })
      await retry.waitFor()
      const attempts =
        state.requests.filter((request) => request.action === 'extra_options').length - before
      assert.ok(attempts >= 2, `expected the query to retry once, saw ${attempts} request(s)`)
      assert.equal(await en.getByText('Service add-ons', { exact: true }).count(), 0)
      state.extraOptionsError = false
      await retry.click()
      await en.getByText('Service add-ons', { exact: true }).waitFor()
    })

    await step('n2 credit line suppresses the local shortfall warning', async () => {
      state.agent = 'n2'
      state.balance = 5000
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await en.locator('#extra-amount').fill('2')
      await dialog.getByText('8,000').first().waitFor()
      await delay(200)
      assert.equal(
        await dialog.getByText('Shortfall').count(),
        0,
        'n2 credit line may cover the price, so the local warning must stay hidden',
      )
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
      state.agent = 'f'
    })

    await step('the 10,000 hard cap applies when the panel has no max', async () => {
      state.volumeMax = 0
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      await en.getByRole('button', { name: /Buy extra volume/ }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByText('From 1 to 10,000').waitFor()
      await en.locator('#extra-amount').fill('10001')
      await dialog.getByText('The amount is not valid.').waitFor()
      assert.equal(
        await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.isActive),
        false,
      )
      await en.locator('#extra-amount').fill('10000')
      await en.waitForFunction(() => window.Telegram?.WebApp?.MainButton?.isActive === true)
      assert.equal(
        await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.isActive),
        true,
      )
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
      state.volumeMax = 100
    })

    await step('add-on card is hidden when both offers are disabled', async () => {
      state.extraDisabled = true
      const before = state.requests.filter((request) => request.action === 'extra_options').length
      await en.reload()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()
      const started = Date.now()
      while (
        state.requests.filter((request) => request.action === 'extra_options').length <= before &&
        Date.now() - started < 5000
      ) {
        await delay(50)
      }
      await delay(200)
      assert.equal(await en.getByText('Service add-ons', { exact: true }).count(), 0)
      assert.equal(await en.getByRole('button', { name: /Buy extra volume/ }).count(), 0)
      state.extraDisabled = false
    })
    // Leave a clean wallet state for the Persian pass.
    state.balance = 5000
    state.sale = 0
    state.agent = 'f'
    state.extraMode = 'success'
    await enContext.close()

    // ------------------------------------------------------------------
    // Persian / RTL
    // ------------------------------------------------------------------
    const { context: faContext, page: fa } = await openContext('fa')
    await fa.goto(`${BASE_URL}/services/alpha`)

    await step('extra add-ons render RTL in Persian', async () => {
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      await fa.getByRole('button', { name: /خرید حجم اضافه/ }).waitFor()
      await fa.getByRole('button', { name: /خرید زمان اضافه/ }).waitFor()
      await fa.getByRole('button', { name: /خرید حجم اضافه/ }).click()
      const dialog = fa.getByRole('dialog')
      await dialog.getByText('قیمت هر واحد').waitFor()
      await fa.locator('#extra-amount').fill('2')
      await dialog.getByText('کمبود موجودی').waitFor()
      await snap(fa, 'extra-sheet-fa')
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
    console.log('\nAll extra smoke steps passed.')
  }
}

run().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
