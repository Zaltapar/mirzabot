import {
  Bell,
  BookOpen,
  Bot,
  CreditCard,
  Download,
  LayoutDashboard,
  LifeBuoy,
  Package,
  Server,
  Settings,
  ShieldAlert,
  Store,
  UserCog,
  Users,
  Wallet,
  type LucideIcon,
} from 'lucide-react'
import { useState } from 'react'

import { AdminAccounts } from '../components/admin/admin-accounts'
import { AdminAppButtons } from '../components/admin/admin-app-buttons'
import { AdminKeyboard } from '../components/admin/admin-keyboard'
import { AdminArticles } from '../components/admin/admin-articles'
import { AdminBotTexts } from '../components/admin/admin-bot-texts'
import { AdminBroadcast } from '../components/admin/admin-broadcast'
import { AdminBrowserLoginSettings } from '../components/admin/admin-browser-login-settings'
import { AdminCardSettings } from '../components/admin/admin-card-settings'
import { AdminCategories } from '../components/admin/admin-categories'
import { AdminChannels } from '../components/admin/admin-channels'
import { AdminCron } from '../components/admin/admin-cron'
import { AdminDepartments } from '../components/admin/admin-departments'
import { AdminDepositSettings } from '../components/admin/admin-deposit-settings'
import { AdminDiscounts } from '../components/admin/admin-discounts'
import { AdminExports } from '../components/admin/admin-exports'
import { AdminPanelMigrate } from '../components/admin/admin-panel-migrate'
import { AdminGatewayCredentials } from '../components/admin/admin-gateway-credentials'
import { AdminGatewaySettings } from '../components/admin/admin-gateway-settings'
import { AdminGiftCodes } from '../components/admin/admin-giftcodes'
import { AdminLimitSettings } from '../components/admin/admin-limit-settings'
import { AdminManualConfigs } from '../components/admin/admin-manual-configs'
import { AdminManualOrder } from '../components/admin/admin-manual-order'
import { AdminMassBalance } from '../components/admin/admin-mass-balance'
import { AdminNotifications } from '../components/admin/admin-notifications'
import { AdminOverview } from '../components/admin/admin-overview'
import { AdminPanels } from '../components/admin/admin-panels'
import { AdminProducts } from '../components/admin/admin-products'
import { AdminReceipts } from '../components/admin/admin-receipts'
import { AdminRepresentatives } from '../components/admin/admin-representatives'
import { AdminRewardsSettings } from '../components/admin/admin-rewards-settings'
import { AdminRuntimeSettings } from '../components/admin/admin-runtime-settings'
import { AdminSecuritySettings } from '../components/admin/admin-security-settings'
import { AdminServices } from '../components/admin/admin-services'
import { AdminSettings } from '../components/admin/admin-settings'
import { AdminShopSettings } from '../components/admin/admin-shop-settings'
import { AdminSmartMessaging } from '../components/admin/admin-smart-messaging'
import { AdminTickets } from '../components/admin/admin-tickets'
import { AdminUsers } from '../components/admin/admin-users'
import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { EmptyState, ErrorState, ListSkeleton } from '../components/ui/state'
import { cn } from '../lib/cn'
import { formatNumber } from '../lib/format'
import { apiErrorMessage } from '../lib/error-message'
import { useI18n, type TranslationKey } from '../lib/i18n'
import { useAdminImportRequests, useAdminStats, useUserInfo } from '../lib/queries'
import { useSession } from '../lib/session'
import { haptic } from '../lib/telegram'

type AdminTab = 'overview' | 'notifications' | 'users' | 'orders' | 'payments' | 'catalog' | 'gateways' | 'support' | 'settings' | 'content' | 'accounts' | 'panels' | 'system' | 'agents'

const TABS: Array<{ id: AdminTab; labelKey: TranslationKey; icon: LucideIcon }> = [
  { id: 'overview', labelKey: 'admin.tabOverview', icon: LayoutDashboard },
  { id: 'notifications', labelKey: 'admin.tabNotifications', icon: Bell },
  { id: 'users', labelKey: 'admin.tabUsers', icon: Users },
  { id: 'agents', labelKey: 'admin.tabAgents', icon: Bot },
  { id: 'orders', labelKey: 'admin.tabOrders', icon: Package },
  { id: 'payments', labelKey: 'admin.tabPayments', icon: Wallet },
  { id: 'catalog', labelKey: 'admin.tabCatalog', icon: Store },
  { id: 'gateways', labelKey: 'admin.tabGateways', icon: CreditCard },
  { id: 'support', labelKey: 'admin.tabSupport', icon: LifeBuoy },
  { id: 'settings', labelKey: 'admin.tabSettings', icon: Settings },
  { id: 'content', labelKey: 'admin.tabContent', icon: BookOpen },
  { id: 'accounts', labelKey: 'admin.tabAccounts', icon: UserCog },
  { id: 'panels', labelKey: 'admin.tabPanels', icon: Server },
  { id: 'system', labelKey: 'admin.tabSystem', icon: Download },
]

/**
 * Administrator console, reached directly at /admin. Visibility is gated on
 * the raw `user_info.is_admin` flag (exactly `true`), never on a truthy
 * stand-in, and every admin_* action is gated again server-side. Direct
 * navigation by a non-admin renders only the not-admin state below — the
 * tab sections (filled by Task 18) are never mounted for them.
 */
export function AdminScreen() {
  const { t, lang } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'
  const userInfo = useUserInfo(ready)
  const [tab, setTab] = useState<AdminTab>('overview')

  const isAdmin = userInfo.data?.is_admin === true
  const importRequests = useAdminImportRequests(isAdmin)
  const adminStats = useAdminStats(isAdmin)
  const notificationCount =
    (importRequests.data?.count ?? 0) + (adminStats.data?.pending_receipts ?? 0)

  return (
    <Page title={t('admin.title')} subtitle={t('admin.subtitle')}>
      {!ready ? (
        <SessionNotice rows={2} icon={ShieldAlert} />
      ) : userInfo.isPending ? (
        <ListSkeleton rows={2} />
      ) : userInfo.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(userInfo.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void userInfo.refetch()}
        />
      ) : !isAdmin ? (
        <EmptyState
          icon={ShieldAlert}
          title={t('admin.notAdminTitle')}
          description={t('admin.notAdminDesc')}
        />
      ) : (
        <>
          <div
            role="tablist"
            aria-label={t('admin.title')}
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
                {id === 'notifications' && notificationCount > 0 ? (
                  <span
                    data-testid="admin-notifications-badge"
                    aria-hidden="true"
                    className="ms-1 inline-flex min-w-4 items-center justify-center rounded-full bg-destructive px-1.5 py-0.5 text-[10px] font-bold text-destructive-foreground"
                  >
                    {formatNumber(notificationCount, lang)}
                  </span>
                ) : null}
              </button>
            ))}
          </div>

          <div role="tabpanel" className="mt-3">
            {tab === 'overview' ? (
              <AdminOverview onOpenPayments={() => setTab('payments')} />
            ) : tab === 'notifications' ? (
              <AdminNotifications onOpenPayments={() => setTab('payments')} />
            ) : tab === 'users' ? (
              <div className="space-y-6">
                <AdminMassBalance />
                <AdminUsers />
              </div>
            ) : tab === 'agents' ? (
              <AdminRepresentatives />
            ) : tab === 'orders' ? (
              <div className="space-y-6">
                <AdminManualOrder />
                <AdminServices />
              </div>
            ) : tab === 'payments' ? (
              <AdminReceipts />
            ) : tab === 'catalog' ? (
              <div className="space-y-6">
                <AdminProducts />
                <AdminManualConfigs />
                <AdminCategories />
                <AdminGiftCodes />
                <AdminDiscounts />
              </div>
            ) : tab === 'gateways' ? (
              <AdminGatewayCredentials />
            ) : tab === 'support' ? (
              <div className="space-y-6">
                <AdminTickets />
                <AdminDepartments />
              </div>
            ) : tab === 'settings' ? (
              <div className="space-y-6">
                <AdminSettings />
                <AdminBrowserLoginSettings />
                <AdminRuntimeSettings />
                <AdminSecuritySettings />
                <AdminGatewaySettings />
                <AdminShopSettings />
                <AdminDepositSettings />
                <AdminCardSettings />
                <AdminLimitSettings />
                <AdminRewardsSettings />
                <AdminSmartMessaging />
                <AdminBroadcast />
              </div>
            ) : tab === 'content' ? (
              <div className="space-y-6">
                <AdminBotTexts />
                <AdminArticles />
                <AdminAppButtons />
                <AdminKeyboard />
                <AdminChannels />
              </div>
            ) : tab === 'accounts' ? (
              <AdminAccounts />
            ) : tab === 'panels' ? (
              <AdminPanels />
            ) : tab === 'system' ? (
              <div className="space-y-6">
                <AdminCron />
                <AdminExports />
                <AdminPanelMigrate />
              </div>
            ) : null}
          </div>
        </>
      )}
    </Page>
  )
}
