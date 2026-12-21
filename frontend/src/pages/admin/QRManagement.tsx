import { fmtDate } from '@/lib/dates'
import { useEffect, useState, useCallback, useRef } from 'react'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router-dom'
import toast from 'react-hot-toast'
import { Plus, Copy, Info, Eye, Search, X, Loader2 } from 'lucide-react'
import Badge from '@/components/common/Badge'
import DataTable from '@/components/common/DataTable'
import ErrorState from '@/components/common/ErrorState'
import Modal from '@/components/common/Modal'
import type { Column } from '@/components/common/DataTable'
import type { QRInvite, QRInviteType, UserRole } from '@/types'
import { roleTranslationKey } from '@/lib/roles'
import { isGeneralSecretaryRole } from '@/lib/generalSecretaryAccess'
import { useAuth } from '@/hooks/useAuth'
import { listQRInvites, revokeQRInvite, createQRInvite } from '@/api/qr'
import { listStructureClasses } from '@/api/structure'
import { newRequestId } from '@/lib/requestId'
import { getApiErrorCode, getRetryAfterSeconds } from '@/lib/apiError'
import { logCatch } from '@/lib/debug'
import QRCode from 'qrcode'

const statusBadge: Record<string, 'success' | 'danger' | 'warning' | 'info'> = {
  unused: 'info',
  partial: 'warning',
  used: 'success',
  expired: 'warning',
  revoked: 'danger',
}

interface StructureOption {
  stage_id: number
  stage_name: string
  classes: { id: number; name: string }[]
}

const roleKey = (role?: string): string => role ? roleTranslationKey(role as UserRole) : ''

export default function AdminQRManagement() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const { user } = useAuth()
  // The General Secretary (`admin` / `assistant_admin`) may only generate
  // servant registration QRs. The backend enforces the same rule; this flag is
  // purely the UX half of it.
  const isGeneralSecretary = isGeneralSecretaryRole(user?.role)

  const columns: Column<QRInvite>[] = [
    { key: 'type_label', header: t('qr.inviteType') },
    {
      key: 'classe',
      // General Secretary invites are stage-only, so the column shows the
      // stage there; class-bound invites keep showing their class.
      header: isGeneralSecretary ? t('qr.stageLabel') : t('qr.classLabel'),
      render: (q) => q.classe?.name ?? q.stage?.name ?? '-',
    },
    {
      key: 'status',
      header: t('common.status'),
      render: (q) => <Badge variant={statusBadge[q.status]}>{t(`qr.status${q.status.charAt(0).toUpperCase() + q.status.slice(1)}`)}</Badge>,
    },
    {
      key: 'used_by',
      header: t('qr.usedBy'),
      render: (q) => {
        const allUsers = (q.used_by_users ?? []).length > 0
          ? (q.used_by_users ?? [])
          : (q.used_by ? [q.used_by] : [])

        if (allUsers.length === 0) {
          if (q.use_count > 0) return <span className="text-muted text-xs">{q.use_count} {t('common.total')}</span>
          return <span className="text-muted">-</span>
        }
        return (
          <div className="flex flex-col gap-1">
            {allUsers.map((u) => (
              <div key={u.id} className="flex flex-col gap-0.5 p-1.5 rounded-md bg-surface-secondary">
                <div className="flex items-center gap-1.5">
                  <button
                    onClick={() => navigate(`/admin/users/${u.id}`)}
                    className="text-xs font-medium hover:text-primary-600 hover:underline transition-colors text-start"
                  >
                    {u.name}
                  </button>
                  {u.role && (
                    <Badge variant={u.role === 'member' ? 'info' : u.role === 'servant' ? 'warning' : 'default'} className="text-[10px]">
                      {t(roleKey(u.role))}
                    </Badge>
                  )}
                  <button
                    onClick={(e) => { e.stopPropagation(); navigate(`/admin/users/${u.id}`) }}
                    className="ml-auto btn-ghost btn-sm py-0.5 px-1.5 gap-1"
                    title={t('common.view')}
                  >
                    <Eye className="h-3 w-3" />
                    <span className="hidden sm:inline text-[10px]">{t('common.view')}</span>
                  </button>
                </div>
                {(u.class_name || u.stage_name) && (
                  <div className="text-[10px] text-secondary">
                    {u.class_name && <>{t('qr.classLabel')}: {u.class_name}</>}
                    {u.class_name && u.stage_name && <span className="mx-1">·</span>}
                    {u.stage_name && <>{t('qr.stageLabel')}: {u.stage_name}</>}
                  </div>
                )}
              </div>
            ))}
            {allUsers.length > 5 && (
              <span className="text-[10px] text-muted text-center">{t('qr.moreCount', { count: allUsers.length - 5 })}</span>
            )}
          </div>
        )
      },
    },
    { key: 'creator', header: t('qr.createdBy'), render: (q) => q.creator ? (
      <button onClick={() => navigate(`/admin/users/${q.creator?.id}`)} className="text-xs hover:text-primary-600 hover:underline transition-colors text-start">{q.creator?.name}</button>
    ) : '-' },
    {
      key: 'usage',
      header: t('qr.usage'),
      render: (q) => q.usage_label ?? (q.max_uses ? `0 / ${q.max_uses}` : (q.use_count > 0 ? String(q.use_count) : '-')),
    },
    { key: 'created_at', header: t('qr.createdAt'), render: (q) => fmtDate(new Date(q.created_at)) },
    { key: 'expires_at', header: t('qr.expiresAt'), render: (q) => fmtDate(new Date(q.expires_at)) },
  ]

  const [invites, setInvites] = useState<QRInvite[]>([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 15, total: 0 })
  const [loading, setLoading] = useState(true)
  const [showCreate, setShowCreate] = useState(false)
  const [creating, setCreating] = useState(false)
  const [selectedUrl, setSelectedUrl] = useState<string | null>(null)
  const [qrDataUrl, setQrDataUrl] = useState<string | null>(null)
  const [structure, setStructure] = useState<StructureOption[]>([])
  // Synchronous guard — React state updates are async, so `creating` alone
  // cannot prevent a rapid double/triple click from firing duplicate requests.
  const creatingRef = useRef(false)

  const [createError, setCreateError] = useState('')
  const [maxUses, setMaxUses] = useState<number | ''>('')
  const [expiresIn, setExpiresIn] = useState<string>('24')
  // A class-bound servant invitation (Stage Admin flow) is bound to exactly one
  // class. The selection is sent to the API, where the backend re-validates
  // that the class belongs to the caller's stage/church. General Secretary
  // invites never carry a class — they carry an optional stage instead.
  const [servantClassId, setServantClassId] = useState<number | ''>('')
  const [servantStageId, setServantStageId] = useState<number | ''>('')

  const [filters, setFilters] = useState<Record<string, string | number>>({})
  const [searchInput, setSearchInput] = useState('')
  const hasLoadedRef = useRef(false)

  // A failed load is NOT an empty list. `loadError` keeps authentication,
  // permission and network failures out of the table's "no invites yet" empty
  // state, which previously made a 401 look like a church with zero invites.
  // It stores the HTTP status (null for network/offline failures) so the
  // message can name the real cause.
  const [loadError, setLoadError] = useState<{ status: number | null } | null>(null)

  const fetch = useCallback(async (page = 1, showSpinner = false) => {
    if (showSpinner) setLoading(true)
    setLoadError(null)
    try {
      const params: Record<string, string | number> = { page, per_page: 15, ...filters }
      if (params.search === '') delete params.search
      const res = await listQRInvites(params)
      setInvites(res.data)
      setMeta(res.meta)
    } catch (err: unknown) {
      logCatch('QRManagement.fetch', err)
      const status = (err as { response?: { status?: number } })?.response?.status ?? null
      // Drop the stale rows: showing the previous page's invites next to a
      // "failed" banner would suggest the request succeeded.
      setInvites([])
      setMeta({ current_page: 1, last_page: 1, per_page: 15, total: 0 })
      setLoadError({ status })
    } finally { setLoading(false); hasLoadedRef.current = true }
  }, [filters])

  const loadErrorTitle = (status: number | null): string | undefined => {
    if (status === 401) return t('errors.sessionExpiredTitle')
    if (status === 403) return t('errors.forbidden')
    return undefined
  }

  const loadErrorMessage = (status: number | null): string => {
    if (status === 401) return t('errors.sessionExpiredMessage')
    if (status === 403) return t('errors.forbiddenMessage')
    return t('common.failedToLoad')
  }

  useEffect(() => { fetch() }, [fetch])

  useEffect(() => {
    listStructureClasses()
      .then((stages) => {
        setStructure(stages.map(s => ({
          stage_id: s.id,
          stage_name: s.name,
          classes: (s.classes ?? []).map(c => ({ id: c.id, name: c.name }))
        })))
      })
      .catch(() => toast.error(t('common.failedToLoad')))
  }, [t])

  const handleRevoke = async (id: number) => {
    if (!window.confirm(t('qr.revokeConfirm'))) return
    try {
      await revokeQRInvite(id)
      fetch()
      toast.success(t('qr.revokedSuccess'))
    } catch (err: unknown) {
      // A rejected revoke used to be an unhandled rejection while the row
      // stayed in place, so the user could not tell whether it had worked.
      logCatch('QRManagement.handleRevoke', err)
      // A throttled revoke is not a failure of the invite: tell the user how
      // long the server asked them to wait instead of the generic message.
      const retryAfter = getApiErrorCode(err) === 'RATE_LIMITED' ? getRetryAfterSeconds(err) : 0
      toast.error(
        retryAfter > 0 ? t('common.rateLimited', { seconds: retryAfter }) : t('qr.revokeFailed'),
      )
    }
  }

  const resetForm = () => {
    setMaxUses('')
    setExpiresIn('24')
    setServantClassId('')
    setServantStageId('')
    setCreateError('')
  }

  const handleCreate = async (type: QRInviteType) => {
    if (creatingRef.current) return

    // Hard guard, not just a hidden option: the General Secretary can only
    // ever submit a servant registration QR. The backend rejects anything else.
    const effectiveType: QRInviteType = isGeneralSecretary ? 'admin_to_servant_invite' : type
    if (isGeneralSecretary && type !== 'admin_to_servant_invite') {
      setCreateError(t('qr.servantRegistrationOnly'))
      return
    }

    // Class-bound servant invitations must carry a class. Failing locally gives
    // an immediate, translatable message; the API enforces the same rule.
    if (!isGeneralSecretary && effectiveType === 'admin_to_servant_invite' && servantClassId === '') {
      setCreateError(t('qr.classRequired'))
      return
    }

    creatingRef.current = true
    setCreating(true)
    setCreateError('')
    try {
      const payload: {
        type: QRInviteType
        class_id?: number
        stage_id?: number
        max_uses?: number
        expires_in_hours?: number
        client_request_id: string
      } = { type: effectiveType, client_request_id: newRequestId() }
      if (effectiveType === 'admin_to_servant_invite') {
        if (isGeneralSecretary) {
          // Stage is optional; the backend validates it against the actor's
          // own church. No class is ever sent.
          if (servantStageId !== '') payload.stage_id = Number(servantStageId)
        } else {
          payload.class_id = Number(servantClassId)
        }
      }
      if (maxUses !== '') payload.max_uses = Number(maxUses)
      if (expiresIn) payload.expires_in_hours = Number(expiresIn)
      const result = await createQRInvite(payload)
      setSelectedUrl(result.url)
      const dataUrl = await QRCode.toDataURL(result.url, { width: 400, margin: 2 })
      setQrDataUrl(dataUrl)
      setShowCreate(false)
      resetForm()
      fetch()
    } catch (err: unknown) {
      const axiosErr = err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }
      setCreateError(Object.values(axiosErr?.response?.data?.errors || {}).flat().join(', ') || axiosErr?.response?.data?.message || t('common.saving'))
    } finally {
      creatingRef.current = false
      setCreating(false)
    }
  }

  const handleCloseResult = () => { setSelectedUrl(null); setQrDataUrl(null) }

  const handleSearch = () => {
    if (searchInput.trim()) {
      setFilters(f => ({ ...f, search: searchInput.trim() }))
    } else {
      const newFilters = { ...filters }
      delete newFilters.search
      setFilters(newFilters)
    }
  }

  const handleClassFilter = (classId: string) => {
    if (classId) {
      setFilters(f => ({ ...f, class_id: classId }))
    } else {
      const newFilters = { ...filters }
      delete newFilters.class_id
      setFilters(newFilters)
    }
  }

  const handleStatusFilter = (status: string) => {
    if (status) {
      setFilters(f => ({ ...f, status }))
    } else {
      const newFilters = { ...filters }
      delete newFilters.status
      setFilters(newFilters)
    }
  }

  const handleExpiresFrom = (date: string) => {
    if (date) {
      setFilters(f => ({ ...f, expires_from: date }))
    } else {
      const newFilters = { ...filters }
      delete newFilters.expires_from
      setFilters(newFilters)
    }
  }

  const handleExpiresTo = (date: string) => {
    if (date) {
      setFilters(f => ({ ...f, expires_to: date }))
    } else {
      const newFilters = { ...filters }
      delete newFilters.expires_to
      setFilters(newFilters)
    }
  }

  return (
    <div className="space-y-4">
      {/* Filters */}
      <div className="flex flex-wrap items-center gap-2">
        {/* Search */}
        <div className="flex items-center gap-1">
          <div className="relative">
            <Search className="absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-muted" />
            <input
              type="text"
              placeholder={t('common.search')}
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              onKeyDown={(e) => e.key === 'Enter' && handleSearch()}
              className="input-field pl-8 text-sm w-32 sm:w-40"
            />
          </div>
          {filters.search && (
            <button onClick={() => { setSearchInput(''); const f = { ...filters }; delete f.search; setFilters(f) }} className="btn-ghost btn-sm p-1">
              <X className="h-3.5 w-3.5" />
            </button>
          )}
        </div>
        <select value={(filters.status as string) || ''} onChange={(e) => handleStatusFilter(e.target.value)} className="input-field text-sm w-24 sm:w-28">
          <option value="">{t('common.all')}</option>
          <option value="unused">{t('qr.statusUnused')}</option>
          <option value="used">{t('qr.statusUsed')}</option>
          <option value="expired">{t('qr.statusExpired')}</option>
          <option value="revoked">{t('qr.statusRevoked')}</option>
        </select>
        {!isGeneralSecretary && (
          <select value={(filters.class_id as string) || ''} onChange={(e) => handleClassFilter(e.target.value)} className="input-field text-sm w-32 sm:w-40">
            <option value="">{t('qr.allClasses')}</option>
            {structure.map((stage) => (
              <optgroup key={stage.stage_id} label={stage.stage_name}>
                {stage.classes.map((c) => (
                  <option key={c.id} value={c.id}>{c.name}</option>
                ))}
              </optgroup>
            ))}
          </select>
        )}
        <input type="date" value={(filters.expires_from as string) || ''} onChange={(e) => handleExpiresFrom(e.target.value)}
          className="input-field text-sm w-32 sm:w-36" placeholder={t('context.from')} />
        <input type="date" value={(filters.expires_to as string) || ''} onChange={(e) => handleExpiresTo(e.target.value)}
          className="input-field text-sm w-32 sm:w-36" placeholder={t('context.to')} />
        <p className="text-sm text-secondary whitespace-nowrap">{meta.total} {t('common.total')}</p>
        <div className="flex items-center gap-2 sm:ml-auto">
          <div className="group relative">
            <Info className="h-4 w-4 text-secondary cursor-help" />
            <div className="absolute right-0 top-full mt-1 w-64 rounded-lg bg-surface p-3 text-xs text-secondary shadow-lg border border-border opacity-0 invisible group-hover:opacity-100 group-hover:visible transition-all z-50">
              {t('qr.inviteHelpText')}
            </div>
          </div>
          <button onClick={() => { setCreateError(''); setShowCreate(true) }} className="btn-primary btn-md">
            <Plus className="h-4 w-4" /> {t('qr.createInvite')}
          </button>
        </div>
      </div>

      {loadError ? (
        <ErrorState
          title={loadErrorTitle(loadError.status)}
          message={loadErrorMessage(loadError.status)}
          onRetry={() => fetch(1, true)}
        />
      ) : (
        <DataTable
          columns={[
            ...columns,
            {
              key: 'actions',
              header: '',
              render: (q) => (
                <div className="flex items-center gap-1">
                  {q.status === 'unused' || q.status === 'partial' ? (
                    <button onClick={() => handleRevoke(q.id)} className="btn-icon btn-ghost text-red-500" title={t('qr.revoke')}>
                      <X className="h-3.5 w-3.5" />
                    </button>
                  ) : null}
                </div>
              ),
            },
          ]}
          data={invites}
          meta={meta}
          isLoading={loading}
          onPageChange={fetch}
        />
      )}

      <Modal isOpen={showCreate} onClose={() => { setShowCreate(false); resetForm() }} title={t('qr.createInviteTitle')} size="lg">
        <div className="space-y-3">
          <div className="rounded-lg bg-primary-50 dark:bg-primary-900/20 p-3 text-xs text-primary-700 dark:text-primary-400">
            <Info className="inline h-3 w-3 me-1" />
            {t('qr.inviteHelpText')}
          </div>
          {createError && <div className="rounded-lg bg-red-50 dark:bg-red-900/20 p-3 text-sm text-red-600 dark:text-red-400">{createError}</div>}

          {isGeneralSecretary ? (
            <div className="rounded-xl border border-border bg-surface-secondary p-4">
              <p className="font-medium">{t('qr.servantRegistrationQr')}</p>
              <p className="text-sm text-secondary">{t('qr.servantRegistrationQrDesc')}</p>

              {/* The stage selector decides the granted role. This is the UX
                  explanation only — the backend derives the role from the
                  persisted invitation purpose. */}
              <div className="mt-3 rounded-lg bg-primary-50 dark:bg-primary-900/20 p-3 text-xs text-primary-700 dark:text-primary-400">
                <Info className="inline h-3 w-3 me-1" />
                {t('qr.stageAdminInviteNotice')}
              </div>

              <div className="mt-3">
                <label htmlFor="servant-invite-stage" className="block text-xs font-medium text-secondary mb-1">
                  {t('qr.stageLabel')}
                </label>
                <select
                  id="servant-invite-stage"
                  value={servantStageId}
                  onChange={(e) => { setServantStageId(e.target.value ? Number(e.target.value) : ''); setCreateError('') }}
                  className="input-field w-full"
                  disabled={creating || structure.length === 0}
                >
                  <option value="">{t('qr.noStage')}</option>
                  {structure.map((stage) => (
                    <option key={stage.stage_id} value={stage.stage_id}>{stage.stage_name}</option>
                  ))}
                </select>
                <p className={`text-xs mt-1 ${servantStageId !== '' ? 'text-primary-600 dark:text-primary-400' : 'text-muted'}`}>
                  {servantStageId !== '' ? t('qr.stageAdminSelectedHelp') : t('qr.servantStageHelp')}
                </p>
              </div>

              <button onClick={() => handleCreate('admin_to_servant_invite')} disabled={creating} className="mt-3 w-full btn-primary btn-md">{creating ? <><Loader2 className="h-4 w-4 animate-spin inline me-2" />{t('qr.generating')}</> : t('qr.createServantInvite')}</button>
            </div>
          ) : (
            <>
              <div className="rounded-xl border border-border bg-surface-secondary p-4">
                <p className="font-medium">{t('qr.memberInvite')}</p>
                <p className="text-sm text-secondary">{t('qr.memberInviteDesc')}</p>
                <button onClick={() => handleCreate('servant_to_member_invite')} disabled={creating} className="mt-3 w-full btn-primary btn-md">{creating ? <><Loader2 className="h-4 w-4 animate-spin inline me-2" />{t('qr.generating')}</> : t('qr.createMemberInvite')}</button>
              </div>

              <div className="rounded-xl border border-border bg-surface-secondary p-4">
                <p className="font-medium">{t('qr.servantInvite')}</p>
                <p className="text-sm text-secondary">{t('qr.servantInviteDesc')}</p>

                <div className="mt-3">
                  <label htmlFor="servant-invite-class" className="block text-xs font-medium text-secondary mb-1">
                    {t('qr.classLabel')} <span className="text-danger">*</span>
                  </label>
                  <select
                    id="servant-invite-class"
                    value={servantClassId}
                    onChange={(e) => { setServantClassId(e.target.value ? Number(e.target.value) : ''); setCreateError('') }}
                    className="input-field w-full"
                    disabled={creating || structure.length === 0}
                  >
                    <option value="">{t('qr.selectClass')}</option>
                    {structure.map((stage) => (
                      <optgroup key={stage.stage_id} label={stage.stage_name}>
                        {stage.classes.map((c) => (
                          <option key={c.id} value={c.id}>{c.name}</option>
                        ))}
                      </optgroup>
                    ))}
                  </select>
                  <p className="text-xs text-muted mt-1">{t('qr.servantInviteClassHelp')}</p>
                </div>

                <button onClick={() => handleCreate('admin_to_servant_invite')} disabled={creating || servantClassId === ''} className="mt-3 w-full btn-primary btn-md">{creating ? <><Loader2 className="h-4 w-4 animate-spin inline me-2" />{t('qr.generating')}</> : t('qr.createServantInvite')}</button>
              </div>
            </>
          )}

          <div className="rounded-xl border border-border bg-surface-secondary p-4 space-y-4">
            <p className="font-medium">{t('qr.inviteSettings')}</p>

            <div>
              <label className="block text-xs font-medium text-secondary mb-1">{t('qr.maxUses')}</label>
              <input type="number" min="1" max="999999" value={maxUses} onChange={(e) => setMaxUses(e.target.value ? Number(e.target.value) : '')}
                placeholder={t('qr.maxUsesPlaceholder')} className="input-field" />
              <p className="text-xs text-muted mt-1">{t('qr.maxUsesHelp')}</p>
            </div>

            <div>
              <label className="block text-xs font-medium text-secondary mb-1">{t('qr.expiration')}</label>
              <select value={expiresIn} onChange={(e) => setExpiresIn(e.target.value)} className="input-field">
                <option value="24">{t('qr.expires24h')}</option>
                <option value="48">{t('qr.expires48h')}</option>
                <option value="72">{t('qr.expires72h')}</option>
                <option value="168">{t('qr.expires1w')}</option>
                <option value="720">{t('qr.expires30d')}</option>
              </select>
            </div>
          </div>

        </div>
      </Modal>

      <Modal isOpen={!!selectedUrl} onClose={handleCloseResult} title={t('qr.createdModalTitle')} size="lg">
        <div className="flex flex-col items-center space-y-4">
          {qrDataUrl && <img src={qrDataUrl} alt={t('common.qrCode')} className="aspect-square h-auto w-full max-w-64" />}
          <p className="text-sm text-secondary">{t('qr.sharePrompt')}</p>
          <div className="max-h-32 w-full overflow-y-auto rounded-lg bg-surface-secondary p-4 break-all">
            <code className="text-sm whitespace-pre-wrap break-all">{selectedUrl}</code>
          </div>
          <button onClick={() => { navigator.clipboard.writeText(selectedUrl ?? ''); toast.success(t('common.copied')); handleCloseResult() }} className="w-full btn-primary btn-md">
            <Copy className="h-4 w-4" /> {t('qr.copyUrl')}
          </button>
        </div>
      </Modal>
    </div>
  )
}
