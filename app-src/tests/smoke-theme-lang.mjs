#!/usr/bin/env node
/**
 * Headless Chrome checks for the auto theme and the Persian default language:
 *
 *  - auto is the default theme and 21:00-07:00 local time resolves to dark
 *  - 12:00 (and the 07:00 / 20:59 boundaries) resolve light, 21:00 / 06:59 dark
 *  - the resolved theme is re-evaluated on focus, without a reload
 *  - stored light/dark choices override the clock
 *  - the language defaults to fa for an English Telegram client; a stored
 *    en choice still wins
 *  - legacy `vite-ui-theme` / unversioned lang keys are ignored (fa + auto),
 *    while unrelated keys survive; new choices persist under the v2 keys
 *
 * Requires Playwright, same as the other smoke tests:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-theme-lang.mjs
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

/** Minimal Telegram WebApp mock, injected before the app bundle runs. */
function mockTelegram(user) {
  const listeners = new Map()
  window.__test = { headerColors: [], backgroundColors: [], bottomBarColors: [] }
  const webApp = {
    initData: `query_id=theme&user=${encodeURIComponent(JSON.stringify(user))}&hash=theme`,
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
    close() {},
    setHeaderColor(color) {
      window.__test.headerColors.push(color)
    },
    setBackgroundColor(color) {
      window.__test.backgroundColors.push(color)
    },
    setBottomBarColor(color) {
      window.__test.bottomBarColors.push(color)
    },
    onEvent(event, callback) {
      if (!listeners.has(event)) listeners.set(event, [])
      listeners.get(event).push(callback)
    },
    offEvent(event, callback) {
      const list = listeners.get(event) ?? []
      listeners.set(event, list.filter((item) => item !== callback))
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
      impactOccurred() {},
      notificationOccurred() {},
      selectionChanged() {},
    },
  }
  window.Telegram = { WebApp: webApp }
  // Simulates the Telegram shim re-writing inline theme vars before firing
  // themeChanged, so the app's cleanup path is exercised.
  window.__test.emitThemeChanged = () => {
    document.documentElement.style.setProperty('--tg-theme-bg-color', '#f4f6fb')
    for (const callback of listeners.get('themeChanged') ?? []) callback()
  }
  window.__test.hasThemeListener = () => (listeners.get('themeChanged') ?? []).length > 0
}

/** Fixed clock the test can move with window.__setNow(iso) + a focus event. */
function installClock(iso) {
  let fixed = new Date(iso).getTime()
  const RealDate = Date
  class FakeDate extends RealDate {
    constructor(...args) {
      if (args.length === 0) super(fixed)
      else super(...args)
    }
    static now() {
      return fixed
    }
  }
  window.Date = FakeDate
  window.__setNow = (next) => {
    fixed = new RealDate(next).getTime()
  }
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

const themeState = (page) =>
  page.evaluate(() => ({
    preference: document.documentElement.dataset.theme,
    resolved: document.documentElement.dataset.themeResolved,
    dark: document.documentElement.classList.contains('dark'),
    colorScheme: document.documentElement.style.colorScheme,
  }))

/** Resolved background token plus the last Telegram chrome colors sent. */
const paletteState = (page) =>
  page.evaluate(() => ({
    background: getComputedStyle(document.documentElement).getPropertyValue('--background').trim(),
    bodyBackground: getComputedStyle(document.body).backgroundColor,
    header: window.__test?.headerColors.at(-1) ?? null,
    chromeBackground: window.__test?.backgroundColors.at(-1) ?? null,
    bottomBar: window.__test?.bottomBarColors.at(-1) ?? null,
  }))

async function waitForResolved(page, resolved) {
  await page.waitForFunction(
    (expected) => document.documentElement.dataset.themeResolved === expected,
    resolved,
  )
}

async function setNow(page, iso) {
  await page.evaluate((next) => {
    window.__setNow(next)
    window.dispatchEvent(new Event('focus'))
  }, iso)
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

    const openPage = async ({ now, lang, theme, user, storage }) => {
      const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
        locale: 'en-US',
      })
      await context.addInitScript(mockTelegram, user)
      await context.addInitScript(installClock, now)
      await context.route('**/api/**', async (route) => {
        const request = route.request()
        const url = new URL(request.url())
        if (url.pathname.endsWith('/api/verify')) {
          return route.fulfill({ json: { status: true, token: 'theme-token' } })
        }
        const isPost = request.method() === 'POST'
        const body = isPost ? (request.postDataJSON() ?? {}) : {}
        const action = isPost ? body.actions : url.searchParams.get('actions')
        let obj = {}
        let meta
        if (action === 'invoices' || action === 'payment_history') {
          obj = []
          if (action === 'invoices') meta = { currentPage: 1, totalPages: 1, totalItems: 0, limit: 10 }
        } else if (action === 'user_info') {
          obj = {
            balance: '0',
            codeInvitation: '',
            phone: '',
            count_order: 0,
            count_payment: 0,
            group_type: 'normal',
            time_join: '',
            affiliatescount: 0,
          }
        } else if (action === 'feature_status') {
          obj = {
            channel_check: false,
            terms_required: false,
            terms_accepted: true,
            usertest: false,
            test_account_available: false,
          }
        } else if (action === 'terms') {
          obj = { required: false, accepted: true, text: '' }
        }
        return route.fulfill({ json: { status: true, msg: 'ok', obj, ...(meta ? { meta } : {}) } })
      })
      if (lang) {
        await context.addInitScript((value) => {
          try {
            localStorage.setItem('mirza.miniapp.lang.v2', value)
          } catch {
            // Opaque origins have no localStorage.
          }
        }, lang)
      }
      if (theme) {
        await context.addInitScript((value) => {
          try {
            localStorage.setItem('mirza.miniapp.theme.v2', value)
          } catch {
            // Opaque origins have no localStorage.
          }
        }, theme)
      }
      if (storage) {
        await context.addInitScript((entries) => {
          try {
            for (const [key, value] of Object.entries(entries)) localStorage.setItem(key, value)
          } catch {
            // Opaque origins have no localStorage.
          }
        }, storage)
      }
      const page = await context.newPage()
      await page.goto(`${BASE_URL}/`)
      return { context, page }
    }

    const user = { id: 1, first_name: 'Smoke', language_code: 'en' }

    await step('auto is the default; night (22:00) resolves dark', async () => {
      const { context, page } = await openPage({ now: '2026-12-07T22:00:00', user })
      await waitForResolved(page, 'dark')
      const state = await themeState(page)
      assert.equal(state.preference, 'auto')
      assert.equal(state.dark, true)
      assert.equal(state.colorScheme, 'dark')
      assert.equal(await page.evaluate(() => localStorage.getItem('mirza.miniapp.theme.v2')), null)

      // 07:00 is already light; 06:59 is still dark.
      await setNow(page, '2026-12-08T06:59:00')
      await waitForResolved(page, 'dark')
      await setNow(page, '2026-12-08T07:00:00')
      await waitForResolved(page, 'light')

      // Noon is light, 20:59 is light, 21:00 flips dark without a reload.
      await setNow(page, '2026-12-07T12:00:00')
      await waitForResolved(page, 'light')
      assert.equal((await themeState(page)).dark, false)
      await setNow(page, '2026-12-07T20:59:00')
      await waitForResolved(page, 'light')
      await setNow(page, '2026-12-07T21:00:00')
      await waitForResolved(page, 'dark')
      assert.equal((await themeState(page)).colorScheme, 'dark')
      await context.close()
    })

    await step('stored light/dark choices override the clock', async () => {
      const { context, page } = await openPage({ now: '2026-12-07T22:00:00', user })
      await waitForResolved(page, 'dark')

      await page.evaluate(() => localStorage.setItem('mirza.miniapp.theme.v2', 'light'))
      await page.reload()
      await waitForResolved(page, 'light')
      await setNow(page, '2026-12-07T12:00:00')
      await delay(100)
      assert.equal((await themeState(page)).resolved, 'light')

      await page.evaluate(() => localStorage.setItem('mirza.miniapp.theme.v2', 'dark'))
      await page.reload()
      await waitForResolved(page, 'dark')
      await setNow(page, '2026-12-07T12:00:00')
      await delay(100)
      const state = await themeState(page)
      assert.equal(state.preference, 'dark')
      assert.equal(state.resolved, 'dark')
      await context.close()
    })

    await step('Telegram light palette cannot override a manual dark choice', async () => {
      const { context, page } = await openPage({
        now: '2026-12-07T12:00:00',
        lang: 'en',
        user,
      })
      await waitForResolved(page, 'light')
      // Wait until initTelegram() has bound its themeChanged listener.
      await page.waitForFunction(() => window.__test.hasThemeListener())

      // The host light palette is only a fallback while the theme is unresolved.
      const initial = await paletteState(page)
      assert.equal(initial.background.toLowerCase(), '#f4f6fb')

      await page.goto(`${BASE_URL}/account`)
      await page.getByRole('button', { name: 'Dark', exact: true }).click()
      await waitForResolved(page, 'dark')
      assert.equal(
        await page.evaluate(() => document.documentElement.classList.contains('dark')),
        true,
      )
      const dark = await paletteState(page)
      assert.equal(dark.background.toLowerCase(), '#0b1220')
      assert.notEqual(dark.background.toLowerCase(), '#f4f6fb')
      assert.equal(dark.bodyBackground, 'rgb(11, 18, 32)')
      assert.equal(dark.header?.toLowerCase(), '#0b1220')
      assert.equal(dark.chromeBackground?.toLowerCase(), '#0b1220')
      assert.equal(dark.bottomBar?.toLowerCase(), '#0b1220')

      // The host can push a themeChanged carrying its light palette
      // mid-session; the resolved dark theme must survive it.
      await page.evaluate(() => window.__test.emitThemeChanged())
      const afterHostEvent = await paletteState(page)
      assert.equal(afterHostEvent.background.toLowerCase(), '#0b1220')

      await page.getByRole('button', { name: 'Light', exact: true }).click()
      await waitForResolved(page, 'light')
      assert.equal(
        await page.evaluate(() => document.documentElement.classList.contains('dark')),
        false,
      )
      const light = await paletteState(page)
      assert.equal(light.background.toLowerCase(), '#f4f6fb')
      assert.equal(light.header?.toLowerCase(), '#f4f6fb')
      assert.equal(light.chromeBackground?.toLowerCase(), '#f4f6fb')

      // A stored dark choice also wins on a cold reload while the host is light.
      await page.evaluate(() => localStorage.setItem('mirza.miniapp.theme.v2', 'dark'))
      await page.reload()
      await waitForResolved(page, 'dark')
      const reloaded = await paletteState(page)
      assert.equal(reloaded.background.toLowerCase(), '#0b1220')
      assert.equal(reloaded.header?.toLowerCase(), '#0b1220')
      await context.close()
    })

    await step('language defaults to fa for an English Telegram client; stored en wins', async () => {
      const { context, page } = await openPage({ now: '2026-12-07T12:00:00', user })
      await page.waitForFunction(() => document.documentElement.lang === 'fa')
      assert.equal(await page.evaluate(() => document.documentElement.dir), 'rtl')

      await page.evaluate(() => localStorage.setItem('mirza.miniapp.lang.v2', 'en'))
      await page.reload()
      await page.waitForFunction(() => document.documentElement.lang === 'en')
      assert.equal(await page.evaluate(() => document.documentElement.dir), 'ltr')
      await context.close()
    })

    await step('legacy stored settings are ignored; new choices persist across reload', async () => {
      const token = 'legacy-session-token'
      const subscription = JSON.stringify({ link: 'https://example.test/sub' })
      const { context, page } = await openPage({
        // Night time: auto resolves dark, so the seeded legacy light theme
        // would be visible immediately if it were still honoured.
        now: '2026-12-07T22:00:00',
        user,
        storage: {
          // Keys written by the old compiled app (and the unversioned release).
          'vite-ui-theme': 'light',
          'mirza.miniapp.theme': 'light',
          'mirza.miniapp.lang': 'en',
          // Unrelated keys owned by other features must survive untouched.
          'mirza.miniapp.token': token,
          'mirza.miniapp.sub.demo': subscription,
        },
      })

      await page.waitForFunction(() => document.documentElement.lang === 'fa')
      assert.equal(await page.evaluate(() => document.documentElement.dir), 'rtl')
      const initial = await themeState(page)
      assert.equal(initial.preference, 'auto')
      assert.equal(initial.resolved, 'dark')
      assert.equal(
        await page.evaluate(() => localStorage.getItem('mirza.miniapp.theme.v2')),
        null,
      )

      // Switch to English + Light through the account screen.
      await page.goto(`${BASE_URL}/account`)
      await page.getByRole('button', { name: 'English' }).click()
      await page.waitForFunction(() => document.documentElement.lang === 'en')
      await page.getByRole('button', { name: 'Light', exact: true }).click()
      await page.waitForFunction(() => document.documentElement.dataset.theme === 'light')

      assert.equal(await page.evaluate(() => localStorage.getItem('mirza.miniapp.lang.v2')), 'en')
      assert.equal(
        await page.evaluate(() => localStorage.getItem('mirza.miniapp.theme.v2')),
        'light',
      )

      // Unrelated keys survive the session before the reload as well (the init
      // script re-seeds them on reload, so only this check catches cleanup).
      const readPreserved = () =>
        page.evaluate(() => ({
          token: localStorage.getItem('mirza.miniapp.token'),
          subscription: localStorage.getItem('mirza.miniapp.sub.demo'),
        }))
      assert.deepEqual(await readPreserved(), { token, subscription })

      // Both choices survive a reload while the legacy keys are still present.
      await page.reload()
      await page.waitForFunction(() => document.documentElement.lang === 'en')
      const reloaded = await themeState(page)
      assert.equal(reloaded.preference, 'light')
      assert.equal(reloaded.resolved, 'light')
      assert.equal(await page.evaluate(() => document.documentElement.dir), 'ltr')
      assert.deepEqual(await readPreserved(), { token, subscription })
      await context.close()
    })
  } finally {
    if (browser) await browser.close()
    vite.kill('SIGTERM')
  }

  if (failures.length > 0) {
    console.error(`\n${failures.length} theme/lang test(s) failed.`)
    process.exitCode = 1
  } else {
    console.log('\nAll theme/lang tests passed.')
  }
}

run().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
