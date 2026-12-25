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
import { createHash } from 'node:crypto'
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
  { id_order: 'bbbb2222bbbb2222bbbb2222bbbb2222', id_user: '7001', price: 60000, status: 'waiting', method: 'variza', time: '2026/12/02 11:00:00', id_invoice: ADMIN_SERVICES[0].id_invoice, has_media: true },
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
// Extra waiting receipt for the Phase 2D3 hard-delete flow; the four shared
// waiting receipts above are all consumed by the earlier receipt flows.
const DELETE_RECEIPT = { id_order: 'eeee5555eeee5555eeee5555eeee5555', id_user: '7001', price: 30000, status: 'waiting', method: 'variza', time: '2026/12/06 11:00:00', id_invoice: ADMIN_SERVICES[0].id_invoice }

// Catalog + support fixtures (integer row ids, hex ticket trackings).
const ADMIN_PANELS = [
  { id: 1, name: 'panel-a', code: 'PNA', status: 'active', type: 'marzban', agent: 'all', method_username: 'numericIdRandom', namecustom: 'vpn' },
  { id: 2, name: 'panel-b', code: 'PNB', status: 'disabled', type: 'marzban', agent: 'all', method_username: 'numericIdRandom', namecustom: 'vpn' },
]
// Stored inbound selection + live catalogue per panel (§F).
const ADMIN_PANEL_INBOUNDS = {
  'panel-a': { stored: [1, 2], available: [{ protocol: 'vless', tag: 'inbound-1' }, { protocol: 'vmess', tag: 'inbound-2' }] },
  'panel-b': { stored: null, available: [] },
}
// Masked credential hints per panel; raw values never leave the server.
const ADMIN_PANEL_CREDENTIALS = {
  'panel-a': {
    panel_name: 'panel-a',
    fields: {
      url_panel: { configured: true, hint: '••••@panel-a.example' },
      username_panel: { configured: true, hint: '••••user' },
      password_panel: { configured: true, hint: '••••pass' },
      secret_code: { configured: false, hint: '' },
    },
  },
}
// Phase 3G panel migration status (gate, batch size, non-secret panel picker).
const ADMIN_PANEL_MIGRATE = {
  enabled: true,
  batch_size: 20,
  panels: [
    { name: 'Alpha', code: 'alpha', type: 'marzban', status: 'active' },
    { name: 'Beta', code: 'beta', type: 'marzneshin', status: 'active' },
  ],
}
// Masked gateway credential hints; the raw values never leave the server.
const ADMIN_GATEWAY_CREDENTIALS = {
  variza: {
    gateway: 'variza',
    fields: {
      variza_api_token: { configured: true, hint: '••••abcd' },
      variza_webhook_secret: { configured: true, hint: '••••wxyz' },
    },
  },
}
// Masked agent-bot credential hints; the raw values never leave the server.
const ADMIN_AGENT_CREDENTIALS = {
  items: [
    {
      agent_id: '7001',
      bot_username: 'agent_seven_bot',
      fields: {
        bot_token: { configured: true, hint: '••••tk01' },
        webhook_secret: { configured: true, hint: '••••wh01' },
      },
    },
  ],
}
// P3a representative console fixtures: two representatives (one with a sales
// bot), their settings, sale limits and one waiting approval request.
const ADMIN_AGENTS = [
  {
    user_id: '7001',
    username: 'alice',
    role: 'n',
    user_status: 'Active',
    balance: 125000,
    discount: 5,
    credit_cap: 0,
    expire: 1765000000,
    register: 1700000000,
    namecustom: 'alice',
    bot: { exists: true, username: 'agent_seven_bot', webhook_configured: true },
    affiliates: { referrer_id: null, count: 3 },
  },
  {
    user_id: '7002',
    username: 'bob',
    role: 'n2',
    user_status: 'Active',
    balance: 80000,
    discount: 10,
    credit_cap: 500000,
    expire: null,
    register: 1710000000,
    namecustom: 'bob',
    bot: { exists: false, username: '', webhook_configured: false },
    affiliates: { referrer_id: '7001', count: 0 },
  },
]
const ADMIN_AGENT_LIMITS = {
  '7001': { min: 0, max: 0, period: 'none', cap: 0, floor: 0, current: 45000 },
  '7002': { min: 0, max: 0, period: 'none', cap: 0, floor: 0, current: 0 },
}
const ADMIN_AGENT_PRICES = {
  '7001': { pricevolume: 4000, pricetime: 4000, minpricevolume: 4000, minpricetime: 4000 },
  '7002': { pricevolume: 0, pricetime: 0, minpricevolume: 0, minpricetime: 0 },
}
const ADMIN_PRODUCTS = [
  { id: 101, code: 'prd101', name: 'Starter 30GB', price: 120000, volume: 30, service_time: 30, location: 'panel-a', agent: 'f', note: '', data_limit_reset: 'no_reset', category: 'General', status: 'active', one_buy: false, limit_ip: 0, display_order: 101 },
  { id: 102, code: 'prd102', name: 'Pro 80GB', price: 250000, volume: 80, service_time: 30, location: 'panel-b', agent: 'n', note: 'Best seller', data_limit_reset: 'no_reset', category: null, status: 'active', one_buy: true, limit_ip: 1, display_order: 102 },
]
const ADMIN_CATEGORIES = [
  { id: 11, remark: 'General', display_order: 11 },
  { id: 12, remark: 'VIP', display_order: 12 },
]
const ADMIN_GIFTCODES = [
  { id: 301, code: 'GIFTSTART', price: 50000, limit_use: 10, limit_used: 2 },
  { id: 302, code: 'NOWRUZ', price: 25000, limit_use: 5, limit_used: 0 },
]
const ADMIN_DISCOUNTS = [
  { id: 401, code: 'WELCOME10', percent: 10, limit: 100, used: 3, agent: 'allusers', use_first: '0', use_user: '0', product_code: 'all', product_name: null, panel_code: '/all', panel_name: null, time: '1765000000', type: 'all' },
  { id: 402, code: 'FESTIVE20', percent: 20, limit: 20, used: 0, agent: 'f', use_first: '1', use_user: '1', product_code: 'prd101', product_name: 'Starter 30GB', panel_code: 'PNA', panel_name: 'panel-a', time: '1765003600', type: 'buy' },
]
const ADMIN_TICKETS = [
  { id: 501, tracking: '9f8e7d6c5b4a39281706f5e4d3c2b1a0', id_user: '7001', username: 'alice', department: 'Technical', text: 'My connection drops every hour', result: '', time: '1403/09/10 12:30:00', status: 'Unseen' },
  { id: 502, tracking: '0123456789abcdef0123456789abcdef', id_user: '7002', username: 'bob', department: 'Billing', text: 'Invoice question about last payment', result: 'Checked invoice and replied.', time: '1403/09/09 08:15:00', status: 'Answered' },
]
// Settings/content fixtures (integer row ids, numeric string report channel).
const ADMIN_SETTINGS = {
  miniapp_features: {
    toggle_service: true,
    edit_note: true,
    report_issue: true,
    delete_expired: true,
    change_link: true,
    ticket_status: true,
    channel_check: true,
    usertest: true,
    delete_service: false,
    auto_renew: false,
  },
  feature_switches: {
    statusbot: false,
    role: false,
    notifnew: false,
    usernamebtn: false,
    inlinebtnmain: false,
    modern_buttons: false,
    rich_messages: false,
    keyconfig: false,
    statussupportpv: false,
    btn_status_category: false,
    linkappstatus: false,
    Authenticationphone: false,
    Authenticationiran: false,
    verifystart: false,
    verifybyuser: false,
    bulkbuy: false,
    compycart: false,
    cardprotect: false,
    Debtsettlement: false,
    alert_balance: false,
    changeloc: false,
    statusnamecustom: false,
    statusnamecustomf: false,
    customtime_zero_approval: false,
  },
  cron_features: {
    test: false,
    day: false,
    volume: false,
    remove: false,
    remove_volume: false,
    on_hold: false,
    autoextend: false,
    uptime_node: false,
    uptime_panel: false,
  },
}
const ADMIN_ADVANCED_SETTINGS = {browser:{enabled:false,bot_username:'',oidc_client_id:'123456',oidc_client_secret:{configured:true,hint:'••••cdef'}},runtime:{payg_enabled:false,cleanup_enabled:false,cleanup_days:30,cleanup_notify:true,owner_inactive_days:0,card_protect_content:true,import_sub_enabled:false,import_menu_button:true},security:{allowed_ips:''},gateways:[{gateway:'cart_to_offline',label:'Card to card',enabled:true,min:1000,max:500000,cashback:0}]}
// Phase 3B System tab cron fixture (mirrors admin_cron_status_dto).
const ADMIN_CRON_STATUS = {
  dispatcher: { last_run: 1765000000, running: true, ago_seconds: 30 },
  jobs: [
    { job: 'lottery', title: 'Lottery', schedule: '* * * * *', interval_minutes: 1, last_run: 1765000000, ago_seconds: 30, failed: false, state: 'ok' },
    { job: 'backupbot', title: 'Backup bot', schedule: '0 3 * * *', interval_minutes: 1440, last_run: null, ago_seconds: null, failed: false, state: 'never' },
  ],
  runtime: { php_cli: '8.2', pdo_mysql: true },
  command: null,
  times: { cronvolumere: 5, on_hold_day: 4, removedayc: 0, volumewarn: 2, balance_value_alert: 10000 },
}
const ADMIN_BOT_TEXT_LANGS = [
  { code: 'fa', label: 'Persian' },
  { code: 'en', label: 'English' },
  { code: 'ru', label: 'Russian' },
  { code: 'zh', label: 'Chinese' },
]
const ADMIN_BOT_TEXT_CATALOG = [
  { key: 'users.text_start', label: 'Welcome message', defaults: { fa: 'Default welcome text', en: 'Welcome to the bot', ru: 'Welcome (ru)', zh: 'Welcome (zh)' } },
  { key: 'textbot.sell', label: 'Buy subscription', defaults: { fa: 'Default buy subscription', en: 'Buy subscription', ru: 'Buy (ru)', zh: 'Buy (zh)' } },
  { key: 'textbot.help', label: 'Help button', defaults: { fa: 'Default help', en: 'Help', ru: 'Help (ru)', zh: 'Help (zh)' } },
]
const ADMIN_ARTICLES = [
  { id: 601, name: 'Getting started', category: 'Guides', type_media: 'text', media: '', description: 'How to connect on your first day.' },
  { id: 602, name: 'Router setup', category: 'Guides', type_media: 'photo', media: 'media-602', description: 'Photo walkthrough of the router setup.' },
]
const ADMIN_APP_BUTTONS = [
  { id: 701, name: 'Website', link: 'https://example.com' },
]
const ADMIN_CHANNELS = [
  { remark: 'Main', link: '@main', linkjoin: 'https://t.me/main' },
]
// Phase 3F keyboard editor fixture. `defaults` is deliberately shorter than the
// stored rows so the smoke's reset assertion is exact.
const ADMIN_KEYBOARD = {
  rows: [['text_sell', 'text_extend'], ['text_support']],
  legacy: [],
  catalog: [
    { key: 'text_sell', label: 'Sell' },
    { key: 'text_extend', label: 'Extend' },
    { key: 'text_usertest', label: 'Test account' },
    { key: 'text_wheel_luck', label: 'Wheel' },
    { key: 'text_Purchased_services', label: 'My services' },
    { key: 'accountwallet', label: 'Wallet' },
    { key: 'text_affiliates', label: 'Affiliates' },
    { key: 'text_Tariff_list', label: 'Tariffs' },
    { key: 'text_support', label: 'Support' },
    { key: 'text_help', label: 'Help' },
    { key: 'text_agentpanel', label: 'Agent panel' },
    { key: 'text_requestagent', label: 'Request agent' },
    { key: 'text_importsub', label: 'Import sub' },
  ],
  defaults: [
    ['text_sell', 'text_extend'],
    ['text_usertest'],
  ],
  limits: { max_rows: 13, max_buttons_per_row: 8, max_buttons: 32, max_json_bytes: 4096 },
  valid: true,
  inline_mode: false,
}
// Phase 2C settings + accounts fixtures (seeded PHP state values).
const ADMIN_SHOP_SETTINGS = {
  globalsale: false,
  globalsale_percent: 0,
  discount_code_entry: true,
  extra_volume: false,
  direct_buy: true,
  time_extra: true,
  disorder_report: false,
  general_category: false,
  category_time: false,
  change_service_status: true,
  show_price: false,
  show_config: true,
  refund_button: true,
}
const ADMIN_DEPOSIT_SETTINGS = {
  autoconfirm_cart: false,
  autoconfirm_max: 0,
  autoconfirm_minutes: 1,
  excluded_user_ids: [],
  daily_limit: { f: 0, n: 0, n2: 0, allusers: 0 },
  wallet_limit: { f: 0, n: 0, n2: 0, allusers: 0 },
  balance_min: { f: 20000, n: 20000, n2: 20000, allusers: 20000 },
  balance_max: { f: 1000000, n: 1000000, n2: 1000000, allusers: 1000000 },
}
const ADMIN_ACCOUNTS = [
  { id_admin: '9001', rule: 'administrator', is_self: true },
  { id_admin: '9002', rule: 'Seller', is_self: false },
]
// Phase 2C2 card-to-card fixtures: the API returns masked hints and
// deterministic refs, never the stored card number.
const cardRef = (cardNumber) => createHash('sha256').update(cardNumber).digest('hex')
const cardHint = (cardNumber) => `••••${cardNumber.slice(-4)}`
const ADMIN_CARD_SETTINGS = {
  cards: [
    { ref: cardRef('603700000000'), hint: cardHint('603700000000'), namecard: 'Default Card' },
  ],
  support_username: '@cart',
  support_id: '0',
  offline_pv: false,
  showcard: true,
  card_min: { f: 20000, n: 20000, n2: 20000, allusers: 20000 },
  card_max: 1000000,
}
// Phase 2C3 limits + rewards fixtures (seeded PHP state values).
const ADMIN_TEST_LIMITS = { default_limit: 1 }
const ADMIN_CHANGE_LOCATION_LIMITS = { free: 100, all: 100 }
const ADMIN_REWARDS_SETTINGS = {
  lottery_enabled: false,
  lottery_agent_enabled: false,
  lottery_prize_one: 0,
  lottery_prize_two: 0,
  lottery_prize_three: 0,
  wheel_first_purchase_enabled: true,
  wheel_agent_enabled: false,
  wheel_dice_enabled: false,
  wheel_prize: 0,
  affiliate_commission_enabled: true,
  affiliate_first_buy_enabled: false,
  affiliate_start_gift_enabled: true,
  affiliate_commission_percent: 0,
  affiliate_start_gift_amount: 0,
  affiliate_referral_enabled: false,
  affiliate_referral_threshold: 0,
  affiliate_referral_volume: 0,
  affiliate_referral_time: 0,
  affiliate_banner_media: 'none',
  affiliate_banner_text: 'none',
}
// Phase 2D1 smart messaging + support departments fixtures (integer row ids).
const ADMIN_SMART_RULES = [
  { id: 1, title: 'away (7)', segment: 'away', segment_param: 7, message: 'We miss you {name}', button: 'none', frequency: 'weekly', active: true, last_run: 0, last_count: 0 },
]
const ADMIN_DEPARTMENTS = [{ id: 1, idsupport: '9001', name: 'General' }]
// Phase 2D2 broadcast composer options + limits (mirrors admin_broadcast_meta).
const ADMIN_BROADCAST_META = {
  types: ['sendmessage', 'xdaynotmessage', 'unpinmessage'],
  audiences: ['all', 'customer', 'nonecustomer'],
  agents: ['all', 'f', 'n', 'n2'],
  buttons: ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'],
  panels: [{ code: 'panel-a', name: 'Panel A' }],
  max_message_length: 4096,
  max_days: 3650,
}
// Phase 2D3 mass balance options + target counts (mirrors admin_users_mass_balance_meta).
const ADMIN_MASS_BALANCE_META = {
  agents: ['all', 'f', 'n', 'n2'],
  customer_types: ['all', 'customer', 'notcustomer'],
  counts: {
    all: { all: 2, customer: 1, notcustomer: 1 },
    f: { all: 2, customer: 1, notcustomer: 1 },
    n: { all: 0, customer: 0, notcustomer: 0 },
    n2: { all: 0, customer: 0, notcustomer: 0 },
  },
}
// Phase 2D4 pending subscription import requests (mirrors admin_import_requests).
const IMPORT_REQUESTS = [
  { id: 41, user_id: '7001', username: 'alice', panel_name: 'Panel A', sub_username: 'sub_alpha', sub_url: '', remaining_traffic: '12.5', remaining_days: '20', created_at: 1765000000 },
  { id: 42, user_id: '7002', username: 'bob', panel_name: 'Panel A', sub_username: '', sub_url: 'https://sub.example.com/url-token', remaining_traffic: '', remaining_days: '', created_at: 1765000100 },
]
// Phase 2D4b manualsell inventory (mirrors admin_manual_configs_list).
const MANUAL_CONFIGS = [
  { id: 61, panel_code: 'PNA', name: 'cfg-alpha', product_code: 'prd101', username: '', status: 'active' },
  { id: 62, panel_code: 'PNA', name: 'cfg-beta', product_code: 'prd101', username: 'solduser', status: 'selled' },
]
// Phase 2D5 account transfer: the frozen per-table keys of the moved/count DTOs.
const TRANSFER_TABLES = [
  'payment_report',
  'invoice',
  'support_message',
  'service_other',
  'giftcode_consumed',
  'cancel_service',
  'import_request',
  'wheel_list',
  'balance_log',
  'botsaz',
  'message_rule_sent',
  'user_action_stats',
  'reagent_report',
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
  massBalanceMeta: structuredClone(ADMIN_MASS_BALANCE_META),
  massBalanceApplied: [],
  massBalanceConflictOnce: true,
  transferStateConflictOnce: true,
  transferFailOnce: true,
  transfers: [],
  heldReceiptHeldOnce: true,
  users: [
    { id: '7001', username: 'alice', balance: 125000, agent: 'f', user_status: 'normal', phone: '09121111111', register: 1700000000, affiliatescount: 3, limitchangeloc: 2, limit_usertest: 1, hide_panel: null, cardpayment: true },
    { id: '7002', username: 'bob', balance: 80000, agent: 'f', user_status: 'normal', phone: '09122222222', register: 1710000000, affiliatescount: 0, limitchangeloc: 0, limit_usertest: 0, hide_panel: null, cardpayment: true },
  ],
  services: ADMIN_SERVICES.map((row) => ({ ...row })),
  receipts: [...RECEIPTS.map((row) => ({ ...row })), { ...DELETE_RECEIPT }],
  heldReceipts: HELD_RECEIPTS.map((row) => ({ ...row })),
  refundHeldRequests: [],
  overrideClaims: [],
  channelExemptRequests: [],
  importRequests: IMPORT_REQUESTS.map((row) => ({ ...row })),
  importDecisions: [],
  importFailOnce: true,
  importSubmits: [],
  importEnabled: true,
  manualConfigs: MANUAL_CONFIGS.map((row) => ({ ...row })),
  manualConfigAdds: [],
  manualConfigUpdates: [],
  manualConfigAddFailOnce: true,
  manualOrders: [],
  manualOrderFailOnce: true,
  removeRequests: [
    { id_invoice: '1111aaaa1111aaaa1111aaaa1111aaaa', username: 'reqrefund', id_user: '7001', description: 'please remove my service', status: 'waiting', time: null },
    { id_invoice: '2222bbbb2222bbbb2222bbbb2222bbbb', username: 'reqreject', id_user: '7002', description: 'cancel please', status: 'waiting', time: null },
  ],
  ownUsernames: ['alpha', 'beta', 'gamma'],
  requests: [],
  deleteServiceRequests: [],
  deleteServiceMismatches: [],
  panels: ADMIN_PANELS.map((row) => ({ ...row })),
  panelMethodFailOnce: true,
  panelMethodSets: [],
  panelCredentials: structuredClone(ADMIN_PANEL_CREDENTIALS),
  panelCredentialFailOnce: true,
  panelCredentialSets: [],
  panelInbounds: structuredClone(ADMIN_PANEL_INBOUNDS),
  panelInvoiceRefs: { 'panel-b': 3 },
  panelCreates: [],
  panelUpdates: [],
  panelDeletes: [],
  panelInboundsClears: [],
  panelDeleteOptionsLive: 2,
  panelDeleteOptionsUnreachable: true,
  panelDeleteOptionsCalls: [],
  panelBackupDeletes: [],
  panelMigrateLiveCalls: [],
  panelMigrateFailOnce: true,
  panelMigrateAbortOnce: true,
  panelMigrate: structuredClone(ADMIN_PANEL_MIGRATE),
  panelMigrateRunFailOnce: true,
  panelMigrateBatches: [],
  gatewayCredentials: structuredClone(ADMIN_GATEWAY_CREDENTIALS),
  gatewayCredentialFailOnce: true,
  gatewayCredentialSets: [],
  agentCredentials: structuredClone(ADMIN_AGENT_CREDENTIALS),
  agentCredentialFailOnce: true,
  agentCredentialSets: [],
  agents: structuredClone(ADMIN_AGENTS),
  agentLimits: structuredClone(ADMIN_AGENT_LIMITS),
  agentPrices: structuredClone(ADMIN_AGENT_PRICES),
  agentHidden: { '7001': [], '7002': [] },
  agentRequests: [
    { id: '7001', username: 'alice', time: '1765000000', description: 'I sell a lot for you', status: 'waiting', type: 'None' },
  ],
  globalFloor: 0,
  globalFloorSets: [],
  agentUpdates: [],
  agentLimitSets: [],
  agentRoleSets: [],
  agentRequestDecisions: [],
  exportFailOnce: true,
  exportRequests: [],
  products: ADMIN_PRODUCTS.map((row) => ({ ...row })),
  categories: ADMIN_CATEGORIES.map((row) => ({ ...row })),
  giftcodes: ADMIN_GIFTCODES.map((row) => ({ ...row })),
  discounts: ADMIN_DISCOUNTS.map((row) => ({ ...row })),
  tickets: ADMIN_TICKETS.map((row) => ({ ...row })),
  settings: {
    miniapp_features: { ...ADMIN_SETTINGS.miniapp_features },
    feature_switches: { ...ADMIN_SETTINGS.feature_switches },
    cron_features: { ...ADMIN_SETTINGS.cron_features },
  },
  advancedSettings: structuredClone(ADMIN_ADVANCED_SETTINGS),
  advancedSettingsSetCalls: [],
  botTextOverrides: {},
  keyboard: structuredClone(ADMIN_KEYBOARD),
  keyboardFailOnce: true,
  articles: ADMIN_ARTICLES.map((row) => ({ ...row })),
  appButtons: ADMIN_APP_BUTTONS.map((row) => ({ ...row })),
  channels: ADMIN_CHANNELS.map((row) => ({ ...row })),
  shopSettings: { ...ADMIN_SHOP_SETTINGS },
  depositSettings: structuredClone(ADMIN_DEPOSIT_SETTINGS),
  cardSettings: structuredClone(ADMIN_CARD_SETTINGS),
  testLimits: structuredClone(ADMIN_TEST_LIMITS),
  changeLocationLimits: structuredClone(ADMIN_CHANGE_LOCATION_LIMITS),
  rewardsSettings: structuredClone(ADMIN_REWARDS_SETTINGS),
  smartRules: ADMIN_SMART_RULES.map((row) => ({ ...row })),
  departments: ADMIN_DEPARTMENTS.map((row) => ({ ...row })),
  broadcastQueue: { manual_active: false, manual_type: '', manual_remaining: 0, smart_active: false, smart_rule_id: 0, smart_remaining: 0 },
  broadcastSendConflictOnce: true,
  accounts: ADMIN_ACCOUNTS.map((row) => ({ ...row })),
  accountDeleteConflictOnce: true,
  cardDeleteConflictOnce: true,
  reportChannel: '',
  articleDeleteConflictOnce: true,
  appButtonDeleteConflictOnce: true,
  channelDeleteConflictOnce: true,
  reportChannelFailOnce: true,
  giftcodeDeleteConflictOnce: true,
  cronStatus: structuredClone(ADMIN_CRON_STATUS),
  cronFixes: [],
  cronTimesSets: [],
  cronTimesFailOnce: true,
}

function ok(obj) {
  return { status: true, msg: 'Successful', obj }
}

// Destructive catalog/support mutations stay pending briefly so the smoke can
// observe their confirm buttons disabled while the request is in flight.
const SLOW_ACTIONS = new Set([
  'admin_products_group_price',
  'admin_product_delete',
  'admin_category_delete',
  'admin_giftcodes_delete',
  'admin_discounts_delete',
  'admin_ticket_close',
  'admin_article_delete',
  'admin_app_button_delete',
  'admin_channel_delete',
  'admin_account_delete',
  'admin_card_delete',
  'admin_card_showcard_set',
  'admin_test_limits_set',
  'admin_user_location_limit_reset',
  'admin_smart_rule_run',
  'admin_smart_rule_delete',
  'admin_department_delete',
  'admin_broadcast_send',
  'admin_broadcast_cancel',
  'admin_smart_cancel',
  'admin_users_mass_balance',
  'admin_user_channel_exempt',
  'admin_user_transfer',
  'admin_receipt_delete',
  'admin_import_decide',
  'admin_manual_config_add',
  'admin_manual_config_delete',
  'admin_manual_config_update',
  'admin_manual_order_create',
  'admin_panel_delete',
  'admin_panel_backup_delete',
  'admin_panel_migrate_live',
  'admin_panel_inbounds_clear',
  'admin_panel_username_method_set',
  'admin_panel_credentials_set',
  'admin_panel_migrate_single',
  'admin_panel_migrate_bulk_dry_run',
  'admin_panel_migrate_bulk_run',
  'admin_panel_migrate_bulk_retry',
  'admin_gateway_credentials_set',
  'admin_agent_credentials_set',
  'admin_export_create',
  'admin_cron_fix',
  'admin_cron_times_set',
])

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

function nextId(items) {
  return items.reduce((max, item) => Math.max(max, Number(item.id) || 0), 0) + 1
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

function isHttpUrl(value) {
  try {
    const parsed = new URL(String(value))
    return parsed.protocol === 'http:' || parsed.protocol === 'https:'
  } catch {
    return false
  }
}

function botTextDefault(lang, key) {
  const item = ADMIN_BOT_TEXT_CATALOG.find((entry) => entry.key === key)
  return item?.defaults?.[lang] ?? ''
}

function botTextOverride(lang, key) {
  const [section, field] = key.split('.')
  const value = state.botTextOverrides?.[lang]?.[section]?.[field]
  return typeof value === 'string' ? value : null
}

/** Deep copy of the deposit settings DTO (mirrors mini_admin_deposit_settings_dto). */
function depositSettingsDto() {
  const { excluded_user_ids, daily_limit, wallet_limit, balance_min, balance_max } =
    state.depositSettings
  return {
    ...state.depositSettings,
    excluded_user_ids: [...excluded_user_ids],
    daily_limit: { ...daily_limit },
    wallet_limit: { ...wallet_limit },
    balance_min: { ...balance_min },
    balance_max: { ...balance_max },
  }
}

/** Shallow copy of the card settings DTO (mirrors mini_admin_card_settings_dto). */
function cardSettingsDto() {
  return {
    ...state.cardSettings,
    cards: state.cardSettings.cards.map((card) => ({ ...card })),
    card_min: { ...state.cardSettings.card_min },
  }
}

/** Detail DTO of one mock panel row (§D names, masked credentials, read-only prices). */
function panelDetailDto(panel) {
  return {
    ...panel,
    display_order: Number(panel.display_order ?? panel.id),
    sublink: String(panel.sublink ?? 'onsublink'),
    config: String(panel.config ?? 'offconfig'),
    conecton: String(panel.conecton ?? 'offconecton'),
    TestAccount: String(panel.TestAccount ?? 'ONTestAccount'),
    limit_panel: String(panel.limit_panel ?? 'unlimited'),
    Methodextend: String(panel.Methodextend ?? 'resetVolumeTime'),
    status_extend: String(panel.status_extend ?? 'on_extend'),
    subvip: String(panel.subvip ?? 'offsubvip'),
    changeloc: String(panel.changeloc ?? 'offchangeloc'),
    version_panel: String(panel.version_panel ?? '0'),
    on_hold_test: String(panel.on_hold_test ?? '1'),
    import_sub_status: String(panel.import_sub_status ?? 'onimportsub'),
    extravol_status: String(panel.extravol_status ?? 'offextravol'),
    extratime_status: String(panel.extratime_status ?? 'offextratime'),
    time_usertest: String(panel.time_usertest ?? '1'),
    val_usertest: String(panel.val_usertest ?? '100'),
    inboundstatus: String(panel.inboundstatus ?? 'offinbounddisable'),
    linksubx_configured: true,
    credentials: state.panelCredentials[panel.name]?.fields ?? {},
    prices: {
      priceextravolume: 4000,
      priceextratime: 4000,
      pricecustomvolume: 4000,
      pricecustomtime: 4000,
      mainvolume: 1,
      maxvolume: 1000,
      maintime: 1,
      maxtime: 1000,
      customvolume: 0,
    },
    inbounds: { stored_count: (state.panelInbounds[panel.name]?.stored ?? []).length },
    proxies_configured: false,
  }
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
    case 'import_options':
      return ok({ enabled: state.importEnabled, panels: state.importEnabled ? ['panel-1'] : [] })
    case 'import_submit': {
      state.importSubmits.push({ ...params })
      return ok({ state: 'pending' })
    }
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
      const status = String(params.status ?? '')
      const agent = String(params.agent ?? '')
      const customer = String(params.customer ?? '')
      const minBalance = params.min_balance === undefined ? null : Number(params.min_balance)
      const maxBalance = params.max_balance === undefined ? null : Number(params.max_balance)
      const hasInvoice = (id) => state.services.some((svc) => svc.id_user === id)
      const rows = state.users.filter(
        (user) =>
          (!q || user.username.toLowerCase().includes(q) || user.id.includes(q)) &&
          (!params.phone || user.phone === String(params.phone)) &&
          (!params.uuid || user.id === String(params.uuid)) &&
          (!status || user.user_status === status) &&
          (!agent || user.agent === agent) &&
          (!customer || (customer === 'customer' ? hasInvoice(user.id) : !hasInvoice(user.id))) &&
          (minBalance === null || user.balance >= minBalance) &&
          (maxBalance === null || user.balance <= maxBalance),
      )
      return pageOf(rows.map(({ affiliatescount, limitchangeloc, limit_usertest, hide_panel, cardpayment, ...summary }) => summary), params)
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
    case 'admin_receipt_media':
      return { __binary: 'image/png', base64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' }
    case 'admin_remove_requests':
      return pageOf(state.removeRequests, params)
    case 'admin_users_mass_balance_meta':
      return ok(structuredClone(state.massBalanceMeta))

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
    case 'admin_user_channel_exempt':
      state.channelExemptRequests.push(String(params.target_user_id))
      return ok({ joinchannel: 'active', changed: true })
    case 'admin_user_transfer_preview': {
      const fromUser = state.users.find((item) => item.id === String(params.from_user_id))
      const toUser = state.users.find((item) => item.id === String(params.to_user_id))
      if (!fromUser || !toUser) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      const account = (user) => {
        const services = state.services.filter((svc) => svc.id_user === user.id)
        return {
          id: user.id,
          username: user.username,
          balance: user.balance,
          agent: user.agent,
          user_status: user.user_status,
          register: user.register,
          affiliatescount: user.affiliatescount,
          invoices: services.length,
          active_invoices: services.filter((svc) => svc.status === 'active').length,
          panels: [...new Set(services.map((svc) => svc.location))],
          botsaz: false,
        }
      }
      const from = account(fromUser)
      const to = account(toUser)
      const blockers = from.id === to.id ? ['same_user'] : []
      const counts = Object.fromEntries(TRANSFER_TABLES.map((table) => [table, { from: 0, to: 0 }]))
      counts.invoice = { from: 1, to: 0 }
      counts.payment_report = { from: 2, to: 1 }
      return ok({
        from,
        to,
        counts,
        blockers,
        warnings: [],
        plan: 'a'.repeat(64),
        can_transfer: blockers.length === 0,
      })
    }
    case 'admin_user_transfer': {
      if (state.transferStateConflictOnce) {
        state.transferStateConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'state_changed', obj: [] } }
      }
      if (params.expected_plan !== 'a'.repeat(64)) {
        return { __httpStatus: 409, body: { status: false, msg: 'state_changed', obj: [] } }
      }
      if (params.confirm_user_id !== params.from_user_id) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.transferFailOnce) {
        state.transferFailOnce = false
        return { __httpStatus: 500, body: { status: false, msg: 'error', obj: [] } }
      }
      const fromUser = state.users.find((item) => item.id === String(params.from_user_id))
      const toUser = state.users.find((item) => item.id === String(params.to_user_id))
      if (!fromUser || !toUser) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      const balanceMoved = Number(fromUser.balance) || 0
      toUser.balance += balanceMoved
      state.users = state.users.filter((item) => item.id !== fromUser.id)
      state.transfers.push({ from: fromUser.id, to: toUser.id, payload: params })
      const moved = Object.fromEntries(TRANSFER_TABLES.map((table) => [table, table === 'invoice' ? 1 : 0]))
      return ok({
        from_user_id: fromUser.id,
        to_user_id: toUser.id,
        balance_moved: balanceMoved,
        balance_after: toUser.balance,
        moved,
      })
    }
    case 'admin_users_mass_balance': {
      if (state.massBalanceConflictOnce) {
        state.massBalanceConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'conflict', obj: [] } }
      }
      const agent = String(params.agent)
      const customerType = String(params.customer_type)
      const amount = Number(params.amount) || 0
      const targets = state.users.filter((user) => agent === 'all' || user.agent === agent)
      state.massBalanceApplied.push({ amount, agent, customer_type: customerType, notify: params.notify === true, targets: targets.map((user) => user.id) })
      targets.forEach((user) => { user.balance += amount })
      return ok({ affected: targets.length, amount, agent, customer_type: customerType, notified: params.notify === true })
    }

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
    case 'admin_receipt_delete': {
      state.receipts = state.receipts.filter((item) => item.id_order !== String(params.receipt_id))
      return ok({ receipt_id: String(params.receipt_id), deleted: true })
    }

    // --- admin subscription import approvals -------------------------------
    case 'admin_import_requests':
      return ok({ items: state.importRequests.map((row) => ({ ...row })), count: state.importRequests.length })
    case 'admin_import_decide': {
      const importId = Number(params.import_id) || 0
      if (state.importFailOnce) {
        state.importFailOnce = false
        return { __httpStatus: 500, body: { status: false, msg: 'error', obj: [] } }
      }
      const row = state.importRequests.find((item) => item.id === importId)
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      state.importRequests = state.importRequests.filter((item) => item.id !== importId)
      const status = params.decision === 'approve' ? 'approved' : 'denied'
      state.importDecisions.push({ import_id: importId, decision: String(params.decision), status, idempotency_key: params.idempotency_key })
      return ok({ import_id: importId, decision: String(params.decision), status })
    }

    // --- admin manual configs inventory -------------------------------------
    case 'admin_manual_configs_list': {
      const panelName = String(params.panel_name ?? '')
      if (!panelName) {
        return ok({ panels: state.panels, panel_name: '', items: [], products: [], total: 0, page: 1, pages: 0 })
      }
      const panel = state.panels.find((item) => item.name === panelName)
      if (!panel) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const rows = state.manualConfigs.filter((row) => row.panel_code === panel.code)
      const items = rows.map(({ id, name, product_code, username, status }) => ({ id, name, product_code, status, sold: username !== '' || status === 'selled' }))
      const products = state.products
        .filter((product) => product.location === panelName || product.location === '/all')
        .map((product) => ({ code: product.code, name: product.name }))
      return ok({ panels: state.panels, panel_name: panelName, items, products, total: items.length, page: 1, pages: items.length ? 1 : 0 })
    }
    case 'admin_manual_config_add': {
      if (state.manualConfigAddFailOnce) {
        state.manualConfigAddFailOnce = false
        return { __httpStatus: 500, body: { status: false, msg: 'error', obj: [] } }
      }
      const panel = state.panels.find((item) => item.name === String(params.panel_name))
      if (!panel) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const records = String(params.configs ?? '')
        .split('\n')
        .filter((line) => line.startsWith('#'))
        .map((line) => line.slice(1).trim())
      let nextId = Math.max(0, ...state.manualConfigs.map((row) => row.id)) + 1
      for (const name of records) {
        state.manualConfigs.unshift({ id: nextId++, panel_code: panel.code, name, product_code: String(params.product_code), username: '', status: 'active' })
      }
      state.manualConfigAdds.push({ panel_name: String(params.panel_name), product_code: String(params.product_code), inserted: records.length, idempotency_key: params.idempotency_key })
      return ok({ inserted: records.length })
    }
    case 'admin_manual_config_delete': {
      const configId = Number(params.config_id) || 0
      const row = state.manualConfigs.find((item) => item.id === configId)
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (row.username || row.status === 'selled') return { __httpStatus: 409, body: { status: false, msg: 'conflict', obj: [] } }
      state.manualConfigs = state.manualConfigs.filter((item) => item.id !== configId)
      return ok({ deleted: true })
    }
    case 'admin_manual_config_update': {
      const configId = Number(params.config_id) || 0
      const row = state.manualConfigs.find((item) => item.id === configId)
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (row.username || row.status === 'selled') return { __httpStatus: 409, body: { status: false, msg: 'conflict', obj: [] } }
      state.manualConfigUpdates.push({ config_id: configId, content: String(params.content), idempotency_key: params.idempotency_key })
      return ok({ updated: true })
    }

    // --- admin manual order -------------------------------------------------
    case 'admin_manual_order_meta': {
      const targetUserId = String(params.target_user_id ?? '')
      const user = targetUserId ? state.users.find((row) => row.id === targetUserId) : null
      if (targetUserId && !user) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const panelName = String(params.panel_name ?? '')
      const panels = state.panels.map((panel) => ({ ...panel, type: panel.type ?? 'marzban' }))
      const products = panelName
        ? state.products
            .filter((product) => product.location === panelName || product.location === '/all')
            .map(({ id, code, name, price, volume, service_time }) => ({ id, code, name, price, volume, service_time }))
        : []
      const product = products.find((row) => row.id === (Number(params.product_id) || 0))
      const price = user && product ? product.price : null
      return ok({
        user: user ? { id: user.id, username: user.username, balance: user.balance } : null,
        panels,
        panel_name: panelName,
        products,
        price,
        can_pay: price === null ? null : user.balance >= price,
      })
    }
    case 'admin_manual_order_create': {
      const user = state.users.find((row) => row.id === String(params.target_user_id))
      if (!user) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const panel = state.panels.find((row) => row.name === String(params.panel_name))
      if (!panel) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const product = state.products.find((row) => row.id === Number(params.product_id))
      if (!product) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (Number(params.expected_price) !== product.price) return { __httpStatus: 409, body: { status: false, msg: 'price_changed', obj: [] } }
      const username = String(params.username ?? '')
      if (username === 'dupsvc') return { __httpStatus: 409, body: { status: false, msg: 'username_exists', obj: [] } }
      if (state.manualOrderFailOnce) {
        state.manualOrderFailOnce = false
        return { __httpStatus: 500, body: { status: false, msg: 'error', obj: [] } }
      }
      const mode = String(params.mode)
      if (mode === 'pay' && user.balance < product.price) return { __httpStatus: 422, body: { status: false, msg: 'insufficient_balance', obj: [] } }
      const charged = mode === 'pay' ? product.price : 0
      user.balance -= charged
      state.manualOrders.push({ username, target_user_id: user.id, panel_name: panel.name, product_id: product.id, mode, expected_price: Number(params.expected_price), charged, idempotency_key: params.idempotency_key })
      return ok({ username, mode, price: product.price, charged, balance_after: user.balance })
    }

    // --- admin catalog products ---------------------------------------------
    case 'admin_products_list': {
      const q = String(params.q ?? '').toLowerCase()
      const category = String(params.category ?? '')
      const panelName = String(params.panel_name ?? '')
      const agent = String(params.agent ?? '')
      if (agent && !['f', 'n', 'n2'].includes(agent)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const rows = state.products
        .filter(
          (product) =>
            (!q ||
              product.name.toLowerCase().includes(q) ||
              product.code.toLowerCase().includes(q)) &&
            (!category || product.category === category) &&
            (!panelName || product.location === panelName) &&
            (!agent || product.agent === agent),
        )
        .sort((a, b) => a.display_order - b.display_order || a.id - b.id)
      return ok({ ...pageOf(rows, params).obj, panels: state.panels, categories: state.categories })
    }
    case 'admin_product_detail': {
      const product = state.products.find((item) => item.id === Number(params.product_id))
      if (!product) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok({ product: { ...product }, count_invoice: 0, sum_invoice: 0 })
    }
    case 'admin_product_create': {
      const name = String(params.name ?? '').trim()
      if (!name) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (state.products.some((product) => product.name === name)) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      const location = String(params.location ?? '').trim()
      if (
        !location ||
        (location !== '/all' && !state.panels.some((panel) => panel.name === location))
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const agent =
        params.agent === undefined || params.agent === '' ? 'f' : String(params.agent)
      if (!['f', 'n', 'n2'].includes(agent)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const price = Number(params.price ?? 0)
      const volume = Number(params.volume ?? 0)
      const serviceTime = Number(params.service_time ?? 0)
      if (
        !Number.isFinite(price) ||
        !Number.isFinite(volume) ||
        !Number.isFinite(serviceTime) ||
        price < 0 ||
        volume < 0 ||
        serviceTime < 0
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const category = String(params.category ?? '').trim()
      if (category && !state.categories.some((item) => item.remark === category)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const id = nextId(state.products)
      state.products.push({
        id,
        code: `prd${id}`,
        name,
        price,
        volume,
        service_time: serviceTime,
        location,
        agent,
        note: String(params.note ?? ''),
        data_limit_reset: String(params.data_limit_reset ?? 'no_reset'),
        category: category || null,
        status: 'active',
        one_buy: false,
        limit_ip: 0,
        display_order: id,
      })
      return ok({ id })
    }
    case 'admin_product_update': {
      const productId = Number(params.product_id)
      if (!Number.isInteger(productId) || productId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const product = state.products.find((item) => item.id === productId)
      if (!product) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const updates = {}
      const changed = []
      if (Object.prototype.hasOwnProperty.call(params, 'name')) {
        const name = String(params.name ?? '').trim()
        if (!name || name.length > 150) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        if (state.products.some((item) => item.id !== productId && item.name === name)) {
          return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
        }
        updates.name = name
        changed.push('name')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'price')) {
        const price = Number(params.price)
        if (!Number.isFinite(price) || price < 0) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.price = price
        changed.push('price')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'volume')) {
        const volume = Number(params.volume)
        if (!Number.isFinite(volume) || volume < 0) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.volume = volume
        changed.push('volume')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'service_time')) {
        const serviceTime = Number(params.service_time)
        if (!Number.isFinite(serviceTime) || serviceTime < 0) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.service_time = serviceTime
        changed.push('service_time')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'location')) {
        const location = String(params.location ?? '').trim()
        if (
          !location ||
          (location !== '/all' && !state.panels.some((panel) => panel.name === location))
        ) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.location = location
        changed.push('location')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'agent')) {
        let agent = String(params.agent ?? '').trim()
        if (agent === '') agent = 'f'
        if (!['f', 'n', 'n2'].includes(agent)) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.agent = agent
        changed.push('agent')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'note')) {
        const note = String(params.note ?? '').trim()
        if (note.length > 2000) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.note = note
        changed.push('note')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'data_limit_reset')) {
        let dataLimitReset = String(params.data_limit_reset ?? '').trim()
        if (dataLimitReset === '') dataLimitReset = 'no_reset'
        if (dataLimitReset.length > 100) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.data_limit_reset = dataLimitReset
        changed.push('data_limit_reset')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'category')) {
        const category = String(params.category ?? '').trim()
        if (category && !state.categories.some((item) => item.remark === category)) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.category = category || null
        changed.push('category')
      }
      if (Object.prototype.hasOwnProperty.call(params, 'limit_ip')) {
        const limitIp = Number(params.limit_ip)
        if (!Number.isFinite(limitIp) || limitIp < 0) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        updates.limit_ip = limitIp
        changed.push('limit_ip')
      }
      if (changed.length === 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      Object.assign(product, updates)
      return ok({ changed })
    }
    case 'admin_product_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const productId = Number(params.product_id)
      if (!Number.isInteger(productId) || productId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const index = state.products.findIndex((item) => item.id === productId)
      if (index === -1) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const product = state.products[index]
      if (state.discounts.some((discount) => discount.product_code === product.code)) {
        return {
          __httpStatus: 409,
          body: { status: false, msg: 'product_in_use', obj: [] },
        }
      }
      state.products.splice(index, 1)
      return ok({ deleted: true })
    }
    case 'admin_product_toggle': {
      const product = state.products.find((item) => item.id === Number(params.product_id))
      if (!product) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (params.field !== 'sale' && params.field !== 'first_purchase') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const enabled = params.enabled === true
      let value
      if (params.field === 'sale') {
        value = enabled ? 'active' : 'disable'
        product.status = value
      } else {
        value = enabled ? '1' : '0'
        product.one_buy = enabled
      }
      return ok({ field: params.field, value })
    }
    case 'admin_products_group_price': {
      const panelName = String(params.panel_name ?? '')
      if (!state.panels.some((panel) => panel.name === panelName)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const agent = String(params.agent ?? '')
      if (!['f', 'n', 'n2'].includes(agent)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const direction = String(params.direction ?? '')
      if (direction !== 'increase' && direction !== 'decrease') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const mode =
        params.mode === undefined || params.mode === '' ? 'static' : String(params.mode)
      if (mode !== 'static' && mode !== 'percent') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (direction === 'decrease' && mode === 'percent') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const amount = Number(params.amount)
      if (!Number.isFinite(amount) || amount <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const affected = state.products.filter(
        (product) => product.location === panelName && product.agent === agent,
      )
      if (affected.length === 0) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      for (const product of affected) {
        if (mode === 'percent') {
          product.price = Math.round((product.price * (100 + amount)) / 100)
        } else if (direction === 'increase') {
          product.price = Math.round(product.price + amount)
        } else {
          product.price = Math.round(product.price - amount)
        }
      }
      return ok({ affected: affected.length })
    }

    // --- admin catalog categories -------------------------------------------
    case 'admin_categories_list': {
      const q = String(params.q ?? '').toLowerCase()
      const rows = state.categories
        .filter((category) => !q || category.remark.toLowerCase().includes(q))
        .sort((a, b) => a.display_order - b.display_order || a.id - b.id)
      return pageOf(rows, params)
    }
    case 'admin_category_create': {
      const remark = String(params.remark ?? '').trim()
      if (!remark) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (state.categories.some((category) => category.remark === remark)) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      const id = nextId(state.categories)
      state.categories.push({ id, remark, display_order: id })
      return ok({ id })
    }
    case 'admin_category_update': {
      const categoryId = Number(params.category_id)
      const category = state.categories.find((item) => item.id === categoryId)
      if (!category) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const remark = String(params.remark ?? '').trim()
      if (!remark) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (
        state.categories.some((item) => item.id !== categoryId && item.remark === remark)
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      const oldRemark = category.remark
      category.remark = remark
      for (const product of state.products) {
        if (product.category === oldRemark) product.category = remark
      }
      return ok({ remark })
    }
    case 'admin_category_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const categoryId = Number(params.category_id)
      const index = state.categories.findIndex((item) => item.id === categoryId)
      if (index === -1) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const remark = state.categories[index].remark
      if (state.products.some((product) => product.category === remark)) {
        return {
          __httpStatus: 409,
          body: { status: false, msg: 'category_in_use', obj: [] },
        }
      }
      state.categories.splice(index, 1)
      return ok({ deleted: true })
    }

    // --- admin catalog gift codes -------------------------------------------
    case 'admin_giftcodes_list': {
      const q = String(params.q ?? '').toLowerCase()
      const rows = state.giftcodes
        .filter((giftcode) => !q || giftcode.code.toLowerCase().includes(q))
        .sort((a, b) => a.id - b.id)
      return pageOf(rows, params)
    }
    case 'admin_giftcodes_detail': {
      const giftcode = state.giftcodes.find((item) => item.id === Number(params.giftcode_id))
      if (!giftcode) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok({ ...giftcode })
    }
    case 'admin_giftcodes_create': {
      const code = String(params.code ?? '').trim()
      if (!/^[A-Za-z0-9]{1,64}$/.test(code)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (
        state.giftcodes.some((giftcode) => giftcode.code === code) ||
        state.discounts.some((discount) => discount.code === code)
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'code_exists', obj: [] } }
      }
      const price = Number(params.price ?? 0)
      const limitUse = Number(params.limit_use ?? 0)
      if (!Number.isFinite(price) || !Number.isFinite(limitUse) || price < 0 || limitUse < 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const id = nextId(state.giftcodes)
      state.giftcodes.push({ id, code, price, limit_use: limitUse, limit_used: 0 })
      return ok({ id })
    }
    case 'admin_giftcodes_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      if (state.giftcodeDeleteConflictOnce) {
        state.giftcodeDeleteConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'conflict', obj: [] } }
      }
      const giftcodeId = Number(params.giftcode_id)
      const index = state.giftcodes.findIndex((item) => item.id === giftcodeId)
      if (index === -1) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      state.giftcodes.splice(index, 1)
      return ok({ deleted: true })
    }

    // --- admin catalog discounts --------------------------------------------
    case 'admin_discounts_list': {
      const q = String(params.q ?? '').toLowerCase()
      const rows = state.discounts
        .filter((discount) => !q || discount.code.toLowerCase().includes(q))
        .sort((a, b) => a.id - b.id)
      return ok({
        ...pageOf(rows, params).obj,
        products: state.products.map((product) => ({ code: product.code, name: product.name })),
        panels: state.panels,
      })
    }
    case 'admin_discounts_detail': {
      const discount = state.discounts.find((item) => item.id === Number(params.discount_id))
      if (!discount) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok({ ...discount })
    }
    case 'admin_discounts_create': {
      const code = String(params.code ?? '').trim()
      if (!/^[A-Za-z0-9]{1,64}$/.test(code)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (
        state.discounts.some((discount) => discount.code === code) ||
        state.giftcodes.some((giftcode) => giftcode.code === code)
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'code_exists', obj: [] } }
      }
      const percent = Number(params.percent)
      if (!Number.isInteger(percent) || percent < 1 || percent > 100) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const limit = Number(params.limit_use ?? 0)
      if (!Number.isFinite(limit) || limit < 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const agent =
        params.agent === undefined || params.agent === '' ? 'allusers' : String(params.agent)
      if (!['f', 'n', 'n2', 'allusers'].includes(agent)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const useFirst =
        params.use_first === undefined || params.use_first === '' ? '0' : String(params.use_first)
      if (useFirst !== '0' && useFirst !== '1') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const useUser = Number(params.use_user ?? 0)
      if (!Number.isFinite(useUser) || useUser < 0 || (limit > 0 && useUser > limit)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const productCode =
        params.product_code === undefined || params.product_code === ''
          ? 'all'
          : String(params.product_code)
      if (productCode !== 'all' && !state.products.some((item) => item.code === productCode)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const panelCode =
        params.panel_code === undefined || params.panel_code === ''
          ? '/all'
          : String(params.panel_code)
      if (panelCode !== '/all' && !state.panels.some((item) => item.code === panelCode)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const hours = Number(params.hours ?? 0)
      if (!Number.isFinite(hours) || hours < 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const type =
        params.type === undefined || params.type === '' ? 'all' : String(params.type)
      if (!['buy', 'extend', 'all'].includes(type)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const product =
        productCode === 'all'
          ? null
          : state.products.find((item) => item.code === productCode)
      const panel =
        panelCode === '/all' ? null : state.panels.find((item) => item.code === panelCode)
      const id = nextId(state.discounts)
      state.discounts.push({
        id,
        code,
        percent,
        limit,
        used: 0,
        agent,
        use_first: useFirst,
        use_user: String(useUser),
        product_code: productCode,
        product_name: product ? product.name : null,
        panel_code: panelCode,
        panel_name: panel ? panel.name : null,
        time: hours === 0 ? '0' : String(1765000000 + hours * 3600),
        type,
      })
      return ok({ id })
    }
    case 'admin_discounts_update': {
      const discountId = Number(params.discount_id)
      if (!Number.isInteger(discountId) || discountId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const discount = state.discounts.find((item) => item.id === discountId)
      if (!discount) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const hasHours = Object.prototype.hasOwnProperty.call(params, 'hours')
      const hasLimitUse = Object.prototype.hasOwnProperty.call(params, 'limit_use')
      if (!hasHours && !hasLimitUse) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const changed = []
      let hours = 0
      if (hasHours) {
        hours = Number(params.hours)
        if (!Number.isFinite(hours) || hours < 0) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        changed.push('hours')
      }
      let limit = discount.limit
      if (hasLimitUse) {
        limit = Number(params.limit_use)
        if (!Number.isFinite(limit) || limit < 0) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        changed.push('limit_use')
      }
      if (hasHours) {
        discount.time = hours === 0 ? '0' : String(1765000000 + hours * 3600)
      }
      if (hasLimitUse) discount.limit = limit
      return ok({ changed })
    }
    case 'admin_discounts_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const discountId = Number(params.discount_id)
      const index = state.discounts.findIndex((item) => item.id === discountId)
      if (index === -1) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      state.discounts.splice(index, 1)
      return ok({ deleted: true })
    }

    // --- admin support tickets ----------------------------------------------
    case 'admin_tickets_list': {
      const q = String(params.q ?? '').trim().toLowerCase()
      const statusRaw = String(params.status ?? '')
      const status = ['Unseen', 'Answered', 'Pending', 'Customerresponse', 'close'].includes(
        statusRaw,
      )
        ? statusRaw
        : ''
      const rows = state.tickets
        .filter(
          (ticket) =>
            (!q ||
              ticket.tracking.toLowerCase().includes(q) ||
              ticket.id_user.toLowerCase().includes(q) ||
              ticket.username.toLowerCase().includes(q) ||
              ticket.text.toLowerCase().includes(q)) &&
            (!status || ticket.status === status),
        )
        .sort((a, b) => b.time.localeCompare(a.time))
      return pageOf(rows, params)
    }
    case 'admin_ticket_detail': {
      const ticket = state.tickets.find((item) => item.tracking === String(params.tracking ?? ''))
      if (!ticket) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok({ ...ticket })
    }
    case 'admin_ticket_reply': {
      const tracking = String(params.tracking ?? '').trim()
      const text = String(params.text ?? '').trim()
      if (!tracking || !text || text.length > 4096) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const ticket = state.tickets.find((item) => item.tracking === tracking)
      if (!ticket) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (ticket.status === 'Answered') {
        return { __httpStatus: 409, body: { status: false, msg: 'already_answered', obj: [] } }
      }
      if (ticket.status === 'close') {
        return { __httpStatus: 409, body: { status: false, msg: 'ticket_closed', obj: [] } }
      }
      ticket.status = 'Answered'
      ticket.result = text
      ticket.time = '1403/10/01 09:00:00'
      return ok({ tracking, status: 'Answered' })
    }
    case 'admin_ticket_close': {
      const tracking = String(params.tracking ?? '').trim()
      if (!tracking) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const ticket = state.tickets.find((item) => item.tracking === tracking)
      if (!ticket) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      ticket.status = 'close'
      return ok({ tracking, status: 'close' })
    }

    // --- admin settings & content -------------------------------------------
    case 'admin_settings_get':
      return ok({
        miniapp_features: { ...state.settings.miniapp_features },
        feature_switches: { ...state.settings.feature_switches },
        cron_features: { ...state.settings.cron_features },
      })
    case 'admin_settings_set': {
      const group = String(params.group ?? '').trim()
      const key = String(params.key ?? '').trim()
      const field =
        group === 'miniapp_features'
          ? 'miniapp_features'
          : group === 'feature_switch'
            ? 'feature_switches'
            : group === 'cron_feature'
              ? 'cron_features'
              : ''
      if (!field || !Object.prototype.hasOwnProperty.call(state.settings[field], key)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (
        !Object.prototype.hasOwnProperty.call(params, 'enabled') ||
        typeof params.enabled !== 'boolean'
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      state.settings[field][key] = params.enabled
      return ok({ group, key, enabled: params.enabled })
    }
    case 'admin_advanced_settings_get':
      return ok(structuredClone(state.advancedSettings))
    case 'admin_advanced_settings_set': {
      const group = String(params.group)
      state.advancedSettingsSetCalls.push({ ...params })
      if (group === 'browser') {
        if (typeof params.enabled === 'boolean') state.advancedSettings.browser.enabled = params.enabled
        if (typeof params.bot_username === 'string') state.advancedSettings.browser.bot_username = params.bot_username
        if (params.clear_oidc_client_secret === true) {
          state.advancedSettings.browser.oidc_client_secret = { configured: false, hint: '' }
        }
      } else if (group === 'runtime') {
        for (const key of ['payg_enabled', 'cleanup_enabled', 'cleanup_notify', 'card_protect_content', 'import_sub_enabled']) {
          if (typeof params[key] === 'boolean') state.advancedSettings.runtime[key] = params[key]
        }
        for (const key of ['cleanup_days', 'owner_inactive_days']) {
          if (typeof params[key] === 'number') state.advancedSettings.runtime[key] = params[key]
        }
        if (params.global_floor !== undefined) {
          const floor = Number(params.global_floor)
          if (!Number.isSafeInteger(floor) || floor < 0) {
            return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
          }
          state.globalFloor = floor
          state.globalFloorSets.push(floor)
        }
      } else if (group === 'security_password') {
        // Recorded above; the password itself is never stored or echoed.
        return ok({ group, changed: ['new_password'] })
      } else if (group === 'security_ips') {
        const allowedIps = String(params.allowed_ips ?? '')
        if (allowedIps === '203.0.113.9') {
          return {
            __httpStatus: 422,
            body: {
              status: false,
              msg: 'would_lock_out',
              obj: { current_ip: '198.51.100.7' },
            },
          }
        }
        state.advancedSettings.security.allowed_ips = allowedIps
      } else if (group === 'gateway') {
        const gateway = state.advancedSettings.gateways.find(
          (entry) => entry.gateway === params.gateway,
        )
        if (gateway) {
          if (typeof params.enabled === 'boolean') gateway.enabled = params.enabled
          for (const key of ['min', 'max', 'cashback']) {
            if (typeof params[key] === 'number') gateway[key] = params[key]
          }
        }
      }
      // The real endpoint rewrites the keyboard only when the menu button is
      // missing; mirror that so the restore toast is asserted on the repair path.
      const keyboardUpdated =
        group === 'runtime' &&
        params.import_sub_enabled === true &&
        state.advancedSettings.runtime.import_menu_button === false
      if (keyboardUpdated) state.advancedSettings.runtime.import_menu_button = true
      return ok({ group, changed: Object.keys(params).filter((key) => key !== 'group'), ...(keyboardUpdated ? { keyboard_updated: true } : {}) })
    }
    case 'admin_bot_texts_get': {
      const lang = String(params.lang ?? '').trim() || 'fa'
      if (!ADMIN_BOT_TEXT_LANGS.some((entry) => entry.code === lang)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const q = String(params.q ?? '').trim().toLowerCase()
      const items = ADMIN_BOT_TEXT_CATALOG.map((entry) => {
        const fallback = botTextDefault(lang, entry.key)
        const override = botTextOverride(lang, entry.key)
        const value = override ?? fallback
        return {
          key: entry.key,
          label: entry.label,
          default: fallback,
          value,
          overridden: override !== null,
        }
      }).filter(
        (item) =>
          !q ||
          `${item.key}\n${item.label}\n${item.default}\n${item.value}`.toLowerCase().includes(q),
      )
      return ok({ lang, langs: ADMIN_BOT_TEXT_LANGS, items })
    }
    case 'admin_bot_texts_set': {
      const lang = String(params.lang ?? '').trim()
      if (!ADMIN_BOT_TEXT_LANGS.some((entry) => entry.code === lang)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const key = String(params.key ?? '').trim()
      if (!ADMIN_BOT_TEXT_CATALOG.some((entry) => entry.key === key)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const text = String(params.text ?? '').trim()
      if (!text || text.length > 4096) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const reset = text === '0'
      const [section, field] = key.split('.')
      if (!state.botTextOverrides[lang]) state.botTextOverrides[lang] = {}
      if (!state.botTextOverrides[lang][section]) state.botTextOverrides[lang][section] = {}
      if (reset) {
        delete state.botTextOverrides[lang][section][field]
        if (Object.keys(state.botTextOverrides[lang][section]).length === 0) {
          delete state.botTextOverrides[lang][section]
        }
        if (Object.keys(state.botTextOverrides[lang]).length === 0) {
          delete state.botTextOverrides[lang]
        }
      } else {
        state.botTextOverrides[lang][section][field] = text
      }
      const fallback = botTextDefault(lang, key)
      return ok({
        lang,
        key,
        overridden: !reset,
        value: reset ? fallback : text,
      })
    }
    case 'admin_keyboard_get':
      return ok(structuredClone(state.keyboard))
    case 'admin_keyboard_set': {
      const rows = params.keyboard
      if (!Array.isArray(rows) || rows.length === 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const lang = String(params.lang ?? '')
      const limits = state.keyboard.limits
      const catalog = new Set(state.keyboard.catalog.map((item) => item.key))
      const flat = rows.flat()
      if (
        lang === '' ||
        rows.length > limits.max_rows ||
        rows.some(
          (row) =>
            !Array.isArray(row) ||
            row.length === 0 ||
            row.length > limits.max_buttons_per_row ||
            row.some((key) => typeof key !== 'string' || !catalog.has(key)),
        ) ||
        flat.length > limits.max_buttons ||
        new Set(flat).size !== flat.length ||
        Buffer.byteLength(JSON.stringify(rows), 'utf8') > limits.max_json_bytes
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.keyboardFailOnce) {
        state.keyboardFailOnce = false
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      state.keyboard.rows = rows.map((row) => [...row])
      return ok(structuredClone(state.keyboard))
    }

    // --- admin panel migration (Phase 3G) ----------------------------------
    case 'admin_panel_migrate_status':
      return ok(structuredClone(state.panelMigrate))
    case 'admin_panel_migrate_bulk_dry_run':
      if (!params.from_code || !params.to_code || params.from_code === params.to_code) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      return ok({ eligible: 2, blocked_incompatible: 1, blocked_status: 0, source_unreachable: 0, duplicate_on_target: 0, items_total: 3, items: [{ id_invoice: 'inv-1', username: 'alice', reason: '' }, { id_invoice: 'inv-2', username: 'bob', reason: 'status_blocked' }] })
    case 'admin_panel_migrate_bulk_run': {
      if (state.panelMigrateRunFailOnce) {
        state.panelMigrateRunFailOnce = false
        return { __httpStatus: 502, body: { status: false, msg: 'migrate_failed', obj: [] } }
      }
      const batchId = params.batch_id || 'a'.repeat(32)
      const nextCursor = params.next_cursor ? '' : 'inv-20'
      const batch = { batch_id: batchId, next_cursor: nextCursor, batch_size: 20, processed: 2, done: 1, failed: 1, auto_rebuild: 0, results: [{ id_invoice: 'inv-1', phase: 'done', reason: '', ok: true, source_removed: false }, { id_invoice: 'inv-2', phase: 'create_failed', reason: 'create_failed', ok: false, source_removed: false }] }
      state.panelMigrateBatches.push({ ...params })
      return ok(structuredClone(batch))
    }
    case 'admin_panel_migrate_bulk_retry': {
      const batch = { batch_id: params.batch_id, next_cursor: '', batch_size: 20, processed: 1, done: 1, failed: 0, auto_rebuild: 1, results: [{ id_invoice: 'inv-2', phase: 'done', reason: '', ok: true, source_removed: false }] }
      state.panelMigrateBatches.push({ ...params })
      return ok(structuredClone(batch))
    }
    case 'admin_panel_migrate_single':
      return ok({ id_invoice: params.id_invoice, phase: 'done', reason: '', ok: true, source_removed: false })

    case 'admin_articles_list': {
      const q = String(params.q ?? '').trim().toLowerCase()
      const category = String(params.category ?? '').trim()
      const rows = state.articles
        .filter(
          (article) =>
            (!q ||
              article.name.toLowerCase().includes(q) ||
              article.description.toLowerCase().includes(q) ||
              article.category.toLowerCase().includes(q)) &&
            (!category || article.category === category),
        )
        .sort((a, b) => a.id - b.id)
      return pageOf(rows, params)
    }
    case 'admin_article_detail': {
      const articleId = Number(params.article_id)
      if (!Number.isInteger(articleId) || articleId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const article = state.articles.find((item) => item.id === articleId)
      if (!article) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok({ ...article })
    }
    case 'admin_article_create': {
      const name = String(params.name ?? '').trim()
      if (!name || name.length > 150) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.articles.some((article) => article.name === name)) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      let category = String(params.category ?? '').trim()
      if (category === '') category = '0'
      if (category.length > 150) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      let type = String(params.type_media ?? '').trim()
      if (type === '') type = 'text'
      if (!['text', 'photo', 'video', 'document'].includes(type)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      let media = String(params.media ?? '').trim()
      const description = String(params.description ?? '')
      if (description.length > 10000 || media.length > 5000) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (type === 'text') {
        if (media !== '') {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        media = ''
      } else if (media === '') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const id = nextId(state.articles)
      state.articles.push({ id, name, category, type_media: type, media, description })
      return ok({ id })
    }
    case 'admin_article_update': {
      const articleId = Number(params.article_id)
      if (!Number.isInteger(articleId) || articleId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const article = state.articles.find((item) => item.id === articleId)
      if (!article) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const hasName = Object.prototype.hasOwnProperty.call(params, 'name')
      const hasCategory = Object.prototype.hasOwnProperty.call(params, 'category')
      const hasType = Object.prototype.hasOwnProperty.call(params, 'type_media')
      const hasMedia = Object.prototype.hasOwnProperty.call(params, 'media')
      const hasDescription = Object.prototype.hasOwnProperty.call(params, 'description')
      if (!hasName && !hasCategory && !hasType && !hasMedia && !hasDescription) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const name = hasName ? String(params.name ?? '').trim() : article.name
      if (!name || name.length > 150) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (
        hasName &&
        name !== article.name &&
        state.articles.some((item) => item.id !== articleId && item.name === name)
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      let category = article.category
      if (hasCategory) {
        category = String(params.category ?? '').trim()
        if (category === '') category = '0'
      }
      if (category.length > 150) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const existingType = article.type_media || 'text'
      let type = existingType
      if (hasType) {
        type = String(params.type_media ?? '').trim()
        if (type === '') type = 'text'
        if (!['text', 'photo', 'video', 'document'].includes(type)) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
      }
      let media
      if (type === 'text') {
        if (hasMedia && String(params.media ?? '').trim() !== '') {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        media = ''
      } else {
        media = hasMedia ? String(params.media ?? '').trim() : article.media
        if (!media || media.length > 5000) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
      }
      const description = hasDescription
        ? String(params.description ?? '')
        : article.description
      if (description.length > 10000) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const changed = []
      if (hasName && name !== article.name) changed.push('name')
      if (hasCategory && category !== article.category) changed.push('category')
      if (hasType && type !== existingType) changed.push('type_media')
      if (media !== article.media) changed.push('media')
      if (hasDescription && description !== article.description) changed.push('description')
      article.name = name
      article.category = category
      article.type_media = type
      article.media = media
      article.description = description
      return ok({ changed })
    }
    case 'admin_article_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const articleId = Number(params.article_id)
      if (!Number.isInteger(articleId) || articleId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.articleDeleteConflictOnce) {
        state.articleDeleteConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'already_deleted', obj: [] } }
      }
      const index = state.articles.findIndex((item) => item.id === articleId)
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      state.articles.splice(index, 1)
      return ok({ deleted: true })
    }
    case 'admin_app_buttons_list': {
      const q = String(params.q ?? '').trim().toLowerCase()
      const rows = state.appButtons
        .filter(
          (button) =>
            !q || button.name.toLowerCase().includes(q) || button.link.toLowerCase().includes(q),
        )
        .sort((a, b) => a.id - b.id)
      return pageOf(rows, params)
    }
    case 'admin_app_button_create': {
      const name = String(params.name ?? '').trim()
      if (!name || name.length > 200) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.appButtons.some((button) => button.name === name)) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      const link = String(params.link ?? '').trim()
      if (!link || link.length > 200 || !isHttpUrl(link)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const id = nextId(state.appButtons)
      state.appButtons.push({ id, name, link })
      return ok({ id })
    }
    case 'admin_app_button_update': {
      const buttonId = Number(params.button_id)
      if (!Number.isInteger(buttonId) || buttonId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const button = state.appButtons.find((item) => item.id === buttonId)
      if (!button) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const hasName = Object.prototype.hasOwnProperty.call(params, 'name')
      const hasLink = Object.prototype.hasOwnProperty.call(params, 'link')
      if (!hasName && !hasLink) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const existingName = button.name
      const existingLink = button.link
      const name = hasName ? String(params.name ?? '').trim() : existingName
      if (!name || name.length > 200) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (
        hasName &&
        name !== existingName &&
        state.appButtons.some((item) => item.id !== buttonId && item.name === name)
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_exists', obj: [] } }
      }
      const link = hasLink ? String(params.link ?? '').trim() : existingLink
      if (hasLink && (!link || link.length > 200 || !isHttpUrl(link))) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const changed = []
      if (hasName && name !== existingName) changed.push('name')
      if (hasLink && link !== existingLink) changed.push('link')
      button.name = name
      button.link = link
      return ok({ changed })
    }
    case 'admin_app_button_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const buttonId = Number(params.button_id)
      if (!Number.isInteger(buttonId) || buttonId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.appButtonDeleteConflictOnce) {
        state.appButtonDeleteConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'already_deleted', obj: [] } }
      }
      const index = state.appButtons.findIndex((item) => item.id === buttonId)
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      state.appButtons.splice(index, 1)
      return ok({ deleted: true })
    }
    case 'admin_channels_list': {
      const items = [...state.channels].sort(
        (a, b) => a.remark.localeCompare(b.remark) || a.link.localeCompare(b.link),
      )
      return ok({ items, report_channel: state.reportChannel })
    }
    case 'admin_channel_create': {
      const link = String(params.link ?? '').trim()
      const remark = String(params.remark ?? '').trim()
      const linkjoin = String(params.linkjoin ?? '').trim()
      if (
        !link ||
        link.length > 200 ||
        !remark ||
        remark.length > 200 ||
        !linkjoin ||
        linkjoin.length > 200 ||
        !isHttpUrl(linkjoin)
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.channels.some((channel) => channel.link === link)) {
        return { __httpStatus: 409, body: { status: false, msg: 'channel_exists', obj: [] } }
      }
      state.channels.push({ remark, link, linkjoin })
      return ok({ link })
    }
    case 'admin_channel_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const link = String(params.link ?? '').trim()
      if (!link || link.length > 200) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.channelDeleteConflictOnce) {
        state.channelDeleteConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'already_deleted', obj: [] } }
      }
      const index = state.channels.findIndex((item) => item.link === link)
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      state.channels.splice(index, 1)
      return ok({ deleted: true })
    }
    case 'admin_report_channel_set': {
      const channelId = String(params.channel_id ?? '').trim()
      if (!/^-?\d{1,20}$/.test(channelId) || channelId === '0') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.reportChannelFailOnce) {
        state.reportChannelFailOnce = false
        return {
          __httpStatus: 502,
          body: { status: false, msg: 'report_channel_failed', obj: [] },
        }
      }
      state.reportChannel = channelId
      return ok({ channel_id: channelId, topics_synced: true })
    }

    // --- admin panels -------------------------------------------------------
    case 'admin_panels_list':
      return ok({
        items: state.panels,
        methods: ['usernameSequential', 'numericIdRandom', 'customUsername', 'customUsernameRandom', 'customTextRandom', 'customTextSequential', 'numericIdSequential', 'agentCustomTextSequential'],
        namecustom_methods: ['customTextRandom', 'customTextSequential', 'agentCustomTextSequential', 'usernameSequential'],
        panel_types: ['marzban', 'marzneshin', 'x-ui_single', 'hiddify', 'Manualsale', 'WGDashboard', 'ibsng', 'mikrotik', 'mirza_agent', 'rebecca', 'nexora', 'wg_mate'],
      })
    case 'admin_panel_create': {
      const name = String(params.name ?? '').trim()
      const type = String(params.type ?? '').trim()
      if (!name || !type) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (state.panels.some((panel) => panel.name === name)) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_taken', obj: [] } }
      }
      const row = {
        id: Math.max(0, ...state.panels.map((panel) => panel.id)) + 1,
        name,
        code: 'PNX',
        type,
        agent: String(params.agent ?? 'all'),
        status: String(params.status ?? 'active'),
        method_username: String(params.method_username ?? 'numericIdRandom'),
        namecustom: String(params.namecustom ?? 'vpn'),
      }
      state.panels.push(row)
      state.panelCreates.push({ ...params })
      state.panelCredentials[name] = {
        panel_name: name,
        fields: {
          url_panel: { configured: Boolean(params.url), hint: params.url ? `••••@${new URL(String(params.url)).host}` : '' },
          username_panel: { configured: Boolean(params.username), hint: params.username ? `••••${String(params.username).slice(-4)}` : '' },
          password_panel: { configured: Boolean(params.password), hint: params.password ? `••••${String(params.password).slice(-4)}` : '' },
          secret_code: { configured: false, hint: '' },
        },
      }
      state.panelInbounds[name] = { stored: [11, 12], available: [{ protocol: 'vless', tag: 'new-inbound-1' }] }
      return ok({ ...row })
    }
    case 'admin_panel_update': {
      const panelId = Number(params.panel_id)
      const panel = state.panels.find((item) => item.id === panelId)
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const allowed = ['name', 'status', 'agent', 'display_order', 'Methodextend', 'TestAccount', 'limit_panel', 'sublink', 'config', 'conecton', 'linksubx', 'inboundstatus', 'time_usertest', 'val_usertest', 'status_extend', 'subvip', 'changeloc', 'version_panel', 'on_hold_test', 'extravol_status', 'extratime_status', 'import_sub_status']
      const fields = Object.keys(params).filter((key) => key !== 'actions' && key !== 'panel_id')
      if (fields.length === 0 || fields.some((key) => !allowed.includes(key))) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (
        params.name !== undefined &&
        state.panels.some((item) => item.id !== panelId && item.name === String(params.name))
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'name_taken', obj: [] } }
      }
      const oldName = panel.name
      for (const field of fields) panel[field] = params[field]
      if (panel.name !== oldName) {
        state.panelCredentials[panel.name] = state.panelCredentials[oldName]
        delete state.panelCredentials[oldName]
        state.panelInbounds[panel.name] = state.panelInbounds[oldName]
        delete state.panelInbounds[oldName]
      }
      state.panelUpdates.push({ ...params })
      return ok(panelDetailDto(panel))
    }
    case 'admin_panel_detail': {
      const panel = state.panels.find((item) => item.id === Number(params.panel_id))
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok(panelDetailDto(panel))
    }
    case 'admin_panel_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return { __httpStatus: 422, body: { status: false, msg: 'idempotency_key_required', obj: [] } }
      }
      const panelId = Number(params.panel_id)
      const panel = state.panels.find((item) => item.id === panelId)
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (String(params.confirm_name) !== panel.name) {
        return { __httpStatus: 422, body: { status: false, msg: 'confirm_mismatch', obj: [] } }
      }
      const invoices = state.panelInvoiceRefs[panel.name] ?? 0
      if (invoices > 0) {
        return { __httpStatus: 409, body: { status: false, msg: 'panel_in_use', obj: { invoices } } }
      }
      if (panel.status === 'active' && state.panels.filter((item) => item.status === 'active').length === 1) {
        return { __httpStatus: 409, body: { status: false, msg: 'last_active_panel', obj: [] } }
      }
      state.panels = state.panels.filter((item) => item.id !== panelId)
      state.panelDeletes.push({ ...params })
      return ok({ deleted: true, products_disabled: 2 })
    }
    case 'admin_panel_delete_options': {
      const panel = state.panels.find((item) => item.id === Number(params.panel_id))
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      state.panelDeleteOptionsCalls.push({ ...params })
      const unreachable = state.panelDeleteOptionsUnreachable === true
      return ok({
        panel: { id: panel.id, name: panel.name, type: panel.type, status: panel.status },
        invoices: state.panelInvoiceRefs[panel.name] ?? 0,
        live_by_time: state.panelDeleteOptionsLive,
        reachable: !unreachable,
        traffic_unknown: unreachable,
        pending_payments: 0,
        busy: 0,
        last_active_guard: false,
        backup_writable: true,
        migrate: {
          enabled: true,
          targets: [
            { code: 'panel-a', name: 'panel-a', type: 'marzban', pair_ok: true, reason: '' },
            { code: 'panel-x', name: 'panel-x', type: 'ibsng', pair_ok: false, reason: 'unsupported_type' },
          ],
        },
      })
    }
    case 'admin_panel_backup_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return { __httpStatus: 422, body: { status: false, msg: 'idempotency_key_required', obj: [] } }
      }
      const panel = state.panels.find((item) => item.id === Number(params.panel_id))
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (String(params.confirm_name) !== panel.name) {
        return { __httpStatus: 422, body: { status: false, msg: 'confirm_mismatch', obj: [] } }
      }
      if (state.panelDeleteOptionsLive > 0 && params.force_live !== true) {
        return {
          __httpStatus: 409,
          body: { status: false, msg: 'live_services_remain', obj: { invoices: state.panelDeleteOptionsLive } },
        }
      }
      state.panels = state.panels.filter((item) => item.id !== panel.id)
      state.panelBackupDeletes.push({ ...params })
      return ok({
        deleted: true,
        backup_file: 'panel_delete_2_20261223_101317_a1b2c3d4.sql',
        manifest_file: 'panel_delete_2_20261223_101317_a1b2c3d4.manifest.json',
        counts: { invoices: 3, service_other: 0, hidden_botsaz: 0, hidden_product: 0, products_disabled: 2, payments_kept: 0 },
        live_forced: params.force_live === true,
      })
    }
    case 'admin_panel_migrate_live': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return { __httpStatus: 422, body: { status: false, msg: 'idempotency_key_required', obj: [] } }
      }
      const panel = state.panels.find((item) => item.id === Number(params.panel_id))
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (String(params.confirm_name) !== panel.name) {
        return { __httpStatus: 422, body: { status: false, msg: 'confirm_mismatch', obj: [] } }
      }
      state.panelMigrateLiveCalls.push({ ...params })
      const cursor = String(params.next_cursor ?? '')
      const batchId = 'a'.repeat(32)
      if (cursor !== '' && state.panelMigrateFailOnce) {
        state.panelMigrateFailOnce = false
        return { __httpStatus: 500, body: { status: false, msg: 'error', obj: [] } }
      }
      if (cursor === '') {
        return ok({
          batch_id: batchId,
          next_cursor: 'inv-20',
          batch_size: 20,
          processed: 2,
          migrated: 2,
          skipped: 0,
          failed: 0,
          remaining: 2,
          reachable: true,
          code: 'ok',
          items: [{ id_invoice: 'deadbeefdeadbeefdeadbeefdeadbeef', phase: 'done', reason: '', ok: true, source_removed: false }],
        })
      }
      if (state.panelMigrateAbortOnce) {
        // C2: the source goes unreachable mid-batch after two processed ids.
        // reachable:false with a 200 must stop the client, keep the cursor on
        // the last processed id and never open the backup confirm.
        state.panelMigrateAbortOnce = false
        return ok({
          batch_id: batchId,
          next_cursor: 'inv-30',
          batch_size: 20,
          processed: 2,
          migrated: 1,
          skipped: 0,
          failed: 1,
          remaining: 1,
          reachable: false,
          code: 'source_unreachable',
          items: [{ id_invoice: 'cafebabe00000000cafebabe00000000', phase: 'failed', reason: 'source_unreachable', ok: false, source_removed: false }],
        })
      }
      // No progress: 0 migrated and the same cursor comes back, which must stop the loop.
      return ok({
        batch_id: batchId,
        next_cursor: cursor,
        batch_size: 20,
        processed: 2,
        migrated: 0,
        skipped: 0,
        failed: 1,
        remaining: 1,
        reachable: true,
        code: 'ok',
        items: [{ id_invoice: 'deadbeefdeadbeefdeadbeefdeadbeef', phase: 'failed', reason: 'create_failed', ok: false, source_removed: false }],
      })
    }
    case 'admin_panel_inbounds_get': {
      const name = String(params.panel_name)
      const panel = state.panels.find((item) => item.name === name)
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const entry = state.panelInbounds[name] ?? { stored: null, available: null }
      const liveSupported = panel.type === 'marzban'
      return ok({
        panel_name: name,
        type: panel.type,
        inbounds: entry.stored,
        live_supported: liveSupported,
        available: liveSupported ? entry.available : null,
      })
    }
    case 'admin_panel_inbounds_clear': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return { __httpStatus: 422, body: { status: false, msg: 'idempotency_key_required', obj: [] } }
      }
      const name = String(params.panel_name)
      const panel = state.panels.find((item) => item.name === name)
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      state.panelInbounds[name] = { ...(state.panelInbounds[name] ?? {}), stored: null }
      state.panelInboundsClears.push({ ...params })
      return ok({ cleared: true })
    }
    case 'admin_panel_username_method_set': {
      const panel = state.panels.find((item) => item.name === String(params.panel_name))
      if (!panel) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (state.panelMethodFailOnce) {
        state.panelMethodFailOnce = false
        return { __httpStatus: 500, body: { status: false, msg: 'error', obj: [] } }
      }
      panel.method_username = String(params.method_username)
      const namecustom = String(params.namecustom ?? '')
      if (namecustom !== '') panel.namecustom = namecustom
      state.panelMethodSets.push({ ...params })
      return ok({ ...panel })
    }
    case 'admin_panel_credentials_get': {
      const creds = state.panelCredentials[String(params.panel_name)]
      if (!creds) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      return ok(structuredClone(creds))
    }
    case 'admin_panel_credentials_set': {
      const name = String(params.panel_name)
      const creds = state.panelCredentials[name]
      if (!creds) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const allowed = ['url_panel', 'username_panel', 'password_panel', 'secret_code']
      const submitted = Object.fromEntries(Object.entries(params).filter(([key]) => key !== 'actions'))
      const values = Object.keys(submitted).filter((key) => key !== 'panel_name' && !key.startsWith('clear_'))
      if (values.some((key) => !allowed.includes(key) || typeof submitted[key] !== 'string' || submitted[key].startsWith('••••'))) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.panelCredentialFailOnce) {
        state.panelCredentialFailOnce = false
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      state.panelCredentialSets.push(submitted)
      for (const field of allowed) {
        if (submitted[`clear_${field}`]) { creds.fields[field] = { configured: false, hint: '' }; continue }
        const value = submitted[field]
        if (typeof value === 'string' && value !== '') {
          creds.fields[field] = { configured: true, hint: field === 'url_panel' ? `••••@${new URL(value).host}` : `••••${value.slice(-4)}` }
        }
      }
      return ok(structuredClone(creds))
    }
    case 'admin_gateway_credentials_get': {
      const creds = state.gatewayCredentials[String(params.gateway_name)]
      if (!creds) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      return ok(structuredClone(creds))
    }
    case 'admin_gateway_credentials_set': {
      const name = String(params.gateway_name)
      const creds = state.gatewayCredentials[name]
      if (!creds) return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const allowed = ['variza_api_token', 'variza_webhook_secret']
      const submitted = Object.fromEntries(Object.entries(params).filter(([key]) => key !== 'actions'))
      const values = Object.keys(submitted).filter((key) => key !== 'gateway_name' && !key.startsWith('clear_'))
      if (values.some((key) => !allowed.includes(key) || typeof submitted[key] !== 'string' || submitted[key].startsWith('••••'))) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.gatewayCredentialFailOnce) {
        state.gatewayCredentialFailOnce = false
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      state.gatewayCredentialSets.push(submitted)
      for (const field of allowed) {
        if (submitted[`clear_${field}`]) { creds.fields[field] = { configured: false, hint: '' }; continue }
        const value = submitted[field]
        if (typeof value === 'string' && value !== '') {
          creds.fields[field] = { configured: true, hint: `••••${value.slice(-4)}` }
        }
      }
      return ok(structuredClone(creds))
    }
    case 'admin_agent_credentials_get':
      return ok(structuredClone(state.agentCredentials))
    case 'admin_agent_credentials_set': {
      const agentId = String(params.agent_id)
      const item = state.agentCredentials.items.find((row) => row.agent_id === agentId)
      if (!item) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const submitted = Object.fromEntries(Object.entries(params).filter(([key]) => key !== 'actions'))
      const values = Object.keys(submitted).filter((key) => key !== 'agent_id' && !key.startsWith('clear_'))
      if (values.some((key) => key !== 'webhook_secret' || typeof submitted[key] !== 'string' || submitted[key].startsWith('••••'))) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.agentCredentialFailOnce) {
        state.agentCredentialFailOnce = false
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      state.agentCredentialSets.push(submitted)
      if (submitted.clear_webhook_secret) {
        item.fields.webhook_secret = { configured: false, hint: '' }
      } else if (typeof submitted.webhook_secret === 'string' && submitted.webhook_secret !== '') {
        item.fields.webhook_secret = { configured: true, hint: `••••${submitted.webhook_secret.slice(-4)}` }
      }
      return ok(structuredClone(state.agentCredentials))
    }

    case 'admin_agents_list': {
      const q = String(params.q ?? '').toLowerCase()
      const agent = String(params.agent ?? '')
      const status = String(params.status ?? '')
      const rows = state.agents.filter(
        (row) =>
          (!q || row.username.toLowerCase().includes(q) || row.user_id.includes(q)) &&
          (!agent || agent === 'all' || row.role === agent) &&
          (!status || status === 'all' || row.user_status === status),
      )
      const page = Math.max(1, Number(params.page) || 1)
      const limit = Math.max(1, Number(params.limit) || 20)
      return ok({
        page,
        limit,
        total: rows.length,
        total_pages: rows.length === 0 ? 0 : Math.ceil(rows.length / limit),
        global_floor: state.globalFloor,
        stats: {
          total: state.agents.length,
          normal: state.agents.filter((row) => row.role === 'n').length,
          senior: state.agents.filter((row) => row.role === 'n2').length,
          pending_requests: state.agentRequests.filter((row) => row.status === 'waiting').length,
          total_balance: state.agents.reduce((sum, row) => sum + row.balance, 0),
        },
        items: rows.slice((page - 1) * limit, page * limit).map((row) => structuredClone(row)),
      })
    }
    case 'admin_agent_detail': {
      const row = state.agents.find((item) => item.user_id === String(params.target_user_id))
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const limits = state.agentLimits[row.user_id]
      const request = state.agentRequests.find((item) => item.id === row.user_id) ?? null
      return ok({
        ...structuredClone(row),
        sale_limits: {
          ...limits,
          remaining:
            limits.period === 'none' || limits.cap === 0
              ? null
              : Math.max(0, limits.cap - limits.current),
        },
        bot_settings: {
          exists: row.bot.exists,
          username: row.bot.username,
          webhook_configured: row.bot.webhook_configured,
          prices: { ...state.agentPrices[row.user_id] },
          hidden_panels: [...state.agentHidden[row.user_id]],
        },
        request: request
          ? {
              id: request.id,
              status: request.status,
              type: request.type,
              time: request.time,
              description: request.description,
            }
          : null,
        login_codes: { active: 2 },
        stats: { customers: 4, orders: 9, paid_sum: 450000 },
      })
    }
    case 'admin_agent_update': {
      const row = state.agents.find((item) => item.user_id === String(params.target_user_id))
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const changed = []
      if (params.discount !== undefined) {
        row.discount = Number(params.discount)
        changed.push('discount')
      }
      if (params.credit_cap !== undefined) {
        row.credit_cap = Number(params.credit_cap)
        changed.push('credit_cap')
      }
      if (params.expire_days !== undefined) {
        const days = Number(params.expire_days)
        row.expire = days > 0 ? Math.floor(Date.now() / 1000) + days * 86400 : null
        changed.push('expire')
      }
      if (params.namecustom !== undefined) {
        row.namecustom = String(params.namecustom)
        changed.push('namecustom')
      }
      for (const field of ['pricevolume', 'pricetime', 'minpricevolume', 'minpricetime']) {
        if (params[`bot_${field}`] !== undefined) {
          state.agentPrices[row.user_id][field] = Number(params[`bot_${field}`])
          changed.push(`bot_${field}`)
        }
      }
      if (params.hidden_panels !== undefined) {
        state.agentHidden[row.user_id] = [...params.hidden_panels]
        changed.push('hidden_panels')
      }
      state.agentUpdates.push({ ...params })
      return ok({ changed })
    }
    case 'admin_agent_sale_limits_set': {
      const row = state.agents.find((item) => item.user_id === String(params.target_user_id))
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const limits = state.agentLimits[row.user_id]
      const next = {
        ...limits,
        min: params.min !== undefined ? Number(params.min) : limits.min,
        max: params.max !== undefined ? Number(params.max) : limits.max,
        period: params.period !== undefined ? String(params.period) : limits.period,
        cap: params.cap !== undefined ? Number(params.cap) : limits.cap,
        floor: params.floor !== undefined ? Number(params.floor) : limits.floor,
      }
      if (next.max > 0 && next.min > 0 && next.max < next.min) {
        return { __httpStatus: 422, body: { status: false, msg: 'max_below_min', obj: [] } }
      }
      if (next.period !== 'none' && next.cap > 0 && next.cap < next.current) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'cap_below_current', obj: { current: next.current } },
        }
      }
      if (next.floor > 0 && next.cap > 0 && next.floor > next.cap) {
        return { __httpStatus: 422, body: { status: false, msg: 'floor_above_cap', obj: [] } }
      }
      state.agentLimits[row.user_id] = next
      state.agentLimitSets.push({ ...params })
      return ok({
        ...next,
        remaining:
          next.period === 'none' || next.cap === 0
            ? null
            : Math.max(0, next.cap - next.current),
      })
    }
    case 'admin_agent_role_set': {
      const target = String(params.target_user_id)
      const row = state.agents.find((item) => item.user_id === target)
      if (!row) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      const role = String(params.role)
      if (role === 'f') {
        if (String(params.confirm_user_id) !== target) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        state.agentRoleSets.push({ ...params })
        state.agents = state.agents.filter((item) => item.user_id !== target)
        state.agentRequests = state.agentRequests.filter((item) => item.id !== target)
        return ok({
          role: 'f',
          changed: true,
          reset: ['discount', 'credit_cap', 'expire', 'sale_limits', 'request'],
          bot_exists: row.bot.exists,
        })
      }
      row.role = role
      const request = state.agentRequests.find(
        (item) => item.id === target && item.status === 'waiting',
      )
      if (request) request.status = 'accept'
      state.agentRoleSets.push({ ...params })
      return ok({ role, changed: true, request_reviewed: !!request })
    }
    case 'admin_agent_requests_list': {
      const status = String(params.status ?? 'waiting')
      const rows = state.agentRequests.filter(
        (item) => status === 'all' || item.status === status,
      )
      const page = Math.max(1, Number(params.page) || 1)
      const limit = Math.max(1, Number(params.limit) || 20)
      return ok({
        page,
        limit,
        total: rows.length,
        total_pages: rows.length === 0 ? 0 : Math.ceil(rows.length / limit),
        items: rows.slice((page - 1) * limit, page * limit).map((row) => ({ ...row })),
      })
    }
    case 'admin_agent_request_decide': {
      const request = state.agentRequests.find(
        (item) => item.id === String(params.request_id),
      )
      if (!request) return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      if (request.status !== 'waiting') {
        return { __httpStatus: 409, body: { status: false, msg: 'already_reviewed', obj: [] } }
      }
      if (params.decision === 'reject') {
        request.status = 'reject'
        state.agentRequestDecisions.push({ ...params })
        return ok({ decision: 'reject', refunded: 50000 })
      }
      const type = String(params.type ?? '')
      if (!['n', 'n2'].includes(type)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      request.status = 'accept'
      request.type = type
      const row = state.agents.find((item) => item.user_id === request.id)
      if (row) row.role = type
      state.agentRequestDecisions.push({ ...params })
      return ok({ decision: 'accept', type })
    }

    case 'admin_export_create': {
      const kind = String(params.kind ?? '')
      if (!['payments', 'users', 'invoices', 'summary'].includes(kind)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.exportFailOnce) {
        state.exportFailOnce = false
        return { __httpStatus: 502, body: { status: false, msg: 'export_failed', obj: [] } }
      }
      state.exportRequests.push({ ...params })
      return ok({ sent: true, kind, rows: 3 })
    }
    case 'admin_cron_status':
      return ok(structuredClone(state.cronStatus))
    case 'admin_cron_fix':
      state.cronFixes.push({ ...params })
      state.cronStatus.dispatcher = { last_run: 1765000060, running: true, ago_seconds: 0 }
      state.cronStatus.command = null
      return ok(structuredClone(state.cronStatus))
    case 'admin_cron_times_set': {
      const allowed = ['cronvolumere', 'on_hold_day', 'removedayc', 'volumewarn', 'balance_value_alert']
      const keys = Object.keys(params).filter((key) => key !== 'actions')
      if (keys.length === 0 || keys.some((key) => !allowed.includes(key)) || keys.some((key) => !Number.isInteger(params[key]) || params[key] < 0)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.cronTimesFailOnce) {
        state.cronTimesFailOnce = false
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      state.cronTimesSets.push(Object.fromEntries(Object.entries(params).filter(([key]) => key !== 'actions')))
      for (const key of keys) state.cronStatus.times[key] = params[key]
      return ok({ ...state.cronStatus.times })
    }

    // --- admin accounts -----------------------------------------------------
    case 'admin_accounts_list':
      return ok({ items: state.accounts.map((row) => ({ ...row })) })
    case 'admin_account_create': {
      const idAdmin = String(params.id_admin ?? '')
      const rule = String(params.rule ?? '')
      if (!/^[1-9]\d{0,19}$/.test(idAdmin) || !['administrator', 'Seller', 'support'].includes(rule)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (!state.users.some((user) => user.id === idAdmin)) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      if (state.accounts.some((account) => account.id_admin === idAdmin)) {
        return { __httpStatus: 409, body: { status: false, msg: 'already_exists', obj: [] } }
      }
      const created = { id_admin: idAdmin, rule, is_self: false }
      state.accounts.push(created)
      return ok({ ...created })
    }
    case 'admin_account_update': {
      const idAdmin = String(params.id_admin ?? '')
      const rule = String(params.rule ?? '')
      if (!/^[1-9]\d{0,19}$/.test(idAdmin) || !['administrator', 'Seller', 'support'].includes(rule)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const account = state.accounts.find((item) => item.id_admin === idAdmin)
      if (!account) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      if (account.is_self && account.rule !== rule) {
        return { __httpStatus: 409, body: { status: false, msg: 'cannot_demote_self', obj: [] } }
      }
      if (
        account.rule === 'administrator' &&
        rule !== 'administrator' &&
        state.accounts.filter((item) => item.rule === 'administrator').length <= 1
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'last_administrator', obj: [] } }
      }
      account.rule = rule
      return ok({ ...account })
    }
    case 'admin_account_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const idAdmin = String(params.id_admin ?? '')
      if (!/^[1-9]\d{0,19}$/.test(idAdmin)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.accountDeleteConflictOnce) {
        state.accountDeleteConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'already_deleted', obj: [] } }
      }
      const index = state.accounts.findIndex((item) => item.id_admin === idAdmin)
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      const account = state.accounts[index]
      if (account.is_self) {
        return { __httpStatus: 409, body: { status: false, msg: 'cannot_delete_self', obj: [] } }
      }
      if (
        account.rule === 'administrator' &&
        state.accounts.filter((item) => item.rule === 'administrator').length <= 1
      ) {
        return { __httpStatus: 409, body: { status: false, msg: 'last_administrator', obj: [] } }
      }
      state.accounts.splice(index, 1)
      return ok({ deleted: true })
    }

    // --- admin shop settings ------------------------------------------------
    case 'admin_shop_settings_get':
      return ok({ ...state.shopSettings })
    case 'admin_shop_settings_set': {
      const key = String(params.key ?? '')
      if (!Object.prototype.hasOwnProperty.call(state.shopSettings, key)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (key === 'globalsale_percent') {
        const value = Number(params.value)
        if (!Number.isSafeInteger(value) || value < 0 || value > 100) {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        state.shopSettings[key] = value
      } else {
        if (typeof params.value !== 'boolean') {
          return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
        }
        state.shopSettings[key] = params.value
      }
      return ok({ ...state.shopSettings })
    }

    // --- admin deposit settings ---------------------------------------------
    case 'admin_deposit_settings_get':
      return ok(depositSettingsDto())
    case 'admin_deposit_settings_set': {
      const key = String(params.key ?? '')
      if (
        ![
          'autoconfirm_cart',
          'autoconfirm_max',
          'autoconfirm_minutes',
          'daily_limit',
          'wallet_limit',
          'balance_min',
          'balance_max',
          'exclusion_add',
          'exclusion_remove',
        ].includes(key)
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const invalid = { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (key === 'autoconfirm_cart') {
        if (typeof params.value !== 'boolean') return invalid
        state.depositSettings.autoconfirm_cart = params.value
      } else if (key === 'autoconfirm_max' || key === 'autoconfirm_minutes') {
        const value = Number(params.value)
        if (!Number.isSafeInteger(value) || value < 0 || value > 2147483647) return invalid
        state.depositSettings[key] = value
      } else if (['daily_limit', 'wallet_limit', 'balance_min', 'balance_max'].includes(key)) {
        const role = String(params.role ?? '')
        const value = Number(params.value)
        if (
          !['f', 'n', 'n2', 'allusers'].includes(role) ||
          !Number.isSafeInteger(value) ||
          value < 0 ||
          value > 2147483647
        ) {
          return invalid
        }
        if (role === 'allusers') {
          for (const item of ['f', 'n', 'n2', 'allusers']) state.depositSettings[key][item] = value
        } else {
          state.depositSettings[key][role] = value
        }
      } else {
        const targetUserId = String(params.value ?? '')
        if (!/^[1-9]\d{0,19}$/.test(targetUserId)) return invalid
        if (!state.users.some((user) => user.id === targetUserId)) {
          return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
        }
        if (key === 'exclusion_add') {
          if (!state.depositSettings.excluded_user_ids.includes(targetUserId)) {
            state.depositSettings.excluded_user_ids.push(targetUserId)
          }
        } else {
          state.depositSettings.excluded_user_ids = state.depositSettings.excluded_user_ids.filter(
            (item) => item !== targetUserId,
          )
        }
      }
      return ok(depositSettingsDto())
    }

    // --- admin card settings ------------------------------------------------
    case 'admin_card_settings_get':
      return ok(cardSettingsDto())
    case 'admin_card_add': {
      const number = String(params.card_number ?? '').trim()
      const name = String(params.namecard ?? '').trim()
      if (!/^\d{6,32}$/.test(number) || !name || name.length > 1000) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.cardSettings.cards.some((card) => card.ref === cardRef(number))) {
        return { __httpStatus: 409, body: { status: false, msg: 'card_exists', obj: [] } }
      }
      const card = { ref: cardRef(number), hint: cardHint(number), namecard: name }
      state.cardSettings.cards.push(card)
      return ok(card)
    }
    case 'admin_card_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const ref = String(params.card_ref ?? '')
      if (!/^[a-f0-9]{64}$/.test(ref)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.cardDeleteConflictOnce) {
        state.cardDeleteConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'already_deleted', obj: [] } }
      }
      const index = state.cardSettings.cards.findIndex((item) => item.ref === ref)
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      state.cardSettings.cards.splice(index, 1)
      return ok({ deleted: true })
    }
    case 'admin_card_settings_set': {
      const key = String(params.key ?? '')
      if (!['support_username', 'support_id', 'offline_pv', 'card_min', 'card_max'].includes(key)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const invalid = { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (key === 'support_username' || key === 'support_id') {
        const value = String(params.value ?? '').trim()
        if (!/^@?[A-Za-z0-9_]{1,64}$/.test(value)) return invalid
        state.cardSettings[key] = value
      } else if (key === 'offline_pv') {
        if (typeof params.value !== 'boolean') return invalid
        state.cardSettings.offline_pv = params.value
      } else if (key === 'card_min') {
        const role = String(params.role ?? '')
        const value = Number(params.value)
        if (
          !['f', 'n', 'n2', 'allusers'].includes(role) ||
          !Number.isSafeInteger(value) ||
          value < 0 ||
          value > 2147483647
        ) {
          return invalid
        }
        if (role === 'allusers') {
          for (const item of ['f', 'n', 'n2', 'allusers']) state.cardSettings.card_min[item] = value
        } else {
          state.cardSettings.card_min[role] = value
        }
      } else {
        const value = Number(params.value)
        if (!Number.isSafeInteger(value) || value < 0 || value > 2147483647) return invalid
        state.cardSettings.card_max = value
      }
      return ok(cardSettingsDto())
    }
    case 'admin_card_showcard_set': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const enabled = params.enabled
      const scope = String(params.scope ?? '')
      if (typeof enabled !== 'boolean' || !['all', 'non_agents', 'setting_only'].includes(scope)) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (scope === 'all') {
        for (const user of state.users) user.cardpayment = enabled
      } else if (scope === 'non_agents') {
        for (const user of state.users) if (user.agent === 'f') user.cardpayment = enabled
      }
      state.cardSettings.showcard = enabled
      return ok({ showcard: enabled, scope })
    }
    case 'admin_user_card_visibility': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const targetId = Number(params.target_user_id)
      if (!Number.isSafeInteger(targetId) || targetId <= 0 || typeof params.enabled !== 'boolean') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const user = state.users.find((item) => item.id === String(targetId))
      if (!user) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      user.cardpayment = params.enabled
      return ok({ cardpayment: params.enabled })
    }
    case 'admin_user_card_visibility_batch': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const raw = String(params.user_ids ?? '').trim()
      if (!raw || raw.length > 4000) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const parts = raw.split(/[\s,]+/)
      if (!parts.every((id) => /^[1-9]\d{0,19}$/.test(id))) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const ids = [...new Set(parts)]
      if (ids.length < 1 || ids.length > 200) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const updated = []
      const skipped = []
      for (const id of ids) {
        const user = state.users.find((item) => item.id === id)
        if (user) {
          user.cardpayment = true
          updated.push(id)
        } else {
          skipped.push(id)
        }
      }
      return ok({ updated, skipped })
    }

    // --- admin limits and rewards settings ----------------------------------
    case 'admin_test_limits_get':
      return ok({ default_limit: state.testLimits.default_limit })
    case 'admin_test_limits_set': {
      const idemKey = String(params.idempotency_key ?? '').trim()
      if (!idemKey) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const invalid = { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      if (String(params.key ?? '') !== 'default_limit') return invalid
      const value = Number(params.value)
      if (!Number.isSafeInteger(value) || value < 0 || value > 2147483647) return invalid
      state.testLimits.default_limit = value
      for (const user of state.users) user.limit_usertest = value
      return ok({ default_limit: state.testLimits.default_limit })
    }
    case 'admin_user_test_limit': {
      const idemKey = String(params.idempotency_key ?? '').trim()
      if (!idemKey) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const invalid = { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const targetId = Number(params.target_user_id)
      const limit = Number(params.limit)
      if (!Number.isSafeInteger(targetId) || targetId <= 0) return invalid
      if (!Number.isSafeInteger(limit) || limit < 0 || limit > 2147483647) return invalid
      const user = state.users.find((item) => item.id === String(targetId))
      if (!user) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      user.limit_usertest = limit
      return ok({ limit })
    }
    case 'admin_change_location_limits_get':
      return ok({ ...state.changeLocationLimits })
    case 'admin_change_location_limits_set': {
      const invalid = { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const key = String(params.key ?? '')
      if (!['free', 'all'].includes(key)) return invalid
      const value = Number(params.value)
      if (!Number.isSafeInteger(value) || value < 0 || value > 2147483647) return invalid
      state.changeLocationLimits[key] = value
      return ok({ ...state.changeLocationLimits })
    }
    case 'admin_user_location_limit_reset': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      for (const user of state.users) user.limitchangeloc = 0
      return ok({ reset: true })
    }
    case 'admin_rewards_settings_get':
      return ok({ ...state.rewardsSettings })
    case 'admin_rewards_settings_set': {
      const invalid = { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      const key = String(params.key ?? '')
      const boolKeys = [
        'lottery_enabled',
        'lottery_agent_enabled',
        'wheel_first_purchase_enabled',
        'wheel_agent_enabled',
        'wheel_dice_enabled',
        'affiliate_commission_enabled',
        'affiliate_first_buy_enabled',
        'affiliate_start_gift_enabled',
        'affiliate_referral_enabled',
      ]
      const intKeys = [
        'lottery_prize_one',
        'lottery_prize_two',
        'lottery_prize_three',
        'wheel_prize',
        'affiliate_commission_percent',
        'affiliate_start_gift_amount',
        'affiliate_referral_threshold',
        'affiliate_referral_volume',
        'affiliate_referral_time',
      ]
      const textKeys = ['affiliate_banner_media', 'affiliate_banner_text']
      if (boolKeys.includes(key)) {
        if (typeof params.value !== 'boolean') return invalid
      } else if (intKeys.includes(key)) {
        const value = Number(params.value)
        const max = key === 'affiliate_commission_percent' ? 100 : 2147483647
        if (!Number.isSafeInteger(value) || value < 0 || value > max) return invalid
      } else if (textKeys.includes(key)) {
        if (typeof params.value !== 'string') return invalid
        const max = key === 'affiliate_banner_media' ? 300 : 1024
        if (params.value.trim().length > max) return invalid
      } else {
        return invalid
      }
      state.rewardsSettings[key] =
        typeof params.value === 'string' ? params.value.trim() : params.value
      return ok({ ...state.rewardsSettings })
    }

    // --- admin smart messaging + support departments (Phase 2D1) -----------
    case 'admin_smart_rules_list':
      return ok({
        items: state.smartRules.map(({ message, button, ...summary }) => summary),
      })
    case 'admin_smart_rule_detail': {
      const ruleId = Number(params.rule_id)
      if (!Number.isSafeInteger(ruleId) || ruleId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const rule = state.smartRules.find((item) => item.id === ruleId)
      if (!rule) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      return ok({ ...rule, targets: state.users.length, sent_recent: 0, sent_total: 0 })
    }
    case 'admin_smart_rule_create': {
      const segment = String(params.segment ?? '')
      const button = String(params.button ?? '')
      const frequency = String(params.frequency ?? '')
      const message = String(params.message ?? '').trim()
      const param = Number(params.segment_param)
      const segments = [
        'newuser',
        'away',
        'active',
        'power',
        'expiring',
        'expired',
        'balance',
        'all',
        'customer',
        'nonecustomer',
      ]
      const buttons = [
        'none',
        'buy',
        'start',
        'usertestbtn',
        'helpbtn',
        'affiliatesbtn',
        'addbalance',
      ]
      const frequencies = ['once', 'daily', 'weekly', 'monthly']
      if (
        !segments.includes(segment) ||
        !buttons.includes(button) ||
        !frequencies.includes(frequency) ||
        message.length < 1 ||
        message.length > 4096 ||
        !Number.isSafeInteger(param) ||
        param < 0 ||
        param > 2147483647
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const created = {
        id: nextId(state.smartRules),
        title: `${segment}${param > 0 ? ` (${param})` : ''}`,
        ...params,
        active: true,
        last_run: 0,
        last_count: 0,
      }
      state.smartRules.push(created)
      const { message: _message, button: _button, ...summary } = created
      return ok(summary)
    }
    case 'admin_smart_rule_toggle': {
      const ruleId = Number(params.rule_id)
      if (!Number.isSafeInteger(ruleId) || ruleId <= 0 || typeof params.active !== 'boolean') {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const rule = state.smartRules.find((item) => item.id === ruleId)
      if (!rule) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      rule.active = params.active
      const { message, button, ...summary } = rule
      return ok(summary)
    }
    case 'admin_smart_rule_run': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const ruleId = Number(params.rule_id)
      if (!Number.isSafeInteger(ruleId) || ruleId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (!state.smartRules.some((rule) => rule.id === ruleId)) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      return ok({ queued: state.users.length })
    }
    case 'admin_smart_rule_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const index = state.smartRules.findIndex((rule) => rule.id === Number(params.rule_id))
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      state.smartRules.splice(index, 1)
      return ok({ deleted: true })
    }
    case 'admin_departments_list':
      return ok({ items: state.departments })
    case 'admin_department_create': {
      const idsupport = String(params.idsupport ?? '').trim()
      const name = String(params.name ?? '').trim()
      if (!/^\d{1,20}$/.test(idsupport) || name.length < 1 || name.length > 600) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.departments.some((department) => department.name === name)) {
        return {
          __httpStatus: 409,
          body: { status: false, msg: 'department_exists', obj: [] },
        }
      }
      const department = { id: nextId(state.departments), idsupport, name }
      state.departments.push(department)
      return ok(department)
    }
    case 'admin_department_delete': {
      if (!String(params.idempotency_key ?? '').trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const departmentId = Number(params.department_id)
      if (!Number.isSafeInteger(departmentId) || departmentId <= 0) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      const index = state.departments.findIndex(
        (department) => department.id === departmentId,
      )
      if (index === -1) {
        return { __httpStatus: 404, body: { status: false, msg: 'not_found', obj: [] } }
      }
      state.departments.splice(index, 1)
      return ok({ deleted: true })
    }

    // --- admin broadcast composer + queue (Phase 2D2) -----------------------
    case 'admin_broadcast_meta':
      return ok(ADMIN_BROADCAST_META)
    case 'admin_broadcast_status':
      return ok({ ...state.broadcastQueue })
    case 'admin_broadcast_preview': {
      const type = String(params.type ?? '')
      const audience = String(params.audience ?? '')
      const agent = String(params.agent ?? '')
      const days = Number(params.days)
      if (
        !ADMIN_BROADCAST_META.types.includes(type) ||
        !ADMIN_BROADCAST_META.audiences.includes(audience) ||
        !ADMIN_BROADCAST_META.agents.includes(agent) ||
        !Number.isSafeInteger(days) ||
        days < 0 ||
        days > ADMIN_BROADCAST_META.max_days
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      return ok({ count: state.users.length })
    }
    case 'admin_broadcast_send': {
      if (typeof params.idempotency_key !== 'string' || !params.idempotency_key.trim()) {
        return {
          __httpStatus: 422,
          body: { status: false, msg: 'idempotency_key_required', obj: [] },
        }
      }
      const type = String(params.type ?? '')
      const audience = String(params.audience ?? '')
      const agent = String(params.agent ?? '')
      const days = Number(params.days)
      const message = String(params.message ?? '')
      const button = String(params.button ?? '')
      if (
        !ADMIN_BROADCAST_META.types.includes(type) ||
        !ADMIN_BROADCAST_META.audiences.includes(audience) ||
        !ADMIN_BROADCAST_META.agents.includes(agent) ||
        !Number.isSafeInteger(days) ||
        days < 0 ||
        days > ADMIN_BROADCAST_META.max_days ||
        (type !== 'unpinmessage' &&
          (message.length < 1 || message.length > ADMIN_BROADCAST_META.max_message_length)) ||
        !ADMIN_BROADCAST_META.buttons.includes(button)
      ) {
        return { __httpStatus: 422, body: { status: false, msg: 'invalid', obj: [] } }
      }
      if (state.broadcastSendConflictOnce) {
        // One-shot 409 without touching the queue: the client must keep the
        // confirm open and retry with the same stored idempotency key.
        state.broadcastSendConflictOnce = false
        return { __httpStatus: 409, body: { status: false, msg: 'conflict', obj: [] } }
      }
      state.broadcastQueue = {
        manual_active: true,
        manual_type: type,
        manual_remaining: state.users.length,
        smart_active: false,
        smart_rule_id: 0,
        smart_remaining: 0,
      }
      return ok({ queued: state.users.length })
    }
    case 'admin_broadcast_cancel': {
      const cancelled = state.broadcastQueue.manual_active
      // The post-cancel status refetch exposes the smart queue for the next assert.
      state.broadcastQueue = {
        manual_active: false,
        manual_type: '',
        manual_remaining: 0,
        smart_active: true,
        smart_rule_id: 1,
        smart_remaining: 1,
      }
      return ok({ cancelled })
    }
    case 'admin_smart_cancel': {
      const cancelled = state.broadcastQueue.smart_active
      state.broadcastQueue = {
        manual_active: false,
        manual_type: '',
        manual_remaining: 0,
        smart_active: false,
        smart_rule_id: 0,
        smart_remaining: 0,
      }
      return ok({ cancelled })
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
        // Slow destructive mutations so pending/disabled confirm states are observable.
        if (action === 'admin_service_hard_delete') await delay(900)
        else if (SLOW_ACTIONS.has(action)) await delay(600)
        const result = handleAction(action, params)
        if (result && typeof result === 'object' && '__httpStatus' in result) {
          return route.fulfill({ status: result.__httpStatus, json: result.body })
        }
        if (result && typeof result === 'object' && '__binary' in result) {
          return route.fulfill({
            status: 200,
            contentType: result.__binary,
            body: Buffer.from(result.base64, 'base64'),
          })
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
    const assertDisabledWhilePending = async (locator, message) => {
      let sawDisabled = false
      for (let attempt = 0; attempt < 25 && !sawDisabled; attempt += 1) {
        sawDisabled = await locator.isDisabled().catch(() => false)
        if (!sawDisabled) await delay(50)
      }
      assert.ok(sawDisabled, message)
    }
    // POST bodies and GET query strings both include the `actions` discriminator.
    const payloadOf = (request) => {
      const payload = { ...request.params }
      delete payload.actions
      return payload
    }
    // Stale toasts can satisfy successToast early, so wait for the expected
    // POST itself before asserting on its payload.
    const waitForPost = async (action, expected) => {
      let match
      for (let attempt = 0; attempt < 100 && !match; attempt += 1) {
        const latest = state.requests
          .filter((request) => request.action === action && request.method === 'POST')
          .at(-1)
        if (latest && Object.entries(expected).every(([key, value]) => latest.params[key] === value)) {
          match = latest
        } else {
          await delay(50)
        }
      }
      assert.ok(match, `${action} POST ${JSON.stringify(expected)} not observed`)
      return match
    }
    // GET counterpart of waitForPost: the preview is a GET whose params live
    // in the query string, and the harness has no GET helper.
    const waitForGet = async (action, expected, count = 1) => {
      let match
      for (let attempt = 0; attempt < 100 && !match; attempt += 1) {
        const matches = state.requests.filter(
          (request) =>
            request.action === action &&
            request.method === 'GET' &&
            Object.entries(expected).every(([key, value]) => request.params[key] === value),
        )
        if (matches.length >= count) match = matches.at(-1)
        else await delay(50)
      }
      assert.ok(match, `${action} GET ${JSON.stringify(expected)} (${count}) not observed`)
      return match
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

    await step('import entry lives on home and the /import screen submits a username import', async () => {
      await guest.goto(`${BASE_URL}/account`)
      await guest.locator('[data-testid="account-section-profile"]').waitFor()
      assert.equal(await guest.locator('[data-testid="import-sub"]').count(), 0, 'import card still on account')
      state.importEnabled = false
      await guest.goto(`${BASE_URL}/`)
      await guest.getByText('Wallet', { exact: true }).waitFor()
      assert.equal(await guest.locator('[data-testid="home-import-entry"]').count(), 0, 'disabled import still tiles home')
      state.importEnabled = true
      await guest.goto(`${BASE_URL}/`)
      await guest.locator('[data-testid="home-import-entry"]').click()
      await guest.waitForURL('**/import')
      const importCard = guest.locator('[data-testid="import-sub"]')
      await importCard.waitFor()
      await importCard.locator('#import-panel').selectOption('panel-1')
      await importCard.locator('[data-testid="import-mode-username"]').click()
      await importCard.locator('#import-username').fill('sub_alpha')
      await importCard.locator('[data-testid="import-submit"]').click()
      await guest.getByText('Submitted for approval.').waitFor()
      const lastImport = state.importSubmits.at(-1)
      assert.equal(lastImport.mode, 'username')
      assert.equal(lastImport.panel_name, 'panel-1')
      assert.equal(lastImport.username, 'sub_alpha')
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

      await en.locator('#admin-user-status-filter').selectOption('Active')
      await waitForGet('admin_users_list', { status: 'Active' })
      await en.locator('#admin-user-agent-filter').selectOption('n2')
      await waitForGet('admin_users_list', { status: 'Active', agent: 'n2' })
      await en.locator('#admin-user-customer-filter').selectOption('customer')
      await waitForGet('admin_users_list', { status: 'Active', agent: 'n2', customer: 'customer' })
      await en.locator('#admin-user-min-balance').fill('100000')
      await waitForGet('admin_users_list', { min_balance: '100000' })
      await en.locator('#admin-user-max-balance').fill('200000')
      await waitForGet('admin_users_list', { max_balance: '200000' })
      for (const id of ['#admin-user-status-filter', '#admin-user-agent-filter', '#admin-user-customer-filter']) {
        await en.locator(id).selectOption('all')
      }
      await en.locator('#admin-user-min-balance').fill('')
      await en.locator('#admin-user-max-balance').fill('')
      await list.getByText('alice', { exact: true }).waitFor()
      // The balance clears are debounced; waiting for bob (hidden by the
      // min-balance filter) proves the cleared query is the settled one
      // before the q search below starts its own debounce.
      await list.getByText('bob', { exact: true }).waitFor()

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

      await en.locator('[data-testid^="receipt-media-open-"]').first().click()
      await en.locator('[data-testid="receipt-media-image"]').waitFor()
      assert.ok(state.requests.some((request) => request.action === 'admin_receipt_media' && request.method === 'GET'))
      const noMediaRow = en.locator('[data-testid="admin-receipts"] li', { hasText: RECEIPTS[1].id_order })
      assert.equal(await noMediaRow.locator('[data-testid^="receipt-media-open-"]').count(), 0)
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)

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
    const openAdminTab = async (name) => {
      await en.goto(`${BASE_URL}/admin`)
      const tab = en.getByRole('tab', { name, exact: true })
      await tab.waitFor()
      await tab.click()
    }

    // ------------------------------------------------------------------
    // Catalog: products list -> create -> sale toggle -> group price
    // ------------------------------------------------------------------
    await step('catalog products list, create, sale toggle and group price flow', async () => {
      await openAdminTab('Catalog')
      const products = en.locator('[data-testid="admin-products"]')
      const starterRow = products.locator('[data-testid="admin-product-row"]', { hasText: 'Starter 30GB' })
      await starterRow.waitFor({ timeout: 15_000 })
      assert.ok(
        state.requests.some((request) => request.action === 'admin_products_list' && request.method === 'GET'),
        'admin_products_list GET not called',
      )
      await snap(en, 'task-11-admin-catalog-products')

      await products.locator('[data-testid="admin-products-create"]').click()
      await en.locator('#admin-product-name').waitFor()
      await en.locator('#admin-product-name').fill('Smoke Fiber 50GB')
      await en.locator('#admin-product-price').fill('150000')
      await en.locator('#admin-product-volume').fill('50')
      await en.locator('#admin-product-service-time').fill('45')
      assert.equal(await en.locator('#admin-product-location').inputValue(), 'panel-a')
      assert.equal(
        await en.locator('#admin-product-location option[value="/all"]').count(),
        1,
        'product create location must still offer /all',
      )
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      await products
        .locator('[data-testid="admin-product-row"]', { hasText: 'Smoke Fiber 50GB' })
        .waitFor({ timeout: 10_000 })
      const create = state.requests.find((request) => request.action === 'admin_product_create')
      assert.ok(create, 'admin_product_create not called')
      assert.equal(create.method, 'POST')
      assert.equal(create.params.name, 'Smoke Fiber 50GB')
      assert.equal(Number(create.params.price), 150000)
      assert.equal(Number(create.params.volume), 50)
      assert.equal(Number(create.params.service_time), 45)
      assert.equal(create.params.location, 'panel-a')
      assert.equal(create.params.agent, 'f')

      await starterRow.getByRole('button', { name: 'Disable sale', exact: true }).click()
      await successToast(en)
      await starterRow.getByRole('button', { name: 'Enable sale', exact: true }).waitFor({ timeout: 10_000 })
      const toggle = state.requests.find((request) => request.action === 'admin_product_toggle')
      assert.ok(toggle, 'admin_product_toggle not called')
      assert.equal(toggle.method, 'POST')
      assert.equal(Number(toggle.params.product_id), 101)
      assert.equal(toggle.params.field, 'sale')
      assert.equal(toggle.params.enabled, false)

      await products.locator('[data-testid="admin-products-group-price"]').click()
      const groupPanel = en.locator('#admin-group-panel')
      await groupPanel.waitFor()
      assert.equal(
        await groupPanel.locator('option[value="/all"]').count(),
        0,
        'group-price panel select must not offer /all',
      )
      assert.deepEqual(
        await groupPanel
          .locator('option')
          .evaluateAll((options) => options.map((option) => option.value)),
        ['panel-a', 'panel-b'],
        'group-price panel select must list only concrete panels',
      )
      assert.equal(await groupPanel.inputValue(), 'panel-a')
      await groupPanel.selectOption('panel-a')
      await en.locator('#admin-group-agent').selectOption('f')
      await en.locator('#admin-group-direction').selectOption('increase')
      await en.locator('#admin-group-mode').selectOption('percent')
      await en.locator('#admin-group-amount').fill('15')
      await topDialog(en).getByRole('button', { name: 'Apply price change', exact: true }).click()
      const groupDialog = topDialog(en)
      await groupDialog.getByText('15 (Percent)', { exact: false }).waitFor()
      const groupConfirm = groupDialog.getByRole('button', { name: 'Apply price change', exact: true })
      await groupConfirm.click()
      await assertDisabledWhilePending(groupConfirm, 'group-price confirm must be disabled while pending')
      await successToast(en)
      await waitDialogs(en, 0)
      await starterRow.getByText('138,000', { exact: false }).first().waitFor({ timeout: 10_000 })
      const groupCall = state.requests.find((request) => request.action === 'admin_products_group_price')
      assert.ok(groupCall, 'admin_products_group_price not called')
      assert.equal(groupCall.method, 'POST')
      assert.equal(groupCall.params.panel_name, 'panel-a')
      assert.equal(groupCall.params.agent, 'f')
      assert.equal(groupCall.params.direction, 'increase')
      assert.equal(groupCall.params.mode, 'percent')
      assert.equal(Number(groupCall.params.amount), 15)
      assert.ok(
        typeof groupCall.params.idempotency_key === 'string' && groupCall.params.idempotency_key.trim(),
        'group price must send a non-empty string idempotency_key',
      )
    })

    // ------------------------------------------------------------------
    // Catalog: product edit + keyed product delete
    // ------------------------------------------------------------------
    await step('catalog product edit and keyed delete flow', async () => {
      await openAdminTab('Catalog')
      const products = en.locator('[data-testid="admin-products"]')
      const createdRow = products.locator('[data-testid="admin-product-row"]', {
        hasText: 'Smoke Fiber 50GB',
      })
      await createdRow.waitFor({ timeout: 15_000 })
      await createdRow.getByRole('button', { name: 'Edit', exact: true }).click()
      await en.locator('#admin-product-name').waitFor()
      assert.equal(await en.locator('#admin-product-name').inputValue(), 'Smoke Fiber 50GB')
      await en.locator('#admin-product-name').fill('Smoke Fiber 60GB')
      await en.locator('#admin-product-price').fill('180000')
      await en.locator('#admin-product-volume').fill('60')
      await en.locator('#admin-product-service-time').fill('45')
      await en.locator('#admin-product-location').selectOption('panel-b')
      await en.locator('#admin-product-agent').selectOption('n')
      await en.locator('#admin-product-category').selectOption('VIP')
      await en.locator('#admin-product-data-limit-reset').fill('30d')
      await en.locator('#admin-product-note').fill('edited in smoke')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const editedRow = products.locator('[data-testid="admin-product-row"]', {
        hasText: 'Smoke Fiber 60GB',
      })
      await editedRow.waitFor({ timeout: 10_000 })
      await editedRow.getByText('180,000', { exact: false }).first().waitFor()
      await editedRow.getByText('panel-b', { exact: false }).waitFor()
      await editedRow.getByText('VIP', { exact: false }).waitFor()
      const update = state.requests.find((request) => request.action === 'admin_product_update')
      assert.ok(update, 'admin_product_update not called')
      assert.equal(update.method, 'POST')
      assert.equal(Number(update.params.product_id), 103)
      assert.equal(update.params.name, 'Smoke Fiber 60GB')
      assert.equal(Number(update.params.price), 180000)
      assert.equal(Number(update.params.volume), 60)
      assert.equal(Number(update.params.service_time), 45)
      assert.equal(update.params.location, 'panel-b')
      assert.equal(update.params.agent, 'n')
      assert.equal(update.params.category, 'VIP')
      assert.equal(update.params.data_limit_reset, '30d')
      assert.equal(update.params.note, 'edited in smoke')

      await editedRow.getByRole('button', { name: 'Delete', exact: true }).click()
      const deleteDialog = topDialog(en)
      await deleteDialog.getByText('Smoke Fiber 60GB', { exact: false }).waitFor()
      const deleteButton = deleteDialog.getByRole('button', { name: 'Delete', exact: true })
      await deleteButton.click()
      await assertDisabledWhilePending(
        deleteButton,
        'product delete confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await editedRow.waitFor({ state: 'detached' })
      const deleteCall = state.requests.find((request) => request.action === 'admin_product_delete')
      assert.ok(deleteCall, 'admin_product_delete not called')
      assert.equal(deleteCall.method, 'POST')
      assert.equal(Number(deleteCall.params.product_id), 103)
      assert.ok(
        typeof deleteCall.params.idempotency_key === 'string' && deleteCall.params.idempotency_key.trim(),
        'product delete must send a non-empty string idempotency_key',
      )
    })

    // ------------------------------------------------------------------
    // Catalog: categories rename + in-use delete refusal
    // ------------------------------------------------------------------
    await step('catalog category rename fans out and in-use delete shows the 409 error', async () => {
      await openAdminTab('Catalog')
      const categories = en.locator('[data-testid="admin-categories"]')
      const categoryRow = categories.locator('[data-testid="admin-category-row"]', { hasText: 'General' })
      await categoryRow.waitFor({ timeout: 15_000 })
      await categoryRow.getByRole('button', { name: 'Edit', exact: true }).click()
      await en.locator('#admin-category-remark').waitFor()
      assert.equal(await en.locator('#admin-category-remark').inputValue(), 'General')
      await en.locator('#admin-category-remark').fill('General Plus')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const renamedRow = categories.locator('[data-testid="admin-category-row"]', {
        hasText: 'General Plus',
      })
      await renamedRow.waitFor({ timeout: 10_000 })
      const update = state.requests.find((request) => request.action === 'admin_category_update')
      assert.ok(update, 'admin_category_update not called')
      assert.equal(update.method, 'POST')
      assert.equal(Number(update.params.category_id), 11)
      assert.equal(update.params.remark, 'General Plus')

      await renamedRow.getByRole('button', { name: 'Delete', exact: true }).click()
      const deleteDialog = topDialog(en)
      await deleteDialog.getByText('General Plus', { exact: false }).waitFor()
      const categoryDelete = deleteDialog.getByRole('button', { name: 'Delete', exact: true })
      await categoryDelete.click()
      await assertDisabledWhilePending(
        categoryDelete,
        'category delete confirm must be disabled while pending',
      )
      await deleteDialog
        .getByText('This category is still used by products and cannot be deleted.', { exact: true })
        .waitFor()
      assert.equal(await dialogCount(en), 1, 'category delete confirm must stay open after 409')
      const deleteCall = state.requests.find((request) => request.action === 'admin_category_delete')
      assert.ok(deleteCall, 'admin_category_delete not called')
      assert.equal(deleteCall.method, 'POST')
      assert.equal(Number(deleteCall.params.category_id), 11)
      assert.ok(
        typeof deleteCall.params.idempotency_key === 'string' && deleteCall.params.idempotency_key.trim(),
        'category delete must send a non-empty string idempotency_key',
      )
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    // ------------------------------------------------------------------
    // Catalog: gift codes create, keyed 409 retry delete with same key
    // ------------------------------------------------------------------
    await step('catalog gift code create and keyed delete retry reuses the same key after 409', async () => {
      await openAdminTab('Catalog')
      const giftcodes = en.locator('[data-testid="admin-giftcodes"]')
      await giftcodes
        .locator('[data-testid="admin-giftcode-row"]', { hasText: 'GIFTSTART' })
        .waitFor({ timeout: 15_000 })
      await giftcodes.locator('[data-testid="admin-giftcodes-create"]').click()
      await en.locator('#admin-giftcode-code').waitFor()
      await en.locator('#admin-giftcode-code').fill('SMOKEGIFT')
      await en.locator('#admin-giftcode-price').fill('50000')
      await en.locator('#admin-giftcode-limit').fill('5')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const newGiftRow = giftcodes.locator('[data-testid="admin-giftcode-row"]', { hasText: 'SMOKEGIFT' })
      await newGiftRow.waitFor({ timeout: 10_000 })
      const create = state.requests.find((request) => request.action === 'admin_giftcodes_create')
      assert.ok(create, 'admin_giftcodes_create not called')
      assert.equal(create.method, 'POST')
      assert.equal(create.params.code, 'SMOKEGIFT')
      assert.equal(Number(create.params.price), 50000)
      assert.equal(Number(create.params.limit_use), 5)

      await newGiftRow.locator('button').first().click()
      const detail = en.locator('[data-testid="admin-giftcode-detail"]')
      await detail.waitFor()
      assert.ok(
        state.requests.some(
          (request) =>
            request.action === 'admin_giftcodes_detail' &&
            request.method === 'GET' &&
            Number(request.params.giftcode_id) === 303,
        ),
        'admin_giftcodes_detail GET not called for the created id',
      )
      await detail.getByRole('button', { name: 'Delete gift code', exact: true }).click()
      const confirmDialog = topDialog(en)
      await confirmDialog.getByText('SMOKEGIFT', { exact: false }).waitFor()
      const deleteButton = confirmDialog.getByRole('button', { name: 'Delete', exact: true })
      await deleteButton.click()
      await assertDisabledWhilePending(
        deleteButton,
        'gift-code delete confirm must be disabled while pending',
      )
      await en.getByText('conflict', { exact: true }).first().waitFor()
      assert.equal(await dialogCount(en), 2, 'gift-code detail and confirm must stay open after 409')
      assert.equal(
        await deleteButton.isDisabled(),
        false,
        'gift-code delete confirm must re-enable after the 409 for retry',
      )
      await deleteButton.click()
      await assertDisabledWhilePending(
        deleteButton,
        'gift-code delete retry confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await newGiftRow.waitFor({ state: 'detached' })
      const deletes = state.requests.filter((request) => request.action === 'admin_giftcodes_delete')
      assert.equal(deletes.length, 2, 'expected exactly two gift-code delete attempts')
      assert.ok(deletes.every((request) => request.method === 'POST'))
      assert.ok(deletes.every((request) => Number(request.params.giftcode_id) === 303))
      assert.ok(
        typeof deletes[0].params.idempotency_key === 'string' &&
          deletes[0].params.idempotency_key.trim(),
        'gift-code delete must send a non-empty string idempotency_key',
      )
      assert.equal(
        deletes[1].params.idempotency_key,
        deletes[0].params.idempotency_key,
        'retry after 409 must reuse the same idempotency_key',
      )
    })

    // ------------------------------------------------------------------
    // Catalog: discount codes create/delete
    // ------------------------------------------------------------------
    await step('catalog discount code create and delete flow', async () => {
      await openAdminTab('Catalog')
      const discounts = en.locator('[data-testid="admin-discounts"]')
      await discounts
        .locator('[data-testid="admin-discount-row"]', { hasText: 'WELCOME10' })
        .waitFor({ timeout: 15_000 })
      await discounts.locator('[data-testid="admin-discounts-create"]').click()
      await en.locator('#admin-discount-code').waitFor()
      await en.locator('#admin-discount-code').fill('SMOKE20')
      await en.locator('#admin-discount-percent').fill('20')
      await en.locator('#admin-discount-limit').fill('10')
      await en.locator('#admin-discount-agent').selectOption('f')
      await en.locator('#admin-discount-use-first').selectOption('0')
      await en.locator('#admin-discount-use-user').fill('2')
      await en.locator('#admin-discount-product').fill('all')
      await en.locator('#admin-discount-panel').fill('/all')
      await en.locator('#admin-discount-hours').fill('24')
      await en.locator('#admin-discount-type').selectOption('all')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const newDiscountRow = discounts.locator('[data-testid="admin-discount-row"]', {
        hasText: 'SMOKE20',
      })
      await newDiscountRow.waitFor({ timeout: 10_000 })
      const create = state.requests.find((request) => request.action === 'admin_discounts_create')
      assert.ok(create, 'admin_discounts_create not called')
      assert.equal(create.method, 'POST')
      assert.equal(create.params.code, 'SMOKE20')
      assert.equal(Number(create.params.percent), 20)
      assert.equal(Number(create.params.limit_use), 10)
      assert.equal(create.params.agent, 'f')
      assert.equal(create.params.use_first, '0')
      assert.equal(Number(create.params.use_user), 2)
      assert.equal(create.params.product_code, 'all')
      assert.equal(create.params.panel_code, '/all')
      assert.equal(Number(create.params.hours), 24)
      assert.equal(create.params.type, 'all')

      await newDiscountRow.locator('button').first().click()
      const detail = en.locator('[data-testid="admin-discount-detail"]')
      await detail.waitFor()
      assert.ok(
        state.requests.some(
          (request) =>
            request.action === 'admin_discounts_detail' &&
            request.method === 'GET' &&
            Number(request.params.discount_id) === 403,
        ),
        'admin_discounts_detail GET not called for the created id',
      )
      await en.locator('#admin-discount-update-hours').fill('48')
      await en.locator('#admin-discount-update-limit').fill('15')
      await detail.getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await detail.getByText('15', { exact: true }).waitFor({ timeout: 10_000 })
      const updateCall = state.requests.find((request) => request.action === 'admin_discounts_update')
      assert.ok(updateCall, 'admin_discounts_update not called')
      assert.equal(updateCall.method, 'POST')
      assert.equal(Number(updateCall.params.discount_id), 403)
      assert.equal(Number(updateCall.params.hours), 48)
      assert.equal(Number(updateCall.params.limit_use), 15)

      await detail.getByRole('button', { name: 'Delete discount code', exact: true }).click()
      const confirmDialog = topDialog(en)
      await confirmDialog.getByText('SMOKE20', { exact: false }).waitFor()
      const deleteButton = confirmDialog.getByRole('button', { name: 'Delete', exact: true })
      await deleteButton.click()
      await assertDisabledWhilePending(
        deleteButton,
        'discount delete confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await newDiscountRow.waitFor({ state: 'detached' })
      const deleteCall = state.requests.find((request) => request.action === 'admin_discounts_delete')
      assert.ok(deleteCall, 'admin_discounts_delete not called')
      assert.equal(deleteCall.method, 'POST')
      assert.equal(Number(deleteCall.params.discount_id), 403)
      assert.ok(
        typeof deleteCall.params.idempotency_key === 'string' && deleteCall.params.idempotency_key.trim(),
        'discount delete must send a non-empty string idempotency_key',
      )
    })

    // ------------------------------------------------------------------
    // Support: ticket list -> detail -> reply -> close confirm
    // ------------------------------------------------------------------
    await step('support ticket list, detail, reply and close confirm flow', async () => {
      await openAdminTab('Support')
      const tickets = en.locator('[data-testid="admin-tickets"]')
      const tracking = '9f8e7d6c5b4a39281706f5e4d3c2b1a0'
      const ticketRow = tickets.locator('[data-testid="admin-ticket-row"]', { hasText: tracking })
      await ticketRow.waitFor({ timeout: 15_000 })
      assert.ok(
        state.requests.some((request) => request.action === 'admin_tickets_list' && request.method === 'GET'),
        'admin_tickets_list GET not called',
      )
      await snap(en, 'task-11-admin-support')

      await ticketRow.locator('button').first().click()
      const detail = en.locator('[data-testid="admin-ticket-detail"]')
      await detail.waitFor()
      await detail.getByText('My connection drops every hour', { exact: true }).waitFor()
      assert.ok(
        state.requests.some(
          (request) =>
            request.action === 'admin_ticket_detail' &&
            request.method === 'GET' &&
            request.params.tracking === tracking,
        ),
        'admin_ticket_detail GET not called with the hex tracking token',
      )
      const replyText = 'We reset your route; please retry.'
      await en.locator('#admin-ticket-reply').fill(replyText)
      await detail.getByRole('button', { name: 'Send reply', exact: true }).click()
      await successToast(en)
      await detail.getByText('Answered', { exact: true }).waitFor({ timeout: 10_000 })
      await detail.getByText(replyText, { exact: true }).waitFor()
      const reply = state.requests.find((request) => request.action === 'admin_ticket_reply')
      assert.ok(reply, 'admin_ticket_reply not called')
      assert.equal(reply.method, 'POST')
      assert.equal(reply.params.tracking, tracking)
      assert.equal(reply.params.text, replyText)

      await detail.getByRole('button', { name: 'Close ticket', exact: true }).click()
      const closeDialog = topDialog(en)
      await closeDialog
        .getByText(
          'This ticket will be closed and the customer will not be able to reply in it. This cannot be undone.',
          { exact: false },
        )
        .waitFor()
      const closeButton = closeDialog.getByRole('button', { name: 'Close ticket', exact: true })
      await closeButton.click()
      await assertDisabledWhilePending(
        closeButton,
        'close-ticket confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 1)
      await detail.getByText('Closed', { exact: true }).waitFor({ timeout: 10_000 })
      const close = state.requests.find((request) => request.action === 'admin_ticket_close')
      assert.ok(close, 'admin_ticket_close not called')
      assert.equal(close.method, 'POST')
      assert.equal(close.params.tracking, tracking)
      await snap(en, 'task-11-admin-support-closed')
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    // ------------------------------------------------------------------
    // Settings: allow-listed feature toggle write
    // ------------------------------------------------------------------
    await step('settings tab loads allow-listed maps and toggles delete_service', async () => {
      await openAdminTab('Settings')
      const settings = en.locator('[data-testid="admin-settings"]')
      await settings.waitFor()
      await settings.getByText('Feature settings', { exact: true }).waitFor()
      const deleteToggle = settings.locator(
        '[data-testid="admin-setting-miniapp_features-delete_service"]',
      )
      await deleteToggle.waitFor()
      await settings.locator('[data-testid="admin-setting-feature_switch-statusbot"]').waitFor()
      await settings.locator('[data-testid="admin-setting-cron_feature-day"]').waitFor()
      assert.equal(await deleteToggle.getAttribute('aria-checked'), 'false')
      assert.equal(
        await settings
          .locator('[data-testid="admin-setting-miniapp_features-auto_renew"]')
          .getAttribute('aria-checked'),
        'false',
      )
      const getCall = state.requests.find(
        (request) => request.action === 'admin_settings_get' && request.method === 'GET',
      )
      assert.ok(getCall, 'admin_settings_get GET not called')
      assert.deepEqual(payloadOf(getCall), {})

      await deleteToggle.click()
      await en.waitForFunction(
        (selector) =>
          document.querySelector(selector)?.getAttribute('aria-checked') === 'true',
        '[data-testid="admin-setting-miniapp_features-delete_service"]',
      )
      await successToast(en)
      const setCall = state.requests.find((request) => request.action === 'admin_settings_set')
      assert.ok(setCall, 'admin_settings_set not called')
      assert.equal(setCall.method, 'POST')
      assert.deepEqual(payloadOf(setCall), {
        group: 'miniapp_features',
        key: 'delete_service',
        enabled: true,
      })
      assert.equal(state.settings.miniapp_features.delete_service, true, 'mock settings state must mutate')
      assert.equal(await deleteToggle.getAttribute('aria-checked'), 'true')
    })

    // ------------------------------------------------------------------
    // Content: initial reads + report channel failure/retry
    // ------------------------------------------------------------------
    await step('content tab loads all four sections and report channel failure retries cleanly', async () => {
      await openAdminTab('Content')
      const botTextsSection = en.locator('[data-testid="admin-bot-texts"]')
      const articlesSection = en.locator('[data-testid="admin-articles"]')
      const appButtonsSection = en.locator('[data-testid="admin-app-buttons"]')
      const channelsSection = en.locator('[data-testid="admin-channels"]')
      await botTextsSection.waitFor()
      await articlesSection.waitFor()
      await appButtonsSection.waitFor()
      await channelsSection.waitFor()
      await botTextsSection
        .locator('[data-testid="admin-bot-text-row"]')
        .first()
        .waitFor({ timeout: 15_000 })
      await articlesSection
        .locator('[data-testid="admin-article-row"]', { hasText: 'Getting started' })
        .waitFor()
      await appButtonsSection
        .locator('[data-testid="admin-app-button-row"]', { hasText: 'Website' })
        .waitFor()
      await channelsSection
        .locator('[data-testid="admin-channel-row"]', { hasText: 'Main' })
        .waitFor()
      for (const [action, expectedPayload] of [
        ['admin_bot_texts_get', { lang: 'fa' }],
        ['admin_articles_list', { page: '1', limit: '10' }],
        ['admin_app_buttons_list', { page: '1', limit: '10' }],
        ['admin_channels_list', {}],
      ]) {
        const call = state.requests.find(
          (request) => request.action === action && request.method === 'GET',
        )
        assert.ok(call, `${action} GET not called`)
        assert.deepEqual(payloadOf(call), expectedPayload, `${action} GET params mismatch`)
      }

      const report = en.locator('[data-testid="admin-report-channel"]')
      const reportInput = en.locator('#admin-report-channel-id')
      await reportInput.waitFor()
      await reportInput.fill('-1001234567890')
      const saveReport = report.getByRole('button', { name: 'Save report channel', exact: true })
      await saveReport.click()
      const reportError = report.getByRole('alert')
      await reportError.waitFor()
      assert.equal(
        (await reportError.textContent())?.trim(),
        'Could not sync the report channel with Telegram; the report channel was not changed.',
      )
      assert.equal(
        await en.getByText('Operation complete', { exact: true }).count(),
        0,
        'report channel 502 must not show a success toast',
      )
      assert.equal(state.reportChannel, '', 'failed report channel sync must not change the stored value')
      let reportCalls = state.requests.filter((request) => request.action === 'admin_report_channel_set')
      assert.equal(reportCalls.length, 1, 'expected first report channel attempt')
      assert.equal(reportCalls[0].method, 'POST')
      assert.deepEqual(payloadOf(reportCalls[0]), { channel_id: '-1001234567890' })

      await saveReport.click()
      await successToast(en)
      await report.getByText('-1001234567890', { exact: true }).waitFor()
      assert.equal(await report.locator('[role="alert"]').count(), 0, 'retry success must clear inline error')
      reportCalls = state.requests.filter((request) => request.action === 'admin_report_channel_set')
      assert.equal(reportCalls.length, 2, 'expected failed + retry report channel attempts')
      for (const call of reportCalls) {
        assert.equal(call.method, 'POST')
        assert.deepEqual(payloadOf(call), { channel_id: '-1001234567890' })
      }
      assert.equal(state.reportChannel, '-1001234567890')
    })

    // ------------------------------------------------------------------
    // Content: bot texts edit + reset
    // ------------------------------------------------------------------
    await step('content bot texts edit saves override then reset sends 0', async () => {
      await openAdminTab('Content')
      const section = en.locator('[data-testid="admin-bot-texts"]')
      const row = section.locator('[data-testid="admin-bot-text-row"]', { hasText: 'users.text_start' })
      await row.waitFor({ timeout: 15_000 })
      assert.ok(
        state.requests.some(
          (request) => request.action === 'admin_bot_texts_get' && request.method === 'GET',
        ),
        'admin_bot_texts_get GET not called',
      )

      await row.getByRole('button', { name: 'Edit', exact: true }).click()
      await en.locator('#admin-bot-text-value').waitFor()
      assert.equal(await en.locator('#admin-bot-text-value').inputValue(), 'Default welcome text')
      await en.locator('#admin-bot-text-value').fill('Smoke welcome override')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      await row.getByText('Smoke welcome override', { exact: true }).waitFor()
      await row.getByText('Overridden', { exact: true }).waitFor()
      let calls = state.requests.filter((request) => request.action === 'admin_bot_texts_set')
      assert.equal(calls.length, 1)
      assert.equal(calls[0].method, 'POST')
      assert.deepEqual(payloadOf(calls[0]), {
        lang: 'fa',
        key: 'users.text_start',
        text: 'Smoke welcome override',
      })
      assert.equal(state.botTextOverrides.fa?.users?.text_start, 'Smoke welcome override')

      await row.getByRole('button', { name: 'Edit', exact: true }).click()
      await en.locator('#admin-bot-text-value').waitFor()
      assert.equal(await en.locator('#admin-bot-text-value').inputValue(), 'Smoke welcome override')
      await topDialog(en).getByRole('button', { name: 'Reset', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      await row.getByText('Default welcome text', { exact: true }).waitFor()
      assert.equal(
        await row.getByText('Overridden', { exact: true }).count(),
        0,
        'reset must clear the override badge',
      )
      calls = state.requests.filter((request) => request.action === 'admin_bot_texts_set')
      assert.equal(calls.length, 2)
      assert.equal(calls[1].method, 'POST')
      assert.deepEqual(payloadOf(calls[1]), {
        lang: 'fa',
        key: 'users.text_start',
        text: '0',
      })
      assert.deepEqual(state.botTextOverrides, {}, 'reset must prune the override leaf')
    })

    // ------------------------------------------------------------------
    // Content: keyboard edit, 422 retry, save + reset
    // ------------------------------------------------------------------
    await step('admin keyboard: edit, 422 retry, save and reset', async () => {
      await openAdminTab('Content')
      const section = en.locator('[data-testid="admin-keyboard"]')
      const preview = section.locator('[data-testid="admin-keyboard-preview"]')
      await section.waitFor({ timeout: 15_000 })
      const readCall = await waitForGet('admin_keyboard_get', { lang: 'en' })
      assert.deepEqual(Object.keys(payloadOf(readCall)).sort(), ['lang'], 'read sends lang only')
      assert.equal(await section.locator('[data-testid="admin-keyboard-row"]').count(), 2, 'stored rows render')
      assert.equal(await preview.locator('[data-testid="admin-keyboard-button"]').count(), 3, 'stored buttons preview')

      const firstRow = section.locator('[data-testid="admin-keyboard-row"]').first()
      await firstRow.getByRole('combobox').selectOption('text_help')
      await firstRow.locator('[data-testid="admin-keyboard-button"]', { hasText: 'Help' }).waitFor()
      await firstRow.locator('[data-testid="admin-keyboard-button"]', { hasText: 'Help' }).getByRole('button', { name: 'Move left' }).click()
      await firstRow.locator('[data-testid="admin-keyboard-button"]', { hasText: 'Extend' }).getByRole('button', { name: 'Remove button' }).click()

      await section.getByRole('button', { name: 'Add row' }).click()
      const newRow = section.locator('[data-testid="admin-keyboard-row"]').last()
      await newRow.getByRole('combobox').selectOption('text_usertest')

      const save = section.getByRole('button', { name: 'Save keyboard' })
      await save.click()
      await preview.getByRole('alert').waitFor()
      assert.ok(state.requests.some((request) => request.action === 'admin_keyboard_set'), 'first save attempted')
      await save.click()
      await successToast(en)
      let calls = state.requests.filter((request) => request.action === 'admin_keyboard_set')
      assert.equal(calls.length, 2, 'failed save is retried')
      assert.equal(calls[0].method, 'POST')
      assert.deepEqual(payloadOf(calls[0]), {
        keyboard: [['text_sell', 'text_help'], ['text_support'], ['text_usertest']],
        lang: 'en',
      })
      assert.deepEqual(payloadOf(calls[1]), payloadOf(calls[0]), 'retry sends the same layout')

      await section.getByRole('button', { name: 'Reset to default' }).click()
      assert.equal(await preview.locator('[data-testid="admin-keyboard-button"]').count(), ADMIN_KEYBOARD.defaults.flat().length, 'reset restores the seed rows')
      await save.click()
      // A stale success toast can satisfy successToast early; wait for the
      // third POST itself before reading calls[2].
      for (let attempt = 0; attempt < 100 && state.requests.filter((request) => request.action === 'admin_keyboard_set').length < 3; attempt += 1) {
        await delay(50)
      }
      calls = state.requests.filter((request) => request.action === 'admin_keyboard_set')
      assert.equal(calls.length, 3, 'reset save attempted')
      await successToast(en)
      assert.deepEqual(payloadOf(calls[2]), { keyboard: ADMIN_KEYBOARD.defaults, lang: 'en' })
      for (const call of calls) {
        assert.deepEqual(Object.keys(payloadOf(call)).sort(), ['keyboard', 'lang'], 'labels never round-trip')
      }
    })

    // ------------------------------------------------------------------
    // Content: articles create/edit + keyed delete retry
    // ------------------------------------------------------------------
    await step('content articles create, edit, and keyed delete retry reuses the same key after 409', async () => {
      await openAdminTab('Content')
      const section = en.locator('[data-testid="admin-articles"]')
      await section
        .locator('[data-testid="admin-article-row"]', { hasText: 'Getting started' })
        .waitFor({ timeout: 15_000 })
      await section
        .locator('[data-testid="admin-article-row"]', { hasText: 'Router setup' })
        .waitFor()
      assert.ok(
        state.requests.some(
          (request) => request.action === 'admin_articles_list' && request.method === 'GET',
        ),
        'admin_articles_list GET not called',
      )

      await section.locator('[data-testid="admin-articles-create"]').click()
      await en.locator('#admin-article-name').waitFor()
      assert.equal(await en.locator('#admin-article-type').inputValue(), 'text')
      await en.locator('#admin-article-name').fill('Smoke article')
      await en.locator('#admin-article-category').fill('Guides')
      await en.locator('#admin-article-description').fill('Created for smoke coverage')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const createdRow = section.locator('[data-testid="admin-article-row"]', {
        hasText: 'Smoke article',
      })
      await createdRow.waitFor({ timeout: 10_000 })
      const create = state.requests.find((request) => request.action === 'admin_article_create')
      assert.ok(create, 'admin_article_create not called')
      assert.equal(create.method, 'POST')
      assert.deepEqual(payloadOf(create), {
        name: 'Smoke article',
        category: 'Guides',
        type_media: 'text',
        description: 'Created for smoke coverage',
      })
      assert.equal(
        state.articles.some((item) => item.id === 603 && item.name === 'Smoke article'),
        true,
        'article create must append the new row',
      )

      await createdRow.getByRole('button', { name: 'Edit', exact: true }).click()
      await en.locator('#admin-article-name').waitFor()
      assert.equal(await en.locator('#admin-article-name').inputValue(), 'Smoke article')
      await en.locator('#admin-article-name').fill('Smoke article updated')
      await en.locator('#admin-article-description').fill('Updated for smoke coverage')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const editedRow = section.locator('[data-testid="admin-article-row"]', {
        hasText: 'Smoke article updated',
      })
      await editedRow.waitFor({ timeout: 10_000 })
      await editedRow.getByText('Guides', { exact: true }).waitFor()
      const update = state.requests.find((request) => request.action === 'admin_article_update')
      assert.ok(update, 'admin_article_update not called')
      assert.equal(update.method, 'POST')
      assert.deepEqual(payloadOf(update), {
        article_id: 603,
        name: 'Smoke article updated',
        description: 'Updated for smoke coverage',
      })

      await editedRow.getByRole('button', { name: 'Delete', exact: true }).click()
      const confirmDialog = topDialog(en)
      await confirmDialog.getByText('Smoke article updated', { exact: false }).waitFor()
      const confirmButton = confirmDialog.getByRole('button', { name: 'Delete', exact: true })
      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'article delete confirm must be disabled while pending',
      )
      await confirmDialog.getByText('This item has already been deleted.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'article delete confirm must stay open after 409')
      assert.equal(
        await confirmButton.isDisabled(),
        false,
        'article delete confirm must re-enable after the 409 for retry',
      )
      assert.equal(
        state.articles.some((item) => item.id === 603),
        true,
        'first 409 attempt must not mutate the articles state',
      )
      let deletes = state.requests.filter((request) => request.action === 'admin_article_delete')
      assert.equal(deletes.length, 1, 'expected first article delete attempt')
      assert.equal(deletes[0].method, 'POST')
      const firstDeletePayload = payloadOf(deletes[0])
      assert.deepEqual(Object.keys(firstDeletePayload).sort(), ['article_id', 'idempotency_key'])
      assert.equal(Number(firstDeletePayload.article_id), 603)
      assert.ok(
        typeof firstDeletePayload.idempotency_key === 'string' &&
          firstDeletePayload.idempotency_key.trim(),
        'article delete must send a non-empty string idempotency_key',
      )

      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'article delete retry confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await editedRow.waitFor({ state: 'detached' })
      deletes = state.requests.filter((request) => request.action === 'admin_article_delete')
      assert.equal(deletes.length, 2, 'expected exactly two article delete attempts')
      const secondDeletePayload = payloadOf(deletes[1])
      assert.deepEqual(secondDeletePayload, firstDeletePayload)
      assert.equal(
        secondDeletePayload.idempotency_key,
        firstDeletePayload.idempotency_key,
        'article delete retry after 409 must reuse the same idempotency_key',
      )
      assert.deepEqual(
        state.articles.map((item) => item.id),
        [601, 602],
        'article delete must remove only the created row',
      )
    })

    // ------------------------------------------------------------------
    // Content: app buttons create/edit + keyed delete retry
    // ------------------------------------------------------------------
    await step('content app buttons create, edit, and keyed delete retry reuses the same key after 409', async () => {
      await openAdminTab('Content')
      const section = en.locator('[data-testid="admin-app-buttons"]')
      await section
        .locator('[data-testid="admin-app-button-row"]', { hasText: 'Website' })
        .waitFor({ timeout: 15_000 })
      await section.getByText('https://example.com', { exact: true }).waitFor()
      assert.ok(
        state.requests.some(
          (request) => request.action === 'admin_app_buttons_list' && request.method === 'GET',
        ),
        'admin_app_buttons_list GET not called',
      )

      await section.locator('[data-testid="admin-app-buttons-create"]').click()
      await en.locator('#admin-app-button-name').waitFor()
      await en.locator('#admin-app-button-name').fill('Smoke button')
      await en.locator('#admin-app-button-link').fill('https://example.org/smoke')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const createdRow = section.locator('[data-testid="admin-app-button-row"]', {
        hasText: 'Smoke button',
      })
      await createdRow.waitFor({ timeout: 10_000 })
      const create = state.requests.find((request) => request.action === 'admin_app_button_create')
      assert.ok(create, 'admin_app_button_create not called')
      assert.equal(create.method, 'POST')
      assert.deepEqual(payloadOf(create), {
        name: 'Smoke button',
        link: 'https://example.org/smoke',
      })
      assert.equal(
        state.appButtons.some((item) => item.id === 702 && item.name === 'Smoke button'),
        true,
        'app button create must append the new row',
      )

      await createdRow.getByRole('button', { name: 'Edit', exact: true }).click()
      await en.locator('#admin-app-button-name').waitFor()
      assert.equal(await en.locator('#admin-app-button-name').inputValue(), 'Smoke button')
      assert.equal(
        await en.locator('#admin-app-button-link').inputValue(),
        'https://example.org/smoke',
      )
      await en.locator('#admin-app-button-name').fill('Smoke button updated')
      await en.locator('#admin-app-button-link').fill('https://example.org/updated')
      await topDialog(en).getByRole('button', { name: 'Save', exact: true }).click()
      await successToast(en)
      await waitDialogs(en, 0)
      const editedRow = section.locator('[data-testid="admin-app-button-row"]', {
        hasText: 'Smoke button updated',
      })
      await editedRow.waitFor({ timeout: 10_000 })
      await editedRow.getByText('https://example.org/updated', { exact: true }).waitFor()
      const update = state.requests.find((request) => request.action === 'admin_app_button_update')
      assert.ok(update, 'admin_app_button_update not called')
      assert.equal(update.method, 'POST')
      assert.deepEqual(payloadOf(update), {
        button_id: 702,
        name: 'Smoke button updated',
        link: 'https://example.org/updated',
      })

      await editedRow.getByRole('button', { name: 'Delete', exact: true }).click()
      const confirmDialog = topDialog(en)
      await confirmDialog.getByText('Smoke button updated', { exact: false }).waitFor()
      const confirmButton = confirmDialog.getByRole('button', { name: 'Delete', exact: true })
      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'app button delete confirm must be disabled while pending',
      )
      await confirmDialog.getByText('This item has already been deleted.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'app button delete confirm must stay open after 409')
      assert.equal(
        await confirmButton.isDisabled(),
        false,
        'app button delete confirm must re-enable after the 409 for retry',
      )
      assert.equal(
        state.appButtons.some((item) => item.id === 702),
        true,
        'first 409 attempt must not mutate the app buttons state',
      )
      let deletes = state.requests.filter((request) => request.action === 'admin_app_button_delete')
      assert.equal(deletes.length, 1, 'expected first app button delete attempt')
      assert.equal(deletes[0].method, 'POST')
      const firstDeletePayload = payloadOf(deletes[0])
      assert.deepEqual(Object.keys(firstDeletePayload).sort(), ['button_id', 'idempotency_key'])
      assert.equal(Number(firstDeletePayload.button_id), 702)
      assert.ok(
        typeof firstDeletePayload.idempotency_key === 'string' &&
          firstDeletePayload.idempotency_key.trim(),
        'app button delete must send a non-empty string idempotency_key',
      )

      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'app button delete retry confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await editedRow.waitFor({ state: 'detached' })
      deletes = state.requests.filter((request) => request.action === 'admin_app_button_delete')
      assert.equal(deletes.length, 2, 'expected exactly two app button delete attempts')
      const secondDeletePayload = payloadOf(deletes[1])
      assert.deepEqual(secondDeletePayload, firstDeletePayload)
      assert.equal(
        secondDeletePayload.idempotency_key,
        firstDeletePayload.idempotency_key,
        'app button delete retry after 409 must reuse the same idempotency_key',
      )
      assert.deepEqual(
        state.appButtons.map((item) => item.id),
        [701],
        'app button delete must remove only the created row',
      )
    })

    // ------------------------------------------------------------------
    // Content: channels create + keyed delete retry
    // ------------------------------------------------------------------
    await step('content channels create and keyed delete retry reuses the same key after 409', async () => {
      await openAdminTab('Content')
      const section = en.locator('[data-testid="admin-channels"]')
      await section.locator('[data-testid="admin-channel-row"]', { hasText: 'Main' }).waitFor({
        timeout: 15_000,
      })
      await section.getByText('@main', { exact: true }).waitFor()
      await section.getByText('https://t.me/main', { exact: true }).waitFor()
      assert.ok(
        state.requests.some(
          (request) => request.action === 'admin_channels_list' && request.method === 'GET',
        ),
        'admin_channels_list GET not called',
      )

      await en.locator('#admin-channel-link').fill('@smoke')
      await en.locator('#admin-channel-remark').fill('Smoke channel')
      await en.locator('#admin-channel-linkjoin').fill('https://t.me/smoke')
      await section.locator('[data-testid="admin-channel-create"]').click()
      await successToast(en)
      const createdRow = section.locator('[data-testid="admin-channel-row"]', {
        hasText: 'Smoke channel',
      })
      await createdRow.waitFor({ timeout: 10_000 })
      const create = state.requests.find((request) => request.action === 'admin_channel_create')
      assert.ok(create, 'admin_channel_create not called')
      assert.equal(create.method, 'POST')
      assert.deepEqual(payloadOf(create), {
        link: '@smoke',
        remark: 'Smoke channel',
        linkjoin: 'https://t.me/smoke',
      })
      assert.equal(await en.locator('#admin-channel-link').inputValue(), '')
      assert.equal(
        state.channels.some((item) => item.link === '@smoke' && item.remark === 'Smoke channel'),
        true,
        'channel create must append the new row',
      )

      await createdRow.getByRole('button', { name: 'Delete', exact: true }).click()
      const confirmDialog = topDialog(en)
      await confirmDialog.getByText('Smoke channel', { exact: false }).waitFor()
      const confirmButton = confirmDialog.getByRole('button', { name: 'Delete', exact: true })
      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'channel delete confirm must be disabled while pending',
      )
      await confirmDialog.getByText('This item has already been deleted.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'channel delete confirm must stay open after 409')
      assert.equal(
        await confirmButton.isDisabled(),
        false,
        'channel delete confirm must re-enable after the 409 for retry',
      )
      assert.equal(
        state.channels.some((item) => item.link === '@smoke'),
        true,
        'first 409 attempt must not mutate the channels state',
      )
      let deletes = state.requests.filter((request) => request.action === 'admin_channel_delete')
      assert.equal(deletes.length, 1, 'expected first channel delete attempt')
      assert.equal(deletes[0].method, 'POST')
      const firstDeletePayload = payloadOf(deletes[0])
      assert.deepEqual(Object.keys(firstDeletePayload).sort(), ['idempotency_key', 'link'])
      assert.equal(firstDeletePayload.link, '@smoke')
      assert.ok(
        typeof firstDeletePayload.idempotency_key === 'string' &&
          firstDeletePayload.idempotency_key.trim(),
        'channel delete must send a non-empty string idempotency_key',
      )

      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'channel delete retry confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await createdRow.waitFor({ state: 'detached' })
      deletes = state.requests.filter((request) => request.action === 'admin_channel_delete')
      assert.equal(deletes.length, 2, 'expected exactly two channel delete attempts')
      const secondDeletePayload = payloadOf(deletes[1])
      assert.deepEqual(secondDeletePayload, firstDeletePayload)
      assert.equal(
        secondDeletePayload.idempotency_key,
        firstDeletePayload.idempotency_key,
        'channel delete retry after 409 must reuse the same idempotency_key',
      )
      assert.deepEqual(
        state.channels.map((item) => item.link),
        ['@main'],
        'channel delete must remove only the created row',
      )
    })

    // ------------------------------------------------------------------
    // Settings: shop switches + sale percent + deposit controls
    // ------------------------------------------------------------------
    await step('settings shop and deposit controls read and write allow-listed values', async () => {
      await openAdminTab('Settings')
      const settings = en.locator('[data-testid="admin-settings"]')
      const shop = en.locator('[data-testid="admin-shop-settings"]')
      const deposit = en.locator('[data-testid="admin-deposit-settings"]')
      await settings.waitFor()
      await shop.waitFor()
      await deposit.waitFor()
      const getCall = (action) =>
        state.requests.find((request) => request.action === action && request.method === 'GET')
      const shopGet = getCall('admin_shop_settings_get')
      assert.ok(shopGet, 'admin_shop_settings_get GET not called')
      assert.deepEqual(payloadOf(shopGet), {})
      const depositGet = getCall('admin_deposit_settings_get')
      assert.ok(depositGet, 'admin_deposit_settings_get GET not called')
      assert.deepEqual(payloadOf(depositGet), {})
      assert.ok(getCall('admin_settings_get'), 'admin_settings_get GET not called')

      const saleToggle = shop.locator('[data-testid="admin-shop-setting-globalsale"]')
      await saleToggle.waitFor()
      assert.equal(await saleToggle.getAttribute('aria-checked'), 'false')
      await saleToggle.click()
      await en.waitForFunction(
        (selector) => document.querySelector(selector)?.getAttribute('aria-checked') === 'true',
        '[data-testid="admin-shop-setting-globalsale"]',
      )
      await successToast(en)
      let setCall = await waitForPost('admin_shop_settings_set', { key: 'globalsale', value: true })
      assert.deepEqual(payloadOf(setCall), { key: 'globalsale', value: true })
      assert.equal(state.shopSettings.globalsale, true)

      await en.locator('#admin-shop-sale-percent').fill('25')
      await shop.locator('[data-testid="admin-shop-sale-percent-save"]').click()
      await successToast(en)
      setCall = await waitForPost('admin_shop_settings_set', {
        key: 'globalsale_percent',
        value: 25,
      })
      assert.deepEqual(payloadOf(setCall), { key: 'globalsale_percent', value: 25 })
      assert.equal(state.shopSettings.globalsale_percent, 25)

      const autoToggle = deposit.locator('[data-testid="admin-deposit-setting-autoconfirm_cart"]')
      await autoToggle.waitFor()
      assert.equal(await autoToggle.getAttribute('aria-checked'), 'false')
      await autoToggle.click()
      await en.waitForFunction(
        (selector) => document.querySelector(selector)?.getAttribute('aria-checked') === 'true',
        '[data-testid="admin-deposit-setting-autoconfirm_cart"]',
      )
      await successToast(en)
      let depositSet = await waitForPost('admin_deposit_settings_set', {
        key: 'autoconfirm_cart',
        value: true,
      })
      assert.deepEqual(payloadOf(depositSet), { key: 'autoconfirm_cart', value: true })
      assert.equal(state.depositSettings.autoconfirm_cart, true)

      await en.locator('#admin-deposit-autoconfirm-max').fill('500000')
      await en.locator('#admin-deposit-autoconfirm-max-save').click()
      await successToast(en)
      depositSet = await waitForPost('admin_deposit_settings_set', {
        key: 'autoconfirm_max',
        value: 500000,
      })
      assert.deepEqual(payloadOf(depositSet), { key: 'autoconfirm_max', value: 500000 })

      await en.locator('#admin-deposit-minutes').fill('10')
      await deposit.locator('[data-testid="admin-deposit-minutes-save"]').click()
      await successToast(en)
      depositSet = await waitForPost('admin_deposit_settings_set', {
        key: 'autoconfirm_minutes',
        value: 10,
      })
      assert.deepEqual(payloadOf(depositSet), { key: 'autoconfirm_minutes', value: 10 })

      await en.locator('#admin-deposit-limit-key').selectOption('daily_limit')
      await en.locator('#admin-deposit-limit-role').selectOption('f')
      await en.locator('#admin-deposit-limit-value').fill('250000')
      await deposit.locator('[data-testid="admin-deposit-limit-save"]').click()
      await successToast(en)
      depositSet = await waitForPost('admin_deposit_settings_set', {
        key: 'daily_limit',
        role: 'f',
        value: 250000,
      })
      assert.deepEqual(payloadOf(depositSet), { key: 'daily_limit', role: 'f', value: 250000 })
      assert.equal(state.depositSettings.daily_limit.f, 250000)

      await en.locator('#admin-deposit-exclusion-id').fill('7002')
      await deposit.locator('[data-testid="admin-deposit-exclusion-add"]').click()
      await successToast(en)
      depositSet = await waitForPost('admin_deposit_settings_set', {
        key: 'exclusion_add',
        value: '7002',
      })
      assert.deepEqual(payloadOf(depositSet), { key: 'exclusion_add', value: '7002' })
      const exclusionRow = deposit.locator('[data-testid="admin-deposit-exclusion-row"]', {
        hasText: '7002',
      })
      await exclusionRow.waitFor()
      await deposit.locator('[data-testid="admin-deposit-exclusion-remove-7002"]').click()
      await successToast(en)
      depositSet = await waitForPost('admin_deposit_settings_set', {
        key: 'exclusion_remove',
        value: '7002',
      })
      assert.deepEqual(payloadOf(depositSet), { key: 'exclusion_remove', value: '7002' })
      await exclusionRow.waitFor({ state: 'detached' })
      assert.deepEqual(state.depositSettings.excluded_user_ids, [])

      const browserCard = en.locator('[data-testid="admin-browser-login-settings"]')
      await browserCard.waitFor()
      await browserCard.getByRole('switch').first().click()
      await browserCard.getByLabel('Widget bot username').fill('@mirza_bot')
      await browserCard.locator('[data-testid="admin-browser-login-save"]').click()
      const browserSave = await waitForPost('admin_advanced_settings_set', { group: 'browser', bot_username: 'mirza_bot' })
      assert.equal(browserSave.params.enabled, true)
      // Clearing the stored OIDC secret sends the clear flag, never an empty value.
      await browserCard.locator('#admin-browser-oidc-secret-clear').check()
      await browserCard.locator('[data-testid="admin-browser-login-save"]').click()
      const browserClear = await waitForPost('admin_advanced_settings_set', {
        group: 'browser',
        clear_oidc_client_secret: true,
      })
      assert.ok(!('oidc_client_secret' in browserClear.params))
      const runtimeCard = en.locator('[data-testid="admin-runtime-settings"]')
      await runtimeCard.getByLabel('Register existing subscription').click()
      await runtimeCard.getByLabel('Inactivity days before removal').fill('45')
      await runtimeCard.locator('[data-testid="admin-runtime-save"]').click()
      const runtimeSave = await waitForPost('admin_advanced_settings_set', { group: 'runtime', cleanup_days: 45 })
      assert.equal(typeof runtimeSave.params.cleanup_days, 'number')
      assert.equal(runtimeSave.params.import_sub_enabled, true)
      assert.equal(state.advancedSettings.runtime.import_sub_enabled, true)
      // The menu button was already present: no keyboard rewrite, no restore toast.
      assert.equal(state.advancedSettings.runtime.import_menu_button, true)

      // Drifted production state: raw flag on but the menu button missing. The
      // switch must render off and one save must repair both.
      state.advancedSettings.runtime.import_sub_enabled = true
      state.advancedSettings.runtime.import_menu_button = false
      await openAdminTab('Settings')
      const driftedCard = en.locator('[data-testid="admin-runtime-settings"]')
      const driftedImport = driftedCard.getByLabel('Register existing subscription')
      await driftedImport.waitFor()
      assert.equal(
        await driftedImport.getAttribute('aria-checked'),
        'false',
        'drifted import switch must render off',
      )
      await driftedImport.click()
      await driftedCard.getByLabel('Inactivity days before removal').fill('47')
      await driftedCard.locator('[data-testid="admin-runtime-save"]').click()
      const repairSave = await waitForPost('admin_advanced_settings_set', {
        group: 'runtime',
        import_sub_enabled: true,
        cleanup_days: 47,
      })
      assert.equal(repairSave.params.import_sub_enabled, true)
      assert.equal(state.advancedSettings.runtime.import_menu_button, true)
      await en.getByText('Import enabled; its main-menu button was restored.').waitFor()
      const securityCard = en.locator('[data-testid="admin-security-settings"]')
      await securityCard.waitFor()
      // Help mark: opens the explanation sheet, then Escape closes it without
      // navigating the page away from the settings tab.
      const helpUrlBefore = en.url()
      await securityCard.getByRole('button', { name: 'Security', exact: true }).click()
      const helpSheet = topDialog(en)
      await helpSheet
        .getByText(
          'Changes the administrator password and restricts panel IPs; a list that would lock out your current IP is rejected.',
        )
        .waitFor()
      await waitDialogs(en, 1)
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
      assert.equal(en.url(), helpUrlBefore, 'help mark must not navigate')
      await securityCard.getByLabel('Panel allowed IPs').fill('203.0.113.9')
      await securityCard.locator('[data-testid="admin-security-ips-save"]').click()
      await en.getByText('This list would lock out your current IP: 198.51.100.7').waitFor()
      await securityCard.getByLabel('Panel allowed IPs').fill('198.51.100.7')
      await securityCard.locator('[data-testid="admin-security-ips-save"]').click()
      await waitForPost('admin_advanced_settings_set', { group: 'security_ips', allowed_ips: '198.51.100.7' })
      await securityCard.getByLabel('Current password').fill('old-secret')
      await securityCard.getByLabel('New password', { exact: true }).fill('new-secret')
      await securityCard.getByLabel('Confirm new password').fill('different')
      await securityCard.locator('[data-testid="admin-security-password-save"]').click()
      await en.getByText('The new password and its confirmation do not match.').waitFor()
      assert.ok(!state.advancedSettingsSetCalls.some((call) => call.group === 'security_password'))
      await securityCard.getByLabel('Confirm new password').fill('new-secret')
      await securityCard.locator('[data-testid="admin-security-password-save"]').click()
      await waitForPost('admin_advanced_settings_set', { group: 'security_password', current_password: 'old-secret', new_password: 'new-secret' })
      const gatewayCard = en.locator('[data-testid="admin-gateway-settings"]')
      await gatewayCard.waitFor()
      // max = 0 means unlimited and must not trip the min > max guard.
      await gatewayCard.locator('#admin-gateway-cart_to_offline-max').fill('0')
      await gatewayCard.locator('[data-testid="admin-gateway-save-cart_to_offline"]').click()
      const gatewaySave = await waitForPost('admin_advanced_settings_set', {
        group: 'gateway',
        gateway: 'cart_to_offline',
        max: 0,
      })
      assert.equal(gatewaySave.params.min, 1000)
      await snap(en, 'task-8-admin-settings-shop-deposit')
    })

    // ------------------------------------------------------------------
    // Accounts: create, edit rule, self guard, keyed delete retry
    // ------------------------------------------------------------------
    await step('accounts create, edit rule and keyed delete retry reuses the same key after 409', async () => {
      await openAdminTab('Accounts')
      const section = en.locator('[data-testid="admin-accounts"]')
      await section.waitFor()
      const listGet = state.requests.find((request) => request.action === 'admin_accounts_list')
      assert.ok(listGet, 'admin_accounts_list not called')
      assert.equal(listGet.method, 'GET')
      assert.deepEqual(payloadOf(listGet), {})
      const row = (id) => section.locator('[data-testid="admin-account-row"]', { hasText: id })
      await row('9001').waitFor({ timeout: 15_000 })
      await row('9002').waitFor()
      assert.equal(
        await section.locator('[data-testid="admin-account-delete-9001"]').isDisabled(),
        true,
        'self delete must be disabled',
      )
      assert.equal(
        await section.locator('[data-testid="admin-account-edit-9001"]').isDisabled(),
        true,
        'self edit must be disabled',
      )

      await en.locator('#admin-account-id').fill('7002')
      await en.locator('#admin-account-rule').selectOption('Seller')
      await section.locator('[data-testid="admin-account-create"]').click()
      await successToast(en)
      const create = await waitForPost('admin_account_create', {
        id_admin: '7002',
        rule: 'Seller',
      })
      assert.deepEqual(payloadOf(create), { id_admin: '7002', rule: 'Seller' })
      assert.ok(
        state.accounts.some(
          (account) =>
            account.id_admin === '7002' && account.rule === 'Seller' && account.is_self === false,
        ),
        'account create must append the new row',
      )
      await row('7002').waitFor()
      assert.equal(await en.locator('#admin-account-id').inputValue(), '')

      await section.locator('[data-testid="admin-account-edit-7002"]').click()
      await en.locator('#admin-account-edit-rule').waitFor()
      await en.locator('#admin-account-edit-rule').selectOption('support')
      await en.locator('[data-testid="admin-account-save-rule"]').click()
      await successToast(en)
      await waitDialogs(en, 0)
      const update = await waitForPost('admin_account_update', {
        id_admin: '7002',
        rule: 'support',
      })
      assert.deepEqual(payloadOf(update), { id_admin: '7002', rule: 'support' })
      assert.equal(
        state.accounts.find((account) => account.id_admin === '7002').rule,
        'support',
      )
      await row('7002').getByText('Support', { exact: true }).waitFor()

      await section.locator('[data-testid="admin-account-delete-7002"]').click()
      await topDialog(en).waitFor()
      const confirmButton = topDialog(en).getByRole('button', { name: 'Delete', exact: true })
      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'account delete confirm must be disabled while pending',
      )
      await topDialog(en).getByText('This item has already been deleted.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'account delete confirm must stay open after 409')
      assert.equal(
        await confirmButton.isDisabled(),
        false,
        'account delete confirm must re-enable after the 409 for retry',
      )
      assert.equal(
        state.accounts.some((account) => account.id_admin === '7002'),
        true,
        'first 409 attempt must not mutate the accounts state',
      )
      let deletes = state.requests.filter((request) => request.action === 'admin_account_delete')
      assert.equal(deletes.length, 1, 'expected first account delete attempt')
      assert.equal(deletes[0].method, 'POST')
      const firstDeletePayload = payloadOf(deletes[0])
      assert.deepEqual(Object.keys(firstDeletePayload).sort(), ['id_admin', 'idempotency_key'])
      assert.equal(firstDeletePayload.id_admin, '7002')
      assert.ok(
        typeof firstDeletePayload.idempotency_key === 'string' &&
          firstDeletePayload.idempotency_key.trim(),
        'account delete must send a non-empty string idempotency_key',
      )

      await confirmButton.click()
      await assertDisabledWhilePending(
        confirmButton,
        'account delete retry confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await row('7002').waitFor({ state: 'detached' })
      deletes = state.requests.filter((request) => request.action === 'admin_account_delete')
      assert.equal(deletes.length, 2, 'expected exactly two account delete attempts')
      const secondDeletePayload = payloadOf(deletes[1])
      assert.deepEqual(secondDeletePayload, firstDeletePayload)
      assert.equal(
        secondDeletePayload.idempotency_key,
        firstDeletePayload.idempotency_key,
        'account delete retry after 409 must reuse the same idempotency_key',
      )
      assert.equal(state.accounts.some((account) => account.id_admin === '7002'), false)
      await snap(en, 'task-8-admin-accounts')
    })

    // ------------------------------------------------------------------
    // Card settings: masked list, add, keyed delete retry, allow-listed
    // settings, showcard scope, batch enable and user card visibility
    // ------------------------------------------------------------------
    await step('card settings and visibility flows read, add, retry keyed delete and persist settings', async () => {
      const cardGets = () =>
        state.requests.filter(
          (request) => request.action === 'admin_card_settings_get' && request.method === 'GET',
        )
      const cardGetsBefore = cardGets().length
      await openAdminTab('Settings')
      const section = en.locator('[data-testid="admin-card-settings"]')
      await section.waitFor()
      const seededRow = section.locator('[data-testid="admin-card-row"]', { hasText: '••••0000' })
      await seededRow.waitFor({ timeout: 15_000 })
      assert.ok(
        cardGets().length > cardGetsBefore,
        'opening Settings must fire a fresh admin_card_settings_get GET',
      )
      assert.deepEqual(payloadOf(cardGets().at(-1)), {})
      await seededRow.getByText('Default Card', { exact: true }).waitFor()
      assert.ok(
        !(await section.innerText()).includes('603700000000'),
        'card section must never show the full seeded card number',
      )

      await en.locator('#admin-card-number').fill('6219861034527890')
      await en.locator('#admin-card-name').fill('Smoke Card')
      await section.locator('[data-testid="admin-card-add"]').click()
      await successToast(en)
      const addCall = await waitForPost('admin_card_add', {
        card_number: '6219861034527890',
        namecard: 'Smoke Card',
      })
      assert.deepEqual(payloadOf(addCall), {
        card_number: '6219861034527890',
        namecard: 'Smoke Card',
      })
      const newCard = state.cardSettings.cards.find(
        (card) => card.ref === cardRef('6219861034527890'),
      )
      assert.ok(newCard, 'card add must append the new card')
      assert.equal(newCard.hint, '••••7890')
      assert.equal(newCard.namecard, 'Smoke Card')
      const newRow = section.locator('[data-testid="admin-card-row"]', { hasText: '••••7890' })
      await newRow.waitFor({ timeout: 10_000 })
      assert.equal(await en.locator('#admin-card-number').inputValue(), '')
      assert.equal(await en.locator('#admin-card-name').inputValue(), '')
      assert.ok(
        !(await section.innerText()).includes('6219861034527890'),
        'card section must never show the full added card number',
      )

      await section
        .locator(`[data-testid="admin-card-delete-${cardRef('6219861034527890')}"]`)
        .click()
      await topDialog(en).waitFor()
      const deleteConfirm = topDialog(en).getByRole('button', { name: 'Delete', exact: true })
      await deleteConfirm.click()
      await assertDisabledWhilePending(
        deleteConfirm,
        'card delete confirm must be disabled while pending',
      )
      await topDialog(en).getByText('This item has already been deleted.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'card delete confirm must stay open after 409')
      assert.equal(
        await deleteConfirm.isDisabled(),
        false,
        'card delete confirm must re-enable after the 409 for retry',
      )
      assert.equal(
        state.cardSettings.cards.some((card) => card.ref === cardRef('6219861034527890')),
        true,
        'first 409 attempt must not mutate the cards state',
      )
      let deletes = state.requests.filter((request) => request.action === 'admin_card_delete')
      assert.equal(deletes.length, 1, 'expected first card delete attempt')
      assert.equal(deletes[0].method, 'POST')
      const firstDeletePayload = payloadOf(deletes[0])
      assert.deepEqual(Object.keys(firstDeletePayload).sort(), ['card_ref', 'idempotency_key'])
      assert.equal(firstDeletePayload.card_ref, cardRef('6219861034527890'))
      assert.ok(
        typeof firstDeletePayload.idempotency_key === 'string' &&
          firstDeletePayload.idempotency_key.trim(),
        'card delete must send a non-empty string idempotency_key',
      )

      await deleteConfirm.click()
      await assertDisabledWhilePending(
        deleteConfirm,
        'card delete retry confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await newRow.waitFor({ state: 'detached' })
      deletes = state.requests.filter((request) => request.action === 'admin_card_delete')
      assert.equal(deletes.length, 2, 'expected exactly two card delete attempts')
      const secondDeletePayload = payloadOf(deletes[1])
      assert.deepEqual(secondDeletePayload, firstDeletePayload)
      assert.equal(
        secondDeletePayload.idempotency_key,
        firstDeletePayload.idempotency_key,
        'card delete retry after 409 must reuse the same idempotency_key',
      )
      assert.equal(
        state.cardSettings.cards.some((card) => card.ref === cardRef('6219861034527890')),
        false,
        'card delete must remove the created card',
      )

      await en.locator('#admin-card-support-username').fill('@smokesupport')
      await section.locator('[data-testid="admin-card-support-username-save"]').click()
      await successToast(en)
      const supportUsernameCall = await waitForPost('admin_card_settings_set', {
        key: 'support_username',
        value: '@smokesupport',
      })
      assert.deepEqual(payloadOf(supportUsernameCall), {
        key: 'support_username',
        value: '@smokesupport',
      })
      assert.equal(state.cardSettings.support_username, '@smokesupport')

      await en.locator('#admin-card-support-id').fill('smokeid')
      await section.locator('[data-testid="admin-card-support-id-save"]').click()
      await successToast(en)
      const supportIdCall = await waitForPost('admin_card_settings_set', {
        key: 'support_id',
        value: 'smokeid',
      })
      assert.deepEqual(payloadOf(supportIdCall), { key: 'support_id', value: 'smokeid' })

      await section.locator('[data-testid="admin-card-offline-pv"]').click()
      await en.waitForFunction(
        (selector) => document.querySelector(selector)?.getAttribute('aria-checked') === 'true',
        '[data-testid="admin-card-offline-pv"]',
      )
      await successToast(en)
      const offlineCall = await waitForPost('admin_card_settings_set', {
        key: 'offline_pv',
        value: true,
      })
      assert.deepEqual(payloadOf(offlineCall), { key: 'offline_pv', value: true })
      assert.equal(state.cardSettings.offline_pv, true)

      await en.locator('#admin-card-min-role').selectOption('allusers')
      await en.locator('#admin-card-min-value').fill('50000')
      await section.locator('[data-testid="admin-card-min-save"]').click()
      await successToast(en)
      const minCall = await waitForPost('admin_card_settings_set', {
        key: 'card_min',
        role: 'allusers',
        value: 50000,
      })
      assert.deepEqual(payloadOf(minCall), { key: 'card_min', role: 'allusers', value: 50000 })
      for (const role of ['f', 'n', 'n2', 'allusers']) {
        assert.equal(state.cardSettings.card_min[role], 50000)
      }

      await en.locator('#admin-card-max').fill('2500000')
      await section.locator('[data-testid="admin-card-max-save"]').click()
      await successToast(en)
      const maxCall = await waitForPost('admin_card_settings_set', {
        key: 'card_max',
        value: 2500000,
      })
      assert.deepEqual(payloadOf(maxCall), { key: 'card_max', value: 2500000 })

      await en.locator('#admin-card-showcard-scope').selectOption('non_agents')
      await section.locator('[data-testid="admin-card-showcard"]').click()
      await topDialog(en).waitFor()
      const showcardConfirm = topDialog(en).getByRole('button', {
        name: 'Disable show card',
        exact: true,
      })
      await showcardConfirm.click()
      await assertDisabledWhilePending(
        showcardConfirm,
        'showcard confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      const showcardCall = await waitForPost('admin_card_showcard_set', {
        enabled: false,
        scope: 'non_agents',
      })
      const showcardPayload = payloadOf(showcardCall)
      assert.deepEqual(Object.keys(showcardPayload).sort(), ['enabled', 'idempotency_key', 'scope'])
      assert.equal(showcardPayload.enabled, false)
      assert.equal(showcardPayload.scope, 'non_agents')
      assert.ok(
        typeof showcardPayload.idempotency_key === 'string' &&
          showcardPayload.idempotency_key.trim(),
        'showcard set must send a non-empty string idempotency_key',
      )
      assert.equal(state.cardSettings.showcard, false)
      assert.equal(state.users.find((user) => user.id === '7001').cardpayment, false)
      assert.equal(state.users.find((user) => user.id === '7002').cardpayment, false)

      await en.locator('#admin-card-batch-user-ids').fill('7002, 999999')
      await section.locator('[data-testid="admin-card-batch-enable"]').click()
      const batchCall = await waitForPost('admin_user_card_visibility_batch', {
        user_ids: '7002, 999999',
      })
      const batchPayload = payloadOf(batchCall)
      assert.deepEqual(Object.keys(batchPayload).sort(), ['idempotency_key', 'user_ids'])
      assert.equal(batchPayload.user_ids, '7002, 999999')
      assert.ok(
        typeof batchPayload.idempotency_key === 'string' && batchPayload.idempotency_key.trim(),
        'batch visibility must send a non-empty string idempotency_key',
      )
      assert.equal(state.users.find((user) => user.id === '7002').cardpayment, true)
      const batchSkipped = section.locator('[data-testid="admin-card-batch-skipped"]')
      await batchSkipped.waitFor()
      const batchSkippedText = await batchSkipped.innerText()
      assert.ok(batchSkippedText.includes('999999'), 'skipped batch id must be surfaced')
      assert.ok(!batchSkippedText.includes('7002'), 'updated batch id must not be reported as skipped')
      assert.equal(await en.locator('#admin-card-batch-user-ids').inputValue(), '999999')

      await en.locator('#admin-card-batch-user-ids').fill('7002')
      await section.locator('[data-testid="admin-card-batch-enable"]').click()
      await waitForPost('admin_user_card_visibility_batch', { user_ids: '7002' })
      await successToast(en)
      assert.equal(await en.locator('#admin-card-batch-user-ids').inputValue(), '')
      assert.equal(await batchSkipped.count(), 0)
      await snap(en, 'task-11-admin-card-settings')

      await openAdminTab('Users')
      const users = en.locator('[data-testid="admin-users"]')
      await users.getByText('alice', { exact: true }).waitFor()
      await users.getByText('alice', { exact: true }).click()
      const detail = en.locator('[data-testid="admin-user-detail"]')
      await detail.waitFor()
      const cardStatusRow = detail.getByText('Card payment', { exact: true }).locator('..')
      await cardStatusRow.getByText('Hidden', { exact: true }).waitFor()
      await topDialog(en).getByRole('button', { name: 'Enable card payment', exact: true }).click()
      await confirmTop(en)
      await successToast(en)
      const visibilityCall = await waitForPost('admin_user_card_visibility', {
        target_user_id: 7001,
        enabled: true,
      })
      const visibilityPayload = payloadOf(visibilityCall)
      assert.deepEqual(Object.keys(visibilityPayload).sort(), [
        'enabled',
        'idempotency_key',
        'target_user_id',
      ])
      assert.equal(visibilityPayload.target_user_id, 7001)
      assert.equal(visibilityPayload.enabled, true)
      assert.ok(
        typeof visibilityPayload.idempotency_key === 'string' &&
          visibilityPayload.idempotency_key.trim(),
        'user card visibility must send a non-empty string idempotency_key',
      )
      await topDialog(en).getByRole('button', { name: 'Disable card payment', exact: true }).waitFor()
      assert.equal(state.users.find((user) => user.id === '7001').cardpayment, true)
      await snap(en, 'task-11-admin-user-card-visibility')
      await waitDialogs(en, 1)
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    // ------------------------------------------------------------------
    // Limits + rewards settings and the per-user test limit
    // ------------------------------------------------------------------
    await step('limits and rewards settings flows read, confirm, save, and update user test limit', async () => {
      await openAdminTab('Overview')
      const getCalls = (action) =>
        state.requests.filter((request) => request.action === action && request.method === 'GET')
      const getCountsBefore = {
        test: getCalls('admin_test_limits_get').length,
        location: getCalls('admin_change_location_limits_get').length,
        rewards: getCalls('admin_rewards_settings_get').length,
      }
      await openAdminTab('Settings')
      const limitSection = en.locator('[data-testid="admin-limit-settings"]')
      const rewardsSection = en.locator('[data-testid="admin-rewards-settings"]')
      await limitSection.waitFor()
      await rewardsSection.waitFor()
      // The sections render a skeleton before their data lands; wait for the
      // seeded forms so the refresh GETs below are already recorded.
      await en.locator('#admin-test-default-limit').waitFor()
      await en.locator('#admin-rewards-lottery_prize_one').waitFor()
      for (const [action, before] of [
        ['admin_test_limits_get', getCountsBefore.test],
        ['admin_change_location_limits_get', getCountsBefore.location],
        ['admin_rewards_settings_get', getCountsBefore.rewards],
      ]) {
        const calls = getCalls(action)
        assert.ok(calls.length > before, `${action} GET must refresh when Settings opens`)
        assert.deepEqual(payloadOf(calls.at(-1)), {})
      }

      await en.locator('#admin-test-default-limit').fill('3')
      await limitSection.locator('[data-testid="admin-test-default-save"]').click()
      await topDialog(en).waitFor()
      const applyAll = topDialog(en).getByRole('button', { name: 'Apply to all users', exact: true })
      await applyAll.click()
      await assertDisabledWhilePending(
        applyAll,
        'test limit confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      let call = await waitForPost('admin_test_limits_set', { key: 'default_limit', value: 3 })
      let payload = payloadOf(call)
      assert.deepEqual(Object.keys(payload).sort(), ['idempotency_key', 'key', 'value'])
      assert.ok(
        typeof payload.idempotency_key === 'string' && payload.idempotency_key.trim(),
        'test limit set must send a non-empty string idempotency_key',
      )
      assert.equal(state.testLimits.default_limit, 3)
      for (const user of state.users) {
        assert.equal(user.limit_usertest, 3, `user ${user.id} test limit must become 3`)
      }

      await en.locator('#admin-change-location-free').fill('50')
      await limitSection.locator('[data-testid="admin-change-location-free-save"]').click()
      await successToast(en)
      call = await waitForPost('admin_change_location_limits_set', { key: 'free', value: 50 })
      assert.deepEqual(payloadOf(call), { key: 'free', value: 50 })
      assert.equal(state.changeLocationLimits.free, 50)

      await en.locator('#admin-change-location-all').fill('200')
      await limitSection.locator('[data-testid="admin-change-location-all-save"]').click()
      await successToast(en)
      call = await waitForPost('admin_change_location_limits_set', { key: 'all', value: 200 })
      assert.deepEqual(payloadOf(call), { key: 'all', value: 200 })
      assert.equal(state.changeLocationLimits.all, 200)

      await limitSection.locator('[data-testid="admin-change-location-reset"]').click()
      await topDialog(en).waitFor()
      const resetAll = topDialog(en).getByRole('button', { name: 'Reset all users', exact: true })
      await resetAll.click()
      await assertDisabledWhilePending(
        resetAll,
        'location reset confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      call = await waitForPost('admin_user_location_limit_reset', {})
      payload = payloadOf(call)
      assert.deepEqual(Object.keys(payload), ['idempotency_key'])
      assert.ok(
        typeof payload.idempotency_key === 'string' && payload.idempotency_key.trim(),
        'location reset must send a non-empty string idempotency_key',
      )
      for (const user of state.users) {
        assert.equal(user.limitchangeloc, 0, `user ${user.id} location counter must reset to 0`)
      }

      const lotteryToggle = rewardsSection.locator(
        '[data-testid="admin-rewards-toggle-lottery_enabled"]',
      )
      assert.equal(await lotteryToggle.getAttribute('aria-checked'), 'false')
      await lotteryToggle.click()
      await en.waitForFunction(
        (selector) =>
          document.querySelector(selector)?.getAttribute('aria-checked') === 'true',
        '[data-testid="admin-rewards-toggle-lottery_enabled"]',
      )
      await successToast(en)
      call = await waitForPost('admin_rewards_settings_set', {
        key: 'lottery_enabled',
        value: true,
      })
      assert.deepEqual(payloadOf(call), { key: 'lottery_enabled', value: true })
      assert.equal(state.rewardsSettings.lottery_enabled, true)

      await en.locator('#admin-rewards-lottery_prize_one').fill('50000')
      await rewardsSection.locator('[data-testid="admin-rewards-save-lottery_prize_one"]').click()
      await successToast(en)
      call = await waitForPost('admin_rewards_settings_set', {
        key: 'lottery_prize_one',
        value: 50000,
      })
      assert.deepEqual(payloadOf(call), { key: 'lottery_prize_one', value: 50000 })
      assert.equal(state.rewardsSettings.lottery_prize_one, 50000)

      await rewardsSection
        .locator('[data-testid="admin-rewards-toggle-wheel_dice_enabled"]')
        .click()
      await successToast(en)
      call = await waitForPost('admin_rewards_settings_set', {
        key: 'wheel_dice_enabled',
        value: true,
      })
      assert.deepEqual(payloadOf(call), { key: 'wheel_dice_enabled', value: true })
      assert.equal(state.rewardsSettings.wheel_dice_enabled, true)

      await en.locator('#admin-rewards-affiliate_commission_percent').fill('25')
      await rewardsSection
        .locator('[data-testid="admin-rewards-save-affiliate_commission_percent"]')
        .click()
      await successToast(en)
      call = await waitForPost('admin_rewards_settings_set', {
        key: 'affiliate_commission_percent',
        value: 25,
      })
      assert.deepEqual(payloadOf(call), { key: 'affiliate_commission_percent', value: 25 })
      assert.equal(state.rewardsSettings.affiliate_commission_percent, 25)

      await en.locator('#admin-rewards-affiliate_banner_media').fill('smoke-media-id')
      await rewardsSection
        .locator('[data-testid="admin-rewards-save-affiliate_banner_media"]')
        .click()
      await successToast(en)
      call = await waitForPost('admin_rewards_settings_set', {
        key: 'affiliate_banner_media',
        value: 'smoke-media-id',
      })
      assert.deepEqual(payloadOf(call), { key: 'affiliate_banner_media', value: 'smoke-media-id' })
      assert.equal(state.rewardsSettings.affiliate_banner_media, 'smoke-media-id')

      await en.locator('#admin-rewards-affiliate_banner_text').fill('Smoke banner')
      await rewardsSection
        .locator('[data-testid="admin-rewards-save-affiliate_banner_text"]')
        .click()
      await successToast(en)
      call = await waitForPost('admin_rewards_settings_set', {
        key: 'affiliate_banner_text',
        value: 'Smoke banner',
      })
      assert.deepEqual(payloadOf(call), { key: 'affiliate_banner_text', value: 'Smoke banner' })
      assert.equal(state.rewardsSettings.affiliate_banner_text, 'Smoke banner')
      await snap(en, 'task-11-admin-limit-rewards-settings')

      await openAdminTab('Users')
      const users = en.locator('[data-testid="admin-users"]')
      await users.getByText('alice', { exact: true }).waitFor()
      await users.getByText('alice', { exact: true }).click()
      const detail = en.locator('[data-testid="admin-user-detail"]')
      await detail.waitFor()
      // The row label and the action button share the "Test account limit"
      // text: scope to the first (row) match before reading its value.
      const testLimitRow = detail
        .getByText('Test account limit', { exact: true })
        .first()
        .locator('..')
      await testLimitRow.getByText('3', { exact: true }).waitFor()
      await en.locator('[data-testid="admin-user-test-limit"]').click()
      await en.locator('#admin-user-test-limit-input').waitFor()
      assert.equal(
        await en.locator('#admin-user-test-limit-input').inputValue(),
        '3',
        'test limit form must prefill the current per-user limit',
      )
      await en.locator('#admin-user-test-limit-input').fill('7')
      await topDialog(en).getByRole('button', { name: 'Confirm', exact: true }).click()
      await successToast(en)
      call = await waitForPost('admin_user_test_limit', { target_user_id: 7001, limit: 7 })
      payload = payloadOf(call)
      assert.deepEqual(Object.keys(payload).sort(), [
        'idempotency_key',
        'limit',
        'target_user_id',
      ])
      assert.ok(
        typeof payload.idempotency_key === 'string' && payload.idempotency_key.trim(),
        'user test limit must send a non-empty string idempotency_key',
      )
      assert.equal(state.users.find((user) => user.id === '7001').limit_usertest, 7)
      assert.equal(
        state.users.find((user) => user.id === '7002').limit_usertest,
        3,
        'per-user test limit must not touch other users',
      )
      await testLimitRow.getByText('7', { exact: true }).waitFor()
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
      await snap(en, 'task-11-admin-user-test-limit')
    })

    // ------------------------------------------------------------------
    // Smart messaging rules + support departments (Phase 2D1): create,
    // detail/toggle, keyed run and delete confirms, department create and
    // keyed delete. Toggle/run/delete live inside the rule detail sheet, so
    // the detail is opened first (preflight F1).
    // ------------------------------------------------------------------
    await step('smart messaging rules and support departments manage through keyed confirms', async () => {
      const smartGets = () =>
        state.requests.filter(
          (request) => request.action === 'admin_smart_rules_list' && request.method === 'GET',
        )
      await openAdminTab('Settings')
      const smart = en.locator('[data-testid="admin-smart-messaging"]')
      await smart.waitFor()
      assert.ok(smartGets().length > 0, 'admin_smart_rules_list GET not called')
      assert.deepEqual(payloadOf(smartGets().at(-1)), {})
      await en.locator('[data-testid="admin-smart-rule-1"]').waitFor()

      await smart.getByRole('button', { name: 'Create rule', exact: true }).click()
      await en.locator('#admin-smart-segment').selectOption('away')
      await en.locator('#admin-smart-param').fill('7')
      await en.locator('#admin-smart-message').fill('Hello {name}')
      await en.locator('#admin-smart-button').selectOption('buy')
      await en.locator('#admin-smart-frequency').selectOption('daily')
      await en.locator('[data-testid="admin-smart-create"]').click()
      const createCall = await waitForPost('admin_smart_rule_create', {
        segment: 'away',
        segment_param: 7,
      })
      assert.deepEqual(Object.keys(payloadOf(createCall)).sort(), [
        'button',
        'frequency',
        'message',
        'segment',
        'segment_param',
      ])
      const createdRule = state.smartRules.find((rule) => rule.id === 2)
      assert.ok(createdRule, 'smart rule create must append the new row')
      assert.equal(createdRule.segment, 'away')
      assert.equal(createdRule.segment_param, 7)
      assert.equal(createdRule.message, 'Hello {name}')
      assert.equal(createdRule.button, 'buy')
      assert.equal(createdRule.frequency, 'daily')
      assert.equal(createdRule.active, true)

      await en.locator('[data-testid="admin-smart-rule-2"]').waitFor()
      await en.locator('[data-testid="admin-smart-rule-2"]').click()
      assert.ok(
        state.requests.some(
          (request) =>
            request.action === 'admin_smart_rule_detail' &&
            request.method === 'GET' &&
            // GET query params arrive as strings from URLSearchParams.
            String(request.params.rule_id) === '2',
        ),
        'admin_smart_rule_detail GET with rule_id=2 not sent',
      )
      const toggle = en.locator('[data-testid="admin-smart-toggle-2"]')
      await toggle.waitFor()
      await toggle.click()
      await waitForPost('admin_smart_rule_toggle', { rule_id: 2, active: false })
      assert.equal(state.smartRules.find((rule) => rule.id === 2).active, false)

      await en.locator('[data-testid="admin-smart-run-2"]').click()
      // The detail sheet stays open under the run confirm.
      await waitDialogs(en, 2)
      const runConfirm = topDialog(en).getByRole('button', { name: 'Send now', exact: true })
      await runConfirm.click()
      await assertDisabledWhilePending(
        runConfirm,
        'smart rule run confirm must be disabled while pending',
      )
      await successToast(en)
      // Run success closes only the confirm; the detail sheet remains.
      await waitDialogs(en, 1)
      const runCall = await waitForPost('admin_smart_rule_run', { rule_id: 2 })
      const runPayload = payloadOf(runCall)
      assert.deepEqual(Object.keys(runPayload).sort(), ['idempotency_key', 'rule_id'])
      assert.ok(
        typeof runPayload.idempotency_key === 'string' && runPayload.idempotency_key.trim(),
        'smart rule run must send a non-empty string idempotency_key',
      )

      await en.locator('[data-testid="admin-smart-delete-2"]').click()
      await waitDialogs(en, 2)
      const deleteConfirm = topDialog(en).getByRole('button', {
        name: 'Delete rule',
        exact: true,
      })
      await deleteConfirm.click()
      await assertDisabledWhilePending(
        deleteConfirm,
        'smart rule delete confirm must be disabled while pending',
      )
      await successToast(en)
      // Delete success closes the confirm and the detail sheet.
      await waitDialogs(en, 0)
      const deleteCall = await waitForPost('admin_smart_rule_delete', { rule_id: 2 })
      const deletePayload = payloadOf(deleteCall)
      assert.deepEqual(Object.keys(deletePayload).sort(), ['idempotency_key', 'rule_id'])
      assert.ok(
        typeof deletePayload.idempotency_key === 'string' && deletePayload.idempotency_key.trim(),
        'smart rule delete must send a non-empty string idempotency_key',
      )
      assert.equal(state.smartRules.some((rule) => rule.id === 2), false)
      await snap(en, 'task-10-admin-smart-messaging')

      await openAdminTab('Support')
      const departments = en.locator('[data-testid="admin-departments"]')
      await departments.waitFor()
      const departmentGets = state.requests.filter(
        (request) => request.action === 'admin_departments_list' && request.method === 'GET',
      )
      assert.ok(departmentGets.length > 0, 'admin_departments_list GET not called')
      assert.deepEqual(payloadOf(departmentGets.at(-1)), {})
      await en.locator('#admin-department-support').fill('9002')
      await en.locator('#admin-department-name').fill('Billing')
      await en.locator('[data-testid="admin-department-create"]').click()
      await waitForPost('admin_department_create', { idsupport: '9002', name: 'Billing' })
      const departmentDelete = en.locator('[data-testid="admin-department-delete-2"]')
      await departmentDelete.waitFor()
      await departmentDelete.click()
      await waitDialogs(en, 1)
      const departmentConfirm = topDialog(en).getByRole('button', {
        name: 'Delete department',
        exact: true,
      })
      await departmentConfirm.click()
      await assertDisabledWhilePending(
        departmentConfirm,
        'department delete confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      const departmentDeleteCall = await waitForPost('admin_department_delete', {
        department_id: 2,
      })
      const departmentDeletePayload = payloadOf(departmentDeleteCall)
      assert.deepEqual(Object.keys(departmentDeletePayload).sort(), [
        'department_id',
        'idempotency_key',
      ])
      assert.ok(
        typeof departmentDeletePayload.idempotency_key === 'string' &&
          departmentDeletePayload.idempotency_key.trim(),
        'department delete must send a non-empty string idempotency_key',
      )
      assert.equal(state.departments.some((department) => department.id === 2), false)
      await snap(en, 'task-10-admin-departments')
    })

    // ------------------------------------------------------------------
    // Broadcast composer (Phase 2D2): targeting selects, preview, explicit
    // send confirm with a keyed payload, then the manual and smart queue
    // stops and the empty-state card.
    // ------------------------------------------------------------------
    await step('broadcast composer previews, sends and stops the queue', async () => {
      await openAdminTab('Settings')
      const broadcast = en.locator('[data-testid="admin-broadcast"]')
      await broadcast.waitFor()
      const metaGets = state.requests.filter(
        (request) => request.action === 'admin_broadcast_meta' && request.method === 'GET',
      )
      assert.ok(metaGets.length > 0, 'admin_broadcast_meta GET not called')
      assert.deepEqual(payloadOf(metaGets.at(-1)), {})
      const statusGets = state.requests.filter(
        (request) => request.action === 'admin_broadcast_status' && request.method === 'GET',
      )
      assert.ok(statusGets.length > 0, 'admin_broadcast_status GET not called')

      await en.locator('#admin-broadcast-type').selectOption('sendmessage')
      await en.locator('#admin-broadcast-message').fill('Hello {name}')
      assert.equal(await en.locator('#admin-broadcast-audience').inputValue(), 'all')
      assert.equal(await en.locator('#admin-broadcast-agent').inputValue(), 'all')
      await en.locator('[data-testid="admin-broadcast-preview"]').click()
      const previewCall = await waitForPost('admin_broadcast_preview', {
        type: 'sendmessage',
        audience: 'all',
        agent: 'all',
        panel_code: 'all',
        days: 0,
      })
      assert.deepEqual(Object.keys(payloadOf(previewCall)).sort(), [
        'agent',
        'audience',
        'days',
        'panel_code',
        'type',
      ])

      await waitDialogs(en, 1)
      const sendConfirm = topDialog(en).getByRole('button', {
        name: 'Send broadcast',
        exact: true,
      })
      // The first attempt conflicts (one-shot mock 409): the sheet stays open
      // with the inline error, the confirm re-enables, and the retry must
      // replay the same stored idempotency key.
      await sendConfirm.click()
      await assertDisabledWhilePending(
        sendConfirm,
        'broadcast send confirm must be disabled while pending',
      )
      await topDialog(en).getByText('conflict', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'send sheet must stay open after the 409')
      assert.equal(await sendConfirm.isEnabled(), true, 'send confirm must re-enable after the 409')
      const conflictPayload = payloadOf(
        await waitForPost('admin_broadcast_send', { type: 'sendmessage' }),
      )
      const sendPosts = () =>
        state.requests.filter(
          (request) => request.action === 'admin_broadcast_send' && request.method === 'POST',
        )
      assert.equal(sendPosts().length, 1, 'expected exactly one send POST after the 409')
      assert.equal(
        state.broadcastQueue.manual_active,
        false,
        'a conflicted send must not mutate the queue',
      )
      assert.ok(
        typeof conflictPayload.idempotency_key === 'string' &&
          conflictPayload.idempotency_key.trim(),
        'conflicted send must carry a non-empty string idempotency_key',
      )

      await sendConfirm.click()
      await assertDisabledWhilePending(
        sendConfirm,
        'broadcast send confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      const sendCall = await waitForPost('admin_broadcast_send', { type: 'sendmessage' })
      const sendPayload = payloadOf(sendCall)
      assert.equal(sendPosts().length, 2, 'expected exactly two send POSTs after the retry')
      assert.deepEqual(
        sendPayload,
        conflictPayload,
        'send retry must replay the same keyed payload',
      )
      assert.equal(
        sendPayload.idempotency_key,
        conflictPayload.idempotency_key,
        'send retry must reuse the same idempotency_key after the 409',
      )
      assert.deepEqual(Object.keys(sendPayload).sort(), [
        'agent',
        'audience',
        'button',
        'days',
        'idempotency_key',
        'message',
        'panel_code',
        'pin',
        'type',
      ])
      assert.ok(
        typeof sendPayload.idempotency_key === 'string' && sendPayload.idempotency_key.trim(),
        'broadcast send must include a non-empty string idempotency_key',
      )
      assert.equal(sendPayload.message, 'Hello {name}')
      assert.equal(sendPayload.pin, false)

      // The status refetch after the send shows the active manual queue.
      const cancelButton = en.locator('[data-testid="admin-broadcast-cancel"]')
      await cancelButton.waitFor()
      await cancelButton.click()
      await waitDialogs(en, 1)
      const cancelConfirm = topDialog(en).getByRole('button', {
        name: 'Stop sending',
        exact: true,
      })
      await cancelConfirm.click()
      await assertDisabledWhilePending(
        cancelConfirm,
        'broadcast cancel confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await waitForPost('admin_broadcast_cancel', {})
      // The post-cancel status refetch exposes the smart queue instead.
      await en.locator('[data-testid="admin-broadcast-smart-cancel"]').waitFor()
      await cancelButton.waitFor({ state: 'detached' })

      const smartCancelButton = en.locator('[data-testid="admin-broadcast-smart-cancel"]')
      await smartCancelButton.click()
      await waitDialogs(en, 1)
      const smartCancelConfirm = topDialog(en).getByRole('button', {
        name: 'Stop smart sending',
        exact: true,
      })
      await smartCancelConfirm.click()
      await assertDisabledWhilePending(
        smartCancelConfirm,
        'smart cancel confirm must be disabled while pending',
      )
      await successToast(en)
      await waitDialogs(en, 0)
      await waitForPost('admin_smart_cancel', {})
      await smartCancelButton.waitFor({ state: 'detached' })
      await broadcast.getByText('Nothing is queued right now.', { exact: true }).waitFor()
      await snap(en, 'task-8-admin-broadcast')
    })

    // ------------------------------------------------------------------
    // User operations (Phase 2D3): mass balance with a conflicted retry,
    // channel exemption from user detail, receipt hard delete.
    // ------------------------------------------------------------------
    await step('mass balance confirms, retries the same key and credits targets', async () => {
      await openAdminTab('Users')
      const section = en.locator('[data-testid="admin-mass-balance"]')
      await section.waitFor()
      await en.locator('#admin-mass-balance-agent').waitFor()
      const metaGets = state.requests.filter((request) => request.action === 'admin_users_mass_balance_meta' && request.method === 'GET')
      assert.ok(metaGets.length > 0, 'admin_users_mass_balance_meta GET not called')
      assert.equal(await en.locator('#admin-mass-balance-agent').inputValue(), 'all')
      assert.equal(await en.locator('#admin-mass-balance-customer-type').inputValue(), 'all')
      await en.locator('#admin-mass-balance-agent').selectOption('f')
      assert.ok((await en.locator('[data-testid="admin-mass-balance-targets"]').innerText()).includes('2'), 'target count must come from meta counts')
      await en.locator('#admin-mass-balance-amount').fill('1000')
      await en.locator('#admin-mass-balance-notify').check()
      const balancesBefore = state.users.map((user) => user.balance)
      await en.locator('[data-testid="admin-mass-balance-apply"]').click()
      await waitDialogs(en, 1)
      const applyConfirm = topDialog(en).getByRole('button', { name: 'Add balance to targets', exact: true })
      await applyConfirm.click()
      await assertDisabledWhilePending(applyConfirm, 'mass balance confirm must be disabled while pending')
      await topDialog(en).getByText('Targets changed; retry.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'mass balance sheet must stay open after the 409')
      const conflictPayload = payloadOf(await waitForPost('admin_users_mass_balance', { agent: 'f' }))
      await applyConfirm.click()
      await successToast(en)
      await waitDialogs(en, 0)
      const appliedCall = await waitForPost('admin_users_mass_balance', { agent: 'f' })
      const appliedPayload = payloadOf(appliedCall)
      assert.deepEqual(Object.keys(appliedPayload).sort(), ['agent', 'amount', 'customer_type', 'idempotency_key', 'notify'])
      assert.ok(typeof appliedPayload.idempotency_key === 'string' && appliedPayload.idempotency_key.trim(), 'mass balance must send a non-empty idempotency_key')
      assert.equal(appliedPayload.idempotency_key, conflictPayload.idempotency_key, 'mass balance retry must reuse the same key')
      assert.equal(appliedPayload.amount, 1000)
      assert.equal(appliedPayload.notify, true)
      assert.deepEqual(state.users.map((user) => user.balance), balancesBefore.map((balance) => balance + 1000), 'every targeted user must be credited once')
      await snap(en, 'task-9-admin-mass-balance')
    })

    await step('user detail exempts the channel check', async () => {
      await openAdminTab('Users')
      const users = en.locator('[data-testid="admin-users"]')
      await users.getByText('alice', { exact: true }).click()
      const detail = en.locator('[data-testid="admin-user-detail"]')
      await detail.waitFor()
      // The action buttons live in the detail sheet, outside the identity block.
      await topDialog(en).locator('[data-testid="admin-user-channel-exempt"]').click()
      // The detail sheet stays mounted underneath its confirm sheet.
      await waitDialogs(en, 2)
      const exemptConfirm = topDialog(en).getByRole('button', { name: 'Confirm', exact: true })
      await exemptConfirm.click()
      await assertDisabledWhilePending(exemptConfirm, 'channel exempt confirm must be disabled while pending')
      await successToast(en)
      await waitDialogs(en, 1)
      const exemptCall = await waitForPost('admin_user_channel_exempt', { target_user_id: 7001 })
      assert.deepEqual(Object.keys(payloadOf(exemptCall)).sort(), ['idempotency_key', 'target_user_id'])
      assert.ok(typeof payloadOf(exemptCall).idempotency_key === 'string' && payloadOf(exemptCall).idempotency_key.trim(), 'channel exempt must send a non-empty idempotency_key')
      assert.deepEqual(state.channelExemptRequests, ['7001'])
      await en.keyboard.press('Escape')
      await waitDialogs(en, 0)
    })

    await step('receipt delete removes the waiting row with a keyed payload', async () => {
      await openAdminTab('Payments')
      const receipts = en.locator('[data-testid="admin-receipts"]')
      await receipts.waitFor()
      const row = receipts.locator('li', { hasText: DELETE_RECEIPT.id_order })
      await row.waitFor()
      const rowId = DELETE_RECEIPT.id_order
      const rowsBefore = await receipts.locator('li').count()
      await row.locator('[data-testid="admin-receipt-delete"]').click()
      await waitDialogs(en, 1)
      const deleteConfirm = topDialog(en).getByRole('button', { name: 'Delete receipt', exact: true })
      await deleteConfirm.click()
      await assertDisabledWhilePending(deleteConfirm, 'receipt delete confirm must be disabled while pending')
      await successToast(en)
      await waitDialogs(en, 0)
      const deleteCall = await waitForPost('admin_receipt_delete', { receipt_id: rowId })
      assert.deepEqual(Object.keys(payloadOf(deleteCall)).sort(), ['idempotency_key', 'receipt_id'])
      assert.ok(typeof payloadOf(deleteCall).idempotency_key === 'string' && payloadOf(deleteCall).idempotency_key.trim(), 'receipt delete must send a non-empty idempotency_key')
      await receipts.locator('li', { hasText: rowId }).waitFor({ state: 'detached' })
      assert.equal(await receipts.locator('li').count(), rowsBefore - 1, 'deleted receipt must leave the list')
      await snap(en, 'task-9-admin-receipt-delete')
    })

    // ------------------------------------------------------------------
    // Import approvals (Phase 2D4): approve with a failed same-key retry,
    // then deny the next pending request.
    // ------------------------------------------------------------------
    await step('import approvals decide with a retried key and refresh the queue', async () => {
      await openAdminTab('Notifications')
      const notifications = en.locator('[data-testid="admin-notifications"]')
      await notifications.waitFor()
      const imports = notifications.locator('[data-testid="admin-imports"]')
      await imports.waitFor()
      const importReads = state.requests.filter((request) => request.action === 'admin_import_requests' && request.method === 'GET')
      assert.ok(importReads.length > 0, 'admin_import_requests GET not called')

      // Combined notification badge: 2 import requests + 7 pending receipts.
      const badge = en.locator('[data-testid="admin-notifications-badge"]')
      await badge.waitFor()
      assert.equal((await badge.textContent()).trim(), '9', 'notifications badge must show the combined pending count')

      // Compact pending-receipts card renders the mocked count and switches tabs.
      const receiptsCard = notifications.locator('[data-testid="admin-notifications-receipts"]')
      await receiptsCard.waitFor()
      await receiptsCard.getByText('7', { exact: true }).waitFor()
      await receiptsCard.locator('[data-testid="admin-notifications-open-payments"]').click()
      await en.locator('[data-testid="admin-receipts"]').waitFor()
      await openAdminTab('Notifications')
      await notifications.waitFor()

      await snap(en, 'notifications-tab')

      const approveRow = imports.locator('li', { hasText: '#41' })
      await approveRow.locator('[data-testid="admin-import-approve"]').click()
      await waitDialogs(en, 1)
      const approveConfirm = topDialog(en).getByRole('button', { name: 'Approve', exact: true })
      await approveConfirm.click()
      await assertDisabledWhilePending(approveConfirm, 'import approve confirm must be disabled while pending')
      await topDialog(en).getByText('Server error. Please try again.', { exact: true }).waitFor()
      assert.equal(await dialogCount(en), 1, 'import sheet must stay open after the failed decision')
      const failedPayload = payloadOf(await waitForPost('admin_import_decide', { import_id: 41 }))
      await approveConfirm.click()
      await en.getByText('Import request approved', { exact: true }).first().waitFor()
      await waitDialogs(en, 0)
      const approvedPayload = payloadOf(await waitForPost('admin_import_decide', { import_id: 41 }))
      assert.deepEqual(Object.keys(approvedPayload).sort(), ['decision', 'idempotency_key', 'import_id'])
      assert.equal(state.requests.filter((request) => request.action === 'admin_import_decide').length, 2, 'expected exactly one failed and one retried decision')
      assert.equal(approvedPayload.idempotency_key, failedPayload.idempotency_key, 'import decision retry must reuse the same key')
      assert.equal(approvedPayload.decision, 'approve')
      await approveRow.waitFor({ state: 'detached' })

      const denyRow = imports.locator('li', { hasText: '#42' })
      await denyRow.getByText('https://sub.example.com/url-token', { exact: true }).waitFor()
      assert.equal(await denyRow.locator('a').count(), 0, 'sub_url must render as plain text, never an anchor')
      await denyRow.locator('[data-testid="admin-import-deny"]').click()
      await waitDialogs(en, 1)
      await topDialog(en).getByRole('button', { name: 'Deny', exact: true }).click()
      await en.getByText('Import request denied', { exact: true }).first().waitFor()
      await waitDialogs(en, 0)
      const deniedPayload = payloadOf(await waitForPost('admin_import_decide', { import_id: 42 }))
      assert.equal(deniedPayload.decision, 'deny')
      assert.deepEqual(state.importDecisions.map((row) => [row.import_id, row.status]), [[41, 'approved'], [42, 'denied']])
      await en.getByText('No pending import requests.', { exact: true }).waitFor()
      await snap(en, 'task-6-admin-imports')
    })

    await step('notifications tab owns import approvals; users tab does not', async () => {
      await openAdminTab('Users')
      assert.equal(await en.locator('[data-testid="admin-imports"]').count(), 0, 'AdminImports must not render in the Users tab')
      await openAdminTab('Notifications')
      await en.locator('[data-testid="admin-notifications"]').waitFor()
    })

    // ------------------------------------------------------------------
    // Manual configs (Phase 2D4b): add with a failed same-key retry, edit,
    // delete, and the locked sold record.
    // ------------------------------------------------------------------
    await step('manual configs add retries the same key, edits and deletes', async () => {
      await openAdminTab('Catalog')
      const manual = en.locator('[data-testid="admin-manual-configs"]')
      await manual.waitFor()
      await manual.locator('[data-testid="admin-manual-configs-panel"]').selectOption('panel-a')
      const soldRow = manual.locator('li', { hasText: 'cfg-beta' })
      await soldRow.waitFor()
      assert.equal(await soldRow.locator('[data-testid="admin-manual-config-delete"]').isDisabled(), true, 'sold record delete must be locked')
      assert.equal(await soldRow.locator('[data-testid="admin-manual-config-edit"]').isDisabled(), true, 'sold record edit must be locked')
      await manual.locator('[data-testid="admin-manual-configs-panel"]').selectOption('panel-b')
      await manual.locator('li', { hasText: 'cfg-alpha' }).waitFor({ state: 'detached' })
      await manual.locator('[data-testid="admin-manual-configs-panel"]').selectOption('panel-a')
      await manual.locator('li', { hasText: 'cfg-alpha' }).waitFor()

      await manual.locator('[data-testid="admin-manual-config-product"]').selectOption('prd101')
      await manual.locator('[data-testid="admin-manual-config-content"]').fill('#cfg-gamma\nvless://gamma')
      await manual.locator('[data-testid="admin-manual-config-add"]').click()
      await en.getByText('Server error. Please try again.', { exact: true }).first().waitFor()
      await manual.locator('[data-testid="admin-manual-config-add"]').click()
      await en.getByText('Configs added', { exact: true }).first().waitFor()
      const addCalls = state.requests.filter((request) => request.action === 'admin_manual_config_add' && request.method === 'POST')
      assert.equal(addCalls.length, 2, 'expected exactly one failed and one retried add')
      assert.equal(payloadOf(addCalls[1]).idempotency_key, payloadOf(addCalls[0]).idempotency_key, 'manual config add retry must reuse the same key')
      assert.deepEqual(Object.keys(payloadOf(addCalls[1])).sort(), ['configs', 'idempotency_key', 'panel_name', 'product_code'])
      assert.ok(payloadOf(addCalls[1]).idempotency_key, 'add must carry an idempotency key')
      await manual.locator('li', { hasText: 'cfg-gamma' }).waitFor()

      const alphaRow = manual.locator('li', { hasText: 'cfg-alpha' })
      await alphaRow.locator('[data-testid="admin-manual-config-edit"]').click()
      await waitDialogs(en, 1)
      await topDialog(en).locator('[data-testid="admin-manual-config-edit-content"]').fill('vless://alpha-updated')
      await topDialog(en).locator('[data-testid="admin-manual-config-edit-save"]').click()
      await en.getByText('Config updated', { exact: true }).first().waitFor()
      await waitDialogs(en, 0)
      assert.equal(state.manualConfigUpdates.at(-1).content, 'vless://alpha-updated')
      assert.deepEqual(Object.keys(state.manualConfigUpdates.at(-1)).sort(), ['config_id', 'content', 'idempotency_key'])

      await alphaRow.locator('[data-testid="admin-manual-config-delete"]').click()
      await waitDialogs(en, 1)
      await topDialog(en).getByRole('button', { name: 'Delete', exact: true }).click()
      await en.getByText('Config deleted', { exact: true }).first().waitFor()
      await waitDialogs(en, 0)
      const deletePayload = payloadOf(state.requests.filter((request) => request.action === 'admin_manual_config_delete').at(-1))
      assert.deepEqual(Object.keys(deletePayload).sort(), ['config_id', 'idempotency_key'])
      await alphaRow.waitFor({ state: 'detached' })
      await snap(en, 'task-8-admin-manual-configs')
    })

    // ------------------------------------------------------------------
    // Manual order (Phase 2D4c): one POST with a failed same-key retry,
    // free mode, and the duplicate-identity error.
    // ------------------------------------------------------------------
    await step('manual order creates with a same-key retry, free mode and duplicate guard', async () => {
      // Earlier smoke flows mutate the shared fixtures this flow asserts on
      // (the catalog group-price step raises product 101 to 138000 and user
      // operations credit 7001), so re-pin the preconditions from the plan
      // (GF-06: user 7001 balance 125000, product 101 price 120000) and
      // restore them afterwards.
      const orderUser = state.users.find((user) => user.id === '7001')
      const orderProduct = state.products.find((product) => product.id === 101)
      const savedBalance = orderUser.balance
      const savedPrice = orderProduct.price
      orderUser.balance = 125000
      orderProduct.price = 120000
      try {
        await openAdminTab('Orders')
        const manualOrder = en.locator('[data-testid="admin-manual-order"]')
        await manualOrder.waitFor()
        await manualOrder.locator('[data-testid="admin-manual-order-user"]').fill('7001')
        await manualOrder.locator('[data-testid="admin-manual-order-panel"]').selectOption('panel-a')
        await manualOrder.locator('[data-testid="admin-manual-order-product"]').selectOption('101')
        await manualOrder.locator('[data-testid="admin-manual-order-username"]').fill('newsvc1')
        await manualOrder.locator('[data-testid="admin-manual-order-create"]').click()
        await waitDialogs(en, 1)
        await en.getByRole('button', { name: 'Create order', exact: true }).click()
        await en.getByText('Server error. Please try again.', { exact: true }).first().waitFor()
        await waitDialogs(en, 1)
        await en.getByRole('button', { name: 'Create order', exact: true }).click()
        await en.getByText('Order created', { exact: true }).first().waitFor()
        await waitDialogs(en, 0)
        const orderCalls = state.requests.filter((request) => request.action === 'admin_manual_order_create' && request.method === 'POST')
        assert.equal(orderCalls.length, 2, 'expected exactly one failed and one retried create')
        assert.equal(payloadOf(orderCalls[1]).idempotency_key, payloadOf(orderCalls[0]).idempotency_key, 'manual order retry must reuse the same key')
        assert.deepEqual(Object.keys(payloadOf(orderCalls[1])).sort(), ['expected_price', 'idempotency_key', 'mode', 'note', 'panel_name', 'product_id', 'target_user_id', 'username'])
        assert.equal(state.manualOrders.at(-1).charged, 120000)

        await manualOrder.locator('[data-testid="admin-manual-order-mode-free"]').click()
        await manualOrder.locator('[data-testid="admin-manual-order-username"]').fill('newsvc2')
        await manualOrder.locator('[data-testid="admin-manual-order-create"]').click()
        await waitDialogs(en, 1)
        await en.getByRole('button', { name: 'Create order', exact: true }).click()
        const freeCall = await waitForPost('admin_manual_order_create', { username: 'newsvc2' })
        await waitDialogs(en, 0)
        assert.equal(payloadOf(freeCall).mode, 'free')
        assert.notEqual(payloadOf(freeCall).idempotency_key, payloadOf(orderCalls[0]).idempotency_key, 'a new order must mint a new key')
        assert.equal(state.manualOrders.at(-1).charged, 0)

        await manualOrder.locator('[data-testid="admin-manual-order-username"]').fill('dupsvc')
        await manualOrder.locator('[data-testid="admin-manual-order-create"]').click()
        await waitDialogs(en, 1)
        await en.getByRole('button', { name: 'Create order', exact: true }).click()
        await en.getByText('This service username already exists.', { exact: true }).first().waitFor()
        await waitDialogs(en, 1)
        await topDialog(en).getByRole('button', { name: 'Cancel', exact: true }).click()
        await waitDialogs(en, 0)
        await snap(en, 'task-6-admin-manual-order')
      } finally {
        orderUser.balance = savedBalance
        orderProduct.price = savedPrice
      }
    })

    // ------------------------------------------------------------------
    // Account transfer (Phase 2D5): blocked preview, stale-plan 409 on a
    // new attempt key, failed merge retried with the same key, then merge.
    // ------------------------------------------------------------------
    await step('account transfer previews blockers and retries keyed merges', async () => {
      const savedUsers = state.users.map((user) => ({ ...user }))
      const sourceUser = state.users.find((user) => user.id === '7001')
      const targetUser = state.users.find((user) => user.id === '7002')
      const savedSourceBalance = sourceUser.balance
      const savedTargetBalance = targetUser.balance
      try {
        await openAdminTab('Users')
        const users = en.locator('[data-testid="admin-users"]')
        await users.getByText('alice', { exact: true }).waitFor()
        await users.getByText('alice', { exact: true }).click()
        await en.locator('[data-testid="admin-user-detail"]').waitFor()
        const transfer = en.locator('[data-testid="admin-user-transfer"]')
        await transfer.waitFor()
        const targetInput = transfer.locator('[data-testid="admin-user-transfer-to"]')
        const confirmInput = transfer.locator('[data-testid="admin-user-transfer-confirm"]')
        const submit = transfer.locator('[data-testid="admin-user-transfer-submit"]')

        // Blocked preview: a source cannot be merged into itself.
        await targetInput.fill('7001')
        await waitForGet('admin_user_transfer_preview', { from_user_id: '7001', to_user_id: '7001' })
        const blockers = transfer.locator('[data-testid="admin-user-transfer-blockers"]')
        await blockers.getByText('The source and target are the same account.', { exact: true }).waitFor()
        assert.equal(await submit.isDisabled(), true, 'submit must be disabled while the preview is blocked')
        assert.equal(
          state.requests.filter((request) => request.action === 'admin_user_transfer').length,
          0,
          'a blocked preview must never POST a transfer',
        )

        // Allowed preview; the first attempt answers a stale-plan 409.
        await targetInput.fill('7002')
        await waitForGet('admin_user_transfer_preview', { from_user_id: '7001', to_user_id: '7002' })
        await confirmInput.fill('7001')
        await submit.click()
        await waitDialogs(en, 2)
        await waitForPost('admin_user_transfer', { from_user_id: '7001', to_user_id: '7002' })
        // openConfirm starts the write as the sheet opens, so the confirm
        // button is already disabled while the 409-bound request is in
        // flight (a real click could never be delivered).
        await assertDisabledWhilePending(
          topDialog(en).getByRole('button', { name: 'Transfer account', exact: true }),
          'transfer confirm must be disabled while pending',
        )
        await en.getByText('The accounts changed; the preview is being refreshed.', { exact: true }).first().waitFor()
        await waitDialogs(en, 1)
        // The 409 closes the sheet, drops the key and refetches the preview.
        await waitForGet('admin_user_transfer_preview', { from_user_id: '7001', to_user_id: '7002' }, 2)

        // Second attempt fails once with a 500; the still-open sheet retries
        // with its stored key and succeeds.
        await submit.click()
        await waitDialogs(en, 2)
        await waitForPost('admin_user_transfer', { from_user_id: '7001', to_user_id: '7002' })
        const retryConfirm = topDialog(en).getByRole('button', { name: 'Transfer account', exact: true })
        await en.getByText('Server error. Please try again.', { exact: true }).first().waitFor()
        assert.equal(await dialogCount(en), 2, 'the transfer sheet must stay open after the failed merge')
        await retryConfirm.click()
        await en.getByText('Account transferred successfully', { exact: true }).first().waitFor()
        await waitDialogs(en, 1)

        const transferPosts = state.requests.filter(
          (request) => request.action === 'admin_user_transfer' && request.method === 'POST',
        )
        assert.equal(transferPosts.length, 3, 'expected exactly 409, 500 and successful transfer POSTs')
        const [first, second, third] = transferPosts.map(payloadOf)
        assert.notEqual(first.idempotency_key, second.idempotency_key, 'a 409 must start a new attempt with a new key')
        assert.equal(second.idempotency_key, third.idempotency_key, 'the 500 retry must reuse the same key')
        assert.deepEqual(
          Object.keys(third).sort(),
          ['confirm_user_id', 'expected_plan', 'from_user_id', 'idempotency_key', 'to_user_id'],
        )
        assert.equal(third.expected_plan, 'a'.repeat(64))
        assert.equal(third.confirm_user_id, '7001')
        assert.equal(state.transfers.length, 1, 'exactly one merge recorded')
        assert.equal(state.users.some((user) => user.id === '7001'), false, 'source must be removed')
        assert.equal(
          state.users.find((user) => user.id === '7002').balance,
          savedTargetBalance + savedSourceBalance,
          'target must receive the source balance',
        )
        await snap(en, 'task-6-admin-transfer')
      } finally {
        state.users = savedUsers.map((user) => ({ ...user }))
      }
    })

    // ------------------------------------------------------------------
    // Panels (Phase 2E1): the method editor fails once, then saves without
    // an idempotency key; the namecustom prefix goes only with prefix methods.
    // ------------------------------------------------------------------
    await step('panels username method editor fails once then saves', async () => {
      const savedPanels = state.panels.map((row) => ({ ...row }))
      try {
        await openAdminTab('Panels')
        const panels = en.locator('[data-testid="admin-panels"]')
        await panels.waitFor()
        const row = en.locator('[data-testid="admin-panel-row"]').filter({ hasText: 'panel-a' })
        await row.waitFor()
        await row.locator('[data-testid="admin-panel-edit"]').click()
        await row.locator('[data-testid="admin-panel-method-select"]').selectOption('customTextSequential')
        const namecustom = row.locator('[data-testid="admin-panel-namecustom-input"]')
        await namecustom.waitFor()
        await namecustom.fill('mirza')
        await row.locator('[data-testid="admin-panel-save"]').click()
        await assertDisabledWhilePending(
          row.locator('[data-testid="admin-panel-save"]'),
          'panel save must be disabled while pending',
        )
        await en.getByText('Server error. Please try again.', { exact: true }).first().waitFor()
        await panels.locator('[data-testid="admin-panel-error"]').waitFor()
        assert.equal(
          await row.locator('[data-testid="admin-panel-method-select"]').isVisible(),
          true,
          'the editor must stay open after a failed save',
        )
        const firstSet = await waitForPost('admin_panel_username_method_set', { panel_name: 'panel-a' })

        await row.locator('[data-testid="admin-panel-save"]').click()
        await en.getByText('Username method saved', { exact: true }).first().waitFor()
        const posts = state.requests.filter(
          (request) =>
            request.action === 'admin_panel_username_method_set' && request.method === 'POST',
        )
        assert.equal(posts.length, 2, 'expected exactly one failed and one retried set')
        const secondSet = posts[1]
        assert.deepEqual(Object.keys(payloadOf(firstSet)).sort(), [
          'method_username',
          'namecustom',
          'panel_name',
        ])
        assert.deepEqual(Object.keys(payloadOf(secondSet)).sort(), [
          'method_username',
          'namecustom',
          'panel_name',
        ])
        assert.deepEqual(payloadOf(secondSet), payloadOf(firstSet))
        assert.equal(state.panelMethodSets.length, 1, 'only the successful set is recorded')
        await row.getByText('Custom text + sequential number', { exact: true }).waitFor()
        await row.getByText('mirza', { exact: true }).waitFor()
        await snap(en, 'task-6-admin-panels')
      } finally {
        state.panels = savedPanels
        state.panelMethodFailOnce = true
        state.panelMethodSets = []
      }
    })

    // ------------------------------------------------------------------
    // Panel credentials (Phase 3C): the editor reads masked hints only,
    // inputs never prefill, a clear wins over a typed value, and the first
    // save fails once (422) before the retry succeeds.
    // ------------------------------------------------------------------
    await step('admin panel credentials: masked read, clear wins, 422 retry', async () => {
      await openAdminTab('Panels')
      const panels = en.locator('[data-testid="admin-panels"]')
      await panels.waitFor()
      const row = en.locator('[data-testid="admin-panel-row"]').filter({ hasText: 'panel-a' })
      await row.locator('[data-testid="admin-panel-credentials-open"]').click()
      const editor = row.locator('[data-testid="admin-panel-credentials"]')
      await editor.waitFor()
      await editor.locator('[data-testid="admin-panel-credential-hint-password_panel"]').getByText('••••pass').waitFor()
      const password = editor.locator('[data-testid="admin-panel-credential-input-password_panel"]')
      assert.equal(await password.inputValue(), '', 'credential inputs never prefill the hint')
      await password.fill('new-pass-1234')
      await editor.locator('[data-testid="admin-panel-credential-clear-secret_code"]').check()
      await editor.locator('[data-testid="admin-panel-credentials-save"]').click()
      await assertDisabledWhilePending(
        editor.locator('[data-testid="admin-panel-credentials-save"]'),
        'credential save must be disabled while pending',
      )
      await editor.locator('[data-testid="admin-panel-credentials-error"]').waitFor()
      await editor.locator('[data-testid="admin-panel-credentials-save"]').click()
      await en.getByText('Panel credentials saved', { exact: true }).first().waitFor()
      assert.equal(state.panelCredentialSets.length, 1, 'only the successful set is recorded')
      assert.deepEqual(Object.keys(state.panelCredentialSets[0]).sort(), ['clear_secret_code', 'panel_name', 'password_panel'])
      assert.equal(state.panelCredentialSets[0].password_panel, 'new-pass-1234')
      await editor.locator('[data-testid="admin-panel-credential-hint-password_panel"]').getByText('••••1234').waitFor()
      await editor.locator('[data-testid="admin-panel-credential-hint-secret_code"]').getByText('Not set').waitFor()
      await snap(en, 'task-5-admin-panel-credentials')
      state.panelCredentialFailOnce = true
      state.panelCredentialSets = []
      state.panelCredentials = structuredClone(ADMIN_PANEL_CREDENTIALS)
    })

    // ------------------------------------------------------------------
    // Panels CRUD (P3b): create -> edit status/agent -> live inbounds ->
    // clear -> guarded delete (wrong name, right name) and the invoice 409.
    // ------------------------------------------------------------------
    await step('panels CRUD: create, edit, inbounds clear and guarded delete', async () => {
      const savedPanels = state.panels.map((row) => ({ ...row }))
      const savedCredentials = structuredClone(state.panelCredentials)
      const savedInbounds = structuredClone(state.panelInbounds)
      const savedInvoiceRefs = { ...state.panelInvoiceRefs }
      try {
        await openAdminTab('Panels')
        const panels = en.locator('[data-testid="admin-panels"]')
        await panels.waitFor()

        // Create: a taken name maps to the §G2 message, then the real create.
        await panels.locator('[data-testid="admin-panel-create-open"]').click()
        const create = en.locator('[data-testid="admin-panel-create-sheet"]')
        await create.waitFor()
        await create.locator('[data-testid="admin-panel-create-name"]').fill('panel-a')
        await create.locator('[data-testid="admin-panel-create-type"]').selectOption('marzban')
        await create.locator('[data-testid="admin-panel-create-url"]').fill('https://panel-new.example.com')
        await create.locator('[data-testid="admin-panel-create-username"]').fill('newadmin')
        await create.locator('[data-testid="admin-panel-create-password"]').fill('secret-new-pass')
        await en.locator('[data-testid="admin-panel-create-submit"]').click()
        const nameTaken = create.locator('[data-testid="admin-panel-create-error"]')
        await nameTaken.waitFor()
        assert.equal((await nameTaken.textContent())?.trim(), 'That panel name is already used.')
        assert.equal(state.panelCreates.length, 0, 'a taken name must not create a row')

        // Custom agent mode with a blank id blocks submit and explains why.
        await create.locator('[data-testid="admin-panel-create-agent-mode"]').selectOption('custom')
        const createAgentId = create.locator('[data-testid="admin-panel-create-agent-id"]')
        await createAgentId.waitFor()
        assert.equal(
          await en.locator('[data-testid="admin-panel-create-submit"]').isDisabled(),
          true,
          'a blank custom agent id must block submit',
        )
        await create
          .getByText('Enter a user ID for the allowed representative.', { exact: true })
          .waitFor()
        await createAgentId.fill('7001')
        assert.equal(await en.locator('[data-testid="admin-panel-create-submit"]').isDisabled(), false)
        await create.locator('[data-testid="admin-panel-create-agent-mode"]').selectOption('all')

        // Create: credential shape follows the type; the all-agent default is omitted.
        await create.locator('[data-testid="admin-panel-create-name"]').fill('panel-new')
        await en.locator('[data-testid="admin-panel-create-submit"]').click()
        const createPost = await waitForPost('admin_panel_create', { name: 'panel-new', type: 'marzban' })
        const createdPayload = payloadOf(createPost)
        assert.equal(createdPayload.password, 'secret-new-pass')
        assert.equal(createdPayload.url, 'https://panel-new.example.com')
        assert.equal(createdPayload.agent, undefined, 'the all-agent default must be omitted')
        assert.equal(state.panelCreates.length, 1)
        const newPanel = state.panels.find((row) => row.name === 'panel-new')
        assert.ok(newPanel, 'the created panel must reach the store')
        const newRow = en.locator('[data-testid="admin-panel-row"]').filter({ hasText: 'panel-new' })
        await newRow.waitFor()

        // Edit: the detail read seeds the form and prices before any save.
        await newRow.locator('[data-testid="admin-panel-detail-open"]').click()
        const detail = en.locator('[data-testid="admin-panel-detail"]')
        await detail.waitFor()
        await waitForGet('admin_panel_detail', { panel_id: String(newPanel.id) })
        await waitForGet('admin_panel_inbounds_get', { panel_name: 'panel-new' })
        const sublink = detail.locator('[data-testid="admin-panel-field-sublink"]')
        assert.equal(await sublink.inputValue(), 'onsublink', 'the detail read must seed the form')
        await detail
          .locator('[data-testid="admin-panel-price-priceextravolume"]')
          .getByText('4000', { exact: true })
          .waitFor()
        await detail.locator('[data-testid="admin-panel-field-status"]').selectOption('disable')
        await detail.locator('[data-testid="admin-panel-field-agent"]').fill('7001')
        await detail.locator('[data-testid="admin-panel-detail-save"]').click()
        const updatePost = await waitForPost('admin_panel_update', {
          panel_id: newPanel.id,
          status: 'disable',
          agent: '7001',
        })
        assert.deepEqual(Object.keys(payloadOf(updatePost)).sort(), ['agent', 'panel_id', 'status'])
        await en.getByText('Panel saved.', { exact: true }).first().waitFor()
        assert.equal(state.panelUpdates.length, 1)

        // A draft survives a background refetch triggered by a sibling section.
        await sublink.selectOption('offsublink')

        // Inbounds: stored selection, live Marzban catalogue, confirmed clear.
        const inbounds = detail.locator('[data-testid="admin-panel-inbounds"]')
        await inbounds.locator('[data-testid="admin-panel-inbounds-stored"]').getByText('11', { exact: true }).waitFor()
        await inbounds.locator('[data-testid="admin-panel-inbounds-live"]').getByText('vless: new-inbound-1', { exact: true }).waitFor()
        await inbounds.locator('[data-testid="admin-panel-inbounds-clear"]').click()
        await waitDialogs(en, 2)
        const clearConfirm = topDialog(en).getByRole('button', { name: 'Clear inbounds', exact: true })
        await clearConfirm.click()
        await assertDisabledWhilePending(clearConfirm, 'inbounds clear must be disabled while pending')
        await waitForPost('admin_panel_inbounds_clear', { panel_name: 'panel-new' })
        await en.getByText('Stored inbounds cleared.', { exact: true }).first().waitFor()
        await waitDialogs(en, 1)
        await detail.locator('[data-testid="admin-panel-inbounds-stored"]').waitFor({ state: 'detached' })
        assert.equal(state.panelInboundsClears.length, 1)
        assert.equal(
          await sublink.inputValue(),
          'offsublink',
          'a refetch must not clobber an in-progress edit',
        )

        // Rename: a taken name maps to the same §G2 message as create.
        const detailName = detail.locator('[data-testid="admin-panel-detail-name"]')
        await detailName.fill('panel-a')
        await detail.locator('[data-testid="admin-panel-detail-save"]').click()
        await en.getByText('That panel name is already used.', { exact: true }).first().waitFor()
        await detailName.fill('panel-new')

        // Delete: a wrong echoed name is refused with the typed-name message.
        const typed = detail.locator('[data-testid="admin-panel-delete-typed"]')
        await typed.fill('wrong-name')
        await detail.locator('[data-testid="admin-panel-delete-open"]').click()
        await waitDialogs(en, 2)
        await topDialog(en).getByRole('button', { name: 'Delete panel', exact: true }).click()
        await waitForPost('admin_panel_delete', { panel_id: newPanel.id, confirm_name: 'wrong-name' })
        await waitDialogs(en, 1)
        const mismatchError = detail.locator('[data-testid="admin-panel-delete-error"]')
        await mismatchError.waitFor()
        assert.equal(
          (await mismatchError.textContent())?.trim(),
          'To confirm, type the panel name: panel-new',
        )
        assert.ok(state.panels.some((row) => row.id === newPanel.id), 'a mismatched name must not delete')

        // Delete: the exact echoed name removes the row.
        await typed.fill('panel-new')
        await detail.locator('[data-testid="admin-panel-delete-open"]').click()
        await waitDialogs(en, 2)
        await topDialog(en).getByRole('button', { name: 'Delete panel', exact: true }).click()
        await waitForPost('admin_panel_delete', { panel_id: newPanel.id, confirm_name: 'panel-new' })
        await waitDialogs(en, 0)
        await newRow.waitFor({ state: 'detached' })
        assert.equal(state.panelDeletes.length, 1)

        // Delete: a panel referenced by invoices answers 409 and stays.
        const panelB = state.panels.find((row) => row.name === 'panel-b')
        const referencedRow = en.locator('[data-testid="admin-panel-row"]').filter({ hasText: 'panel-b' })
        await referencedRow.locator('[data-testid="admin-panel-detail-open"]').click()
        const referencedDetail = en.locator('[data-testid="admin-panel-detail"]')
        await referencedDetail.waitFor()
        await referencedDetail.locator('[data-testid="admin-panel-delete-typed"]').fill('panel-b')
        await referencedDetail.locator('[data-testid="admin-panel-delete-open"]').click()
        await waitDialogs(en, 2)
        await topDialog(en).getByRole('button', { name: 'Delete panel', exact: true }).click()
        await waitForPost('admin_panel_delete', { panel_id: panelB.id, confirm_name: 'panel-b' })
        await waitDialogs(en, 1)
        await referencedDetail
          .getByText('This panel is referenced by 3 invoice(s) and was not deleted.', { exact: true })
          .waitFor()
        assert.ok(state.panels.some((row) => row.name === 'panel-b'), 'a referenced panel must stay')

        // Delete: the last active panel is protected too.
        state.panelInvoiceRefs = {}
        state.panels.find((row) => row.name === 'panel-a').status = 'disabled'
        panelB.status = 'active'
        await referencedDetail.locator('[data-testid="admin-panel-delete-open"]').click()
        await waitDialogs(en, 2)
        await topDialog(en).getByRole('button', { name: 'Delete panel', exact: true }).click()
        await waitForPost('admin_panel_delete', { panel_id: panelB.id, confirm_name: 'panel-b' })
        await waitDialogs(en, 1)
        await referencedDetail
          .getByText('The last active panel cannot be deleted.', { exact: true })
          .waitFor()
        assert.ok(state.panels.some((row) => row.name === 'panel-b'), 'the last active panel must stay')
        await topDialog(en).getByRole('button', { name: 'Close', exact: true }).click()
        await waitDialogs(en, 0)

        // The create secret is written once and must never render or travel again.
        assert.equal(
          (await en.content()).includes('secret-new-pass'),
          false,
          'the panel secret must never render',
        )
        const afterCreate = state.requests.slice(state.requests.indexOf(createPost) + 1)
        for (const request of afterCreate) {
          assert.equal(
            JSON.stringify(request.params).includes('secret-new-pass'),
            false,
            `the panel secret leaked into ${request.action}`,
          )
        }
      } finally {
        state.panels = savedPanels
        state.panelCredentials = savedCredentials
        state.panelInbounds = savedInbounds
        state.panelInvoiceRefs = savedInvoiceRefs
        state.panelCreates = []
        state.panelUpdates = []
        state.panelDeletes = []
        state.panelInboundsClears = []
      }
    })

    // ------------------------------------------------------------------
    // Panel delete options (Task 7): a 409 opens the backup/migrate options,
    // the unreachable source blocks migration, the migrate loop stops on a
    // no-progress batch, and the backed-up delete needs the typed name plus
    // the live force box.
    // ------------------------------------------------------------------
    await step('admin panels: delete options, migrate stop rule and backed-up delete', async () => {
      const savedPanels = state.panels.map((row) => ({ ...row }))
      const savedUnreachable = state.panelDeleteOptionsUnreachable
      try {
        state.panelDeleteOptionsUnreachable = true
        state.panelDeleteOptionsCalls = []
        state.panelBackupDeletes = []
        state.panelMigrateLiveCalls = []
        state.panelMigrateFailOnce = true
        state.panelMigrateAbortOnce = true
        const requestStart = state.requests.length
        const panelB = state.panels.find((row) => row.name === 'panel-b')
        const row = en.locator('[data-testid="admin-panel-row"]').filter({ hasText: 'panel-b' })
        await row.locator('[data-testid="admin-panel-detail-open"]').click()
        const detail = en.locator('[data-testid="admin-panel-detail"]')
        await detail.waitFor()
        const typed = detail.locator('[data-testid="admin-panel-delete-typed"]')
        await typed.fill('panel-b')
        await detail.locator('[data-testid="admin-panel-delete-open"]').click()
        await waitDialogs(en, 2)
        await topDialog(en).getByRole('button', { name: 'Delete panel', exact: true }).click()
        await waitForPost('admin_panel_delete', { panel_id: panelB.id, confirm_name: 'panel-b' })
        await waitDialogs(en, 1)
        const options = detail.locator('[data-testid="admin-panel-delete-options"]')
        await options.waitFor()
        await waitForGet('admin_panel_delete_options', { panel_id: String(panelB.id) })
        await options
          .getByText('This panel is referenced by 3 invoice(s). Choose one of the options below.', { exact: true })
          .waitFor()

        // Unreachable source: migrate is blocked with the warning, backup stays enabled.
        const migrateButton = options.locator('[data-testid="admin-panel-delete-mode-migrate"]')
        assert.equal(await migrateButton.isDisabled(), true, 'an unreachable source must block migrate')
        await options
          .getByText('The source panel is unreachable; remaining traffic cannot be read, so only delete-with-backup is available.', { exact: true })
          .first()
          .waitFor()
        assert.equal(
          await options.locator('[data-testid="admin-panel-delete-mode-backup"]').isDisabled(),
          false,
          'the backup path must stay enabled',
        )

        // Reachable again: cancel, retrigger the 409 and refetch the options.
        await options.locator('[data-testid="admin-panel-delete-options-cancel"]').click()
        await options.waitFor({ state: 'detached' })
        state.panelDeleteOptionsUnreachable = false
        await detail.locator('[data-testid="admin-panel-delete-open"]').click()
        await waitDialogs(en, 2)
        await topDialog(en).getByRole('button', { name: 'Delete panel', exact: true }).click()
        await waitForGet('admin_panel_delete_options', { panel_id: String(panelB.id) }, 2)
        await options.waitFor()
        // The refetch must land before the migrate button leaves its blocked state.
        await options
          .getByText('The source panel is unreachable; remaining traffic cannot be read, so only delete-with-backup is available.', { exact: true })
          .first()
          .waitFor({ state: 'detached' })
        assert.equal(await migrateButton.isDisabled(), false)

        // Migrate: a mid-loop failure keeps the partial result, the sheet stays
        // open, and the retry resumes the failed batch with its stored key.
        await migrateButton.click()
        const start = options.locator('[data-testid="admin-panel-delete-migrate-start"]')
        await start.waitFor()
        const closeButton = topDialog(en).getByRole('button', { name: 'Close', exact: true })
        await start.click()
        await assertDisabledWhilePending(closeButton, 'the sheet must stay open while the migrate loop runs')
        const migrateError = options.locator('[data-testid="admin-panel-delete-migrate-error"]')
        await migrateError.waitFor()
        assert.equal(state.panelMigrateLiveCalls.length, 2)
        const [firstMigrate, failedMigrate] = state.panelMigrateLiveCalls
        assert.equal(firstMigrate.target_code, 'panel-a')
        assert.equal(firstMigrate.next_cursor, '')
        assert.equal(firstMigrate.batch_id, '')
        assert.equal(failedMigrate.next_cursor, 'inv-20')
        assert.equal(failedMigrate.batch_id, 'a'.repeat(32))
        assert.notEqual(firstMigrate.idempotency_key, failedMigrate.idempotency_key)
        // The partial state is surfaced, not discarded: one batch is listed and
        // the banner reports the remaining work instead of claiming "finished".
        assert.equal(
          await options.locator('[data-testid="admin-panel-delete-migrate-results"] li').count(),
          1,
        )
        assert.equal(
          (await options.locator('[data-testid="admin-panel-delete-migrate-outcome"]').textContent())?.trim(),
          'Batch done: 2 migrated, 0 failed, 2 remaining.',
        )
        assert.equal(await closeButton.isDisabled(), false, 'the sheet is editable again after the failure')

        // Retry 1: the source goes unreachable mid-batch. The client must stop,
        // keep the cursor on the last processed id and stay on the migrate
        // screen (no backup confirm as if the migration finished).
        await start.click()
        const unreachableText =
          'The source panel is unreachable; remaining traffic cannot be read, so only delete-with-backup is available.'
        await options.getByText(unreachableText, { exact: true }).first().waitFor()
        assert.equal(state.panelMigrateLiveCalls.length, 3)
        const abortedMigrate = state.panelMigrateLiveCalls[2]
        assert.equal(abortedMigrate.next_cursor, 'inv-20')
        assert.equal(abortedMigrate.batch_id, 'a'.repeat(32))
        assert.equal(
          abortedMigrate.idempotency_key,
          failedMigrate.idempotency_key,
          'the retry must replay the failed batch key instead of starting over',
        )
        assert.equal(
          await options.locator('[data-testid="admin-panel-delete-migrate-results"] li').count(),
          2,
        )
        assert.equal(
          (await options.locator('[data-testid="admin-panel-delete-migrate-outcome"]').textContent())?.trim(),
          unreachableText,
        )
        assert.equal(
          await options.locator('[data-testid="admin-panel-delete-options-backup"]').count(),
          0,
          'a source abort must never offer the backup delete as if the migration finished',
        )

        // Retry 2 resumes after the abort cursor; this batch makes no progress,
        // so the loop stops and the failed count is surfaced.
        await start.click()
        await options
          .getByText('2 service(s) were not migrated; deleting them needs the backup path and explicit confirmation.', { exact: true })
          .waitFor()
        assert.equal(state.panelMigrateLiveCalls.length, 4)
        const noProgressMigrate = state.panelMigrateLiveCalls[3]
        assert.equal(noProgressMigrate.next_cursor, 'inv-30')
        assert.equal(noProgressMigrate.batch_id, 'a'.repeat(32))
        assert.notEqual(
          noProgressMigrate.idempotency_key,
          abortedMigrate.idempotency_key,
          'a new cursor is a new intent, never a replay of the previous batch',
        )

        // The backed-up confirm is re-offered, but the force box is never
        // pre-checked: the operator has to acknowledge it explicitly.
        const confirm = options.locator('[data-testid="admin-panel-delete-options-confirm"]')
        const force = options.locator('[data-testid="admin-panel-delete-force-live"]')
        await confirm.waitFor()
        await force.waitFor()
        assert.equal(await force.isChecked(), false, 'failures never pre-check the live force box')
        await options
          .getByText('2 service(s) are still live and will be deleted if you confirm.', { exact: true })
          .first()
          .waitFor()
        await typed.fill('')
        assert.equal(await confirm.isDisabled(), true, 'the typed name is required')
        await typed.fill('panel-b')
        assert.equal(await confirm.isDisabled(), true, 'the force ack is required before deleting')

        await force.check()
        assert.equal(await confirm.isDisabled(), false)
        await confirm.click()
        await assertDisabledWhilePending(closeButton, 'the sheet must stay open while the backup delete runs')
        await waitForPost('admin_panel_backup_delete', {
          panel_id: panelB.id,
          confirm_name: 'panel-b',
          force_live: true,
        })
        await en
          .getByText('Deleted. Backup file: panel_delete_2_20261223_101317_a1b2c3d4.sql', { exact: true })
          .first()
          .waitFor()
        await row.waitFor({ state: 'detached' })
        assert.equal(state.panelBackupDeletes.length, 1)

        // No credential value and no absolute path in any request or rendered text.
        for (const request of state.requests.slice(requestStart)) {
          const body = JSON.stringify(request.params)
          for (const needle of ['secret-new-pass', 'password_panel', '/root/', 'storage/backup']) {
            assert.equal(body.includes(needle), false, `${needle} leaked into ${request.action}`)
          }
        }
        const rendered = await en.content()
        for (const needle of ['secret-new-pass', 'password_panel', 'storage/backup']) {
          assert.equal(rendered.includes(needle), false, `${needle} rendered in the panels tab`)
        }
      } finally {
        state.panels = savedPanels
        state.panelDeleteOptionsUnreachable = savedUnreachable
        state.panelDeleteOptionsCalls = []
        state.panelBackupDeletes = []
        state.panelMigrateLiveCalls = []
      }
    })

    // ------------------------------------------------------------------
    // Gateway credentials (Phase 3D): masked hint read, empty inputs, a
    // clear that wins over a typed value, and one 422 retry.
    // ------------------------------------------------------------------
    await step('admin gateway credentials: masked read, clear wins, 422 retry', async () => {
      await openAdminTab('Gateways')
      const card = en.locator('[data-testid="admin-gateway-credentials"]')
      await card.waitFor()
      await card.locator('[data-testid="admin-gateway-credential-hint-variza_api_token"]').getByText('••••abcd').waitFor()
      const token = card.locator('[data-testid="admin-gateway-credential-input-variza_api_token"]')
      assert.equal(await token.inputValue(), '', 'credential inputs never prefill the hint')
      const webhook = card.locator('[data-testid="admin-gateway-credential-input-variza_webhook_secret"]')
      assert.equal(await webhook.inputValue(), '', 'credential inputs never prefill the hint')
      await token.fill('new-token-1234')
      await webhook.fill('old-webhook-9999')
      await card.locator('[data-testid="admin-gateway-credential-clear-variza_webhook_secret"]').check()
      await card.locator('[data-testid="admin-gateway-credentials-save"]').click()
      await assertDisabledWhilePending(
        card.locator('[data-testid="admin-gateway-credentials-save"]'),
        'gateway credential save must be disabled while pending',
      )
      await card.locator('[data-testid="admin-gateway-credentials-error"]').waitFor()
      await card.locator('[data-testid="admin-gateway-credentials-save"]').click()
      await en.getByText('Gateway credentials saved', { exact: true }).first().waitFor()
      assert.equal(state.gatewayCredentialSets.length, 1, 'only the successful set is recorded')
      assert.deepEqual(Object.keys(state.gatewayCredentialSets[0]).sort(), ['clear_variza_webhook_secret', 'gateway_name', 'variza_api_token'])
      assert.equal(state.gatewayCredentialSets[0].variza_api_token, 'new-token-1234')
      await card.locator('[data-testid="admin-gateway-credential-hint-variza_api_token"]').getByText('••••1234').waitFor()
      await card.locator('[data-testid="admin-gateway-credential-hint-variza_webhook_secret"]').getByText('Not set').waitFor()
      await snap(en, 'task-5-admin-gateway-credentials')
      // Echoing the hint back is refused by the mask guard: no POST, no change.
      await token.fill('••••1234')
      await card.locator('[data-testid="admin-gateway-credentials-save"]').click()
      await en.getByText('Enter a new value, not the masked hint.', { exact: true }).first().waitFor()
      assert.equal(state.gatewayCredentialSets.length, 1, 'a mask must never reach the gateway')
      assert.equal(
        state.requests.filter((request) => request.action === 'admin_gateway_credentials_set').length,
        2,
        'a mask must not add a set POST',
      )
      state.gatewayCredentialFailOnce = true
      state.gatewayCredentialSets = []
      state.gatewayCredentials = structuredClone(ADMIN_GATEWAY_CREDENTIALS)
    })

    // ------------------------------------------------------------------
    // Agent bot credentials (Phase 3E): masked hints, a clear that wins
    // over a typed value, one 422 retry and a mask that never posts.
    // ------------------------------------------------------------------
    await step('admin agent credentials: masked read, clear wins, 422 retry', async () => {
      await openAdminTab('Agents')
      await en.locator('[data-testid="admin-reps-row-7001"]').click()
      const card = en.locator('[data-testid="admin-agent-credential-card-7001"]')
      await card.waitFor()
      await card.locator('[data-testid="admin-agent-credential-hint-webhook_secret"]').getByText('••••wh01').waitFor()
      const webhook = card.locator('[data-testid="admin-agent-credential-input-webhook_secret"]')
      assert.equal(await webhook.inputValue(), '', 'credential inputs never prefill the hint')
      await webhook.fill('old-webhook-9999')
      await card.locator('[data-testid="admin-agent-credential-clear-webhook_secret"]').check()
      await card.locator('[data-testid="admin-agent-credential-save"]').click()
      await assertDisabledWhilePending(
        card.locator('[data-testid="admin-agent-credential-save"]'),
        'agent credential save must be disabled while pending',
      )
      await card.locator('[data-testid="admin-agent-credential-error"]').waitFor()
      await card.locator('[data-testid="admin-agent-credential-save"]').click()
      await en.getByText('Agent bot credentials saved', { exact: true }).first().waitFor()
      assert.equal(state.agentCredentialSets.length, 1, 'only the successful set is recorded')
      assert.deepEqual(Object.keys(state.agentCredentialSets[0]).sort(), ['agent_id', 'clear_webhook_secret'])
      await card.locator('[data-testid="admin-agent-credential-hint-webhook_secret"]').getByText('Not set').waitFor()
      await snap(en, 'task-5-admin-agent-credentials')
      // Echoing the hint back is refused by the mask guard: no POST, no change.
      await webhook.fill('••••wh01')
      await card.locator('[data-testid="admin-agent-credential-save"]').click()
      await en.getByText('Enter a new value, not the masked hint.', { exact: true }).first().waitFor()
      assert.equal(state.agentCredentialSets.length, 1, 'a mask must never reach the agent bot')
      assert.equal(
        state.requests.filter((request) => request.action === 'admin_agent_credentials_set').length,
        2,
        'a mask must not add a set POST',
      )
      state.agentCredentialFailOnce = true
      state.agentCredentialSets = []
      state.agentCredentials = structuredClone(ADMIN_AGENT_CREDENTIALS)
      await topDialog(en).getByRole('button', { name: 'Close', exact: true }).click()
    })

    // ------------------------------------------------------------------
    // Representatives console (P3a): stats and rows, detail settings,
    // sale limits against the current turnover, request approval and the
    // typed-id role removal that drops the row. No request carries a bot
    // token or webhook secret.
    // ------------------------------------------------------------------
    await step('representatives console: settings, limits, request and role removal', async () => {
      await openAdminTab('Agents')
      const section = en.locator('[data-testid="admin-representatives"]')
      await section.waitFor()
      await section.locator('[data-testid="admin-reps-stats"]').getByText('Pending review').waitFor()
      const globalFloorInput = section.locator('[data-testid="admin-reps-global-floor-input"]')
      const globalFloorSave = section.locator('[data-testid="admin-reps-global-floor-save"]')
      await globalFloorInput.waitFor()
      assert.equal(await globalFloorInput.inputValue(), '0', 'the global floor starts off')
      assert.equal(await globalFloorSave.isDisabled(), true, 'the save is disabled at the saved value')
      await globalFloorInput.fill('-1')
      await section.locator('[data-testid="admin-reps-global-floor-error"]').waitFor()
      assert.equal(await globalFloorSave.isDisabled(), true, 'an invalid global floor cannot be saved')
      await globalFloorInput.fill('50000')
      await globalFloorSave.click()
      await en.getByText('Saved.', { exact: true }).first().waitFor()
      assert.equal(state.globalFloor, 50000)
      assert.deepEqual(state.globalFloorSets, [50000])
      // The shared "Saved." toast would satisfy later waits before their own
      // save settles, so let this one clear before the rest of the step.
      await en
        .locator('[data-sonner-toast]')
        .getByText('Saved.', { exact: true })
        .first()
        .waitFor({ state: 'detached' })
      const row = section.locator('[data-testid="admin-reps-row-7001"]')
      await row.waitFor()
      await row.getByText('@agent_seven_bot').waitFor()
      await section.locator('[data-testid="admin-reps-role-filter"]').selectOption('n2')
      await section.locator('[data-testid="admin-reps-row-7002"]').waitFor()
      assert.equal(await section.locator('[data-testid="admin-reps-row-7001"]').count(), 0)
      await section.locator('[data-testid="admin-reps-role-filter"]').selectOption('all')
      await row.waitFor()
      await row.click()

      const detail = en.locator('[data-testid="admin-rep-detail"]')
      await detail.waitFor()
      // A successful save invalidates the detail and re-seeds its drafts from
      // the refetch; wait for that read before the next edit so it is not
      // clobbered between the fill and the click.
      const detailReadCount = () =>
        state.requests.filter((request) => request.action === 'admin_agent_detail').length
      const waitDetailRefetch = async (readsBefore) =>
        waitForGet('admin_agent_detail', { target_user_id: '7001' }, readsBefore + 1)
      const discount = detail.locator('[data-testid="admin-rep-discount"]')
      const profileReads = detailReadCount()
      await discount.fill('12')
      await detail.locator('[data-testid="admin-rep-profile-save"]').click()
      await en.getByText('Saved.', { exact: true }).first().waitFor()
      assert.equal(state.agents.find((item) => item.user_id === '7001').discount, 12)
      await waitDetailRefetch(profileReads)

      // A cap below the current turnover is refused with the server message;
      // a cap above it saves.
      await detail.locator('[data-testid="admin-rep-limit-period"]').selectOption('daily')
      await detail.locator('[data-testid="admin-rep-limit-cap"]').fill('1000')
      await detail.locator('[data-testid="admin-rep-limits-save"]').click()
      await en
        .getByText('The period cap cannot be below the current period turnover (45000).', {
          exact: true,
        })
        .first()
        .waitFor()
      assert.equal(state.agentLimitSets.length, 0, 'the rejected cap is not stored')
      await detail.locator('[data-testid="admin-rep-limit-cap"]').fill('60000')
      const capReads = detailReadCount()
      await detail.locator('[data-testid="admin-rep-limits-save"]').click()
      await en.getByText('Saved.', { exact: true }).first().waitFor()
      assert.equal(state.agentLimits['7001'].period, 'daily')
      assert.equal(state.agentLimits['7001'].cap, 60000)
      await waitDetailRefetch(capReads)

      // A cap-only edit resends neither the period nor the floor: the API
      // restarts the period markers whenever either field is present.
      await detail.locator('[data-testid="admin-rep-limit-cap"]').fill('55000')
      const capOnlyReads = detailReadCount()
      await detail.locator('[data-testid="admin-rep-limits-save"]').click()
      const capOnly = await waitForPost('admin_agent_sale_limits_set', { cap: 55000 })
      assert.ok(!('floor' in capOnly.params), 'a cap-only save omits floor')
      assert.ok(!('period' in capOnly.params), 'a cap-only save omits period')
      await waitDetailRefetch(capOnlyReads)

      // The period floor rides the same save and is stored on the row.
      await detail.locator('[data-testid="admin-rep-limit-floor"]').fill('30000')
      await detail.locator('[data-testid="admin-rep-limits-save"]').click()
      await en.getByText('Saved.', { exact: true }).first().waitFor()
      assert.equal(state.agentLimits['7001'].floor, 30000)

      await detail.locator('[data-testid="admin-rep-approve-role"]').selectOption('n2')
      await detail.locator('[data-testid="admin-rep-request-7001-approve"]').click()
      await en.getByText('Request reviewed.', { exact: true }).first().waitFor()
      assert.equal(state.agentRequests[0].status, 'accept')
      assert.equal(state.agentRequests[0].type, 'n2')
      assert.equal(state.agentRequestDecisions[0].type, 'n2')

      // Removing the role needs the typed id, then a destructive confirm.
      const remove = detail.locator('[data-testid="admin-rep-remove-typed"]')
      await detail.locator('[data-testid="admin-rep-remove-open"]').waitFor()
      assert.equal(await detail.locator('[data-testid="admin-rep-remove-open"]').isDisabled(), true)
      await remove.fill('7001')
      await detail.locator('[data-testid="admin-rep-remove-open"]').click()
      const confirm = topDialog(en)
      await confirm.getByRole('button', { name: 'Remove representative role', exact: true }).click()
      await en.locator('[data-testid="admin-reps-row-7001"]').waitFor({ state: 'detached' })
      assert.equal(state.agentRoleSets.length, 1)
      assert.equal(state.agentRoleSets[0].confirm_user_id, 7001)

      const repActions = new Set([
        'admin_agents_list',
        'admin_agent_detail',
        'admin_agent_update',
        'admin_agent_sale_limits_set',
        'admin_agent_role_set',
        'admin_agent_requests_list',
        'admin_agent_request_decide',
      ])
      const repRequests = state.requests.filter((request) => repActions.has(request.action))
      assert.ok(repRequests.length > 0, 'the representatives console posted its actions')
      for (const request of repRequests) {
        const serialized = JSON.stringify(request)
        assert.ok(!serialized.includes('bot_token'), 'no request carries bot_token')
        assert.ok(!serialized.includes('webhook_secret'), 'no request carries webhook_secret')
        if (request.action === 'admin_agent_sale_limits_set') {
          assert.ok(!('minperiodwarn' in request.params), 'no sale-limit request carries the warn marker')
          assert.ok(!('minperiodcheck' in request.params), 'no sale-limit request carries the check marker')
        }
      }
    })

    await step('admin exports: failed send retries with the stored idempotency key', async () => {
      await openAdminTab('System')
      const exportsSection = en.locator('[data-testid="admin-exports"]')
      await exportsSection.waitFor({ timeout: 15_000 })
      await exportsSection.locator('[data-testid="admin-export-kind"]').selectOption('users')
      await exportsSection.locator('[data-testid="admin-export-trigger"]').click()
      await assertDisabledWhilePending(
        exportsSection.locator('[data-testid="admin-export-trigger"]'),
        'export trigger must be disabled while pending',
      )
      await en.getByText('Export failed. Please try again.', { exact: true }).first().waitFor()
      await exportsSection.locator('[data-testid="admin-export-error"]').waitFor()
      const firstExport = await waitForPost('admin_export_create', { kind: 'users' })
      await exportsSection.locator('[data-testid="admin-export-trigger"]').click()
      await en.getByText('Export sent to your Telegram chat', { exact: true }).first().waitFor()
      const exportPosts = state.requests.filter(
        (request) => request.action === 'admin_export_create' && request.method === 'POST',
      )
      assert.equal(exportPosts.length, 2, 'expected exactly one failed and one retried export')
      const secondExport = exportPosts[1]
      assert.deepEqual(Object.keys(payloadOf(firstExport)).sort(), ['idempotency_key', 'kind'])
      assert.deepEqual(Object.keys(payloadOf(secondExport)).sort(), ['idempotency_key', 'kind'])
      assert.equal(
        payloadOf(secondExport).idempotency_key,
        payloadOf(firstExport).idempotency_key,
        'a retry must reuse the stored key',
      )
      assert.equal(state.exportRequests.length, 1, 'only the successful export is recorded')
      await exportsSection.locator('[data-testid="admin-export-result"]').waitFor()
      await snap(en, 'task-5-admin-exports')
      state.exportFailOnce = true
      state.exportRequests = []
    })

    await step('admin cron: status renders, fix refreshes, times retry after 422', async () => {
      await openAdminTab('System')
      const cron = en.locator('[data-testid="admin-cron"]')
      await cron.waitFor({ timeout: 15_000 })
      await cron.locator('[data-testid="admin-cron-job-lottery"]').waitFor()
      const timeView = cron.locator('[data-testid="admin-cron-time-view"]')
      const dispatcherAgo = cron.locator('[data-testid="admin-cron-dispatcher-ago"]')
      const lotteryAgo = cron.locator('[data-testid="admin-cron-job-ago-lottery"]')
      await timeView.getByRole('switch').click()
      await cron.getByText('30s').first().waitFor()
      assert.match(await dispatcherAgo.innerText(), /30s/)
      assert.match(await lotteryAgo.innerText(), /30s/)
      await timeView.getByRole('switch').click()
      await cron.getByText('Just now').first().waitFor()
      assert.match(await dispatcherAgo.innerText(), /Just now/)
      await cron.locator('[data-testid="admin-cron-fix"]').click()
      await assertDisabledWhilePending(
        cron.locator('[data-testid="admin-cron-fix"]'),
        'cron fix must be disabled while pending',
      )
      await en.getByText('Cron status refreshed', { exact: true }).first().waitFor()
      assert.equal(state.cronFixes.length, 1, 'expected exactly one cron fix request')
      const volumeInput = cron.locator('[data-testid="admin-cron-time-cronvolumere"]')
      await volumeInput.fill('7')
      await cron.locator('[data-testid="admin-cron-times-save"]').click()
      await assertDisabledWhilePending(
        cron.locator('[data-testid="admin-cron-times-save"]'),
        'cron times save must be disabled while pending',
      )
      await cron.locator('[data-testid="admin-cron-error"]').waitFor()
      await cron.locator('[data-testid="admin-cron-times-save"]').click()
      await en.getByText('Cron times saved', { exact: true }).first().waitFor()
      assert.equal(state.cronTimesSets.length, 1, 'expected exactly one successful times save')
      assert.deepEqual(
        Object.keys(state.cronTimesSets[0]).sort(),
        ['balance_value_alert', 'cronvolumere', 'on_hold_day', 'removedayc', 'volumewarn'],
        'the form submits all five time fields',
      )
      assert.equal(state.cronTimesSets[0].cronvolumere, 7)
      await snap(en, 'task-5-admin-cron')
      state.cronTimesFailOnce = true
      state.cronTimesSets = []
      state.cronFixes = []
    })

    // ------------------------------------------------------------------
    // Panel migration (Phase 3G): status renders, dry run previews, a
    // failed batch retries with the same key, the next batch mints a fresh
    // key, retry covers the failed rows and single migrates an invoice.
    // ------------------------------------------------------------------
    await step('admin panel migrate: dry run, batch, retry and single', async () => {
      const statusCalls = state.requests.filter(
        (request) => request.action === 'admin_panel_migrate_status' && request.method === 'GET',
      ).length
      await openAdminTab('System')
      const section = en.locator('[data-testid="admin-panel-migrate"]')
      await section.waitFor({ timeout: 15_000 })
      const status = section.locator('[data-testid="admin-panel-migrate-status"]')
      await status.getByText('Enabled', { exact: true }).waitFor()
      await status.getByText('Batch size: 20', { exact: true }).waitFor()
      await waitForGet('admin_panel_migrate_status', {}, statusCalls + 1)

      const source = section.locator('[data-testid="admin-panel-migrate-source"]')
      const target = section.locator('[data-testid="admin-panel-migrate-target"]')
      await source.selectOption('alpha')
      await target.selectOption('beta')
      assert.equal(
        await target.locator('option[value="alpha"]').count(),
        0,
        'target must exclude the source panel',
      )

      const dryRun = section.getByRole('button', { name: 'Dry run' })
      await dryRun.click()
      await assertDisabledWhilePending(dryRun, 'dry run must be disabled while pending')
      await section.getByText('Eligible: 2').waitFor()
      await section.getByText('Blocked: incompatible panels: 1').waitFor()
      await section.getByText('inv-2 · Service status blocks migration', { exact: true }).waitFor()
      const dryRunPost = await waitForPost('admin_panel_migrate_bulk_dry_run', { from_code: 'alpha', to_code: 'beta' })
      assert.equal(payloadOf(dryRunPost).rebuild_from_invoice, false)

      const assertKey = (value, label) => {
        assert.ok(
          typeof value === 'string' && /^[A-Za-z0-9._:-]{8,128}$/.test(value),
          `${label} must carry a valid idempotency key`,
        )
      }

      const confirm = topDialog(en).getByRole('button', { name: 'Confirm', exact: true })
      await section.getByRole('button', { name: 'Run batch' }).click()
      await confirm.click()
      await assertDisabledWhilePending(confirm, 'confirm must be disabled while the batch is pending')
      // First batch fails once (502): the sheet stays open with the error,
      // and the retry reuses the stored key because nothing was cleared.
      const alert = section.locator('[role="alert"]')
      await alert.waitFor()
      await alert.filter({ hasText: 'Server error. Please try again.' }).waitFor()
      await confirm.click()
      await section.locator('[data-testid="admin-panel-migrate-results"]').getByText('inv-1').waitFor()
      await section.getByText('1/2', { exact: true }).waitFor()
      await waitDialogs(en, 0)
      await successToast(en)
      const runCalls = state.requests.filter((request) => request.action === 'admin_panel_migrate_bulk_run')
      assert.equal(runCalls.length, 2, 'failed batch retries with the same key')
      assert.equal(payloadOf(runCalls[1]).idempotency_key, payloadOf(runCalls[0]).idempotency_key)
      assert.equal(payloadOf(runCalls[0]).from_code, 'alpha')
      assert.equal(payloadOf(runCalls[0]).to_code, 'beta')
      assert.equal(payloadOf(runCalls[0]).batch_id, '')
      assert.equal(payloadOf(runCalls[0]).next_cursor, '')
      assertKey(payloadOf(runCalls[0]).idempotency_key, 'bulk run')

      // Retry while a next page is still pending: the retry response has
      // next_cursor '', but the card keeps the batch cursor so "Run next batch"
      // survives (admin-panel-migrate.tsx:227-231).
      await section.getByRole('button', { name: 'Retry failed' }).click()
      await confirm.click()
      await assertDisabledWhilePending(confirm, 'confirm must be disabled while the retry is pending')
      await section.locator('[data-testid="admin-panel-migrate-retry"]').waitFor({ state: 'detached' })
      await waitDialogs(en, 0)
      await successToast(en)
      const retryCall = state.requests.find((request) => request.action === 'admin_panel_migrate_bulk_retry')
      assert.ok(retryCall, 'admin_panel_migrate_bulk_retry not called')
      assert.equal(payloadOf(retryCall).batch_id, 'a'.repeat(32))
      assert.equal(payloadOf(retryCall).to_code, 'beta')
      assertKey(payloadOf(retryCall).idempotency_key, 'batch retry')
      assert.notEqual(payloadOf(retryCall).idempotency_key, payloadOf(runCalls[1]).idempotency_key)
      await section.getByRole('button', { name: 'Run next batch' }).waitFor()

      // Continuation has no confirm sheet: after the previous sheet closed on
      // success the card fires the next batch directly (admin-panel-migrate.tsx:430).
      const next = section.getByRole('button', { name: 'Run next batch' })
      await next.click()
      await assertDisabledWhilePending(next, 'next batch must be disabled while pending')
      await waitForPost('admin_panel_migrate_bulk_run', { batch_id: 'a'.repeat(32), next_cursor: 'inv-20' })
      await next.waitFor({ state: 'detached' })
      const nextCall = payloadOf(state.requests.filter((request) => request.action === 'admin_panel_migrate_bulk_run')[2])
      assert.equal(nextCall.batch_id, 'a'.repeat(32))
      assert.equal(nextCall.next_cursor, 'inv-20')
      assert.notEqual(nextCall.idempotency_key, payloadOf(runCalls[1]).idempotency_key)
      assertKey(nextCall.idempotency_key, 'next batch')
      assert.equal(state.panelMigrateBatches.length, 3, 'two runs and one retry reached the mock')

      await section.locator('[data-testid="admin-panel-migrate-invoice"]').fill('inv-9')
      await section.getByRole('button', { name: 'Migrate invoice' }).click()
      await confirm.click()
      await assertDisabledWhilePending(confirm, 'confirm must be disabled while the single migrate is pending')
      await section.locator('[data-testid="admin-panel-migrate-results"]').getByText('inv-9').waitFor()
      await waitDialogs(en, 0)
      await successToast(en)
      const singleCall = state.requests.find((request) => request.action === 'admin_panel_migrate_single')
      assert.ok(singleCall, 'admin_panel_migrate_single not called')
      assert.equal(payloadOf(singleCall).id_invoice, 'inv-9')
      assert.equal(payloadOf(singleCall).target_code, 'beta')
      assert.equal(payloadOf(singleCall).same_server_confirmed, false)
      assertKey(payloadOf(singleCall).idempotency_key, 'single')
      assert.equal(state.panelMigrateRunFailOnce, false, 'the one-shot failure was consumed')
      await snap(en, 'task-7-admin-panel-migrate')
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
