import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Plus, Server } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { toast } from 'sonner'

import {
  adminPanelCreate,
  adminPanelDelete,
  adminPanelInboundsClear,
  adminPanelUpdate,
  adminPanelCredentialsSet,
  adminPanelUsernameMethodSet,
  PANEL_CREDENTIAL_FIELDS,
  type AdminPanelCreateInput,
  type AdminPanelUpdateInput,
  type PanelCredentialField,
} from '../../lib/admin-actions'
import { ApiError } from '../../lib/api'
import { apiErrorMessage } from '../../lib/error-message'
import { useI18n, type TFunction, type TranslationKey } from '../../lib/i18n'
import {
  clearIdempotencyKey,
  persistentIdempotencyKey,
} from '../../lib/idempotency'
import {
  queryKeys,
  useAdminPanelCredentials,
  useAdminPanelDetail,
  useAdminPanelInbounds,
  useAdminPanels,
} from '../../lib/queries'
import { haptic } from '../../lib/telegram'
import type { AdminPanelDetail } from '../../lib/types'
import { ConfirmSheet } from '../service/confirm-sheet'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import { HelpMark } from '../ui/help-mark'
import { Input, Label } from '../ui/input'
import { Sheet } from '../ui/sheet'
import { EmptyState, ErrorState, ListSkeleton } from '../ui/state'

const SELECT_CLASS =
  'min-h-11 w-full rounded-xl border border-input bg-background px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50'

const DELETE_SCOPE = 'admin-panel-delete'
const INBOUNDS_SCOPE = 'admin-panel-inbounds'

type PanelCredentialShape = 'none' | 'url' | 'token' | 'user_pass'

/**
 * Driver type -> credential shape, mirroring the server's
 * mini_admin_panel_type_credentials() (the panels list exposes only the type
 * names, never the shape).
 */
const PANEL_CREDENTIAL_SHAPES: Record<string, PanelCredentialShape> = {
  Manualsale: 'none',
  hiddify: 'url',
  WGDashboard: 'token',
  'x-ui_single': 'token',
  mirza_agent: 'token',
  rebecca: 'token',
  nexora: 'token',
  wg_mate: 'token',
  marzban: 'user_pass',
  marzneshin: 'user_pass',
  ibsng: 'user_pass',
  mikrotik: 'user_pass',
}

function panelCredentialShape(type: string): PanelCredentialShape {
  return PANEL_CREDENTIAL_SHAPES[type] ?? 'none'
}

/** Mirrors extendMethodKeys() in function.php; the list read exposes only username methods. */
const EXTEND_METHODS = [
  'resetVolumeTime',
  'addTimeVolumeNextMonth',
  'resetTimeAddVolume',
  'resetVolumeAddTime',
  'addTimeConvertVolume',
  'smartRenew',
] as const

interface PanelFieldSpec {
  /** Server field name accepted by admin_panel_update. */
  field: string
  labelKey: TranslationKey
  kind: 'select' | 'text' | 'number' | 'url'
  options?: readonly string[]
}

/** The §D non-secret fields the detail sheet can edit, in display order. */
const PANEL_FIELDS: PanelFieldSpec[] = [
  { field: 'status', labelKey: 'admin.panelStatus', kind: 'select', options: ['active', 'disable'] },
  { field: 'agent', labelKey: 'admin.panelAgent', kind: 'text' },
  { field: 'display_order', labelKey: 'admin.panelDisplayOrder', kind: 'number' },
  { field: 'Methodextend', labelKey: 'admin.panelExtendMethod', kind: 'select', options: EXTEND_METHODS },
  { field: 'TestAccount', labelKey: 'admin.panelTestAccount', kind: 'select', options: ['ONTestAccount', 'OFFTestAccount'] },
  { field: 'limit_panel', labelKey: 'admin.panelLimit', kind: 'text' },
  { field: 'sublink', labelKey: 'admin.panelSublink', kind: 'select', options: ['onsublink', 'offsublink'] },
  { field: 'config', labelKey: 'admin.panelConfig', kind: 'select', options: ['onconfig', 'offconfig'] },
  { field: 'conecton', labelKey: 'admin.panelConecton', kind: 'select', options: ['onconecton', 'offconecton'] },
  { field: 'linksubx', labelKey: 'admin.panelLinksubx', kind: 'url' },
  { field: 'inboundstatus', labelKey: 'admin.panelInboundStatus', kind: 'select', options: ['oninbounddisable', 'offinbounddisable'] },
  { field: 'time_usertest', labelKey: 'admin.panelTestTime', kind: 'number' },
  { field: 'val_usertest', labelKey: 'admin.panelTestVolume', kind: 'number' },
  { field: 'status_extend', labelKey: 'admin.panelStatusExtend', kind: 'select', options: ['on_extend', 'off_extend'] },
  { field: 'subvip', labelKey: 'admin.panelSubvip', kind: 'select', options: ['onsubvip', 'offsubvip'] },
  { field: 'changeloc', labelKey: 'admin.panelChangeloc', kind: 'select', options: ['onchangeloc', 'offchangeloc'] },
  { field: 'version_panel', labelKey: 'admin.panelVersion', kind: 'select', options: ['0', '1'] },
  { field: 'on_hold_test', labelKey: 'admin.panelOnHoldTest', kind: 'select', options: ['0', '1'] },
  { field: 'extravol_status', labelKey: 'admin.panelExtraVolume', kind: 'select', options: ['onextravol', 'offextravol'] },
  { field: 'extratime_status', labelKey: 'admin.panelExtraTime', kind: 'select', options: ['onextratime', 'offextratime'] },
  { field: 'import_sub_status', labelKey: 'admin.panelImportSub', kind: 'select', options: ['onimportsub', 'offimportsub'] },
]

const PANEL_INT_FIELDS = new Set(['display_order', 'time_usertest', 'val_usertest'])

/** Read-only price/custom-volume keys of the detail DTO (§D). */
const PANEL_PRICE_KEYS = [
  'priceextravolume',
  'priceextratime',
  'pricecustomvolume',
  'pricecustomtime',
  'mainvolume',
  'maxvolume',
  'maintime',
  'maxtime',
  'customvolume',
] as const

function priceText(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—'
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value)
    } catch {
      return '—'
    }
  }
  return String(value)
}

function inboundText(value: unknown): string {
  if (typeof value === 'string' || typeof value === 'number') return String(value)
  try {
    return JSON.stringify(value) ?? '?'
  } catch {
    return '?'
  }
}

/** Maps the shared create/edit/credentials panel failures to §G2 copy. */
function panelMutationMessage(error: unknown, t: TFunction): string {
  if (error instanceof ApiError) {
    if (error.message === 'name_taken') return t('admin.panelNameTaken')
    if (error.message === 'not_found') return t('admin.notFound')
    if (error.message === 'invalid') return t('admin.actionInvalid')
  }
  return apiErrorMessage(error, t)
}

/** Maps a panel delete failure to a §G2 message (invoice count included). */
function panelDeleteMessage(error: unknown, t: TFunction, panelName: string): string {
  if (error instanceof ApiError) {
    if (error.message === 'panel_in_use') {
      const payload = error.payload as { obj?: { invoices?: unknown } } | undefined
      const count = Number(payload?.obj?.invoices ?? 0)
      return t('admin.panelInUse', { count: Number.isFinite(count) ? String(count) : '0' })
    }
    if (error.message === 'last_active_panel') return t('admin.panelLastActive')
    if (error.message === 'confirm_mismatch') {
      return t('admin.panelDeleteConfirm', { name: panelName })
    }
  }
  return apiErrorMessage(error, t)
}

/**
 * Panels tab: panel rows with a per-row username method editor, a write-only
 * credential editor, a create sheet and a per-panel management sheet
 * (non-secret §D settings, read-only prices, stored/live inbounds and the
 * guarded delete). Mirrors the bot's panel keyboard: the method catalog and
 * the subset that needs a namecustom prefix both come from the server, and
 * mirza_agent panels never show the method editor. Credential values never
 * reach the UI - the editors only show masked hints and every input starts
 * empty.
 */
export function AdminPanels() {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const panels = useAdminPanels(true)
  const methods = panels.data?.methods ?? []
  const namecustomMethods = panels.data?.namecustom_methods ?? []
  const panelTypes = panels.data?.panel_types ?? []
  const rows = panels.data?.items ?? []
  const [editing, setEditing] = useState<string | null>(null)
  const [credentialsFor, setCredentialsFor] = useState<string | null>(null)
  const [createOpen, setCreateOpen] = useState(false)
  const [detailFor, setDetailFor] = useState<number | null>(null)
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
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0 space-y-1">
          <h2 className="flex items-center gap-1.5 text-sm font-semibold">
            <Server className="size-4 text-brand" aria-hidden />
            {t('admin.panelsTitle')}
          </h2>
          <p className="text-xs text-muted-foreground">{t('admin.panelsDesc')}</p>
        </div>
        <Button
          size="sm"
          data-testid="admin-panel-create-open"
          onClick={() => {
            haptic.selection()
            setCreateOpen(true)
          }}
        >
          <Plus className="size-4" aria-hidden />
          {t('admin.panelCreate')}
        </Button>
      </div>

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
                key={panel.id}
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
                      data-testid="admin-panel-detail-open"
                      onClick={() => {
                        haptic.selection()
                        setDetailFor(panel.id)
                      }}
                    >
                      {t('admin.panelEdit')}
                    </Button>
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

      {createOpen ? (
        <PanelCreateSheet
          types={panelTypes}
          methods={methods}
          namecustomMethods={namecustomMethods}
          onClose={() => setCreateOpen(false)}
        />
      ) : null}

      {detailFor !== null ? (
        <PanelDetailSheet panelId={detailFor} onClose={() => setDetailFor(null)} />
      ) : null}
    </section>
  )
}

interface PanelCreateSheetProps {
  types: string[]
  methods: string[]
  namecustomMethods: string[]
  onClose: () => void
}

/**
 * Create sheet: identity, driver type, the type-dependent credential inputs
 * and the wizard defaults. The server is authoritative for the credential
 * shape, so the inputs shown follow the same type map only to keep the form
 * honest; a sent credential is written once and never shown again.
 */
function PanelCreateSheet({ types, methods, namecustomMethods, onClose }: PanelCreateSheetProps) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const [name, setName] = useState('')
  const [type, setType] = useState(types[0] ?? '')
  const [url, setUrl] = useState('')
  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [agentMode, setAgentMode] = useState<'all' | 'custom'>('all')
  const [agentId, setAgentId] = useState('')
  const [namecustom, setNamecustom] = useState('vpn')
  const [method, setMethod] = useState('numericIdRandom')
  const [importFlag, setImportFlag] = useState<'onimportsub' | 'offimportsub'>('onimportsub')
  const [status, setStatus] = useState<'active' | 'disable'>('active')
  const [error, setError] = useState('')

  const shape = panelCredentialShape(type)
  const needsNamecustom = namecustomMethods.includes(method)

  const create = useMutation({
    mutationFn: () => {
      const input: AdminPanelCreateInput = {
        name,
        type,
        status,
        namecustom,
        methodUsername: method,
        importSubStatus: importFlag,
      }
      if (shape !== 'none') input.url = url
      if (shape === 'user_pass') input.username = username
      if (shape === 'token' || shape === 'user_pass') input.password = password
      if (agentMode === 'custom') input.agent = agentId
      return adminPanelCreate(input)
    },
    onSuccess: () => {
      haptic.notification('success')
      toast.success(t('admin.panelCreated'))
      setError('')
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      onClose()
    },
    onError: (err) => {
      const message = panelMutationMessage(err, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  return (
    <Sheet
      open
      onClose={onClose}
      canClose={!create.isPending}
      title={t('admin.panelCreate')}
      footer={
        <div className="flex gap-2">
          <Button
            variant="outline"
            className="flex-1"
            onClick={onClose}
            disabled={create.isPending}
          >
            {t('common.cancel')}
          </Button>
          <Button
            className="flex-1"
            data-testid="admin-panel-create-submit"
            disabled={
              create.isPending ||
              name.trim() === '' ||
              type === '' ||
              (agentMode === 'custom' && agentId.trim() === '')
            }
            onClick={() => create.mutate()}
          >
            {create.isPending ? t('common.loading') : t('admin.panelCreate')}
          </Button>
        </div>
      }
    >
      <div className="space-y-3" data-testid="admin-panel-create-sheet">
        <div className="space-y-1">
          <Label htmlFor="admin-panel-create-name">{t('admin.panelName')}</Label>
          <Input
            id="admin-panel-create-name"
            dir="ltr"
            autoComplete="off"
            value={name}
            onChange={(event) => {
              setName(event.target.value)
              setError('')
            }}
            data-testid="admin-panel-create-name"
          />
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-panel-create-type">{t('admin.panelType')}</Label>
          <select
            id="admin-panel-create-type"
            className={SELECT_CLASS}
            value={type}
            onChange={(event) => {
              setType(event.target.value)
              setError('')
            }}
            data-testid="admin-panel-create-type"
          >
            {types.map((key) => (
              <option key={key} value={key}>
                {key}
              </option>
            ))}
          </select>
        </div>

        {shape === 'none' ? (
          <p className="text-[11px] text-muted-foreground">
            {t('admin.panelManualsaleNoCredentials')}
          </p>
        ) : (
          <>
            <div className="space-y-1">
              <Label htmlFor="admin-panel-create-url">{t('admin.panelUrl')}</Label>
              <Input
                id="admin-panel-create-url"
                dir="ltr"
                autoComplete="off"
                value={url}
                onChange={(event) => {
                  setUrl(event.target.value)
                  setError('')
                }}
                data-testid="admin-panel-create-url"
              />
            </div>
            {shape === 'user_pass' ? (
              <div className="space-y-1">
                <Label htmlFor="admin-panel-create-username">{t('admin.panelUsername')}</Label>
                <Input
                  id="admin-panel-create-username"
                  dir="ltr"
                  autoComplete="off"
                  value={username}
                  onChange={(event) => {
                    setUsername(event.target.value)
                    setError('')
                  }}
                  data-testid="admin-panel-create-username"
                />
              </div>
            ) : null}
            <div className="space-y-1">
              <Label htmlFor="admin-panel-create-password">{t('admin.panelPassword')}</Label>
              <Input
                id="admin-panel-create-password"
                type="password"
                autoComplete="new-password"
                dir="ltr"
                value={password}
                onChange={(event) => {
                  setPassword(event.target.value)
                  setError('')
                }}
                data-testid="admin-panel-create-password"
              />
              {shape === 'token' ? (
                <p className="text-[11px] text-muted-foreground">{t('admin.panelTokenHint')}</p>
              ) : null}
            </div>
          </>
        )}

        <div className="space-y-1">
          <Label htmlFor="admin-panel-create-agent-mode">{t('admin.panelFilterAgent')}</Label>
          <select
            id="admin-panel-create-agent-mode"
            className={SELECT_CLASS}
            value={agentMode}
            onChange={(event) => setAgentMode(event.target.value as 'all' | 'custom')}
            data-testid="admin-panel-create-agent-mode"
          >
            <option value="all">{t('admin.panelAgentAll')}</option>
            <option value="custom">{t('admin.panelAgentVisibility')}</option>
          </select>
          {agentMode === 'custom' ? (
            <div className="space-y-1">
              <Label htmlFor="admin-panel-create-agent-id">{t('admin.panelAgentId')}</Label>
              <Input
                id="admin-panel-create-agent-id"
                dir="ltr"
                inputMode="numeric"
                autoComplete="off"
                value={agentId}
                onChange={(event) => setAgentId(event.target.value)}
                data-testid="admin-panel-create-agent-id"
              />
              {agentId.trim() === '' ? (
                <p className="text-[11px] text-destructive">
                  {t('admin.panelAgentIdRequired')}
                </p>
              ) : null}
            </div>
          ) : null}
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-panel-create-method">{t('admin.usernameMethod')}</Label>
          <select
            id="admin-panel-create-method"
            className={SELECT_CLASS}
            value={method}
            onChange={(event) => setMethod(event.target.value)}
            data-testid="admin-panel-create-method"
          >
            {methods.map((key) => (
              <option key={key} value={key}>
                {t(`admin.usernameMethod.${key}` as TranslationKey)}
              </option>
            ))}
          </select>
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-panel-create-namecustom">{t('admin.panelNamecustom')}</Label>
          <Input
            id="admin-panel-create-namecustom"
            dir="ltr"
            autoComplete="off"
            value={namecustom}
            onChange={(event) => setNamecustom(event.target.value)}
            data-testid="admin-panel-create-namecustom"
          />
        </div>

        <div className="space-y-1">
          <Label htmlFor="admin-panel-create-status">{t('admin.panelEnabled')}</Label>
          <select
            id="admin-panel-create-status"
            className={SELECT_CLASS}
            value={status}
            onChange={(event) => setStatus(event.target.value as 'active' | 'disable')}
            data-testid="admin-panel-create-status"
          >
            <option value="active">active</option>
            <option value="disable">disable</option>
          </select>
        </div>

        <label className="flex items-center gap-2 text-xs text-muted-foreground">
          <input
            type="checkbox"
            className="size-4 rounded border-input"
            checked={importFlag === 'onimportsub'}
            onChange={(event) =>
              setImportFlag(event.target.checked ? 'onimportsub' : 'offimportsub')
            }
            data-testid="admin-panel-create-import"
          />
          {t('admin.panelImportSub')}
        </label>

        {needsNamecustom && namecustom.trim() === '' ? (
          <p className="text-[11px] text-muted-foreground">{t('admin.panelNamecustomHint')}</p>
        ) : null}

        {error !== '' ? (
          <p data-testid="admin-panel-create-error" className="text-sm text-red-600">
            {error}
          </p>
        ) : null}
      </div>
    </Sheet>
  )
}

/**
 * One panel's management sheet addressed by id: editable non-secret §D
 * settings, read-only prices, stored/live inbounds, the masked credential
 * editor and the guarded delete. The detail DTO arrives with each update
 * response, so prices and unloaded fields fill in after the first save.
 */
function PanelDetailSheet({ panelId, onClose }: { panelId: number; onClose: () => void }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const detail = useAdminPanelDetail(true, panelId)
  const panel = detail.data
  const [localDetail, setLocalDetail] = useState<AdminPanelDetail | null>(null)
  const [values, setValues] = useState<Record<string, string>>({})
  const [dirty, setDirty] = useState<string[]>([])
  const [error, setError] = useState('')
  const [typedName, setTypedName] = useState('')
  const [deleteConfirm, setDeleteConfirm] = useState(false)
  const [deleteError, setDeleteError] = useState('')
  const source = localDetail ?? panel ?? null
  const syncedPanelId = useRef<number | null>(null)
  const syncedDetail = useRef<AdminPanelDetail | null>(null)

  useEffect(() => {
    if (!source) return
    // A background refetch returns a fresh object with the same content; only
    // re-sync on a panel switch or a new update response so a half-typed form
    // is never clobbered.
    if (syncedPanelId.current === source.id && syncedDetail.current === localDetail) return
    syncedPanelId.current = source.id
    syncedDetail.current = localDetail
    const row: Record<string, unknown> = { ...source }
    const next: Record<string, string> = {
      name: String(row.name ?? ''),
    }
    for (const spec of PANEL_FIELDS) {
      const value = row[spec.field]
      next[spec.field] = value === undefined || value === null ? '' : String(value)
    }
    setValues(next)
    setDirty([])
  }, [source, localDetail])

  const setField = (field: string, value: string) => {
    setValues((current) => ({ ...current, [field]: value }))
    setDirty((current) => (current.includes(field) ? current : [...current, field]))
    setError('')
  }

  const save = useMutation({
    mutationFn: (input: AdminPanelUpdateInput) => adminPanelUpdate(panelId, input),
    onSuccess: (result) => {
      setLocalDetail(result)
      haptic.notification('success')
      toast.success(t('admin.panelUpdated'))
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (err) => {
      const message = panelMutationMessage(err, t)
      setError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  const submit = () => {
    const input: Record<string, string | number> = {}
    for (const field of dirty) {
      const raw = (values[field] ?? '').trim()
      input[field] = PANEL_INT_FIELDS.has(field) ? Number(raw || '0') : raw
    }
    if (Object.keys(input).length === 0) return
    save.mutate(input)
  }

  const remove = useMutation({
    mutationFn: () =>
      adminPanelDelete(panelId, typedName, persistentIdempotencyKey(DELETE_SCOPE, String(panelId))),
    onSuccess: () => {
      clearIdempotencyKey(DELETE_SCOPE, String(panelId))
      haptic.notification('success')
      toast.success(t('admin.panelDeleted'))
      setDeleteConfirm(false)
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
      onClose()
    },
    onError: (err) => {
      setDeleteConfirm(false)
      const message = panelDeleteMessage(err, t, panel?.name ?? '')
      setDeleteError(message)
      haptic.notification('error')
      toast.error(message)
    },
  })

  return (
    <>
      <Sheet
        open
        onClose={onClose}
        canClose={!save.isPending && !remove.isPending}
        title={panel ? panel.name : String(panelId)}
        description={t('admin.panelEdit')}
      >
        {detail.isPending ? (
          <ListSkeleton rows={5} />
        ) : detail.isError ? (
          <ErrorState
            title={t('errors.title')}
            message={apiErrorMessage(detail.error, t)}
            retryLabel={t('common.retry')}
            onRetry={() => void detail.refetch()}
          />
        ) : panel ? (
          <div className="space-y-5" data-testid="admin-panel-detail">
            <section className="space-y-2 rounded-2xl border border-border p-3">
              <div className="flex items-center gap-1">
                <h3 className="text-sm font-semibold">{t('admin.panelEdit')}</h3>
                <HelpMark
                  label={t('help.panel.identity.title')}
                  title={t('help.panel.identity.title')}
                >
                  {t('help.panel.identity.body')}
                </HelpMark>
              </div>
              <div className="space-y-1">
                <Label htmlFor="admin-panel-detail-name">{t('admin.panelName')}</Label>
                <Input
                  id="admin-panel-detail-name"
                  dir="ltr"
                  autoComplete="off"
                  value={values.name ?? ''}
                  onChange={(event) => setField('name', event.target.value)}
                  data-testid="admin-panel-detail-name"
                />
              </div>
              <div className="grid grid-cols-2 gap-2">
                {PANEL_FIELDS.map((spec) => (
                  <div key={spec.field} className="space-y-1">
                    <Label htmlFor={`admin-panel-field-${spec.field}`}>{t(spec.labelKey)}</Label>
                    {spec.kind === 'select' ? (
                      <select
                        id={`admin-panel-field-${spec.field}`}
                        className={SELECT_CLASS}
                        value={values[spec.field] ?? ''}
                        onChange={(event) => setField(spec.field, event.target.value)}
                        data-testid={`admin-panel-field-${spec.field}`}
                      >
                        <option value="">-</option>
                        {(spec.options ?? []).map((option) => (
                          <option key={option} value={option}>
                            {option}
                          </option>
                        ))}
                      </select>
                    ) : (
                      <Input
                        id={`admin-panel-field-${spec.field}`}
                        dir={spec.kind === 'text' ? undefined : 'ltr'}
                        inputMode={spec.kind === 'number' ? 'numeric' : undefined}
                        autoComplete="off"
                        placeholder={
                          spec.field === 'linksubx' && source?.linksubx_configured
                            ? t('admin.credentialsConfigured')
                            : undefined
                        }
                        value={values[spec.field] ?? ''}
                        onChange={(event) => setField(spec.field, event.target.value)}
                        data-testid={`admin-panel-field-${spec.field}`}
                      />
                    )}
                  </div>
                ))}
              </div>
              <Button
                className="w-full"
                data-testid="admin-panel-detail-save"
                disabled={save.isPending || dirty.length === 0}
                onClick={submit}
              >
                {save.isPending ? t('common.loading') : t('common.save')}
              </Button>
              {error !== '' ? (
                <p data-testid="admin-panel-detail-error" className="text-sm text-red-600">
                  {error}
                </p>
              ) : null}
            </section>

            <section className="space-y-2 rounded-2xl border border-border p-3">
              <h3 className="text-sm font-semibold">{t('admin.price')}</h3>
              <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-[11px]">
                {PANEL_PRICE_KEYS.map((key) => (
                  <div
                    key={key}
                    className="flex items-center justify-between gap-2"
                    data-testid={`admin-panel-price-${key}`}
                  >
                    <dt dir="ltr" className="truncate font-mono text-muted-foreground">
                      {key}
                    </dt>
                    <dd dir="ltr" className="truncate font-mono">
                      {priceText(source?.prices?.[key])}
                    </dd>
                  </div>
                ))}
              </dl>
            </section>

            <section className="space-y-2 rounded-2xl border border-border p-3">
              <h3 className="text-sm font-semibold">{t('admin.credentialsTitle')}</h3>
              <p className="text-[11px] text-muted-foreground">{t('admin.panelCredentialsHint')}</p>
              <PanelCredentialsEditor panelName={panel.name} hideHeader />
            </section>

            <PanelInboundsSection panelName={panel.name} />

            <section className="space-y-2 rounded-2xl border border-destructive/30 p-3">
              <div className="flex items-center gap-1">
                <h3 className="text-sm font-semibold text-destructive">{t('admin.panelDelete')}</h3>
                <HelpMark
                  label={t('help.destructive.panelDelete.title')}
                  title={t('help.destructive.panelDelete.title')}
                >
                  {t('help.destructive.panelDelete.body')}
                </HelpMark>
              </div>
              <p className="text-[11px] leading-6 text-muted-foreground">
                {t('admin.panelDeleteWarning')}
              </p>
              <div className="space-y-1">
                <Label htmlFor="admin-panel-delete-typed">
                  {t('admin.panelDeleteConfirm', { name: panel.name })}
                </Label>
                <Input
                  id="admin-panel-delete-typed"
                  dir="ltr"
                  autoComplete="off"
                  value={typedName}
                  onChange={(event) => {
                    setTypedName(event.target.value)
                    setDeleteError('')
                  }}
                  data-testid="admin-panel-delete-typed"
                />
              </div>
              <Button
                variant="destructive"
                className="w-full"
                data-testid="admin-panel-delete-open"
                disabled={typedName.trim() === '' || remove.isPending}
                onClick={() => setDeleteConfirm(true)}
              >
                {t('admin.panelDelete')}
              </Button>
              {deleteError !== '' ? (
                <p data-testid="admin-panel-delete-error" className="text-sm text-red-600">
                  {deleteError}
                </p>
              ) : null}
            </section>
          </div>
        ) : null}
      </Sheet>

      {deleteConfirm && panel ? (
        <ConfirmSheet
          title={t('admin.panelDelete')}
          description={t('admin.panelDeleteWarning')}
          confirmLabel={t('admin.panelDelete')}
          pending={remove.isPending}
          destructive
          onConfirm={() => remove.mutate()}
          onClose={() => setDeleteConfirm(false)}
        />
      ) : null}
    </>
  )
}

/**
 * Inbounds of one panel (§F): the stored selection, the live Marzban
 * catalogue when the type supports it, and a confirmed clear. The DTO only
 * exposes protocol/tag pairs - never the proxies contents.
 */
function PanelInboundsSection({ panelName }: { panelName: string }) {
  const { t } = useI18n()
  const queryClient = useQueryClient()
  const inbounds = useAdminPanelInbounds(panelName !== '', panelName)
  const [confirm, setConfirm] = useState(false)

  const clear = useMutation({
    mutationFn: () =>
      adminPanelInboundsClear(
        panelName,
        persistentIdempotencyKey(INBOUNDS_SCOPE, panelName),
      ),
    onSuccess: () => {
      clearIdempotencyKey(INBOUNDS_SCOPE, panelName)
      haptic.notification('success')
      toast.success(t('admin.panelInboundsCleared'))
      setConfirm(false)
      void queryClient.invalidateQueries({ queryKey: ['admin'] })
    },
    onError: (error) => {
      haptic.notification('error')
      toast.error(apiErrorMessage(error, t))
      setConfirm(false)
    },
  })

  const stored = inbounds.data?.inbounds ?? null
  const available = inbounds.data?.available ?? null

  return (
    <>
      <section
        className="space-y-2 rounded-2xl border border-border p-3"
        data-testid="admin-panel-inbounds"
      >
        <h3 className="text-sm font-semibold">{t('admin.panelInbounds')}</h3>
        {inbounds.isPending ? (
          <ListSkeleton rows={2} />
        ) : inbounds.isError ? (
          <p className="text-xs text-destructive">{apiErrorMessage(inbounds.error, t)}</p>
        ) : (
          <>
            <div className="space-y-1">
              <h4 className="text-xs font-semibold">{t('admin.panelInboundsStored')}</h4>
              {stored && stored.length > 0 ? (
                <ul className="flex flex-wrap gap-1" data-testid="admin-panel-inbounds-stored">
                  {stored.map((item, index) => (
                    <li
                      key={`${index}-${inboundText(item)}`}
                      dir="ltr"
                      className="rounded-full bg-muted px-2 py-0.5 font-mono text-[11px]"
                    >
                      {inboundText(item)}
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-[11px] text-muted-foreground">{t('common.empty')}</p>
              )}
            </div>
            <div className="space-y-1">
              <h4 className="text-xs font-semibold">{t('admin.panelInboundsLive')}</h4>
              {inbounds.data?.live_supported !== true ? (
                <p className="text-[11px] text-muted-foreground">
                  {t('admin.panelInboundsUnsupported')}
                </p>
              ) : available === null ? (
                <p className="text-[11px] text-muted-foreground">{t('common.unknown')}</p>
              ) : available.length === 0 ? (
                <p className="text-[11px] text-muted-foreground">{t('common.empty')}</p>
              ) : (
                <ul className="flex flex-wrap gap-1" data-testid="admin-panel-inbounds-live">
                  {available.map((item, index) => (
                    <li
                      key={`${index}-${item.protocol}-${item.tag}`}
                      dir="ltr"
                      className="rounded-full border border-border px-2 py-0.5 font-mono text-[11px]"
                    >
                      {item.protocol}: {item.tag}
                    </li>
                  ))}
                </ul>
              )}
            </div>
            <Button
              variant="outline"
              className="w-full"
              data-testid="admin-panel-inbounds-clear"
              disabled={clear.isPending || !stored || stored.length === 0}
              onClick={() => setConfirm(true)}
            >
              {t('admin.panelInboundsClear')}
            </Button>
          </>
        )}
      </section>

      {confirm ? (
        <ConfirmSheet
          title={t('admin.panelInboundsClear')}
          description={t('admin.panelInboundsClear')}
          confirmLabel={t('admin.panelInboundsClear')}
          pending={clear.isPending}
          destructive
          onConfirm={() => clear.mutate()}
          onClose={() => setConfirm(false)}
        />
      ) : null}
    </>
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
function PanelCredentialsEditor({
  panelName,
  hideHeader = false,
}: {
  panelName: string
  hideHeader?: boolean
}) {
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
      const message = panelMutationMessage(err, t)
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
      {hideHeader ? null : (
        <div className="space-y-0.5">
          <p className="text-xs font-semibold">{t('admin.credentialsTitle')}</p>
          <p className="text-[11px] text-muted-foreground">{t('admin.credentialsDesc')}</p>
        </div>
      )}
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
