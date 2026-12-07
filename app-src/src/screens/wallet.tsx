import { History, Wallet } from 'lucide-react'

import { Page } from '../components/layout/page'
import { Card, CardContent } from '../components/ui/card'
import { Skeleton } from '../components/ui/skeleton'
import { EmptyState, ErrorState } from '../components/ui/state'
import { apiErrorMessage } from '../lib/error-message'
import { formatNumber } from '../lib/format'
import { useI18n } from '../lib/i18n'
import { useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'

export function WalletScreen() {
  const { t, lang } = useI18n()
  const session = useSession()
  const userInfo = useUserInfo(session.status === 'ready')

  return (
    <Page title={t('wallet.title')} subtitle={t('wallet.subtitle')}>
      {session.status !== 'ready' ? (
        session.status === 'checking' ? (
          <Skeleton className="h-24 w-full rounded-2xl" />
        ) : (
          <EmptyState icon={Wallet} title={t('auth.openInTelegram')} description={t('auth.openInTelegramDesc')} />
        )
      ) : userInfo.isPending ? (
        <Skeleton className="h-24 w-full rounded-2xl" />
      ) : userInfo.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(userInfo.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void userInfo.refetch()}
        />
      ) : (
        <Card>
          <CardContent className="flex items-center justify-between gap-3 p-5">
            <div>
              <p className="text-xs text-muted-foreground">{t('common.balance')}</p>
              <p className="mt-1 text-2xl font-bold tabular-nums">
                {formatNumber(userInfo.data.balance, lang)}{' '}
                <span className="text-sm font-normal text-muted-foreground">{t('common.toman')}</span>
              </p>
            </div>
            <Wallet className="size-8 text-primary" aria-hidden />
          </CardContent>
        </Card>
      )}

      <div className="mt-4">
        <h2 className="mb-2 flex items-center gap-2 text-sm font-semibold">
          <History className="size-4 text-primary" aria-hidden />
          {t('wallet.history')}
        </h2>
        <EmptyState icon={History} title={t('wallet.empty')} description={t('wallet.emptyDesc')} />
      </div>
    </Page>
  )
}
