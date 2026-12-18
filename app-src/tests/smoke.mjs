#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the service-management screens.
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives: home -> services (search, status chips, load more) -> detail
 * (copy, QR, toggle, note, rotate confirm, delete expired, report) -> trial CTA,
 * in English (LTR) and Persian (RTL).
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke.mjs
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
  throw new Error(
    'Playwright not found. Install it in app-src or set PLAYWRIGHT_MODULE to its index.mjs.',
  )
}

// ---------------------------------------------------------------------------
// Mock API state (mutated by the mutation actions, like the PHP handlers).
// ---------------------------------------------------------------------------
// id_invoice is a 32-char hex token (bin2hex(random_bytes(16))), not a number:
// alpha is letter-first, gamma is digit-prefix, beta is a third hex shape.
const INVOICES = {
  alpha: { username: 'alpha', id_invoice: 'abcdef0123456789abcdef0123456789', status: 'active', expire: '1403/12/29', note: null, cached: false },
  beta: { username: 'beta', id_invoice: 'beefbeefbeefbeefbeefbeefbeefbeef', status: 'end_of_time', expire: '1403/01/02', note: 'old note', cached: false },
  gamma: { username: 'gamma', id_invoice: '1234567890abcdef1234567890abcdef', status: 'active', expire: '1404/02/10', note: null, cached: false },
  // Added to usernames only for the orphaned-service / delete-failure steps so
  // the earlier list flows keep their page shapes.
  delta: { username: 'delta', id_invoice: 'deadfeedcafebabe0123456789abcdef', status: 'active', expire: '1404/03/01', note: null, cached: false },
  zeta: { username: 'zeta', id_invoice: 'f00dbabe1234567890abcdefdeadc0de', status: 'active', expire: '1404/03/02', note: null, cached: false },
}

const state = {
  usernames: ['alpha', 'beta', 'gamma'],
  status: { alpha: 'active', beta: 'expired', gamma: 'active' },
  links: { alpha: 'https://sub.example.com/alpha', gamma: 'https://sub.example.com/gamma' },
  notes: { alpha: '', beta: 'old note', gamma: '' },
  requests: [],
  reports: [],
  trialCreated: false,
  // feature_status is cached client-side for 60s, so the delete_service step
  // runs in its own fresh context with this flipped on (see below); the
  // first (en) context keeps it off so beta still covers delete_expired.
  deleteServiceEnabled: false,
  deleteServiceRequests: [],
  deleteServiceMismatches: [],
  // Orphaned-service / delete-failure mocks (delta + zeta steps only).
  panelMissing: {},
  deleteFailure: {},
  pendingRemove: {},
  autoRenewEnabled: true,
  autoRenewOn: false,
  // Stored spec echoed by the service detail after a set, like the real
  // mini_service re-read: the summary and the reopened sheet prefill from it.
  autoRenewSpec: null,
  autoRenewRequests: [],
}

/**
 * 17-field auto-renew DTO mirroring mini_auto_renew_dto(): the service detail
 * and the set/off responses all carry the same allow-list shape.
 */
function autoRenewPayload(overrides = {}) {
  return {
    flag: state.autoRenewEnabled,
    eligible: true,
    reason: null,
    enabled: false,
    mode: null,
    custom_volume: true,
    volume_gb: null,
    days: null,
    product_id: null,
    product_name: null,
    price: null,
    renew_at_any_price: true,
    retries: 1,
    attempts: 0,
    last_attempt_at: 0,
    max_retries: 2,
    default_retries: 1,
    ...overrides,
  }
}

/** Simulated server page size (the real handler caps at 10). */
const PAGE_SIZE = 2

function servicePayload(username) {
  if (username === 'trial_ab12') {
    return {
      status: 'active',
      username,
      product_name: 'Trial Plan',
      total_traffic_gb: 1,
      used_traffic_gb: 0,
      remaining_traffic_gb: 1,
      expiration_time: '1403/12/20',
      last_subscription_update: null,
      online_at: 'offline',
      service_output: [{ type: 'link', value: 'https://sub.example.com/trial' }],
      panel_id: 'panel-1',
      // Minimal DTO: the card gate must tolerate a partial auto_renew object.
      auto_renew: { flag: false, eligible: false, enabled: false },
    }
  }
  if (!state.usernames.includes(username)) return null
  const status = state.status[username] ?? 'active'
  const isBeta = username === 'beta'
  const link = state.links[username]
  const output = []
  if (link) output.push({ type: 'link', value: link })
  if (!isBeta) {
    output.push({ type: 'config', value: `vless://uuid-${username}@example.com:443?type=ws#${username}` })
    output.push({ type: 'password', value: `pass-${username}` })
  }
  return {
    status,
    username,
    id_invoice: INVOICES[username]?.id_invoice ?? '',
    product_name: isBeta ? 'Expired Plan' : 'Plan 30GB',
    total_traffic_gb: isBeta ? 10 : 30,
    used_traffic_gb: isBeta ? 10 : 12.5,
    remaining_traffic_gb: isBeta ? 0 : 17.5,
    expiration_time: INVOICES[username]?.expire ?? '1403/12/29',
    last_subscription_update: isBeta ? null : '1403/09/01 12:00:00',
    online_at: isBeta ? 'offline' : 'online',
    service_output: output,
    panel_id: 'panel-1',
    pending_remove_request: state.pendingRemove[username] === true,
    auto_renew: autoRenewPayload({
      // Only alpha's renewal is enabled in this mock, after auto_extend_set.
      enabled: state.autoRenewOn && username === 'alpha',
      ...(state.autoRenewOn && username === 'alpha' ? state.autoRenewSpec ?? {} : {}),
    }),
  }
}

function invoicesPayload(params) {
  const page = Math.max(1, Number(params.page) || 1)
  const q = String(params.q ?? '').toLowerCase()
  const rows = state.usernames
    .map((username) => INVOICES[username])
    .filter(Boolean)
    .filter((row) => !q || row.username.toLowerCase().includes(q))
    .map((row) => ({ ...row, note: state.notes[row.username] }))
  const limit = PAGE_SIZE
  const start = (page - 1) * limit
  return {
    status: true,
    msg: 'Successful',
    obj: rows.slice(start, start + limit),
    meta: {
      currentPage: page,
      totalPages: Math.max(1, Math.ceil(rows.length / limit)),
      totalItems: rows.length,
      limit,
    },
  }
}

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          codeInvitation: 'invite123',
          balance: '125000',
          phone: '09120000000',
          count_order: state.usernames.length,
          count_payment: 1,
          group_type: 'normal',
          time_join: '1403/01/01',
          affiliatescount: 0,
        },
      }
    case 'feature_status':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          toggle_service: true,
          edit_note: true,
          report_issue: true,
          delete_expired: true,
          delete_service: state.deleteServiceEnabled,
          auto_renew: state.autoRenewEnabled,
          change_link: true,
          ticket_status: true,
          channel_check: true,
          usertest: true,
          terms_required: false,
          terms_accepted: true,
          test_account_available: true,
        },
      }
    case 'invoices':
      return invoicesPayload(params)
    case 'service': {
      const username = String(params.username ?? '')
      // Panel row deleted: the real mini_service answers 404 Panel Not Found
      // even though the invoice row still belongs to the user.
      if (state.panelMissing[username]) {
        return { __status: 404, __body: { status: false, msg: 'Panel Not Found', obj: {} } }
      }
      const payload = servicePayload(username)
      return payload
        ? { status: true, msg: 'Successful', obj: payload }
        : { status: false, msg: 'Service Not Found', obj: {} }
    }
    case 'extra_options':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          username: String(params.username ?? ''),
          balance: 125000,
          discount: 0,
          volume: { enabled: false, unit_price: 0, min: 1, max: 0 },
          time: { enabled: false, unit_price: 0, min: 1, max: 0 },
        },
      }
    case 'service_toggle': {
      const enabled = params.active === true || String(params.active) === 'true' || String(params.active) === '1'
      state.status[String(params.username)] = enabled ? 'active' : 'disabled'
      return { status: true, msg: 'Successful', obj: { status: enabled ? 'active' : 'disabled' } }
    }
    case 'edit_note': {
      state.notes[String(params.username)] = String(params.note ?? '')
      return { status: true, msg: 'Successful', obj: { note: state.notes[String(params.username)], panel_synced: true } }
    }
    case 'change_link': {
      const username = String(params.username)
      state.links[username] = `https://sub.example.com/${username}-new`
      return { status: true, msg: 'Successful', obj: { subscription_url: state.links[username] } }
    }
    case 'delete_expired': {
      const username = String(params.username)
      state.usernames = state.usernames.filter((item) => item !== username)
      return { status: true, msg: 'Successful', obj: { panel_removed: true } }
    }
    case 'delete_service': {
      const username = String(params.username)
      const failure = state.deleteFailure[username]
      if (failure) {
        const status =
          failure === 'pending_request' ? 409 : failure === 'panel_failed' ? 502 : 503
        return { __status: status, __body: { status: false, msg: failure, obj: {} } }
      }
      // The handler asserts the verbatim hex token + idempotency key arrive;
      // mismatches are recorded (not thrown, so the route still fulfills)
      // and asserted empty by the delete_service step below.
      const expected = INVOICES[username]?.id_invoice ?? ''
      if (String(params.id_invoice ?? '') !== expected) {
        state.deleteServiceMismatches.push(
          `${username}: id_invoice ${JSON.stringify(params.id_invoice)} !== ${JSON.stringify(expected)}`,
        )
      }
      if (typeof params.idempotency_key !== 'string' || !params.idempotency_key.trim()) {
        state.deleteServiceMismatches.push(`${username}: idempotency_key missing or empty`)
      }
      state.deleteServiceRequests.push({
        username,
        id_invoice: params.id_invoice,
        idempotency_key: params.idempotency_key,
      })
      state.usernames = state.usernames.filter((item) => item !== username)
      return { status: true, msg: 'Successful', obj: { panel_removed: true } }
    }
    case 'custom_price':
      return {
        status: true,
        msg: 'Successful',
        obj: { price: 45000, traffic_min: 1, traffic_max: 100, time_min: 1, time_max: 90 },
      }
    case 'services':
      return {
        status: true,
        msg: 'Successful',
        obj: [
          {
            id: 'p1',
            name: '30G / 30d',
            description: '',
            price: 45000,
            traffic_gb: 30,
            time_days: 30,
            category_id: null,
            country_id: 'panel-1',
            time_range_id: 1,
          },
        ],
      }
    case 'auto_extend_preview':
      state.autoRenewRequests.push({ action, ...params })
      return {
        status: true,
        msg: 'Successful',
        obj: {
          price: 45000,
          balance: 125000,
          sufficient: true,
          mode: 'product',
          spec: { product_id: 'p1', product_name: '30G / 30d', volume_gb: 30, days: 30 },
          max_retries: 2,
          default_retries: 1,
        },
      }
    case 'auto_extend_set':
      state.autoRenewRequests.push({ action, ...params })
      state.autoRenewOn = true
      state.autoRenewSpec = {
        mode: 'volume_days',
        volume_gb: 30,
        days: 30,
        price: 45000,
        retries: 2,
      }
      return {
        status: true,
        msg: 'Successful',
        obj: {
          auto_renew: autoRenewPayload({
            // The real set re-reads the row: the stored spec is what the
            // summary and the reopened sheet prefill from.
            enabled: true,
            mode: 'volume_days',
            volume_gb: 30,
            days: 30,
            price: 45000,
            retries: 2,
          }),
          price: 45000,
          balance: 125000,
          sufficient: true,
        },
      }
    case 'auto_extend_off':
      state.autoRenewRequests.push({ action, ...params })
      state.autoRenewOn = false
      state.autoRenewSpec = null
      return { status: true, msg: 'Successful', obj: { auto_renew: autoRenewPayload({ enabled: false }) } }
    case 'report_issue':
      state.reports.push({ username: params.username, text: params.text })
      return { status: true, msg: 'Successful', obj: { ticket: 'ticket1234' } }
    case 'usertest':
      state.trialCreated = true
      return {
        status: true,
        msg: 'Successful',
        obj: {
          username: 'trial_ab12',
          subscription_url: 'https://sub.example.com/trial',
          configs: [],
        },
      }
    default:
      return { status: false, msg: `Unmocked action: ${action}`, obj: {} }
  }
}

// ---------------------------------------------------------------------------
// Telegram WebApp mock injected before the app bundle runs.
// ---------------------------------------------------------------------------
function mockTelegram() {
  const listeners = new Map()
  window.__test = { copied: [], openedLinks: [], haptics: [], swipesDisabled: 0, swipesEnabled: 0 }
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
    disableVerticalSwipes() {
      window.__test.swipesDisabled += 1
    },
    enableVerticalSwipes() {
      window.__test.swipesEnabled += 1
    },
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
    // The app falls back to execCommand; the toast assertion still applies.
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
        viewport: { width: Number(process.env.SMOKE_VIEWPORT_W ?? 390), height: 844 },
        hasTouch: true,
        isMobile: true,
        locale: lang === 'fa' ? 'fa-IR' : 'en-US',
      })
      await context.addInitScript(mockTelegram)
      await context.addInitScript((value) => {
        try {
          localStorage.setItem('mirza.miniapp.lang.v2', value)
        } catch {
          // Opaque origins (about:blank) have no localStorage.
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
        // Failure mocks carry an explicit HTTP status like the PHP handlers.
        if (result && typeof result === 'object' && '__status' in result) {
          return route.fulfill({ status: result.__status, json: result.__body })
        }
        return route.fulfill({ json: result })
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
    // English / LTR: full happy path
    // ------------------------------------------------------------------
    const { context: enContext, page: en } = await openContext('en')
    await en.goto(`${BASE_URL}/`)

    await step('home renders LTR dashboard with wallet and active service', async () => {
      assert.equal(await en.evaluate(() => document.documentElement.dir), 'ltr')
      await en.getByText('Wallet', { exact: true }).waitFor()
      await en.locator('bdi', { hasText: 'alpha' }).first().waitFor()
      await en.getByRole('button', { name: 'Connect' }).waitFor()
      await en.getByRole('link', { name: /Support/ }).first().waitFor()
      const brand = en.locator('header [data-brand="mark"]')
      assert.equal(await brand.count(), 1, 'home header brand mark missing')
      assert.equal(await brand.getAttribute('aria-hidden'), 'true', 'decorative brand mark must be aria-hidden')
      await en.getByRole('navigation', { name: 'ZaltiVPN' }).waitFor()
      await snap(en, 'home-en')
    })

    await step('connect sheet shows local QR, copy and client import links', async () => {
      await en.getByRole('button', { name: 'Connect' }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      assert.equal(await dialog.locator('svg').count() > 0, true, 'QR svg missing')
      await dialog.locator('a[href^="v2rayng://"]').waitFor()
      await dialog.locator('a[href^="streisand://"]').waitFor()
      await dialog.locator('a[href^="hiddify://"]').waitFor()
      await dialog.locator('a[href^="sing-box://"]').waitFor()
      const happLink = dialog.locator('a[href^="happ://"]')
      await happLink.waitFor()
      assert.equal(
        await happLink.getAttribute('href'),
        'happ://add/https://sub.example.com/alpha',
        'Happ import link must carry the raw subscription URL',
      )
      assert.equal(await happLink.locator('bdi').getAttribute('dir'), 'ltr', 'client label must stay LTR')
      assert.equal((await happLink.locator('bdi').innerText()).trim(), 'Happ')
      await dialog.getByRole('button', { name: 'Copy link' }).click()
      await en.getByText('Copied', { exact: true }).waitFor()
      const copied = await en.evaluate(() => window.__test.copied)
      assert.ok(copied.includes('https://sub.example.com/alpha'), 'subscription link not copied')
      await snap(en, 'connect-sheet-en')
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('services list paginates with Load more (page 2 requested)', async () => {
      await en.getByRole('link', { name: 'My services' }).first().click()
      await en.waitForURL('**/services')
      await en.locator('a[href*="/services/alpha"]').waitFor()
      await en.getByRole('button', { name: 'Load more' }).click()
      await en.locator('a[href*="/services/gamma"]').waitFor()
      assert.ok(
        state.requests.some((request) => request.action === 'invoices' && request.params.page === '2'),
        'invoices page 2 was not requested',
      )
      await snap(en, 'services-en')
    })

    await step('pull to refresh disables Telegram vertical swipes while refreshing', async () => {
      await en.evaluate(() => window.scrollTo(0, 0))
      const client = await en.context().newCDPSession(en)
      const before = state.requests.filter((request) => request.action === 'invoices').length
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
      await en.waitForFunction(() => window.__test.swipesEnabled > 0)
      const after = state.requests.filter((request) => request.action === 'invoices').length
      assert.ok(after > before, 'pull-to-refresh did not refetch invoices')
      assert.ok(
        (await en.evaluate(() => window.__test.swipesDisabled)) > 0,
        'Telegram vertical swipes were never disabled',
      )
      await client.detach()
    })

    await step('search is debounced and filters the list', async () => {
      const search = en.getByPlaceholder('Search username…')
      await search.fill('gam')
      await en.locator('a[href*="/services/gamma"]').waitFor()
      await en.locator('a[href*="/services/alpha"]').waitFor({ state: 'detached' })
      await search.fill('')
      await en.locator('a[href*="/services/alpha"]').waitFor()
    })

    await step('status chips filter the list', async () => {
      await en.getByRole('button', { name: 'Expired', exact: true }).click()
      await en.locator('a[href*="/services/beta"]').waitFor()
      await en.locator('a[href*="/services/alpha"]').waitFor({ state: 'detached' })
      await en.getByRole('button', { name: 'All', exact: true }).click()
      await en.locator('a[href*="/services/alpha"]').waitFor()
    })

    await step('expired detail: report issue then delete expired service', async () => {
      await en.locator('a[href*="/services/beta"]').click()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()

      // beta has no subscription link: the import grid must not render at all.
      await en.getByText('No subscription link is available for this service.').waitFor()
      assert.equal(
        await en
          .locator(
            'a[href^="v2rayng://"], a[href^="streisand://"], a[href^="hiddify://"], a[href^="sing-box://"], a[href^="happ://"]',
          )
          .count(),
        0,
        'import grid rendered without a subscription link',
      )

      await en.getByRole('button', { name: 'Report an issue' }).click()
      await en.locator('#report-text').fill('It will not connect at all')
      await en.getByRole('button', { name: 'Send report' }).click()
      await en.getByText('Your report was submitted', { exact: false }).waitFor()
      assert.ok(
        state.reports.some(
          (report) =>
            String(report.text).includes('Service: beta') &&
            String(report.text).includes('It will not connect at all'),
        ),
        'report payload missing service context',
      )
      await en.getByRole('button', { name: 'Delete expired service' }).click()
      await en.getByRole('button', { name: 'Yes, delete it' }).click()
      await en.waitForURL('**/services')
      await en.locator('a[href*="/services/beta"]').waitFor({ state: 'detached' })
    })

    await step('active detail: toggle, note, rotate confirm, copy, QR, configs', async () => {
      await en.locator('a[href*="/services/alpha"]').click()
      await en.getByRole('heading', { name: 'Service details' }).waitFor()

      const toggle = en.getByRole('switch', { name: 'Service status' })
      await toggle.waitFor()
      assert.equal(await toggle.getAttribute('aria-checked'), 'true')
      await toggle.click()
      await en.getByText('Service status updated', { exact: true }).waitFor()
      await en.getByRole('switch', { name: 'Service status' }).waitFor()
      assert.equal(await en.getByRole('switch', { name: 'Service status' }).getAttribute('aria-checked'), 'false')

      await en.getByRole('button', { name: 'Change' }).click()
      await en.locator('#service-note').fill('hello note')
      await en.getByRole('button', { name: 'Save' }).click()
      await en.getByText('Note saved', { exact: true }).waitFor()
      await en.getByText('hello note').waitFor()

      // Clearing the note must clear the display too (the last known note is
      // only a fallback when the invoice row disappears).
      await en.getByRole('button', { name: 'Change' }).click()
      await en.locator('#service-note').fill('')
      await en.getByRole('button', { name: 'Save' }).click()
      await en.getByText('No note yet', { exact: true }).waitFor()
      await en.getByText('hello note').waitFor({ state: 'detached' })

      await en.getByRole('button', { name: 'Rotate link' }).click()
      const rotateDialog = en.getByRole('dialog')
      await rotateDialog.getByText('connected devices disconnect', { exact: false }).waitFor()
      await rotateDialog.getByRole('button', { name: 'Yes, rotate it' }).click()
      await en.getByText('New subscription link generated', { exact: true }).waitFor()
      await en.getByText('https://sub.example.com/alpha-new').waitFor()
      await snap(en, 'detail-active-en')

      await en.getByRole('button', { name: 'Copy link' }).click()
      await en.getByText('Copied', { exact: true }).waitFor()
      const copied = await en.evaluate(() => window.__test.copied)
      assert.ok(copied.includes('https://sub.example.com/alpha-new'), 'rotated link not copied')

      assert.equal(await en.locator('svg title').filter({ hasText: 'Subscription QR' }).count() > 0, true)
      await en.locator('a[href^="v2rayng://"]').waitFor()
      const detailHapp = en.locator('a[href^="happ://"]')
      await detailHapp.waitFor()
      assert.equal(
        await detailHapp.getAttribute('href'),
        'happ://add/https://sub.example.com/alpha-new',
        'Happ import link must use the raw rotated subscription link',
      )

      await en.getByText('pass-alpha').waitFor({ state: 'detached' })
      await en.getByRole('button', { name: 'Password' }).click()
      await en.getByText('pass-alpha', { exact: true }).waitFor()
      assert.equal(
        state.requests.filter((request) => request.action === 'service_toggle').every((request) => !request.idempotencyKey),
        true,
        'service_toggle must not send an Idempotency-Key',
      )
      assert.ok(
        state.requests.some((request) => request.action === 'edit_note' && request.params.note === 'hello note'),
        'edit_note not sent with the note',
      )
      assert.ok(state.requests.some((request) => request.action === 'change_link'))
      assert.ok(state.requests.some((request) => request.action === 'delete_expired'))
    })
    await enContext.close()

    // ------------------------------------------------------------------
    // Persian / RTL
    // ------------------------------------------------------------------
    const { context: faContext, page: fa } = await openContext('fa')
    await fa.goto(`${BASE_URL}/`)

    await step('home renders RTL with Persian text and digits', async () => {
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      assert.equal(await fa.evaluate(() => document.documentElement.lang), 'fa')
      await fa.getByText('کیف پول', { exact: true }).waitFor()
      const text = await fa.locator('body').innerText()
      assert.match(text, /[۰-۹]/, 'expected Persian digits in fa')
      assert.match(text, /تومان/, 'expected Persian currency label')
      await snap(fa, 'home-fa')
    })

    await step('services list and detail render RTL', async () => {
      await fa.goto(`${BASE_URL}/services`)
      await fa.locator('a[href*="/services/gamma"]').waitFor()
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      await fa.locator('a[href*="/services/gamma"]').click()
      await fa.getByRole('heading', { name: 'جزئیات سرویس' }).waitFor()
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      assert.equal(await fa.getByRole('switch', { name: 'وضعیت سرویس' }).count(), 1)
      const faHapp = fa.locator('a[href^="happ://"]')
      await faHapp.waitFor()
      assert.equal(await faHapp.locator('bdi').getAttribute('dir'), 'ltr', 'fa client labels must stay LTR')
      await snap(fa, 'detail-fa')
    })
    await faContext.close()

    // ------------------------------------------------------------------
    // auto-renew: card -> setup sheet -> preview -> set -> summary
    // -> prefilled sheet -> off
    // ------------------------------------------------------------------
    const { context: arContext, page: ar } = await openContext('en')
    await ar.goto(`${BASE_URL}/services`)

    await step('auto-renew: switch opens the sheet, previews and enables the spec', async () => {
      await ar.locator('a[href*="/services/alpha"]').first().click()
      await ar.getByRole('heading', { name: 'Service details' }).waitFor()
      await ar.getByText('Auto-renew', { exact: true }).waitFor()
      const autoSwitch = ar.getByRole('switch', { name: 'Auto-renew' })
      assert.equal(await autoSwitch.getAttribute('aria-checked'), 'false', 'card must start disabled')
      await autoSwitch.click()

      const sheet = ar.getByRole('dialog')
      await sheet.waitFor()
      await sheet.getByText('1/3', { exact: false }).waitFor()
      await ar.locator('#auto-renew-volume').fill('30')
      await ar.locator('#auto-renew-days').fill('30')
      // Bounds come from custom_price keyed by the DTO panel_id.
      await sheet.getByText('max 100 GB', { exact: false }).waitFor()
      await sheet.getByRole('button', { name: 'Next' }).click()

      // Step 2 previews on entry: price + wallet from auto_extend_preview.
      await sheet.getByText('Price now', { exact: true }).waitFor()
      await sheet.getByText('45,000', { exact: false }).waitFor()
      assert.equal(
        await sheet.getByRole('button', { name: '1', exact: true }).getAttribute('aria-pressed'),
        'true',
        'retry budget must default to 1',
      )
      await sheet.getByRole('button', { name: '2', exact: true }).click()
      await sheet.getByRole('button', { name: 'Next' }).click()

      await sheet.getByText('3/3', { exact: false }).waitFor()
      await sheet.getByText('30G / 30d', { exact: false }).waitFor()
      await sheet.getByRole('button', { name: 'Enable auto-renew' }).click()
      await ar.getByText('Auto-renew enabled', { exact: true }).waitFor()

      const set = state.autoRenewRequests.find((request) => request.action === 'auto_extend_set')
      assert.ok(set, 'auto_extend_set was not called')
      assert.equal(set.username, 'alpha')
      assert.equal(set.id_invoice, INVOICES.alpha.id_invoice)
      assert.equal(set.mode, 'volume_days')
      assert.equal(Number(set.volume_gb), 30)
      assert.equal(Number(set.days), 30)
      assert.equal(set.renew_at_any_price, true)
      assert.equal(Number(set.retries), 2)
      assert.ok(
        typeof set.idempotency_key === 'string' && set.idempotency_key.trim(),
        'set must send an idempotency key',
      )
      const preview = state.autoRenewRequests.find((request) => request.action === 'auto_extend_preview')
      assert.ok(preview, 'auto_extend_preview was not called')
      assert.equal(preview.mode, 'volume_days')
      assert.ok(
        state.requests.some(
          (request) => request.action === 'custom_price' && request.params.country_id === 'panel-1',
        ),
        'custom_price not keyed by the DTO panel_id',
      )
    })

    await step('auto-renew: summary reopens the prefilled sheet and the switch disables it', async () => {
      await ar.getByRole('button', { name: /30 GB \/ 30 days/ }).click()
      const sheet = ar.getByRole('dialog')
      await sheet.waitFor()
      assert.equal(await ar.locator('#auto-renew-volume').inputValue(), '30', 'sheet must prefill the stored volume')
      assert.equal(await ar.locator('#auto-renew-days').inputValue(), '30', 'sheet must prefill the stored days')
      await sheet.getByRole('button', { name: 'Next' }).click()
      assert.equal(
        await sheet.getByRole('button', { name: '2', exact: true }).getAttribute('aria-pressed'),
        'true',
        'sheet must prefill the stored retry budget',
      )
      assert.equal(
        await sheet.getByRole('switch', { name: 'Renew even if the price rises' }).getAttribute('aria-checked'),
        'true',
        'sheet must prefill the stored price policy',
      )
      await ar.keyboard.press('Escape')
      await sheet.waitFor({ state: 'detached' })

      const autoSwitch = ar.getByRole('switch', { name: 'Auto-renew' })
      assert.equal(await autoSwitch.getAttribute('aria-checked'), 'true')
      await autoSwitch.click()
      await ar.getByText('Auto-renew disabled', { exact: true }).waitFor()
      const off = state.autoRenewRequests.find((request) => request.action === 'auto_extend_off')
      assert.ok(off, 'auto_extend_off was not called')
      assert.equal(off.username, 'alpha')
      assert.equal(off.id_invoice, INVOICES.alpha.id_invoice)
      assert.ok(
        typeof off.idempotency_key === 'string' && off.idempotency_key.trim(),
        'off must send an idempotency key',
      )
      await snap(ar, 'auto-renew-off-en')
    })

    await step('auto-renew: a repeated identical set/off cycle uses fresh keys, not a replay', async () => {
      // Same spec, policy and retry budget as the first cycle: without
      // clearing the persistent keys both intents would replay the stored
      // response (second off would be a no-op, second set would claim success
      // while renewals stay off).
      const autoSwitch = ar.getByRole('switch', { name: 'Auto-renew' })
      await autoSwitch.click()
      const sheet = ar.getByRole('dialog')
      await sheet.waitFor()
      await ar.locator('#auto-renew-volume').fill('30')
      await ar.locator('#auto-renew-days').fill('30')
      await sheet.getByRole('button', { name: 'Next' }).click()
      const setResponse = ar.waitForResponse((response) => {
        const request = response.request()
        return request.method() === 'POST' && (request.postData() ?? '').includes('auto_extend_set')
      })
      await sheet.getByRole('button', { name: '2', exact: true }).click()
      await sheet.getByRole('button', { name: 'Next' }).click()
      await sheet.getByRole('button', { name: 'Enable auto-renew' }).click()
      await setResponse
      await ar.locator('button[role="switch"][aria-label="Auto-renew"][aria-checked="true"]').waitFor()

      const offResponse = ar.waitForResponse((response) => {
        const request = response.request()
        return request.method() === 'POST' && (request.postData() ?? '').includes('auto_extend_off')
      })
      await autoSwitch.click()
      await offResponse
      await ar.locator('button[role="switch"][aria-label="Auto-renew"][aria-checked="false"]').waitFor()

      const sets = state.autoRenewRequests.filter((request) => request.action === 'auto_extend_set')
      const offs = state.autoRenewRequests.filter((request) => request.action === 'auto_extend_off')
      assert.equal(sets.length, 2, 'the second set must issue a request')
      assert.equal(offs.length, 2, 'the second off must issue a request instead of replaying a no-op')
      assert.notEqual(sets[0].idempotency_key, sets[1].idempotency_key, 'set key must be cleared after success')
      assert.notEqual(offs[0].idempotency_key, offs[1].idempotency_key, 'off key must be cleared after success')
    })
    await arContext.close()

    // ------------------------------------------------------------------
    // delete_service (feature flag on): verbatim hex id_invoice token
    // Fresh context because useFeatureStatus caches for 60s; the en context
    // above kept the flag off so beta covered delete_expired there.
    // ------------------------------------------------------------------
    state.deleteServiceEnabled = true
    const { context: dsContext, page: ds } = await openContext('en')
    await ds.goto(`${BASE_URL}/services`)

    await step('active detail: delete_service posts verbatim hex id_invoice with idempotency key', async () => {
      await ds.locator('a[href*="/services/alpha"]').first().waitFor()
      await ds.locator('a[href*="/services/alpha"]').first().click()
      await ds.getByRole('heading', { name: 'Service details' }).waitFor()
      await ds.getByRole('button', { name: 'Delete expired service' }).click()
      await ds.getByRole('button', { name: 'Delete permanently' }).click()
      await ds.waitForURL('**/services')
      await ds.locator('a[href*="/services/alpha"]').waitFor({ state: 'detached' })
      assert.deepEqual(state.deleteServiceMismatches, [], 'delete_service mock handler recorded mismatches')
      const sent = state.deleteServiceRequests.find((request) => request.username === 'alpha')
      assert.ok(sent, 'delete_service was not called for alpha')
      assert.equal(sent.id_invoice, INVOICES.alpha.id_invoice, 'id_invoice must arrive verbatim (letter-first hex)')
      assert.ok(
        typeof sent.idempotency_key === 'string' && sent.idempotency_key.trim(),
        'delete_service must send a non-empty idempotency_key',
      )
      assert.ok(
        state.requests.some((request) => request.action === 'delete_service'),
        'delete_service request not recorded',
      )
      await snap(ds, 'delete-service-en')
    })

    await step('active detail: delete_service posts verbatim digit-prefix hex id_invoice', async () => {
      // gamma carries a digit-prefix 32-hex token; a numeric-coercing guard
      // would truncate or reject it where the letter-first alpha token passes.
      await ds.locator('a[href*="/services/gamma"]').first().waitFor()
      await ds.locator('a[href*="/services/gamma"]').first().click()
      await ds.getByRole('heading', { name: 'Service details' }).waitFor()
      await ds.getByRole('button', { name: 'Delete expired service' }).click()
      await ds.getByRole('button', { name: 'Delete permanently' }).click()
      await ds.waitForURL('**/services')
      await ds.locator('a[href*="/services/gamma"]').waitFor({ state: 'detached' })
      assert.deepEqual(state.deleteServiceMismatches, [], 'delete_service mock handler recorded mismatches')
      const sent = state.deleteServiceRequests.find((request) => request.username === 'gamma')
      assert.ok(sent, 'delete_service was not called for gamma')
      assert.equal(sent.id_invoice, INVOICES.gamma.id_invoice, 'id_invoice must arrive verbatim (digit-prefix hex)')
      assert.ok(
        typeof sent.idempotency_key === 'string' && sent.idempotency_key.trim(),
        'delete_service must send a non-empty idempotency_key',
      )
      // Both-flags coverage: the en context above exercised delete_expired,
      // this fresh context exercised delete_service (alpha + gamma).
      assert.ok(
        state.requests.some((request) => request.action === 'delete_expired'),
        'delete_expired request not recorded',
      )
      assert.ok(
        state.requests.some((request) => request.action === 'delete_service'),
        'delete_service request not recorded',
      )
      await snap(ds, 'delete-service-gamma-en')
    })
    await dsContext.close()

    // ------------------------------------------------------------------
    // orphaned service (panel row missing) + delete guard failures + the
    // pending remove-request DTO
    // ------------------------------------------------------------------
    state.usernames.push('delta', 'zeta')
    const { context: orphanContext, page: orphan } = await openContext('en')
    await orphan.goto(`${BASE_URL}/services`)

    await step('orphaned service: Panel Not Found detail still offers delete with the list id_invoice', async () => {
      state.panelMissing.delta = true
      await orphan.goto(`${BASE_URL}/services/delta`)
      // The error state and the fallback delete card both repeat this message;
      // scope to the alert so the locator stays strict-mode safe.
      await orphan
        .getByRole('alert')
        .getByText('The panel for this service is unavailable', { exact: false })
        .waitFor()
      // The success-branch danger zone never renders: this button is the
      // fallback card under the 404 error state.
      await orphan.getByRole('button', { name: 'Delete expired service' }).click()
      await orphan.getByRole('button', { name: 'Delete permanently' }).click()
      await orphan.waitForURL('**/services')
      assert.deepEqual(state.deleteServiceMismatches, [], 'delete_service mock handler recorded mismatches')
      const sent = state.deleteServiceRequests.find((request) => request.username === 'delta')
      assert.ok(sent, 'delete_service was not called for delta')
      assert.equal(sent.id_invoice, INVOICES.delta.id_invoice, 'fallback delete must send the invoices row id_invoice verbatim')
    })

    await step('delete pending request: localized 409 toast keeps the sheet open', async () => {
      state.deleteFailure.zeta = 'pending_request'
      await orphan.goto(`${BASE_URL}/services/zeta`)
      await orphan.getByRole('heading', { name: 'Service details' }).waitFor()
      await orphan.getByRole('button', { name: 'Delete expired service' }).click()
      await orphan.getByRole('button', { name: 'Delete permanently' }).click()
      await orphan.getByText('A removal request for this service is being processed', { exact: false }).waitFor()
      assert.equal(await orphan.getByRole('dialog').count(), 1, 'confirm sheet must stay open after a failed delete')
    })

    await step('delete panel failure: 502 panel_failed maps to the localized panel toast', async () => {
      state.deleteFailure.zeta = 'panel_failed'
      await orphan.getByRole('button', { name: 'Delete permanently' }).click()
      await orphan.getByText('The panel could not remove this service', { exact: false }).waitFor()
      assert.equal(await orphan.getByRole('dialog').count(), 1, 'confirm sheet must stay open after a panel failure')
    })

    await step('delete check failure: 503 service_check_failed maps to the existing check-failed toast', async () => {
      state.deleteFailure.zeta = 'service_check_failed'
      await orphan.getByRole('button', { name: 'Delete permanently' }).click()
      await orphan.getByText('Could not check the service state', { exact: false }).waitFor()
    })

    await step('pending remove request DTO hides delete and shows the notice', async () => {
      state.deleteFailure.zeta = null
      state.pendingRemove.zeta = true
      await orphan.reload()
      await orphan.getByText('A removal request for this service is pending', { exact: false }).waitFor()
      assert.equal(
        await orphan.getByRole('button', { name: 'Delete expired service' }).count(),
        0,
        'delete must be hidden while a remove request is pending',
      )
    })
    await orphanContext.close()

    // ------------------------------------------------------------------
    // Empty state -> free trial (idempotent usertest)
    // ------------------------------------------------------------------
    state.usernames = []
    const { context: emptyContext, page: empty } = await openContext('en')
    await empty.goto(`${BASE_URL}/`)

    await step('services empty state shows the decorative brand illustration', async () => {
      await empty.goto(`${BASE_URL}/services`)
      const servicesArt = empty.locator('[data-brand="empty-service"]')
      await servicesArt.waitFor()
      assert.equal(
        await servicesArt.getAttribute('aria-hidden'),
        'true',
        'services empty art must be decorative',
      )
      await snap(empty, 'empty-service-en')
      await empty.goto(`${BASE_URL}/`)
      await empty.getByRole('button', { name: 'Free trial' }).waitFor()
    })

    await step('empty home offers the trial CTA and sends an Idempotency-Key', async () => {
      const emptyArt = empty.locator('[data-brand="empty-service"]')
      await emptyArt.waitFor()
      assert.equal(await emptyArt.getAttribute('aria-hidden'), 'true', 'empty art must be decorative')
      await empty.getByRole('button', { name: 'Free trial' }).click()
      await empty.getByText('Your trial service is ready', { exact: true }).waitFor()
      await empty.waitForURL('**/services/trial_ab12')
      const trialRequest = state.requests.find((request) => request.action === 'usertest')
      assert.ok(trialRequest, 'usertest was not called')
      assert.ok(trialRequest.idempotencyKey, 'usertest must send an Idempotency-Key')
    })
    await emptyContext.close()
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
