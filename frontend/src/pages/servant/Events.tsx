import { fmtDate } from '@/lib/dates'
import { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useNavigate } from 'react-router-dom'
import toast from 'react-hot-toast'
import { Plus } from 'lucide-react'
import Badge from '@/components/common/Badge'
import DataTable from '@/components/common/DataTable'
import EventDetailModal from '@/components/common/EventDetailModal'
import ImageUpload from '@/components/common/ImageUpload'
import ImageWithFallback from '@/components/common/ImageWithFallback'
import Modal from '@/components/common/Modal'
import { useAuth } from '@/hooks/useAuth'
import type { Column } from '@/components/common/DataTable'
import type { Event } from '@/types'
import { listEvents, getEvent, createEvent, updateEvent, deleteEvent } from '@/api/events'
import { getMyClasses } from '@/api/structure'
import { logCatch } from '@/lib/debug'
import { canManageEvents, eventManagementPath } from '@/lib/roles'

/**
 * Audience selector for stage-scoped actors.
 *
 * - `own`   → the classes the servant is explicitly responsible for.
 * - `stage` → every class of the servant's stage. The backend resolves the
 *             class list from the authenticated actor; this screen never sends
 *             class ids for it, so the audience cannot be widened client-side.
 */
type AudienceScope = 'own' | 'stage'

interface EventForm { name: string; type: string; image: string | File; description: string; event_date: string; location: string; class_id: string; target_class_ids: number[]; audience: AudienceScope }
const emptyForm: EventForm = { name: '', type: 'service', image: '', description: '', event_date: '', location: '', class_id: '', target_class_ids: [], audience: 'own' }

export default function ServantEvents() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const { user } = useAuth()
  // The backend rejects every event endpoint for roles outside the stage tier;
  // this guard only keeps the page from rendering (and from firing requests).
  const canManage = canManageEvents(user?.role)

  const columns: Column<Event>[] = [
    { key: 'image', header: '', render: (e) => e.image ? (
      <ImageWithFallback src={e.image} alt={e.name} className="h-10 w-16 rounded object-cover" />
    ) : <div className="h-10 w-16 rounded bg-surface-tertiary" /> },
    { key: 'name', header: t('events.eventName'), render: (e) => <span className="font-medium">{e.name}</span> },
    { key: 'type', header: t('events.eventType'), render: (e) => <Badge variant="info">{e.type_label}</Badge> },
    { key: 'event_date', header: t('events.eventDate'), render: (e) => e.event_date ? fmtDate(new Date(e.event_date)) : '-' },
    { key: 'location', header: t('events.location') },
    { key: 'classe', header: t('events.target'), render: (e) => e.classe?.name ?? t('events.allClasses') },
  ]
  const [events, setEvents] = useState<Event[]>([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 15, total: 0 })
  const [loading, setLoading] = useState(true)
  const hasLoadedRef = useRef(false)
  const [showModal, setShowModal] = useState(false)
  const [editing, setEditing] = useState<Event | null>(null)
  const [classes, setClasses] = useState<{ id: number; name: string }[]>([])
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [form, setForm] = useState<EventForm>(emptyForm)
  const [viewing, setViewing] = useState<Event | null>(null)
  const [viewLoading, setViewLoading] = useState(false)

  const handleView = async (id: number) => {
    setViewLoading(true)
    try { setViewing(await getEvent(id)) }
    catch (e) { logCatch('ServantEvents.getEvent', e); toast.error(t('common.loading')) }
    finally { setViewLoading(false) }
  }

  const fetch = useCallback(async (page = 1, showSpinner = false) => {
    if (!canManageEvents(user?.role)) return
    if (showSpinner) setLoading(true)
    // Stage-wide list: the backend filters by the servant's authorized stage,
    // so this shows every event of the stage, not only the ones where the
    // servant is the responsible servant (that stays at /servant/my-assigned-events).
    try { const res = await listEvents({ page, per_page: 15, upcoming: false }); setEvents(res.data); setMeta(res.meta) }
    finally { setLoading(false); hasLoadedRef.current = true }
  }, [user?.role])

  useEffect(() => {
    if (!canManage) return
    fetch()
    // The servant's own classes: the "own" audience can only ever contain
    // these. A stage-wide audience deliberately does not need this list — the
    // backend resolves every class of the actor's stage itself.
    getMyClasses()
      .then(setClasses)
      .catch((e) => logCatch('ServantEvents.getMyClasses', e))
  }, [canManage, fetch])

  const ownClassIds = classes.map((c) => c.id)

  /**
   * Restore the audience mode of an existing event. If it targets a class the
   * servant does not personally serve, it was a stage-wide (or stage-admin)
   * audience; otherwise it is an "own classes" event.
   */
  const audienceFor = (event: Event): AudienceScope => {
    const targetIds = event.target_classes?.map((c) => c.id) ?? []
    if (targetIds.length === 0) return 'own'
    return targetIds.every((id) => ownClassIds.includes(id)) ? 'own' : 'stage'
  }

  const openCreate = () => {
    setEditing(null)
    const now = new Date(); now.setMinutes(now.getMinutes() - now.getTimezoneOffset())
    setForm({ ...emptyForm, event_date: now.toISOString().slice(0, 16), target_class_ids: [...ownClassIds] })
    setError(''); setShowModal(true)
  }

  const openEdit = (event: Event) => {
    setEditing(event)
    setForm({
      name: event.name,
      type: event.type,
      image: event.image ?? '',
      description: event.description ?? '',
      event_date: event.event_date ? event.event_date.slice(0, 16) : '',
      location: event.location ?? '',
      class_id: event.class_id?.toString() ?? '',
      target_class_ids: event.target_classes?.map(c => c.id) ?? [],
      audience: audienceFor(event),
    })
    setError(''); setShowModal(true)
  }

  const handleSave = async () => {
    setSaving(true); setError('')
    try {
      // Ownership is server-derived; a church-wide event is outside a stage
      // actor's authority and the backend rejects it.
      const payload: Record<string, unknown> = { name: form.name, type: form.type, description: form.description, location: form.location || null, is_active: true, is_all_classes: false }
      // The backend requires a Responsible Servant for Conference/Trip events.
      // A servant creating an event is responsible for it themselves.
      if (['conference', 'trip'].includes(form.type)) {
        if (!user?.id) { setError(t('eventMgmt.responsibleServantRequired')); return }
        payload.responsible_servant_id = user.id
      }
      if (form.audience === 'stage') {
        // The server expands this to every class of the actor's own stage.
        payload.audience_scope = 'stage'
      } else {
        payload.audience_scope = 'own'
        payload.class_id = form.class_id ? Number(form.class_id) : null
        if (form.target_class_ids.length > 0) payload.target_class_ids = form.target_class_ids
      }
      if (form.event_date) payload.event_date = new Date(form.event_date).toISOString()
      if (form.image instanceof File) { payload.image = form.image }
      else if (editing && (form.image === '' || form.image === null)) { payload.remove_image = true }
      if (editing) { await updateEvent(editing.id, payload) } else { await createEvent(payload) }
      setShowModal(false); fetch(); toast.success(editing ? t('common.update') : t('common.create'))
    } catch (err: unknown) {
      const msg = (err as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } })?.response?.data
      setError(msg?.errors ? Object.values(msg.errors).flat().join(', ') : msg?.message || t('common.loading'))
    } finally { setSaving(false) }
  }

  const handleDelete = async (id: number) => {
    if (window.confirm(t('events.deleteConfirm'))) {
      try { await deleteEvent(id); fetch(); toast.success(t('common.delete')) }
      catch (e) { logCatch('ServantEvents.deleteEvent', e); toast.error(t('common.saving')) }
    }
  }

  // Defence in depth: the backend rejects every event endpoint for non-stage
  // roles, and this page simply does not render for them.
  if (!canManage) return null

  return (
    <div className="space-y-4">
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <p className="text-sm text-secondary">{meta.total} {t('events.events')}</p>
        <button onClick={openCreate} className="btn-primary btn-md self-start sm:self-auto">
          <Plus className="h-4 w-4" /> {t('events.createEvent')}
        </button>
      </div>

      <DataTable columns={[...columns, { key: 'actions', header: '', render: (e) => (
        <div className="flex gap-2">
          <button onClick={() => navigate(eventManagementPath(user?.role, e.id))} className="btn-ghost btn-sm text-primary-500">{t('eventMgmt.tabOverview')}</button>
          <button onClick={() => handleView(e.id)} disabled={viewLoading} className="btn-ghost btn-sm">{t('common.view')}</button>
          <button onClick={() => openEdit(e)} className="btn-ghost btn-sm text-primary-500">{t('common.edit')}</button>
          <button onClick={() => handleDelete(e.id)} className="btn-ghost btn-sm text-red-500">{t('common.delete')}</button>
        </div>
      )}]} data={events} meta={meta} isLoading={loading} onPageChange={fetch} />

      <Modal isOpen={showModal} onClose={() => setShowModal(false)} title={editing ? t('events.editEvent') : t('events.createEvent')}
        footer={
          <div className="flex gap-3 w-full">
            <button onClick={() => setShowModal(false)} className="flex-1 btn-secondary btn-md">{t('common.cancel')}</button>
            <button onClick={handleSave} disabled={saving} className="flex-1 btn-primary btn-md">
              {saving ? t('common.saving') : (editing ? t('common.update') : t('common.create'))}
            </button>
          </div>
        }>
        <div className="space-y-3">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <input placeholder={t('events.eventName')} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })}
              className="input-field" />
            <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })}
              className="input-field">
              <option value="service">{t('events.type_service')}</option>
              <option value="conference">{t('events.type_conference')}</option>
              <option value="trip">{t('events.type_trip')}</option>
              <option value="meeting">{t('events.type_meeting')}</option>
              <option value="other">{t('events.type_other')}</option>
            </select>
          </div>
          {['conference', 'trip'].includes(form.type) && (
            <p className="rounded-lg bg-blue-50 dark:bg-blue-900/20 p-2 text-xs text-secondary">
              {t('eventMgmt.youAreResponsible')}
            </p>
          )}
          <ImageUpload value={form.image} onChange={(file) => setForm({ ...form, image: file ?? '' })} />
          <textarea placeholder={t('events.description')} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })}
            className="input-field" rows={2} />
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <input type="datetime-local" value={form.event_date} onChange={(e) => setForm({ ...form, event_date: e.target.value })}
              className="input-field" />
            <input placeholder={t('events.location')} value={form.location} onChange={(e) => setForm({ ...form, location: e.target.value })}
              className="input-field" />
          </div>
          <fieldset>
            <legend className="label">{t('events.target')}</legend>
            <div className="grid gap-2 sm:grid-cols-2">
              <label className={`flex cursor-pointer items-start gap-2 rounded-lg border p-3 transition-colors ${form.audience === 'own' ? 'border-primary-500 bg-primary-50 dark:bg-primary-900/20' : 'border-border'}`}>
                <input type="radio" name="audience" value="own" className="mt-0.5"
                  checked={form.audience === 'own'}
                  onChange={() => setForm({ ...form, audience: 'own', target_class_ids: form.target_class_ids.filter(id => ownClassIds.includes(id)) })} />
                <span className="min-w-0">
                  <span className="block text-sm font-medium">{t('events.audienceOwn')}</span>
                  <span className="block text-xs text-secondary">{t('events.audienceOwnDesc')}</span>
                </span>
              </label>
              <label className={`flex cursor-pointer items-start gap-2 rounded-lg border p-3 transition-colors ${form.audience === 'stage' ? 'border-primary-500 bg-primary-50 dark:bg-primary-900/20' : 'border-border'}`}>
                <input type="radio" name="audience" value="stage" className="mt-0.5"
                  checked={form.audience === 'stage'}
                  onChange={() => setForm({ ...form, audience: 'stage', target_class_ids: [] })} />
                <span className="min-w-0">
                  <span className="block text-sm font-medium">{t('events.audienceStage')}</span>
                  <span className="block text-xs text-secondary">{t('events.audienceStageDesc')}</span>
                </span>
              </label>
            </div>
          </fieldset>

          {form.audience === 'own' && (
            classes.length > 0 ? (
              <div className="space-y-2">
                <div className="flex gap-2">
                  <button type="button" className="btn-secondary btn-sm" onClick={() => setForm({ ...form, target_class_ids: [...new Set(classes.map((c) => c.id))] })}>
                    {t('events.selectAllClasses')}
                  </button>
                  <button type="button" className="btn-secondary btn-sm" onClick={() => setForm({ ...form, target_class_ids: [] })}>
                    {t('events.deselectAllClasses')}
                  </button>
                </div>
                <div className="space-y-1 max-h-32 overflow-y-auto border border-border rounded-lg p-2">
                  {classes.map((c) => (
                    <label key={c.id} className="flex items-center gap-2 text-sm py-0.5">
                      <input type="checkbox" checked={form.target_class_ids.includes(c.id)}
                        onChange={(e) => {
                          if (e.target.checked) {
                            setForm({ ...form, target_class_ids: [...form.target_class_ids, c.id] })
                          } else {
                            setForm({ ...form, target_class_ids: form.target_class_ids.filter(id => id !== c.id) })
                          }
                        }} />
                      {c.name}
                    </label>
                  ))}
                </div>
              </div>
            ) : (
              <p className="text-sm text-secondary">{t('structure.noClasses')}</p>
            )
          )}

          {form.audience === 'stage' && (
            <p className="rounded-lg bg-blue-50 dark:bg-blue-900/20 p-2 text-xs text-secondary">
              {t('events.audienceStageHint')}
            </p>
          )}
          {error && <div className="form-error">{error}</div>}
        </div>
      </Modal>

      <EventDetailModal event={viewing} isOpen={viewing !== null} onClose={() => setViewing(null)} />
    </div>
  )
}
