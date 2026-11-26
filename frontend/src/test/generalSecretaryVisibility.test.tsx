/**
 * General Secretary feature visibility.
 *
 * Three layers are pinned here, because hiding a sidebar link alone is not a
 * restriction:
 *
 *  1. the shared policy (`@/lib/generalSecretaryAccess`),
 *  2. the sidebar (what `admin`/`assistant_admin` are offered), and
 *  3. the route guard in `AppLayout` (what a direct URL / refresh can reach),
 *     plus the real `App` route table for the two roles.
 *
 * Other roles must be untouched: the policy only matches `/admin/*` and
 * `/assistant-admin/*`, and stage/servant/member keep their own pages.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import type { User } from '@/types'

const { auth } = vi.hoisted(() => ({
  auth: {
    user: null as User | null,
  },
}))

vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    t: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: auth.user,
    isAuthenticated: auth.user !== null,
    isLoading: false,
    logout: vi.fn(),
  }),
}))

vi.mock('@/hooks/useTheme', () => ({
  useTheme: () => ({
    theme: 'light',
    toggleTheme: vi.fn(),
    language: 'en',
    setLanguage: vi.fn(),
    dir: 'ltr',
  }),
}))

vi.mock('@/hooks/usePwaInstall', () => ({
  usePWAInstall: () => ({ isInstallable: false, isInstalled: true, install: vi.fn() }),
}))

vi.mock('@/api/notifications', () => ({
  getUnreadCount: vi.fn(() => Promise.resolve(0)),
  listNotifications: vi.fn(() => Promise.resolve({ data: [] })),
  markAsRead: vi.fn(() => Promise.resolve()),
  markAllAsRead: vi.fn(() => Promise.resolve()),
}))

// The real modal calls `window.matchMedia`, which jsdom does not implement.
// It is unrelated to visibility, so a no-op stub keeps the layout renderable.
vi.mock('@/components/common/InstallAppModal', () => ({ default: () => null }))

vi.mock('@/api/dashboard', () => ({
  getDashboardStats: vi.fn(() =>
    Promise.resolve({
      total_members: 1,
      active_members: 1,
      total_attendances: 0,
      total_points: 0,
      total_servants: 0,
      total_members_managed: 0,
    }),
  ),
}))

vi.mock('@/lib/dataPrefetch', () => ({ preheatData: vi.fn() }))
vi.mock('@/lib/routePrefetch', () => ({
  prefetchRoute: vi.fn(),
  prefetchRoutesWhenIdle: vi.fn(),
}))

vi.mock('@/contexts/OfflineContext', () => ({
  useOffline: () => ({ isOnline: true }),
}))
vi.mock('@/contexts/SyncContext', () => ({
  useSync: () => ({ pendingCount: 0 }),
}))

const {
  isGeneralSecretaryRole,
  isGeneralSecretaryHiddenPath,
  isRouteHiddenFromGeneralSecretary,
} = await import('@/lib/generalSecretaryAccess')
const Sidebar = (await import('@/components/layout/Sidebar')).default
const AppLayout = (await import('@/components/layout/AppLayout')).default
const App = (await import('@/App')).default

const BASE_USER: User = {
  id: 1,
  name: 'Actor',
  email: 'actor@test.com',
  role: 'admin',
  church_id: 1,
  stage_id: null,
  classe: null,
  attendance_qr_token: null,
} as User

const HIDDEN_ADMIN_PATHS = [
  '/admin/events',
  '/admin/leaderboard',
  '/admin/verses',
  '/admin/absent-members',
  '/admin/attendance',
  '/admin/attendance-contexts',
  '/admin/feedback',
]

const HIDDEN_ASSISTANT_PATHS = HIDDEN_ADMIN_PATHS.map((p) => p.replace('/admin', '/assistant-admin'))

function LocationProbe() {
  const { pathname } = useLocation()
  return <div data-testid="location">{pathname}</div>
}

function renderLayout(role: User['role'], path: string) {
  auth.user = { ...BASE_USER, role }
  return render(
    <MemoryRouter initialEntries={[path]}>
      <LocationProbe />
      <Routes>
        <Route element={<AppLayout allowedRoles={[role]} />}>
          <Route path={path} element={<div>TARGET_PAGE</div>} />
        </Route>
      </Routes>
    </MemoryRouter>,
  )
}

function renderSidebar(role: User['role']) {
  auth.user = { ...BASE_USER, role }
  return render(
    <MemoryRouter initialEntries={['/']}>
      <Sidebar isOpen onClose={() => {}} />
    </MemoryRouter>,
  )
}

beforeEach(() => {
  auth.user = { ...BASE_USER }
  localStorage.clear()
  window.history.pushState({}, '', '/')
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('generalSecretaryAccess policy', () => {
  it('treats admin and assistant_admin as the same role', () => {
    expect(isGeneralSecretaryRole('admin')).toBe(true)
    expect(isGeneralSecretaryRole('assistant_admin')).toBe(true)
    expect(isGeneralSecretaryRole('stage_admin')).toBe(false)
    expect(isGeneralSecretaryRole('servant')).toBe(false)
    expect(isGeneralSecretaryRole('member')).toBe(false)
    expect(isGeneralSecretaryRole('platform_admin')).toBe(false)
    expect(isGeneralSecretaryRole(null)).toBe(false)
  })

  it('matches every hidden feature under both admin prefixes', () => {
    for (const path of [...HIDDEN_ADMIN_PATHS, ...HIDDEN_ASSISTANT_PATHS]) {
      expect(isGeneralSecretaryHiddenPath(path)).toBe(true)
      // Trailing slashes and deeper segments are matched too.
      expect(isGeneralSecretaryHiddenPath(`${path}/`)).toBe(true)
      expect(isGeneralSecretaryHiddenPath(`${path}/nested`)).toBe(true)
    }
  })

  it('does not hide unrelated admin pages', () => {
    for (const path of [
      '/admin',
      '/admin/users',
      '/admin/structure',
      '/admin/qr',
      '/admin/password-reset-requests',
      '/admin/profile',
    ]) {
      expect(isGeneralSecretaryHiddenPath(path)).toBe(false)
    }
  })

  it('only applies to the General Secretary roles', () => {
    for (const role of ['stage_admin', 'servant', 'member', 'platform_admin'] as const) {
      expect(isRouteHiddenFromGeneralSecretary(role, '/admin/leaderboard')).toBe(false)
      expect(isRouteHiddenFromGeneralSecretary(role, '/stage/leaderboard')).toBe(false)
      expect(isRouteHiddenFromGeneralSecretary(role, '/servant/attendance')).toBe(false)
      expect(isRouteHiddenFromGeneralSecretary(role, '/member/feedback')).toBe(false)
    }

    expect(isRouteHiddenFromGeneralSecretary('admin', '/admin/leaderboard')).toBe(true)
    expect(isRouteHiddenFromGeneralSecretary('assistant_admin', '/assistant-admin/feedback')).toBe(true)
  })
})

describe('General Secretary sidebar', () => {
  it.each(['admin', 'assistant_admin'] as const)('%s sees no hidden feature links', (role) => {
    const { container } = renderSidebar(role)

    for (const path of HIDDEN_ADMIN_PATHS) {
      expect(container.querySelector(`a[href="${path}"]`)).toBeNull()
    }

    // Unrelated entries are still offered.
    for (const path of ['/admin', '/admin/users', '/admin/structure', '/admin/qr', '/admin/profile']) {
      expect(container.querySelector(`a[href="${path}"]`)).not.toBeNull()
    }
  })

  it('stage admin keeps leaderboard, attendance and absent members', () => {
    const { container } = renderSidebar('stage_admin')

    for (const path of ['/stage/leaderboard', '/stage/attendance', '/stage/attendance-contexts', '/stage/absent-members', '/stage/events']) {
      expect(container.querySelector(`a[href="${path}"]`)).not.toBeNull()
    }
  })

  it('servant keeps leaderboard, attendance, feedback and absent members', () => {
    const { container } = renderSidebar('servant')

    for (const path of [
      '/servant/leaderboard',
      '/servant/attendance',
      '/servant/attendance-contexts',
      '/servant/feedback',
      '/servant/absent-members',
      '/servant/events',
    ]) {
      expect(container.querySelector(`a[href="${path}"]`)).not.toBeNull()
    }
  })

  it('member keeps leaderboard, attendance and feedback', () => {
    const { container } = renderSidebar('member')

    for (const path of ['/member/leaderboard', '/member/attendance', '/member/feedback', '/member/events']) {
      expect(container.querySelector(`a[href="${path}"]`)).not.toBeNull()
    }
  })
})

describe('direct URL access guard', () => {
  it.each(HIDDEN_ADMIN_PATHS)('redirects admin from %s to /admin', (path) => {
    renderLayout('admin', path)

    expect(screen.queryByText('TARGET_PAGE')).toBeNull()
    expect(screen.getByTestId('location').textContent).toBe('/admin')
  })

  it.each(HIDDEN_ASSISTANT_PATHS)('redirects assistant_admin from %s to /assistant-admin', (path) => {
    renderLayout('assistant_admin', path)

    expect(screen.queryByText('TARGET_PAGE')).toBeNull()
    expect(screen.getByTestId('location').textContent).toBe('/assistant-admin')
  })

  it('still renders non-hidden admin pages', () => {
    renderLayout('admin', '/admin/users')

    expect(screen.getByText('TARGET_PAGE')).toBeTruthy()
    expect(screen.getByTestId('location').textContent).toBe('/admin/users')
  })

  it.each([
    ['stage_admin', '/stage/leaderboard'],
    ['stage_admin', '/stage/attendance'],
    ['stage_admin', '/stage/attendance-contexts'],
    ['stage_admin', '/stage/absent-members'],
    ['stage_admin', '/stage/events'],
    ['servant', '/servant/leaderboard'],
    ['servant', '/servant/attendance'],
    ['servant', '/servant/attendance-contexts'],
    ['servant', '/servant/feedback'],
    ['servant', '/servant/absent-members'],
    ['servant', '/servant/events'],
    ['member', '/member/leaderboard'],
    ['member', '/member/attendance'],
    ['member', '/member/feedback'],
    ['member', '/member/events'],
  ] as const)('%s can still open %s', (role, path) => {
    renderLayout(role, path)

    expect(screen.getByText('TARGET_PAGE')).toBeTruthy()
    expect(screen.getByTestId('location').textContent).toBe(path)
  })
})

describe('real App route table', () => {
  it.each([
    ['admin', '/admin/events', '/admin'],
    ['admin', '/admin/leaderboard', '/admin'],
    ['admin', '/admin/attendance-contexts', '/admin'],
    ['admin', '/admin/feedback', '/admin'],
    ['assistant_admin', '/assistant-admin/events', '/assistant-admin'],
    ['assistant_admin', '/assistant-admin/leaderboard', '/assistant-admin'],
    ['assistant_admin', '/assistant-admin/attendance-contexts', '/assistant-admin'],
    ['assistant_admin', '/assistant-admin/absent-members', '/assistant-admin'],
  ] as const)('%s typing %s ends on the dashboard', async (role, path, expected) => {
    auth.user = { ...BASE_USER, role }
    window.history.pushState({}, '', path)

    render(<App />)

    expect(await screen.findByText('dashboard.systemOverview', undefined, { timeout: 5000 })).toBeTruthy()
    expect(window.location.pathname).toBe(expected)
  })
})
