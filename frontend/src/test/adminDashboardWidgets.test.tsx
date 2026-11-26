/**
 * General Secretary dashboard contract.
 *
 * The `admin` and `assistant_admin` dashboards must NOT render the daily-verse
 * banner, the points leaderboard, the "Today's Attendance" KPI or the
 * "Total Attendances" row — and must not even request their data: those
 * sections were removed from this surface only. The same features stay on the
 * stage-admin and servant dashboards, and every feature page
 * (absent-members, attendance, feedback, leaderboard, verses) remains routed
 * behind a role guard — so hiding a widget must not delete the capability.
 *
 * Both roles are mounted from the same component (`App.tsx`), which is why the
 * equality test below is possible without rendering the whole router.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, render, screen } from '@testing-library/react'
import type { ReactNode } from 'react'

const { api, auth, nav } = vi.hoisted(() => ({
  api: {
    getDashboardStats: vi.fn(),
    getTodayAttendance: vi.fn(),
    getLeaderboard: vi.fn(),
    getActiveVerse: vi.fn(),
    getAttendanceStats: vi.fn(),
    getAttendanceHistory: vi.fn(),
    getBalance: vi.fn(),
    getMembers: vi.fn(),
    listEvents: vi.fn(),
    listStages: vi.fn(),
    getStageClasses: vi.fn(),
    getMyClasses: vi.fn(),
    getMyClassServants: vi.fn(),
  },
  auth: {
    user: {
      id: 1,
      name: 'Actor',
      role: 'admin',
      church_id: 1,
      stage_id: null as number | null,
      classe: null as { id: number; name: string } | null,
      attendance_qr_token: null as string | null,
    },
  },
  nav: { navigate: vi.fn() },
}))

vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    t: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))

vi.mock('react-router-dom', () => ({
  Link: ({ children, to }: { children: ReactNode; to: string }) => <a href={to}>{children}</a>,
  useNavigate: () => nav.navigate,
}))

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({ user: auth.user, isAuthenticated: true }),
}))

vi.mock('@/api/dashboard', () => ({ getDashboardStats: api.getDashboardStats }))
vi.mock('@/api/attendance', () => ({
  getTodayAttendance: api.getTodayAttendance,
  getAttendanceStats: api.getAttendanceStats,
  getAttendanceHistory: api.getAttendanceHistory,
}))
vi.mock('@/api/points', () => ({
  getLeaderboard: api.getLeaderboard,
  getBalance: api.getBalance,
}))
vi.mock('@/api/dailyverse', () => ({ getActiveVerse: api.getActiveVerse }))
vi.mock('@/api/stages', () => ({
  listStages: api.listStages,
  getStageClasses: api.getStageClasses,
}))
vi.mock('@/api/events', () => ({ listEvents: api.listEvents }))
vi.mock('@/api/users', () => ({ getMembers: api.getMembers }))
vi.mock('@/api/structure', () => ({
  getMyClasses: api.getMyClasses,
  getMyClassServants: api.getMyClassServants,
}))
vi.mock('qrcode', () => ({
  default: { toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')) },
}))

const AdminDashboard = (await import('@/pages/admin/Dashboard')).default
const StageAdminDashboard = (await import('@/pages/stage/Dashboard')).default
const ServantDashboard = (await import('@/pages/servant/Dashboard')).default
const MemberDashboard = (await import('@/pages/member/Dashboard')).default

const VERSE_SENTINEL = 'VERSE_SENTINEL_TEXT'

/** Paths the General Secretary must never be offered from the dashboard. */
const HIDDEN_DASHBOARD_LINKS = [
  '/admin/events',
  '/admin/leaderboard',
  '/admin/verses',
  '/admin/absent-members',
  '/admin/attendance',
  '/admin/attendance-contexts',
  '/admin/feedback',
  '/assistant-admin/events',
  '/assistant-admin/leaderboard',
  '/assistant-admin/verses',
  '/assistant-admin/absent-members',
  '/assistant-admin/attendance',
  '/assistant-admin/attendance-contexts',
  '/assistant-admin/feedback',
]

beforeEach(() => {
  vi.clearAllMocks()

  auth.user = {
    id: 1,
    name: 'Actor',
    role: 'admin',
    church_id: 1,
    stage_id: null,
    classe: null,
    attendance_qr_token: null,
  }

  api.getDashboardStats.mockResolvedValue({
    total_members: 12,
    active_members: 9,
    total_attendances: 40,
    total_points: 320,
    total_servants: 3,
    total_members_managed: 11,
  })
  api.getTodayAttendance.mockResolvedValue({ data: [], count: 4 })
  api.getLeaderboard.mockResolvedValue({
    data: [
      { rank: 1, name: 'Leader One', total_points: 90 },
      { rank: 2, name: 'Leader Two', total_points: 80 },
    ],
  })
  api.getActiveVerse.mockResolvedValue({
    id: 1,
    verse_text: VERSE_SENTINEL,
    reference: 'John 3:16',
    is_active: true,
  })
  api.getAttendanceStats.mockResolvedValue({ total_attendances: 5, this_month: 2 })
  api.getAttendanceHistory.mockResolvedValue({ data: [], meta: null })
  api.getBalance.mockResolvedValue(10)
  api.getMembers.mockResolvedValue([])
  api.listEvents.mockResolvedValue({ data: [] })
  api.listStages.mockResolvedValue([{ id: 2, name: 'Secondary', classes_count: 1 }])
  api.getStageClasses.mockResolvedValue([])
  api.getMyClasses.mockResolvedValue([])
  api.getMyClassServants.mockResolvedValue([])
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe('General Secretary dashboard — removed sections', () => {
  it('renders no daily verse, leaderboard, attendance KPI or totals, and requests no removed data', async () => {
    const { container } = render(<AdminDashboard />)

    expect(await screen.findByText('dashboard.systemOverview')).toBeTruthy()

    // Removed widgets are not rendered...
    expect(screen.queryByText('verse.dailyVerse')).toBeNull()
    expect(screen.queryByText(VERSE_SENTINEL)).toBeNull()
    expect(screen.queryByText('dashboard.pointsLeaderboard')).toBeNull()
    expect(screen.queryByText('Leader One')).toBeNull()
    expect(screen.queryByText('dashboard.todaysAttendance')).toBeNull()
    expect(screen.queryByText('dashboard.checkedIn')).toBeNull()
    expect(screen.queryByText('dashboard.totalAttendances')).toBeNull()

    // ...and their API calls are gone from the dashboard load path, so the
    // page cannot silently re-introduce them through data fetching.
    expect(api.getActiveVerse).not.toHaveBeenCalled()
    expect(api.getLeaderboard).not.toHaveBeenCalled()
    expect(api.getTodayAttendance).not.toHaveBeenCalled()

    // Only the dashboard's own stats endpoint is requested.
    expect(api.getDashboardStats).toHaveBeenCalledTimes(1)

    // Remaining widgets still render.
    expect(screen.getByText('dashboard.totalMembers')).toBeTruthy()
    expect(screen.getByText('dashboard.activeMembers')).toBeTruthy()
    expect(screen.getByText('dashboard.totalServants')).toBeTruthy()
    expect(screen.getByText('dashboard.totalPointsAwarded')).toBeTruthy()
    expect(screen.getByText('dashboard.activeMemberRate')).toBeTruthy()

    // No orphaned/empty container where the removed widgets used to sit: the
    // overview card is the only card left below the KPI grid.
    expect(container.querySelectorAll('.glass-card-solid')).toHaveLength(1)

    // No shortcut/link to any hidden feature page remains.
    for (const href of HIDDEN_DASHBOARD_LINKS) {
      expect(container.querySelector(`a[href="${href}"]`)).toBeNull()
    }
  })

  it('keeps the responsive KPI grid intact and adds no stray layout wrapper', async () => {
    const { container } = render(<AdminDashboard />)

    await screen.findByText('dashboard.systemOverview')

    const grids = container.querySelectorAll('.grid')
    expect(grids).toHaveLength(1)

    const grid = grids[0]
    if (!grid) throw new Error('KPI grid not found')
    expect(grid.className).toContain('sm:grid-cols-2')
    expect(grid.className).toContain('lg:grid-cols-3')

    // The removed two-column wrapper would have left an empty half.
    expect(container.querySelector('.lg\\:grid-cols-2')).toBeNull()
    // Exactly the three surviving KPI cards.
    expect(container.querySelectorAll('.stat-card')).toHaveLength(3)
  })

  it('gives admin and assistant_admin an identical dashboard', async () => {
    auth.user.role = 'admin'
    const admin = render(<AdminDashboard />)
    await screen.findByText('dashboard.systemOverview')
    const adminText = admin.container.textContent
    admin.unmount()
    cleanup()

    auth.user.role = 'assistant_admin'
    const assistant = render(<AdminDashboard />)
    await screen.findByText('dashboard.systemOverview')
    const assistantText = assistant.container.textContent

    expect(assistantText).toBe(adminText)
  })
})

describe('Other dashboards — unchanged', () => {
  it('stage admin still sees the daily verse and the leaderboard', async () => {
    auth.user = { ...auth.user, role: 'stage_admin', stage_id: 2 }

    render(<StageAdminDashboard />)

    expect(await screen.findByText('dashboard.pointsLeaderboard')).toBeTruthy()
    expect(await screen.findByText('verse.dailyVerse')).toBeTruthy()
    expect(screen.getByText(/VERSE_SENTINEL_TEXT/)).toBeTruthy()
    expect(api.getLeaderboard).toHaveBeenCalledWith(5)
  })

  it('servant still sees the daily verse', async () => {
    auth.user = { ...auth.user, role: 'servant' }

    render(<ServantDashboard />)

    expect(await screen.findByText('verse.dailyVerse')).toBeTruthy()
    expect(screen.getByText(/VERSE_SENTINEL_TEXT/)).toBeTruthy()
  })

  it('member still sees the daily verse', async () => {
    auth.user = {
      ...auth.user,
      role: 'member',
      classe: { id: 5, name: 'S1' },
      attendance_qr_token: 'member-token',
    }

    render(<MemberDashboard />)

    expect(await screen.findByText('verse.dailyVerse')).toBeTruthy()
    expect(screen.getByText(/VERSE_SENTINEL_TEXT/)).toBeTruthy()
  })
})
