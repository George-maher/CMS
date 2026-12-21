/**
 * API client token lifecycle — refresh, single-flight, one retry, teardown.
 *
 * These tests drive the real `@/api/client` interceptors with a stubbed
 * axios adapter and the real in-memory auth store:
 *
 *  - an expired access token triggers ONE single-flight refresh shared by all
 *    concurrent 401s, the original request is retried at most once, and the
 *    rotated tokens replace the old ones in memory;
 *  - a failed / ambiguous refresh is terminal: the in-memory session is
 *    cleared, IndexedDB is wiped and the user is sent to /login once;
 *  - no refresh loop is possible (a 401 after the one retry tears down);
 *  - public auth-page 401s (wrong password) never refresh and never tear down
 *    a session;
 *  - a late 401 from a previous session never clears a newer session.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { clearAllData, addToSyncQueue } = vi.hoisted(() => ({
  clearAllData: vi.fn(() => Promise.resolve()),
  addToSyncQueue: vi.fn(() => Promise.resolve(1)),
}))

vi.mock('@/lib/db', () => ({
  clearAllData,
  addToSyncQueue,
}))

const { default: client, refreshClient, clearRequestCache } = await import('@/api/client')
const { setAuthSession, clearAuthSession, getAuthState } = await import('@/lib/authStore')

function expectNoStoredToken(...secrets: string[]) {
  for (let i = 0; i < localStorage.length; i += 1) {
    const key = localStorage.key(i) ?? ''
    const value = localStorage.getItem(key) ?? ''
    for (const secret of secrets) {
      expect(`${key}=${value}`).not.toContain(secret)
    }
  }
  expect(sessionStorage.length).toBe(0)
  expect(document.cookie).toBe('')
}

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

function testUser(id = 1) {
  return { id, name: `User ${id}`, email: `u${id}@test.com`, role: 'admin', church_id: id }
}

function signIn(accessToken = 'access-1', refreshToken: string | null = 'refresh-1', userId = 1) {
  setAuthSession(testUser(userId) as never, {
    token: accessToken,
    refreshToken,
    accessExpiresAt: new Date(Date.now() + 600_000).toISOString(),
    refreshExpiresAt: new Date(Date.now() + 86_400_000).toISOString(),
    sessionId: userId,
  })
}

function authHeader(config: { headers?: unknown }): string | undefined {
  const headers = config.headers as
    | { get?: (name: string) => unknown; Authorization?: unknown; authorization?: unknown }
    | undefined
  if (!headers) return undefined
  const raw = typeof headers.get === 'function' ? headers.get('Authorization') : (headers.Authorization ?? headers.authorization)
  return typeof raw === 'string' ? raw : undefined
}

function httpError(status: number, config: unknown, data: Record<string, unknown> = {}) {
  return Object.assign(new Error(`Request failed with status code ${status}`), {
    isAxiosError: true,
    response: { status, data },
    config,
  })
}

beforeEach(() => {
  vi.clearAllMocks()
  localStorage.clear()
  sessionStorage.clear()
  clearAuthSession()
  clearRequestCache()
  stubLocation('/admin/qr')
})

afterEach(() => {
  clearAuthSession()
})

describe('refresh on access-token expiry', () => {
  it('performs one single-flight refresh for concurrent 401s and retries each request once', async () => {
    signIn('access-1', 'refresh-1')
    const location = stubLocation('/admin/qr')
    const seen: string[] = []

    client.defaults.adapter = async (config) => {
      const header = authHeader(config)
      seen.push(header ?? '')
      if (header === 'Bearer access-2') {
        return {
          data: { success: true, data: { ok: config.url } },
          status: 200,
          statusText: 'OK',
          headers: {},
          config,
        }
      }
      throw httpError(401, config, { code: 'UNAUTHENTICATED' })
    }

    let refreshCalls = 0
    refreshClient.defaults.adapter = async (config) => {
      refreshCalls += 1
      // Delay so both callers are guaranteed to be waiting on the same
      // single-flight promise.
      await new Promise((resolve) => setTimeout(resolve, 10))
      expect(JSON.parse(String((config as { data?: unknown }).data))).toEqual({ refresh_token: 'refresh-1' })
      return {
        data: {
          success: true,
          data: {
            user: testUser(),
            token: 'access-2',
            token_type: 'Bearer',
            expires_in: 600,
            expires_at: new Date(Date.now() + 600_000).toISOString(),
            refresh_token: 'refresh-2',
            refresh_expires_at: new Date(Date.now() + 86_400_000).toISOString(),
            session_id: 1,
          },
        },
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
      }
    }

    const [first, second] = await Promise.all([client.get('/qr/invites'), client.get('/users')])

    expect(first.data.data.ok).toBe('/qr/invites')
    expect(second.data.data.ok).toBe('/users')
    expect(refreshCalls).toBe(1)
    expect(getAuthState().accessToken).toBe('access-2')
    expect(getAuthState().refreshToken).toBe('refresh-2')
    expect(clearAllData).not.toHaveBeenCalled()
    expect(location.href).toBe('')
    // Each request was attempted at most twice (initial + one retry).
    expect(seen.filter((h) => h === 'Bearer access-1')).toHaveLength(2)
    expect(seen.filter((h) => h === 'Bearer access-2')).toHaveLength(2)
    // No credential persisted anywhere.
    expectNoStoredToken('access-1', 'access-2', 'refresh-1', 'refresh-2')
  })

  it('never performs more than one retry when the replayed request still returns 401', async () => {
    signIn('access-1', 'refresh-1')
    const location = stubLocation('/admin/qr')
    let requestCalls = 0
    let refreshCalls = 0

    client.defaults.adapter = async (config) => {
      requestCalls += 1
      throw httpError(401, config, { code: 'UNAUTHENTICATED' })
    }
    refreshClient.defaults.adapter = async (config) => {
      refreshCalls += 1
      return {
        data: {
          data: {
            user: testUser(),
            token: 'access-2',
            token_type: 'Bearer',
            expires_in: 600,
            expires_at: new Date(Date.now() + 600_000).toISOString(),
            refresh_token: 'refresh-2',
            refresh_expires_at: new Date(Date.now() + 86_400_000).toISOString(),
            session_id: 1,
          },
        },
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
      }
    }

    await expect(client.get('/qr/invites')).rejects.toBeTruthy()

    expect(refreshCalls).toBe(1)
    expect(requestCalls).toBe(2)
    expect(getAuthState().accessToken).toBeNull()
    expect(getAuthState().refreshToken).toBeNull()
    expect(clearAllData).toHaveBeenCalledTimes(1)
    expect(location.href).toBe('/login')
  })
})

describe('terminal refresh failure', () => {
  it('clears the in-memory session once and navigates once for concurrent 401s', async () => {
    signIn('access-1', 'refresh-1')
    const location = stubLocation('/admin/qr')
    let refreshCalls = 0

    client.defaults.adapter = async (config) => {
      throw httpError(401, config, { code: 'UNAUTHENTICATED' })
    }
    refreshClient.defaults.adapter = async (config) => {
      refreshCalls += 1
      await new Promise((resolve) => setTimeout(resolve, 5))
      throw httpError(401, config, { code: 'INVALID_REFRESH_TOKEN' })
    }

    const results = await Promise.allSettled([
      client.get('/qr/invites'),
      client.get('/users'),
      client.get('/stages'),
    ])

    expect(results.every((r) => r.status === 'rejected')).toBe(true)
    expect(refreshCalls).toBe(1)
    expect(clearAllData).toHaveBeenCalledTimes(1)
    expect(getAuthState().accessToken).toBeNull()
    expect(getAuthState().refreshToken).toBeNull()
    expect(getAuthState().user).toBeNull()
    expect(location.href).toBe('/login')
    expectNoStoredToken('access-1', 'access-2', 'refresh-1', 'refresh-2')
  })

  it('treats a timeout / lost refresh response as terminal without replaying the old refresh token', async () => {
    signIn('access-1', 'refresh-1')
    const location = stubLocation('/admin/qr')
    let refreshCalls = 0

    client.defaults.adapter = async (config) => {
      throw httpError(401, config, { code: 'UNAUTHENTICATED' })
    }
    refreshClient.defaults.adapter = async () => {
      refreshCalls += 1
      // No response: the server may or may not have rotated the token.
      throw new Error('timeout of 10000ms exceeded')
    }

    await expect(client.get('/qr/invites')).rejects.toBeTruthy()

    // Exactly one refresh attempt; the old refresh token is never replayed
    // (replaying a consumed token would trigger reuse detection anyway).
    expect(refreshCalls).toBe(1)
    expect(getAuthState().accessToken).toBeNull()
    expect(getAuthState().user).toBeNull()
    expect(clearAllData).toHaveBeenCalledTimes(1)
    expect(location.href).toBe('/login')
  })

  it('does not call the refresh endpoint when the session has no refresh token', async () => {
    signIn('access-1', null)
    const location = stubLocation('/admin/qr')
    let refreshCalls = 0

    client.defaults.adapter = async (config) => {
      throw httpError(401, config, { code: 'UNAUTHENTICATED' })
    }
    refreshClient.defaults.adapter = async (config) => {
      refreshCalls += 1
      throw httpError(401, config)
    }

    await expect(client.get('/qr/invites')).rejects.toBeTruthy()

    expect(refreshCalls).toBe(0)
    expect(getAuthState().accessToken).toBeNull()
    expect(clearAllData).toHaveBeenCalledTimes(1)
    expect(location.href).toBe('/login')
  })
})

describe('public auth pages and stale sessions', () => {
  it('does not refresh or wipe anything when a 401 comes from a public login page', async () => {
    const location = stubLocation('/login')
    signIn('access-1', 'refresh-1')
    let refreshCalls = 0

    refreshClient.defaults.adapter = async (config) => {
      refreshCalls += 1
      return { data: {}, status: 200, statusText: 'OK', headers: {}, config }
    }
    client.defaults.adapter = async (config) => {
      throw httpError(401, config, { code: 'LOGIN_FAILED', message: 'These credentials do not match our records.' })
    }

    await expect(client.post('/auth/login', { email: 'a@b.test', password: 'wrong' })).rejects.toBeTruthy()

    expect(refreshCalls).toBe(0)
    expect(clearAllData).not.toHaveBeenCalled()
    expect(getAuthState().accessToken).toBe('access-1')
    expect(location.href).toBe('')
  })

  it('a late 401 from an old session cannot clear a newly logged-in session', async () => {
    signIn('old-access', 'old-refresh', 1)
    const location = stubLocation('/admin/qr')

    let releaseOldRequest!: () => void
    const gate = new Promise<void>((resolve) => {
      releaseOldRequest = resolve
    })
    let markOldStarted!: () => void
    const oldStarted = new Promise<void>((resolve) => {
      markOldStarted = resolve
    })

    client.defaults.adapter = async (config) => {
      if (authHeader(config) === 'Bearer old-access') {
        markOldStarted()
        await gate
        throw httpError(401, config, { code: 'UNAUTHENTICATED' })
      }
      return { data: { ok: true }, status: 200, statusText: 'OK', headers: {}, config }
    }

    const oldRequest = client.get('/qr/invites')
    // Wait until the old request has actually left the interceptor with the
    // old session's captured epoch, then switch sessions while it is in flight.
    await oldStarted
    signIn('new-access', 'new-refresh', 2)
    releaseOldRequest()

    await expect(oldRequest).rejects.toBeTruthy()

    expect(getAuthState().accessToken).toBe('new-access')
    expect(getAuthState().refreshToken).toBe('new-refresh')
    expect(getAuthState().user?.id).toBe(2)
    expect(clearAllData).not.toHaveBeenCalled()
    expect(location.href).toBe('')
  })

  it('does not refresh when the 401 is for /auth/login even from a protected page', async () => {
    signIn('access-1', 'refresh-1')
    stubLocation('/admin/qr')
    let refreshCalls = 0

    refreshClient.defaults.adapter = async (config) => {
      refreshCalls += 1
      return { data: {}, status: 200, statusText: 'OK', headers: {}, config }
    }
    client.defaults.adapter = async (config) => {
      throw httpError(401, config, { code: 'LOGIN_FAILED' })
    }

    await expect(client.post('/auth/login', { email: 'a@b.test', password: 'wrong' })).rejects.toBeTruthy()

    expect(refreshCalls).toBe(0)
  })
})
