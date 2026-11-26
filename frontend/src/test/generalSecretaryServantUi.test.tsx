/**
 * General Secretary (`admin` / `assistant_admin`) user-provisioning UI.
 *
 * The backend is the security boundary (see
 * `backend/tests/Feature/GeneralSecretaryServantCreationTest.php`); these tests
 * pin the UX half of the same rule:
 *
 *  - the list screen offers "Add Servant", never "Add Member";
 *  - the create form has no role picker and no member-only fields;
 *  - a stage from the actor's own church can be assigned, and the payload never
 *    carries a class;
 *  - loading / empty / API-error states are rendered;
 *  - both General Secretary roles behave identically, while a Stage Admin keeps
 *    the member option.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import type { Stage } from '@/types'

const { toastMock, api, auth, t } = vi.hoisted(() => ({
  toastMock: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
  api: {
    listUsers: vi.fn(),
    createUser: vi.fn(),
    listStages: vi.fn(),
    getStageClasses: vi.fn(),
    getMemberProfile: vi.fn(),
    updateUser: vi.fn(),
    deleteUser: vi.fn(),
    promoteToAdmin: vi.fn(),
    demoteFromAdmin: vi.fn(),
    getUserBalance: vi.fn(),
    addBonusPoints: vi.fn(),
  },
  auth: {
    role: 'admin' as string,
  },
  // A stable `t` identity matters: screens list it as an effect dependency, and
  // a fresh function per render would re-trigger those effects forever.
  t: (key: string, fallback?: unknown) => (typeof fallback === 'string' ? fallback : key),
}))

vi.mock('react-hot-toast', () => ({ default: toastMock }))
vi.mock('react-i18next', () => ({
  initReactI18next: { type: '3rdParty', init: () => {} },
  useTranslation: () => ({
    t,
    i18n: { language: 'en', changeLanguage: vi.fn() },
  }),
}))
vi.mock('react-router-dom', () => ({
  useParams: () => ({ id: '5' }),
  useNavigate: () => vi.fn(),
}))
vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    user: { id: 1, name: 'Actor', role: auth.role, church_id: 1, stage_id: null },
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
vi.mock('@/api/users', () => ({
  listUsers: api.listUsers,
  createUser: api.createUser,
  getMemberProfile: api.getMemberProfile,
  updateUser: api.updateUser,
  deleteUser: api.deleteUser,
  promoteToAdmin: api.promoteToAdmin,
  demoteFromAdmin: api.demoteFromAdmin,
}))
vi.mock('@/api/stages', () => ({
  listStages: api.listStages,
  getStageClasses: api.getStageClasses,
}))
vi.mock('@/api/points', () => ({
  getUserBalance: api.getUserBalance,
  addBonusPoints: api.addBonusPoints,
}))
vi.mock('qrcode', () => ({
  default: { toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')) },
  toDataURL: vi.fn(() => Promise.resolve('data:image/png;base64,qr')),
}))

const AdminUsers = (await import('@/pages/admin/Users')).default
const AdminUserDetail = (await import('@/pages/admin/UserDetail')).default

const STAGE: Stage = {
  id: 2,
  name: 'Secondary',
  display_order: 1,
  classes_count: 3,
  created_at: '2026-01-01T00:00:00Z',
}

const OTHER_STAGE: Stage = {
  id: 3,
  name: 'Preparatory',
  display_order: 2,
  classes_count: 1,
  created_at: '2026-01-01T00:00:00Z',
}

const SERVANT = {
  id: 5,
  member_id: null,
  church_id: 1,
  church: { id: 1, name: 'Grace Church', slug: 'grace' },
  name: 'Assigned Servant',
  email: 'assigned.servant@login.test',
  birthday: null,
  age: null,
  role: 'servant' as const,
  role_label: 'Servant',
  class_id: null,
  stage_id: STAGE.id,
  classe: null,
  stage: { id: STAGE.id, name: STAGE.name },
  phone: null,
  address: null,
  member_address: null,
  avatar: null,
  is_active: true,
  application_status: 'approved' as const,
  email_verified_at: '2026-01-01T00:00:00Z',
  attendance_qr_token: null,
  total_points: 0,
  created_by: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
}

const PASSWORD = 'Test@1234'

beforeEach(() => {
  vi.clearAllMocks()
  auth.role = 'admin'
  api.listUsers.mockResolvedValue({
    data: [],
    meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
  })
  api.listStages.mockResolvedValue([STAGE, OTHER_STAGE])
  api.getStageClasses.mockResolvedValue([])
  api.createUser.mockResolvedValue({})
  api.getUserBalance.mockResolvedValue(0)
  api.getMemberProfile.mockResolvedValue({
    member: SERVANT,
    attendance: {
      total_attended: 0,
      total_sessions: 0,
      absences: 0,
      percentage: 0,
      this_month: 0,
      this_month_total: 0,
    },
    spiritual: {
      total_records: 0,
      mass_count: 0,
      confession_count: 0,
      communion_count: 0,
      this_month_mass: 0,
      this_month_confession: 0,
      this_month_communion: 0,
    },
  })
  api.updateUser.mockImplementation((_id: number, payload: Record<string, unknown>) =>
    Promise.resolve({ ...SERVANT, ...payload }),
  )
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

/** Fills the required fields of the create modal. */
function fillRequiredFields(): void {
  fireEvent.change(document.querySelector('#create-user-name') as HTMLInputElement, {
    target: { value: 'New Servant' },
  })
  fireEvent.change(document.querySelector('#create-user-email') as HTMLInputElement, {
    target: { value: 'new.servant@login.test' },
  })
  fireEvent.change(document.querySelector('#create-user-password') as HTMLInputElement, {
    target: { value: PASSWORD },
  })
  fireEvent.change(document.querySelector('#create-user-password-confirm') as HTMLInputElement, {
    target: { value: PASSWORD },
  })
}

async function openCreateModal(): Promise<void> {
  render(<AdminUsers />)
  fireEvent.click(await screen.findByRole('button', { name: 'users.addServant' }))
  await waitFor(() => expect(document.querySelector('#create-user-name')).toBeTruthy())
}

describe('Users screen — General Secretary provisioning', () => {
  it('offers "Add Servant" and never an add-member action', async () => {
    render(<AdminUsers />)

    expect(await screen.findByRole('button', { name: 'users.addServant' })).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'users.createUser' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'users.addMember' })).toBeNull()

    // The list surfaces the assigned stage so it is visible without opening the
    // detail page.
    expect(await screen.findByText('users.assignedStage')).toBeTruthy()
  })

  it('fixes the role to servant and hides member-only fields', async () => {
    await openCreateModal()

    // Role is not selectable at all.
    expect(document.querySelector('#create-user-role')).toBeNull()
    expect(document.querySelector('option[value="member"]')).toBeNull()

    // The fixed role is stated explicitly instead of silently omitted.
    expect(screen.getByText('users.roleServant')).toBeTruthy()
    expect(screen.getByText('users.servantOnlyNotice')).toBeTruthy()

    // Member-only inputs and class membership are not part of this flow.
    expect(document.querySelector('#create-user-member-id')).toBeNull()
    expect(document.querySelector('#create-user-member-address')).toBeNull()
    expect(document.querySelector('#create-user-class')).toBeNull()
  })

  it('submits role=servant with the selected stage and no class', async () => {
    await openCreateModal()

    const stageSelect = document.querySelector('#create-user-stage') as HTMLSelectElement
    expect(stageSelect).toBeTruthy()

    fireEvent.change(stageSelect, { target: { value: String(STAGE.id) } })
    await waitFor(() => expect(api.getStageClasses).toHaveBeenCalledWith(STAGE.id))

    fillRequiredFields()
    fireEvent.click(screen.getByRole('button', { name: 'common.create' }))

    await waitFor(() => expect(api.createUser).toHaveBeenCalledTimes(1))
    expect(api.createUser).toHaveBeenCalledWith(
      expect.objectContaining({
        role: 'servant',
        stage_id: STAGE.id,
        class_id: null,
        member_id: null,
        member_address: null,
      }),
    )
    expect(toastMock.success).toHaveBeenCalled()
  })

  it('allows creating a servant without a stage', async () => {
    await openCreateModal()

    fillRequiredFields()
    fireEvent.click(screen.getByRole('button', { name: 'common.create' }))

    await waitFor(() => expect(api.createUser).toHaveBeenCalledTimes(1))
    expect(api.createUser).toHaveBeenCalledWith(
      expect.objectContaining({ role: 'servant', stage_id: null }),
    )
  })

  it('explains that no stage exists instead of offering an empty picker', async () => {
    api.listStages.mockResolvedValue([])

    await openCreateModal()

    expect(await screen.findByText('users.noStagesForServant')).toBeTruthy()
    expect(document.querySelector('#create-user-stage')).toBeNull()
  })

  it('shows an API error with a retry action when stages cannot be loaded', async () => {
    api.listStages.mockRejectedValueOnce(new Error('network down'))

    await openCreateModal()

    expect(await screen.findByText('common.failedToLoad')).toBeTruthy()

    fireEvent.click(screen.getByRole('button', { name: 'common.retry' }))

    await waitFor(() => expect(api.listStages).toHaveBeenCalledTimes(2))
    await waitFor(() => expect(document.querySelector('#create-user-stage')).toBeTruthy())
  })

  it('maps a stage validation error from the API onto the stage field', async () => {
    api.createUser.mockRejectedValueOnce({
      response: {
        data: {
          message: 'Validation failed.',
          errors: { stage_id: ['The selected stage does not belong to your church.'] },
        },
      },
    })

    await openCreateModal()
    fillRequiredFields()
    fireEvent.click(screen.getByRole('button', { name: 'common.create' }))

    expect(await screen.findByText('The selected stage does not belong to your church.')).toBeTruthy()
    expect(document.querySelector('#create-user-stage-error')).toBeTruthy()
  })

  it('behaves identically for assistant_admin', async () => {
    auth.role = 'assistant_admin'

    await openCreateModal()

    expect(document.querySelector('#create-user-role')).toBeNull()
    expect(screen.getByText('users.servantOnlyNotice')).toBeTruthy()

    fireEvent.change(document.querySelector('#create-user-stage') as HTMLSelectElement, {
      target: { value: String(STAGE.id) },
    })
    fillRequiredFields()
    fireEvent.click(screen.getByRole('button', { name: 'common.create' }))

    await waitFor(() => expect(api.createUser).toHaveBeenCalledTimes(1))
    expect(api.createUser).toHaveBeenCalledWith(
      expect.objectContaining({ role: 'servant', stage_id: STAGE.id, class_id: null }),
    )
  })

  it('keeps the member option for a Stage Admin', async () => {
    auth.role = 'stage_admin'

    render(<AdminUsers />)
    fireEvent.click(await screen.findByRole('button', { name: 'users.createUser' }))

    await waitFor(() => expect(document.querySelector('#create-user-role')).toBeTruthy())
    expect(screen.queryByText('users.servantOnlyNotice')).toBeNull()
    expect(document.querySelector('option[value="member"]')).toBeTruthy()
    expect(document.querySelector('option[value="servant"]')).toBeTruthy()
    expect(screen.queryByText('users.addServant')).toBeNull()
  })
})

describe('User detail — servant stage assignment', () => {
  async function renderDetail(): Promise<void> {
    render(<AdminUserDetail />)
    await waitFor(() => expect(document.querySelector('#user-stage-select')).toBeTruthy())
  }

  it('shows the assigned stage and lets the General Secretary change it', async () => {
    await renderDetail()

    // The persisted stage is displayed (preferring `users.stage_id`).
    expect(screen.getAllByText(STAGE.name).length).toBeGreaterThan(0)
    expect(screen.getByText('users.changeStage')).toBeTruthy()

    fireEvent.change(document.querySelector('#user-stage-select') as HTMLSelectElement, {
      target: { value: String(OTHER_STAGE.id) },
    })

    fireEvent.click(screen.getByRole('button', { name: 'common.save' }))

    await waitFor(() => expect(api.updateUser).toHaveBeenCalledWith(SERVANT.id, { stage_id: OTHER_STAGE.id }))
    expect(toastMock.success).toHaveBeenCalledWith('users.stageUpdated')
  })

  it('offers no stage control to a Stage Admin', async () => {
    auth.role = 'stage_admin'

    render(<AdminUserDetail />)

    await waitFor(() => expect(screen.getByText(SERVANT.name)).toBeTruthy())
    expect(screen.queryByText('users.changeStage')).toBeNull()
    expect(document.querySelector('#user-stage-select')).toBeNull()
  })

  it('offers no stage control when the target is not a servant', async () => {
    api.getMemberProfile.mockResolvedValue({
      member: { ...SERVANT, role: 'member', stage_id: null, stage: null },
      attendance: {
        total_attended: 0,
        total_sessions: 0,
        absences: 0,
        percentage: 0,
        this_month: 0,
        this_month_total: 0,
      },
      spiritual: {
        total_records: 0,
        mass_count: 0,
        confession_count: 0,
        communion_count: 0,
        this_month_mass: 0,
        this_month_confession: 0,
        this_month_communion: 0,
      },
    })

    render(<AdminUserDetail />)

    await waitFor(() => expect(screen.getByText(SERVANT.name)).toBeTruthy())
    expect(screen.queryByText('users.changeStage')).toBeNull()
  })
})
