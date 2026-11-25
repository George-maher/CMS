/**
 * Stage Admin UI contract.
 *
 * A Stage Admin owns one stage: they manage its classes and servants but must
 * never be offered stage creation/editing/deletion or Stage Admin assignment.
 * These tests render the real screens with the API layer mocked and assert the
 * controls that must be absent (or present) for each role. The backend remains
 * the security boundary; this pins the UX half of the rule.
 *
 * They also cover the servant-invite class binding on the QR screen and the
 * invite landing page: the class is chosen when the invite is created and is
 * only displayed to the invitee, never selected by them.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import type { InviteDetails } from '@/api/qr'
import type { QRInvite, Stage } from '@/types'

const { toastMock, api, auth, nav } = vi.hoisted(() => ({
  toastMock: Object.assign(vi.fn(), {
    success: vi.fn(),
    error: vi.fn(),
  }),
  api: {
    listStages: vi.fn(),
    createStage: vi.fn(),
    updateStage: vi.fn(),
    deleteStage: vi.fn(),
    bulkCreateStages: vi.fn(),
    getStage: vi.fn(),
    getStageClasses: vi.fn(),
    bulkCreateClasses: vi.fn(),
    createClasse: vi.fn(),
    updateClasse: vi.fn(),
    deleteClasse: vi.fn(),
    listUsers: vi.fn(),
    promoteToStageAdmin: vi.fn(),
    demoteFromAdmin: vi.fn(),
    listStructureClasses: vi.fn(),
    listQRInvites: vi.fn(),
    createQRInvite: vi.fn(),
    revokeQRInvite: vi.fn(),
    getInviteDetails: vi.fn(),
    acceptInvite: vi.fn(),
  },
  auth: {
    role: 'stage_admin' as string,
    isAuthenticated: false,
    register: vi.fn(),
    logout: vi.fn(),
  },
  nav: { navigate: vi.fn() },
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
  useParams: () => ({ id: '2', token: 'invite-token-123' }),
  useNavigate: () => nav.navigate,
}))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 1, name: 'Actor', role: auth.role, stage_id: 2, church_id: 1 },
    isAuthenticated: auth.isAuthenticated,
    register: auth.register,
    logout: auth.logout,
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
vi.mock('@/api/stages', () => ({
  listStages: api.listStages,
  createStage: api.createStage,
  updateStage: api.updateStage,
  deleteStage: api.deleteStage,
  bulkCreateStages: api.bulkCreateStages,
  getStage: api.getStage,
  getStageClasses: api.getStageClasses,
}))
vi.mock('@/api/classes', () => ({
  bulkCreateClasses: api.bulkCreateClasses,
  createClasse: api.createClasse,
  updateClasse: api.updateClasse,
  deleteClasse: api.deleteClasse,
}))
vi.mock('@/api/users', () => ({
  listUsers: api.listUsers,
  promoteToStageAdmin: api.promoteToStageAdmin,
  demoteFromAdmin: api.demoteFromAdmin,
}))
vi.mock('@/api/structure', () => ({
  listStructureClasses: api.listStructureClasses,
}))
vi.mock('@/api/qr', () => ({
  listQRInvites: api.listQRInvites,
  createQRInvite: api.createQRInvite,
  revokeQRInvite: api.revokeQRInvite,
  getInviteDetails: api.getInviteDetails,
  acceptInvite: api.acceptInvite,
  validateQRToken: vi.fn(),
}))
vi.mock('qrcode', () => ({
  default: {
    toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')),
  },
  toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')),
}))

const StructureManagement = (await import('@/pages/admin/StructureManagement')).default
const StageDetail = (await import('@/pages/admin/StageDetail')).default
const QRManagement = (await import('@/pages/admin/QRManagement')).default
const InviteLanding = (await import('@/pages/auth/InviteLanding')).default

const STAGE: Stage = {
  id: 2,
  name: 'Secondary',
  display_order: 1,
  classes_count: 3,
  created_at: '2026-01-01T00:00:00Z',
}

const invite: QRInvite = {
  id: 77,
  type: 'admin_to_servant_invite',
  type_label: 'qr.servantInvite',
  status: 'unused',
  creator: { id: 1, name: 'Actor' },
  used_by: null,
  used_by_users: null,
  classe: { id: 21, name: 'S1' },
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

const details: InviteDetails = {
  valid: true,
  type: 'admin_to_servant_invite',
  type_label: 'Servant Invite',
  purpose: 'servant_registration',
  role: 'servant',
  role_label: 'Servant',
  creator_name: 'Actor',
  creator_class_id: null,
  creator_class_name: null,
  church_id: 1,
  church_name: 'Grace Church',
  class_id: 21,
  class_name: 'S1',
  stage_id: 2,
  stage_name: 'Secondary',
  error_code: null,
  error_message: null,
  classes: [],
  stages: [],
  expires_at: '2026-12-01T00:00:00Z',
  is_expired: false,
  is_used: false,
  is_revoked: false,
  use_count: 0,
  max_uses: 1,
  remaining_uses: 1,
  usage_label: null,
}

beforeEach(() => {
  vi.clearAllMocks()
  auth.role = 'stage_admin'
  auth.isAuthenticated = false
  api.listStages.mockResolvedValue([STAGE])
  api.getStage.mockResolvedValue(STAGE)
  api.getStageClasses.mockResolvedValue([])
  api.listUsers.mockResolvedValue({ data: [] })
  api.listStructureClasses.mockResolvedValue([
    { id: 2, name: 'Secondary', classes: [{ id: 21, name: 'S1' }] },
  ])
  api.listQRInvites.mockResolvedValue({
    data: [invite],
    meta: { current_page: 1, last_page: 1, per_page: 15, total: 1, from: 1, to: 1 },
  })
  api.createQRInvite.mockResolvedValue({ invite, url: 'https://example.test/invite/abc' })
  api.getInviteDetails.mockResolvedValue(details)
  auth.register.mockResolvedValue({
    id: 55,
    name: 'New Servant',
    role: 'servant',
    stage: { id: 2, name: 'Secondary' },
  })
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe('StructureManagement — stage ownership', () => {
  it('offers no stage create/edit/delete controls to a Stage Admin', async () => {
    render(<StructureManagement />)

    expect(await screen.findByText('Secondary')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'structure.openStage' })).toBeTruthy()

    expect(screen.queryByRole('button', { name: 'structure.addStage' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'common.edit' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'common.delete' })).toBeNull()
    expect(screen.queryByText('structure.setupWizard')).toBeNull()
  })

  it('keeps the stage controls for the admin tier', async () => {
    auth.role = 'admin'

    render(<StructureManagement />)

    expect(await screen.findByText('Secondary')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'structure.addStage' })).toBeTruthy()
    expect(screen.getByRole('button', { name: 'common.edit' })).toBeTruthy()
    expect(screen.getByRole('button', { name: 'common.delete' })).toBeTruthy()
  })
})

describe('StageDetail — stage admin assignment vs class management', () => {
  it('lets a Stage Admin manage classes but not appoint a Stage Admin', async () => {
    render(<StageDetail />)

    expect(await screen.findByText('Secondary')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'structure.addClass' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'structure.assignStageAdmin' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'structure.changeStageAdmin' })).toBeNull()
  })

  it('shows the Stage Admin assignment control to the admin tier', async () => {
    auth.role = 'admin'

    render(<StageDetail />)

    expect(await screen.findByText('Secondary')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'structure.assignStageAdmin' })).toBeTruthy()
  })
})

describe('QRManagement — servant invite class binding', () => {
  it('requires a class before a servant invite can be generated and sends it', async () => {
    render(<QRManagement />)

    // The class bound to the existing invite is rendered in the table.
    expect((await screen.findAllByText('S1')).length).toBeGreaterThan(0)

    fireEvent.click(screen.getByRole('button', { name: 'qr.createInvite' }))

    const select = document.querySelector('#servant-invite-class') as HTMLSelectElement
    expect(select).toBeTruthy()

    const createButton = screen.getByRole('button', { name: 'qr.createServantInvite' })
    expect((createButton as HTMLButtonElement).disabled).toBe(true)

    fireEvent.change(select, { target: { value: '21' } })

    await waitFor(() =>
      expect((screen.getByRole('button', { name: 'qr.createServantInvite' }) as HTMLButtonElement).disabled).toBe(false),
    )

    fireEvent.click(screen.getByRole('button', { name: 'qr.createServantInvite' }))

    await waitFor(() =>
      expect(api.createQRInvite).toHaveBeenCalledWith(
        expect.objectContaining({ type: 'admin_to_servant_invite', class_id: 21 }),
      ),
    )
  })
})

describe('InviteLanding — bound class is shown, never selected', () => {
  it('displays the church and class and omits any class picker', async () => {
    const { container } = render(<InviteLanding />)

    expect(await screen.findByText(/Grace Church/)).toBeTruthy()
    expect(screen.getByText(/S1/)).toBeTruthy()
    expect(container.querySelector('select')).toBeNull()
  })

  it('submits registration without a client-supplied class_id', async () => {
    const { container } = render(<InviteLanding />)

    await screen.findByText(/Grace Church/)

    const form = container.querySelector('form') as HTMLFormElement
    // Fill by accessible label, not by position: the form gained a required
    // address field and positional indices silently stopped filling the
    // password fields.
    const values: Array<[string, string]> = [
      ['auth.name', 'New Servant'],
      ['auth.email', 'new-servant@example.com'],
      ['auth.birthday', '1995-05-15'],
      ['auth.phone', '01012345678'],
      ['common.address', '12 Nile Street, Cairo'],
      ['auth.password', 'Test@1234'],
      ['auth.confirmPassword', 'Test@1234'],
    ]
    for (const [label, value] of values) {
      fireEvent.change(screen.getByLabelText(label), { target: { value } })
    }

    await act(async () => {
      fireEvent.submit(form)
    })

    await waitFor(() => expect(auth.register).toHaveBeenCalled())
    const payload = auth.register.mock.calls[0]![0] as Record<string, unknown>
    expect(payload.invite_token).toBe('invite-token-123')
    expect(payload).not.toHaveProperty('class_id')
  })
})
