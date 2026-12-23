import { useMutation } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import { useState } from 'react'

import { Page } from '../components/layout/page'
import { SessionNotice } from '../components/layout/session-notice'
import { Button } from '../components/ui/button'
import { Card, CardContent } from '../components/ui/card'
import { Input, Label } from '../components/ui/input'
import { ErrorState } from '../components/ui/state'
import { importSubmit } from '../lib/account-actions'
import { ApiError } from '../lib/api'
import { apiErrorMessage } from '../lib/error-message'
import { useI18n, type TFunction } from '../lib/i18n'
import { useImportOptions } from '../lib/queries'
import { useSession } from '../lib/session'

type ImportMode = 'username' | 'url'

/** Maps import_submit failures to the user-facing dictionary strings. */
function importErrorText(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    switch (error.message) {
      case 'feature_disabled': return t('account.importFeatureOff')
      case 'panel_invalid': return t('account.importPanelInvalid')
      case 'invalid_username': return t('account.importInvalidUsername')
      case 'invalid_url': return t('account.importInvalidUrl')
      case 'import_pending': return t('account.importPending')
      case 'user_not_found': return t('account.importUserNotFound')
      case 'import_threshold': {
        const detail = (error.payload as { obj?: { traffic_gb?: number | null; days?: number | null; min_traffic_gb?: number; min_days?: number } })?.obj ?? {}
        const bits: string[] = []
        if (detail.min_traffic_gb && detail.traffic_gb != null && detail.traffic_gb < detail.min_traffic_gb) {
          bits.push(t('account.importLowTraffic', { traffic: String(detail.traffic_gb), min: String(detail.min_traffic_gb) }))
        }
        if (detail.min_days && detail.days != null && detail.days < detail.min_days) {
          bits.push(t('account.importLowDays', { days: String(detail.days), min: String(detail.min_days) }))
        }
        return t('account.importThreshold', { why: bits.join(' • ') })
      }
      default: return apiErrorMessage(error, t)
    }
  }
  return apiErrorMessage(error, t)
}

/**
 * Register an existing subscription bought outside the bot. The import panel
 * and the enabled flag come from import_options; a submission is queued for
 * administrator approval and never added directly.
 */
export function ImportScreen() {
  const { t } = useI18n()
  const session = useSession()
  const ready = session.status === 'ready'
  const options = useImportOptions(ready)
  const panels = options.data?.panels ?? []
  const [mode, setMode] = useState<ImportMode>('username')
  const [panel, setPanel] = useState('')
  const [value, setValue] = useState('')
  const [feedback, setFeedback] = useState<{ ok: boolean; text: string } | null>(null)

  const selectedPanel = panels.includes(panel) ? panel : panels[0] || ''

  const submit = useMutation({
    mutationFn: () =>
      importSubmit({
        mode,
        panel_name: selectedPanel,
        ...(mode === 'username' ? { username: value.trim() } : { sub_url: value.trim() }),
      }),
    onSuccess: () => {
      setFeedback({ ok: true, text: t('account.importSubmitted') })
      setValue('')
    },
    onError: (error) => {
      setFeedback({ ok: false, text: importErrorText(error, t) })
    },
  })

  if (!ready) {
    return (
      <Page title={t('account.importTitle')} subtitle={t('account.importDesc')}>
        <SessionNotice rows={1} icon={Download} />
      </Page>
    )
  }

  return (
    <Page title={t('account.importTitle')} subtitle={t('account.importDesc')}>
      <Card data-testid="import-sub">
        {options.isError ? (
          <CardContent>
            <ErrorState
              title={t('errors.title')}
              message={apiErrorMessage(options.error, t)}
              retryLabel={t('common.retry')}
              onRetry={() => void options.refetch()}
            />
          </CardContent>
        ) : options.data === undefined ? null : options.data.enabled === false ? (
          <CardContent>
            <p className="text-[11px] leading-5 text-muted-foreground">
              {t('account.importFeatureOff')}
            </p>
          </CardContent>
        ) : (
          <CardContent className="space-y-3">
            <div className="space-y-1">
              <Label htmlFor="import-panel">{t('account.importPanel')}</Label>
              <select
                id="import-panel"
                value={selectedPanel}
                onChange={(event) => setPanel(event.target.value)}
                className="min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              >
                {panels.map((name) => (
                  <option key={name} value={name}>
                    {name}
                  </option>
                ))}
              </select>
              {panels.length === 0 ? (
                <p className="text-[11px] leading-5 text-muted-foreground">
                  {t('account.importNoPanel')}
                </p>
              ) : null}
            </div>

            <div className="flex gap-2">
              <Button
                data-testid="import-mode-username"
                variant={mode === 'username' ? 'primary' : 'outline'}
                size="sm"
                aria-pressed={mode === 'username'}
                onClick={() => {
                  setMode('username')
                  setValue('')
                  setFeedback(null)
                }}
              >
                {t('account.importModeUsername')}
              </Button>
              <Button
                data-testid="import-mode-url"
                variant={mode === 'url' ? 'primary' : 'outline'}
                size="sm"
                aria-pressed={mode === 'url'}
                onClick={() => {
                  setMode('url')
                  setValue('')
                  setFeedback(null)
                }}
              >
                {t('account.importModeUrl')}
              </Button>
            </div>

            <div className="space-y-1">
              <Label htmlFor={mode === 'username' ? 'import-username' : 'import-url'}>
                {mode === 'username' ? t('account.importUsername') : t('account.importUrl')}
              </Label>
              {mode === 'username' ? (
                <Input
                  id="import-username"
                  dir="ltr"
                  autoComplete="off"
                  value={value}
                  onChange={(event) => setValue(event.target.value)}
                  placeholder={t('account.importUsername')}
                />
              ) : (
                <Input
                  id="import-url"
                  dir="ltr"
                  autoComplete="off"
                  inputMode="url"
                  value={value}
                  onChange={(event) => setValue(event.target.value)}
                  placeholder={t('account.importUrl')}
                />
              )}
            </div>

            <Button
              data-testid="import-submit"
              className="w-full"
              disabled={submit.isPending || value.trim() === '' || panels.length === 0}
              onClick={() => submit.mutate()}
            >
              {t('account.importSubmit')}
            </Button>

            {feedback ? (
              <p
                role={feedback.ok ? 'status' : 'alert'}
                className={
                  feedback.ok
                    ? 'text-[11px] leading-5 text-muted-foreground'
                    : 'text-[11px] leading-5 text-destructive'
                }
              >
                {feedback.text}
              </p>
            ) : null}
          </CardContent>
        )}
      </Card>
    </Page>
  )
}
