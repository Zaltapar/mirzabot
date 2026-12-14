#!/usr/bin/env node
/**
 * Headless Chrome tests for the adversarial-audit fixes:
 *
 *  C1  pending checkout cannot be dismissed; retries reuse the idempotency key
 *  I1  renew flow calls the renew action for the existing service
 *  I2  token is bound to the Telegram user; logout clears cached identity data
 *  I3  session errors show the real message and a retry button
 *  I4  nested sheets: Escape closes only the top one, scroll unlocks last
 *  I5  /app/index.php resolves like /app/
 *  I6  API base follows the app base path in a subdirectory deployment
 *  #6  home walks invoice pages until an active service is found
 *  #9  default language is fa for every client; a stored choice wins
 *  #10 top-up confirmation ignores refunded payments and stale balances
 *  #12 card copy uses the clipboard fallback
 *  #15 terms/channel checkout errors link to /account
 *
 * Requires the production build in app/ for the shell checks (npm run build:app)
 * and Playwright, same as the other smoke tests.
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import http from 'node:http'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const repoRoot = path.resolve(appRoot, '..')
const PORT = 5197
const BASE_URL = `http://127.0.0.1:${PORT}`
const PHP_PORT = 5196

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
// Telegram WebApp mock (injected before the app bundle runs)
// ---------------------------------------------------------------------------
function mockTelegram(user) {
  const listeners = new Map()
  window.__test = { copied: [], openedLinks: [], haptics: [], closed: false }
  const webApp = {
    initData: `query_id=audit&user=${encodeURIComponent(JSON.stringify(user))}&hash=audit`,
    initDataUnsafe: { user },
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
// Mock API
// ---------------------------------------------------------------------------
const envelope = (obj, meta) => ({
  status: true,
  msg: 'Successful',
  obj,
  ...(meta ? { meta } : {}),
})

/** Handlers return either a raw envelope or {http, json}; normalize both. */
const actionBody = (response) =>
  response && typeof response === 'object' && 'json' in response ? response.json : response
const actionStatus = (response) =>
  response && typeof response === 'object' && typeof response.http === 'number'
    ? response.http
    : 200

function servicePayload(username, state) {
  const row = state.services[username]
  if (!row) return null
  return {
    status: 'active',
    username,
    product_name: 'Plan 30GB',
    total_traffic_gb: 30,
    used_traffic_gb: 5,
    remaining_traffic_gb: 25,
    expiration_time: '1403/12/29',
    last_subscription_update: null,
    online_at: 'online',
    service_output: [{ type: 'link', value: `https://sub.example.com/${username}` }],
    ...row,
  }
}

function createState(overrides = {}) {
  return {
    balance: 500000,
    verifyCalls: 0,
    verifyMode: 'ok',
    purchaseCalls: 0,
    purchaseMode: 'ok',
    purchaseResult: {
      success: true,
      message: 'ok',
      order_id: 'ORD-NEW',
      service: { id: 'ORD-NEW', username: 'alpha', status: 'active', expire: 1893456000 },
    },
    renewResult: { username: 'alpha', expire: 1893456000, price: 90000, bookkeeping: true },
    renews: [],
    topUps: [],
    topUpMode: 'ok',
    paymentHistory: [],
    invoices: [
      { username: 'alpha', status: 'active', expire: '1403/12/29', note: null, cached: false },
    ],
    pageSize: 10,
    countries: [
      { id: 'panel1', name: 'Panel One', is_custom: false, is_username: false, is_note: false },
    ],
    plans: {
      panel1: [
        {
          id: 'plan-30',
          name: 'Plan 30GB',
          description: '',
          price: 100000,
          traffic_gb: 30,
          time_days: 30,
          category_id: null,
          country_id: 'panel1',
          time_range_id: 30,
        },
      ],
    },
    customPrice: { price: 120000, traffic_min: 1, traffic_max: 100, time_min: 1, time_max: 90 },
    services: {
      alpha: {},
    },
    ...overrides,
  }
}

async function handleAction(action, params, state) {
  switch (action) {
    case 'user_info':
      return envelope({
        codeInvitation: 'invite123',
        balance: String(state.balance),
        phone: '09120000000',
        count_order: state.invoices.length,
        count_payment: 0,
        group_type: 'normal',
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
    case 'invoices': {
      const page = Math.max(1, Number(params.page) || 1)
      const query = String(params.q ?? '').toLowerCase()
      const rows = state.invoices.filter(
        (row) => !query || row.username.toLowerCase().includes(query),
      )
      const start = (page - 1) * state.pageSize
      return envelope(rows.slice(start, start + state.pageSize), {
        currentPage: page,
        totalPages: Math.max(1, Math.ceil(rows.length / state.pageSize)),
        totalItems: rows.length,
        limit: state.pageSize,
      })
    }
    case 'service': {
      const payload = servicePayload(String(params.username ?? ''), state)
      return payload
        ? envelope(payload)
        : { status: false, msg: 'Service Not Found', obj: {} }
    }
    case 'extra_options':
      return envelope({
        username: String(params.username ?? ''),
        balance: state.balance,
        discount: 0,
        volume: { enabled: false, unit_price: 0, min: 1, max: 0 },
        time: { enabled: false, unit_price: 0, min: 1, max: 0 },
      })
    case 'countries':
      return envelope(state.countries)
    case 'categories':
    case 'time_ranges':
      return envelope([])
    case 'services':
      return envelope(state.plans[String(params.country_id ?? params.id_panel)] ?? [])
    case 'custom_price':
      return envelope(state.customPrice)
    case 'purchase': {
      state.purchaseCalls += 1
      if (state.purchaseMode === 'slow') await delay(900)
      if (state.purchaseMode === 'error-once' && state.purchaseCalls === 1) {
        return { http: 500, json: { status: false, msg: 'Purchase backend exploded' } }
      }
      if (state.purchaseMode === 'terms') {
        return { json: { status: false, msg: 'terms_required', obj: {} } }
      }
      return { json: state.purchaseResult }
    }
    case 'renew': {
      state.renews.push(params)
      return { json: { status: true, msg: 'Renewed', obj: state.renewResult } }
    }
    case 'wallet_topup': {
      state.topUps.push(params)
      return {
        json: {
          status: true,
          msg: 'ok',
          obj: {
            order_id: 'ORD-TOP',
            method: 'cart_to_offline',
            card_number: '6037991234567890',
            card_name: 'Mirza Support',
            receipt_url: 'https://t.me/mirzabot_test',
          },
        },
      }
    }
    case 'payment_history':
      return envelope(state.paymentHistory)
    case 'logout':
      return envelope({})
    default:
      return { json: { status: false, msg: `Unmocked action: ${action}`, obj: {} } }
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
  throw new Error(`Server did not start at ${url}`)
}

/**
 * Minimal static stand-in for app/index.php: serves the built app under both
 * /app/ and /mirza/app/ with the manifest entry, so the production bundle's
 * basename and API-base derivation can be exercised without php.
 */
async function startShellServer(port) {
  const manifest = JSON.parse(
    fs.readFileSync(path.join(repoRoot, 'app/manifest.json'), 'utf8'),
  )
  const entry =
    Object.values(manifest).find((item) => item && item.isEntry) ?? manifest['index.html']
  const appDir = path.join(repoRoot, 'app')
  const types = {
    '.js': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.woff2': 'font/woff2',
    '.woff': 'font/woff',
    '.svg': 'image/svg+xml',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.webp': 'image/webp',
  }

  const server = http.createServer((request, response) => {
    const url = new URL(request.url ?? '/', `http://127.0.0.1:${port}`)
    const pathname = decodeURIComponent(url.pathname)
    const match = pathname.match(/^(.*?\/app)(\/.*)?$/)
    if (!match) {
      response.writeHead(404)
      response.end()
      return
    }
    const base = match[1]
    const rest = match[2] ?? '/'
    if (rest === '/' || rest === '/index.php') {
      const css = (entry?.css ?? [])
        .map((file) => `<link rel="stylesheet" crossorigin href="${base}/${file}">`)
        .join('')
      const html = `<!doctype html>
<html lang="fa" dir="rtl">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <title>ZaltiVPN Miniapp</title>
    <script src="${base}/js/telegram-web-app.js" defer></script>
    <script type="module" crossorigin src="${base}/${entry.file}"></script>
    ${css}
  </head>
  <body><div id="root"></div></body>
</html>`
      response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' })
      response.end(html)
      return
    }
    const file = path.resolve(appDir, `.${rest}`)
    if (
      !file.startsWith(appDir + path.sep) ||
      !fs.existsSync(file) ||
      !fs.statSync(file).isFile()
    ) {
      response.writeHead(404)
      response.end()
      return
    }
    response.writeHead(200, {
      'content-type': types[path.extname(file)] ?? 'application/octet-stream',
    })
    fs.createReadStream(file).pipe(response)
  })

  await new Promise((resolve) => server.listen(port, '127.0.0.1', resolve))
  return server
}

async function openContext(browser, { state, user, lang, locale }) {
  const context = await browser.newContext({
    viewport: { width: 390, height: 844 },
    hasTouch: true,
    isMobile: true,
    locale: locale ?? (lang === 'fa' ? 'fa-IR' : 'en-US'),
  })
  await context.addInitScript(mockTelegram, user)
  if (lang) {
    await context.addInitScript((value) => {
      try {
        localStorage.setItem('mirza.miniapp.lang.v2', value)
      } catch {
        // Opaque origins have no localStorage.
      }
    }, lang)
  }
  if (process.env.SMOKE_FORCE_DARK === '1') {
    await context.addInitScript((value) => {
      try { localStorage.setItem('mirza.miniapp.theme.v2', value) } catch { /* opaque origin */ }
    }, 'dark')
  }
  const requests = []
  await context.route('**/api/**', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    if (url.pathname.endsWith('/api/verify')) {
      state.verifyCalls += 1
      if (state.verifyMode === 'fail-once' && state.verifyCalls === 1) {
        return route.fulfill({
          status: 500,
          json: { status: false, msg: 'verify backend down' },
        })
      }
      if (state.verifyMode === 'fail') {
        return route.fulfill({
          status: 500,
          json: { status: false, msg: 'verify backend down' },
        })
      }
      return route.fulfill({ json: { status: true, token: 'audit-token' } })
    }
    if (!url.pathname.endsWith('/api/miniapp')) {
      return route.fulfill({ status: 404, json: { status: false, msg: 'not mocked' } })
    }
    const isPost = request.method() === 'POST'
    const body = isPost ? (request.postDataJSON() ?? {}) : {}
    const action = isPost ? body.actions : url.searchParams.get('actions')
    const params = isPost ? body : Object.fromEntries(url.searchParams.entries())
    requests.push({
      action,
      method: request.method(),
      params,
      idempotencyKey: request.headers()['idempotency-key'] ?? null,
      pathname: url.pathname,
    })
    const response = await handleAction(action, params, state)
    return route.fulfill({
      status: actionStatus(response),
      json: actionBody(response),
    })
  })
  const page = await context.newPage()
  page.on('pageerror', (error) => console.log('PAGE ERROR', error.message))
  page.on('console', (message) => {
    if (message.type() !== 'error') return
    // Intentional API failures in these tests log resource errors.
    if (message.text().includes('Failed to load resource')) return
    console.log('CONSOLE ERROR', message.text())
  })
  return { context, page, requests }
}

const pressMainButton = async (page) => {
  await page.waitForFunction(() => window.Telegram?.WebApp?.MainButton?.isActive === true)
  await page.evaluate(() => window.Telegram?.WebApp?.MainButton?.callback?.())
}
const pressBackButton = (page) =>
  page.evaluate(() => window.Telegram?.WebApp?.BackButton?.callback?.())

async function selectPanelAndPlan(page, planName = 'Plan 30GB') {
  await page.getByText('Panel One', { exact: true }).waitFor()
  await page.getByText('Panel One', { exact: true }).click()
  await page.getByText(planName, { exact: true }).waitFor()
  await page.getByText(planName, { exact: true }).click()
}

// ---------------------------------------------------------------------------
// Runner
// ---------------------------------------------------------------------------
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

    const step = async (name, fn) => {
      if (process.env.ONLY && !name.includes(process.env.ONLY)) return
      try {
        await fn()
        console.log(`ok   ${name}`)
      } catch (error) {
        failures.push({ name, error })
        console.log(`FAIL ${name}: ${error.message}`)
      }
    }

    const user = { id: 1, first_name: 'Audit', language_code: 'en' }

    // ------------------------------------------------------------------
    // C1: pending checkout is not dismissible and retries keep the key
    // ------------------------------------------------------------------
    await step('C1 pending checkout blocks close; retry reuses the idempotency key', async () => {
      const state = createState({ purchaseMode: 'error-once' })
      const { context, page, requests } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/plans`)
      await selectPanelAndPlan(page)
      await page.getByRole('dialog').waitFor()

      await pressMainButton(page)
      await page.getByText('Purchase backend exploded', { exact: false }).waitFor()

      // Closing after the failure is allowed.
      await page.keyboard.press('Escape')
      await page.getByRole('dialog').waitFor({ state: 'detached' })

      // Reopen the same intent; this attempt hangs so it must not be closable.
      state.purchaseMode = 'slow'
      await page.getByText('Plan 30GB', { exact: true }).click()
      await page.getByRole('dialog').waitFor()
      await pressMainButton(page)
      await delay(150)
      await page.keyboard.press('Escape')
      const dialog = page.getByRole('dialog')
      await dialog.locator('button[aria-label="Close"]').first().click({ force: true })
      await dialog.locator('button[aria-label="Close"]').first().waitFor({ state: 'attached' })
      assert.equal(await dialog.count(), 1, 'pending checkout was dismissed')

      await page.getByRole('button', { name: 'View service' }).waitFor({ timeout: 15_000 })
      const successArt = page.locator('[data-brand="purchase-success"]')
      assert.equal(await successArt.count(), 1, 'purchase success art missing')
      await snap(page, 'purchase-success-en')
      assert.equal(
        await successArt.getAttribute('aria-hidden'),
        'true',
        'purchase success art must be decorative',
      )
      const successBox = await successArt.boundingBox()
      assert.ok(
        successBox && successBox.width > 0 && successBox.height > 0,
        'purchase success art failed to render',
      )
      const purchaseRequests = requests.filter((request) => request.action === 'purchase')
      assert.equal(purchaseRequests.length, 2, 'expected two purchase attempts')
      assert.ok(purchaseRequests[0].idempotencyKey, 'purchase must send an Idempotency-Key')
      assert.equal(
        purchaseRequests[0].idempotencyKey,
        purchaseRequests[1].idempotencyKey,
        'retry used a new idempotency key',
      )
      await page.keyboard.press('Escape')
      await page.getByRole('dialog').waitFor({ state: 'detached' })
      assert.equal(await page.evaluate(() => document.body.style.overflow), '')
      await context.close()
    })

    // ------------------------------------------------------------------
    // Brand: the ZaltiVPN name and the generated art are actually rendered
    // ------------------------------------------------------------------
    await step('brand: ZaltiVPN name and generated art render', async () => {
      const state = createState({ invoices: [] })
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/`)
      await page.getByRole('navigation', { name: 'ZaltiVPN' }).waitFor()

      const mark = page.locator('header [data-brand="mark"]')
      await mark.waitFor()
      const box = await mark.boundingBox()
      assert.ok(box && box.width > 0 && box.height > 0, 'header brand mark failed to render')

      const emptyArt = page.locator('[data-brand="empty-service"]')
      await emptyArt.waitFor()
      assert.equal(
        await emptyArt.getAttribute('aria-hidden'),
        'true',
        'empty-state art must be decorative',
      )
      const emptyBox = await emptyArt.boundingBox()
      assert.ok(
        emptyBox && emptyBox.width > 0 && emptyBox.height > 0,
        'empty-state art failed to render',
      )

      const body = await page.locator('body').innerText()
      assert.ok(!body.includes('Mirza'), 'the old brand name is still rendered')
      await context.close()
    })

    // ------------------------------------------------------------------
    // I1: renew flow targets the existing service
    // ------------------------------------------------------------------
    await step('I1 renew flow calls renew with the service username', async () => {
      const state = createState({ services: { alpha: {} } })
      const { context, page, requests } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/plans?renew=alpha`)
      await page.getByText('Renewing “alpha”', { exact: false }).waitFor()
      await selectPanelAndPlan(page)
      const dialog = page.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByText('Renew service', { exact: true }).first().waitFor()
      await pressMainButton(page)
      await page.getByRole('button', { name: 'View service' }).waitFor()

      const renew = requests.find((request) => request.action === 'renew')
      assert.ok(renew, 'renew was not called')
      assert.equal(renew.method, 'POST')
      assert.equal(renew.params.username, 'alpha')
      assert.equal(renew.params.product_id, 'plan-30')
      assert.ok(renew.idempotencyKey, 'renew must send an Idempotency-Key')
      await context.close()
    })

    // ------------------------------------------------------------------
    // I2: token bound to the Telegram identity; logout clears caches
    // ------------------------------------------------------------------
    await step('I2 foreign token and caches are cleared; logout clears again', async () => {
      const state = createState()
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.addInitScript(() => {
        try {
          localStorage.setItem('mirza.miniapp.token', 'foreign-token')
          localStorage.setItem('mirza.miniapp.token.owner', '999')
          localStorage.setItem(
            'mirza.miniapp.sub.other',
            JSON.stringify({ link: 'https://sub.example.com/other', savedAt: 1 }),
          )
          localStorage.setItem('mirza.miniapp.botlink', 'https://t.me/oldbot')
        } catch {
          // ignore
        }
      })
      await page.goto(`${BASE_URL}/`)
      await page.getByText('Wallet', { exact: true }).first().waitFor()
      await page.waitForFunction(
        () => localStorage.getItem('mirza.miniapp.token') === 'audit-token',
      )
      const stored = await page.evaluate(() => ({
        token: localStorage.getItem('mirza.miniapp.token'),
        owner: localStorage.getItem('mirza.miniapp.token.owner'),
        sub: localStorage.getItem('mirza.miniapp.sub.other'),
        bot: localStorage.getItem('mirza.miniapp.botlink'),
      }))
      assert.equal(stored.owner, '1')
      assert.equal(stored.sub, null, 'subscription cache survived an identity change')
      assert.equal(stored.bot, null, 'bot link survived an identity change')

      await page.goto(`${BASE_URL}/account`)
      await page.getByRole('button', { name: 'Log out' }).waitFor()
      await page.evaluate(() => {
        localStorage.setItem(
          'mirza.miniapp.sub.other',
          JSON.stringify({ link: 'https://sub.example.com/other', savedAt: 1 }),
        )
        localStorage.setItem('mirza.miniapp.botlink', 'https://t.me/oldbot')
      })
      await page.getByRole('button', { name: 'Log out' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByRole('button', { name: 'Log out' }).click()
      await page.getByText('You are logged out', { exact: true }).waitFor()
      const afterLogout = await page.evaluate(() => ({
        token: localStorage.getItem('mirza.miniapp.token'),
        owner: localStorage.getItem('mirza.miniapp.token.owner'),
        sub: localStorage.getItem('mirza.miniapp.sub.other'),
        bot: localStorage.getItem('mirza.miniapp.botlink'),
      }))
      // The cached identity data is gone. The mock WebView never closes, so the
      // still-valid initData re-verifies and a fresh token for this user appears.
      assert.equal(afterLogout.sub, null)
      assert.equal(afterLogout.bot, null)
      assert.notEqual(afterLogout.token, 'foreign-token')
      assert.equal(afterLogout.owner, '1')
      await context.close()
    })

    // ------------------------------------------------------------------
    // I3: session errors keep the real message and offer retry
    // ------------------------------------------------------------------
    await step('I3 session error shows a retryable message, then recovers', async () => {
      const state = createState({ verifyMode: 'fail-once' })
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/services`)
      await page.getByText('Server error. Please try again.', { exact: true }).waitFor()
      assert.equal(
        await page.getByText('Open this app inside Telegram', { exact: true }).count(),
        0,
        'session error was shown as an unauthenticated notice',
      )
      await page.getByRole('button', { name: 'Try signing in again' }).click()
      await page.getByPlaceholder('Search username…').waitFor()
      await context.close()
    })

    // ------------------------------------------------------------------
    // #1: BackButton closes the sheet before the page navigates
    // ------------------------------------------------------------------
    await step('#1 BackButton closes the sheet first, then navigates', async () => {
      const state = createState()
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/services`)
      await page.locator('a[href*="/services/alpha"]').click()
      await page.getByRole('heading', { name: 'Service details' }).waitFor()
      await page.getByRole('button', { name: 'Report an issue' }).click()
      await page.getByRole('dialog').waitFor()

      await pressBackButton(page)
      await page.getByRole('dialog').waitFor({ state: 'detached' })
      assert.match(page.url(), /\/services\/alpha$/, 'sheet back closed the page too')

      await pressBackButton(page)
      await page.waitForURL('**/services')
      await context.close()
    })

    // ------------------------------------------------------------------
    // I4: nested sheets close top-first and unlock scroll last
    // ------------------------------------------------------------------
    await step('I4 nested sheets: Escape closes only the top sheet', async () => {
      const state = createState({ balance: 0 })
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/plans`)
      await selectPanelAndPlan(page)
      await page.getByRole('dialog').waitFor()
      assert.equal(await page.evaluate(() => document.body.style.overflow), 'hidden')

      await pressMainButton(page) // short balance -> opens top-up
      await page.getByRole('dialog').nth(1).waitFor()
      assert.equal(await page.getByRole('dialog').count(), 2)

      // Back closes only the top sheet...
      await pressBackButton(page)
      await delay(200)
      assert.equal(await page.getByRole('dialog').count(), 1, 'back closed both sheets')
      assert.equal(await page.evaluate(() => document.body.style.overflow), 'hidden')

      // ...and Escape closes the last one, restoring the scroll.
      await page.keyboard.press('Escape')
      await page.getByRole('dialog').waitFor({ state: 'detached' })
      assert.equal(await page.evaluate(() => document.body.style.overflow), '')
      await context.close()
    })

    // ------------------------------------------------------------------
    // #6: home walks pages until an active service
    // ------------------------------------------------------------------
    await step('#6 home fetches further invoice pages to find an active service', async () => {
      const state = createState({
        pageSize: 2,
        invoices: [
          { username: 'old1', status: 'end_of_time', expire: '1403/01/01', note: null, cached: false },
          { username: 'old2', status: 'end_of_volume', expire: '1403/01/02', note: null, cached: false },
          { username: 'gamma', status: 'active', expire: '1404/02/10', note: null, cached: false },
        ],
        services: { gamma: {} },
      })
      const { context, page, requests } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/`)
      await page.locator('bdi', { hasText: 'gamma' }).first().waitFor()
      assert.ok(
        requests.some((request) => request.action === 'invoices' && request.params.page === '2'),
        'home did not request page 2',
      )
      await context.close()
    })

    // ------------------------------------------------------------------
    // #9: default language
    // ------------------------------------------------------------------
    await step('#9 default language is fa for every client; stored choice wins', async () => {
      const enState = createState()
      const en = await openContext(browser, {
        state: enState,
        user: { id: 1, first_name: 'Audit', language_code: 'en' },
        locale: 'en-US',
      })
      await en.page.goto(`${BASE_URL}/`)
      await en.page.waitForFunction(() => document.documentElement.lang === 'fa')
      assert.equal(await en.page.evaluate(() => document.documentElement.dir), 'rtl')
      await en.context.close()

      const storedState = createState()
      const stored = await openContext(browser, {
        state: storedState,
        user: { id: 1, first_name: 'Audit', language_code: 'fa' },
        lang: 'en',
        locale: 'fa-IR',
      })
      await stored.page.goto(`${BASE_URL}/`)
      await stored.page.waitForFunction(() => document.documentElement.lang === 'en')
      assert.equal(await stored.page.evaluate(() => document.documentElement.dir), 'ltr')
      await stored.context.close()
    })

    // ------------------------------------------------------------------
    // #10 + #12: top-up confirmation and clipboard fallback
    // ------------------------------------------------------------------
    await step('#10 refunded/unrelated balance never confirms; #12 card copy falls back', async () => {
      const state = createState({
        balance: 100000,
        paymentHistory: [
          {
            id_order: 'ORD-TOP',
            price: '100000',
            Payment_Method: 'cart to cart',
            payment_Status: 'waiting',
            time: '2024/06/02 13:00:00',
            reconciled: null,
            refunded_at: '2024/06/03 10:00:00',
          },
        ],
      })
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/wallet`)
      await page.getByRole('button', { name: 'Top up' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByRole('button', { name: 'Continue to payment' }).click()
      await page.getByText('6037 9912 3456 7890', { exact: true }).waitFor()

      // An unrelated credit arrived after the order was created.
      state.balance = 250000
      await dialog.getByRole('button', { name: 'Check status' }).click()
      await page.getByText('The payment is not confirmed yet', { exact: false }).waitFor()
      assert.equal(await page.getByText('Top-up received', { exact: true }).count(), 0)

      await page.evaluate(() => {
        navigator.clipboard.writeText = async () => {
          throw new Error('clipboard denied')
        }
        document.execCommand = (command) => {
          window.__test.execCopy = document.querySelector('textarea')?.value ?? ''
          return command === 'copy'
        }
      })
      await dialog.getByRole('button', { name: 'Copy' }).click()
      await page.getByText('Copied', { exact: true }).waitFor()
      assert.equal(
        await page.evaluate(() => window.__test.execCopy),
        '6037991234567890',
      )
      await context.close()
    })

    // ------------------------------------------------------------------
    // #15: terms error links to the account screen
    // ------------------------------------------------------------------
    await step('#15 terms error at checkout links to /account', async () => {
      const state = createState({ purchaseMode: 'terms' })
      const { context, page } = await openContext(browser, { state, user, lang: 'en' })
      await page.goto(`${BASE_URL}/plans`)
      await selectPanelAndPlan(page)
      await pressMainButton(page)
      await page.getByText('Please accept the terms in the bot before buying.', { exact: true }).waitFor()
      await page.getByRole('link', { name: 'Manage in account' }).click()
      await page.waitForURL('**/account')
      await context.close()
    })

    // ------------------------------------------------------------------
    // I5 + I6: production shell and subdirectory API base
    // ------------------------------------------------------------------
    // php is not installed on this host, so a tiny static shell serves the
    // built app at both /app/ and /mirza/app/ with the same manifest wiring the
    // PHP shell uses. The client-side basename/API derivation is what is tested.
    const shellServer = await startShellServer(PHP_PORT)

    const openShellContext = async () => {
      const state = createState()
      const context = await browser.newContext({ viewport: { width: 390, height: 844 } })
      await context.addInitScript(mockTelegram, user)
      await context.addInitScript(() => {
        try {
          localStorage.setItem('mirza.miniapp.lang.v2', 'en')
        } catch {
          // ignore
        }
      })
      const requests = []
      await context.route('**/js/telegram-web-app.js', (route) => route.fulfill({ body: '' }))
      await context.route('**/api/**', async (route) => {
        const request = route.request()
        const url = new URL(request.url())
        if (url.pathname.endsWith('/api/verify')) {
          return route.fulfill({ json: { status: true, token: 'audit-token' } })
        }
        const isPost = request.method() === 'POST'
        const body = isPost ? (request.postDataJSON() ?? {}) : {}
        const action = isPost ? body.actions : url.searchParams.get('actions')
        const params = isPost ? body : Object.fromEntries(url.searchParams.entries())
        requests.push({ action, pathname: url.pathname })
        const response = await handleAction(action, params, state)
        return route.fulfill({ status: actionStatus(response), json: actionBody(response) })
      })
      const page = await context.newPage()
      page.on('pageerror', (error) => console.log('SHELL PAGE ERROR', error.message))
      return { context, page, requests }
    }

    await step('I5 /app/index.php renders the app (not not-found)', async () => {
      const { context, page, requests } = await openShellContext()
      await page.goto(`http://127.0.0.1:${PHP_PORT}/app/index.php`)
      await page.getByText('Wallet', { exact: true }).first().waitFor()
      assert.equal(await page.getByText('Page not found', { exact: true }).count(), 0)
      assert.ok(
        requests.some((request) => request.action === 'user_info'),
        'the app did not call the API',
      )
      assert.ok(
        requests.every((request) => request.pathname === '/api/miniapp'),
        `expected /api, got ${[...new Set(requests.map((request) => request.pathname))].join(', ')}`,
      )
      // The ?next=1 tester shell loads this shim from the app-next build.
      if (fs.existsSync(path.join(repoRoot, 'app-next/manifest.json'))) {
        assert.ok(
          fs.existsSync(path.join(repoRoot, 'app-next/js/telegram-web-app.js')),
          'tester build is missing js/telegram-web-app.js',
        )
      }
      await context.close()
    })

    await step('I6 subdirectory deployment derives /mirza/api from /mirza/app', async () => {
      const { context, page, requests } = await openShellContext()
      await page.goto(`http://127.0.0.1:${PHP_PORT}/mirza/app/index.php`)
      await page.getByText('Wallet', { exact: true }).first().waitFor()
      assert.equal(await page.getByText('Page not found', { exact: true }).count(), 0)
      assert.ok(
        requests.some((request) => request.action === 'user_info'),
        'the app did not call the API',
      )
      assert.ok(
        requests.every((request) => request.pathname.startsWith('/mirza/api/')),
        `expected /mirza/api, got ${[...new Set(requests.map((request) => request.pathname))].join(', ')}`,
      )
      await context.close()
    })
    await new Promise((resolve) => shellServer.close(resolve))
  } finally {
    if (browser) await browser.close()
    vite.kill('SIGTERM')
  }

  if (failures.length > 0) {
    console.error(`\n${failures.length} audit test(s) failed.`)
    process.exitCode = 1
  } else {
    console.log('\nAll audit fix tests passed.')
  }
}

run().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
