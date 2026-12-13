import { useState } from 'react'
import { X } from 'lucide-react'

import { useI18n } from '../../lib/i18n'
import { useFeatureStatus } from '../../lib/queries'
import { useSession } from '../../lib/session'
import { loginStart, widgetAuditPost } from '../../lib/api'
import { Button } from '../ui/button'
import { Card, CardContent } from '../ui/card'

interface BrowserLoginProps {
  /** 'wall' = the login block on protected screens; 'cta' = compact prompt on
   *  catalog screens. Both render the same Telegram sign-in button. */
  variant?: 'wall' | 'cta'
  /** When provided (e.g. replacing a purchase sheet), shows a close button
   *  and dismisses back to the previous view. */
  onClose?: () => void
}

/**
 * Browser-mode login wall: a plain "Sign in with Telegram" button that
 * starts the OIDC redirect flow (Authorization Code + PKCE, SAME TAB).
 *
 * Click → POST /api/widget_login {action:'start'} → {auth_url} → the whole
 * tab navigates to oauth.telegram.org. Telegram redirects back to
 * /api/widget_callback.php, which exchanges the code server-side, parks
 * the issued bearer behind a one-time bridge id, and lands the browser on
 * /app/?oidc_bridge=<id>; the session layer (lib/session.tsx) exchanges it
 * on boot. This replaces the telegram-login.js popup + postMessage
 * hand-back, which never delivered the callback in real Chrome when the
 * user returned/closed the popup manually.
 *
 * When the server reports the feature disabled (or no OIDC client id), the
 * t.me fallback link renders instead.
 */
export function BrowserLogin({ variant = 'wall', onClose }: BrowserLoginProps) {
  const { t } = useI18n()
  const session = useSession()
  /** True while the start request is in flight (before navigation). */
  const [starting, setStarting] = useState(false)
  /** Last start failure (network/403/429 before navigation). The button
   *  stays rendered, so clicking it again is the retry. */
  const [startFailed, setStartFailed] = useState(false)
  /** Field diagnostic line (v1.10.3 lineage): shows the latest flow
   *  outcome verbatim so a silent failure stays visible on any device. */
  const [debug, setDebug] = useState('')

  // feature_status is public (guest-allowed) in browser mode, so this works
  // before login.
  const features = useFeatureStatus(true)
  const enabled = features.data?.browser_login_enabled === true
  const botUsername = (features.data?.bot_username ?? '').trim()
  const oidcClientId = (features.data?.browser_oidc_client_id ?? '').trim()
  const showSignIn = enabled && oidcClientId !== ''
  // The "could not start" note only applies when the feature was expected
  // (on) but the admin has not configured the OIDC client id yet. A master
  // toggle off just shows the t.me fallback.
  const showBrokenNote = enabled && oidcClientId === ''

  const handleSignIn = async () => {
    if (starting) return
    setStarting(true)
    setStartFailed(false)
    setDebug('')
    session.clearAuthError()
    widgetAuditPost('click', `client_id=${oidcClientId}`)
    try {
      const authUrl = await loginStart()
      // loginStart() already allowlists https: + oauth.telegram.org; re-check
      // at the sink so a navigation can never happen to an unvalidated URL.
      let parsed: URL | null = null
      try {
        parsed = new URL(authUrl)
      } catch {
        parsed = null
      }
      if (!parsed || parsed.protocol !== 'https:' || parsed.host !== 'oauth.telegram.org') {
        widgetAuditPost('error', 'auth_url invalid')
        throw new Error('Invalid authorization URL from the server.')
      }
      widgetAuditPost('callback', 'redirecting to oauth.telegram.org')
      window.location.href = authUrl
    } catch (err) {
      setStarting(false)
      setStartFailed(true)
      const message = err instanceof Error ? err.message : String(err)
      // F4: the user-facing prefix is localized; the detail (server/err text)
      // stays verbatim diagnostics inside this dir=ltr strip.
      setDebug(`${t('auth.signInStartFailed')} ${message}`)
      widgetAuditPost('fetch', `login start failed: ${message}`)
    }
  }

  const callbackFailed = session.authError !== null
  const authFailed = startFailed || callbackFailed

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
        {showSignIn ? (
          <>
            <div className="mt-3 min-h-11">
              <Button
                className="h-11 w-full"
                data-testid="browser-login-button"
                disabled={starting}
                onClick={() => void handleSignIn()}
              >
                {t('auth.browserLoginTitle')}
              </Button>
            </div>
            {callbackFailed ? (
              <p
                className="mt-1.5 rounded-lg border border-muted/30 bg-muted/20 p-2 text-[11px] leading-5 text-muted-foreground"
                dir="ltr"
                data-testid="browser-login-debug"
              >
                {`${t('auth.failed')} (${session.authError}). ${t('auth.retry')}`}
              </p>
            ) : debug ? (
              <p
                className="mt-1.5 rounded-lg border border-muted/30 bg-muted/20 p-2 text-[11px] leading-5 text-muted-foreground"
                dir="ltr"
                data-testid="browser-login-debug"
              >
                {debug}
              </p>
            ) : null}
            {authFailed ? (
              <p
                className="mt-1.5 text-[11px] leading-5 text-destructive"
                role="alert"
                data-testid="browser-auth-error"
              >
                {t('auth.failed')} {t('auth.retry')}
              </p>
            ) : null}
          </>
        ) : (
          <div className="mt-3 space-y-1.5">
            {showBrokenNote ? (
              <p className="text-[11px] leading-5 text-muted-foreground">{t('auth.oidcNotConfigured')}</p>
            ) : null}
            {/^[A-Za-z0-9_]{5,32}$/.test(botUsername) ? (
              <a
                className="inline-flex items-center gap-1.5 text-xs font-medium text-primary underline-offset-2 hover:underline"
                href={`https://t.me/${botUsername}`}
                target="_blank"
                rel="noopener noreferrer"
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
