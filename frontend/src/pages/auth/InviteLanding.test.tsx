/**
 * Invitation card contract for the primary QR entry point (`/invite/:token`).
 *
 * The card must render inside the shared, content-sized shell (a fixed-height
 * shell clipped the top of tall registration forms), and a member must be able
 * to attach a profile photo that is submitted with the registration payload.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import type { InviteDetails } from '@/api/qr'
import type { User } from '@/types'

const { toastMock, api, auth, nav, translate } = vi.hoisted(() => ({
  toastMock: Object.assign(vi.fn(), {
    success: vi.fn(),
    error: vi.fn(),
  }),
  api: {
    getInviteDetails: vi.fn(),
  },
  auth: {
    register: vi.fn(),
    logout: vi.fn(),
    isAuthenticated: false,
    user: null as User | null,
  },
  nav: { navigate: vi.fn() },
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
  useParams: () => ({ token: 'invite-token-123' }),
  useNavigate: () => nav.navigate,
}))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: auth.user,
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
  getInviteDetails: api.getInviteDetails,
}))

const InviteLanding = (await import('@/pages/auth/InviteLanding')).default

const inviteDetails = {
  valid: true,
  role: 'member',
  church_name: 'Grace Church',
  class_name: 'S1',
  stage_name: 'Primary',
  stage_id: 1,
  creator_name: 'Church Admin',
  expires_at: new Date(Date.now() + 60 * 60 * 1000).toISOString(),
  stages: [],
  classes: [],
  is_expired: false,
  is_used: false,
  is_revoked: false,
  error_message: null,
} as unknown as InviteDetails

const createdUser = {
  id: 7,
  name: 'Photo Member',
  email: 'photo.member@login.test',
  role: 'member',
  stage: null,
  avatar: 'https://cdn.example.test/profiles/avatar.png',
} as unknown as User

function fillRequiredFields(container: HTMLElement) {
  const values: Array<[string, string]> = [
    ['auth.name', 'Photo Member'],
    ['auth.email', 'photo.member@login.test'],
    ['auth.birthday', '1995-05-15'],
    ['auth.phone', '01012345678'],
    ['common.address', '12 Nile Street, Cairo'],
    ['auth.password', 'Test@1234'],
    ['auth.confirmPassword', 'Test@1234'],
  ]
  for (const [label, value] of values) {
    fireEvent.change(screen.getByLabelText(label), { target: { value } })
  }
  return container
}

beforeEach(() => {
  // jsdom does not implement object URLs; ImageUpload previews the selected
  // file through one.
  Object.defineProperty(URL, 'createObjectURL', { value: vi.fn(() => 'blob:avatar'), configurable: true })
  Object.defineProperty(URL, 'revokeObjectURL', { value: vi.fn(), configurable: true })

  auth.isAuthenticated = false
  auth.user = null
  api.getInviteDetails.mockResolvedValue(inviteDetails)
  auth.register.mockResolvedValue(createdUser)
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('InviteLanding invitation card', () => {
  it('renders inside the content-sized shared shell', async () => {
    const { container } = render(<InviteLanding />)

    await screen.findByText(/Grace Church/)

    expect(container.querySelector('.invite-shell')).not.toBeNull()
    expect(container.querySelector('.invite-card')).not.toBeNull()
    // The card is not a fixed-height box.
    expect(container.querySelector('.h-screen')).toBeNull()
  })

  it('never offers an authenticated user a role-changing accept action', async () => {
    auth.isAuthenticated = true
    auth.user = { ...createdUser, role: 'admin' } as unknown as User

    render(<InviteLanding />)

    await screen.findByText('auth.inviteSignedInTitle')
    expect(screen.queryByRole('button', { name: 'auth.acceptInvite' })).toBeNull()
    expect(screen.queryByText('auth.registerViaInvite')).toBeNull()
  })

  it('submits the selected profile photo with the registration payload', async () => {
    const { container } = render(<InviteLanding />)

    await screen.findByText(/Grace Church/)
    fillRequiredFields(container)

    const fileInput = container.querySelector('input[type="file"]') as HTMLInputElement
    expect(fileInput).not.toBeNull()

    const photo = new File(['avatar-bytes'], 'avatar.png', { type: 'image/png' })
    fireEvent.change(fileInput, { target: { files: [photo] } })

    fireEvent.submit(container.querySelector('form') as HTMLFormElement)

    await waitFor(() => expect(auth.register).toHaveBeenCalledTimes(1))

    const payload = auth.register.mock.calls[0]?.[0] as
      | { avatar?: File; class_id?: number }
      | undefined
    expect(payload).toBeDefined()
    expect(payload?.avatar).toBeInstanceOf(File)
    expect(payload?.class_id).toBeUndefined()
  })
})
