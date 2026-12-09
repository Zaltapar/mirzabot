import { CreditCard, Package } from 'lucide-react'
import { useSearchParams } from 'react-router'

import { OrderHistoryTab } from '../components/history/order-history-tab'
import { PaymentHistoryTab } from '../components/history/payment-history-tab'
import { Page } from '../components/layout/page'
import { cn } from '../lib/cn'
import { useI18n, type TranslationKey } from '../lib/i18n'
import { useSession } from '../lib/session'
import { haptic } from '../lib/telegram'

type HistoryTab = 'orders' | 'payments'

const TABS: ReadonlyArray<{ id: HistoryTab; labelKey: TranslationKey; icon: typeof Package }> = [
  { id: 'orders', labelKey: 'history.tabOrders', icon: Package },
  { id: 'payments', labelKey: 'history.tabPayments', icon: CreditCard },
]

/**
 * Full account history: every invoice/add-on order plus wallet and gateway
 * payments, each tab paginated independently. The tab lives in the URL so
 * entry points (account, wallet) can open the right one.
 */
export function HistoryScreen() {
  const { t } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'
  const [params, setParams] = useSearchParams()
  const tab: HistoryTab = params.get('tab') === 'payments' ? 'payments' : 'orders'

  const selectTab = (next: HistoryTab) => {
    haptic.selection()
    const nextParams = new URLSearchParams(params)
    if (next === 'orders') nextParams.delete('tab')
    else nextParams.set('tab', next)
    setParams(nextParams, { replace: true })
  }

  return (
    <Page title={t('history.title')} subtitle={t('history.subtitle')}>
      <div
        role="tablist"
        aria-label={t('history.title')}
        className="grid grid-cols-2 gap-1 rounded-2xl border border-border bg-muted/60 p-1"
      >
        {TABS.map(({ id, labelKey, icon: Icon }) => (
          <button
            key={id}
            type="button"
            role="tab"
            aria-selected={tab === id}
            onClick={() => selectTab(id)}
            className={cn(
              'flex items-center justify-center gap-2 rounded-xl px-3 py-2 text-xs font-medium transition-colors',
              tab === id
                ? 'bg-card text-foreground shadow-sm'
                : 'text-muted-foreground hover:text-foreground',
            )}
          >
            <Icon className="size-4" aria-hidden />
            {t(labelKey)}
          </button>
        ))}
      </div>

      <div role="tabpanel" className="mt-4">
        {tab === 'orders' ? <OrderHistoryTab ready={ready} /> : <PaymentHistoryTab ready={ready} />}
      </div>
    </Page>
  )
}
