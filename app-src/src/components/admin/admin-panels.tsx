import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Server } from 'lucide-react'
import { useState } from 'react'
import { toast } from 'sonner'

import {
  adminPanelCredentialsSet,
  adminPanelUsernameMethodSet,
  PANEL_CREDENTIAL_FIELDS,
  type PanelCredentialField,
} from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { queryKeys, useAdminPanelCredentials, useAdminPanels } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

/**
 * Panels tab: panel rows with a per-row username method editor and a
 * write-only credential editor. Mirrors the bot's panel keyboard: the method
 * catalog and the subset that needs a namecustom prefix both come from the
 * server, and mirza_agent panels never show the method editor. Credential
 * values never reach the UI - the editor only shows masked hints and every
 * input starts empty.
 */
export function AdminPanels() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const panels = useAdminPanels(true)
  const methods = panels.data?.methods ?? []
  const namecustomMethods = panels.data?.namecustom_methods ?? []
  const rows = panels.data?.items ?? []
  const [editing, setEditing] = useState<string | null>(null)
  const [credentialsFor, setCredentialsFor] = useState<string | null>(null)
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
                  <div className="flex shrink-0 flex-col items-end gap-1.5">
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
                    <Button
                      variant="outline"
                      size="sm"
                      data-testid="admin-panel-credentials-open"
                      onClick={() => {
                        haptic.selection()
                        setCredentialsFor(credentialsFor === panel.name ? null : panel.name)
                      }}
                    >
                      {t('admin.credentialsManage')}
                    </Button>
                  </div>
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

                {credentialsFor === panel.name ? (
                  <PanelCredentialsEditor panelName={panel.name} />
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

const EMPTY_CREDENTIAL_VALUES: Record<PanelCredentialField, string> = {
  url_panel: '',
  username_panel: '',
  password_panel: '',
  secret_code: '',
}

const EMPTY_CREDENTIAL_CLEARS: Record<PanelCredentialField, boolean> = {
  url_panel: false,
  username_panel: false,
  password_panel: false,
  secret_code: false,
}

/**
 * Write-only credential editor for one panel. The read returns masked hints
 * only, so the inputs are never prefilled: a value typed here replaces the
 * stored one, an empty value keeps it, and a ticked clear wins over any value.
 */
function PanelCredentialsEditor({ panelName }: { panelName: string }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const credentials = useAdminPanelCredentials(panelName)
  const [values, setValues] = useState<Record<PanelCredentialField, string>>({
    ...EMPTY_CREDENTIAL_VALUES,
  })
  const [clears, setClears] = useState<Record<PanelCredentialField, boolean>>({
    ...EMPTY_CREDENTIAL_CLEARS,
  })
  const [error, setError] = useState('')

  const hasChanges = PANEL_CREDENTIAL_FIELDS.some(
    (field) => clears[field] || values[field].trim() !== '',
  )

  const save = useMutation({
    mutationFn: () => adminPanelCredentialsSet(panelName, values, clears),
    onSuccess: (result) => {
      queryClient.setQueryData(queryKeys.adminPanelCredentials(panelName), result)
      setValues({ ...EMPTY_CREDENTIAL_VALUES })
      setClears({ ...EMPTY_CREDENTIAL_CLEARS })
      setError('')
      haptic.notification('success')
      toast.success(t('admin.credentialsSaved'))
    },
    onError: (err) => {
      const message = apiErrorMessage(err, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  if (credentials.isPending) {
    return <ListSkeleton rows={4} />
  }
  if (credentials.isError) {
    return (
      <ErrorState
        title={t('errors.title')}
        message={apiErrorMessage(credentials.error, t)}
        retryLabel={t('common.retry')}
        onRetry={() => void credentials.refetch()}
      />
    )
  }

  return (
    <div data-testid="admin-panel-credentials" className="space-y-2 border-t border-border pt-2">
      <div className="space-y-0.5">
        <p className="text-xs font-semibold">{t('admin.credentialsTitle')}</p>
        <p className="text-[11px] text-muted-foreground">{t('admin.credentialsDesc')}</p>
      </div>
      {PANEL_CREDENTIAL_FIELDS.map((field) => {
        const info = credentials.data.fields[field]
        return (
          <div key={field} className="space-y-1">
            <Label htmlFor={`admin-panel-credential-input-${field}`}>
              {t(`admin.credentialField.${field}` as TranslationKey)}
            </Label>
            <p
              data-testid={`admin-panel-credential-hint-${field}`}
              className="text-[11px] text-muted-foreground"
            >
              {info.configured ? (
                <>
                  {t('admin.credentialsConfigured')}{' '}
                  <span dir="ltr" className="font-mono">
                    {info.hint}
                  </span>
                </>
              ) : (
                <span dir="ltr" className="font-mono">
                  {t('admin.credentialsNotConfigured')}
                </span>
              )}
            </p>
            <Input
              id={`admin-panel-credential-input-${field}`}
              type="password"
              autoComplete="new-password"
              dir="ltr"
              data-testid={`admin-panel-credential-input-${field}`}
              value={values[field]}
              disabled={clears[field]}
              placeholder={t('admin.credentialsKeepHint')}
              onChange={(event) => {
                const value = event.target.value
                setValues((current) => ({ ...current, [field]: value }))
                setError('')
              }}
            />
            <label className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
              <input
                type="checkbox"
                className="size-3.5 rounded border-input"
                data-testid={`admin-panel-credential-clear-${field}`}
                checked={clears[field]}
                onChange={(event) => {
                  const checked = event.target.checked
                  setClears((current) => ({ ...current, [field]: checked }))
                  setError('')
                }}
              />
              {t('admin.credentialsClear')}
            </label>
          </div>
        )
      })}
      <Button
        className="w-full"
        data-testid="admin-panel-credentials-save"
        disabled={save.isPending || !hasChanges}
        onClick={() => save.mutate()}
      >
        {save.isPending ? t('admin.credentialsSaving') : t('admin.credentialsSave')}
      </Button>
      {error !== '' ? (
        <p data-testid="admin-panel-credentials-error" className="text-sm text-red-600">
          {error}
        </p>
      ) : null}
    </div>
  )
}
