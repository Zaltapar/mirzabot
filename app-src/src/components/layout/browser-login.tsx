import { useEffect, useRef, useState } from 'react'
import { X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'

import { useI18n } from '../../lib/i18n'
import { useFeatureStatus } from '../../lib/queries'
import { useSession } from '../../lib/session'
import type { WidgetAuthUser } from '../../lib/api'
import { Button } from '../ui/button'
import { Card, CardContent } from '../ui/card'

declare global {
  interface Window {
    __zaltiOnTelegramAuth?: (user: WidgetAuthUser) => void
  }
}

interface BrowserLoginProps {
  /** 'wall' = the login block on protected screens; 'cta' = compact prompt on
   *  catalog screens. Both render the same Login Widget. */
  variant?: 'wall' | 'cta'
  /** When provided (e.g. replacing a purchase sheet), shows a close button
   *  and dismisses back to the previous view. */
  onClose?: () => void
}

/**
 * Browser-mode login wall: renders the legacy Telegram Login Widget
 * (data-onauth callback) when the server reports the feature enabled, and a
 * t.me fallback link otherwise. The widget script is injected on mount into a
 * dedicated container and fully removed on unmount, so the login wall
 * survives unmount/remount cycles (wallet → plans → wallet, logout → login)
 * without a stale module-level "already injected" flag.
 */
export function BrowserLogin({ variant = 'wall', onClose }: BrowserLoginProps) {
  const { t } = useI18n()
  const session = useSession()
  const queryClient = useQueryClient()
  const containerRef = useRef<HTMLDivElement>(null)
  const [widgetBroken, setWidgetBroken] = useState(false)

  // feature_status is public (guest-allowed) in browser mode, so this works
  // before login.
  const features = useFeatureStatus(true)
  const enabled = features.data?.browser_login_enabled === true
  const botUsername = (features.data?.bot_username ?? '').trim()
  const showWidget = enabled && !widgetBroken && botUsername !== ''

  useEffect(() => {
    if (!showWidget) return
    const container = containerRef.current
    if (!container) return

    const script = document.createElement('script')
    script.setAttribute('data-zalti-widget', '')
    script.src = 'https://telegram.org/js/telegram-login.js'
    script.setAttribute('data-telegram-login', botUsername)
    script.setAttribute('data-size', 'large')
    script.setAttribute('data-request-access', 'write')
    script.setAttribute('data-onauth', 'window.__zaltiOnTelegramAuth')
    script.onerror = () => setWidgetBroken(true)
    container.appendChild(script)

    // The Login Widget's data-onauth target. Registered here (not at module
    // level) so it dies with this wall: no stale handler after unmount.
    // The unified app-wide prefix is `__zalti*` (with t), matching the
    // session-expired event and the `__zaltiSession` smoke bridge.
    window.__zaltiOnTelegramAuth = (user) => {
      void (async () => {
        // Stay on the current route: no redirect, no ?start= payload.
        await session.loginWithTelegram(user)
        // Queries that answered as guest must refetch personalized now.
        void queryClient.invalidateQueries()
      })()
    }

    return () => {
      // Remove the script AND the iframe the widget swapped in.
      container.replaceChildren()
      delete window.__zaltiOnTelegramAuth
    }
  }, [showWidget, botUsername, session, queryClient])

  const title = variant === 'wall' ? t('auth.loginRequired') : t('auth.browserLoginTitle')
  const desc = variant === 'wall' ? t('auth.loginRequiredDesc') : t('auth.browserLoginDesc')

  return (
    <Card className="relative">
      <CardContent className="pt-4">
        {session.sessionExpired ? (
          <p className="mb-3 rounded-lg border border-destructive/30 bg-destructive/5 p-2.5 text-xs leading-5 text-destructive">
            {t('auth.sessionExpiredLoginAgain')}
          </p>
        ) : null}
        {onClose ? (
          <Button
            variant="ghost"
            size="icon"
            className="absolute right-2 top-2"
            onClick={onClose}
            aria-label={t('common.cancel')}
          >
            <X className="size-4" aria-hidden />
          </Button>
        ) : null}
        <h3 className="text-sm font-semibold">{title}</h3>
        <p className="mt-0.5 text-xs leading-5 text-muted-foreground">{desc}</p>
        {showWidget ? (
          <div ref={containerRef} className="mt-3 min-h-11" data-testid="browser-widget-slot" />
        ) : (
          <div className="mt-3 space-y-1.5">
            {widgetBroken || !enabled ? (
              <p className="text-[11px] leading-5 text-muted-foreground">{t('auth.widgetLoadFailed')}</p>
            ) : null}
            {botUsername !== '' ? (
              <a
                className="inline-flex items-center gap-1.5 text-xs font-medium text-primary underline-offset-2 hover:underline"
                href={`https://t.me/${botUsername}`}
                target="_blank"
                rel="noopener"
                data-testid="browser-bot-fallback"
              >
                {t('auth.openBotInstead')}
                <span dir="ltr">@{botUsername}</span>
              </a>
            ) : null}
          </div>
        )}
      </CardContent>
    </Card>
  )
}
