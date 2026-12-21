/**
 * In-memory authentication session contract.
 *
 * Security invariants pinned here:
 *  1. access and refresh tokens live ONLY in module memory — never in
 *     localStorage, sessionStorage, cookies or IndexedDB;
 *  2. a page reload / browser restart starts unauthenticated (no credential is
 *     read back from persistent storage, and pre-migration legacy keys are
 *     purged as cleanup only);
 *  3. a new session (login / platform login / logout) wipes the previous
 *     session's IndexedDB queue + cache and in-memory request cache;
 *  4. logout calls the backend so the server-side session is revoked.
 *
 * The API layer is mocked; the real AuthContext, authStore, IndexedDB queue
 * and request cache are used.
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { act, render, waitFor, cleanup } from '@testing-library/react'
import { useContext } from 'react'

const authApi = {
  login: vi.fn(),
  platformLogin: vi.fn(),
  register: vi.fn(),
  logout: vi.fn(),
  getMe: vi.fn(),
}

vi.mock('@/api/auth', () => ({ ...authApi }))

const { AuthProvider, AuthContext } = await import('@/contexts/AuthContext')
const { addToSyncQueue, getPendingSyncItems, getSyncQueueLength, cachePut, cacheGet } = await import('@/lib/db')
const { setCache, getCached, invalidateCache } = await import('@/lib/requestCache')
const { clearAuthSession, getAuthState } = await import('@/lib/authStore')

const CHURCH_A_TOKEN = 'token-tenant-a'
const CHURCH_B_TOKEN = 'token-tenant-b'

function user(churchId: number, role = 'admin') {
  return { id: churchId * 10, name: `Admin ${churchId}`, email: `a${churchId}@test.com`, role, church_id: churchId }
}

function authResult(token: string, churchId: number, role = 'admin') {
  return {
    token,
    token_type: 'Bearer',
    expires_in: 600,
    expires_at: new Date(Date.now() + 600_000).toISOString(),
    refresh_token: `refresh-${churchId}`,
    refresh_expires_at: new Date(Date.now() + 86_400_000).toISOString(),
    session_id: churchId,
    user: user(churchId, role),
  }
}

function Probe() {
  const { login, platformLogin, logout, refreshUser, user: current, token, isLoading, isAuthenticated } =
    useContext(AuthContext)!
  return (
    <button
      data-testid="probe"
      data-authenticated={String(isAuthenticated)}
      onClick={async () => {
        const action = (globalThis as { __action?: string }).__action
        if (action === 'login') await login({ email: 'x', password: 'y' })
        if (action === 'platformLogin') await platformLogin({ email: 'x', password: 'y' })
        if (action === 'logout') await logout()
        if (action === 'refresh') await refreshUser()
      }}
    >
      {isLoading ? 'loading' : `${current?.church_id ?? 'none'}/${token ?? 'none'}`}
    </button>
  )
}

function mount() {
  return render(
    <AuthProvider>
      <Probe />
    </AuthProvider>,
  )
}

async function trigger(action: string) {
  ;(globalThis as { __action?: string }).__action = action
  const { getByTestId } = mount()
  await act(async () => {
    getByTestId('probe').click()
  })
}

function expectNoPersistedCredentials(sessionInMemory = true) {
  expect(localStorage.getItem('auth_token')).toBeNull()
  expect(localStorage.getItem('auth_user')).toBeNull()
  expect(localStorage.getItem('auth_validated_at')).toBeNull()
  for (let i = 0; i < localStorage.length; i += 1) {
    const key = localStorage.key(i) ?? ''
    const value = localStorage.getItem(key) ?? ''
    expect(`${key}=${value}`).not.toContain('token-tenant')
    expect(`${key}=${value}`).not.toContain('refresh-')
  }
  expect(sessionStorage.length).toBe(0)
  expect(document.cookie).toBe('')
  // Session presence is asserted separately; persistent storage stays clean.
  expect(getAuthState().accessToken !== null).toBe(sessionInMemory)
}

describe('in-memory auth session', () => {
  beforeEach(() => {
    for (const fn of Object.values(authApi)) fn.mockReset()
    authApi.login.mockResolvedValue(authResult(CHURCH_A_TOKEN, 1))
    authApi.platformLogin.mockResolvedValue(authResult(CHURCH_B_TOKEN, 0, 'platform_admin'))
    authApi.logout.mockResolvedValue(undefined)
    authApi.getMe.mockResolvedValue(user(1))
    clearAuthSession()
    invalidateCache()
    localStorage.clear()
    sessionStorage.clear()
  })

  afterEach(() => {
    cleanup()
  })

  it('login keeps the session in memory and never writes browser persistent storage', async () => {
    await trigger('login')

    const state = getAuthState()
    expect(state.accessToken).toBe(CHURCH_A_TOKEN)
    expect(state.refreshToken).toBe('refresh-1')
    expect(state.user?.church_id).toBe(1)
    expectNoPersistedCredentials()
  })

  it('a reload starts unauthenticated and purges legacy localStorage credentials', async () => {
    localStorage.setItem('auth_token', CHURCH_A_TOKEN)
    localStorage.setItem('auth_user', JSON.stringify(user(1)))
    localStorage.setItem('auth_validated_at', '0')

    mount()

    await waitFor(() => {
      expect(localStorage.getItem('auth_token')).toBeNull()
    })
    expect(localStorage.getItem('auth_user')).toBeNull()
    expect(localStorage.getItem('auth_validated_at')).toBeNull()
    // Legacy tokens are cleanup-only: they must never become a session and
    // must not trigger a /auth/me validation request.
    expect(getAuthState().accessToken).toBeNull()
    expect(getAuthState().user).toBeNull()
    expect(authApi.getMe).not.toHaveBeenCalled()
  })

  it('a new login wipes the previous session offline queue', async () => {
    await trigger('login')
    await addToSyncQueue({
      operation: 'create',
      endpoint: '/attendances/record',
      method: 'POST',
      body: { member_id: 1 },
      status: 'pending',
      retries: 0,
    })
    expect(await getPendingSyncItems()).toHaveLength(1)

    authApi.login.mockResolvedValue(authResult(CHURCH_B_TOKEN, 2))
    cleanup()
    await trigger('login')

    await waitFor(async () => {
      expect(await getPendingSyncItems()).toHaveLength(0)
    })
    expect(await getSyncQueueLength()).toBe(0)
  })

  it('a new login wipes cached API responses from the previous session', async () => {
    setCache('session-1:/stages:{}', 'tenant-a-stages')
    expect(getCached('session-1:/stages:{}')).toBe('tenant-a-stages')

    await trigger('login')

    await waitFor(() => {
      expect(getCached('session-1:/stages:{}')).toBeNull()
    })
  })

  it('a platform login also wipes the previous tenant queue', async () => {
    await trigger('login')
    await addToSyncQueue({
      operation: 'create',
      endpoint: '/attendances/record',
      method: 'POST',
      body: {},
      status: 'pending',
      retries: 0,
    })
    expect(await getSyncQueueLength()).toBe(1)

    cleanup()
    await trigger('platformLogin')

    await waitFor(async () => {
      expect(await getPendingSyncItems()).toHaveLength(0)
    })
  })

  it('logout revokes the server session and clears memory, queue and cache', async () => {
    await trigger('login')
    await addToSyncQueue({
      operation: 'create',
      endpoint: '/attendances/record',
      method: 'POST',
      body: {},
      status: 'pending',
      retries: 0,
    })
    setCache('session-1:/stages:{}', 'cached')
    cleanup()

    await trigger('logout')

    expect(authApi.logout).toHaveBeenCalledTimes(1)
    expect(getAuthState().accessToken).toBeNull()
    expect(getAuthState().refreshToken).toBeNull()
    expect(getAuthState().user).toBeNull()
    expectNoPersistedCredentials(false)

    await waitFor(async () => {
      expect(await getSyncQueueLength()).toBe(0)
    })
    expect(getCached('session-1:/stages:{}')).toBeNull()
  })

  it('logging in twice in a row still ends with only the newest session', async () => {
    await trigger('login')
    cleanup()

    authApi.login.mockResolvedValue(authResult(CHURCH_B_TOKEN, 2))
    await trigger('login')

    expect(getAuthState().accessToken).toBe(CHURCH_B_TOKEN)
    expect(getAuthState().refreshToken).toBe('refresh-2')
    expectNoPersistedCredentials()
  })

  it('clears legacy auth keys even when login runs after a pre-migration page', async () => {
    localStorage.setItem('auth_token', 'stale-legacy-token')
    await trigger('login')

    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(getAuthState().accessToken).toBe(CHURCH_A_TOKEN)
  })

  it('the IndexedDB cache store is cleared by a session change', async () => {
    await cachePut('/stages', 'tenant-a-stages', 1)
    expect(await cacheGet('/stages')).toBe('tenant-a-stages')

    await trigger('login')

    await waitFor(async () => {
      expect(await cacheGet('/stages')).toBeUndefined()
    })
  })
})
