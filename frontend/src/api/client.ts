import axios, { type AxiosError } from 'axios'
import { logAxiosError } from '@/lib/debug'
import { getRetryAfterSeconds, MAX_RATE_LIMIT_RETRY_WAIT_SECONDS } from '@/lib/apiError'
import { addToSyncQueue, clearAllData } from '@/lib/db'
import { API_BASE_URL } from '@/lib/apiUrl'
import { getCached, setCache, isStale, getInflight, setInflight, invalidateCache, getGeneration } from '@/lib/requestCache'
import { recordApiTiming } from '@/lib/perf'
import {
  applyRefreshedTokens,
  clearAuthSession,
  getAccessToken,
  getAuthEpoch,
  getAuthScope,
  getAuthState,
  getRefreshToken,
  purgeLegacyAuthStorage,
} from '@/lib/authStore'

/*
 * VITE_API_URL handling:
 *   In production (Vercel + Railway), set VITE_API_URL to your Railway backend URL
 *   WITHOUT a trailing slash, WITHOUT the /api prefix:
 *     VITE_API_URL=https://your-railway-app.up.railway.app
 *   For Docker dev, leave as default:
 *     VITE_API_URL=/api
 *
 * The base URL is built once in `@/lib/apiUrl` and imported, so the live
 * client and the offline replay loop cannot derive it two different ways.
 * It always resolves to `<origin>/api/v1`, regardless of whether VITE_API_URL
 * already includes /api, matching Laravel's automatic /api prefix.
 *
 * Credentials are sent explicitly in the `Authorization: Bearer` header from
 * the in-memory auth store. `withCredentials: true` is kept only so the
 * existing CORS preflight contract (Origin header sent on cross-origin
 * requests, credentials mode allowed) does not change; no authentication
 * cookie is set or read by the backend.
 */
const client = axios.create({
  baseURL: API_BASE_URL,
  withCredentials: true,
  headers: { Accept: 'application/json' },
})

/*
 * Bare axios instances used for out-of-band calls that must NOT pass through
 * the main response interceptor:
 *
 *  - `networkClient` for stale-while-revalidate background GETs;
 *  - `refreshClient` for the single-flight refresh call (otherwise a 401 from
 *    /auth/refresh would recurse into the refresh handler forever).
 *
 * Using instances (instead of `axios.get` with a relative URL) guarantees the
 * relative URL resolves against the API base URL and not against the SPA origin.
 * Both are exported so tests can substitute a transport adapter.
 */
const networkClient = axios.create({
  baseURL: API_BASE_URL,
  withCredentials: true,
  headers: { Accept: 'application/json' },
})

export const refreshClient = axios.create({
  baseURL: API_BASE_URL,
  withCredentials: true,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
})

/* -------------------------------------------------------------------------- */
/* Public-route detection and session teardown                                 */
/* -------------------------------------------------------------------------- */

const PUBLIC_PATHS = ['/login', '/register', '/invite/', '/forgot-password', '/chconfirmation777']

function onPublicPage(): boolean {
  if (typeof window === 'undefined' || !window.location) return false
  const pathname = window.location.pathname || ''
  return PUBLIC_PATHS.some((p) => pathname.startsWith(p))
}

/*
 * One teardown, one navigation per session epoch.
 *
 * Concurrent 401s from requests that belonged to the same session share one
 * teardown promise and one navigation. Requests that belonged to a previous
 * session (their captured epoch no longer matches the current store) cannot
 * clear a newer session that logged in while they were in flight.
 */
let teardownPromise: Promise<void> | null = null
let lastTornDownEpoch: number | null = null

function endSession(expectedEpoch?: number): Promise<void> {
  const currentEpoch = getAuthEpoch()
  const currentState = getAuthState()

  // A newer session has started since the failing request was issued.
  if (expectedEpoch !== undefined && expectedEpoch !== currentEpoch && currentState.user !== null) {
    return Promise.resolve()
  }

  // This epoch was already torn down (possibly by an earlier concurrent 401).
  if (expectedEpoch !== undefined && expectedEpoch === lastTornDownEpoch) {
    return teardownPromise ?? Promise.resolve()
  }
  if (teardownPromise !== null) {
    return teardownPromise
  }

  const epoch = currentEpoch
  lastTornDownEpoch = epoch

  // Drop memory-only credentials synchronously so no queued request can pick
  // up the dead token while IndexedDB is being wiped.
  clearAuthSession()
  clearRequestCache()
  purgeLegacyAuthStorage()

  const promise = clearAllData()
    .catch(() => {})
    .then(() => {
      if (onPublicPage()) return
      if (typeof window !== 'undefined' && window.location) {
        window.location.href = '/login'
      }
    })
    .finally(() => {
      if (teardownPromise === promise) {
        teardownPromise = null
      }
    })

  teardownPromise = promise
  return promise
}

/* -------------------------------------------------------------------------- */
/* Single-flight refresh                                                       */
/* -------------------------------------------------------------------------- */

class AuthSessionChangedError extends Error {
  code = 'AUTH_SESSION_CHANGED'
}

let refreshPromise: Promise<string> | null = null

/**
 * Rotate the refresh token once for every concurrent caller.
 *
 * The backend rotates refresh tokens atomically and revokes the whole session
 * on reuse. Two parallel refresh requests with the same refresh token would
 * therefore look like token theft and kill the session, so every 401 in the
 * page (including background stale-while-revalidate requests) awaits this one
 * promise.
 *
 * Failure policy (honest about ambiguity):
 *  - Any failure, including a network error or a timeout AFTER the request may
 *    have reached the server, is terminal for this in-memory session. The old
 *    refresh token may already have been rotated; replaying it would trigger
 *    reuse detection anyway. The client clears the in-memory session and asks
 *    the user to sign in again instead of retrying with a possibly-consumed
 *    credential.
 *  - If the session changed (login/logout) while the refresh was in flight,
 *    the result is discarded and the new session is left untouched.
 */
export function refreshAccessToken(): Promise<string> {
  if (refreshPromise !== null) return refreshPromise

  const currentRefreshToken = getRefreshToken()
  const epochAtStart = getAuthEpoch()

  if (!currentRefreshToken) {
    return Promise.reject(new Error('No refresh token available'))
  }

  const promise = (async (): Promise<string> => {
    try {
      const response = await refreshClient.post('/auth/refresh', {
        refresh_token: currentRefreshToken,
      })
      const payload = (response.data?.data ?? response.data) as {
        token?: unknown
        refresh_token?: unknown
        expires_at?: unknown
        refresh_expires_at?: unknown
        session_id?: unknown
        user?: unknown
      } | null

      if (!payload || typeof payload.token !== 'string' || payload.token === '') {
        throw new Error('Invalid refresh response')
      }

      const applied = applyRefreshedTokens(currentRefreshToken, {
        token: payload.token,
        refreshToken: typeof payload.refresh_token === 'string' ? payload.refresh_token : null,
        accessExpiresAt: typeof payload.expires_at === 'string' ? payload.expires_at : null,
        refreshExpiresAt: typeof payload.refresh_expires_at === 'string' ? payload.refresh_expires_at : null,
        sessionId: typeof payload.session_id === 'number' ? payload.session_id : null,
        user: (payload.user && typeof payload.user === 'object' ? payload.user : null) as ReturnType<
          typeof getAuthState
        >['user'],
      })

      if (!applied) {
        throw new AuthSessionChangedError('Session changed during refresh')
      }

      return payload.token
    } catch (error) {
      if (error instanceof AuthSessionChangedError) {
        throw error
      }

      // Only tear down if the session that started this refresh is still the
      // active session. A login that happened meanwhile owns the store now.
      if (getAuthEpoch() === epochAtStart && getRefreshToken() === currentRefreshToken) {
        await endSession(epochAtStart)
      }
      throw error
    }
  })()

  refreshPromise = promise
  void promise.then(
    () => {
      if (refreshPromise === promise) {
        refreshPromise = null
      }
    },
    () => {
      if (refreshPromise === promise) {
        refreshPromise = null
      }
    },
  )
  return promise
}

/* -------------------------------------------------------------------------- */
/* Offline write whitelist + mutation cache invalidation                       */
/* -------------------------------------------------------------------------- */

/**
 * Endpoints whose writes are safe to replay later, and are queued when the
 * device is offline.
 *
 * These are matched against `config.url`, which is the RELATIVE path the API
 * layer passes to `client.post(...)` — e.g. `/attendances/record`. The `/api/v1`
 * prefix is only ever applied to the instance's `baseURL` (see
 * `@/lib/apiUrl`); it never appears in `config.url`.
 *
 * Only attendance is offline-writable. Attendance is the one write where
 * losing it to a dropped connection is a real loss of a business record, and
 * the backend rejects an exact replay as a duplicate (`AttendanceService`
 * checks for the day's attendance and a unique index backs it up), so
 * at-least-once delivery here degrades safely to at-most-once.
 *
 * Queued items never carry a bearer token. Replay uses the live in-memory
 * access token and only runs while an authenticated session exists.
 *
 * Pinned by `src/test/offlineAttendancePath.test.ts`, which drives the real
 * interceptor rather than matching a pattern against this source text.
 */
const OFFLINE_WRITABLE_PATTERNS = [
  /^\/attendances\/record$/,
  /^\/attendances\/record-by-member-id$/,
]

/*
 * ---------------------------------------------------------------------------
 * Mutation → cache-key invalidation
 * ---------------------------------------------------------------------------
 * Every GET response is cached (URL + params, scoped by auth session/epoch —
 * never by the raw token). After a successful mutation, affected GET cache
 * keys are purged so the next read reflects authoritative server state.
 */
const MUTATION_SKIP_URL_FRAGMENTS = [
  '/track-view',
  // Auth lifecycle is handled by AuthContext (cache cleared on login/logout).
  '/auth/',
]

const MUTATION_CACHE_INVALIDATIONS: ReadonlyArray<readonly [string, string[]]> = [
  // User management (create/update/delete/promote/demote/regenerate token)
  ['/users', ['/users', '/dashboard', '/leaderboard', '/notifications']],
  // Own profile update
  ['/profile', ['/users', '/notifications']],
  // Profile update requests (submit/approve/reject) — also stale the user data they change
  ['/profile-update-requests', ['/profile-update-requests', '/users', '/dashboard', '/notifications']],
  // Password reset requests (submit/approve/reject/reset-password)
  ['/password-reset-requests', ['/password-reset-requests', '/notifications']],
  // Membership requests — approval creates a real member
  ['/membership-requests', ['/membership-requests', '/users', '/dashboard', '/notifications']],
  // Platform church applications — status/counts change after approve/reject
  ['/platform/applications', ['/platform/applications', '/platform/dashboard', '/church', '/notifications']],
  // Platform church deletion/restore — dashboard counters
  ['/platform/churches', ['/platform/churches', '/platform/dashboard', '/church', '/notifications']],
  // Stages — list + any structure/class view that embeds stage data
  ['/stages', ['/stages', '/structure', '/classes']],
  // Classes — assignments also stale stage counts + user memberships
  ['/classes', ['/classes', '/structure', '/stages', '/users']],
  // Attendance contexts CRUD/toggle
  ['/attendance-contexts', ['/attendance-contexts', '/notifications']],
  // Daily verses CRUD/activate
  ['/verses', ['/verses', '/notifications']],
  // Feedback submit/resolve/reply/mark-seen
  ['/feedback', ['/feedback', '/notifications']],
  // Events (CRUD, lifecycle, registrations, buses, payments, sessions, speakers, accommodation)
  ['/events', ['/events', '/notifications']],
  // QR invites create/revoke
  ['/qr/invites', ['/qr/invites']],
  // QR invite accept — changes the accepting user's class/church
  ['/invite/', ['/invite/', '/users', '/structure', '/notifications']],
  // Daily spiritual records
  ['/spiritual-records', ['/spiritual-records', '/notifications']],
  // Bonus points award
  ['/points', ['/points', '/leaderboard', '/dashboard', '/notifications']],
  // Notification read-state mutations
  ['/notifications', ['/notifications']],
  // Attendance recording — also adds points
  ['/attendances', ['/attendances', '/points', '/leaderboard', '/dashboard', '/notifications']],
  // Storage uploads that change displayed resources
  ['/storage/upload-profile-image', ['/users', '/notifications']],
  ['/storage/upload-event-image', ['/events']],
]

function invalidateForMutation(url: string): void {
  if (MUTATION_SKIP_URL_FRAGMENTS.some((frag) => url.includes(frag))) return
  for (const [fragment, patterns] of MUTATION_CACHE_INVALIDATIONS) {
    if (url.includes(fragment)) {
      for (const pattern of patterns) invalidateCache(pattern)
    }
  }
}

function isAuthEndpoint(url: string | undefined): boolean {
  return typeof url === 'string' && url.startsWith('/auth/')
}

function buildCacheKey(url: string, params: unknown): string {
  return `${getAuthScope()}:${url}:${JSON.stringify(params || {})}`
}

interface AuthRequestMetadata {
  metadata?: { startTime?: number }
  _authEpoch?: number
  _authRetry?: boolean
  _retryCount?: number
}

/* -------------------------------------------------------------------------- */
/* Request interceptor                                                         */
/* -------------------------------------------------------------------------- */

client.interceptors.request.use(async (config) => {
  const meta = config as typeof config & AuthRequestMetadata

  // Record request start time for perf monitoring
  if (config.method === 'get' && config.url && !config.url.includes('/auth/me')) {
    meta.metadata = { startTime: Date.now() }
  }

  // Capture the session epoch this request belongs to, so a late 401 from an
  // old session cannot tear down a newly established one.
  meta._authEpoch = getAuthEpoch()

  if (!navigator.onLine && config.method && ['post', 'put', 'patch', 'delete'].includes(config.method) && config.url) {
    const isOfflineWritable = OFFLINE_WRITABLE_PATTERNS.some((p) => p.test(config.url || ''))
    if (isOfflineWritable) {
      // Never persist a bearer token with the queued request; replay signs
      // with the live in-memory token of the session that owns the queue.
      await addToSyncQueue({
        operation:
          config.method === 'delete'
            ? 'delete'
            : config.method === 'put' || config.method === 'patch'
              ? 'update'
              : 'create',
        endpoint: config.url,
        method: config.method.toUpperCase() as 'POST' | 'PUT' | 'PATCH' | 'DELETE',
        body: config.data,
        status: 'pending',
        retries: 0,
      })
      return Promise.reject({ __offline_queued: true, message: 'Request queued for sync' })
    }
  }

  const token = getAccessToken()
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }

  const lng = localStorage.getItem('i18nextLng')
  if (lng === 'ar') {
    config.headers['Accept-Language'] = 'ar'
  } else {
    config.headers['Accept-Language'] = 'en'
  }

  // Auth lifecycle endpoints (sessions list, me, refresh) are never cached.
  if (config.method === 'get' && config.url && !isAuthEndpoint(config.url)) {
    const cacheKey = buildCacheKey(config.url, config.params || {})
    const cached = getCached(cacheKey)

    if (cached !== null && !isStale(cacheKey)) {
      // Fresh cache hit — skip network entirely
      const headers = config.headers ?? {}
      return {
        ...config,
        adapter: () => Promise.resolve({ data: cached, status: 200, statusText: 'OK', headers, config }),
      } as typeof config
    }

    if (cached !== null && isStale(cacheKey)) {
      // Stale-while-revalidate: return stale data now, fire background refresh
      if (!getInflight(cacheKey)) {
        const bgHeaders = { ...(config.headers ?? {}) }
        const bgRequestEpoch = meta._authEpoch
        // Guard: if a mutation invalidates this cache key while the refresh is
        // in flight, the refresh's result must NOT re-populate the cache.
        const refreshGeneration = getGeneration()
        const bgPromise = networkClient
          .get(config.url, { params: config.params, headers: bgHeaders })
          .catch(async (err: unknown): Promise<unknown> => {
            const status = (err as { response?: { status?: number } })?.response?.status
            if (status === 401) {
              // Try the same single-flight refresh as the foreground path so
              // an expired access token does not end a valid session.
              const refreshToken = getRefreshToken()
              if (refreshToken && bgRequestEpoch === getAuthEpoch()) {
                try {
                  const newToken = await refreshAccessToken()
                  const retry = await networkClient.get(config.url!, {
                    params: config.params,
                    headers: { ...bgHeaders, Authorization: `Bearer ${newToken}` },
                  })
                  if (getGeneration() === refreshGeneration) {
                    setCache(cacheKey, retry.data)
                  }
                  return retry
                } catch {
                  // refreshAccessToken already tore the session down on a
                  // terminal failure; nothing else to do here.
                }
              } else {
                await endSession(bgRequestEpoch)
              }
            }
            return undefined
          })
          .then((res) => {
            if (res && getGeneration() === refreshGeneration) {
              setCache(cacheKey, (res as { data?: unknown }).data)
            }
            return res
          })
        setInflight(cacheKey, bgPromise)
      }
      const headers = config.headers ?? {}
      return {
        ...config,
        adapter: () => Promise.resolve({ data: cached, status: 200, statusText: 'OK', headers, config }),
      } as typeof config
    }
  }

  return config
})

/* -------------------------------------------------------------------------- */
/* Response interceptor                                                        */
/* -------------------------------------------------------------------------- */

/**
 * Endpoints for which a 401 means "bad credentials supplied to a public
 * endpoint", never "access token expired, try refreshing".
 */
function canAttemptRefresh(url: string | undefined): boolean {
  if (typeof url !== 'string') return false
  if (url === '/auth/login' || url === '/auth/register' || url === '/auth/refresh') return false
  if (url.startsWith('/auth/forgot-password') || url.startsWith('/auth/reset-password')) return false
  if (url.includes('platform-secure-admin-login') || url.includes('chconfirmation777')) return false
  return true
}

function extractBearerToken(headers: unknown): string | null {
  if (!headers || typeof headers !== 'object') return null
  const getter = (headers as { get?: unknown }).get
  let raw: unknown
  if (typeof getter === 'function') {
    raw = (headers as { get: (name: string) => unknown }).get('Authorization')
  } else {
    const record = headers as Record<string, unknown>
    raw = record.Authorization ?? record.authorization
  }
  if (typeof raw !== 'string' || !raw.startsWith('Bearer ')) return null
  return raw.slice('Bearer '.length) || null
}

client.interceptors.response.use(
  (response) => {
    // Record API timing
    const startTime = (response.config as { metadata?: { startTime?: number } }).metadata?.startTime
    if (startTime && response.config.url) {
      recordApiTiming(
        response.config.method?.toUpperCase() || 'GET',
        response.config.url,
        Date.now() - startTime,
        response.status,
      )
    }

    if (response.config.method === 'get' && response.config.url && !isAuthEndpoint(response.config.url)) {
      const cacheKey = buildCacheKey(response.config.url, response.config.params || {})
      setCache(cacheKey, response.data)
    } else if (response.config.url) {
      invalidateForMutation(response.config.url)
    }
    return response
  },
  async (error: AxiosError) => {
    const status = error?.response?.status
    const code = (error?.response?.data as { code?: string } | undefined)?.code
    const expectedAuthCodes = new Set([
      'LOGIN_FAILED',
      'ACCOUNT_INACTIVE',
      'EMAIL_NOT_VERIFIED',
      'CHURCH_SUSPENDED',
      'CHURCH_DELETED',
      'APPLICATION_PENDING',
      'APPLICATION_REJECTED',
      'INVALID_REFRESH_TOKEN',
    ])
    const isExpected =
      status === 400 ||
      status === 401 ||
      status === 422 ||
      (status === 403 && typeof code === 'string' && expectedAuthCodes.has(code))
    // Expected authentication/validation responses are normal business
    // outcomes: do not log them as Axios errors or treat as crashes.
    if (!isExpected) {
      logAxiosError('Response Interceptor', error)
    }
    if (status === 403 && code === 'APPLICATION_PENDING') {
      return Promise.reject(error)
    }

    if (status === 401) {
      const config = error.config as (typeof error.config & AuthRequestMetadata) | undefined
      const requestEpoch = config?._authEpoch
      const currentEpoch = getAuthEpoch()

      // Access-token expiry: attempt exactly one refresh, then replay the
      // original request at most once.
      const canRefresh =
        config !== undefined &&
        config._authRetry !== true &&
        canAttemptRefresh(config.url) &&
        requestEpoch === currentEpoch &&
        getRefreshToken() !== null &&
        getAccessToken() !== null

      if (canRefresh) {
        // Another in-flight request may already have rotated the token while
        // this one was on the wire. Reuse the newer token instead of rotating
        // a second time.
        const currentAccessToken = getAccessToken()
        const usedToken = extractBearerToken(config.headers)
        if (config._authRetry !== true && usedToken !== null && currentAccessToken !== null && usedToken !== currentAccessToken) {
          config._authRetry = true
          config.headers = config.headers ?? {}
          config.headers.Authorization = `Bearer ${currentAccessToken}`
          return client.request(config)
        }

        try {
          const newToken = await refreshAccessToken()
          config._authRetry = true
          config.headers = config.headers ?? {}
          config.headers.Authorization = `Bearer ${newToken}`
          return client.request(config)
        } catch {
          // refreshAccessToken cleared the session on a terminal failure.
          // On a session-change race the new session is left untouched.
          // Either way the original request fails with its own 401.
          return Promise.reject(error)
        }
      }

      // A request issued for an older session must not tear down the current.
      if (requestEpoch !== undefined && requestEpoch !== currentEpoch && getAuthState().user !== null) {
        return Promise.reject(error)
      }

      // Public auth pages: a 401 is a wrong password / bad public request,
      // not a dead session. Never wipe IndexedDB while the user is signing in.
      if (!onPublicPage()) {
        await endSession(requestEpoch)
      }
      return Promise.reject(error)
    }

    if (error.response?.status === 429) {
      // Blindly retrying a throttled request made the limit worse. Only
      // idempotent reads are retried, and only when the server's Retry-After
      // is short enough that the wait stays invisible. Mutations are rejected
      // immediately so the caller reports the failure and a revoke/create is
      // never replayed.
      const method = (error.config?.method || 'get').toLowerCase()
      const isIdempotent = method === 'get' || method === 'head'
      const retryAfter = getRetryAfterSeconds(error)
      const config = error.config as (typeof error.config & { _retryCount?: number }) | undefined
      const retryCount = config?._retryCount || 0

      if (isIdempotent && config && retryCount < 1 && retryAfter > 0 && retryAfter <= MAX_RATE_LIMIT_RETRY_WAIT_SECONDS) {
        config._retryCount = retryCount + 1
        console.warn(`Rate limited — retrying in ${retryAfter}s`)
        return new Promise((resolve) => setTimeout(() => resolve(client.request(config)), retryAfter * 1000))
      }

      return Promise.reject(error)
    }
    return Promise.reject(error)
  },
)

/**
 * Wipe all in-memory request cache entries. Called on logout and on 401 so
 * the next account never reads another user's cached API responses.
 */
export function clearRequestCache(): void {
  invalidateCache()
}

export { networkClient }
export default client
