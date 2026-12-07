import { useState } from 'react'

import { useI18n } from '../../lib/i18n'
import { Button } from '../ui/button'
import { Label, Textarea } from '../ui/input'
import { Sheet } from '../ui/sheet'

interface ReportSheetProps {
  username: string
  productName: string
  pending: boolean
  onClose: () => void
  onSubmit: (text: string) => void
}

/**
 * Issue report. The service context (username + product/panel label) is shown
 * above the message and prepended to the submitted text, so support always
 * knows which service the report is about.
 */
export function ReportSheet({
  username,
  productName,
  pending,
  onClose,
  onSubmit,
}: ReportSheetProps) {
  const { t } = useI18n()
  const [text, setText] = useState('')
  const canSend = text.trim().length > 0 && !pending

  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!pending}
      title={t('service.reportTitle')}
      description={t('service.reportDesc')}
      footer={
        <div className="flex gap-2">
          <Button variant="outline" className="flex-1" onClick={onClose} disabled={pending}>
            {t('common.cancel')}
          </Button>
          <Button className="flex-1" onClick={() => onSubmit(text)} disabled={!canSend}>
            {t('service.reportSend')}
          </Button>
        </div>
      }
    >
      <div className="space-y-3">
        <div className="space-y-1 rounded-xl border border-border bg-background p-3 text-xs">
          <div className="flex items-center justify-between gap-2">
            <span className="text-muted-foreground">{t('service.username')}</span>
            <bdi dir="ltr" className="truncate font-mono font-medium">
              {username}
            </bdi>
          </div>
          {productName ? (
            <div className="flex items-center justify-between gap-2">
              <span className="text-muted-foreground">{t('service.product')}</span>
              <span className="min-w-0 truncate font-medium">{productName}</span>
            </div>
          ) : null}
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="report-text">{t('service.reportTitle')}</Label>
          <Textarea
            id="report-text"
            value={text}
            onChange={(event) => setText(event.target.value)}
            placeholder={t('service.reportPlaceholder')}
            maxLength={2000}
            autoFocus
          />
        </div>
      </div>
    </Sheet>
  )
}
