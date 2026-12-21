import { getApiBase } from './app-path'
import { getInitData, getUser } from './telegram'
import type { PaginationMeta } from './types'

/**
 * Fetch wrapper for the PHP mini app API.
 *
 * - GET actions go to /api/miniapp?actions=<name>&...
 * - POST actions go to /api/miniapp with {actions: <name>, ...} JSON.
 * - /api/verify is called with the raw Telegram initData body and returns a
 *   bearer token, kept in memory and mirrored to localStorage.
 * - Browser mode signs in through the Telegram OIDC redirect flow
 *   (/api/widget_login start -> oauth.telegram.org -> callback bridge ->
 *   /api/widget_login bridge) for the same bearer token.
 * - A 403 clears the token and re-verifies exactly once before retrying.
 */

const TOKEN_KEY = 'mirza.miniapp.token'
const TOKEN_OWNER_KEY = 'mirza.miniapp.token.owner'

/**
 * The 7 read-only catalog actions the server allow-lists for anonymous
 * browser guests (api/miniapp.php MINIAPP_PUBLIC_ACTIONS, toggle-gated).
 * Guest reads carry no Authorization header; a stored token still wins
 * (personalized path).
 */
export const PUBLIC_MINIAPP_ACTIONS: ReadonlySet<string> = new Set([
  'countries',
  'categories',
  'time_ranges',
  'services',
  'custom_price',
  'feature_status',
  'terms',
])

export type ApiErrorCode =
  | 'network'
  | 'unauthorized'
  | 'blocked'
  | 'rate_limited'
  | 'invalid'
  | 'server'
  | 'no_init_data'
  | 'unknown'

export class ApiError extends Error {
  readonly status: number
  readonly code: ApiErrorCode
  readonly retryAfter?: number
  readonly payload?: unknown

  constructor(
    message: string,
    status = 0,
    code: ApiErrorCode = 'unknown',
    options: { retryAfter?: number; payload?: unknown } = {},
  ) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.retryAfter = options.retryAfter
    this.payload = options.payload
  }
}

export interface ApiResponse<T> {
  status: boolean
  msg: string
  obj: T
  meta?: PaginationMeta
}

export type JsonValue = string | number | boolean | null | JsonValue[] | { [key: string]: JsonValue }

/** GET params are serialized as scalars; POST bodies may contain nested JSON. */
export type ActionParams = Record<string, JsonValue | undefined>

export interface ActionOptions {
  method?: 'GET' | 'POST'
  retryOnAuth?: boolean
  signal?: AbortSignal
  /** Sent as Idempotency-Key for purchase/renew/top-up/test-account actions. */
  idempotencyKey?: string
}

let memoryToken: string | null = null
let verifyPromise: Promise<string> | null = null

/** Telegram user id of the running WebView, as a string ('' when unknown). */
export function currentTelegramUserId(): string {
  const id = getUser()?.id
  return typeof id === 'number' || typeof id === 'string' ? String(id) : ''
}

function readTokenOwner(): string {
  try {
    return localStorage.getItem(TOKEN_OWNER_KEY) ?? ''
  } catch {
    return ''
  }
}

/** Records which Telegram account the stored token belongs to. */
export function rememberTokenOwner(): void {
  const userId = currentTelegramUserId()
  if (!userId) return
  try {
    localStorage.setItem(TOKEN_OWNER_KEY, userId)
  } catch {
    // Storage can be unavailable; the token still works for this session.
  }
}

export function clearTokenOwner(): void {
  try {
    localStorage.removeItem(TOKEN_OWNER_KEY)
  } catch {
    // Ignore storage failures.
  }
}

/**
 * Records which Telegram account a browser (OIDC redirect) token belongs to.
 * The redirect flow knows the user id from the bridge exchange;
 * `rememberTokenOwner()` keys off the running WebApp user, which is empty
 * outside Telegram.
 */
export function rememberTokenOwnerId(id: string): void {
  if (!id) return
  try {
    localStorage.setItem(TOKEN_OWNER_KEY, id)
  } catch {
    // Storage can be unavailable; the token still works for this session.
  }
}

/** The owner id recorded for the stored token ('' when unknown). */
export function storedTokenOwner(): string {
  return readTokenOwner()
}

/**
 * True when a token was stored by a different Telegram account (e.g. another
 * user opened the same WebView storage). The caller must drop the token and
 * the per-account caches instead of reusing them.
 */
export function tokenOwnerMismatch(): boolean {
  const current = currentTelegramUserId()
  if (!current) return false
  const stored = readTokenOwner()
  return stored !== '' && stored !== current
}

export function getToken(): string | null {
  if (memoryToken) return memoryToken
  try {
    memoryToken = localStorage.getItem(TOKEN_KEY)
  } catch {
    memoryToken = null
  }
  if (memoryToken && tokenOwnerMismatch()) {
    memoryToken = null
    clearTokenOwner()
    try {
      localStorage.removeItem(TOKEN_KEY)
    } catch {
      // Ignore storage failures.
    }
  }
  return memoryToken
}

export function setToken(token: string | null): void {
  memoryToken = token
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token)
    else localStorage.removeItem(TOKEN_KEY)
  } catch {
    // Storage can be unavailable (private mode); the in-memory token still works.
  }
}

export function clearToken(): void {
  setToken(null)
}

function mapStatus(status: number): ApiErrorCode {
  if (status === 402) return 'blocked'
  if (status === 403) return 'unauthorized'
  if (status === 429) return 'rate_limited'
  if (status === 400 || status === 404 || status === 409) return 'invalid'
  if (status >= 500) return 'server'
  return 'unknown'
}

async function readJson<T>(response: Response): Promise<T | null> {
  const text = await response.text()
  if (!text) return null
  try {
    return JSON.parse(text) as T
  } catch {
    return null
  }
}

/** Auth 403s from miniapp.php are exactly "Token invalid" / "Token expired". */
async function isTokenError(response: Response): Promise<boolean> {
  const payload = await readJson<{ msg?: string }>(response)
  return payload?.msg === 'Token invalid' || payload?.msg === 'Token expired'
}

interface VerifyResponse {
  status?: boolean
  msg?: string
  token?: string | null
  retry_after?: number
}

/** Exchanges the raw Telegram initData for a bearer token. */
export function verify(): Promise<string> {
  if (verifyPromise) return verifyPromise

  const initData = getInitData()
  if (!initData) {
    return Promise.reject(
      new ApiError('Open this mini app inside Telegram to sign in.', 0, 'no_init_data'),
    )
  }

  verifyPromise = (async () => {
    let response: Response
    try {
      response = await fetch(`${getApiBase()}/verify`, {
        method: 'POST',
        headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
        body: initData,
      })
    } catch {
      throw new ApiError('Network error while verifying the Telegram session.', 0, 'network')
    }

    const payload = await readJson<VerifyResponse>(response)
    if (!response.ok || payload?.status !== true || !payload.token) {
      // verify.php reports 429 retry_after in the JSON body, not a header.
      const retryAfter =
        Number(response.headers.get('Retry-After')) ||
        (typeof payload?.retry_after === 'number' ? payload.retry_after : undefined)
      throw new ApiError(
        payload?.msg || 'Telegram verification failed.',
        response.status,
        mapStatus(response.status),
        { retryAfter },
      )
    }

    setToken(payload.token)
    rememberTokenOwner()
    return payload.token
  })().finally(() => {
    verifyPromise = null
  })

  return verifyPromise
}

interface WidgetVerifyResponse {
  status?: boolean
  msg?: string
  token?: string | null
  user_id?: string
  retry_after?: number
}

/**
 * Silent lifecycle tracer for the browser login flow (v1.10.4). The login
 * card posts short events (click / callback / fetch / error) here so
 * a "login does nothing" report is diagnosable server-side, without
 * DevTools. Fire-and-forget: failures are swallowed by design - this is
 * diagnostics, never a trust boundary. No tokens or secrets are sent, only
 * labels + a 200-char detail.
 */
export function widgetAuditPost(event: 'click' | 'callback' | 'fetch' | 'error', detail: string): void {
  try {
    void fetch(`${getApiBase()}/widget_audit`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ event, detail: detail.slice(0, 200) }),
      keepalive: true,
    }).catch(() => {})
  } catch {
    // Swallow: a diagnostic that breaks the login card would be a bug.
  }
}

/**
 * Runs the Telegram OIDC redirect flow inside the browser: the server
 * mints a PKCE pair + state and returns the authorize URL; the caller
 * navigates the whole tab there. After approval the callback endpoint
 * exchanges the code and parks the issued bearer behind a one-time
 * bridge id (see exchangeOidcBridge). POST /api/widget_login
 * {action: 'start'} -> {auth_url}.
 */
export async function loginStart(): Promise<string> {
  let response: Response
  try {
    response = await fetch(`${getApiBase()}/widget_login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'start' }),
    })
  } catch {
    throw new ApiError('Network error while signing in with Telegram.', 0, 'network')
  }
  const payload = await readJson<{ status?: boolean; msg?: string; auth_url?: string; retry_after?: number }>(response)
  if (!response.ok || payload?.status !== true || typeof payload.auth_url !== 'string' || payload.auth_url === '') {
    const retryAfter =
      Number(response.headers.get('Retry-After')) ||
      (typeof payload?.retry_after === 'number' ? payload.retry_after : undefined)
    throw new ApiError(payload?.msg || 'Telegram sign-in failed.', response.status, mapStatus(response.status), {
      retryAfter,
    })
  }
  // Allowlist hardening (mirrors openPaymentUrl/openTelegramLink in
  // telegram.ts): the caller navigates the whole tab to this URL, so only
  // an absolute https: URL on the Telegram authorize host may proceed. A
  // tampered or misconfigured auth_url (javascript:, another host, plain
  // http:) must fail closed into the caller's error state instead.
  let parsed: URL
  try {
    parsed = new URL(payload.auth_url)
  } catch {
    throw new ApiError('Invalid authorization URL from the server.', response.status, 'server')
  }
  if (parsed.protocol !== 'https:' || parsed.host !== 'oauth.telegram.org') {
    throw new ApiError('Invalid authorization URL from the server.', response.status, 'server')
  }
  return payload.auth_url
}

/**
 * Exchanges a one-time OIDC bridge id (from the post-login redirect
 * /app/?oidc_bridge=<id>) for the issued 12h bearer token. POST
 * /api/widget_login {action: 'bridge', bridge} -> {token, user_id}.
 * The server consumes the row atomically, so a bridge id works once.
 * Does NOT store the token: the session layer drops the previous
 * account's identity first (owner mismatch), then stores it.
 */
export async function exchangeOidcBridge(bridgeId: string): Promise<{ token: string; userId: string }> {
  let response: Response
  try {
    response = await fetch(`${getApiBase()}/widget_login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'bridge', bridge: bridgeId }),
    })
  } catch {
    throw new ApiError('Network error while signing in with Telegram.', 0, 'network')
  }
  const payload = await readJson<WidgetVerifyResponse>(response)
  if (!response.ok || payload?.status !== true || !payload.token) {
    const retryAfter =
      Number(response.headers.get('Retry-After')) ||
      (typeof payload?.retry_after === 'number' ? payload.retry_after : undefined)
    throw new ApiError(payload?.msg || 'Telegram sign-in failed.', response.status, mapStatus(response.status), {
      retryAfter,
    })
  }
  return { token: payload.token, userId: payload.user_id ? String(payload.user_id) : '' }
}

/** Returns the stored token, verifying with initData when none exists yet. */
export async function ensureSession(): Promise<string | null> {
  const token = getToken()
  if (token) return token
  if (!getInitData()) return null
  return verify()
}

async function requestRaw(
  name: string,
  params: ActionParams,
  options: ActionOptions,
  retried = false,
): Promise<Response> {
  const method = options.method ?? 'GET'
  // Public (browser guest) catalog reads are the only token-less requests:
  // they go out header-less. Everything else still needs a session.
  const isPublicAction = PUBLIC_MINIAPP_ACTIONS.has(name) && method === 'GET'
  let token = getToken()
  if (!token && getInitData()) {
    // Telegram mode: exchange initData for a token, exactly as before.
    token = await verify()
  }
  if (!token && !isPublicAction) {
    throw new ApiError('Open this mini app inside Telegram to sign in.', 0, 'no_init_data')
  }

  const headers: Record<string, string> = {
    Accept: 'application/json',
  }
  if (token) {
    headers.Authorization = `Bearer ${token}`
  }
  if (options.idempotencyKey) {
    headers['Idempotency-Key'] = options.idempotencyKey
  }

  let url = `${getApiBase()}/miniapp`
  let body: string | undefined

  if (method === 'GET') {
    const search = new URLSearchParams()
    search.set('actions', name)
    for (const [key, value] of Object.entries(params)) {
      if (value === undefined || value === null || value === '') continue
      if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
        search.set(key, String(value))
      }
    }
    url += `?${search.toString()}`
  } else {
    headers['Content-Type'] = 'application/json'
    body = JSON.stringify({ actions: name, ...params })
  }

  let response: Response
  try {
    response = await fetch(url, { method, headers, body, signal: options.signal })
  } catch (error) {
    if ((error as Error)?.name === 'AbortError') throw error
    throw new ApiError('Network error. Check your connection and try again.', 0, 'network')
  }

  // Invalid/expired token: re-verify once, then replay the request. Business
  // 403s (purchase/renew permissions) must never wipe the session or replay.
  if (response.status === 403 && !retried && options.retryOnAuth !== false) {
    if (await isTokenError(response.clone())) {
      if (getInitData()) {
        try {
          await verify()
          return requestRaw(name, params, options, true)
        } catch {
          // Keep the existing token; surface the original 403 below.
        }
      } else {
        // Browser mode: there is no initData to re-verify with. Clear the
        // stale session and let the session layer offer a re-login. The
        // original 403 is surfaced once below — never a loop.
        clearToken()
        clearTokenOwner()
        window.dispatchEvent(new CustomEvent('zalti:session-expired'))
      }
    }
  }

  return response
}

async function request(
  name: string,
  params: ActionParams,
  options: ActionOptions,
): Promise<Record<string, unknown>> {
  const response = await requestRaw(name, params, options)
  const payload = await readJson<Record<string, unknown>>(response)

  if (!response.ok) {
    const retryAfter = Number(response.headers.get('Retry-After')) || undefined
    throw new ApiError(
      typeof payload?.msg === 'string' ? payload.msg : `Request failed (${response.status}).`,
      response.status,
      mapStatus(response.status),
      { retryAfter, payload },
    )
  }

  if (!payload) {
    throw new ApiError('Empty response from the server.', response.status, 'server')
  }

  return payload
}

/**
 * Authenticated binary GET (receipt media). Same bearer/retry semantics as
 * request(), but returns the raw Blob instead of parsing JSON. Errors are
 * still JSON envelopes and become ApiError with their msg/status.
 */
export async function actionBlob(
  name: string,
  params: ActionParams = {},
  options: ActionOptions = {},
): Promise<Blob> {
  const response = await requestRaw(name, params, options)
  if (!response.ok) {
    const payload = await readJson<Record<string, unknown>>(response)
    const retryAfter = Number(response.headers.get('Retry-After')) || undefined
    throw new ApiError(
      typeof payload?.msg === 'string' ? payload.msg : `Request failed (${response.status}).`,
      response.status,
      mapStatus(response.status),
      { retryAfter, payload },
    )
  }
  return response.blob()
}

/**
 * Calls a mini app action and unwraps the {status,msg,obj} envelope.
 * Business failures (status:false with HTTP 200) become ApiError('invalid').
 */
export async function action<T>(
  name: string,
  params: ActionParams = {},
  options: ActionOptions = {},
): Promise<ApiResponse<T>> {
  const payload = (await request(name, params, options)) as {
    status?: boolean
    msg?: string
    obj?: unknown
    meta?: PaginationMeta
    success?: boolean
    message?: string
  }

  if (payload.status === false) {
    throw new ApiError(
      typeof payload.msg === 'string' ? payload.msg : 'Request failed.',
      200,
      'invalid',
      { payload },
    )
  }

  if (payload.status === true) {
    return {
      status: true,
      msg: typeof payload.msg === 'string' ? payload.msg : '',
      obj: (payload.obj ?? {}) as T,
      meta: payload.meta,
    }
  }

  // The purchase endpoint is the only handler without the envelope:
  // it answers {success,message,order_id,service}.
  if (payload.success === true) {
    return {
      status: true,
      msg: typeof payload.message === 'string' ? payload.message : '',
      obj: payload as T,
    }
  }

  throw new ApiError('Malformed response from the server.', 200, 'server', { payload })
}
