/**
 * Session teardown on 401 — exactly once.
 *
 * A page normally has several requests in flight when the session dies (the
 * page fetch, the staggered prefetch burst, a stale-while-revalidate refresh).
 * Before this latch existed, every one of those 401s cleared storage, wiped
 * IndexedDB and re-assigned `window.location.href` independently, so a single
 * expired token produced a burst of teardowns and duplicate navigations.
 *
 * These tests drive the real `@/api/client` interceptors with a stubbed
 * adapter, so they assert the observable contract: one teardown per session
 * death, one navigation, and no teardown at all on the public auth pages
 * (where a 401 is a wrong password, not a dead session).
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { clearAllData } = vi.hoisted(() => ({
  clearAllData: vi.fn(() => Promise.resolve()),
}))

vi.mock('@/lib/db', () => ({
  clearAllData,
  addToSyncQueue: vi.fn(),
}))

const { default: client } = await import('@/api/client')

interface LocationStub {
  pathname: string
  href: string
}

function stubLocation(pathname: string): LocationStub {
  const stub: LocationStub = { pathname, href: '' }
  Object.defineProperty(window, 'location', {
    configurable: true,
    writable: true,
    value: stub,
  })
  return stub
}

function unauthorized(config: unknown): never {
  throw Object.assign(new Error('Request failed with status code 401'), {
    isAxiosError: true,
    response: { status: 401, data: { success: false, code: 'UNAUTHORIZED' } },
    config,
  })
}

beforeEach(async () => {
  vi.clearAllMocks()
  localStorage.setItem('auth_token', 'dead-token')
  localStorage.setItem('auth_user', '{"id":1}')
  localStorage.setItem('auth_validated_at', String(Date.now()))

  // Release the module-level teardown latch through its real production path:
  // a successful request to an `/auth/*` endpoint proves the session is alive.
  // Without this the tests would depend on execution order.
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  client.defaults.adapter = async (config: any) => ({
    data: { data: { user: { id: 1 } } },
    status: 200,
    statusText: 'OK',
    headers: {},
    config,
  })
  await client.get('/auth/me')

  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  client.defaults.adapter = async (config: any) => unauthorized(config)
})

afterEach(() => {
  localStorage.clear()
})

describe('401 handling', () => {
  it('tears the session down and navigates once for concurrent 401s', async () => {
    const location = stubLocation('/admin/qr')

    const results = await Promise.allSettled([
      client.get('/qr/invites'),
      client.get('/users'),
      client.get('/stages'),
    ])

    // Every caller still receives its own rejection.
    expect(results.every(r => r.status === 'rejected')).toBe(true)

    expect(clearAllData).toHaveBeenCalledTimes(1)
    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(localStorage.getItem('auth_user')).toBeNull()
    expect(localStorage.getItem('auth_validated_at')).toBeNull()
    expect(location.href).toBe('/login')
  })

  it('does not wipe the session when a 401 comes from a public auth page', async () => {
    const location = stubLocation('/login')

    client.defaults.adapter = async (config) => {
      throw Object.assign(new Error('Unauthenticated.'), {
        isAxiosError: true,
        response: { status: 401, data: { message: 'These credentials do not match our records.' } },
        config,
      })
    }

    await expect(client.post('/auth/login', { email: 'a@b.test', password: 'wrong' })).rejects.toBeTruthy()

    expect(clearAllData).not.toHaveBeenCalled()
    expect(localStorage.getItem('auth_token')).toBe('dead-token')
    expect(location.href).toBe('')
  })
})
