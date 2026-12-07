import { Compass } from 'lucide-react'
import { useNavigate } from 'react-router'

import { Page } from '../components/layout/page'
import { Button } from '../components/ui/button'
import { EmptyState } from '../components/ui/state'
import { useI18n } from '../lib/i18n'

export function NotFoundScreen() {
  const { t } = useI18n()
  const navigate = useNavigate()

  return (
    <Page title={t('common.notFound')}>
      <EmptyState
        icon={Compass}
        title={t('common.notFound')}
        description={t('common.notFoundDesc')}
        action={<Button onClick={() => navigate('/')}>{t('common.goHome')}</Button>}
      />
    </Page>
  )
}
