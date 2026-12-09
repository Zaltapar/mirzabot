import { CreditCard, type LucideIcon } from 'lucide-react'

import { apiErrorMessage } from '../../lib/error-message'
import { useI18n } from '../../lib/i18n'
import { useSession } from '../../lib/session'
import { BrowserLogin } from './browser-login'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

interface SessionNoticeProps {
  rows?: number
  icon?: LucideIcon
}

/**
 * Shared non-ready session state: a skeleton while checking, a retryable error
 * with the real API message (network / server / expired / rate limit), and the
 * open-in-Telegram notice only when the app truly has no Telegram session.
 * Browser guests instead get the Login Widget wall.
 */
export function SessionNotice({ rows = 3, icon = CreditCard }: SessionNoticeProps) {
  const { t } = useI18n()
  const session = useSession()

  if (session.status === 'checking') return <ListSkeleton rows={rows} />
  if (session.status === 'error') {
    return (
      <ErrorState
        title={t('auth.failed')}
        message={apiErrorMessage(session.error, t)}
        retryLabel={t('auth.retry')}
        onRetry={session.retry}
      />
    )
  }
  if (session.mode === 'browser' && session.status === 'guest') {
    return <BrowserLogin />
  }
  if (session.status === 'unauthenticated') {
    return (
      <EmptyState
        icon={icon}
        title={t('auth.openInTelegram')}
        description={t('auth.openInTelegramDesc')}
      />
    )
  }
  return null
}
