import { fmtDateTime } from '@/lib/dates'
import { useCallback, useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import type { EventViewer, PaginationMeta } from '@/types'
import Badge from '@/components/common/Badge'
import DataTable from '@/components/common/DataTable'
import ErrorState from '@/components/common/ErrorState'
import LoadingSpinner from '@/components/common/LoadingSpinner'
import type { Column } from '@/components/common/DataTable'
import { getEventRecipients } from '@/api/events'
import { logCatch } from '@/lib/debug'

interface ActivityManagementProps {
  eventId: number
}

interface EventViewSummary {
  event_id: number
  total_views: number
  total_target_members: number
  view_percentage: number
  not_viewed_count: number
}

type AudienceStatus = 'all' | 'viewed' | 'not_viewed'

const TABS: { key: AudienceStatus; labelKey: string }[] = [
  { key: 'all', labelKey: 'activity.allRecipients' },
  { key: 'viewed', labelKey: 'activity.viewed' },
  { key: 'not_viewed', labelKey: 'activity.notViewed' },
]

export default function ActivityManagement({ eventId }: ActivityManagementProps) {
  const { t } = useTranslation()
  const [status, setStatus] = useState<AudienceStatus>('all')
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [page, setPage] = useState(1)
  const [rows, setRows] = useState<EventViewer[]>([])
  const [meta, setMeta] = useState<PaginationMeta>({ current_page: 1, last_page: 1, per_page: 15, total: 0 })
  const [summary, setSummary] = useState<EventViewSummary | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState(false)

  useEffect(() => {
    const id = window.setTimeout(() => {
      setDebouncedSearch(search.trim())
      setPage(1)
    }, 300)
    return () => window.clearTimeout(id)
  }, [search])

  const load = useCallback(async () => {
    setLoading(true)
    setError(false)
    try {
      const res = await getEventRecipients(eventId, {
        status,
        search: debouncedSearch || undefined,
        page,
        per_page: 15,
      })
      setRows(res.data)
      setMeta(res.meta)
      setSummary(res.summary)
    } catch (err) {
      logCatch('ActivityManagement.load', err)
      setError(true)
    } finally {
      setLoading(false)
    }
  }, [eventId, status, debouncedSearch, page])

  useEffect(() => {
    void load()
  }, [load])

  const changeStatus = (next: AudienceStatus) => {
    setStatus(next)
    setPage(1)
  }

  const columns: Column<EventViewer>[] = [
    { key: 'name', header: t('activity.user'), render: (v) => <span className="font-medium">{v.name}</span> },
    { key: 'classe', header: t('activity.class'), render: (v) => v.classe ? (
      <span className="text-sm text-secondary">{v.classe.name}</span>
    ) : (
      <span className="text-sm text-muted">{t('activity.noClass')}</span>
    ) },
    { key: 'status', header: t('common.status'), render: (v) => (
      <Badge variant={v.has_viewed ? 'success' : 'warning'}>
        {v.has_viewed ? t('activity.viewed') : t('activity.notViewed')}
      </Badge>
    ) },
    { key: 'viewedAt', header: t('activity.viewedAt'), render: (v) => v.viewed_at ? (
      <span className="text-sm text-muted">{fmtDateTime(new Date(v.viewed_at))}</span>
    ) : (
      <span className="text-sm text-muted">-</span>
    ) },
  ]

  if (error && !loading) {
    return (
      <ErrorState
        title={t('common.failedToLoad')}
        message={t('activity.loadFailed')}
        onRetry={() => void load()}
      />
    )
  }

  return (
    <div className="space-y-4">
      {/* Summary cards */}
      {summary && (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div className="card p-3 text-center">
            <p className="text-2xl font-bold">{summary.total_target_members}</p>
            <p className="text-xs text-muted mt-1">{t('activity.targetedRecipients')}</p>
          </div>
          <div className="card p-3 text-center">
            <p className="text-2xl font-bold text-success-dark">{summary.total_views}</p>
            <p className="text-xs text-muted mt-1">{t('activity.viewed')}</p>
          </div>
          <div className="card p-3 text-center">
            <p className="text-2xl font-bold text-warning-dark">{summary.not_viewed_count}</p>
            <p className="text-xs text-muted mt-1">{t('activity.notViewed')}</p>
          </div>
          <div className="card p-3 text-center">
            <p className="text-2xl font-bold">{summary.view_percentage}%</p>
            <p className="text-xs text-muted mt-1">{t('activity.viewingPercentage')}</p>
          </div>
        </div>
      )}

      {/* Controls */}
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="flex gap-2">
          {TABS.map((tabItem) => (
            <button
              key={tabItem.key}
              onClick={() => changeStatus(tabItem.key)}
              className={`btn-sm ${status === tabItem.key ? 'btn-primary' : 'btn-secondary'}`}
            >
              {t(tabItem.labelKey)}
            </button>
          ))}
        </div>
        <input
          type="search"
          placeholder={t('activity.search')}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="input-field sm:w-64"
        />
      </div>

      {/* Table */}
      {loading ? (
        <LoadingSpinner className="py-12" />
      ) : (
        <DataTable
          data={rows}
          columns={columns}
          meta={meta}
          isLoading={false}
          onPageChange={(p) => setPage(p)}
          emptyMessage={t('common.noData')}
        />
      )}
    </div>
  )
}