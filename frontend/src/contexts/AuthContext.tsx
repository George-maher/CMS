/* eslint-disable react-refresh/only-export-components */
import { createContext, useEffect, useState, useSyncExternalStore, type ReactNode } from 'react'
import type { LoginPayload, RegisterPayload, User } from '@/types'
import * as authApi from '@/api/auth'
import type { AuthResult } from '@/api/auth'
import { logCatch } from '@/lib/debug'
import { clearAllData, purgeLegacyStoredTokens } from '@/lib/db'
import { clearRequestCache } from '@/api/client'
import {
  clearAuthSession,
  getAuthState,
  purgeLegacyAuthStorage,
  setAuthSession,
  setAuthUser,
  subscribeAuthState,
} from '@/lib/authStore'

interface AuthContextType {
  user: User | null
  token: string | null
  isAuthenticated: boolean
  isLoading: boolean
  login: (payload: LoginPayload) => Promise<AuthResult>
  platformLogin: (payload: LoginPayload) => Promise<AuthResult>
  register: (payload: RegisterPayload) => Promise<User>
  logout: () => Promise<void>
  refreshUser: () => Promise<void>
}

export const AuthContext = createContext<AuthContextType | undefined>(undefined)

function tokenFields(result: AuthResult) {
  return {
    token: result.token,
    refreshToken: result.refresh_token ?? null,
    accessExpiresAt: result.expires_at ?? null,
    refreshExpiresAt: result.refresh_expires_at ?? null,
    sessionId: result.session_id ?? null,
  }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  // Authentication lives strictly in memory (see `@/lib/authStore`). The
  // initial state is always unauthenticated: a page reload or browser restart
  // therefore requires signing in again, which is the deliberate trade-off for
  // never persisting bearer or refresh credentials in browser storage.
  const authState = useSyncExternalStore(subscribeAuthState, getAuthState, getAuthState)
  const [isLoading, setIsLoading] = useState(true)

  useEffect(() => {
    // Remove credentials written by pre-migration builds (localStorage keys +
    // legacy token fields in the IndexedDB sync queue). Cleanup only — never
    // read back as a session.
    purgeLegacyAuthStorage()
    purgeLegacyStoredTokens().catch(e => logCatch('AuthContext.purgeLegacyStoredTokens', e))
    setIsLoading(false)
  }, [])

  const login = async (payload: LoginPayload): Promise<AuthResult> => {
    const result = await authApi.login(payload)
    clearRequestCache()
    setAuthSession(result.user, tokenFields(result))
    purgeLegacyAuthStorage()
    // Wipe the offline write queue and IndexedDB response cache when a NEW
    // session starts so a previous tenant's queued writes can never be
    // replayed under this session.
    clearAllData().catch(e => logCatch('AuthContext.login.clearAllData', e))
    return result
  }

  const platformLogin = async (payload: LoginPayload): Promise<AuthResult> => {
    const result = await authApi.platformLogin(payload)
    clearRequestCache()
    setAuthSession(result.user, tokenFields(result))
    purgeLegacyAuthStorage()
    clearAllData().catch(e => logCatch('AuthContext.platformLogin.clearAllData', e))
    return result
  }

  const register = async (payload: RegisterPayload): Promise<User> => {
    // The backend resolves the role, church, stage and class from the validated
    // invitation. We return the created user so the success screen can show the
    // role/stage actually granted instead of guessing from the invite type.
    const result = await authApi.register(payload)
    return result.user
  }

  const logout = async () => {
    try {
      // Server-side revocation of the current session/token. If the access
      // token expired, the client refreshes once and retries this call.
      await authApi.logout()
    } catch (e) {
      logCatch('AuthContext.logout', e)
    }
    clearAuthSession()
    clearRequestCache()
    purgeLegacyAuthStorage()
    await clearAllData().catch(e => logCatch('AuthContext.clearAllData', e))
  }

  const refreshUser = async () => {
    const u = await authApi.getMe()
    setAuthUser(u)
  }

  return (
    <AuthContext.Provider
      value={{
        user: authState.user,
        token: authState.accessToken,
        isAuthenticated: !!authState.accessToken && !!authState.user,
        isLoading,
        login,
        platformLogin,
        register,
        logout,
        refreshUser,
      }}
    >
      {children}
    </AuthContext.Provider>
  )
}
