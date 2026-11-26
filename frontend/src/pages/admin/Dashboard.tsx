import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Users, Cross } from 'lucide-react'
import StatCard from '@/components/common/StatCard'
import LoadingSpinner from '@/components/common/LoadingSpinner'
import MotionDiv from '@/components/common/MotionDiv'
import { getDashboardStats } from '@/api/dashboard'
import { logCatch } from '@/lib/debug'

/*
 * General Secretary dashboard (`admin` and `assistant_admin`).
 *
 * This surface intentionally renders only the non-attendance KPI row and the
 * system overview. The Daily Verse banner, the points leaderboard, the
 * "Today's Attendance" KPI card and the "Total Attendances" row were removed
 * from this dashboard only: the verse/leaderboard widgets are still rendered
 * by the stage-admin and servant dashboards, and those data calls are no
 * longer issued here. The absent-members, attendance and feedback capabilities
 * remain standalone pages, hidden from this role in the UI (see
 * `@/lib/generalSecretaryAccess`).
 *
 * Both roles are routed to this same component (see App.tsx), so they can
 * never drift apart.
 */
export default function AdminDashboard() {
  const { t } = useTranslation()
  const [memberStats, setMemberStats] = useState({ total_members: 0, active_members: 0, total_points: 0 })
  const [servantSummary, setServantSummary] = useState({ total_servants: 0, total_members_managed: 0 })
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    getDashboardStats()
      .catch((e) => { logCatch('AdminDashboard.getDashboardStats', e); return { total_members: 0, active_members: 0, total_attendances: 0, total_points: 0, total_servants: 0, total_members_managed: 0 } })
      .then((stats) => {
        setMemberStats({ total_members: stats.total_members, active_members: stats.active_members, total_points: stats.total_points })
        setServantSummary({ total_servants: stats.total_servants, total_members_managed: stats.total_members_managed })
      })
      .finally(() => setLoading(false))
  }, [])

  if (loading) return <LoadingSpinner className="py-20" />

  return (
    <div className="space-y-6">
      <MotionDiv animation="fade-in-up" delay={50}>
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 stagger-children">
          <StatCard title={t('dashboard.totalMembers')} value={memberStats.total_members} subtitle={t('dashboard.registered')} icon={<Users className="h-5 w-5" />} color="gold" delay={0} />
          <StatCard title={t('dashboard.activeMembers')} value={memberStats.active_members} subtitle={t('dashboard.currentlyActive')} icon={<Cross className="h-5 w-5" />} color="navy" delay={50} />
          <StatCard title={t('dashboard.totalServants')} value={servantSummary.total_servants} subtitle={`${servantSummary.total_members_managed} ${t('dashboard.myMembers')}`} icon={<Users className="h-5 w-5" />} color="primary" delay={100} />
        </div>
      </MotionDiv>

      <MotionDiv animation="fade-in-up" delay={100}>
        <div className="glass-card-solid p-6">
          <h2 className="section-title mb-4 flex items-center gap-2">
            <Cross className="h-5 w-5 gold-text" />
            {t('dashboard.systemOverview')}
          </h2>
          <div className="space-y-4">
            <div className="flex justify-between border-b border-border pb-2.5">
              <span className="text-sm text-secondary">{t('dashboard.totalPointsAwarded')}</span>
              <span className="font-semibold text-lg">{memberStats.total_points}</span>
            </div>
            <div className="flex justify-between border-b border-border pb-2.5">
              <span className="text-sm text-secondary">{t('dashboard.avgMembersPerServant')}</span>
              <span className="font-semibold text-lg">
                {servantSummary.total_servants > 0 ? (servantSummary.total_members_managed / servantSummary.total_servants).toFixed(1) : '0'}
              </span>
            </div>
            <div className="flex justify-between pb-2.5">
              <span className="text-sm text-secondary">{t('dashboard.activeMemberRate')}</span>
              <span className="font-semibold text-lg">
                {memberStats.total_members > 0 ? ((memberStats.active_members / memberStats.total_members) * 100).toFixed(0) + '%' : '0%'}
              </span>
            </div>
          </div>
        </div>
      </MotionDiv>
    </div>
  )
}
