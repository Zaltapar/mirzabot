#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the card-to-card checkout.
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives a purchase with a short wallet balance: the checkout offers card
 * payment as the primary choice and top-up as the secondary one, the card
 * sheet creates the order (pay_method=card, idempotency key), shows the card
 * details, copies the number, opens the bot receipt link and re-checks the
 * order until the admin confirmation is visible. The wallet is never touched.
 * Also checks the balance-sufficient secondary card entry and the Persian RTL
 * rendering.
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-card-checkout.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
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
  throw new Error(
    'Playwright not found. Install it in app-src or set PLAYWRIGHT_MODULE to its index.mjs.',
  )
}

// ---------------------------------------------------------------------------
// Mock API state
// ---------------------------------------------------------------------------
const state = {
  balance: 10_000,
  cardStatus: 'pending',
  cardUnavailable: false,
  requests: [],
}

const PLAN = {
  id: 'plan-30',
  name: 'Plan 30GB',
  description: '',
  price: 100_000,
  traffic_gb: 30,
  time_days: 30,
  category_id: null,
  country_id: 'panel1',
  time_range_id: 30,
}

const envelope = (obj, msg = 'Successful') => ({ status: true, msg, obj })

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return envelope({
        codeInvitation: 'invite123',
        balance: String(state.balance),
        phone: '09120000000',
        count_order: 0,
        count_payment: 0,
        group_type: 'Normal',
        time_join: '1403/01/01',
        affiliatescount: 0,
      })
    case 'feature_status':
      return envelope({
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
      })
    case 'invoices':
      return envelope([])
    case 'countries':
      return envelope([
        { id: 'panel1', name: 'Panel One', is_custom: false, is_username: false, is_note: false },
      ])
    case 'categories':
    case 'time_ranges':
      return envelope([])
    case 'services':
      return envelope([PLAN])
    case 'purchase': {
      if (params.pay_method === 'card') {
        if (state.cardUnavailable) {
          return {
            status: false,
            msg: 'Card-to-card payment is not available right now',
            obj: {},
          }
        }
        return envelope({
          order_id: 'card-order-1',
          invoice_id: 'inv-1',
          card_number: '6037991234567890',
          card_name: 'Mirza Support',
          amount: PLAN.price,
          receipt_url: 'https://t.me/mirzabot_test',
        })
      }
      return {
        success: true,
        message: 'ok',
        order_id: 'wallet-order-1',
        service: { id: 'wallet-order-1', username: 'alpha', status: 'active', expire: 1893456000 },
      }
    }
    case 'order_status': {
      const paymentStatus =
        state.cardStatus === 'paid' ? 'paid' : state.cardStatus === 'reject' ? 'reject' : 'Unpaid'
      const delivered = state.cardStatus === 'paid'
      return envelope({
        order_id: 'card-order-1',
        invoice_id: 'inv-1',
        price: PLAN.price,
        payment_status: paymentStatus,
        invoice_status: delivered ? 'active' : 'unpaid',
        username: delivered ? 'alpha' : '',
        delivered,
        refunded: false,
      })
    }
    case 'payment_history':
      return envelope([])
    default:
      return { status: false, msg: `Unmocked action: ${action}`, obj: {} }
  }
}

// ---------------------------------------------------------------------------
// Telegram WebApp mock
// ---------------------------------------------------------------------------
function mockTelegram() {
  window.__test = { copied: [], openedLinks: [], haptics: [] }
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
      close() {},
      openLink(url) {
        window.__test.openedLinks.push(url)
      },
      openTelegramLink(url) {
        window.__test.openedLinks.push(url)
      },
      onEvent() {},
      offEvent() {},
      disableVerticalSwipes() {},
      enableVerticalSwipes() {},
      BackButton: { show() {}, hide() {}, onClick() {}, offClick() {} },
      MainButton: {
        text: '',
        isVisible: false,
        isActive: true,
        isProgressVisible: false,
        callback: null,
        setText(text) {
          this.text = text
        },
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
// Harness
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

async function openContext(browser, lang) {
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
    state.requests.push({
      action,
      method: request.method(),
      params,
      idempotencyKey: request.headers()['idempotency-key'] ?? null,
    })
    return route.fulfill({ json: handleAction(action, params) })
  })
  const page = await context.newPage()
  return { context, page }
}

const pressMainButton = async (page) => {
  await page.waitForFunction(() => window.Telegram?.WebApp?.MainButton?.isActive === true)
  await page.evaluate(() => window.Telegram?.WebApp?.MainButton?.callback?.())
}

async function selectPanelAndPlan(page) {
  await page.getByText('Panel One', { exact: true }).waitFor()
  await page.getByText('Panel One', { exact: true }).click()
  await page.getByText('Plan 30GB', { exact: true }).waitFor()
  await page.getByText('Plan 30GB', { exact: true }).click()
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
    // English / LTR: short balance -> card primary, top-up secondary
    // ------------------------------------------------------------------
    const { context: enContext, page: en } = await openContext(browser, 'en')
    await en.goto(`${BASE_URL}/plans`)
    await selectPanelAndPlan(en)
    await en.getByRole('dialog').waitFor()

    await step('short balance offers card payment as the primary choice', async () => {
      await en.getByText('Shortfall', { exact: true }).waitFor()
      const mainText = await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.text)
      assert.equal(mainText, 'Pay the full amount by card-to-card')
      await en.getByRole('button', { name: 'Top up wallet' }).waitFor()
    })

    await step('card sheet creates the order without touching the wallet', async () => {
      await pressMainButton(en)
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByText('Pay by card-to-card', { exact: true }).waitFor()
      await cardDialog.getByText('Amount to pay', { exact: true }).waitFor()
      await cardDialog.getByRole('button', { name: 'Continue and get card details' }).click()
      await cardDialog.getByText('6037 9912 3456 7890', { exact: true }).waitFor()
      await cardDialog.getByText('Mirza Support', { exact: true }).waitFor()

      const purchase = state.requests.find((entry) => entry.action === 'purchase')
      assert.ok(purchase, 'purchase was not called')
      assert.equal(purchase.params.pay_method, 'card')
      assert.ok(purchase.idempotencyKey, 'card purchase must send an Idempotency-Key')
      assert.equal(
        state.requests.filter((entry) => entry.action === 'wallet_topup').length,
        0,
        'the wallet was topped up in the card path',
      )
    })

    await step('card number and holder copy', async () => {
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Copy', exact: true }).click()
      await cardDialog.getByRole('button', { name: 'Copy holder name' }).click()
      const copied = await en.evaluate(() => window.__test.copied)
      assert.ok(copied.includes('6037991234567890'))
      assert.ok(copied.includes('Mirza Support'))
    })

    await step('receipt link opens the bot', async () => {
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Send receipt in bot' }).click()
      const opened = await en.evaluate(() => window.__test.openedLinks)
      assert.ok(opened.includes('https://t.me/mirzabot_test'), 'receipt link not opened')
    })

    await step('status check is pending until the admin confirms', async () => {
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Check status' }).click()
      await cardDialog
        .getByText('The payment is not confirmed yet. If you sent the receipt, check again in a moment.', {
          exact: true,
        })
        .waitFor()
      assert.ok(state.requests.some((entry) => entry.action === 'order_status'))
    })

    await step('rejected payment offers a new payment', async () => {
      state.cardStatus = 'reject'
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Check status' }).click()
      await cardDialog.getByText('Payment rejected', { exact: true }).waitFor()
      await cardDialog.getByRole('button', { name: 'New payment' }).click()
      await cardDialog.getByRole('button', { name: 'Continue and get card details' }).waitFor()
    })

    await step('a new attempt uses a new idempotency key', async () => {
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Continue and get card details' }).click()
      await cardDialog.getByText('6037 9912 3456 7890', { exact: true }).waitFor()
      const purchases = state.requests.filter((entry) => entry.action === 'purchase')
      assert.equal(purchases.length, 2, 'expected two card order attempts')
      assert.ok(purchases.every((entry) => entry.idempotencyKey))
      assert.notEqual(purchases[0].idempotencyKey, purchases[1].idempotencyKey)
    })

    await step('confirmed payment shows the delivered service', async () => {
      state.cardStatus = 'paid'
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Check status' }).click()
      await cardDialog.getByText('Payment confirmed', { exact: true }).waitFor()
      await cardDialog.getByText('alpha', { exact: true }).waitFor()
      await cardDialog.getByRole('button', { name: 'Done' }).click()
      await en.getByText('Payment confirmed', { exact: true }).waitFor({ state: 'detached' })
    })

    await step('sufficient balance still offers card as a secondary choice', async () => {
      state.balance = 500_000
      await en.reload()
      await selectPanelAndPlan(en)
      await en.getByRole('dialog').waitFor()
      const mainText = await en.evaluate(() => window.Telegram?.WebApp?.MainButton?.text)
      assert.equal(mainText, 'Pay from wallet')
      await en.getByRole('dialog').getByRole('button', { name: 'Pay the full amount by card-to-card' }).waitFor()
    })

    await step('missing card rows show a clear error', async () => {
      state.cardUnavailable = true
      await en.getByRole('dialog').getByRole('button', { name: 'Pay the full amount by card-to-card' }).click()
      const cardDialog = en.getByRole('dialog').last()
      await cardDialog.getByRole('button', { name: 'Continue and get card details' }).click()
      await cardDialog
        .getByText('Card-to-card payment is not available right now.', { exact: true })
        .waitFor()
      state.cardUnavailable = false
    })
    await enContext.close()

    // ------------------------------------------------------------------
    // Persian / RTL
    // ------------------------------------------------------------------
    const { context: faContext, page: fa } = await openContext(browser, 'fa')
    state.balance = 10_000
    await fa.goto(`${BASE_URL}/plans`)
    await fa.getByText('Panel One', { exact: true }).waitFor()
    await fa.getByText('Panel One', { exact: true }).click()
    await fa.getByText('Plan 30GB', { exact: true }).click()
    await fa.getByRole('dialog').waitFor()

    await step('card checkout renders RTL in Persian', async () => {
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      const mainText = await fa.evaluate(() => window.Telegram?.WebApp?.MainButton?.text)
      assert.equal(mainText, 'پرداخت کل مبلغ با کارت به کارت')
      await fa.getByRole('button', { name: 'شارژ کیف پول' }).waitFor()
      await pressMainButton(fa)
      const cardDialog = fa.getByRole('dialog').last()
      await cardDialog.getByText('پرداخت با کارت به کارت', { exact: true }).waitFor()
      await cardDialog.getByRole('button', { name: 'ادامه و دریافت اطلاعات کارت' }).click()
      await cardDialog.getByText('6037 9912 3456 7890', { exact: true }).waitFor()
      await cardDialog.getByText('در انتظار تأیید پرداخت', { exact: true }).waitFor()
      await cardDialog.getByRole('button', { name: 'بررسی وضعیت' }).waitFor()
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
