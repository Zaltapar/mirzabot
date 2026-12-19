import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Server } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import { adminPanelUsernameMethodSet } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { useAdminPanels } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/**
 * Panels tab: non-secret panel rows with a per-row username method editor.
 * Mirrors the bot's panel keyboard: the method catalog and the subset that
 * needs a namecustom prefix both come from the server, and mirza_agent panels
 * never show the editor. Credentials are never part of the DTO or the UI.
 */
export function AdminPanels() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const panels = useAdminPanels(true)
  const methods = panels.data?.methods ?? []
  const namecustomMethods = panels.data?.namecustom_methods ?? []
  const rows = panels.data?.items ?? []
  const [editing, setEditing] = useState<string | null>(null)
  const [methodKey, setMethodKey] = useState('')
  const [namecustom, setNamecustom] = useState('')
  const [error, setError] = useState('')

  const savePanel = useMutation({
    mutationFn: (v: { panel: string; method: string; namecustom: string }) =>
      adminPanelUsernameMethodSet(v.panel, v.method, v.namecustom),
    onSuccess: () => {
      setEditing(null)
      setError('')
      haptic.notification('success')
      toast.success(t('admin.panelMethodSaved'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  return (
    <section className="space-y-3" data-testid="admin-panels">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Server className="size-4 text-brand" aria-hidden />
        {t('admin.panelsTitle')}
      </h2>
      <p className="text-xs text-muted-foreground">{t('admin.panelsDesc')}</p>

      {panels.isPending ? (
        <ListSkeleton rows={4} />
      ) : panels.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(panels.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void panels.refetch()}
        />
      ) : rows.length === 0 ? (
        <EmptyState icon={Server} title={t('admin.panelsEmpty')} />
      ) : (
        <ul className="space-y-2">
          {rows.map((panel) => {
            const isEditing = editing === panel.name && panel.type !== 'mirza_agent'
            const needsNamecustom = namecustomMethods.includes(methodKey)
            return (
              <li
                key={panel.name}
                data-testid="admin-panel-row"
                className="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-sm"
              >
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0 flex-1">
                    <p dir="ltr" className="truncate text-start font-mono text-sm font-semibold">
                      {panel.name}
                    </p>
                    <div className="mt-1 flex flex-wrap items-center gap-1.5">
                      <Badge variant="muted">
                        {t('admin.panelType')}: {panel.type}
                      </Badge>
                      <Badge variant="muted">
                        {t('admin.panelStatus')}: {panel.status}
                      </Badge>
                      <Badge variant="muted">
                        {t('admin.panelAgent')}: {panel.agent}
                      </Badge>
                    </div>
                    <p className="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-muted-foreground">
                      <span>
                        {t(`admin.usernameMethod.${panel.method_username}` as TranslationKey)}
                      </span>
                      {panel.namecustom ? (
                        <span dir="ltr" className="font-mono">
                          {panel.namecustom}
                        </span>
                      ) : null}
                    </p>
                  </div>
                  <Button
                    variant="outline"
                    size="sm"
                    data-testid="admin-panel-edit"
                    onClick={() => {
                      haptic.selection()
                      setEditing(panel.name)
                      setMethodKey(panel.method_username)
                      setNamecustom(panel.namecustom)
                      setError('')
                    }}
                  >
                    {t('common.change')}
                  </Button>
                </div>

                {isEditing ? (
                  <div className="space-y-2 border-t border-border pt-2">
                    <div className="space-y-1">
                      <Label htmlFor="admin-panel-method-select">{t('admin.usernameMethod')}</Label>
                      <select
                        id="admin-panel-method-select"
                        className={SELECT_CLASS}
                        data-testid="admin-panel-method-select"
                        value={methodKey}
                        onChange={(event) => {
                          setMethodKey(event.target.value)
                          setError('')
                        }}
                      >
                        {methods.map((key) => (
                          <option key={key} value={key}>
                            {t(`admin.usernameMethod.${key}` as TranslationKey)}
                          </option>
                        ))}
                      </select>
                    </div>
                    {needsNamecustom ? (
                      <div className="space-y-1">
                        <Input
                          id="admin-panel-namecustom-input"
                          dir="ltr"
                          autoComplete="off"
                          aria-label={t('admin.panelNamecustomHint')}
                          data-testid="admin-panel-namecustom-input"
                          value={namecustom}
                          onChange={(event) => {
                            setNamecustom(event.target.value)
                            setError('')
                          }}
                        />
                        <p className="text-[11px] text-muted-foreground">
                          {t('admin.panelNamecustomHint')}
                        </p>
                      </div>
                    ) : null}
                    <div className="flex gap-2">
                      <Button
                        variant="outline"
                        className="flex-1"
                        data-testid="admin-panel-cancel"
                        disabled={savePanel.isPending}
                        onClick={() => {
                          setEditing(null)
                          setError('')
                        }}
                      >
                        {t('common.cancel')}
                      </Button>
                      <Button
                        className="flex-1"
                        data-testid="admin-panel-save"
                        disabled={
                          savePanel.isPending ||
                          (needsNamecustom && !/^\w{3,32}$/.test(namecustom))
                        }
                        onClick={() =>
                          savePanel.mutate({
                            panel: panel.name,
                            method: methodKey,
                            namecustom: needsNamecustom ? namecustom : '',
                          })
                        }
                      >
                        {savePanel.isPending ? t('common.loading') : t('common.save')}
                      </Button>
                    </div>
                  </div>
                ) : null}
              </li>
            )
          })}
        </ul>
      )}

      {error !== '' ? (
        <p data-testid="admin-panel-error" className="text-sm text-red-600">
          {error}
        </p>
      ) : null}
    </section>
  )
}
