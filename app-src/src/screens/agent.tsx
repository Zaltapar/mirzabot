import {
  LayoutDashboard,
  Settings,
  ShieldAlert,
  Store,
  Users,
  Wallet,
  type LucideIcon,
} from 'lucide-react'
import { useState } from 'react'

import { AgentCustomersTab } from '../components/agent/customers-tab'
import { AgentDepositsTab } from '../components/agent/deposits-tab'
import { AgentOverviewTab } from '../components/agent/overview-tab'
import { AgentSettingsTab } from '../components/agent/settings-tab'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { cn } from '../lib/cn'
import { apiErrorMessage } from '../lib/error-message'
import { useI18n, type TranslationKey } from '../lib/i18n'
import { useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'
import { haptic } from '../lib/telegram'

type AgentTab = 'overview' | 'customers' | 'deposits' | 'settings'

const TABS: Array<{ id: AgentTab; labelKey: TranslationKey; icon: LucideIcon }> = [
  { id: 'overview', labelKey: 'agent.tabOverview', icon: LayoutDashboard },
  { id: 'customers', labelKey: 'agent.tabCustomers', icon: Users },
  { id: 'deposits', labelKey: 'agent.tabDeposits', icon: Wallet },
  { id: 'settings', labelKey: 'agent.tabSettings', icon: Settings },
]

/**
 * Representative console, reached from home/account. Visibility is gated on
 * the raw `user_info.is_agent` flag - never on the localized `group_type` -
 * and every agent_* action is gated again server-side.
 */
export function AgentScreen() {
  const { t } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'
  const userInfo = useUserInfo(ready)
  const [tab, setTab] = useState<AgentTab>('overview')

  const isAgent = userInfo.data?.is_agent === true

  return (
    <Page title={t('agent.title')} subtitle={t('agent.subtitle')}>
      {!ready ? (
        <SessionNotice rows={2} icon={Store} />
      ) : userInfo.isPending ? (
        <ListSkeleton rows={2} />
      ) : userInfo.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(userInfo.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void userInfo.refetch()}
        />
      ) : !isAgent ? (
        <EmptyState
          icon={ShieldAlert}
          title={t('agent.notAgentTitle')}
          description={t('agent.notAgentDesc')}
        />
      ) : (
        <>
          <div
            role="tablist"
            aria-label={t('agent.title')}
            className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1"
          >
            {TABS.map(({ id, labelKey, icon: Icon }) => (
              <button
                key={id}
                type="button"
                role="tab"
                aria-selected={tab === id}
                onClick={() => {
                  haptic.selection()
                  setTab(id)
                }}
                className={cn(
                  'inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-full border px-3 py-2.5 text-xs font-medium transition-colors',
                  tab === id
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-border bg-card text-foreground hover:bg-muted',
                )}
              >
                <Icon className="size-3.5" aria-hidden />
                {t(labelKey)}
              </button>
            ))}
          </div>

          <div role="tabpanel" className="mt-3">
            {tab === 'overview' ? (
              <AgentOverviewTab />
            ) : tab === 'customers' ? (
              <AgentCustomersTab />
            ) : tab === 'deposits' ? (
              <AgentDepositsTab />
            ) : (
              <AgentSettingsTab />
            )}
          </div>
        </>
      )}
    </Page>
  )
}
