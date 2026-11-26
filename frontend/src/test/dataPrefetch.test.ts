/**
 * Data preheat role matrix.
 *
 * `preheatData` mirrors the first API call of each dashboard, so it must never
 * request an endpoint the role is not allowed to use. The regression pinned
 * here is the General Secretary (`admin` / `assistant_admin`): the backend
 * rejects every `/events` endpoint for those roles with 403
 * (`EventAuthorizationService::assertRoleMayUseEvents`), so preheating
 * `listEvents` produced a guaranteed failed request on every login.
 *
 * Stage admins, servants and members keep event access and must still preheat.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@/lib/debug', () => ({ logCatch: vi.fn(), logError: vi.fn() }))

vi.mock('@/api/dashboard', () => ({
  getDashboardStats: vi.fn(() => Promise.resolve({})),
}))

vi.mock('@/api/attendance', () => ({
  getAttendanceHistory: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
  getAttendanceStats: vi.fn(() => Promise.resolve({})),
  getFilteredAttendances: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
  getTodayAttendance: vi.fn(() => Promise.resolve([])),
}))

vi.mock('@/api/users', () => ({
  getMembers: vi.fn(() => Promise.resolve([])),
  listUsers: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
}))

vi.mock('@/api/stages', () => ({
  listStages: vi.fn(() => Promise.resolve([])),
}))

vi.mock('@/api/structure', () => ({
  getMyClasses: vi.fn(() => Promise.resolve([])),
  listStructureClasses: vi.fn(() => Promise.resolve([])),
}))

vi.mock('@/api/events', () => ({
  getMyAssignedEvents: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
  listEvents: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
}))

vi.mock('@/api/passwordResetRequests', () => ({
  listPasswordResetRequests: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
}))

vi.mock('@/api/profileUpdateRequests', () => ({
  listProfileUpdateRequests: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
}))

vi.mock('@/api/qr', () => ({
  listQRInvites: vi.fn(() => Promise.resolve({ data: [], meta: {} })),
}))

const { listEvents } = await import('@/api/events')
const { preheatData, resetPreheat } = await import('@/lib/dataPrefetch')

/** Run every staggered preheat task and settle the promises they return. */
async function runPreheat(role: string): Promise<void> {
  preheatData(role)
  await vi.runAllTimersAsync()
}

describe('preheatData', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
    resetPreheat()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('never preheats events for the General Secretary (admin)', async () => {
    await runPreheat('admin')

    expect(listEvents).not.toHaveBeenCalled()
  })

  it('never preheats events for the General Secretary (assistant_admin)', async () => {
    await runPreheat('assistant_admin')

    expect(listEvents).not.toHaveBeenCalled()
  })

  it('still preheats events for stage admins', async () => {
    await runPreheat('stage_admin')

    expect(listEvents).toHaveBeenCalledWith({ page: 1, per_page: 15, upcoming: false })
  })

  it('still preheats events for servants', async () => {
    await runPreheat('servant')

    expect(listEvents).toHaveBeenCalledWith({ upcoming: true, per_page: 3 })
  })

  it('still preheats events for members', async () => {
    await runPreheat('member')

    expect(listEvents).toHaveBeenCalledWith({ per_page: 50 })
  })
})
