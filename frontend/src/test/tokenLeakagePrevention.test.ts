/**
 * Credential leakage prevention on the client.
 *
 * Tokens must never reach browser persistent storage, URL query strings,
 * console/debug output, or cached-request identifiers.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'

const { logAxiosError, logCatch, sanitizeForLog } = await import('@/lib/debug')
const {
  setAuthSession,
  clearAuthSession,
  getAuthScope,
  purgeLegacyAuthStorage,
  LEGACY_AUTH_STORAGE_KEYS,
} = await import('@/lib/authStore')

const SECRET_ACCESS = 'secret-access-token-value-123'
const SECRET_REFRESH = 'secret-refresh-token-value-456'

afterEach(() => {
  clearAuthSession()
  localStorage.clear()
  sessionStorage.clear()
})

describe('debug log sanitization', () => {
  it('redacts token/password/authorization fields recursively', () => {
    const redacted = sanitizeForLog({
      access_token: SECRET_ACCESS,
      refresh_token: SECRET_REFRESH,
      nested: {
        password: 'hunter2',
        headers: { Authorization: `Bearer ${SECRET_ACCESS}`, Cookie: 'session=abc' },
        safe: 'keep-me',
      },
    }) as Record<string, unknown>

    const serialized = JSON.stringify(redacted)
    expect(serialized).not.toContain(SECRET_ACCESS)
    expect(serialized).not.toContain(SECRET_REFRESH)
    expect(serialized).not.toContain('hunter2')
    expect(serialized).not.toContain('session=abc')
    expect(serialized).toContain('keep-me')
  })

  it('redacts embedded credential strings in messages', () => {
    const output = sanitizeForLog(`refresh_token=${SECRET_REFRESH}&token=${SECRET_ACCESS}`)
    expect(String(output)).not.toContain(SECRET_REFRESH)
    expect(String(output)).not.toContain(SECRET_ACCESS)
  })

  it('logCatch/logAxiosError never print raw tokens', () => {
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {})
    const consoleGroup = vi.spyOn(console, 'group').mockImplementation(() => {})
    const consoleGroupEnd = vi.spyOn(console, 'groupEnd').mockImplementation(() => {})

    const axiosLikeError = Object.assign(new Error('Request failed'), {
      config: {
        url: `/auth/refresh?token=${SECRET_ACCESS}`,
        method: 'post',
        data: JSON.stringify({ refresh_token: SECRET_REFRESH }),
      },
      response: {
        status: 401,
        data: { refresh_token: SECRET_REFRESH, token: SECRET_ACCESS },
      },
    })

    logCatch('test', axiosLikeError)
    logAxiosError('test', axiosLikeError as never)

    const printed = consoleError.mock.calls.flat().map(String).join('\n')
    expect(printed).not.toContain(SECRET_ACCESS)
    expect(printed).not.toContain(SECRET_REFRESH)

    consoleError.mockRestore()
    consoleGroup.mockRestore()
    consoleGroupEnd.mockRestore()
  })
})

describe('browser storage invariants', () => {
  it('setAuthSession stores tokens only in memory', () => {
    setAuthSession(
      { id: 1, name: 'User', email: 'u@test.com', role: 'admin', church_id: 1 } as never,
      {
        token: SECRET_ACCESS,
        refreshToken: SECRET_REFRESH,
        accessExpiresAt: new Date(Date.now() + 600_000).toISOString(),
        refreshExpiresAt: new Date(Date.now() + 86_400_000).toISOString(),
        sessionId: 9,
      },
    )

    expect(localStorage.length).toBe(0)
    expect(sessionStorage.length).toBe(0)
    expect(document.cookie).toBe('')
    expect(getAuthScope()).toBe('session-9')
    expect(getAuthScope()).not.toContain(SECRET_ACCESS)
  })

  it('purgeLegacyAuthStorage removes only legacy auth keys', () => {
    localStorage.setItem('i18nextLng', 'ar')
    localStorage.setItem('theme', 'dark')
    for (const key of LEGACY_AUTH_STORAGE_KEYS) {
      localStorage.setItem(key, 'legacy-value')
    }

    purgeLegacyAuthStorage()

    for (const key of LEGACY_AUTH_STORAGE_KEYS) {
      expect(localStorage.getItem(key)).toBeNull()
    }
    expect(localStorage.getItem('i18nextLng')).toBe('ar')
    expect(localStorage.getItem('theme')).toBe('dark')
  })
})
