import { Layers } from 'lucide-react'

import { Page } from '../components/layout/page'
import { ListSkeleton, EmptyState } from '../components/ui/state'
import { useI18n } from '../lib/i18n'
import { useSession } from '../lib/session'

export function PlansScreen() {
  const { t } = useI18n()
  const session = useSession()

  return (
    <Page title={t('plans.title')} subtitle={t('plans.subtitle')}>
      {session.status === 'checking' ? (
        <ListSkeleton rows={3} />
      ) : (
        <EmptyState icon={Layers} title={t('plans.empty')} description={t('plans.emptyDesc')} />
      )}
    </Page>
  )
}
