import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react'

import { ensureSession } from './api'
import { reconcileIdentity } from './identity'

export type SessionStatus = 'checking' | 'ready' | 'unauthenticated' | 'error'

interface SessionValue {
  status: SessionStatus
  error: unknown
  retry: () => void
}

const SessionContext = createContext<SessionValue | null>(null)

/**
 * Verifies the Telegram initData (once) and exposes whether API calls can run.
 * In a normal browser there is no initData, so the status becomes
 * "unauthenticated" and screens show the open-in-Telegram notice.
 */
export function SessionProvider({ children }: { children: ReactNode }) {
  const [status, setStatus] = useState<SessionStatus>('checking')
  const [error, setError] = useState<unknown>(null)

  const check = useCallback(async () => {
    setStatus('checking')
    setError(null)
    try {
      // A token stored by another Telegram account is never reused.
      reconcileIdentity()
      const token = await ensureSession()
      setStatus(token ? 'ready' : 'unauthenticated')
    } catch (cause) {
      setStatus('error')
      setError(cause)
    }
  }, [])

  useEffect(() => {
    void check()
  }, [check])

  const value = useMemo<SessionValue>(
    () => ({ status, error, retry: () => void check() }),
    [status, error, check],
  )

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}

export function useSession(): SessionValue {
  const context = useContext(SessionContext)
  if (!context) throw new Error('useSession must be used inside <SessionProvider>')
  return context
}
