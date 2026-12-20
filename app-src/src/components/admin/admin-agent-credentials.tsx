import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { toast } from 'sonner'

import {
  AGENT_CREDENTIAL_MAX,
  AGENT_CREDENTIAL_WRITE_FIELDS,
  adminAgentCredentialsSet,
  type AgentCredentialField,
} from '../../lib/admin-actions'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TranslationKey } from '../../lib/i18n'
import { queryKeys, useAdminAgentCredentials } from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import { Button } from '../ui/button'
import { Input, Label } from '../ui/input'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

export function AdminAgentCredentials() {
  const { t } = useI18n()
  const credentials = useAdminAgentCredentials()

  if (credentials.isPending) return <ListSkeleton rows={2} />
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
  const items = credentials.data?.items ?? []
  if (items.length === 0) return <EmptyState title={t('admin.agentBotsEmpty')} />

  return (
    <div className="space-y-4" data-testid="admin-agent-credentials">
      <h2 className="text-sm font-semibold">{t('admin.agentCredentialsTitle')}</h2>
      {items.map((item, index) => (
        <AgentCredentialCard
          key={`${item.agent_id}-${index}`}
          agentId={item.agent_id}
          botUsername={item.bot_username}
          fields={item.fields}
        />
      ))}
    </div>
  )
}

function AgentCredentialCard({
  agentId,
  botUsername,
  fields,
}: {
  agentId: string
  botUsername: string
  fields: Record<string, { configured: boolean; hint: string }>
}) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [values, setValues] = useState<Partial<Record<AgentCredentialField, string>>>({})
  const [clears, setClears] = useState<Partial<Record<AgentCredentialField, boolean>>>({})
  const [error, setError] = useState('')

  const hasChanges = AGENT_CREDENTIAL_WRITE_FIELDS.some(
    (field) => clears[field] || (values[field] ?? '').trim() !== '',
  )
  const save = useMutation({
    mutationFn: () => adminAgentCredentialsSet(agentId, values, clears),
    onSuccess: (result) => {
      queryClient.setQueryData(queryKeys.adminAgentCredentials(), result)
      setValues({})
      setClears({})
      setError('')
      haptic.notification('success')
      toast.success(t('admin.agentCredentialsSaved'))
    },
    onError: (err) => {
      const message = apiErrorMessage(err, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const token = fields.bot_token
  return (
    <section
      data-testid={`admin-agent-credential-card-${agentId}`}
      className="space-y-3 rounded-lg border border-border p-3"
    >
      <div>
        <h3 className="text-sm font-semibold">
          {botUsername !== '' ? botUsername : agentId}{' '}
          <span dir="ltr" className="font-mono text-xs text-muted-foreground">
            {agentId}
          </span>
        </h3>
        <p className="text-xs text-muted-foreground">{t('admin.agentCredentialsDesc')}</p>
      </div>
      <div className="space-y-1">
        <Label>{t('admin.agentField.bot_token')}</Label>
        <p data-testid="admin-agent-credential-hint-bot_token" className="text-xs text-muted-foreground">
          {token?.configured ? (
            <>
              {t('admin.credentialsConfigured')}{' '}
              <span dir="ltr" className="font-mono">
                {token.hint}
              </span>
            </>
          ) : (
            <span>{t('admin.credentialsNotConfigured')}</span>
          )}
        </p>
        <p className="text-xs text-muted-foreground">{t('admin.agentBotTokenManaged')}</p>
      </div>
      {AGENT_CREDENTIAL_WRITE_FIELDS.map((field) => (
        <div key={field} className="space-y-1">
          <Label>{t(`admin.agentField.${field}` as TranslationKey)}</Label>
          <p
            data-testid={`admin-agent-credential-hint-${field}`}
            className="text-xs text-muted-foreground"
          >
            {fields[field]?.configured ? (
              <>
                {t('admin.credentialsConfigured')}{' '}
                <span dir="ltr" className="font-mono">
                  {fields[field].hint}
                </span>
              </>
            ) : (
              <span>{t('admin.credentialsNotConfigured')}</span>
            )}
          </p>
          <Input
            type="password"
            autoComplete="new-password"
            maxLength={AGENT_CREDENTIAL_MAX}
            data-testid={`admin-agent-credential-input-${field}`}
            value={values[field] ?? ''}
            disabled={clears[field]}
            placeholder={t('admin.credentialsKeepHint')}
            onChange={(event) => setValues((previous) => ({ ...previous, [field]: event.target.value }))}
          />
          <label className="flex items-center gap-2 text-xs">
            <input
              type="checkbox"
              data-testid={`admin-agent-credential-clear-${field}`}
              checked={clears[field] ?? false}
              onChange={(event) => setClears((previous) => ({ ...previous, [field]: event.target.checked }))}
            />
            {t('admin.credentialsClear')}
          </label>
        </div>
      ))}
      <Button
        data-testid="admin-agent-credential-save"
        disabled={save.isPending || !hasChanges}
        onClick={() => save.mutate()}
      >
        {save.isPending ? t('admin.credentialsSaving') : t('admin.credentialsSave')}
      </Button>
      {error !== '' ? (
        <p data-testid="admin-agent-credential-error" className="text-sm text-red-600">
          {error}
        </p>
      ) : null}
    </section>
  )
}
