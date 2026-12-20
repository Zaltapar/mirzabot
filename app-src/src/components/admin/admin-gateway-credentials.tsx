import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { toast } from 'sonner'

import {
  GATEWAY_CREDENTIAL_FIELDS,
  GATEWAY_CREDENTIAL_MAX,
  adminGatewayCredentialsSet,
  type GatewayCredentialField,
  type GatewayName,
} from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { queryKeys, useAdminGatewayCredentials } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { ErrorState, ListSkeleton } from '../ui/state'

const GATEWAY_ORDER: GatewayName[] = ['variza']

export function AdminGatewayCredentials() {
  return (
    <div className="space-y-4" data-testid="admin-gateway-credentials">
      {GATEWAY_ORDER.map((gateway) => (
        <GatewayCredentialsCard key={gateway} gateway={gateway} />
      ))}
    </div>
  )
}

function GatewayCredentialsCard({ gateway }: { gateway: GatewayName }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const credentials = useAdminGatewayCredentials(gateway)
  const fields = GATEWAY_CREDENTIAL_FIELDS[gateway]
  const [values, setValues] = useState<Partial<Record<GatewayCredentialField, string>>>({})
  const [clears, setClears] = useState<Partial<Record<GatewayCredentialField, boolean>>>({})
  const [error, setError] = useState('')

  const hasChanges = fields.some((field) => clears[field] || (values[field] ?? '').trim() !== '')
  const save = useMutation({
    mutationFn: () => adminGatewayCredentialsSet(gateway, values, clears),
    onSuccess: (result) => {
      queryClient.setQueryData(queryKeys.adminGatewayCredentials(gateway), result)
      setValues({})
      setClears({})
      setError('')
      haptic.notification('success')
      toast.success(t('admin.gatewayCredentialsSaved'))
    },
    onError: (err) => {
      const message = apiErrorMessage(err, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  return (
    <section className="space-y-3 rounded-lg border border-border p-3">
      <div>
        <h3 className="text-sm font-semibold">{t('admin.gatewayCredentialsTitle')}</h3>
        <p className="text-xs text-muted-foreground">
          {t('admin.gateway.variza')} · {t('admin.gatewayCredentialsDesc')}
        </p>
      </div>
      {credentials.isPending ? (
        <ListSkeleton rows={2} />
      ) : credentials.isError ? (
        <ErrorState
          title={t('errors.title')}
          message={apiErrorMessage(credentials.error, t)}
          retryLabel={t('common.retry')}
          onRetry={() => void credentials.refetch()}
        />
      ) : (
        <div className="space-y-3">
          {fields.map((field) => (
            <div key={field} className="space-y-1">
              <Label>{t(`admin.gatewayField.${field}` as TranslationKey)}</Label>
              <p
                data-testid={`admin-gateway-credential-hint-${field}`}
                className="text-xs text-muted-foreground"
              >
                {credentials.data?.fields[field]?.configured ? (
                  <>
                    {t('admin.credentialsConfigured')}{' '}
                    <span dir="ltr" className="font-mono">
                      {credentials.data.fields[field].hint}
                    </span>
                  </>
                ) : (
                  <span>{t('admin.credentialsNotConfigured')}</span>
                )}
              </p>
              <Input
                type="password"
                autoComplete="new-password"
                maxLength={GATEWAY_CREDENTIAL_MAX}
                data-testid={`admin-gateway-credential-input-${field}`}
                value={values[field] ?? ''}
                disabled={clears[field]}
                placeholder={t('admin.credentialsKeepHint')}
                onChange={(event) => setValues((previous) => ({ ...previous, [field]: event.target.value }))}
              />
              <label className="flex items-center gap-2 text-xs">
                <input
                  type="checkbox"
                  data-testid={`admin-gateway-credential-clear-${field}`}
                  checked={clears[field] ?? false}
                  onChange={(event) => setClears((previous) => ({ ...previous, [field]: event.target.checked }))}
                />
                {t('admin.credentialsClear')}
              </label>
            </div>
          ))}
          <Button
            data-testid="admin-gateway-credentials-save"
            disabled={save.isPending || !hasChanges}
            onClick={() => save.mutate()}
          >
            {save.isPending ? t('admin.credentialsSaving') : t('admin.credentialsSave')}
          </Button>
          {error !== '' ? (
            <p data-testid="admin-gateway-credentials-error" className="text-sm text-red-600">
              {error}
            </p>
          ) : null}
        </div>
      )}
    </section>
  )
}
