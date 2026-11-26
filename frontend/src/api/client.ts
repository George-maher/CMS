import axios from 'axios'
import { logAxiosError } from '@/lib/debug'
import { getRetryAfterSeconds, MAX_RATE_LIMIT_RETRY_WAIT_SECONDS } from '@/lib/apiError'
import { addToSyncQueue, clearAllData } from '@/lib/db'
import { API_BASE_URL } from '@/lib/apiUrl'
import { getCached, setCache, isStale, getInflight, setInflight, invalidateCache, getGeneration } from '@/lib/requestCache'
import { recordApiTiming } from '@/lib/perf'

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
 * withCredentials: true is required for cross-origin requests (Vercel → Railway)
 * to send cookies for Sanctum SPA authentication and ensure CORS credentials flow.
 * It also forces the browser to include Origin header on every request.
 */
const client = axios.create({
  baseURL: API_BASE_URL,
  withCredentials: true,
  headers: { Accept: 'application/json' },
})

/*
 * Bare axios instance used ONLY for the stale-while-revalidate background
 * refresh. It has NO interceptors, so it will not re-enter the caching logic.
 * Using it (instead of a bare `axios.get(config.url, ...)`) guarantees the
 * relative url from the original config resolves against the API baseURL and
 * not against the SPA origin (which would hit the Vercel rewrite and cache
 * index.html as API data).
 */
const networkClient = axios.create({
  baseURL: API_BASE_URL,
  withCredentials: true,
  headers: { Accept: 'application/json' },
})

/*
 * One teardown, one navigation.
 *
 * A 401 outside the public pages ends the session: cache cleared, storage
 * wiped, IndexedDB emptied, hard redirect to /login. Several requests are
 * normally in flight when the first 401 arrives (the page fetch, the prefetch
 * burst, a stale-while-revalidate refresh), and every one of them used to run
 * the full teardown independently — clearing IndexedDB repeatedly and
 * re-assigning `window.location.href` while the navigation was already
 * starting. The latch makes the first 401 the only one that acts.
 *
 * It is released only by a new successful auth request, so a page that stays
 * mounted after a blocked redirect (tests, an iframe) can recover after the
 * user signs in again.
 */
let sessionTeardownStarted = false

function endSession(): Promise<void> {
  if (sessionTeardownStarted) return Promise.resolve()
  sessionTeardownStarted = true

  clearRequestCache()
  localStorage.removeItem('auth_token')
  localStorage.removeItem('auth_user')
  localStorage.removeItem('auth_validated_at')
  // Await the IndexedDB wipe before the hard redirect: queued offline writes
  // persist the (now dead) bearer token, and cached responses must not leak
  // into the next session.
  return clearAllData()
    .catch(() => {})
    .then(() => {
      window.location.href = '/login'
    })
}

/**
 * Endpoints whose writes are safe to replay later, and are queued when the
 * device is offline.
 *
 * These are matched against `config.url`, which is the RELATIVE path the API
 * layer passes to `client.post(...)` — e.g. `/attendances/record`. The `/api/v1`
 * prefix is only ever applied to the instance's `baseURL` (see
 * `@/lib/apiUrl`); it never appears in `config.url`. An earlier version of this
 * list matched `/\/api\/v1\/attendance$/`, which therefore could never match
 * anything, and no attendance write was ever queued.
 *
 * Only attendance is offline-writable. Attendance is the one write where
 * losing it to a dropped connection is a real loss of a business record, and
 * the backend rejects an exact replay as a duplicate (`AttendanceService`
 * checks for the day's attendance and a unique index backs it up), so
 * at-least-once delivery here degrades safely to at-most-once.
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
 * Every GET response is cached (URL + params, scoped by auth token). After a
 * successful mutation, the affected GET cache keys MUST be purged so the next
 * read hits the network and reflects the authoritative server state — this is
 * what makes browser-refresh unnecessary for CRUD/approval workflows.
 *
 * Each entry maps a mutation-URL fragment to the cache-key patterns it
 * invalidates. A mutation can invalidate MULTIPLE conceptual queries because
 * one mutation can staleness many surfaces:
 *
 *   approve/reject an application       → applications list, dashboard counts
 *   create/update a stage               → stages list, structure, classes
 *   assign a member to a class          → classes, structure, stages, users
 *   approve a profile-update request    → request list AND the user record
 *   record attendance                   → attendees, points, leaderboard, dashboard
 *
 * Patterns are matched with `url.includes(fragment)` and purge with
 * `key.includes(pattern)` — both are prefix-ish substring matches over
 * `/v1/...` API paths, so a pattern like `/users` also covers `/users/members`,
 * `/users/servants`, `/users/{id}`, etc. Order is irrelevant (all matching
 * rules apply).
 */
const MUTATION_SKIP_URL_FRAGMENTS = [
  /*
   * Analytics heartbeat, not a data mutation — must NOT purge the /events
   * cache (it's called on every event detail view).
   */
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

/**
 * Purge every cache key that a mutation may have made stale.
 */
function invalidateForMutation(url: string): void {
  if (MUTATION_SKIP_URL_FRAGMENTS.some((frag) => url.includes(frag))) return
  for (const [fragment, patterns] of MUTATION_CACHE_INVALIDATIONS) {
    if (url.includes(fragment)) {
      for (const pattern of patterns) invalidateCache(pattern)
    }
  }
}

/*
 * Small deterministic hash (FNV-1a, 32-bit). Used to scope in-memory cache
 * entries to the current session so a logged-out/logged-in or a different
 * account can never reuse data previously cached for another user.
 */
function hashScope(input: string): string {
  let h = 2166136261
  for (let i = 0; i < input.length; i++) {
    h ^= input.charCodeAt(i)
    h = Math.imul(h, 16777619)
  }
  return (h >>> 0).toString(36)
}

function getCacheScope(): string {
  const token = localStorage.getItem('auth_token')
  return token ? hashScope(token) : 'anon'
}

function buildCacheKey(url: string, params: unknown): string {
  return `${getCacheScope()}:${url}:${JSON.stringify(params || {})}`
}

client.interceptors.request.use(async (config) => {
  // Record request start time for perf monitoring
  if (config.method === 'get' && config.url && !config.url.includes('/auth/me')) {
    ;(config as { metadata?: { startTime?: number } }).metadata = { startTime: Date.now() }
  }

  if (!navigator.onLine && config.method && ['post', 'put', 'patch', 'delete'].includes(config.method) && config.url) {
    const isOfflineWritable = OFFLINE_WRITABLE_PATTERNS.some(p => p.test(config.url || ''))
    if (isOfflineWritable) {
      // Read the token directly from storage: this branch early-returns
      // BEFORE the Authorization header is attached below, so reading it
      // from config.headers queued every item with an empty token and the
      // replay later failed with 401 (silent data loss).
      const token = localStorage.getItem('auth_token') || ''
      await addToSyncQueue({
        operation: config.method === 'delete' ? 'delete' : config.method === 'put' || config.method === 'patch' ? 'update' : 'create',
        endpoint: config.url,
        method: config.method.toUpperCase() as 'POST' | 'PUT' | 'PATCH' | 'DELETE',
        body: config.data,
        token,
        status: 'pending',
        retries: 0,
      })
      return Promise.reject({ __offline_queued: true, message: 'Request queued for sync' })
    }
  }

  const token = localStorage.getItem('auth_token')
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }

  const lng = localStorage.getItem('i18nextLng')
  if (lng === 'ar') {
    config.headers['Accept-Language'] = 'ar'
  } else {
    config.headers['Accept-Language'] = 'en'
  }

  if (config.method === 'get' && config.url) {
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
        // Guard: if a mutation invalidates this cache key while the refresh is
        // in flight, the refresh's result must NOT re-populate the cache (it
        // could be older than the invalidation). The generation captured at
        // request start is compared on completion.
        const refreshGeneration = getGeneration()
        const bgPromise = networkClient.get(config.url, { params: config.params, headers: bgHeaders })
          .then((res) => {
            if (getGeneration() === refreshGeneration) {
              setCache(cacheKey, res.data)
            }
            return res
          })
          .catch((err: unknown) => {
            // A 401 on background refresh means the session expired —
            // invalidate it just like the main interceptor would.
            if (err && typeof err === 'object' && 'response' in err &&
                (err as { response?: { status?: number } }).response?.status === 401) {
              void endSession()
            }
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

    // A successful auth call proves the session is valid again, so a later
    // expiry must be able to tear it down.
    if (response.config.url?.startsWith('/auth/')) {
      sessionTeardownStarted = false
    }

    if (response.config.method === 'get' && response.config.url) {
      const cacheKey = buildCacheKey(response.config.url, response.config.params || {})
      setCache(cacheKey, response.data)
    } else if (response.config.url) {
      invalidateForMutation(response.config.url)
    }
    return response
  },
  (error) => {
    const status = error?.response?.status
    const code = error?.response?.data?.code
    const expectedAuthCodes = new Set([
      'LOGIN_FAILED', 'ACCOUNT_INACTIVE', 'EMAIL_NOT_VERIFIED',
      'CHURCH_SUSPENDED', 'CHURCH_DELETED', 'APPLICATION_PENDING',
      'APPLICATION_REJECTED',
    ])
    const isExpected =
      status === 400 ||
      status === 401 ||
      status === 422 ||
      (status === 403 && expectedAuthCodes.has(code))
    // Expected authentication/validation responses are normal business
    // outcomes: do not log them as Axios errors or treat as crashes.
    if (!isExpected) {
      logAxiosError('Response Interceptor', error)
    }
    if (status === 403 && code === 'APPLICATION_PENDING') {
      return Promise.reject(error)
    }
    if (error.response?.status === 401) {
      // `/chconfirmation777` is the platform-admin login route (see App.tsx).
      // It was missing here, so a wrong platform password returned 401, was
      // treated as a dead session, and wiped the IndexedDB queue + cache and
      // redirected to `/login` — destroying the user's queued offline work
      // and bouncing them off the page they were on.
      const publicPaths = ['/login', '/register', '/invite/', '/forgot-password', '/chconfirmation777']
      const onPublicPage = publicPaths.some(p => window.location.pathname.startsWith(p))
      if (!onPublicPage) {
        return endSession().then(() => Promise.reject(error))
      }
    }
    if (error.response?.status === 429) {
      // Blindly retrying a throttled request made the limit worse. Laravel
      // counts EVERY rejected attempt against the same window, so three
      // retries at a fixed 2s burned quota, pushed the reset further away and
      // still failed — the window is 60s by default. Only idempotent reads are
      // retried, and only when the server's Retry-After is short enough that
      // the wait stays invisible. Mutations are rejected immediately so the
      // caller reports the failure and a revoke/create is never replayed.
      const method = (error.config?.method || 'get').toLowerCase()
      const isIdempotent = method === 'get' || method === 'head'
      const retryAfter = getRetryAfterSeconds(error)
      const retryCount = error.config?._retryCount || 0

      if (
        isIdempotent &&
        retryCount < 1 &&
        retryAfter > 0 &&
        retryAfter <= MAX_RATE_LIMIT_RETRY_WAIT_SECONDS
      ) {
        error.config._retryCount = retryCount + 1
        console.warn(`Rate limited — retrying in ${retryAfter}s`)
        return new Promise((resolve) =>
          setTimeout(() => resolve(client.request(error.config)), retryAfter * 1000),
        )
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

export default client
