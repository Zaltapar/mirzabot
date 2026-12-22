#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the account, wallet and support screens.
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives: account profile/stats/referral, language switch, terms accept,
 * channel check + join, logout -> POST + close, wallet top-up + history +
 * reconcile + check-status + pull-to-refresh, support tickets + report, in
 * English (LTR) and Persian (RTL).
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-account-wallet.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const PORT = 5198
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
const state = {
  balance: 125000,
  terms: { required: true, accepted: false, text: 'Sample terms: no abuse, one account per person.' },
  paymentStatus: { 'ORD-WAIT-2': 'waiting' },
  requests: [],
  reports: [],
  topUps: [],
  channelChecks: 0,
}

/** API-style Gregorian timestamp (Tehran wall clock) offset from now. */
function apiTime(offsetMs) {
  const date = new Date(Date.now() + offsetMs)
  const pad = (value) => String(value).padStart(2, '0')
  return `${date.getFullYear()}/${pad(date.getMonth() + 1)}/${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`
}

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return {
        status: true,
        msg: 'Successful',
        obj: {
          codeInvitation: 'invite123',
          balance: String(state.balance),
          phone: '09120000000',
          count_order: 4,
          count_payment: 2,
          group_type: 'Normal',
          time_join: '1403/01/01',
          affiliatescount: 3,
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
          change_link: true,
          ticket_status: true,
          channel_check: true,
          usertest: true,
          terms_required: state.terms.required,
          terms_accepted: state.terms.accepted,
          test_account_available: false,
        },
      }
    case 'terms':
      return { status: true, msg: 'Successful', obj: state.terms }
    case 'terms_accept':
      state.terms.accepted = true
      return { status: true, msg: 'Successful', obj: { accepted: true } }
    case 'channel_check': {
      state.channelChecks += 1
      const vpnJoined = state.channelChecks > 1
      return {
        status: true,
        msg: 'Successful',
        obj: {
          required: true,
          joined: false,
          channels: [
            {
              id: '@mirza_news',
              chat_id: '@mirza_news',
              join: 'https://t.me/mirza_news',
              remark: 'News',
              joined: true,
              checkable: true,
            },
            {
              id: '@mirza_vpn',
              chat_id: '@mirza_vpn',
              join: 'https://t.me/mirza_vpn',
              remark: 'VPN',
              joined: vpnJoined,
              checkable: true,
              ...(vpnJoined ? {} : { error: 'user is not a member of the channel' }),
            },
            {
              id: '+AbCdEf',
              chat_id: '',
              join: '',
              remark: 'Private',
              joined: false,
              checkable: false,
              error: 'invite link cannot be checked; use the channel username or numeric id',
            },
          ],
        },
      }
    }
    case 'payment_history': {
      const rows = [
        {
          id_order: 'ORD-PAID-1',
          price: '50000',
          Payment_Method: 'zarinpal',
          payment_Status: 'paid',
          time: '2024/06/01 12:00:00',
          reconciled: 'delivered',
          refunded_at: null,
        },
        {
          id_order: 'ORD-WAIT-2',
          price: '100000',
          Payment_Method: 'cart to cart',
          payment_Status: state.paymentStatus['ORD-WAIT-2'],
          time: apiTime(-60 * 60 * 1000),
          reconciled: null,
          refunded_at: null,
        },
        {
          id_order: 'ORD-REJ-3',
          price: '20000',
          Payment_Method: 'variza',
          payment_Status: 'reject',
          time: '2024/06/03 09:00:00',
          reconciled: null,
          refunded_at: null,
        },
        {
          // Abandoned Unpaid order from days ago: shown, but never "pending".
          id_order: 'ORD-STALE-4',
          price: '30000',
          Payment_Method: 'aqayepardakht',
          payment_Status: 'Unpaid',
          time: apiTime(-3 * 24 * 60 * 60 * 1000),
          reconciled: null,
          refunded_at: null,
        },
      ]
      return { status: true, msg: 'Successful', obj: rows }
    }
    case 'wallet_topup':
      state.topUps.push({ amount: params.amount, method: params.method })
      return {
        status: true,
        msg: 'Send the receipt in the bot chat',
        obj: {
          order_id: 'ORD-NEW-4',
          method: 'cart_to_offline',
          card_number: '6037991234567890',
          card_name: 'Mirza Support',
          receipt_url: 'https://t.me/mirzabot_test',
        },
      }
    case 'ticket_status':
      return {
        status: true,
        msg: 'Successful',
        obj: [
          {
            Tracking: 'TK-1001',
            name_departman: 'Support',
            text: 'My service is slow',
            result: 'We are checking it',
            time: '1403/05/01 12:00:00',
            status: 'Answered',
          },
          {
            Tracking: 'TK-1002',
            name_departman: 'Billing',
            text: 'Payment issue',
            result: '',
            time: '1403/05/02 09:30:00',
            status: 'Unseen',
          },
        ],
      }
    case 'report_issue':
      state.reports.push({ text: params.text })
      return { status: true, msg: 'Successful', obj: { ticket: 'TK-2002' } }
    case 'logout':
      return { status: true, msg: 'Logged out', obj: {} }
    default:
      return { status: false, msg: `Unmocked action: ${action}`, obj: {} }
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
        user: {
          id: 12345,
          first_name: 'Test',
          last_name: 'User',
          username: 'testuser',
        },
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
      BackButton: {
        isVisible: false,
        callbacks: [],
        show() {
          this.isVisible = true
        },
        hide() {
          this.isVisible = false
        },
        onClick(callback) {
          this.callbacks.push(callback)
        },
        offClick(callback) {
          this.callbacks = this.callbacks.filter((item) => item !== callback)
        },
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

    /** Fires the topmost registered Telegram BackButton handler, like a tap. */
    const pressBackButton = (page) =>
      page.evaluate(() => window.Telegram?.WebApp?.BackButton?.callbacks?.at(-1)?.())

    /** data-testids of the account sections in DOM order. */
    const accountSections = (page) =>
      page
        .locator('[data-testid^="account-section-"]')
        .evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-testid')))

    const expectedAccountSections = [
      'account-section-profile',
      'account-section-stats',
      'account-section-info',
      'account-section-referral',
      'account-section-preferences',
      'account-section-status',
      'account-section-history',
      'account-section-support',
      'account-section-logout',
    ]

    // ------------------------------------------------------------------
    // English / LTR
    // ------------------------------------------------------------------
    const { context: enContext, page: en } = await openContext('en')
    await en.goto(`${BASE_URL}/account`)

    await step('account renders Telegram profile, stats and referral', async () => {
      assert.equal(await en.evaluate(() => document.documentElement.dir), 'ltr')
      await en.getByText('Test User', { exact: true }).waitFor()
      await en.getByText('@testuser', { exact: true }).waitFor()
      await en.getByText('12345', { exact: true }).waitFor()
      await en.getByText('Normal', { exact: true }).waitFor()
      await en.getByText('09120000000', { exact: true }).waitFor()
      await en.getByText('invite123', { exact: true }).waitFor()
      await en.getByText(/125,000/).first().waitFor()
      // Jalali join date converted to Gregorian in English.
      assert.doesNotMatch(await en.locator('body').innerText(), /1403\/01\/01/)
      await snap(en, 'account-en')
    })

    await step('account sections render in the new hierarchy order', async () => {
      // The status group appears only after terms + channel data resolve.
      await en.getByTestId('account-section-status').waitFor()
      assert.deepEqual(await accountSections(en), expectedAccountSections)
    })

    await step('help marks keep a 44px hit area without squeezing 320px stat labels', async () => {
      await en.setViewportSize({ width: 320, height: 700 })
      const stats = en.getByTestId('account-section-stats')
      const marks = stats.getByRole('button', { name: /^Help: / })
      await marks.first().waitFor()
      assert.equal(await marks.count(), 3)
      const boxes = await marks.evaluateAll((nodes) =>
        nodes.map((node) => {
          const rect = node.getBoundingClientRect()
          return { width: rect.width, height: rect.height }
        }),
      )
      for (const box of boxes) {
        assert.ok(
          box.width >= 44 && box.height >= 44,
          `help hit area is ${box.width}x${box.height}px, expected at least 44x44px`,
        )
      }
      const truncated = await stats.locator('dt > span').evaluateAll((nodes) =>
        nodes
          .filter((node) => node.scrollWidth > node.clientWidth)
          .map((node) => node.textContent),
      )
      assert.deepEqual(truncated, [], `stat labels truncated at 320px: ${truncated.join(', ')}`)
      await en.setViewportSize({ width: 390, height: 844 })
    })

    await step(
      'help marks open for group, balance and referral and close via Escape, backdrop and BackButton',
      async () => {
        // Group badge: Escape closes the sheet.
        await en.getByRole('button', { name: 'Help: Account type' }).click()
        let dialog = en.getByRole('dialog')
        await dialog.waitFor()
        await dialog.getByText('regular user, sales representative', { exact: false }).waitFor()
        await en.keyboard.press('Escape')
        await dialog.waitFor({ state: 'detached' })

        // Balance tile: the backdrop closes the sheet.
        await en.getByRole('button', { name: 'Help: Balance' }).click()
        dialog = en.getByRole('dialog')
        await dialog.waitFor()
        await dialog.getByText('wallet credit', { exact: false }).waitFor()
        await snap(en, 'account-help-balance-en')
        await en
          .locator('button[aria-label="Close"]')
          .first()
          .click({ position: { x: 5, y: 5 } })
        await dialog.waitFor({ state: 'detached' })

        // Referral: Telegram BackButton closes the sheet, not the page.
        await en.getByRole('button', { name: 'Help: Referral' }).click()
        dialog = en.getByRole('dialog')
        await dialog.waitFor()
        await dialog.getByText('invite code', { exact: false }).waitFor()
        await pressBackButton(en)
        await dialog.waitFor({ state: 'detached' })
        assert.equal(
          await en.evaluate(() => window.Telegram?.WebApp?.BackButton?.callbacks?.length),
          0,
          'closing the help sheet must unregister its BackButton handler',
        )
        assert.ok(
          en.url().endsWith('/account'),
          'closing the help sheet with BackButton must not navigate away',
        )
      },
    )

    await step('language switch flips the document direction and back', async () => {
      await en.getByRole('button', { name: 'فارسی' }).click()
      await en.waitForFunction(() => document.documentElement.dir === 'rtl')
      await en.getByRole('button', { name: 'English' }).click()
      await en.waitForFunction(() => document.documentElement.dir === 'ltr')
    })

    await step('referral copy and share use the cached bot link', async () => {
      await en.getByRole('button', { name: 'Copy' }).click()
      await en.getByText('Invite code copied', { exact: true }).waitFor()
      assert.ok((await en.evaluate(() => window.__test.copied)).includes('invite123'))
      // Seed the cached bot link so the share URL is deterministic.
      await en.evaluate(() =>
        localStorage.setItem('mirza.miniapp.botlink', 'https://t.me/mirzabot_test'),
      )
      await en.getByRole('button', { name: 'Share invite code' }).click()
      const opened = await en.evaluate(() => window.__test.openedLinks)
      const shareUrl = opened.find((url) => String(url).startsWith('https://t.me/share/url'))
      assert.ok(shareUrl, 'share URL not opened')
      const shared = new URL(shareUrl)
      const inviteUrl = shared.searchParams.get('url') ?? ''
      assert.ok(
        inviteUrl.includes('start=12345'),
        `referral link must carry the numeric Telegram user id, got ${inviteUrl}`,
      )
      assert.ok(
        !inviteUrl.includes('invite123'),
        'referral link must not carry the hex invite code',
      )
      assert.ok(
        (shared.searchParams.get('text') ?? '').includes('invite123'),
        'share text keeps the invite code',
      )
    })

    await step('help dialog is labelled, portaled, traps focus and restores it', async () => {
      const trigger = en.getByRole('button', { name: 'Help: Balance' })
      await trigger.click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      const labelledBy = await dialog.getAttribute('aria-labelledby')
      assert.ok(labelledBy, 'help dialog must be named via aria-labelledby')
      assert.equal(await en.locator(`[id="${labelledBy}"]`).innerText(), 'Balance')
      assert.equal(
        await en.evaluate(() => document.querySelector('[role="dialog"]')?.parentElement === document.body),
        true,
        'sheet must be portaled to document.body',
      )
      assert.equal(
        await en.evaluate(() =>
          document.querySelector('[role="dialog"]')?.contains(document.activeElement),
        ),
        true,
        'initial focus must move into the sheet',
      )
      for (let index = 0; index < 12; index++) {
        await en.keyboard.press('Tab')
        assert.equal(
          await en.evaluate(() =>
            document.querySelector('[role="dialog"]')?.contains(document.activeElement),
          ),
          true,
          `focus escaped the sheet after Tab #${index + 1}`,
        )
      }
      for (let index = 0; index < 12; index++) {
        await en.keyboard.press('Shift+Tab')
        assert.equal(
          await en.evaluate(() =>
            document.querySelector('[role="dialog"]')?.contains(document.activeElement),
          ),
          true,
          `focus escaped the sheet after Shift+Tab #${index + 1}`,
        )
      }
      await en.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
      assert.equal(
        await en.evaluate(() => document.activeElement?.getAttribute('aria-label')),
        'Help: Balance',
        'focus must return to the trigger after close',
      )
    })

    await step('terms accept posts terms_accept and shows the accepted badge', async () => {
      await en.getByText('Sample terms', { exact: false }).waitFor()
      await en.getByRole('button', { name: 'I accept' }).click()
      await en.getByText('Terms accepted', { exact: true }).waitFor()
      await en.getByText('Accepted', { exact: true }).waitFor()
      assert.ok(state.requests.some((request) => request.action === 'terms_accept' && request.method === 'POST'))
    })

    await step('channel check lists status and errors, then refreshes in place', async () => {
      const newsRow = en.getByTestId('channel-@mirza_news')
      const vpnRow = en.getByTestId('channel-@mirza_vpn')
      const privateRow = en.getByTestId('channel-+AbCdEf')

      // Per-channel status, the joined remark/name, and safe error reasons.
      await newsRow.getByText('News', { exact: true }).waitFor()
      await newsRow.getByText('@mirza_news', { exact: true }).waitFor()
      await newsRow.getByText('Joined', { exact: true }).waitFor()
      await vpnRow.getByText('Not joined', { exact: true }).waitFor()
      await vpnRow.getByText('user is not a member of the channel', { exact: true }).waitFor()
      await privateRow.getByText('Cannot verify', { exact: true }).waitFor()
      await privateRow.getByText(/invite link cannot be checked/).waitFor()

      await vpnRow.getByRole('button', { name: 'Join' }).click()
      const opened = await en.evaluate(() => window.__test.openedLinks)
      assert.ok(opened.includes('https://t.me/mirza_vpn'), 'channel join link not opened')

      // Check membership refreshes the list: the fresh response flips the
      // badge immediately, without a page reload.
      const before = state.requests.filter((request) => request.action === 'channel_check').length
      await en.getByRole('button', { name: 'Check membership' }).click()
      await vpnRow.getByText('Joined', { exact: true }).waitFor()
      assert.equal(
        await vpnRow.getByText('Not joined', { exact: true }).count(),
        0,
        'stale not-joined badge survived the refresh',
      )
      assert.ok(
        state.requests.filter((request) => request.action === 'channel_check').length > before,
        'channel_check was not requested again',
      )
    })

    await step('logout posts /logout then closes the WebView', async () => {
      await en.getByRole('button', { name: 'Log out' }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByRole('button', { name: 'Log out' }).click()
      await en.getByText('You are logged out', { exact: true }).waitFor()
      assert.ok(state.requests.some((request) => request.action === 'logout' && request.method === 'POST'))
      assert.equal(await en.evaluate(() => window.__test.closed), true)
    })

    await en.goto(`${BASE_URL}/wallet`)

    await step('wallet shows balance and payment history with status chips', async () => {
      await en.getByText(/125,000/).first().waitFor()
      await en.getByText('Zarinpal', { exact: true }).waitFor()
      await en.getByText('Card to card', { exact: true }).waitFor()
      await en.getByText('Paid', { exact: true }).waitFor()
      await en.getByText('Waiting', { exact: true }).waitFor()
      await en.getByText('Rejected', { exact: true }).waitFor()
      await en.getByText('ORD-WAIT-2', { exact: true }).waitFor()
      await en.getByText('ORD-STALE-4', { exact: true }).waitFor()
      // The 3-day-old Unpaid order is listed but not counted as pending.
      await en.getByText('1 payment(s) awaiting confirmation', { exact: true }).waitFor()
      await snap(en, 'wallet-en')
    })

    await step('wallet pull-to-refresh refetches the payment history', async () => {
      await en.evaluate(() => window.scrollTo(0, 0))
      const client = await en.context().newCDPSession(en)
      const before = state.requests.filter((request) => request.action === 'payment_history').length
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
        state.requests.filter((request) => request.action === 'payment_history').length > before,
        'pull-to-refresh did not refetch payment_history',
      )
      await client.detach()
    })

    await step('wallet top-up reuses the sheet and shows card info + receipt link', async () => {
      await en.getByRole('button', { name: 'Top up' }).click()
      const dialog = en.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByRole('button', { name: 'Continue to payment' }).waitFor()
      await delay(500)
      await snap(en, 'wallet-topup-open-en')
      await dialog.getByRole('button', { name: 'Continue to payment' }).click()
      await en.getByText('6037 9912 3456 7890', { exact: true }).waitFor()
      await en.getByText('Mirza Support', { exact: true }).waitFor()
      const topUp = state.requests.find((request) => request.action === 'wallet_topup')
      assert.ok(topUp, 'wallet_topup was not called')
      assert.ok(topUp.idempotencyKey, 'wallet_topup must send an Idempotency-Key')
      assert.equal(topUp.params.method, 'cart_to_offline')
      await en.getByRole('button', { name: 'Send receipt in bot' }).waitFor()
    })

    await step('sending the top-up receipt closes the miniapp', async () => {
      await en.evaluate(() => {
        window.__test.closed = false
      })
      const openedBefore = await en.evaluate(() => window.__test.openedLinks.length)
      await en.getByRole('button', { name: 'Send receipt in bot' }).click()
      assert.equal(
        await en.evaluate(() => window.__test.closed),
        true,
        'close() must run when the top-up receipt is sent',
      )
      assert.equal(
        await en.evaluate(() => window.__test.openedLinks.length),
        openedBefore,
        'the receipt link must not open when close() works',
      )
      // Browser / old client without WebApp.close: fall back to the bot chat.
      await en.evaluate(() => {
        window.__test.savedClose = window.Telegram.WebApp.close
        delete window.Telegram.WebApp.close
      })
      await en.getByRole('button', { name: 'Send receipt in bot' }).click()
      const opened = await en.evaluate(() => window.__test.openedLinks)
      assert.ok(
        opened.includes('https://t.me/mirzabot_test'),
        'the receipt chat must open when the host cannot close',
      )
      await en.evaluate(() => {
        window.Telegram.WebApp.close = window.__test.savedClose
      })
      await en.keyboard.press('Escape')
      await en.getByRole('dialog').waitFor({ state: 'detached' })
    })

    await step('check status reconciles a pending payment through the API', async () => {
      state.paymentStatus['ORD-WAIT-2'] = 'paid'
      state.balance = 225000
      await en.getByRole('button', { name: 'Check status' }).click()
      await en.getByText('Your payment was confirmed', { exact: true }).waitFor()
      await en.getByText(/225,000/).first().waitFor()
      await en.getByText('Paid', { exact: true }).first().waitFor()
    })

    await en.goto(`${BASE_URL}/support`)

    await step('support lists tickets with status chips and admin answers', async () => {
      await en.getByText('TK-1001', { exact: true }).waitFor()
      await en.getByText('Answered', { exact: true }).waitFor()
      await en.getByText('Unseen', { exact: true }).waitFor()
      await en.getByText('We are checking it', { exact: true }).waitFor()
      await en.getByText('No reply yet.', { exact: true }).waitFor()
      await snap(en, 'support-en')
    })

    await step('support report is prefilled, submits and shows the tracking code', async () => {
      const report = en.locator('#support-report')
      const prefilled = await report.inputValue()
      assert.match(prefilled, /mini app/, 'report template was not prefilled')
      await report.fill(`${prefilled}The app freezes on the wallet screen.`)
      await en.getByRole('button', { name: 'Send ticket' }).click()
      await en.getByText('Your ticket was submitted', { exact: true }).waitFor()
      await en.getByText('TK-2002', { exact: true }).waitFor()
      assert.ok(
        state.reports.some((report) => report.text.includes('The app freezes on the wallet screen.')),
        'report_issue payload missing the message',
      )
    })

    await step('support offers the bot chat link discovered from the top-up receipt', async () => {
      const chat = en.getByRole('button', { name: /Chat in the bot/ })
      await chat.waitFor()
      await chat.click()
      const opened = await en.evaluate(() => window.__test.openedLinks)
      assert.ok(opened.includes('https://t.me/mirzabot_test'), 'bot chat link not opened')
    })
    await enContext.close()

    // ------------------------------------------------------------------
    // Persian / RTL
    // ------------------------------------------------------------------
    const { context: faContext, page: fa } = await openContext('fa')
    await fa.goto(`${BASE_URL}/account`)

    await step('account renders RTL with Persian digits and the Jalali join date', async () => {
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      assert.equal(await fa.evaluate(() => document.documentElement.lang), 'fa')
      await fa.getByText('Test User', { exact: true }).waitFor()
      await fa.getByText('invite123', { exact: true }).waitFor()
      await fa.getByText(/۱۴۰۳\/۰۱\/۰۱/).waitFor()
      assert.match(await fa.locator('body').innerText(), /[۰-۹]/, 'expected Persian digits')
      await fa.getByTestId('account-section-status').waitFor()
      assert.deepEqual(await accountSections(fa), expectedAccountSections)
      await snap(fa, 'account-fa')
    })

    await step('Persian help mark opens with Persian explanation and closes', async () => {
      await fa.getByRole('button', { name: 'راهنما: موجودی' }).click()
      const dialog = fa.getByRole('dialog')
      await dialog.waitFor()
      await dialog.getByText('کیف پول', { exact: false }).first().waitFor()
      await snap(fa, 'account-help-balance-fa')
      await fa.keyboard.press('Escape')
      await dialog.waitFor({ state: 'detached' })
    })

    await step('wallet renders RTL in Persian', async () => {
      await fa.goto(`${BASE_URL}/wallet`)
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      await fa.getByText('کیف پول', { exact: true }).first().waitFor()
      assert.match(await fa.locator('body').innerText(), /[۰-۹]/)
      await snap(fa, 'wallet-fa')
    })

    await step('support renders RTL in Persian', async () => {
      await fa.goto(`${BASE_URL}/support`)
      assert.equal(await fa.evaluate(() => document.documentElement.dir), 'rtl')
      await fa.getByText('TK-1001', { exact: true }).waitFor()
      assert.match(await fa.locator('body').innerText(), /[۰-۹]/)
      await snap(fa, 'support-fa')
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
