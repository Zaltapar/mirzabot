import { useI18n } from '../../lib/i18n'
import { Sheet } from '../ui/sheet'
import { SubscriptionBlock } from './subscription-block'

interface ConnectSheetProps {
  username: string
  link: string
  cached?: boolean
  onClose: () => void
}

/** QR/link/import sheet opened from the home dashboard. */
export function ConnectSheet({ username, link, cached, onClose }: ConnectSheetProps) {
  const { t } = useI18n()
  return (
    <Sheet open onClose={onClose} title={t('service.connect')} description={username}>
      <SubscriptionBlock link={link} cached={cached} />
    </Sheet>
  )
}
