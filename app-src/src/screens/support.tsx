import { LifeBuoy } from 'lucide-react'

import { Page } from '../components/layout/page'
import { ListSkeleton, EmptyState } from '../components/ui/state'
import { useI18n } from '../lib/i18n'
import { useSession } from '../lib/session'

export function SupportScreen() {
  const { t } = useI18n()
  const session = useSession()

  return (
    <Page title={t('support.title')} subtitle={t('support.subtitle')}>
      {session.status === 'checking' ? (
        <ListSkeleton rows={2} />
      ) : (
        <EmptyState icon={LifeBuoy} title={t('support.empty')} description={t('support.emptyDesc')} />
      )}
    </Page>
  )
}
