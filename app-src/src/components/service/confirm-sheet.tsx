import { AlertTriangle } from 'lucide-react'

import { useI18n } from '../../lib/i18n'
import { Button } from '../ui/button'
import { Sheet } from '../ui/sheet'

interface ConfirmSheetProps {
  title: string
  description: string
  confirmLabel: string
  pending?: boolean
  destructive?: boolean
  onConfirm: () => void
  onClose: () => void
}

/** Explicit confirmation for destructive service actions. */
export function ConfirmSheet({
  title,
  description,
  confirmLabel,
  pending = false,
  destructive = false,
  onConfirm,
  onClose,
}: ConfirmSheetProps) {
  const { t } = useI18n()
  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!pending}
      title={title}
      footer={
        <div className="flex gap-2">
          <Button variant="outline" className="flex-1" onClick={onClose} disabled={pending}>
            {t('common.cancel')}
          </Button>
          <Button
            variant={destructive ? 'destructive' : 'primary'}
            className="flex-1"
            onClick={onConfirm}
            disabled={pending}
          >
            {confirmLabel}
          </Button>
        </div>
      }
    >
      <div className="flex items-start gap-2 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-xs leading-6 text-destructive">
        <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
        <p>{description}</p>
      </div>
    </Sheet>
  )
}
