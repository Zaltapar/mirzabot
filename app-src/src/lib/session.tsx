import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react'
import { useQueryClient } from '@tanstack/react-query'

import {
  ensureSession,
  exchangeOidcBridge,
  getToken,
  rememberTokenOwnerId,
  setToken,
  storedTokenOwner,
  widgetAuditPost,
} from './api'
import { clearIdentityStorage, reconcileIdentity } from './identity'
import { isTelegram } from './telegram'
import { logoutSession } from './account-actions'

export type SessionStatus = 'checking' | 'ready' | 'unauthenticated' | 'error' | 'guest'

/** Slugs the callback endpoint bounces back with (?auth=failed&reason=<slug>). */
export type AuthErrorReason =
  | 'state_bad'
  | 'code_exchange'
  | 'verify_failed'
  | 'oauth_error'
  | 'jwks_unavailable'
  | 'rate_limited'
  | 'feature_off'
  | 'issue_failed'
  | 'unknown'

interface SessionValue {
  status: SessionStatus
  error: unknown
  retry: () => void
  /** 'telegram' when the WebApp host is present, 'browser' otherwise. */
  mode: 'telegram' | 'browser'
  /** Browser mode: a 403-expired session awaiting re-login. */
  sessionExpired: boolean
  /** Browser mode: the redirect-flow callback bounced back with a failure
   *  slug (?auth=failed&reason=<slug>); the login card shows it once. */
  authError: AuthErrorReason | null
  /** Dismisses the surfaced callback failure. */
  clearAuthError: () => void
  /** Browser mode: exchange a one-time OIDC bridge id for the session
   *  (post-redirect boot, and the __zaltiSession smoke bridge). */
  bridgeLogin: (bridgeId: string) => Promise<void>
  /** Both modes: revoke the token server-side, clear all stored identity. */
  logout: () => Promise<void>
}

const SessionContext = createContext<SessionValue | null>(null)

function parseAuthErrorReason(value: string | null): AuthErrorReason | null {
  switch (value) {
    case 'state_bad':
    case 'code_exchange':
    case 'verify_failed':
    case 'oauth_error':
    case 'jwks_unavailable':
    case 'rate_limited':
    case 'feature_off':
    case 'issue_failed':
      return value
    default:
      return null
  }
}

/**
 * Telegram mode: verifies the initData (once) and exposes whether API calls
 * can run. Browser mode: boots to 'guest' (public catalog) when no token is
 * stored, or 'ready' (optimistic) when one is; a 403-expired clears it and
 * offers a re-login through the OIDC redirect flow. When the redirect
 * callback lands the browser on /app/?oidc_bridge=<id>, boot exchanges it
 * for the bearer token once and strips the param.
 */
export function SessionProvider({ children }: { children: ReactNode }) {
  const [status, setStatus] = useState<SessionStatus>('checking')
  const [error, setError] = useState<unknown>(null)
  const [sessionExpired, setSessionExpired] = useState(false)
  const [authError, setAuthError] = useState<AuthErrorReason | null>(null)
  const mode = useMemo<'telegram' | 'browser'>(() => (isTelegram() ? 'telegram' : 'browser'), [])
  const queryClient = useQueryClient()
  const bridgeDone = useRef(false)

  const clearAuthError = useCallback(() => setAuthError(null), [])

  const check = useCallback(async () => {
    setStatus('checking')
    setError(null)
    try {
      if (mode === 'browser') {
        // A stored browser token is optimistic-ready; a later 403-expired
        // clears it (zalti:session-expired). No token at all -> guest.
        setStatus(getToken() ? 'ready' : 'guest')
        return
      }
      // A token stored by another Telegram account is never reused.
      reconcileIdentity()
      const token = await ensureSession()
      setStatus(token ? 'ready' : 'unauthenticated')
    } catch (cause) {
      setStatus('error')
      setError(cause)
    }
  }, [mode])

  useEffect(() => {
    void check()
  }, [check])

  const bridgeLogin = useCallback(
    async (bridgeId: string) => {
      const exchanged = await exchangeOidcBridge(bridgeId)
      // A bridge login for a different account must drop the previous
      // account's token and per-account caches before storing the new one.
      const owner = storedTokenOwner()
      if (owner !== '' && exchanged.userId !== '' && owner !== exchanged.userId) {
        clearIdentityStorage()
      }
      setToken(exchanged.token)
      rememberTokenOwnerId(exchanged.userId)
      setSessionExpired(false)
      setAuthError(null)
      setStatus('ready')
      // Queries that answered as guest must refetch personalized now.
      void queryClient.invalidateQueries()
    },
    [queryClient],
  )

  // Browser mode only: consume the redirect-flow return params exactly
  // once, then strip them from the URL so a refresh or a shared link
  // cannot replay them. Runs before the first render's queries settle;
  // StrictMode double-invokes effects in dev, hence the ref guard.
  useEffect(() => {
    if (mode !== 'browser' || bridgeDone.current) return
    bridgeDone.current = true
    const params = new URLSearchParams(window.location.search)
    const bridgeId = params.get('oidc_bridge')
    // `auth=failed` itself is the trigger: a missing/empty reason still
    // fails closed to 'unknown' (and the params are always stripped below),
    // so a bare failure bounce never leaves a dirty URL or a silent card.
    const hasFailed = params.get('auth') === 'failed'
    if (!bridgeId && !hasFailed) return
    const url = new URL(window.location.href)
    url.searchParams.delete('oidc_bridge')
    url.searchParams.delete('auth')
    url.searchParams.delete('reason')
    window.history.replaceState(window.history.state, '', url)
    if (bridgeId) {
      widgetAuditPost('callback', 'bridge exchange on boot')
      void bridgeLogin(bridgeId).catch((err) => {
        widgetAuditPost('fetch', `bridge exchange failed: ${err instanceof Error ? err.message : String(err)}`)
        setAuthError('unknown')
        setStatus(getToken() ? 'ready' : 'guest')
      })
    } else if (hasFailed) {
      const reason = parseAuthErrorReason(params.get('reason')) ?? 'unknown'
      widgetAuditPost('callback', `callback failed reason=${reason}`)
      setAuthError(reason)
    }
  }, [mode, bridgeLogin])

  const logout = useCallback(async () => {
    try {
      await logoutSession()
    } catch {
      // Best effort: the local session is dropped regardless.
    }
    clearIdentityStorage()
    setSessionExpired(false)
    setAuthError(null)
    // Browser mode returns to the guest catalog wall. Telegram mode keeps its
    // current status on purpose: the WebView is closed by the caller, and
    // while the mock/real initData still exists, live queries re-verify
    // transparently (smoke-audit-fixes I2 pins that exact behavior).
    if (mode === 'browser') {
      setStatus('guest')
    }
  }, [mode])

  useEffect(() => {
    const onSessionExpired = () => {
      if (mode !== 'browser') {
        // Telegram never dispatches the event; keep the existing semantics.
        void check()
        return
      }
      setSessionExpired(true)
      setStatus('guest')
      // Public catalog queries that failed with the stale token must
      // refetch immediately as guest — nothing else would recover them
      // (query defaults are retry: 1, refetchOnWindowFocus: false).
      void queryClient.invalidateQueries()
    }
    window.addEventListener('zalti:session-expired', onSessionExpired)
    return () => window.removeEventListener('zalti:session-expired', onSessionExpired)
  }, [mode, check, queryClient])

  // Browser-mode bridge: the smoke tests read window.__zaltiSession. The
  // login entry point exchanges a one-time OIDC bridge id (the same call
  // the boot path makes after the redirect callback). Gated to dev builds
  // (import.meta.env.DEV, i.e. the Vite dev server the smoke harnesses run
  // against): in production builds the constant folds to false and the
  // bridge code is tree-shaken out, so no test surface ships to users.
  useEffect(() => {
    if (!import.meta.env.DEV) return
    if (mode !== 'browser') return
    const w = window as unknown as {
      __zaltiSession?: {
        mode: 'telegram' | 'browser'
        status: SessionStatus
        sessionExpired: boolean
        authError: AuthErrorReason | null
        login: (bridgeId: string) => Promise<void>
        logout: () => Promise<void>
      }
    }
    w.__zaltiSession = {
      mode,
      status,
      sessionExpired,
      authError,
      login: bridgeLogin,
      logout,
    }
  }, [mode, status, sessionExpired, authError, bridgeLogin, logout])

  const value = useMemo<SessionValue>(
    () => ({
      status,
      error,
      retry: () => void check(),
      mode,
      sessionExpired,
      authError,
      clearAuthError,
      bridgeLogin,
      logout,
    }),
    [status, error, check, mode, sessionExpired, authError, clearAuthError, bridgeLogin, logout],
  )

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}

export function useSession(): SessionValue {
  const context = useContext(SessionContext)
  if (!context) throw new Error('useSession must be used inside <SessionProvider>')
  return context
}
