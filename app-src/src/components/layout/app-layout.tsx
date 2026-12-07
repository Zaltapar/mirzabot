import { Outlet } from 'react-router'

import { BottomNav } from './bottom-nav'

export function AppLayout() {
  return (
    <div className="flex min-h-dvh flex-col bg-background">
      <main className="flex-1 pb-[calc(4.25rem+var(--tg-safe-area-inset-bottom,0px)+var(--tg-content-safe-area-inset-bottom,0px))]">
        <Outlet />
      </main>
      <BottomNav />
    </div>
  )
}
