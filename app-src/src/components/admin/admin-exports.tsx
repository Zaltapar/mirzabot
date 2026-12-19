import { useMutation } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { EXPORT_KINDS, adminExportCreate } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { clearIdempotencyKey, persistentIdempotencyKey } from '../../lib/idempotency'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { Label } from '../ui/input'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/**
 * System tab: sends one export workbook of the chosen kind to the admin's
 * Telegram chat. The server delivers the file, so the UI only ever shows the
 * kind and row count - never file bytes, a filename, a path or a chat id.
 * One idempotency key is persisted per kind so a retry after a failed attempt
 * replays the same request, and it is cleared only once the export succeeds.
 */
export function AdminExports() {
  const { t } = useI18n()
  const [kind, setKind] = useState<(typeof EXPORT_KINDS)[number]>('payments')
  const [sent, setSent] = useState<{ kind: string; rows: number } | null>(null)
  const [error, setError] = useState('')

  const trigger = useMutation({
    mutationFn: (exportKind: string) =>
      adminExportCreate(exportKind, persistentIdempotencyKey('admin-export', exportKind)),
    onSuccess: (result, exportKind) => {
      clearIdempotencyKey('admin-export', exportKind)
      setSent({ kind: result.kind, rows: result.rows })
      setError('')
      haptic.notification('success')
      toast.success(t('admin.exportSent'))
    },
    onError: (mutationError) => {
      const message = apiErrorMessage(mutationError, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  return (
    <section className="space-y-3" data-testid="admin-exports">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Download className="size-4 text-brand" aria-hidden />
        {t('admin.exportsTitle')}
      </h2>
      <p className="text-xs text-muted-foreground">{t('admin.exportsDesc')}</p>

      <div className="space-y-1">
        <Label htmlFor="admin-export-kind">{t('admin.exportKindLabel')}</Label>
        <select
          id="admin-export-kind"
          className={SELECT_CLASS}
          data-testid="admin-export-kind"
          value={kind}
          onChange={(event) => {
            setKind(event.target.value as (typeof EXPORT_KINDS)[number])
            setError('')
          }}
        >
          {EXPORT_KINDS.map((key) => (
            <option key={key} value={key}>
              {t(`admin.exportKind.${key}` as TranslationKey)}
            </option>
          ))}
        </select>
      </div>

      <Button
        data-testid="admin-export-trigger"
        disabled={trigger.isPending}
        onClick={() => trigger.mutate(kind)}
      >
        <Download className="size-4" aria-hidden />
        {trigger.isPending ? t('admin.exportSending') : t('admin.exportTrigger')}
      </Button>

      {sent !== null ? (
        <p data-testid="admin-export-result" className="text-xs text-muted-foreground">
          {t('admin.exportSent')} · {sent.kind} · {sent.rows}
        </p>
      ) : null}

      {error !== '' ? (
        <p data-testid="admin-export-error" className="text-sm text-red-600">
          {error}
        </p>
      ) : null}
    </section>
  )
}
