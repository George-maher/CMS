/**
 * QR invites — load failure vs. empty state.
 *
 * The invites table used to run `listQRInvites()` inside a bare
 * `try/finally`, so a rejected request left `invites` empty and the page
 * rendered the "no data" row. A 401 (dead session), a 403 (missing
 * permission) and a network failure were therefore indistinguishable from a
 * church that has not created any invites yet.
 *
 * These tests pin the three distinct outcomes the page must show:
 *   - 401 → session-expired message + retry
 *   - 403 → forbidden message + retry
 *   - other/network → generic load failure + retry that actually refetches
 *   - successful empty response → the normal empty state, no error
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import type { QRInvite } from '@/types'

const { api, toastMock } = vi.hoisted(() => ({
  api: {
    listQRInvites: vi.fn(),
    createQRInvite: vi.fn(),
    revokeQRInvite: vi.fn(),
    listStructureClasses: vi.fn(),
  },
  toastMock: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
}))

vi.mock('react-hot-toast', () => ({ default: toastMock }))
vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    t: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))
vi.mock('react-router-dom', () => ({ useNavigate: () => vi.fn() }))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({ user: { id: 1, name: 'Church Admin', role: 'admin', church_id: 1 } }),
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
vi.mock('@/lib/debug', () => ({
  logCatch: vi.fn(),
  logError: vi.fn(),
  logAxiosError: vi.fn(),
}))
vi.mock('@/api/qr', () => ({
  listQRInvites: api.listQRInvites,
  createQRInvite: api.createQRInvite,
  revokeQRInvite: api.revokeQRInvite,
}))
vi.mock('@/api/structure', () => ({
  listStructureClasses: api.listStructureClasses,
}))
vi.mock('qrcode', () => ({
  default: { toDataURL: vi.fn() },
  toDataURL: vi.fn(),
}))

const QRManagement = (await import('@/pages/admin/QRManagement')).default

const EMPTY_META = { current_page: 1, last_page: 1, per_page: 15, total: 0, from: 0, to: 0 }

function httpError(status: number): Error {
  return Object.assign(new Error(`Request failed with status code ${status}`), {
    response: { status },
  })
}

const invite = {
  id: 77,
  type: 'admin_to_servant_invite',
  type_label: 'qr.servantInvite',
  status: 'unused',
  creator: { id: 1, name: 'Actor' },
  used_by: null,
  used_by_users: null,
  classe: { id: 21, name: 'S1' },
  stage: null,
  attendance_context: null,
  expires_at: '2026-12-01T00:00:00Z',
  used_at: null,
  is_revoked: false,
  is_valid: true,
  is_expired: false,
  use_count: 0,
  max_uses: 1,
  is_single_use: true,
  token: 'abc',
  url: 'https://example.test/invite/abc',
  created_at: '2026-01-01T00:00:00Z',
} as unknown as QRInvite

beforeEach(() => {
  vi.clearAllMocks()
  api.listStructureClasses.mockResolvedValue([])
  api.revokeQRInvite.mockResolvedValue(undefined)
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe('QRManagement — load failures are not empty lists', () => {
  it('reports an expired session for 401 instead of "no data"', async () => {
    api.listQRInvites.mockRejectedValue(httpError(401))

    render(<QRManagement />)

    expect(await screen.findByText('errors.sessionExpiredTitle')).toBeTruthy()
    expect(screen.getByText('errors.sessionExpiredMessage')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'common.retry' })).toBeTruthy()
    expect(screen.queryByText('common.noData')).toBeNull()
  })

  it('reports a permission problem for 403 instead of "no data"', async () => {
    api.listQRInvites.mockRejectedValue(httpError(403))

    render(<QRManagement />)

    expect(await screen.findByText('errors.forbidden')).toBeTruthy()
    expect(screen.getByText('errors.forbiddenMessage')).toBeTruthy()
    expect(screen.queryByText('common.noData')).toBeNull()
  })

  it('reports a generic failure for network errors and recovers on retry', async () => {
    api.listQRInvites
      .mockRejectedValueOnce(new Error('Network Error'))
      .mockResolvedValueOnce({ data: [invite], meta: { ...EMPTY_META, total: 1 } })

    render(<QRManagement />)

    expect(await screen.findByText('common.failedToLoad')).toBeTruthy()
    expect(screen.queryByText('common.noData')).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'common.retry' }))

    expect((await screen.findAllByText('qr.servantInvite')).length).toBeGreaterThan(0)
    expect(screen.queryByText('common.failedToLoad')).toBeNull()
    expect(api.listQRInvites).toHaveBeenCalledTimes(2)
  })

  it('still shows the empty state when the request succeeds with no invites', async () => {
    api.listQRInvites.mockResolvedValue({ data: [], meta: EMPTY_META })

    render(<QRManagement />)

    expect((await screen.findAllByText('common.noData')).length).toBeGreaterThan(0)
    expect(screen.queryByRole('button', { name: 'common.retry' })).toBeNull()
  })
})
