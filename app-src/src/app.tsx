import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { lazy, Suspense } from 'react'
import { BrowserRouter, Route, Routes } from 'react-router'
import { Toaster } from 'sonner'

import { AppLayout } from './components/layout/app-layout'
import { ListSkeleton } from './components/ui/state'
import { getAppBasename } from './lib/app-path'
import { I18nProvider, useI18n } from './lib/i18n'
import { SessionProvider } from './lib/session'
import { ThemeProvider, useTheme } from './lib/theme'
import { AccountScreen } from './screens/account'
import { HomeScreen } from './screens/home'
import { ImportScreen } from './screens/import'
import { NotFoundScreen } from './screens/not-found'
import { ServicesScreen } from './screens/services'
import { SupportScreen } from './screens/support'

// The buying flow, the service detail and the wallet (history, top-up,
// reconciliation) are the heaviest screens; keep them out of the entry chunk.
const PlansScreen = lazy(() =>
  import('./screens/plans').then((module) => ({ default: module.PlansScreen })),
)
const ServiceDetailScreen = lazy(() =>
  import('./screens/service-detail').then((module) => ({ default: module.ServiceDetailScreen })),
)
const WalletScreen = lazy(() =>
  import('./screens/wallet').then((module) => ({ default: module.WalletScreen })),
)
const AgentScreen = lazy(() =>
  import('./screens/agent').then((module) => ({ default: module.AgentScreen })),
)
const AdminScreen = lazy(() =>
  import('./screens/admin').then((module) => ({ default: module.AdminScreen })),
)
const HistoryScreen = lazy(() =>
  import('./screens/history').then((module) => ({ default: module.HistoryScreen })),
)

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: 1,
      refetchOnWindowFocus: false,
    },
  },
})

function AppToaster() {
  const { dir } = useI18n()
  const { resolvedTheme } = useTheme()
  return <Toaster position="top-center" theme={resolvedTheme} dir={dir} richColors closeButton />
}

function RouteFallback() {
  return (
    <div className="mx-auto w-full max-w-md px-4 pt-6">
      <ListSkeleton rows={3} />
    </div>
  )
}

export function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <ThemeProvider>
        <I18nProvider>
          <SessionProvider>
            <BrowserRouter basename={getAppBasename()}>
              <Routes>
                <Route element={<AppLayout />}>
                  <Route index element={<HomeScreen />} />
                  <Route
                    path="plans"
                    element={
                      <Suspense fallback={<RouteFallback />}>
                        <PlansScreen />
                      </Suspense>
                    }
                  />
                  <Route path="services" element={<ServicesScreen />} />
                  <Route
                    path="services/:username"
                    element={
                      <Suspense fallback={<RouteFallback />}>
                        <ServiceDetailScreen />
                      </Suspense>
                    }
                  />
                  <Route
                    path="wallet"
                    element={
                      <Suspense fallback={<RouteFallback />}>
                        <WalletScreen />
                      </Suspense>
                    }
                  />
                  <Route path="account" element={<AccountScreen />} />
                  <Route path="import" element={<ImportScreen />} />
                  <Route
                    path="history"
                    element={
                      <Suspense fallback={<RouteFallback />}>
                        <HistoryScreen />
                      </Suspense>
                    }
                  />
                  <Route
                    path="agent"
                    element={
                      <Suspense fallback={<RouteFallback />}>
                        <AgentScreen />
                      </Suspense>
                    }
                  />
                  <Route
                    path="admin"
                    element={
                      <Suspense fallback={<RouteFallback />}>
                        <AdminScreen />
                      </Suspense>
                    }
                  />
                  <Route path="support" element={<SupportScreen />} />
                  <Route path="*" element={<NotFoundScreen />} />
                </Route>
              </Routes>
              <AppToaster />
            </BrowserRouter>
          </SessionProvider>
        </I18nProvider>
      </ThemeProvider>
    </QueryClientProvider>
  )
}
