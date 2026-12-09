import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react'
import { useQueryClient } from '@tanstack/react-query'

import {
  ensureSession,
  getToken,
  loginWithTelegramWidget,
  storedTokenOwner,
  type WidgetAuthResult,
} from './api'
import { clearIdentityStorage, reconcileIdentity } from './identity'
import { isTelegram } from './telegram'
import { logoutSession } from './account-actions'

export type SessionStatus = 'checking' | 'ready' | 'unauthenticated' | 'error' | 'guest'

interface SessionValue {
  status: SessionStatus
  error: unknown
  retry: () => void
  /** 'telegram' when the WebApp host is present, 'browser' otherwise. */
  mode: 'telegram' | 'browser'
  /** Browser mode: a 403-expired session awaiting re-login. */
  sessionExpired: boolean
  /** Browser mode: complete an OIDC Login Widget callback. */
  loginWithTelegram: (auth: WidgetAuthResult) => Promise<void>
  /** Both modes: revoke the token server-side, clear all stored identity. */
  logout: () => Promise<void>
}

const SessionContext = createContext<SessionValue | null>(null)

/**
 * Telegram mode: verifies the initData (once) and exposes whether API calls
 * can run. Browser mode: boots to 'guest' (public catalog) when no token is
 * stored, or 'ready' (optimistic) when one is; a 403-expired clears it and
 * offers re-login through the Login Widget.
 */
export function SessionProvider({ children }: { children: ReactNode }) {
  const [status, setStatus] = useState<SessionStatus>('checking')
  const [error, setError] = useState<unknown>(null)
  const [sessionExpired, setSessionExpired] = useState(false)
  const mode = useMemo<'telegram' | 'browser'>(() => (isTelegram() ? 'telegram' : 'browser'), [])
  const queryClient = useQueryClient()

  const check = useCallback(async () => {
    setStatus('checking')
    setError(null)
    try {
      if (mode === 'browser') {
        // A stored widget token is optimistic-ready; a later 403-expired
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

  const loginWithTelegram = useCallback(async (auth: WidgetAuthResult) => {
    // A widget login for a different account must drop the previous
    // account's token and per-account caches before storing the new one.
    const incomingId =
      auth.user?.id != null
        ? String(auth.user.id)
        : auth.user?.sub
          ? String(auth.user.sub)
          : ''
    const owner = storedTokenOwner()
    if (owner !== '' && incomingId !== '' && owner !== incomingId) {
      clearIdentityStorage()
    }
    await loginWithTelegramWidget(auth)
    setSessionExpired(false)
    setStatus('ready')
  }, [])

  const logout = useCallback(async () => {
    try {
      await logoutSession()
    } catch {
      // Best effort: the local session is dropped regardless.
    }
    clearIdentityStorage()
    setSessionExpired(false)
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
  // widget callback global (window.__zaltiOnTelegramAuth, same unified
  // `__zalti*` prefix) is registered by the BrowserLogin component, because
  // its lifetime must track the injected widget script (register on inject,
  // delete on unmount) — a session-level copy would outlive the widget.
  useEffect(() => {
    if (mode !== 'browser') return
    const w = window as unknown as {
      __zaltiSession?: {
        mode: 'telegram' | 'browser'
        status: SessionStatus
        sessionExpired: boolean
        login: (auth: WidgetAuthResult) => Promise<void>
        logout: () => Promise<void>
      }
    }
    w.__zaltiSession = {
      mode,
      status,
      sessionExpired,
      login: loginWithTelegram,
      logout,
    }
  }, [mode, status, sessionExpired, loginWithTelegram, logout])

  const value = useMemo<SessionValue>(
    () => ({
      status,
      error,
      retry: () => void check(),
      mode,
      sessionExpired,
      loginWithTelegram,
      logout,
    }),
    [status, error, check, mode, sessionExpired, loginWithTelegram, logout],
  )

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}

export function useSession(): SessionValue {
  const context = useContext(SessionContext)
  if (!context) throw new Error('useSession must be used inside <SessionProvider>')
  return context
}
