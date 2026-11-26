/**
 * General Secretary (`admin` / `assistant_admin`) QR UI contract.
 *
 * The backend is the security boundary — see
 * `backend/tests/Feature/GeneralSecretaryQrInviteTest.php`. These tests pin the
 * UX half of the same rule:
 *
 *  - only the servant registration QR card is offered (no member invite);
 *  - there is no class picker and no class filter;
 *  - the stage selector is optional and only a stage is ever submitted;
 *  - the payload never contains a class;
 *  - `admin` and `assistant_admin` behave identically;
 *  - a Stage Admin keeps the member invite and the class-bound servant flow.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import type { QRInvite } from '@/types'

const { toastMock, api, auth } = vi.hoisted(() => ({
  toastMock: Object.assign(vi.fn(), {
    success: vi.fn(),
    error: vi.fn(),
  }),
  api: {
    listQRInvites: vi.fn(),
    createQRInvite: vi.fn(),
    revokeQRInvite: vi.fn(),
    listStructureClasses: vi.fn(),
  },
  auth: { role: 'admin' as string },
}))

vi.mock('react-hot-toast', () => ({ default: toastMock }))
vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    t: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))
vi.mock('react-router-dom', () => ({
  useNavigate: () => vi.fn(),
}))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 1, name: 'Actor', role: auth.role, stage_id: null, church_id: 1 },
    isAuthenticated: true,
    register: vi.fn(),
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
vi.mock('@/api/structure', () => ({
  listStructureClasses: api.listStructureClasses,
}))
vi.mock('@/api/qr', () => ({
  listQRInvites: api.listQRInvites,
  createQRInvite: api.createQRInvite,
  revokeQRInvite: api.revokeQRInvite,
  validateQRToken: vi.fn(),
  getInviteDetails: vi.fn(),
  acceptInvite: vi.fn(),
}))
vi.mock('qrcode', () => ({
  default: {
    toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')),
  },
  toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')),
}))

const QRManagement = (await import('@/pages/admin/QRManagement')).default

const stageOnlyInvite: QRInvite = {
  id: 77,
  type: 'admin_to_servant_invite',
  type_label: 'qr.servantInvite',
  servant_assignment: 'stage',
  status: 'unused',
  creator: { id: 1, name: 'Actor' },
  used_by: null,
  used_by_users: null,
  classe: null,
  stage: { id: 2, name: 'Secondary' },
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

function openCreatePanel() {
  fireEvent.click(screen.getByRole('button', { name: 'qr.createInvite' }))
}

beforeEach(() => {
  vi.clearAllMocks()
  auth.role = 'admin'
  api.listStructureClasses.mockResolvedValue([
    { id: 2, name: 'Secondary', classes: [{ id: 21, name: 'S1' }] },
  ])
  api.listQRInvites.mockResolvedValue({
    data: [stageOnlyInvite],
    meta: { current_page: 1, last_page: 1, per_page: 15, total: 1, from: 1, to: 1 },
  })
  api.createQRInvite.mockResolvedValue({
    invite: stageOnlyInvite,
    url: 'https://example.test/invite/abc',
  })
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe('QRManagement — General Secretary', () => {
  it.each(['admin', 'assistant_admin'])(
    'offers only the servant registration QR to %s',
    async (role) => {
      auth.role = role
      render(<QRManagement />)

      expect((await screen.findAllByText('Secondary')).length).toBeGreaterThan(0)
      openCreatePanel()

      expect(screen.getByText('qr.servantRegistrationQr')).toBeTruthy()
      expect(document.querySelector('#servant-invite-stage')).toBeTruthy()

      // The stage selector explains the role it grants: stage => Stage Admin,
      // no stage => regular servant. Same text for admin and assistant_admin.
      expect(screen.getByText('qr.stageAdminInviteNotice')).toBeTruthy()
      expect(screen.getByText('qr.servantStageHelp')).toBeTruthy()
      expect(screen.getByText('qr.noStage')).toBeTruthy()
      expect(screen.queryByText('qr.stageAdminSelectedHelp')).toBeNull()

      // No member invite, no class picker, no class filter.
      expect(screen.queryByText('qr.memberInvite')).toBeNull()
      expect(screen.queryByText('qr.createMemberInvite')).toBeNull()
      expect(document.querySelector('#servant-invite-class')).toBeNull()
      expect(screen.queryByText('qr.allClasses')).toBeNull()

      // The table column is stage-oriented for the General Secretary.
      expect(screen.getAllByText('qr.stageLabel').length).toBeGreaterThan(0)
      expect(screen.queryByText('qr.classLabel')).toBeNull()
    },
  )

  it('submits a stage-only servant payload without any class', async () => {
    render(<QRManagement />)

    expect((await screen.findAllByText('Secondary')).length).toBeGreaterThan(0)
    openCreatePanel()

    fireEvent.click(screen.getByRole('button', { name: 'qr.createServantInvite' }))

    await waitFor(() => expect(api.createQRInvite).toHaveBeenCalled())

    const payload = api.createQRInvite.mock.calls[0]![0] as Record<string, unknown>
    expect(payload.type).toBe('admin_to_servant_invite')
    expect(payload).not.toHaveProperty('class_id')
    expect(payload).not.toHaveProperty('stage_id')
  })

  it('sends the selected stage and still never sends a class', async () => {
    render(<QRManagement />)

    expect((await screen.findAllByText('Secondary')).length).toBeGreaterThan(0)
    openCreatePanel()

    const stageSelect = document.querySelector('#servant-invite-stage') as HTMLSelectElement
    fireEvent.change(stageSelect, { target: { value: '2' } })

    fireEvent.click(screen.getByRole('button', { name: 'qr.createServantInvite' }))

    await waitFor(() => expect(api.createQRInvite).toHaveBeenCalled())

    const payload = api.createQRInvite.mock.calls[0]![0] as Record<string, unknown>
    expect(payload.type).toBe('admin_to_servant_invite')
    expect(payload.stage_id).toBe(2)
    expect(payload).not.toHaveProperty('class_id')
  })

  it('switches the helper text to the Stage Admin explanation when a stage is selected', async () => {
    render(<QRManagement />)

    expect((await screen.findAllByText('Secondary')).length).toBeGreaterThan(0)
    openCreatePanel()

    const stageSelect = document.querySelector('#servant-invite-stage') as HTMLSelectElement
    fireEvent.change(stageSelect, { target: { value: '2' } })

    expect(screen.getByText('qr.stageAdminSelectedHelp')).toBeTruthy()
    expect(screen.queryByText('qr.servantStageHelp')).toBeNull()

    fireEvent.change(stageSelect, { target: { value: '' } })

    expect(screen.getByText('qr.servantStageHelp')).toBeTruthy()
    expect(screen.queryByText('qr.stageAdminSelectedHelp')).toBeNull()
  })
})

describe('QRManagement — Stage Admin is unchanged', () => {
  it('keeps the member invite and the class-bound servant flow', async () => {
    auth.role = 'stage_admin'
    render(<QRManagement />)

    expect((await screen.findAllByText('Secondary')).length).toBeGreaterThan(0)
    openCreatePanel()

    expect(screen.getByText('qr.memberInvite')).toBeTruthy()
    expect(screen.getAllByText('qr.servantInvite').length).toBeGreaterThan(0)
    expect(document.querySelector('#servant-invite-class')).toBeTruthy()
    expect(document.querySelector('#servant-invite-stage')).toBeNull()

    const createButton = screen.getByRole('button', { name: 'qr.createServantInvite' })
    expect((createButton as HTMLButtonElement).disabled).toBe(true)

    fireEvent.change(document.querySelector('#servant-invite-class') as HTMLSelectElement, {
      target: { value: '21' },
    })
    fireEvent.click(screen.getByRole('button', { name: 'qr.createServantInvite' }))

    await waitFor(() => expect(api.createQRInvite).toHaveBeenCalled())

    const payload = api.createQRInvite.mock.calls[0]![0] as Record<string, unknown>
    expect(payload.type).toBe('admin_to_servant_invite')
    expect(payload.class_id).toBe(21)
    expect(payload).not.toHaveProperty('stage_id')
  })
})
