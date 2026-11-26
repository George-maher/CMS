import { fmtDate } from '@/lib/dates'
import { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import toast from 'react-hot-toast'
import { Camera, X, CheckCircle, AlertCircle, ClipboardList, CloudOff } from 'lucide-react'
import CopyButton from '@/components/common/CopyButton'
import { useTheme } from '@/hooks/useTheme'
import { ctxOptionLabel } from '@/lib/contextLabels'
import { lookupByToken, recordAttendance, recordAttendanceByMemberId, getTodayAttendance, searchMembers } from '@/api/attendance'
import { listEvents } from '@/api/events'
import { getActiveContexts } from '@/api/attendanceContexts'
import { getMembers } from '@/api/users'
import type { AttendanceContext, Event, User } from '@/types'
import { logCatch } from '@/lib/debug'

export default function ServantScanQR() {
  const { t } = useTranslation()
  const { language } = useTheme()

  const [loading, setLoading] = useState(false)
  // `queued` is a deliberate third state: the write was NOT recorded (so it
  // is not a green success), but it was captured for replay (so it is not a
  // red failure either — see the offline-sentinel branch in confirmAttendance).
  const [result, setResult] = useState<{ success: boolean; queued?: boolean; message: string } | null>(null)
  const [cameraActive, setCameraActive] = useState(false)
  const [events, setEvents] = useState<Event[]>([])
  const [selectedEventId, setSelectedEventId] = useState<number | ''>('')
  const [contexts, setContexts] = useState<AttendanceContext[]>([])
  const [contextsLoading, setContextsLoading] = useState(true)
  const [members, setMembers] = useState<User[]>([])
  const [todayAttended, setTodayAttended] = useState<Set<number>>(new Set())
  const [pendingMember, setPendingMember] = useState<User | null>(null)
  const [pendingToken, setPendingToken] = useState<string | null>(null)
  const [pendingMemberId, setPendingMemberId] = useState<string | null>(null)
  const [confirmContextId, setConfirmContextId] = useState<number | ''>('')
  const [qrContextName, setQrContextName] = useState<string | null>(null)
  // Member search state
  const [searchQuery, setSearchQuery] = useState('')
  const [searchResults, setSearchResults] = useState<User[]>([])
  const [searchLoading, setSearchLoading] = useState(false)
  const [searchError, setSearchError] = useState<string | null>(null)
  const [searchDone, setSearchDone] = useState(false)
  const [membersSectionOpen, setMembersSectionOpen] = useState(false)
  const [membersLoaded, setMembersLoaded] = useState(false)

  const scannerRef = useRef<HTMLDivElement>(null)
  const html5QrCodeRef = useRef<{ stop: () => Promise<void> } | null>(null)
  const cameraActiveRef = useRef(false)
  const selectedEventIdRef = useRef<number | ''>('')

  useEffect(() => { cameraActiveRef.current = cameraActive }, [cameraActive])
  useEffect(() => { selectedEventIdRef.current = selectedEventId }, [selectedEventId])

  useEffect(() => {
    listEvents({ upcoming: true, active_only: true, per_page: 50 })
      .then((ev) => setEvents(ev.data ?? []))
      .catch((e) => logCatch('ScanQR.listEvents', e))

    getActiveContexts()
      .then((ctxs) => { setContexts(ctxs ?? []); setContextsLoading(false) })
      .catch((e) => { logCatch('ScanQR.getActiveContexts', e); setContextsLoading(false); toast.error(t('common.failedToLoad')) })

    return () => {
      if (html5QrCodeRef.current) { try { html5QrCodeRef.current.stop() } catch (e) { logCatch('ScanQR.stopScanner(cleanup)', e) }; html5QrCodeRef.current = null }
    }
  }, [t])

  useEffect(() => {
    if (membersSectionOpen && !membersLoaded) {
      getMembers()
        .then((m) => { setMembers(m ?? []); setMembersLoaded(true) })
        .catch((e) => logCatch('ScanQR.getMembers', e))
      getTodayAttendance()
        .then((today) => setTodayAttended(new Set(today.data?.map((a) => a.user?.id).filter(Boolean) ?? [])))
        .catch((e) => logCatch('ScanQR.getTodayAttendance', e))
    }
  }, [membersSectionOpen, membersLoaded])

  // Debounced member search
  useEffect(() => {
    const q = searchQuery.trim()
    if (q.length < 2) { setSearchResults([]); setSearchDone(false); setSearchError(null); return }
    setSearchLoading(true)
    setSearchError(null)
    const handle = setTimeout(() => {
      searchMembers(q)
        .then((res) => { setSearchResults(res.data ?? []); setSearchDone(true) })
        .catch((e) => { logCatch('ScanQR.searchMembers', e); setSearchError(t('attendance.searchFailed')); setSearchResults([]); setSearchDone(true) })
        .finally(() => setSearchLoading(false))
    }, 350)
    return () => clearTimeout(handle)
  }, [searchQuery, t])

  const confirmAttendance = async (token: string, memberId?: string) => {
    if (!confirmContextId) {
      setResult({ success: false, message: t('attendance.selectContextRequired') })
      return
    }
    setLoading(true)
    setResult(null)
    try {
      let res: { attendance: import('@/types').Attendance; points_earned: number }
      if (memberId) {
        res = await recordAttendanceByMemberId(
          memberId,
          confirmContextId,
          selectedEventIdRef.current || undefined,
          'id',
        )
      } else {
        res = await recordAttendance(
          token,
          confirmContextId,
          selectedEventIdRef.current || undefined,
          'qr',
        )
      }
      setResult({ success: true, message: `${t('attendance.attendanceRecorded')}! +${res.points_earned} ${t('common.points')}` })
      setPendingMember(null)
      setPendingToken(null)
      setPendingMemberId(null)
      setConfirmContextId('')
      setQrContextName(null)
      toast.success(`${t('attendance.attendanceRecorded')}! +${res.points_earned} ${t('common.points')}`)
      getTodayAttendance().then(today => {
        setTodayAttended(new Set(today.data.map((a) => a.user?.id).filter(Boolean)))
      }).catch((e) => logCatch('ScanQR.refreshTodayAttended', e))
    } catch (err: unknown) {
      // The API layer's offline-queue sentinel: the request interceptor took
      // ownership of the write and stored it in IndexedDB for replay. This is
      // neither a recorded success nor a failure — reporting
      // `attendance.failedToRecord` here (Phase 1C finding A-2) made the
      // servant see a red error, re-scan, and queue a SECOND copy of the same
      // attendance write. Instead: show a distinct "queued offline" state and
      // reset the flow exactly like a success does, so the confirm button
      // cannot be pressed again for the same member. The today-list refresh
      // is deliberately skipped: the write is not recorded yet, and the read
      // would fail while the device is offline anyway.
      if ((err as { __offline_queued?: boolean } | null)?.__offline_queued === true) {
        const msg = t('attendance.queuedOffline')
        setResult({ success: false, queued: true, message: msg })
        toast(msg, { icon: <CloudOff className="h-4 w-4" /> })
            setPendingMember(null)
        setPendingToken(null)
        setPendingMemberId(null)
        setConfirmContextId('')
        setQrContextName(null)
        return
      }

      const axiosErr = err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }
      let msg = axiosErr?.response?.data?.message || t('attendance.failedToRecord')
      if (axiosErr?.response?.data?.errors) { msg += ` ${Object.values(axiosErr.response.data.errors).flat().join(' ')}` }
      setResult({ success: false, message: msg })
      toast.error(msg)
    } finally { setLoading(false) }
  }

  const handleLookupAndConfirm = useCallback(async (token: string) => {
    setLoading(true)
    setResult(null)
    try {
      const result = await lookupByToken(token)
      const { member, attendance_context_id, attendance_context } = result

      if (attendance_context_id) {
        setConfirmContextId(attendance_context_id)
        setQrContextName(attendance_context?.name ?? null)
      } else {
        setQrContextName(null)
      }

      if (member) {
        setPendingMember(member)
        setPendingToken(token)
        setPendingMemberId(null)
        } else if (attendance_context_id) {
        const ctxName = attendance_context?.name || ''
        setResult({
          success: true,
          message: `${t('attendance.contextSetTo')} "${ctxName}". ${t('attendance.scanMemberNow')}`,
        })
        } else {
        throw new Error(t('attendance.memberNotFound'))
      }
    } catch (err: unknown) {
      const axiosErr = err as { response?: { data?: { message?: string } } }
      const msg = axiosErr?.response?.data?.message || t('attendance.memberNotFound')
      setResult({ success: false, message: msg })
      toast.error(msg)
    } finally { setLoading(false) }
  }, [t])


  const canUseCamera = () => !!(
    typeof navigator.mediaDevices?.getUserMedia === 'function' &&
    (window.isSecureContext || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1')
  )

  useEffect(() => {
    if (!cameraActive) return
    let cancelled = false
    const elementId = 'qr-reader'
    const initScanner = async () => {
      try {
        if (!canUseCamera()) {
          if (!navigator.mediaDevices?.getUserMedia) throw Object.assign(new Error(), { code: 'UNSUPPORTED' })
          throw Object.assign(new Error(), { code: 'HTTPS_REQUIRED' })
        }
        const { Html5Qrcode } = await import('html5-qrcode')
        if (cancelled) return
        await new Promise<void>(resolve => requestAnimationFrame(() => resolve()))
        if (cancelled) return
        const container = document.getElementById(elementId)
        if (!container) throw Object.assign(new Error('Container not found'), { code: 'NO_CONTAINER' })
        container.innerHTML = ''
        container.style.minHeight = '300px'
        let cameraId: string | undefined
        try {
            const cameras: { id: string; label: string }[] = await Html5Qrcode.getCameras()
          if (cameras && cameras.length > 0) {
            const back = cameras.find((c: { id: string; label: string }) => c.label.toLowerCase().includes('back') || c.label.toLowerCase().includes('environment'))
            const front = cameras.find((c: { id: string; label: string }) => c.label.toLowerCase().includes('front') || c.label.toLowerCase().includes('user'))
            cameraId = back?.id || front?.id || cameras[0]!.id
          }
        } catch (e) { logCatch('ScanQR.getCameras', e) }
        if (cancelled) return
        const scanner = new Html5Qrcode(elementId)
        html5QrCodeRef.current = scanner
        await scanner.start(
          cameraId ? { facingMode: 'environment' } : { facingMode: 'environment' },
          { fps: 5, qrbox: (viewfinderWidth: number, viewfinderHeight: number) => { const minDim = Math.min(viewfinderWidth, viewfinderHeight); const size = Math.max(180, Math.min(minDim * 0.75, 300)); return { width: size, height: size } } },
          async (decodedText: string) => {
            if (cancelled || !cameraActiveRef.current) return
            try { await scanner.stop() } catch (e) { logCatch('ScanQR.scannerStop(onDecode)', e) }
            html5QrCodeRef.current = null
            setCameraActive(false)
            handleLookupAndConfirm(decodedText)
          },
          () => {},
        )
      } catch (err: unknown) {
        if (cancelled) return; setCameraActive(false)
        const code = (err as Record<string, unknown>).code as string | undefined
        const errName = (err as DOMException)?.name ?? ''
        const errMsg = (err as Error)?.message ?? ''
        const isNotAllowed = errName === 'NotAllowedError' || errMsg.includes('Permission denied')
        const isNotFound = code === 'NO_CAMERA' || code === 'NO_CONTAINER' || errName === 'NotFoundError' || errMsg.includes('no camera')
        const msg = isNotAllowed ? t('common.cameraPermissionDenied') : isNotFound ? t('common.cameraNotFound') : t('common.cameraFailed')
        setResult({ success: false, message: msg })
      }
    }
    initScanner()
    return () => { cancelled = true; if (html5QrCodeRef.current) { try { html5QrCodeRef.current.stop() } catch (e) { logCatch('ScanQR.scannerCleanup', e) }; html5QrCodeRef.current = null } }
  }, [cameraActive, handleLookupAndConfirm, t])

  const startScanner = async () => {
    setResult(null)
    if (!canUseCamera()) {
      if (!navigator.mediaDevices?.getUserMedia) { setResult({ success: false, message: t('common.cameraUnsupported') }); return }
      setResult({ success: false, message: t('common.cameraRequiresHttps') }); return
    }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ video: true })
      stream.getTracks().forEach(t => t.stop())
    } catch (err: unknown) {
      logCatch('ScanQR.startScanner.getUserMedia', err)
      const errName = (err as DOMException)?.name ?? ''
      if (errName === 'NotAllowedError') { setResult({ success: false, message: t('common.cameraPermissionDenied') }); return }
    }
    setCameraActive(true)
  }

  const stopScanner = async () => {
    if (html5QrCodeRef.current) { try { await html5QrCodeRef.current.stop() } catch (e) { logCatch('ScanQR.stopScanner', e) }; html5QrCodeRef.current = null }
    setCameraActive(false)
  }


  return (
    <div className="mx-auto max-w-lg space-y-4">
      <div className="card p-5">
        <h2 className="text-lg font-semibold">{t('attendance.recordAttendance')}</h2>
        <p className="mt-1 text-sm text-secondary">{t('attendance.scanQRPrompt')}</p>

        <div className="mt-4 space-y-3">
          <div>
            <label className="label">
              {t('context.context')} <span className="text-danger">*</span>
            </label>
            <select
              value={confirmContextId}
              onChange={(e) => setConfirmContextId(e.target.value ? Number(e.target.value) : '')}
              className="input-field"
              disabled={contextsLoading}
            >
              {contextsLoading ? (
                <option value="">{t('common.loading')}...</option>
              ) : (
                <>
                  <option value="">{t('attendance.selectContext')}</option>
                  {contexts.map((ctx) => (
                    <option key={ctx.id} value={ctx.id}>{ctxOptionLabel(ctx, language)}</option>
                  ))}
                </>
              )}
            </select>
          </div>

          {events.length > 0 && (
            <div>
              <label className="label">{t('attendance.linkToEvent')}</label>
              <select value={selectedEventId} onChange={(e) => setSelectedEventId(e.target.value ? Number(e.target.value) : '')}
                className="input-field">
                <option value="">{t('attendance.noEvent')}</option>
                {events.map((event) => (<option key={event.id} value={event.id}>{event.name}{event.event_date ? ` — ${fmtDate(new Date(event.event_date))}` : ''}</option>))}
              </select>
            </div>
          )}


        </div>
      </div>

      {!cameraActive ? (
        <div className="card p-5">
          <button onClick={startScanner} disabled={loading}
            className="btn-primary btn-md w-full">
            <Camera className="h-5 w-5" /> {t('attendance.openCamera')}
          </button>
        </div>
      ) : (
        <div className="card p-5">
          <div id="qr-reader" ref={scannerRef} className="mx-auto w-full max-w-md overflow-hidden rounded-lg" />
          <button onClick={stopScanner} className="btn-danger btn-md w-full mt-3">
            <X className="h-4 w-4" /> {t('attendance.cancelScan')}
          </button>
        </div>
      )}


        <div className="card p-5 space-y-4">
          <h3 className="font-semibold">{t('attendance.searchMemberByName')}</h3>
          <div>
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder={t('attendance.searchMemberPlaceholder')}
              className="input-field"
            />
          </div>
          {searchLoading && (
            <p className="text-sm text-secondary">{t('common.loading')}...</p>
          )}
          {searchError && (
            <p className="text-sm text-danger">{searchError}</p>
          )}
          {!searchLoading && searchDone && searchResults.length === 0 && (
            <p className="text-sm text-muted">{t('attendance.noMembersFound')}</p>
          )}
          {searchResults.length > 0 && (
            <div className="space-y-2 max-h-72 overflow-y-auto">
              {searchResults.map((m) => {
                return (
                  <button
                    key={m.id}
                    type="button"
                    onClick={() => {
                      setPendingMember(m)
                      setPendingMemberId(m.member_id ?? null)
                      setPendingToken(null)
                      setSearchQuery('')
                      setSearchResults([])
                      setSearchDone(false)
                    }}
                    className="w-full text-start flex items-center gap-3 rounded-lg border border-border px-3 py-2.5 hover:bg-surface-secondary transition-colors"
                  >
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-primary-100 dark:bg-primary-900/30 text-sm font-bold text-primary-700 dark:text-primary-300 overflow-hidden">
                      {m.avatar ? <img src={m.avatar} alt="" className="h-full w-full object-cover" /> : m.name.charAt(0).toUpperCase()}
                    </div>
                    <div className="min-w-0 flex-1">
                      <p className="font-medium text-sm truncate">{m.name}</p>
                      <p className="text-xs text-secondary truncate">
                        {m.classe?.name ? `${m.classe.name}` : ''}{m.stage?.name ? ` · ${m.stage.name}` : ''}
                      </p>
                      {m.member_id && <p className="text-xs text-muted font-mono">{m.member_id}</p>}
                    </div>
                  </button>
                )
              })}
            </div>
          )}
        </div>

        {result && (
          <div className={`mt-4 rounded-lg p-4 text-sm flex items-center gap-2 ${
            result.queued
              ? 'bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400'
              : result.success ? 'bg-green-50 dark:bg-green-900/20 text-green-700 dark:text-green-400' : 'bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400'
          }`}>
            {result.queued ? <CloudOff className="h-5 w-5 shrink-0" /> : result.success ? <CheckCircle className="h-5 w-5 shrink-0" /> : <AlertCircle className="h-5 w-5 shrink-0" />}
            {result.message}
          </div>
        )}

      {pendingMember && (pendingToken || pendingMemberId || pendingMember.member_id) && (
        <div className="card border-l-4 border-l-primary-500 p-5">
          <h3 className="font-semibold">{t('attendance.confirmAttendance')}</h3>
          <div className="mt-3 flex items-center gap-4 rounded-lg bg-surface-secondary p-4">
            <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-primary-100 dark:bg-primary-900/30 text-lg font-bold text-primary-700 dark:text-primary-300">
              {pendingMember.name.charAt(0).toUpperCase()}
            </div>
            <div className="min-w-0 flex-1">
              <p className="font-medium truncate">{pendingMember.name}</p>
              {pendingMember.classe && <p className="text-sm text-secondary">{pendingMember.classe.name}</p>}
              {pendingMember.member_id && (
                <p className="flex items-center gap-1 text-xs text-muted font-mono">
                  {pendingMember.member_id}
                  <CopyButton value={pendingMember.member_id} iconSize={12} />
                </p>
              )}
            </div>
          </div>
          {qrContextName && (
            <div className="mt-3 flex items-center gap-2 rounded-lg bg-primary-50 dark:bg-primary-900/20 px-4 py-2.5 text-sm text-primary-700 dark:text-primary-300">
              <ClipboardList className="h-4 w-4 shrink-0" />
              <span className="font-medium">{t('attendance.contextFromQR')}:</span>
              <span className="font-semibold">{language === 'ar' ? (contexts.find(c => c.id === confirmContextId)?.name_ar || qrContextName) : qrContextName}</span>
            </div>
          )}
          <div className="mt-4">
            <label className="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-secondary">
              {t('context.context')} <span className="text-danger">*</span>
            </label>
            <select
              value={confirmContextId}
              onChange={(e) => setConfirmContextId(e.target.value ? Number(e.target.value) : '')}
              className="input-field"
            >
              <option value="">{t('attendance.selectContext')}</option>
              {contexts.map((ctx) => (
                <option key={ctx.id} value={ctx.id}>{ctxOptionLabel(ctx, language)}</option>
              ))}
            </select>
          </div>
          <div className="mt-4 space-y-3">
            <div className="flex flex-col gap-2 sm:flex-row">
              <button onClick={() => { setPendingMember(null); setPendingToken(null); setPendingMemberId(null); setConfirmContextId(''); setQrContextName(null) }}
                className="btn-secondary btn-md flex-1">
                {t('common.cancel')}
              </button>
              <button onClick={() => confirmAttendance(pendingToken ?? '', (pendingMemberId ?? pendingMember?.member_id) ?? undefined)} disabled={loading || !confirmContextId || !(pendingToken || pendingMemberId || pendingMember?.member_id)}
                className="btn-primary btn-md flex-1">
                {loading ? t('common.saving') : t('attendance.confirmAttendance')}
              </button>
            </div>
          </div>
        </div>
      )}

      <div className="card p-5">
        <button
          type="button"
          onClick={() => setMembersSectionOpen(!membersSectionOpen)}
          className="w-full text-start cursor-pointer"
        >
          <div className="flex items-center justify-between">
            <div>
              <h3 className="font-semibold">{t('attendance.myMembersToday')}</h3>
              <p className="mt-1 text-sm text-secondary">{membersLoaded ? `${members.length} ${t('dashboard.myMembers')}` : t('common.loading')}</p>
            </div>
            <span className="text-xs text-muted">{membersSectionOpen ? t('common.hide') : t('common.show')}</span>
          </div>
        </button>
        {membersSectionOpen && (
          <div className="mt-4 space-y-2">
            {members.length === 0 ? (
              <p className="text-sm text-muted">{t('attendance.noMembersAssigned')}</p>
            ) : (
              members
                .map((member) => {
                const present = todayAttended.has(member.id)
                return (
                  <div key={member.id} className="flex items-center justify-between rounded-lg border border-border px-4 py-2.5">
                    <div className="min-w-0 flex-1">
                      <span className="text-sm font-medium truncate block">{member.name}</span>
                      {member.classe && <span className="text-xs text-muted">{member.classe.name}</span>}
                    </div>
                    <span className={`shrink-0 text-xs font-semibold ${present ? 'text-success' : 'text-secondary'}`}>
                      {present ? t('attendance.present') : '—'}
                    </span>
                  </div>
                )
              })
            )}
          </div>
        )}
      </div>
    </div>
  )
}
