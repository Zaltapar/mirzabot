#!/usr/bin/env node
/**
 * Home subscription card smoke test:
 *
 *  - the active subscription card navigates to /services/<username> on tap and
 *    on keyboard activation (Enter), with a selection haptic;
 *  - the service detail query is prefetched as soon as home knows the active
 *    service, before any tap, exactly once (same key/queryFn, staleTime);
 *  - Connect and Renew keep their own actions and never double-navigate.
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-home-prefetch.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const PORT = 5195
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
// Telegram WebApp mock (injected before the app bundle runs)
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

const INVOICES = [
  { username: 'alpha', status: 'active', expire: '1403/12/29', note: null, cached: false },
  { username: 'beta', status: 'end_of_time', expire: '1403/01/02', note: null, cached: false },
]

const state = {
  requests: [],
}

function servicePayload(username) {
  const row = INVOICES.find((invoice) => invoice.username === username)
  if (!row) return null
  return {
    status: row.status === 'active' ? 'active' : 'expired',
    username,
    product_name: 'Plan 30GB',
    total_traffic_gb: 30,
    used_traffic_gb: 12.5,
    remaining_traffic_gb: 17.5,
    expiration_time: row.expire,
    last_subscription_update: '1403/09/01 12:00:00',
    online_at: 'online',
    service_output: [{ type: 'link', value: `https://sub.example.com/${username}` }],
  }
}

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return envelope({
        codeInvitation: 'invite123',
        balance: '125000',
        phone: '09120000000',
        count_order: INVOICES.length,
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
      const rows = INVOICES.filter((row) => !query || row.username.includes(query))
      const limit = 10
      const start = (page - 1) * limit
      return envelope(rows.slice(start, start + limit), {
        currentPage: page,
        totalPages: Math.max(1, Math.ceil(rows.length / limit)),
        totalItems: rows.length,
        limit,
      })
    }
    case 'service': {
      const payload = servicePayload(String(params.username ?? ''))
      return payload
        ? envelope(payload)
        : { status: false, msg: 'Service Not Found', obj: {} }
    }
    case 'extra_options':
      return envelope({
        username: String(params.username ?? ''),
        balance: 125000,
        discount: 0,
        volume: { enabled: false, unit_price: 0, min: 1, max: 0 },
        time: { enabled: false, unit_price: 0, min: 1, max: 0 },
      })
    case 'countries':
      return envelope([])
    default:
      return { status: false, msg: `Unmocked action: ${action}`, obj: {} }
  }
}

// ---------------------------------------------------------------------------
// Harness
// ---------------------------------------------------------------------------
async function waitFor(predicate, message, timeoutMs = 5_000) {
  const started = Date.now()
  while (Date.now() - started < timeoutMs) {
    if (predicate()) return
    await delay(50)
  }
  throw new Error(message)
}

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

    const context = await browser.newContext({
      viewport: { width: 390, height: 844 },
      hasTouch: true,
      isMobile: true,
      locale: 'en-US',
    })
    await context.addInitScript(mockTelegram)
    await context.addInitScript(() => {
      try {
        localStorage.setItem('mirza.miniapp.lang.v2', 'en')
      } catch {
        // Opaque origins have no localStorage.
      }
    })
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
      state.requests.push({ action, params })
      return route.fulfill({ json: handleAction(action, params) })
    })
    const page = await context.newPage()

    const step = async (name, fn) => {
      try {
        await fn()
        console.log(`ok   ${name}`)
      } catch (error) {
        failures.push({ name, error })
        console.log(`FAIL ${name}: ${error.message}`)
      }
    }

    const serviceRequests = (username) =>
      state.requests.filter(
        (request) => request.action === 'service' && String(request.params.username) === username,
      )

    await page.goto(`${BASE_URL}/`)

    await step('home prefetches the active service detail before any tap', async () => {
      await page.getByRole('button', { name: 'Connect' }).waitFor()
      await page.getByRole('link', { name: 'Open details for service alpha' }).waitFor()
      assert.equal(
        serviceRequests('alpha').length,
        1,
        `expected exactly one service request for alpha, got ${serviceRequests('alpha').length}`,
      )
      assert.ok(
        state.requests.some((request) => request.action === 'invoices'),
        'home did not load invoices',
      )
    })

    await step('home orders service card, then the single buy CTA, then quick actions', async () => {
      const order = await page.evaluate(() => {
        const card = document.querySelector('a[aria-label="Open details for service alpha"]')
        const buy = [...document.querySelectorAll('a')].find((anchor) =>
          anchor.textContent?.includes('Buy a new plan'),
        )
        const copy = [...document.querySelectorAll('button')].find((button) =>
          button.textContent?.includes('Copy link'),
        )
        const services = [...document.querySelectorAll('a')].find((anchor) =>
          anchor.textContent?.includes('My services'),
        )
        const follows = (first, second) =>
          Boolean(
            first &&
              second &&
              first.compareDocumentPosition(second) & Node.DOCUMENT_POSITION_FOLLOWING,
          )
        return {
          cardBeforeBuy: follows(card, buy),
          buyBeforeCopy: follows(buy, copy),
          buyBeforeServices: follows(buy, services),
          // The bottom nav also links to /plans; only the content counts.
          // Match the URL path so a /plans link with query/hash still counts.
          buyEntries: [...document.querySelectorAll('a')].filter(
            (anchor) => !anchor.closest('nav') && new URL(anchor.href).pathname === '/plans',
          ).length,
        }
      })
      assert.equal(order.cardBeforeBuy, true, 'service card must come before the buy CTA')
      assert.equal(order.buyBeforeCopy, true, 'buy CTA must come before the copy-link action')
      assert.equal(order.buyBeforeServices, true, 'buy CTA must come before the services action')
      assert.equal(order.buyEntries, 1, `expected exactly one buy entry, got ${order.buyEntries}`)
    })

    await step('tapping the card opens /services/alpha with a selection haptic', async () => {
      const before = await page.evaluate(() => window.__test.haptics.length)
      await page.getByRole('link', { name: 'Open details for service alpha' }).click()
      await page.waitForURL('**/services/alpha')
      await page.getByRole('heading', { name: 'Service details' }).waitFor()
      const haptics = await page.evaluate(() => window.__test.haptics)
      assert.ok(haptics.slice(before).includes('selection'), 'card tap sent no selection haptic')
      // The detail screen reused the prefetched entry (staleTime): no refetch.
      assert.equal(serviceRequests('alpha').length, 1, 'detail screen refetched the prefetched service')
      await page.goBack()
      await page.waitForURL(`${BASE_URL}/`)
      await page.getByRole('button', { name: 'Connect' }).waitFor()
    })

    await step('the progress ring lets taps through to the card link', async () => {
      const ring = page.locator('div.pointer-events-none:has(svg circle)').first()
      await ring.waitFor()
      const box = await ring.boundingBox()
      assert.ok(box, 'progress ring has no box')
      const center = { x: box.x + box.width / 2, y: box.y + box.height / 2 }
      const hit = await page.evaluate(({ x, y }) => {
        const element = document.elementFromPoint(x, y)
        return {
          tag: element?.tagName ?? null,
          href: element?.closest('a')?.getAttribute('href') ?? null,
        }
      }, center)
      assert.equal(hit.href, '/services/alpha', `ring centre hit ${hit.tag} instead of the card link`)
      await page.mouse.click(center.x, center.y)
      await page.waitForURL('**/services/alpha')
      await page.getByRole('heading', { name: 'Service details' }).waitFor()
      await page.goBack()
      await page.waitForURL(`${BASE_URL}/`)
      await page.getByRole('button', { name: 'Connect' }).waitFor()
    })

    await step('the card is keyboard activatable (focus + Enter)', async () => {
      const link = page.getByRole('link', { name: 'Open details for service alpha' })
      await link.focus()
      await page.keyboard.press('Enter')
      await page.waitForURL('**/services/alpha')
      await page.getByRole('heading', { name: 'Service details' }).waitFor()
      await page.goBack()
      await page.waitForURL(`${BASE_URL}/`)
      await page.getByRole('button', { name: 'Connect' }).waitFor()
    })

    await step('Connect opens its sheet without navigating', async () => {
      await page.getByRole('button', { name: 'Connect' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.waitFor()
      assert.equal(new URL(page.url()).pathname, '/', 'Connect navigated away from home')
      await page.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('Renew goes to the renew flow, not the service detail', async () => {
      await page.getByRole('button', { name: 'Renew' }).click()
      await page.waitForURL('**/plans?renew=alpha')
      assert.match(page.url(), /\/plans\?renew=alpha$/)
      assert.doesNotMatch(page.url(), /\/services\/alpha/)
    })

    await step('services list prefetches on hover and reuses it on open', async () => {
      await page.goto(`${BASE_URL}/services`)
      const beta = page.locator('a[href*="/services/beta"]')
      await beta.waitFor()
      assert.equal(serviceRequests('beta').length, 0, 'service was fetched before hover')
      await beta.hover()
      await waitFor(
        () => serviceRequests('beta').length === 1,
        'hovering a service card did not prefetch its detail',
      )
      await beta.click()
      await page.waitForURL('**/services/beta')
      await page.getByRole('heading', { name: 'Service details' }).waitFor()
      assert.equal(serviceRequests('beta').length, 1, 'opening a prefetched service refetched it')
    })

    await step('empty home keeps one buy entry and no prominent CTA', async () => {
      INVOICES.length = 0
      await page.goto(`${BASE_URL}/`)
      await page.getByText('No active service yet', { exact: true }).waitFor()
      const entries = await page.evaluate(() => ({
        buyCta: [...document.querySelectorAll('a')].filter((anchor) =>
          anchor.textContent?.includes('Buy a new plan'),
        ).length,
        plansLinks: [...document.querySelectorAll('a')].filter(
          (anchor) => !anchor.closest('nav') && new URL(anchor.href).pathname === '/plans',
        ).length,
      }))
      assert.equal(entries.buyCta, 0, 'empty home must not show the prominent buy CTA')
      assert.equal(entries.plansLinks, 1, 'empty home must keep exactly one plans entry')
    })

    await context.close()
  } finally {
    if (browser) await browser.close()
    vite.kill('SIGTERM')
  }

  if (failures.length > 0) {
    console.error(`\n${failures.length} home prefetch step(s) failed.`)
    process.exitCode = 1
  } else {
    console.log('\nAll home prefetch steps passed.')
  }
}

run().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
