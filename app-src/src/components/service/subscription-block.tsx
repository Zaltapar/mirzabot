import { Check, Copy, ExternalLink, Smartphone } from 'lucide-react'
import { QRCodeSVG } from 'qrcode.react'
import { useRef, useState } from 'react'
import { toast } from 'sonner'

import { copyText } from '../../lib/clipboard'
import { useI18n } from '../../lib/i18n'
import { IMPORT_CLIENTS } from '../../lib/import-links'
import { safeSubscriptionLink } from '../../lib/subscription-link'
import { haptic, openLink } from '../../lib/telegram'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'

interface SubscriptionBlockProps {
  link: string
  /** True when `link` comes from the offline cache instead of the API. */
  cached?: boolean
  showQr?: boolean
}

/**
 * Subscription link + locally rendered QR + client import links. The QR is
 * always drawn by qrcode.react on-device - never by a remote QR service.
 */
export function SubscriptionBlock({ link: rawLink, cached = false, showQr = true }: SubscriptionBlockProps) {
  const { t } = useI18n()
  const [copied, setCopied] = useState(false)
  const copiedTimer = useRef<number | null>(null)

  // Panel-supplied: only http(s) links are rendered, copied or opened.
  const link = safeSubscriptionLink(rawLink)
  if (!link) {
    return <p className="text-xs leading-6 text-muted-foreground">{t('service.noSubscription')}</p>
  }

  const copy = async () => {
    const ok = await copyText(link)
    if (!ok) {
      haptic.notification('error')
      toast.error(t('service.copyFailed'))
      return
    }
    haptic.notification('success')
    toast.success(t('common.copied'))
    setCopied(true)
    if (copiedTimer.current) window.clearTimeout(copiedTimer.current)
    copiedTimer.current = window.setTimeout(() => setCopied(false), 1600)
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center gap-2 rounded-xl border border-border bg-background p-2">
        <bdi
          dir="ltr"
          title={link}
          className="min-w-0 flex-1 truncate font-mono text-[11px] leading-5"
        >
          {link}
        </bdi>
        <Button
          variant="ghost"
          size="icon"
          className="size-8 shrink-0"
          aria-label={t('service.copyLink')}
          onClick={() => void copy()}
        >
          {copied ? <Check className="size-4 text-emerald-500" aria-hidden /> : <Copy className="size-4" aria-hidden />}
        </Button>
        <Button
          variant="ghost"
          size="icon"
          className="size-8 shrink-0"
          aria-label={t('service.openLink')}
          onClick={() => {
            haptic.selection()
            openLink(link)
          }}
        >
          <ExternalLink className="size-4" aria-hidden />
        </Button>
      </div>

      {cached ? <Badge variant="muted">{t('service.cached')}</Badge> : null}

      {showQr ? (
        <div className="flex justify-center">
          <div className="rounded-2xl bg-white p-3 shadow-sm">
            <QRCodeSVG
              value={link}
              size={168}
              level="M"
              bgColor="#ffffff"
              fgColor="#0b1220"
              marginSize={1}
              title={t('service.qr')}
            />
          </div>
        </div>
      ) : null}

      <div>
        <p className="mb-1.5 text-[11px] font-medium text-muted-foreground">
          {t('service.importTo')}
        </p>
        <div className="grid grid-cols-3 gap-2 sm:grid-cols-5">
          {IMPORT_CLIENTS.map((client) => (
            <a
              key={client.id}
              href={client.build(link)}
              onClick={() => haptic.selection()}
              className="flex min-w-0 flex-col items-center gap-1 rounded-xl border border-border bg-background px-1 py-2 text-[10px] font-medium transition-colors hover:bg-muted active:opacity-70"
            >
              <Smartphone className="size-4 text-primary" aria-hidden />
              <bdi dir="ltr" className="w-full truncate text-center">
                {client.label}
              </bdi>
            </a>
          ))}
        </div>
      </div>
    </div>
  )
}
