/**
 * In-memory authentication state.
 *
 * Security contract:
 *  - access and refresh credentials live ONLY in this module's memory;
 *  - nothing is written to localStorage, sessionStorage, IndexedDB or cookies;
 *  - a full page reload or browser restart drops the state, so the user must
 *    sign in again (there is deliberately no persistent credential store).
 *
 * The store is intentionally framework-agnostic so both the axios client and
 * React (`useSyncExternalStore`) observe the same state and a terminal refresh
 * failure clears the React session in the same tick.
 */
import type { User } from '@/types'

export interface AuthState {
  accessToken: string | null
  refreshToken: string | null
  accessExpiresAt: string | null
  refreshExpiresAt: string | null
  sessionId: number | null
  user: User | null
  /**
   * Increments whenever a NEW session starts or the current one is cleared.
   * A token rotation keeps the same epoch, so background sync can keep
   * working across refreshes but aborts when the user/session changes.
   */
  epoch: number
}

export interface AuthTokenInput {
  token: string
  refreshToken?: string | null
  accessExpiresAt?: string | null
  refreshExpiresAt?: string | null
  sessionId?: number | null
}

export interface RefreshedAuthInput extends AuthTokenInput {
  user?: User | null
}

const EMPTY_STATE: AuthState = {
  accessToken: null,
  refreshToken: null,
  accessExpiresAt: null,
  refreshExpiresAt: null,
  sessionId: null,
  user: null,
  epoch: 0,
}

const listeners = new Set<() => void>()
let state: AuthState = { ...EMPTY_STATE }
let epochCounter = 0

function emit(): void {
  listeners.forEach((listener) => listener())
}

export function subscribeAuthState(listener: () => void): () => void {
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

export function getAuthState(): AuthState {
  return state
}

export function setAuthSession(user: User, tokens: AuthTokenInput): void {
  epochCounter += 1
  state = {
    accessToken: tokens.token,
    refreshToken: tokens.refreshToken ?? null,
    accessExpiresAt: tokens.accessExpiresAt ?? null,
    refreshExpiresAt: tokens.refreshExpiresAt ?? null,
    sessionId: tokens.sessionId ?? null,
    user,
    epoch: epochCounter,
  }
  emit()
}

export function setAuthUser(user: User): void {
  if (state.user === null) return
  state = { ...state, user }
  emit()
}

/**
 * Apply the result of a refresh only if it still belongs to the session that
 * initiated it. A login/logout that raced the refresh wins.
 */
export function applyRefreshedTokens(expectedRefreshToken: string, refreshed: RefreshedAuthInput): boolean {
  if (state.refreshToken === null || state.refreshToken !== expectedRefreshToken) {
    return false
  }
  if (!refreshed.token) {
    return false
  }
  state = {
    ...state,
    accessToken: refreshed.token,
    refreshToken: refreshed.refreshToken ?? state.refreshToken,
    accessExpiresAt: refreshed.accessExpiresAt ?? null,
    refreshExpiresAt: refreshed.refreshExpiresAt ?? null,
    sessionId: refreshed.sessionId ?? state.sessionId,
    user: refreshed.user ?? state.user,
  }
  emit()
  return true
}

export function clearAuthSession(): void {
  if (
    state.accessToken === null &&
    state.refreshToken === null &&
    state.sessionId === null &&
    state.user === null
  ) {
    return
  }
  epochCounter += 1
  state = {
    accessToken: null,
    refreshToken: null,
    accessExpiresAt: null,
    refreshExpiresAt: null,
    sessionId: null,
    user: null,
    epoch: epochCounter,
  }
  emit()
}

export function getAccessToken(): string | null {
  return state.accessToken
}

export function getRefreshToken(): string | null {
  return state.refreshToken
}

export function getAuthEpoch(): number {
  return state.epoch
}

/** Cache-key scope that never embeds a credential. */
export function getAuthScope(): string {
  if (state.sessionId !== null) return `session-${state.sessionId}`
  return `epoch-${state.epoch}`
}

/**
 * Remove credentials written by pre-migration builds. This is a cleanup-only
 * operation: the app never reads these values back as authentication.
 */
export const LEGACY_AUTH_STORAGE_KEYS = ['auth_token', 'auth_user', 'auth_validated_at'] as const

export function purgeLegacyAuthStorage(): void {
  try {
    if (typeof localStorage !== 'undefined') {
      for (const key of LEGACY_AUTH_STORAGE_KEYS) {
        localStorage.removeItem(key)
      }
    }
  } catch {
    // localStorage can be blocked (private mode / sandbox); nothing to clean.
  }
}

// Best-effort cleanup as soon as the bundle loads so old tokens do not sit in
// persistent storage even before React mounts.
purgeLegacyAuthStorage()
