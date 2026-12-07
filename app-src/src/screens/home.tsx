import { ArrowUpRight, CreditCard, Layers, LifeBuoy, Send, Wallet } from 'lucide-react'
import { Link } from 'react-router'

import { Page } from '../components/layout/page'
import { Card, CardContent } from '../components/ui/card'
import { Skeleton } from '../components/ui/skeleton'
import { EmptyState, ErrorState } from '../components/ui/state'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber } from '../lib/format'
import { useI18n } from '../lib/i18n'
import { useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'
import { getUser } from '../lib/telegram'

const quickLinks = [
  { to: '/plans', label: 'home.quickPlans', icon: Layers },
  { to: '/services', label: 'home.quickServices', icon: CreditCard },
  { to: '/wallet', label: 'home.quickWallet', icon: Wallet },
  { to: '/support', label: 'home.quickSupport', icon: LifeBuoy },
] as const

export function HomeScreen() {
  const { t, lang } = useI18n()
  const session = useSession()
  const userInfo = useUserInfo(session.status === 'ready')
  const telegramUser = getUser()
  const firstName = telegramUser?.first_name?.trim()

  return (
    <Page
      title={firstName ? `${t('home.greeting')} ${firstName}` : t('home.title')}
      subtitle={t('home.subtitle')}
    >
      {session.status === 'ready' ? (
        userInfo.isPending ? (
          <Skeleton className="h-28 w-full rounded-2xl" />
        ) : userInfo.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(userInfo.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void userInfo.refetch()}
          />
        ) : (
          <Card className="border-transparent bg-primary text-primary-foreground">
            <CardContent className="flex items-center justify-between gap-4 p-5">
              <div className="min-w-0">
                <p className="text-xs opacity-80">{t('home.balance')}</p>
                <p className="mt-1 truncate text-2xl font-bold tabular-nums">
                  {formatNumber(userInfo.data.balance, lang)}{' '}
                  <span className="text-sm font-normal">{t('common.toman')}</span>
                </p>
                <p className="mt-1 text-xs opacity-80">{t('home.balanceHint')}</p>
              </div>
              <Wallet className="size-9 shrink-0 opacity-80" aria-hidden />
            </CardContent>
          </Card>
        )
      ) : session.status === 'checking' ? (
        <Skeleton className="h-28 w-full rounded-2xl" />
      ) : session.status === 'error' ? (
        <ErrorState
          title={t('auth.failed')}
          message={session.error ?? t('errors.unknown')}
          retryLabel={t('auth.retry')}
          onRetry={session.retry}
        />
      ) : (
        <EmptyState
          icon={Send}
          title={t('auth.openInTelegram')}
          description={t('auth.openInTelegramDesc')}
        />
      )}

      <div className="mt-4 grid grid-cols-2 gap-3">
        {quickLinks.map(({ to, label, icon: Icon }) => (
          <Link
            key={to}
            to={to}
            className="group flex items-center justify-between gap-2 rounded-2xl border border-border bg-card p-4 text-sm font-medium shadow-sm transition-colors hover:bg-muted"
          >
            <span className="flex items-center gap-2">
              <Icon className="size-4 text-primary" aria-hidden />
              {t(label)}
            </span>
            <ArrowUpRight
              className="size-4 text-muted-foreground transition-transform group-hover:-translate-y-0.5 rtl:-scale-x-100"
              aria-hidden
            />
          </Link>
        ))}
      </div>
    </Page>
  )
}
