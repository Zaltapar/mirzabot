import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Globe } from 'lucide-react'
import { useEffect, useState } from 'react'
import { toast } from 'sonner'

import { adminAdvancedSettingsSet } from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n } from '../../lib/i18n'
import { queryKeys, useAdminAdvancedSettings } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'
import { Switch } from '../ui/switch'

/**
 * Browser-login and OIDC settings card. The stored client secret is never
 * shown: the server returns only a configured flag and a masked hint, and the
 * save sends only fields changed since the last server value - a typed secret
 * or an explicit clear, never the mask.
 */
export function AdminBrowserLoginSettings() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const settings = useAdminAdvancedSettings(true)
  const browser = settings.data?.browser

  const [enabled, setEnabled] = useState(false)
  const [username, setUsername] = useState('')
  const [clientId, setClientId] = useState('')
  const [secret, setSecret] = useState('')
  const [clearSecret, setClearSecret] = useState(false)
  const [saveError, setSaveError] = useState('')

  // Seed from primitives so a background refetch with unchanged server values
  // never overwrites edits in progress (same pattern as the card settings).
  const serverEnabled = browser?.enabled
  const serverUsername = browser?.bot_username
  const serverClientId = browser?.oidc_client_id
  useEffect(() => {
    if (
      serverEnabled === undefined ||
      serverUsername === undefined ||
      serverClientId === undefined
    ) {
      return
    }
    setEnabled(serverEnabled)
    setUsername(serverUsername)
    setClientId(serverClientId)
  }, [serverEnabled, serverUsername, serverClientId])

  const save = useMutation({
    mutationFn: (fields: Record<string, string | number | boolean>) =>
      adminAdvancedSettingsSet('browser', fields),
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.advancedSaved'))
      setSaveError('')
      setSecret('')
      setClearSecret(false)
      void queryClient.invalidateQueries({ queryKey: queryKeys.adminAdvancedSettings })
    },
    onError: (error) => {
      const message = apiErrorMessage(error, t)
      setSaveError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const submit = () => {
    if (!browser) return
    const fields: Record<string, string | number | boolean> = {}
    if (enabled !== browser.enabled) fields.enabled = enabled
    const cleanUsername = username.trim().replace(/^@/, '')
    if (cleanUsername !== browser.bot_username) fields.bot_username = cleanUsername
    const cleanClientId = clientId.trim()
    if (cleanClientId !== browser.oidc_client_id) fields.oidc_client_id = cleanClientId
    if (clearSecret) {
      // Clear wins over anything typed in the secret field: send the clear
      // flag only, never an empty secret value.
      if (browser.oidc_client_secret.configured) fields.clear_oidc_client_secret = true
    } else if (secret.trim()) {
      fields.oidc_client_secret = secret.trim()
    }
    if (Object.keys(fields).length === 0) return
    setSaveError('')
    save.mutate(fields)
  }

  return (
    <section className="space-y-3" data-testid="admin-browser-login-settings">
      <h2 className="flex items-center gap-1.5 text-sm font-semibold">
        <Globe className="size-4 text-brand" aria-hidden />
        {t('admin.browserLoginTitle')}
        <HelpMark
          label={t('help.settings.browserLogin.title')}
          title={t('help.settings.browserLogin.title')}
        >
          {t('help.settings.browserLogin.body')}
        </HelpMark>
      </h2>

      {settings.isPending ? (
        <ListSkeleton rows={3} />
      ) : settings.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(settings.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void settings.refetch()}
        />
      ) : browser ? (
        <div className="space-y-3 rounded-2xl border border-border bg-card p-3 shadow-sm">
          <div className="flex items-center justify-between gap-3">
            <span className="min-w-0 flex-1 text-xs">{t('admin.browserLoginEnabled')}</span>
            <Switch
              checked={enabled}
              onCheckedChange={(next) => {
                haptic.selection()
                setSaveError('')
                setEnabled(next)
              }}
              label={t('admin.browserLoginEnabled')}
            />
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-browser-login-username">
              {t('admin.browserLoginUsername')}
            </Label>
            <Input
              id="admin-browser-login-username"
              dir="ltr"
              autoComplete="off"
              value={username}
              onChange={(event) => {
                setUsername(event.target.value)
                setSaveError('')
              }}
            />
            <p className="text-[11px] text-muted-foreground">
              {t('admin.browserLoginUsernameHint')}
            </p>
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-browser-oidc-client-id">{t('admin.oidcClientId')}</Label>
            <Input
              id="admin-browser-oidc-client-id"
              dir="ltr"
              autoComplete="off"
              value={clientId}
              onChange={(event) => {
                setClientId(event.target.value)
                setSaveError('')
              }}
            />
          </div>

          <div className="space-y-1">
            <Label htmlFor="admin-browser-oidc-client-secret">
              {t('admin.oidcClientSecret')}
            </Label>
            <Input
              id="admin-browser-oidc-client-secret"
              type="password"
              dir="ltr"
              autoComplete="new-password"
              disabled={clearSecret}
              value={secret}
              onChange={(event) => {
                setSecret(event.target.value)
                setSaveError('')
              }}
            />
            <p className="text-[11px] text-muted-foreground">
              {t('admin.oidcClientSecretHint')}
              {browser.oidc_client_secret.configured ? (
                <>
                  {' '}
                  <bdi dir="ltr" className="font-mono">
                    {browser.oidc_client_secret.hint}
                  </bdi>
                </>
              ) : null}
            </p>
            <div className="flex items-center gap-2">
              <input
                id="admin-browser-oidc-secret-clear"
                type="checkbox"
                className="size-4 accent-primary"
                checked={clearSecret}
                onChange={(event) => {
                  setClearSecret(event.target.checked)
                  setSaveError('')
                }}
              />
              <Label htmlFor="admin-browser-oidc-secret-clear">
                {t('admin.oidcSecretClear')}
              </Label>
            </div>
          </div>

          {saveError ? (
            <p role="alert" className="text-[11px] text-destructive">
              {saveError}
            </p>
          ) : null}

          <Button
            size="sm"
            data-testid="admin-browser-login-save"
            disabled={save.isPending}
            onClick={submit}
          >
            {save.isPending ? t('common.loading') : t('admin.advancedSave')}
          </Button>
        </div>
      ) : null}
    </section>
  )
}
