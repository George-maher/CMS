/**
 * Invite registration success screen + role-based redirect.
 *
 * The backend decides the role/stage. The frontend must display exactly what
 * the backend returned and send the new user toward the matching dashboard:
 * a Stage Admin goes to `/stage`, a regular servant to `/servant`. These tests
 * pin that contract for both public invite entry points (`/invite-register`
 * and `/invite/:token`).
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import type { InviteDetails, ValidateQRResult } from '@/api/qr'
import type { User } from '@/types'

const { toastMock, api, auth, nav, translate } = vi.hoisted(() => ({
  toastMock: Object.assign(vi.fn(), {
    success: vi.fn(),
    error: vi.fn(),
  }),
  api: {
    validateQRToken: vi.fn(),
    getInviteDetails: vi.fn(),
    acceptInvite: vi.fn(),
  },
  auth: {
    register: vi.fn(),
    logout: vi.fn(),
    isAuthenticated: false,
  },
  nav: { navigate: vi.fn() },
  // Stable across renders: the components list `t` in effect dependencies, and
  // a fresh function per render would re-run the invite lookup and reset the
  // page from the success state back to the form.
  translate: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
}))

vi.mock('react-hot-toast', () => ({ default: toastMock }))
vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    t: translate,
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))
vi.mock('react-router-dom', () => ({
  useSearchParams: () => [new URLSearchParams('token=invite-token-123')],
  useParams: () => ({ token: 'invite-token-123' }),
  useNavigate: () => nav.navigate,
}))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: null,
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
vi.mock('@/api/qr', () => ({
  validateQRToken: api.validateQRToken,
  getInviteDetails: api.getInviteDetails,
  acceptInvite: api.acceptInvite,
  listQRInvites: vi.fn(),
  createQRInvite: vi.fn(),
  revokeQRInvite: vi.fn(),
}))

const InviteRegister = (await import('@/pages/auth/InviteRegister')).default
const InviteLanding = (await import('@/pages/auth/InviteLanding')).default

const stageAdminUser = {
  id: 42,
  name: 'New Stage Admin',
  role: 'stage_admin',
  stage: { id: 2, name: 'Secondary' },
  church_id: 1,
  class_id: null,
} as unknown as User

const servantUser = {
  id: 43,
  name: 'New Servant',
  role: 'servant',
  stage: null,
  church_id: 1,
  class_id: null,
} as unknown as User

function stageAdminValidation(): ValidateQRResult {
  return {
    valid: true,
    type: 'admin_to_servant_invite',
    purpose: 'stage_admin_registration',
    role: 'stage_admin',
    role_label: 'Stage Secretary',
    invite: {} as ValidateQRResult['invite'],
    classes: [],
    church_id: 1,
    church_name: 'Grace Church',
    stage_id: 2,
    stage_name: 'Secondary',
    error_code: null,
  }
}

function servantValidation(): ValidateQRResult {
  return {
    valid: true,
    type: 'admin_to_servant_invite',
    purpose: 'servant_registration',
    role: 'servant',
    role_label: 'Servant',
    invite: {} as ValidateQRResult['invite'],
    classes: [],
    church_id: 1,
    church_name: 'Grace Church',
    error_code: null,
  }
}

function stageAdminDetails(): InviteDetails {
  return {
    valid: true,
    type: 'admin_to_servant_invite',
    type_label: 'Servant Invite',
    purpose: 'stage_admin_registration',
    role: 'stage_admin',
    role_label: 'Stage Secretary',
    creator_name: 'General Secretary',
    creator_class_id: null,
    creator_class_name: null,
    church_id: 1,
    church_name: 'Grace Church',
    class_id: null,
    class_name: null,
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
}

/**
 * Fill the registration form through its accessible labels.
 *
 * The previous version addressed inputs by positional index (`inputs[6]`),
 * which silently stopped filling the password fields as soon as the form grew
 * a required `address` field. Label-based queries cannot drift that way.
 */
function fillInviteForm(container: HTMLElement, password: string) {
  const form = within(container)
  const values: Array<[string, string]> = [
    ['auth.name', 'New User'],
    ['auth.email', 'new.user@login.test'],
    ['auth.birthday', '1990-01-01'],
    ['auth.phone', '01012345678'],
    ['common.address', '12 Nile Street'],
    ['auth.password', password],
    ['auth.confirmPassword', password],
  ]

  for (const [label, value] of values) {
    fireEvent.change(form.getByLabelText(label), { target: { value } })
  }

  fireEvent.submit(container.querySelector('form') as HTMLFormElement)
}

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('InviteRegister — backend role is shown and drives the redirect', () => {
  it('shows the Stage Admin role and assigned stage, then redirects to /stage', async () => {
    api.validateQRToken.mockResolvedValue(stageAdminValidation())
    auth.register.mockResolvedValue(stageAdminUser)

    const { container } = render(<InviteRegister />)

    await screen.findByText('auth.inviteRegister')
    fillInviteForm(container, 'Test@1234')

    await waitFor(() => expect(auth.register).toHaveBeenCalled())

    expect(await screen.findByText(/users\.roleStageAdmin/)).toBeTruthy()
    expect(screen.getByText('Secondary')).toBeTruthy()
    expect(screen.getByText('auth.stageAdminRegisteredNote')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'auth.continueToDashboard' }))

    expect(nav.navigate).toHaveBeenCalledWith('/stage')
  })

  it('shows a regular servant with no stage and redirects to /servant', async () => {
    api.validateQRToken.mockResolvedValue(servantValidation())
    auth.register.mockResolvedValue(servantUser)

    const { container } = render(<InviteRegister />)

    await screen.findByText('auth.inviteRegister')
    fillInviteForm(container, 'Test@1234')

    await waitFor(() => expect(auth.register).toHaveBeenCalled())

    expect(await screen.findByText(/users\.roleServant/)).toBeTruthy()
    expect(screen.queryByText('auth.stageAdminRegisteredNote')).toBeNull()
    expect(screen.queryByText('qr.stageLabel')).toBeNull()

    fireEvent.click(screen.getByRole('button', { name: 'auth.continueToDashboard' }))

    expect(nav.navigate).toHaveBeenCalledWith('/servant')
  })
})

describe('InviteLanding — registration success follows the granted role', () => {
  it('shows the Stage Admin role/stage and redirects to /stage', async () => {
    api.getInviteDetails.mockResolvedValue(stageAdminDetails())
    auth.register.mockResolvedValue(stageAdminUser)

    const { container } = render(<InviteLanding />)

    await screen.findByText(/Grace Church/)
    fillInviteForm(container, 'Test@1234')

    await waitFor(() => expect(auth.register).toHaveBeenCalled())

    expect(await screen.findByText('auth.stageAdminRegisteredNote')).toBeTruthy()
    expect(screen.getByText(/auth\.registeredAs/)).toBeTruthy()
    expect(screen.getByText(/users\.roleStageAdmin/)).toBeTruthy()
    expect(screen.getByText('Secondary')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'auth.continueToDashboard' }))

    expect(nav.navigate).toHaveBeenCalledWith('/stage')
  })
})
