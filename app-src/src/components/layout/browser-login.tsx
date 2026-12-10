import { useEffect, useRef, useState } from 'react'
import { X } from 'lucide-react'
import { useQueryClient } from '@tanstack/react-query'

import { useI18n } from '../../lib/i18n'
import { useFeatureStatus } from '../../lib/queries'
import { useSession } from '../../lib/session'
import { widgetAuditPost } from '../../lib/api'
import type { WidgetAuthResult } from '../../lib/api'
import { Button } from '../ui/button'
import { Card, CardContent } from '../ui/card'

declare global {
  interface Window {
    __zaltiOnTelegramAuth?: (auth: WidgetAuthResult) => void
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
 * Browser-mode login wall: renders the Telegram OIDC Login Widget
 * (data-client-id + data-onauth callback) when the server reports the
 * feature enabled AND an OIDC client id is configured, and a t.me
 * fallback link otherwise.
 *
 * The widget script and the `.tg-auth-button` it drives live in a
 * dedicated container and are fully removed on unmount, so the login
 * wall survives unmount/remount cycles (wallet → plans → wallet,
 * logout → login) without a stale module-level "already injected" flag.
 * The library itself does not render a button: it wires a document-level
 * click delegation to any `.tg-auth-button` and opens the login popup,
 * so this wall creates the button in the slot and styles it to fit.
 */
export function BrowserLogin({ variant = 'wall', onClose }: BrowserLoginProps) {
  const { t, lang } = useI18n()
  const session = useSession()
  const queryClient = useQueryClient()
  const containerRef = useRef<HTMLDivElement>(null)
  const [widgetBroken, setWidgetBroken] = useState(false)
  /** Last sign-in failure (widget error or widget_verify rejection). The
   *  button stays rendered, so clicking it again is the retry. */
  const [authFailed, setAuthFailed] = useState(false)
  /** Field diagnostic line (v1.10.3): shows the widget callback outcome
   *  verbatim so a silent hand-back failure is visible on any device. */
  const [widgetDebug, setWidgetDebug] = useState('')

  // feature_status is public (guest-allowed) in browser mode, so this works
  // before login.
  const features = useFeatureStatus(true)
  const enabled = features.data?.browser_login_enabled === true
  const botUsername = (features.data?.bot_username ?? '').trim()
  const oidcClientId = (features.data?.browser_oidc_client_id ?? '').trim()
  const showWidget = enabled && !widgetBroken && oidcClientId !== ''
  // The "could not be loaded" note only applies when the widget was
  // expected (feature on) but is unusable: broken script, or the admin has
  // not configured the OIDC client id yet. A master toggle off just shows
  // the t.me fallback.
  const showBrokenNote = enabled && (widgetBroken || oidcClientId === '')

  useEffect(() => {
    if (!showWidget) return
    const container = containerRef.current
    if (!container) return

    // The library never renders the button itself: it injects global CSS
    // for `.tg-auth-button` and a document-level click delegation that
    // opens the login popup. The wall owns the button element and keeps it
    // inside the card on narrow viewports (max-width 100%, 8px vertical
    // margin; the 44px height matches the library's own CSS and the
    // slot's min-h).
    const button = document.createElement('div')
    button.className = 'tg-auth-button'
    button.textContent = t('auth.browserLoginTitle')
    button.style.maxWidth = '100%'
    button.style.margin = '8px 0'
    button.style.height = '44px'

    const script = document.createElement('script')
    script.setAttribute('data-zalti-widget', '')
    script.src = 'https://telegram.org/js/telegram-login.js'
    // The OIDC shape: the client id comes from feature_status (public),
    // the callback global is owned by this wall (below), and data-lang
    // localizes the popup UI.
    script.setAttribute('data-client-id', oidcClientId)
    script.setAttribute('data-onauth', 'window.__zaltiOnTelegramAuth')
    script.setAttribute('data-request-access', 'write')
    script.setAttribute('data-lang', lang)
    script.onerror = () => {
      setWidgetBroken(true)
      setAuthFailed(false)
      widgetAuditPost('error', 'widget script onerror')
    }
    container.append(button, script)
    widgetAuditPost('boot', `client_id=${oidcClientId} lang=${lang}`)

    // v1.10.5 diagnostic: sniff raw window.message events during a login
    // attempt so we can see what Telegram's popup actually posts back (or
    // that nothing arrives at all). Records only METADATA - event type,
    // data kind, and whether it looks like an auth result - never the
    // token itself.
    const messageSniffer = (ev: MessageEvent) => {
      const origin = String(ev.origin)
      const isOauth = /oauth\.telegram\.org$|tg\.dev$/i.test(origin)
      if (!isOauth) return
      let meta = 'opaque'
      try {
        const parsed = typeof ev.data === 'string' ? JSON.parse(ev.data) : ev.data
        if (parsed && typeof parsed === 'object' && 'event' in parsed) {
          const p = parsed as Record<string, unknown>
          meta = `event=${String(p.event)} keys=${Object.keys(p).join('|')}`
        } else {
          meta = `shape=${ev.data === null ? 'null' : typeof ev.data}`
        }
      } catch {
        meta = `rawString(len=${String(ev.data).length})`
      }
      widgetAuditPost('message', `origin=${origin} ${meta}`.slice(0, 200))
    }
    window.addEventListener('message', messageSniffer)

    // The Login Widget's data-onauth target. Registered here (not at module
    // level) so it dies with this wall: no stale handler after unmount.
    // The unified app-wide prefix is `__zalti*` (with t), matching the
    // session-expired event and the `__zaltiSession` smoke bridge.
    // The callback receives {id_token, user} on success and {error} on
    // failure; only the id_token is forwarded to the server (widget_verify
    // verifies the RS256 signature, the `user` object is not trusted).
    window.__zaltiOnTelegramAuth = (auth) => {
      void (async () => {
        // Temporary field diagnostic (v1.10.3): the widget callback is the
        // only signal we currently have; surface it verbatim until the
        // login hand-back is confirmed working, then this shrinks back to
        // the authFailed flag only. The id_token prefix (first 12 chars of
        // the first two JWT segments) is safe to display - the signature is
        // what authenticates, and the server re-verifies it regardless.
        console.log('[zalti-widget-callback]', JSON.stringify(auth));
        // Server-side tracer: the callback fired, and its payload shape.
        widgetAuditPost('callback', JSON.stringify({
          keys: auth ? Object.keys(auth) : [],
          error: auth?.error !== undefined ? String(auth.error) : null,
          hasToken: typeof auth?.id_token === 'string' && auth.id_token.trim() !== '',
        }).slice(0, 200))
        if (auth?.error !== undefined || !(typeof auth?.id_token === 'string' && auth.id_token.trim() !== '')) {
          const detail = auth?.error !== undefined ? String(auth.error) : 'no id_token in callback';
          setWidgetDebug(`Login callback: ${detail}`);
          console.warn('[zalti-widget-callback] error state:', detail);
          // error -> retry state: flag the failure, the button stays the
          // retry affordance.
          setAuthFailed(true)
          return
        }
        setWidgetDebug(`Login callback: id_token received (${auth.id_token.slice(0, 12)}…)`);
        try {
          setAuthFailed(false)
          // Stay on the current route: no redirect, no ?start= payload.
          await session.loginWithTelegram(auth)
          setWidgetDebug('Login accepted - session active.')
          // Queries that answered as guest must refetch personalized now.
          void queryClient.invalidateQueries()
        } catch (err) {
          setWidgetDebug(`Login rejected: ${err instanceof Error ? err.message : String(err)}`)
          // Tracer: the fetch to widget_verify was attempted and rejected -
          // record the message + any HTTP status so the server side can be
          // correlated with the frontend outcome.
          const status = err instanceof Error && 'status' in err ? Number((err as { status?: number }).status) : 0
          widgetAuditPost('fetch', `${err instanceof Error ? err.message : String(err)}${status ? ` http=${status}` : ''}`)
          // widget_verify rejected the token (or the network failed): the
          // user stays a guest; clicking the button again retries.
          setAuthFailed(true)
        }
      })()
    }

    return () => {
      // Remove the button AND the script.
      container.replaceChildren()
      delete window.__zaltiOnTelegramAuth
      window.removeEventListener('message', messageSniffer)
      setAuthFailed(false)
      setWidgetDebug('')
    }
  }, [showWidget, oidcClientId, lang, t, session, queryClient])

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
          <>
            <div
              ref={containerRef}
              className="mt-3 min-h-11"
              data-testid="browser-widget-slot"
              onClickCapture={() => {
                // Capture-phase, non-blocking tracer: records the click
                // (and the client id the popup was opened with) without
                // interfering with the library's own document delegation.
                widgetAuditPost('click', `client_id=${oidcClientId} lang=${lang}`)
              }}
            />
            {widgetDebug ? (
              <p
                className="mt-1.5 rounded-lg border border-muted/30 bg-muted/20 p-2 text-[11px] leading-5 text-muted-foreground"
                dir="ltr"
                data-testid="browser-login-debug"
              >
                {widgetDebug}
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
