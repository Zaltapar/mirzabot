import { Globe, Info, Languages, UserRound } from 'lucide-react'

import { Page } from '../components/layout/page'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '../components/ui/card'
import { Skeleton } from '../components/ui/skeleton'
import { EmptyState, ErrorState } from '../components/ui/state'
import { apiErrorMessage } from '../lib/error-message'
import { useI18n } from '../lib/i18n'
import { useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'
import type { Lang } from '../lib/i18n'

const languages: Array<{ value: Lang; label: string }> = [
  { value: 'fa', label: 'فارسی' },
  { value: 'en', label: 'English' },
]

function InfoRow({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-border py-2 text-sm last:border-b-0">
      <span className="text-muted-foreground">{label}</span>
      <span className="min-w-0 truncate font-medium" dir="auto">
        {value}
      </span>
    </div>
  )
}

export function AccountScreen() {
  const { t, lang, setLang } = useI18n()
  const session = useSession()
  const userInfo = useUserInfo(session.status === 'ready')

  return (
    <Page title={t('account.title')} subtitle={t('account.subtitle')}>
      {session.status !== 'ready' ? (
        session.status === 'checking' ? (
          <Skeleton className="h-24 w-full rounded-2xl" />
        ) : (
          <EmptyState icon={UserRound} title={t('auth.openInTelegram')} description={t('auth.openInTelegramDesc')} />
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
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <UserRound className="size-4 text-primary" aria-hidden />
              {t('account.title')}
            </CardTitle>
          </CardHeader>
          <CardContent>
            <InfoRow label={t('account.invite')} value={userInfo.data.codeInvitation} />
            <InfoRow label={t('account.phone')} value={userInfo.data.phone} />
            <InfoRow label={t('account.group')} value={userInfo.data.group_type} />
            <InfoRow label={t('account.memberSince')} value={userInfo.data.time_join} />
            <InfoRow label={t('account.orders')} value={String(userInfo.data.count_order)} />
            <InfoRow label={t('account.payments')} value={String(userInfo.data.count_payment)} />
          </CardContent>
        </Card>
      )}

      <Card className="mt-3">
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <Languages className="size-4 text-primary" aria-hidden />
            {t('account.language')}
          </CardTitle>
        </CardHeader>
        <CardContent className="flex gap-2">
          {languages.map(({ value, label }) => (
            <Button
              key={value}
              variant={lang === value ? 'primary' : 'outline'}
              size="sm"
              onClick={() => setLang(value)}
            >
              {value === 'fa' ? <Globe className="size-4" aria-hidden /> : null}
              {label}
            </Button>
          ))}
        </CardContent>
      </Card>

      <Card className="mt-3">
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <Info className="size-4 text-primary" aria-hidden />
            {t('account.about')}
          </CardTitle>
        </CardHeader>
        <CardContent>
          <p className="text-xs leading-6 text-muted-foreground">{t('account.aboutDesc')}</p>
        </CardContent>
      </Card>
    </Page>
  )
}
