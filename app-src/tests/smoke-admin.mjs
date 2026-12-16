#!/usr/bin/env node
/**
 * Headless Chrome smoke test for the administrator console (/admin).
 *
 * Boots the Vite dev server, mocks the Telegram WebApp and the PHP API, and
 * drives: non-admin direct /admin -> admin entry visibility (home + account)
 * -> overview stats -> users (search, detail, balance adjust with a forced
 * 409 same-key retry, block/unblock) -> orders (extend, disable, remove,
 * remove+refund, hard-delete with pending/disabled confirm, remove-request
 * decide approve-refund + reject) -> payments (receipt confirm incl. a
 * delivered:false hold retried with the same idempotency key, reject,
 * override claiming the single existing row, held-list refund-held)
 * -> the user self-delete flows (delete_expired for an expired
 * service, delete_service with verbatim 32-hex id_invoice tokens:
 * letter-first and digit-prefix), in English (LTR).
 *
 * Playwright is not a dependency of app-src. Install it locally or point
 * PLAYWRIGHT_MODULE at an existing install, e.g.:
 *   PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tests/smoke-admin.mjs
 * CHROME_PATH can override the Chrome binary (default /usr/bin/google-chrome).
 * SMOKE_SCREENSHOTS may point at a directory for PNG captures.
 */
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import { fileURLToPath } from 'node:url'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'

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
// Mock API state (mutated by the mutation actions, like the PHP handlers).
// id_invoice / id_order values are real 32-char hex tokens (bin2hex shape):
// letter-first and digit-prefix forms both appear, never numeric ids.
// ---------------------------------------------------------------------------
const ADMIN_SERVICES = [
  { id_invoice: 'abcdef0123456789abcdef0123456789', username: 'extsvc', id_user: '7001', status: 'active', location: 'panel-a', product: 'Plan 30GB', price: 120000, time_sell: '1765000000', note: '', volume: '30', service_time: '30' },
  { id_invoice: '1234567890abcdef1234567890abcdef', username: 'dissvc', id_user: '7001', status: 'active', location: 'panel-a', product: 'Plan 10GB', price: 90000, time_sell: '1765000000', note: '', volume: '10', service_time: '30' },
  { id_invoice: 'beefbeefbeefbeefbeefbeefbeefbeef', username: 'remsvc', id_user: '7002', status: 'active', location: 'panel-b', product: 'Plan 30GB', price: 110000, time_sell: '1765000000', note: '', volume: '30', service_time: '30' },
  { id_invoice: 'cafe0123cafe0123cafe0123cafe0123', username: 'refsvc', id_user: '7002', status: 'active', location: 'panel-b', product: 'Plan 50GB', price: 150000, time_sell: '1765000000', note: '', volume: '50', service_time: '30' },
  { id_invoice: 'deadbeefdeadbeefdeadbeefdeadbeef', username: 'delsvc', id_user: '7001', status: 'active', location: 'panel-a', product: 'Plan 10GB', price: 80000, time_sell: '1765000000', note: '', volume: '10', service_time: '30' },
]

const RECEIPTS = [
  { id_order: 'bbbb2222bbbb2222bbbb2222bbbb2222', id_user: '7001', price: 60000, status: 'waiting', method: 'variza', time: '2026/12/02 11:00:00', id_invoice: ADMIN_SERVICES[0].id_invoice },
  { id_order: 'cccc3333cccc3333cccc3333cccc3333', id_user: '7002', price: 70000, status: 'waiting', method: 'variza', time: '2026/12/03 11:00:00', id_invoice: ADMIN_SERVICES[2].id_invoice },
  { id_order: 'dddd4444dddd4444dddd4444dddd4444', id_user: '7001', price: 45000, status: 'waiting', method: 'variza', time: '2026/12/04 11:00:00', id_invoice: ADMIN_SERVICES[1].id_invoice },
  { id_order: 'aaaa1111aaaa1111aaaa1111aaaa1111', id_user: '7002', price: 50000, status: 'waiting', method: 'variza', time: '2026/12/05 11:00:00', id_invoice: ADMIN_SERVICES[3].id_invoice },
]
const HELD_RECEIPT_ID = 'aaaa1111aaaa1111aaaa1111aaaa1111'
const HELD_REFUND_RECEIPT_ID = 'eeee5555eeee5555eeee5555eeee5555'
const HELD_REFUND_AMOUNT = 55000
const HELD_RECEIPTS = [
  { id_order: HELD_REFUND_RECEIPT_ID, id_user: '7002', price: HELD_REFUND_AMOUNT, status: 'paid', method: 'variza', time: '2026/12/06 11:00:00', id_invoice: ADMIN_SERVICES[3].id_invoice },
]

// The caller's own services (user self-delete flows), mirroring smoke.mjs.
const OWN_INVOICES = {
  alpha: { username: 'alpha', id_invoice: 'abcdef0123456789abcdef0123456789', status: 'active', expire: '1403/12/29', note: null, cached: false },
  beta: { username: 'beta', id_invoice: 'beefbeefbeefbeefbeefbeefbeefbeef', status: 'end_of_time', expire: '1403/01/02', note: 'old note', cached: false },
  gamma: { username: 'gamma', id_invoice: '1234567890abcdef1234567890abcdef', status: 'active', expire: '1404/02/10', note: null, cached: false },
}

const state = {
  isAdmin: false,
  deleteServiceEnabled: false,
  autoRenewEnabled: true,
  balanceConflictOnce: true,
  heldReceiptHeldOnce: true,
  users: [
    { id: '7001', username: 'alice', balance: 125000, agent: 'f', user_status: 'normal', phone: '09121111111', register: 1700000000, affiliatescount: 3, limitchangeloc: 2, hide_panel: null },
    { id: '7002', username: 'bob', balance: 80000, agent: 'f', user_status: 'normal', phone: '09122222222', register: 1710000000, affiliatescount: 0, limitchangeloc: 0, hide_panel: null },
  ],
  services: ADMIN_SERVICES.map((row) => ({ ...row })),
  receipts: RECEIPTS.map((row) => ({ ...row })),
  heldReceipts: HELD_RECEIPTS.map((row) => ({ ...row })),
  refundHeldRequests: [],
  overrideClaims: [],
  removeRequests: [
    { id_invoice: '1111aaaa1111aaaa1111aaaa1111aaaa', username: 'reqrefund', id_user: '7001', description: 'please remove my service', status: 'waiting', time: null },
    { id_invoice: '2222bbbb2222bbbb2222bbbb2222bbbb', username: 'reqreject', id_user: '7002', description: 'cancel please', status: 'waiting', time: null },
  ],
  ownUsernames: ['alpha', 'beta', 'gamma'],
  requests: [],
  deleteServiceRequests: [],
  deleteServiceMismatches: [],
}

function ok(obj) {
  return { status: true, msg: 'Successful', obj }
}

/** 17-field auto-renew DTO mirroring mini_auto_renew_dto(). */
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

/** Read-only auto-renew section of the admin service detail. */
function adminAutoExtend(overrides = {}) {
  return {
    enabled: true,
    spec: {
      volume_gb: 25,
      days: 60,
      product_id: 'p-ar',
      product_name: 'AR Plan 25G',
      price: 33000,
      renew_at_any_price: true,
    },
    retries: 2,
    attempts: 3,
    last_attempt_at: 1765000000,
    ...overrides,
  }
}

function pageOf(items, params) {
  const page = Math.max(1, Number(params.page) || 1)
  const limit = Math.max(1, Number(params.limit) || 10)
  const total = items.length
  return ok({
    items: items.slice((page - 1) * limit, page * limit),
    total,
    page,
    pages: total === 0 ? 0 : Math.ceil(total / limit),
  })
}

function ownServicePayload(username) {
  if (!state.ownUsernames.includes(username)) return null
  const isBeta = username === 'beta'
  const link = `https://sub.example.com/${username}`
  const output = isBeta
    ? []
    : [
        { type: 'link', value: link },
        { type: 'config', value: `vless://uuid-${username}@example.com:443?type=ws#${username}` },
      ]
  return {
    status: isBeta ? 'expired' : 'active',
    username,
    id_invoice: OWN_INVOICES[username]?.id_invoice ?? '',
    product_name: isBeta ? 'Expired Plan' : 'Plan 30GB',
    total_traffic_gb: isBeta ? 10 : 30,
    used_traffic_gb: isBeta ? 10 : 12.5,
    remaining_traffic_gb: isBeta ? 0 : 17.5,
    expiration_time: OWN_INVOICES[username]?.expire ?? '1403/12/29',
    last_subscription_update: isBeta ? null : '1403/09/01 12:00:00',
    online_at: isBeta ? 'offline' : 'online',
    service_output: output,
    panel_id: 'panel-1',
    auto_renew: autoRenewPayload(),
  }
}

function handleAction(action, params) {
  switch (action) {
    case 'user_info':
      return ok({
        codeInvitation: 'invite123',
        balance: '900000',
        phone: '09120000000',
        count_order: 4,
        count_payment: 2,
        group_type: 'normal',
        agent: 'f',
        is_agent: false,
        is_admin: state.isAdmin,
        admin_rule: state.isAdmin ? 'administrator' : null,
        time_join: '1403/01/01',
        affiliatescount: 0,
      })
    case 'feature_status':
      return ok({
        toggle_service: true,
        edit_note: true,
        report_issue: true,
        delete_expired: true,
        delete_service: state.deleteServiceEnabled,
        auto_renew: state.autoRenewEnabled,
        change_link: true,
        ticket_status: true,
        channel_check: false,
        usertest: false,
        terms_required: false,
        terms_accepted: true,
        test_account_available: false,
      })
    case 'terms':
      return ok({ required: false, accepted: true, text: 'Sample terms.' })
    case 'invoices': {
      const page = Math.max(1, Number(params.page) || 1)
      const limit = 10
      const rows = state.ownUsernames.map((username) => OWN_INVOICES[username]).filter(Boolean)
      return {
        status: true,
        msg: 'Successful',
        obj: rows.slice((page - 1) * limit, page * limit),
        meta: {
          currentPage: page,
          totalPages: Math.max(1, Math.ceil(rows.length / limit)),
          totalItems: rows.length,
          limit,
        },
      }
    }
    case 'service': {
      const payload = ownServicePayload(String(params.username ?? ''))
      return payload ? ok(payload) : { status: false, msg: 'Service Not Found', obj: {} }
    }
    case 'delete_expired': {
      state.ownUsernames = state.ownUsernames.filter((item) => item !== String(params.username))
      return ok({ panel_removed: true })
    }
    case 'delete_service': {
      const username = String(params.username)
      const expected = OWN_INVOICES[username]?.id_invoice ?? ''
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
      state.ownUsernames = state.ownUsernames.filter((item) => item !== username)
      return ok({ panel_removed: true })
    }

    // --- admin reads -------------------------------------------------------
    case 'admin_stats_overview':
      return ok({ users: 4201, orders: 913, revenue: 765432, pending_receipts: 7, services_active: 555 })
    case 'admin_users_list': {
      const q = String(params.q ?? '').toLowerCase()
      const rows = state.users.filter(
        (user) =>
          (!q || user.username.toLowerCase().includes(q) || user.id.includes(q)) &&
          (!params.phone || user.phone === String(params.phone)) &&
          (!params.uuid || user.id === String(params.uuid)),
      )
      return pageOf(rows.map(({ affiliatescount, limitchangeloc, hide_panel, ...summary }) => summary), params)
    }
    case 'admin_user_detail': {
      const user = state.users.find((item) => item.id === String(params.target_user_id))
      return user ? ok({ ...user }) : { status: false, msg: 'User not found', obj: {} }
    }
    case 'admin_user_payments': {
      const rows = state.receipts.filter((item) => item.id_user === String(params.target_user_id))
      return pageOf(rows, params)
    }
    case 'admin_user_balance_log':
      return pageOf(
        [{ time: '2026/12/01 10:00:00', amount: 5000, before: 120000, after: 125000, source: 'manual', reason: 'smoke', actor_id: '1', ref_id: null }],
        params,
      )
    case 'admin_services_list': {
      const q = String(params.q ?? '').toLowerCase()
      const status = String(params.status ?? '').toLowerCase()
      const rows = state.services.filter(
        (svc) =>
          (!q || svc.username.toLowerCase().includes(q)) &&
          (!status || svc.status.toLowerCase() === status),
      )
      return pageOf(rows.map(({ volume, service_time, ...summary }) => summary), params)
    }
    case 'admin_service_detail': {
      const svc = state.services.find((item) => item.id_invoice === String(params.id_invoice))
      return svc ? ok({ ...svc, auto_extend: adminAutoExtend() }) : { status: false, msg: 'Service not found', obj: {} }
    }
    case 'admin_receipts_list':
      if (String(params.status ?? '') === 'held') return pageOf(state.heldReceipts, params)
      return pageOf(state.receipts, params)
    case 'admin_remove_requests':
      return pageOf(state.removeRequests, params)

    // --- admin user mutations ----------------------------------------------
    case 'admin_user_balance_adjust': {
      if (state.balanceConflictOnce) {
        state.balanceConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'conflict', obj: [] } }
      }
      const user = state.users.find((item) => item.id === String(params.target_user_id))
      if (!user) return { status: false, msg: 'User not found', obj: {} }
      const amount = Number(params.amount) || 0
      if (params.direction === 'add') user.balance += amount
      else if (params.direction === 'deduct') user.balance -= amount
      else if (params.direction === 'zero') user.balance = 0
      return ok({ balance: user.balance })
    }
    case 'admin_balance_manual_credit': {
      const user = state.users.find((item) => item.id === String(params.target_user_id))
      if (!user) return { status: false, msg: 'User not found', obj: {} }
      user.balance += Number(params.amount) || 0
      return ok({ balance: user.balance, ref: 'manual-smoke-ref' })
    }
    case 'admin_user_block': {
      const user = state.users.find((item) => item.id === String(params.target_user_id))
      if (!user) return { status: false, msg: 'User not found', obj: {} }
      user.user_status = params.block === true ? 'block' : 'normal'
      return ok({ user_status: user.user_status })
    }
    case 'admin_user_verify':
      return ok({ number: '09121111111' })
    case 'admin_user_confirm_phone':
      return ok({ number: '09121111111' })
    case 'admin_user_affiliates_remove':
      return ok({ affiliatescount: 0 })
    case 'admin_user_location_limit':
      return ok({ limit: Number(params.limit) || 0 })
    case 'admin_user_hide_panel':
      return ok({ hidden: params.hidden === true })
    case 'admin_user_send_message':
      return ok({ sent: true })

    // --- admin service mutations -------------------------------------------
    case 'admin_service_extend': {
      const svc = state.services.find((item) => item.id_invoice === String(params.id_invoice))
      if (!svc) return { status: false, msg: 'Service not found', obj: {} }
      svc.volume = String(Number(svc.volume || 0) + (Number(params.volume_gb) || 0))
      svc.service_time = String(Number(svc.service_time || 0) + (Number(params.days) || 0))
      svc.status = 'active'
      return ok({ id_invoice: svc.id_invoice, status: svc.status })
    }
    case 'admin_service_disable': {
      const svc = state.services.find((item) => item.id_invoice === String(params.id_invoice))
      if (!svc) return { status: false, msg: 'Service not found', obj: {} }
      svc.status = params.disabled === true ? 'disablebyadmin' : 'active'
      return ok({ status: svc.status })
    }
    case 'admin_service_remove': {
      const svc = state.services.find((item) => item.id_invoice === String(params.id_invoice))
      if (!svc) return { status: false, msg: 'Service not found', obj: {} }
      svc.status = 'removebyadmin'
      return ok({ status: svc.status })
    }
    case 'admin_service_remove_refund': {
      const svc = state.services.find((item) => item.id_invoice === String(params.id_invoice))
      if (!svc) return { status: false, msg: 'Service not found', obj: {} }
      svc.status = 'removebyadmin'
      return ok({ status: svc.status, refunded: svc.price })
    }
    case 'admin_service_hard_delete': {
      const index = state.services.findIndex((item) => item.id_invoice === String(params.id_invoice))
      if (index === -1) return { status: false, msg: 'Service not found', obj: {} }
      state.services.splice(index, 1)
      return ok({ deleted: true })
    }

    // --- admin remove-request decide ---------------------------------------
    case 'admin_remove_request_decide': {
      const index = state.removeRequests.findIndex((item) => item.id_invoice === String(params.id_invoice))
      if (index === -1) return { status: false, msg: 'Request not found', obj: {} }
      state.removeRequests.splice(index, 1)
      return params.decision === 'reject'
        ? ok({ status: 'reject', refunded: 0, amount: 0 })
        : ok({ status: 'removebyadmin', refunded: Number(params.amount) || 0, amount: Number(params.amount) || 0 })
    }

    // --- admin receipt mutations -------------------------------------------
    case 'admin_receipt_confirm': {
      const receiptId = String(params.receipt_id)
      if (receiptId === HELD_RECEIPT_ID && state.heldReceiptHeldOnce) {
        state.heldReceiptHeldOnce = false
        return ok({ delivered: false })
      }
      state.receipts = state.receipts.filter((item) => item.id_order !== receiptId)
      return ok({ delivered: true })
    }
    case 'admin_receipt_reject': {
      state.receipts = state.receipts.filter((item) => item.id_order !== String(params.receipt_id))
      return ok({ status: 'reject' })
    }
    case 'admin_receipt_override': {
      // Single-row claim semantics at API shape: the existing row is
      // claimed (leaves the waiting list), no new paid row is appended,
      // so the receipts count drops by exactly one.
      const rowsBefore = state.receipts.length
      state.receipts = state.receipts.filter((item) => item.id_order !== String(params.receipt_id))
      state.overrideClaims.push({
        receipt_id: String(params.receipt_id),
        amount: Number(params.amount) || 0,
        rowsBefore,
        rowsAfter: state.receipts.length,
      })
      return ok({ delivered: true })
    }
    case 'admin_receipt_refund_held': {
      const receipt = state.heldReceipts.find((item) => item.id_order === String(params.receipt_id))
      if (!receipt) return { status: false, msg: 'Refund unavailable', obj: {} }
      state.heldReceipts = state.heldReceipts.filter((item) => item.id_order !== receipt.id_order)
      const payer = state.users.find((item) => item.id === receipt.id_user)
      if (payer) payer.balance += receipt.price
      state.refundHeldRequests.push({
        receipt_id: receipt.id_order,
        amount: receipt.price,
        idempotency_key: params.idempotency_key,
      })
      return ok({ receipt_id: receipt.id_order, refunded: receipt.price })
    }
    default:
      return { status: false, msg: `Unmocked action: ${action}`, obj: {} }
  }
}

// ---------------------------------------------------------------------------
// Telegram WebApp mock injected before the app bundle runs (mirrors smoke.mjs).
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
      setParams(params) {
        ;(window.__mainButtonParams ??= []).push(params)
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

const adminRequests = () =>
  state.requests.filter((request) => typeof request.action === 'string' && request.action.startsWith('admin_'))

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
        // Slow hard-delete so the pending/disabled confirm state is observable.
        if (action === 'admin_service_hard_delete') await delay(900)
        const result = handleAction(action, params)
        if (result && typeof result === 'object' && '__httpStatus' in result) {
          return route.fulfill({ status: result.__httpStatus, json: result.body })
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

    const topDialog = (page) => page.locator('[role="dialog"]').last()
    const dialogCount = async (page) => page.locator('[role="dialog"]').count()
    const waitDialogs = async (page, count) => {
      await page.waitForFunction(
        (expected) => document.querySelectorAll('[role="dialog"]').length === expected,
        count,
      )
    }
    const confirmTop = async (page) => {
      await topDialog(page).getByRole('button', { name: 'Confirm', exact: true }).click()
    }
    const successToast = async (page) => {
      // Sonner keeps earlier toasts mounted briefly, so match any of them.
      await page.getByText('Operation complete', { exact: true }).first().waitFor()
    }

    // ------------------------------------------------------------------
    // Non-admin: no entry anywhere, direct /admin shows only the
    // not-admin state and fires zero admin_* calls.
    // ------------------------------------------------------------------
    state.isAdmin = false
    const { context: guestContext, page: guest } = await openContext('en')
    await guest.goto(`${BASE_URL}/`)
    await step('non-admin sees no admin entry on home or account', async () => {
      await guest.getByText('Wallet', { exact: true }).waitFor()
      assert.equal(await guest.locator('[data-testid="admin-entry"]').count(), 0, 'admin entry on home')
      await guest.goto(`${BASE_URL}/account`)
      assert.equal(await guest.locator('[data-testid="account-section-admin"]').count(), 0, 'admin section on account')
      assert.equal(await guest.locator('[data-testid="admin-entry"]').count(), 0, 'admin entry on account')
    })

    await step('non-admin direct /admin shows not-admin state with zero admin_* calls', async () => {
      const before = adminRequests().length
      await guest.goto(`${BASE_URL}/admin`)
      await guest.getByText('This area is for administrators', { exact: true }).waitFor()
      await guest.getByText('Your account does not have an administrator role.', { exact: true }).waitFor()
      assert.equal(await guest.getByRole('tab').count(), 0, 'admin tabs mounted for non-admin')
      assert.equal(await guest.locator('[data-testid="admin-overview"]').count(), 0)
      assert.equal(adminRequests().length, before, 'admin_* action fired for a non-admin')
    })
    await guestContext.close()

    // ------------------------------------------------------------------
    // Administrator: entry visibility + overview stats
    // ------------------------------------------------------------------
    state.isAdmin = true
    const { context: enContext, page: en } = await openContext('en')
    await en.goto(`${BASE_URL}/`)

    await step('admin entry visible on home and account and opens /admin', async () => {
      await en.getByText('Wallet', { exact: true }).waitFor()
      await en.locator('[data-testid="admin-entry"]').waitFor()
      assert.equal(await en.locator('[data-testid="admin-entry"]').count(), 1)
      await en.goto(`${BASE_URL}/account`)
      await en.locator('[data-testid="account-section-admin"] [data-testid="admin-entry"]').waitFor()
      await en.goto(`${BASE_URL}/`)
      await en.locator('[data-testid="admin-entry"]').first().click()
      await en.waitForURL('**/admin')
      await en.getByRole('tab', { name: 'Overview' }).waitFor()
      await en.getByRole('tab', { name: 'Users' }).waitFor()
      await en.getByRole('tab', { name: 'Orders' }).waitFor()
      await en.getByRole('tab', { name: 'Payments' }).waitFor()
    })

    await step('overview renders platform stats from admin_stats_overview', async () => {
      const overview = en.locator('[data-testid="admin-overview"]')
      await overview.waitFor()
      await overview.getByText('4,201', { exact: false }).first().waitFor()
      await overview.getByText('913', { exact: false }).first().waitFor()
      await overview.getByText('765,432', { exact: false }).first().waitFor()
      await overview.getByText('555', { exact: false }).first().waitFor()
      await overview.getByText('Pending receipts', { exact: false }).waitFor()
      await overview.getByText('7', { exact: true }).waitFor()
      assert.ok(state.requests.some((request) => request.action === 'admin_stats_overview' && request.method === 'GET'))
      await snap(en, 'task-21-admin-overview')
    })

    // ------------------------------------------------------------------
    // Users: list -> detail -> balance adjust (forced 409, same-key retry)
    // -> block/unblock
    // ------------------------------------------------------------------
    await step('users list searches and opens detail; balance retry reuses the same key after a 409', async () => {
      await en.getByRole('tab', { name: 'Users' }).click()
      const list = en.locator('[data-testid="admin-users"]')
      await list.getByText('alice', { exact: true }).waitFor()
      await list.getByText('bob', { exact: true }).waitFor()
      await snap(en, 'task-21-admin-users')

      await en.locator('#admin-user-search').fill('alice')
      await list.getByText('bob', { exact: true }).waitFor({ state: 'detached' })
      // bob also detaches during the refetch skeleton; wait for the filtered
      // result itself before asserting on the recorded request.
      await list.getByText('alice', { exact: true }).waitFor()
      assert.ok(
        state.requests.some((request) => request.action === 'admin_users_list' && request.params.q === 'alice'),
        'admin_users_list q lookup not sent',
      )
      await en.locator('#admin-user-search').fill('')
      await list.getByText('bob', { exact: true }).waitFor()

      await list.getByText('alice', { exact: true }).click()
      const detail = en.locator('[data-testid="admin-user-detail"]')
      await detail.waitFor()
      await detail.getByText('125,000', { exact: false }).first().waitFor()
      assert.ok(
        state.requests.some((request) => request.action === 'admin_user_detail' && request.params.target_user_id === '7001'),
        'admin_user_detail not called for alice',
      )
      assert.ok(state.requests.some((request) => request.action === 'admin_user_payments'))
      assert.ok(state.requests.some((request) => request.action === 'admin_user_balance_log'))

      const detailDialog = topDialog(en)
      await detailDialog.getByRole('button', { name: 'Balance adjustment' }).click()
      await en.locator('#admin-balance-amount').waitFor()
      await en.locator('#admin-balance-amount').fill('5000')
      await confirmTop(en) // form footer -> ConfirmSheet
      await topDialog(en).getByText('Balance change (Add, 5,000 Toman) will be recorded for this user.', { exact: false }).waitFor()
      await confirmTop(en) // mock answers 409 conflict once; sheet stays open
      await en.getByText('conflict', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 3, 'confirm sheet must stay open after the 409 for a same-key retry')
      await confirmTop(en) // same attempt, same stored key -> success
      await successToast(en)
      await waitDialogs(en, 1)
      // The detail sheet refetches after the mutation: 125,000 + 5,000.
      await en.locator('[data-testid="admin-user-detail"]').getByText('130,000', { exact: false }).first().waitFor()
      const attempts = state.requests.filter((request) => request.action === 'admin_user_balance_adjust')
      assert.equal(attempts.length, 2, 'expected exactly two balance-adjust attempts')
      assert.equal(attempts[0].params.target_user_id, 7001)
      assert.equal(attempts[0].params.direction, 'add')
      assert.equal(Number(attempts[0].params.amount), 5000)
      assert.ok(
        typeof attempts[0].params.idempotency_key === 'string' && attempts[0].params.idempotency_key.trim(),
        'balance adjust must send a non-empty string idempotency_key',
      )
      assert.equal(attempts[1].params.idempotency_key, attempts[0].params.idempotency_key, 'retry after 409 must reuse the same key')
    })

    await step('user detail block then unblock round-trips through confirms', async () => {
      // Reopen the detail sheet if the balance step bailed out earlier.
      if ((await en.locator('[data-testid="admin-user-detail"]').count()) === 0) {
        await en.goto(`${BASE_URL}/admin`)
        await en.getByRole('tab', { name: 'Users' }).click()
        const list = en.locator('[data-testid="admin-users"]')
        await list.getByText('alice', { exact: true }).waitFor()
        await list.getByText('alice', { exact: true }).click()
        await en.locator('[data-testid="admin-user-detail"]').waitFor()
      }
      const detailDialog = topDialog(en)
      await detailDialog.locator('[data-testid="admin-user-detail"]').waitFor()
      await detailDialog.getByRole('button', { name: 'Block user' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 1)
      await topDialog(en).getByRole('button', { name: 'Unblock user' }).waitFor()

      await topDialog(en).getByRole('button', { name: 'Unblock user' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 1)
      await topDialog(en).getByRole('button', { name: 'Block user' }).waitFor()
      const blockCalls = state.requests.filter((request) => request.action === 'admin_user_block')
      assert.equal(blockCalls.length, 2, 'expected block + unblock calls')
      assert.equal(blockCalls[0].params.block, true)
      assert.equal(blockCalls[1].params.block, false)
      assert.ok(blockCalls[0].params.idempotency_key && blockCalls[1].params.idempotency_key)
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    // ------------------------------------------------------------------
    // Orders: extend -> disable -> remove+refund -> remove -> hard-delete
    // -> remove-requests decide (approve refund, reject)
    // ------------------------------------------------------------------
    const openService = async (username) => {
      await en.goto(`${BASE_URL}/admin`)
      await en.getByRole('tab', { name: 'Orders' }).waitFor()
      await en.getByRole('tab', { name: 'Orders' }).click()
      const services = en.locator('[data-testid="admin-services"]')
      await services.waitFor()
      await services.locator('li', { hasText: username }).waitFor()
      await services.locator('li', { hasText: username }).getByRole('button').first().click()
      await en.locator('[data-testid="admin-service-detail"]').waitFor()
    }

    await step('service detail renders the read-only auto-renew section', async () => {
      await openService('extsvc')
      const detail = en.locator('[data-testid="admin-service-detail"]')
      await detail.getByText('Auto-renew', { exact: true }).waitFor()
      await detail.getByText('Auto-renew status').waitFor()
      await detail.getByText('Enabled', { exact: true }).waitFor()
      await detail.getByText('AR Plan 25G').waitFor()
      await detail.getByText('Renew at any price').waitFor()
      await snap(en, 'task-15-admin-auto-renew')
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    await step('service extend posts verbatim id_invoice with volume/days', async () => {
      await openService('extsvc')
      await topDialog(en).getByRole('button', { name: 'Extend service' }).click()
      await en.locator('#admin-extend-days').waitFor()
      assert.equal(await topDialog(en).getByRole('button', { name: 'Confirm', exact: true }).isDisabled(), true, 'extend confirm must start disabled')
      await en.locator('#admin-extend-days').fill('7')
      await topDialog(en).getByRole('button', { name: 'Confirm', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 1)
      const call = state.requests.find((request) => request.action === 'admin_service_extend')
      assert.ok(call, 'admin_service_extend not called')
      assert.equal(call.params.id_invoice, ADMIN_SERVICES[0].id_invoice, 'extend must carry the verbatim hex id_invoice')
      assert.equal(Number(call.params.days), 7)
      assert.equal(Number(call.params.volume_gb), 0)
      assert.ok(call.params.idempotency_key)
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    await step('service disable confirm flips the detail action to enable', async () => {
      await openService('dissvc')
      await topDialog(en).getByRole('button', { name: 'Disable service' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 1)
      await topDialog(en).getByRole('button', { name: 'Enable service' }).waitFor()
      const call = state.requests.find((request) => request.action === 'admin_service_disable')
      assert.ok(call, 'admin_service_disable not called')
      assert.equal(call.params.id_invoice, '1234567890abcdef1234567890abcdef', 'disable must carry the verbatim digit-prefix hex id_invoice')
      assert.equal(call.params.disabled, true)
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    await step('service remove+refund and remove confirms post verbatim ids', async () => {
      await openService('refsvc')
      await topDialog(en).getByRole('button', { name: 'Remove and refund' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      const refund = state.requests.find((request) => request.action === 'admin_service_remove_refund')
      assert.ok(refund, 'admin_service_remove_refund not called')
      assert.equal(refund.params.id_invoice, 'cafe0123cafe0123cafe0123cafe0123')
      assert.ok(refund.params.idempotency_key)

      await openService('remsvc')
      await topDialog(en).getByRole('button', { name: 'Remove service' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      const remove = state.requests.find((request) => request.action === 'admin_service_remove')
      assert.ok(remove, 'admin_service_remove not called')
      assert.equal(remove.params.id_invoice, 'beefbeefbeefbeefbeefbeefbeefbeef')
      assert.ok(remove.params.idempotency_key)
    })

    await step('service hard-delete confirm disables while pending then removes the row', async () => {
      await openService('delsvc')
      await topDialog(en).getByRole('button', { name: 'Hard delete record' }).click()
      await topDialog(en).getByText('This record is permanently deleted from the database and cannot be restored. No refund is issued.', { exact: false }).waitFor()
      await snap(en, 'task-21-delete-confirm')
      await confirmTop(en)
      // The mock delays the hard-delete response; the confirm buttons must
      // be disabled while the mutation is pending.
      const confirmButton = topDialog(en).getByRole('button', { name: 'Confirm', exact: true })
      let sawDisabled = false
      for (let attempt = 0; attempt < 25 && !sawDisabled; attempt += 1) {
        sawDisabled = await confirmButton.isDisabled().catch(() => false)
        if (!sawDisabled) await delay(50)
      }
      assert.ok(sawDisabled, 'hard-delete confirm button never disabled while pending')
      await successToast(en)
      await waitDialogs(en, 0)
      const call = state.requests.find((request) => request.action === 'admin_service_hard_delete')
      assert.ok(call, 'admin_service_hard_delete not called')
      assert.equal(call.params.id_invoice, 'deadbeefdeadbeefdeadbeefdeadbeef')
      assert.ok(call.params.idempotency_key)
      await en.locator('[data-testid="admin-services"] li', { hasText: 'delsvc' }).waitFor({ state: 'detached' })
    })

    await step('remove-requests decide approves with refund then rejects with a reason', async () => {
      await en.goto(`${BASE_URL}/admin`)
      await en.getByRole('tab', { name: 'Orders' }).click()
      const section = en.locator('[data-testid="admin-remove-requests"]')
      await section.waitFor()
      await section.locator('li', { hasText: 'reqrefund' }).waitFor()
      await section.locator('li', { hasText: 'reqreject' }).waitFor()

      await section.locator('li', { hasText: 'reqrefund' }).getByRole('button', { name: 'Decide' }).click()
      await en.locator('#admin-decide-decision').waitFor()
      await en.locator('#admin-decide-refund').check()
      await confirmTop(en) // decide form -> ConfirmSheet
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await section.locator('li', { hasText: 'reqrefund' }).waitFor({ state: 'detached' })

      await section.locator('li', { hasText: 'reqreject' }).getByRole('button', { name: 'Decide' }).click()
      await en.locator('#admin-decide-decision').waitFor()
      await en.locator('#admin-decide-decision').selectOption('reject')
      await en.locator('#admin-decide-reason').fill('not eligible')
      await confirmTop(en)
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await section.locator('li', { hasText: 'reqreject' }).waitFor({ state: 'detached' })

      const decides = state.requests.filter((request) => request.action === 'admin_remove_request_decide')
      assert.equal(decides.length, 2, 'expected approve + reject decide calls')
      assert.equal(decides[0].params.id_invoice, '1111aaaa1111aaaa1111aaaa1111aaaa')
      assert.equal(decides[0].params.decision, 'approve')
      assert.equal(decides[0].params.refund, true)
      assert.equal(decides[0].params.amount, undefined, 'approve+refund without a manual amount must omit amount (server pro-rata)')
      assert.equal(decides[1].params.id_invoice, '2222bbbb2222bbbb2222bbbb2222bbbb')
      assert.equal(decides[1].params.decision, 'reject')
      assert.equal(decides[1].params.reason, 'not eligible')
      assert.ok(decides.every((call) => call.params.idempotency_key))
    })

    // ------------------------------------------------------------------
    // Payments: delivered:false hold retry (same key), confirm, reject,
    // override
    // ------------------------------------------------------------------
    await step('receipt confirm delivered:false hold keeps the sheet and retries with the same key', async () => {
      await en.goto(`${BASE_URL}/admin`)
      await en.getByRole('tab', { name: 'Payments' }).click()
      const receipts = en.locator('[data-testid="admin-receipts"]')
      await receipts.waitFor()
      await receipts.locator('li', { hasText: HELD_RECEIPT_ID }).waitFor()
      await snap(en, 'task-21-admin-payments')

      await receipts.locator('li', { hasText: HELD_RECEIPT_ID }).getByRole('button', { name: 'Confirm receipt' }).click()
      await confirmTop(en)
      await en.getByText('has not been delivered yet', { exact: false }).waitFor()
      assert.equal(await dialogCount(en), 1, 'held confirm sheet must stay open for retry')
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await receipts.locator('li', { hasText: HELD_RECEIPT_ID }).waitFor({ state: 'detached' })
      const confirms = state.requests.filter(
        (request) => request.action === 'admin_receipt_confirm' && request.params.receipt_id === HELD_RECEIPT_ID,
      )
      assert.equal(confirms.length, 2, 'expected held + retry confirm calls')
      assert.ok(
        typeof confirms[0].params.idempotency_key === 'string' && confirms[0].params.idempotency_key.trim(),
        'receipt confirm must send a non-empty string idempotency_key',
      )
      assert.equal(confirms[1].params.idempotency_key, confirms[0].params.idempotency_key, 'held retry must reuse the same key')
    })

    await step('receipt confirm delivers, reject and override post verbatim receipt ids', async () => {
      const receipts = en.locator('[data-testid="admin-receipts"]')

      await receipts.locator('li', { hasText: 'bbbb2222' }).getByRole('button', { name: 'Confirm receipt' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await receipts.locator('li', { hasText: 'bbbb2222' }).waitFor({ state: 'detached' })

      await receipts.locator('li', { hasText: 'cccc3333' }).getByRole('button', { name: 'Reject receipt' }).click()
      await en.locator('#admin-receipt-reject-reason').waitFor()
      await en.locator('#admin-receipt-reject-reason').fill('blurry receipt')
      await confirmTop(en)
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await receipts.locator('li', { hasText: 'cccc3333' }).waitFor({ state: 'detached' })

      await receipts.locator('li', { hasText: 'dddd4444' }).getByRole('button', { name: 'Manual receipt entry' }).click()
      await en.locator('#admin-receipt-override-amount').waitFor()
      assert.equal(await topDialog(en).getByRole('button', { name: 'Confirm', exact: true }).isDisabled(), true, 'override confirm must start disabled without amount+reason')
      await en.locator('#admin-receipt-override-amount').fill('40000')
      await en.locator('#admin-receipt-override-reason').fill('verified by phone')
      await confirmTop(en)
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await receipts.locator('li', { hasText: 'dddd4444' }).waitFor({ state: 'detached' })

      const byAction = (action, receiptId) =>
        state.requests.find((request) => request.action === action && request.params.receipt_id === receiptId)
      const confirmOk = byAction('admin_receipt_confirm', 'bbbb2222bbbb2222bbbb2222bbbb2222')
      assert.ok(confirmOk, 'plain admin_receipt_confirm not called')
      const reject = byAction('admin_receipt_reject', 'cccc3333cccc3333cccc3333cccc3333')
      assert.ok(reject, 'admin_receipt_reject not called')
      assert.equal(reject.params.reason, 'blurry receipt')
      const override = byAction('admin_receipt_override', 'dddd4444dddd4444dddd4444dddd4444')
      assert.ok(override, 'admin_receipt_override not called')
      assert.equal(Number(override.params.amount), 40000)
      assert.equal(override.params.reason, 'verified by phone')
      assert.ok([confirmOk, reject, override].every((call) => call.params.idempotency_key))
      // Single-row claim: exactly one existing row claimed, no second paid row appended.
      assert.equal(state.overrideClaims.length, 1, 'expected exactly one override claim in the mock')
      assert.equal(state.overrideClaims[0].receipt_id, 'dddd4444dddd4444dddd4444dddd4444')
      assert.equal(
        state.overrideClaims[0].rowsAfter,
        state.overrideClaims[0].rowsBefore - 1,
        'override must claim the existing row without appending a second paid row',
      )
    })

    await step('held receipts list refunds the held receipt with amount confirm', async () => {
      const receipts = en.locator('[data-testid="admin-receipts"]')
      await receipts.getByRole('button', { name: 'Held receipts' }).click()
      await receipts.locator('li', { hasText: HELD_REFUND_RECEIPT_ID }).waitFor()
      assert.ok(
        state.requests.some(
          (request) => request.action === 'admin_receipts_list' && String(request.params.status ?? '') === 'held',
        ),
        'admin_receipts_list with status=held not called',
      )
      await receipts.locator('li', { hasText: HELD_REFUND_RECEIPT_ID }).getByRole('button', { name: 'Refund held receipt' }).click()
      await confirmTop(en)
      await successToast(en)
      await waitDialogs(en, 0)
      await receipts.locator('li', { hasText: HELD_REFUND_RECEIPT_ID }).waitFor({ state: 'detached' })
      const call = state.requests.find((request) => request.action === 'admin_receipt_refund_held')
      assert.ok(call, 'admin_receipt_refund_held not called')
      assert.equal(call.params.receipt_id, HELD_REFUND_RECEIPT_ID)
      assert.ok(typeof call.params.idempotency_key === 'string' && call.params.idempotency_key.trim())
      assert.equal(state.refundHeldRequests.length, 1, 'expected exactly one held refund claim in the mock')
      assert.equal(state.refundHeldRequests[0].receipt_id, HELD_REFUND_RECEIPT_ID)
      assert.equal(state.refundHeldRequests[0].amount, HELD_REFUND_AMOUNT, 'held refund must credit the receipt price exactly once (claim)')
      await snap(en, 'task-21-admin-held-refund')
    })
    await enContext.close()

    // ------------------------------------------------------------------
    // User self-delete: expired flag path (delete_expired)
    // ------------------------------------------------------------------
    state.deleteServiceEnabled = false
    const { context: expiredContext, page: expired } = await openContext('en')
    await expired.goto(`${BASE_URL}/services`)
    await step('expired service deletes via delete_expired when delete_service is off', async () => {
      await expired.locator('a[href*="/services/beta"]').waitFor()
      await expired.locator('a[href*="/services/beta"]').click()
      await expired.getByRole('heading', { name: 'Service details' }).waitFor()
      await expired.getByRole('button', { name: 'Delete expired service' }).click()
      await expired.getByRole('button', { name: 'Yes, delete it' }).waitFor()
      await snap(expired, 'task-21-user-delete-expired-confirm')
      await expired.getByRole('button', { name: 'Yes, delete it' }).click()
      await expired.waitForURL('**/services')
      assert.ok(
        state.requests.some((request) => request.action === 'delete_expired' && request.params.username === 'beta'),
        'delete_expired was not called for beta',
      )
      assert.equal(
        state.requests.filter((request) => request.action === 'delete_service').length,
        0,
        'delete_service must not fire on the expired-flag path',
      )
    })
    await expiredContext.close()

    // ------------------------------------------------------------------
    // User self-delete: delete_service flag path with verbatim 32-hex
    // id_invoice tokens (letter-first alpha, digit-prefix gamma).
    // ------------------------------------------------------------------
    state.deleteServiceEnabled = true
    const { context: dsContext, page: ds } = await openContext('en')
    await ds.goto(`${BASE_URL}/services`)
    await step('active service deletes via delete_service with verbatim letter-first hex id_invoice', async () => {
      await ds.locator('a[href*="/services/alpha"]').first().waitFor()
      await ds.locator('a[href*="/services/alpha"]').first().click()
      await ds.getByRole('heading', { name: 'Service details' }).waitFor()
      await ds.getByRole('button', { name: 'Delete expired service' }).click()
      await ds.getByRole('button', { name: 'Delete permanently' }).waitFor()
      await snap(ds, 'task-21-user-delete-confirm')
      await ds.getByRole('button', { name: 'Delete permanently' }).click()
      await ds.waitForURL('**/services')
      await ds.locator('a[href*="/services/alpha"]').waitFor({ state: 'detached' })
      assert.deepEqual(state.deleteServiceMismatches, [], 'delete_service mock handler recorded mismatches')
      const sent = state.deleteServiceRequests.find((request) => request.username === 'alpha')
      assert.ok(sent, 'delete_service was not called for alpha')
      assert.equal(sent.id_invoice, OWN_INVOICES.alpha.id_invoice, 'id_invoice must arrive verbatim (letter-first hex)')
      assert.ok(typeof sent.idempotency_key === 'string' && sent.idempotency_key.trim())
    })

    await step('active service deletes via delete_service with verbatim digit-prefix hex id_invoice', async () => {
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
      assert.equal(sent.id_invoice, OWN_INVOICES.gamma.id_invoice, 'id_invoice must arrive verbatim (digit-prefix hex)')
      assert.ok(typeof sent.idempotency_key === 'string' && sent.idempotency_key.trim())
      assert.ok(state.requests.some((request) => request.action === 'delete_expired'), 'both-flags coverage: delete_expired path missing')
      assert.ok(state.requests.some((request) => request.action === 'delete_service'), 'both-flags coverage: delete_service path missing')
    })
    await dsContext.close()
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
