# Token Storage and Session Architecture — Implementation Design

## 1. Purpose and scope

This document describes the authentication-token architecture implemented in the Church Management System. It replaces long-lived, browser-persisted Sanctum bearer tokens with:

- short-lived Sanctum personal access tokens kept only in JavaScript memory;
- rotating, server-side hashed refresh tokens bound to a server-tracked session/family;
- explicit idle and absolute session expiry;
- per-session and all-session revocation;
- no authentication cookie and no credential in `localStorage`, `sessionStorage`, IndexedDB, URLs, or logs.

The backend remains the authorization boundary. Existing Sanctum authentication, role middleware, approval gates, permissions, policies, tenant scopes and API routes are preserved.

## 2. Constraints and design decisions

| Decision | Implementation |
| --- | --- |
| Access credential | Sanctum personal access token with explicit `expires_at`; sent as `Authorization: Bearer <token>` |
| Access-token lifetime | Configurable, default **10 minutes** (`AUTH_ACCESS_TOKEN_TTL_MINUTES`) |
| Refresh credential | 32 random bytes encoded as 64 hex characters; only SHA-256 hash stored server-side |
| Refresh rotation | Every successful refresh issues a new access token and new refresh token; previous refresh token atomically marked used/revoked |
| Reuse detection | Presenting any used or revoked refresh token revokes the whole session/family and deletes its access tokens |
| Session model | `auth_sessions` row per login/device; `auth_refresh_tokens` rows for the rotation chain |
| Idle expiry | Default 7 days (`AUTH_REFRESH_TOKEN_IDLE_MINUTES=10080`), rolled forward on refresh |
| Absolute expiry | Default 30 days (`AUTH_SESSION_ABSOLUTE_MINUTES=43200`), hard cap for the session |
| Legacy token migration | Existing null-`expires_at` tokens receive a configurable grace window (default 24 hours) |
| Browser persistence | **None** for credentials. Page reload and browser restart require reauthentication because HttpOnly cookies are excluded |
| Refresh request transport | JSON body `{ "refresh_token": "..." }` over HTTPS; never in URL/query parameters |
| CSRF | No authentication cookie exists, so cross-site requests cannot automatically attach credentials; bearer token is explicitly attached by the SPA |
| Error contract | All refresh rejection causes return the identical HTTP 401 `INVALID_REFRESH_TOKEN` response |
| Compatibility | Login/platform-login responses are additive; legacy Sanctum tokens without `auth_session_id` remain accepted until expiry |

### Why Sanctum personal access tokens were retained

The application already uses Sanctum tokens, role middleware and policies extensively. Replacing the access-token format would risk breaking guards, tests, tenant scoping and authorization behavior. Retaining Sanctum tokens with an explicit short `expires_at` and an optional `auth_session_id` gives the new lifecycle without rewriting authorization code. Refresh tokens are a separate, purpose-built credential with hashed storage and rotation.

### Deliberate trade-off: no persistent browser restore

Because the implementation excludes HttpOnly cookies and the brief forbids refresh tokens in browser-readable persistent storage, there is no safe place to restore a session after a page reload. The frontend therefore:

- keeps access and refresh credentials only in the `authStore.ts` module closure;
- starts unauthenticated after reload or browser restart;
- purges legacy `auth_token`, `auth_user`, `auth_validated_at` keys and strips legacy token fields from IndexedDB during startup as cleanup only.

## 3. Backend architecture

### 3.1 Key files

| File | Responsibility |
| --- | --- |
| `backend/config/auth_tokens.php` | Access TTL, refresh idle TTL, absolute session TTL, legacy grace window, refresh entropy |
| `backend/database/migrations/2026_12_21_000001_create_auth_sessions_table.php` | `auth_sessions` table and indexes |
| `backend/database/migrations/2026_12_21_000002_create_auth_refresh_tokens_table.php` | `auth_refresh_tokens` table with unique `token_hash` |
| `backend/database/migrations/2026_12_21_000003_add_auth_session_id_to_personal_access_tokens_table.php` | Nullable `auth_session_id` FK/index and bounded expiry backfill for legacy tokens |
| `backend/app/Models/AuthSession.php` | Session model, expiry checks, relations |
| `backend/app/Models/AuthRefreshToken.php` | Refresh-token model; `token_hash` hidden |
| `backend/app/Models/User.php` | `authSessions()` relation |
| `backend/app/Services/AuthTokenService.php` | Issuance, atomic rotation, reuse detection, expiry, revocation |
| `backend/app/Services/AuthService.php` | Login/platform-login/refresh/logout/session-list/revocation orchestration and user reload |
| `backend/app/Http/Controllers/Api/AuthController.php` | Additive token payload and session endpoints |
| `backend/app/Http/Requests/RefreshTokenRequest.php` | Validation for refresh body |
| `backend/app/Exceptions/InvalidRefreshTokenException.php` | Generic typed refresh failure |
| `backend/routes/api.php` | Public refresh route and authenticated session routes |
| `backend/app/Providers/AppServiceProvider.php` | `refresh` rate limiter and `RATE_LIMITED` response |
| `backend/bootstrap/app.php` | JSON rendering for refresh/auth exceptions |
| `backend/app/Http/Middleware/EnsureApproval.php` | Allows logout/sessions for restricted applicants where already intended |
| `backend/config/authorization.php` | Route authorization coverage entries for session endpoints |
| `backend/resources/lang/en.json`, `ar.json` | Localized messages for refresh/session endpoints |

### 3.2 Data model

#### `auth_sessions`

Stores one login/device session:

- `id`, `user_id` (FK -> `users`, cascade delete), unique `family_id` UUID;
- `device_name` (client label, truncated to 255), `ip_address` (45), `user_agent` (truncated to 1024);
- `last_used_at`, `idle_expires_at`, `absolute_expires_at`;
- `revoked_at`, `revoked_reason`;
- timestamps; indexes on `(user_id, revoked_at)`, `idle_expires_at`, `absolute_expires_at`.

A session is active when `revoked_at IS NULL`, `idle_expires_at > now` and `absolute_expires_at > now`.

#### `auth_refresh_tokens`

Stores the rotation chain for a session:

- `id`, `auth_session_id` (FK -> `auth_sessions`, cascade delete);
- `token_hash` — 64-char unique SHA-256 hex digest, never plaintext;
- `issued_at`, `expires_at`, `used_at`, `revoked_at`, `revoked_reason`, `replaced_by_id`;
- timestamps; indexes on `(auth_session_id, revoked_at)`, `expires_at`, `replaced_by_id`.

Rows are retained after use/revocation so a later replay is recognized as reuse rather than merely "unknown".

#### `personal_access_tokens`

Added nullable `auth_session_id` with an index and, on PostgreSQL, a foreign key to `auth_sessions(id) ON DELETE SET NULL`. New access tokens also carry an explicit short `expires_at` and the user's role ability (`[$user->role->value]`). Older tokens keep `auth_session_id = NULL`.

### 3.3 Issuance

`AuthTokenService::createSession()` runs inside a database transaction:

1. Create `auth_sessions` with `last_used_at = now`, `idle_expires_at = min(now + idle, absolute)`, `absolute_expires_at = now + absolute`.
2. Create a Sanctum token with `expires_at = min(now + access TTL, absolute)` and attach `auth_session_id`.
3. Generate 32 random bytes (64 hex chars), store only `hash('sha256', raw)`, with `expires_at = min(now + idle, absolute)`.
4. Return plaintext access and refresh values once in the response.

`AuthService::login()` and `platformLogin()` call this and return a backwards-compatible `token`/`token_type` pair plus additive fields:

```json
{
  "success": true,
  "data": {
    "user": { "...": "UserResource" },
    "token": "<short-lived access token>",
    "token_type": "Bearer",
    "expires_in": 600,
    "expires_at": "2026-12-21T12:00:00+00:00",
    "refresh_token": "<opaque refresh token>",
    "refresh_expires_at": "2026-12-28T12:00:00+00:00",
    "session_id": 42
  }
}
```

Platform login uses the same payload and session lifecycle, keeping its separate endpoint and role checks.

### 3.4 API endpoints

| Method | Path | Auth | Middleware | Purpose |
| --- | --- | --- | --- | --- |
| `POST` | `/api/v1/auth/login` | public | `throttle:login` | Login, issue session/tokens |
| `POST` | `/api/v1/auth/{platformAdminPath}` | public | `throttle:login` | Platform admin login, issue session/tokens |
| `POST` | `/api/v1/auth/refresh` | refresh token in body | `throttle:refresh` | Rotate refresh token and access token |
| `POST` | `/api/v1/auth/logout` | bearer access token | `auth:sanctum`, `approval`, `throttle:api` | Revoke current session/token |
| `GET` | `/api/v1/auth/sessions` | bearer access token | `auth:sanctum`, `approval`, `throttle:api` | List active sessions with `is_current` |
| `DELETE` | `/api/v1/auth/sessions/{sessionId}` | bearer access token | `auth:sanctum`, `approval`, `throttle:api`, `throttle:sensitive` | Revoke one owned session |
| `DELETE` | `/api/v1/auth/sessions` | bearer access token | `auth:sanctum`, `approval`, `throttle:api`, `throttle:sensitive` | Revoke all sessions for the user |

Session revocation returns 404 `SESSION_NOT_FOUND` when the session does not exist **or belongs to another user**, avoiding cross-user session enumeration.

### 3.5 Authorization and tenancy preservation

- Authentication still resolves the bearer token through Sanctum and sets `$request->user()`.
- Role middleware, permission middleware, policies, `EnsureApproval`, `BelongsToChurch`/`ChurchScope`, `UserTenantScope` and stage/class isolation are unchanged.
- Refresh loads the user with `withoutGlobalScope(UserTenantScope::class)->withTrashed()` only to identify the owning user of a refresh token, then re-checks active status and church suspension/deletion before issuing tokens. The resulting user is serialized through `UserResource` using the existing relation loading.
- No endpoint trusts a client-supplied `user_id`, `church_id`, `stage_id`, `class_id`, role, or permission from login/refresh payloads. Role ability on access tokens is derived from the stored user role.
- Role/permission/account changes revoke existing sessions (see lifecycle report), so stale access tokens do not survive privilege changes.

### 3.6 Rate limiting

The `refresh` limiter allows:

- 10 requests/minute per IP + SHA-256 hash of submitted refresh token;
- 30 requests/minute per IP.

Exceeding either returns 429 `RATE_LIMITED` with `Retry-After`. Session revocation routes use the existing `throttle:sensitive` limiter. Login/platform login continue using `throttle:login`.

## 4. Frontend architecture

### 4.1 Key files

| File | Responsibility |
| --- | --- |
| `frontend/src/lib/authStore.ts` | Module-memory auth state, auth epoch, auth-scope cache keys, legacy localStorage purge |
| `frontend/src/api/client.ts` | Bearer header injection, single-flight refresh, one retry, terminal teardown, cache/session isolation |
| `frontend/src/api/auth.ts` | Login/platform-login/refresh/logout/session API methods and response typing |
| `frontend/src/contexts/AuthContext.tsx` | React integration (`useSyncExternalStore`), login/logout orchestration, startup legacy cleanup |
| `frontend/src/lib/db.ts` | IndexedDB v2 migration stripping legacy token fields; queue no longer stores tokens |
| `frontend/src/lib/sync.ts` | Replay uses live in-memory token and aborts when auth epoch/session is absent or changed |
| `frontend/src/lib/debug.ts` | Recursive redaction of credentials/authorization/cookies from logs |
| `frontend/src/components/layout/AppLayout.tsx` | Existing route guard: redirects unauthenticated users to `/login` |

### 4.2 In-memory store contract

`authStore.ts` holds a single module-level state object containing access token, refresh token, expiry timestamps, session id, user and epoch. Nothing is written to browser storage, cookies, URL or logs.

- `setAuthSession()` starts a new epoch when a user logs in.
- `applyRefreshedTokens()` applies rotated tokens only if the current refresh token still matches the one that initiated the refresh, so a racing login/logout wins.
- `clearAuthSession()` clears all credentials/user and increments the epoch.
- `getAuthScope()` produces `session-{id}` or `epoch-{n}` for cache keys; it never contains a raw credential.
- `purgeLegacyAuthStorage()` removes only legacy auth keys as cleanup, and is called at module load and auth transitions.
- `AuthProvider` initializes from memory only; there is no boot-time restore call.

### 4.3 Request flow

- Request interceptor captures the current auth epoch on the request config and sets `Authorization: Bearer <access token>` from the store.
- Auth endpoints (`/auth/*`) are excluded from response caching and mutation cache invalidation.
- Response interceptor on 401:
  1. never refreshes public auth endpoints (`/auth/login`, `/auth/register`, `/auth/refresh`, forgot/reset-password, platform login path);
  2. does not refresh a request already retried once (`_authRetry`);
  3. if another request already rotated the access token while this request was in flight, retries once with the newer in-memory token without calling refresh;
  4. otherwise awaits the module-level single-flight `refreshAccessToken()`;
  5. retries the original request once with the new token;
  6. if refresh fails or the retried request still returns 401, tears down the session and navigates to `/login`.
- Only same-page concurrent requests share the single-flight promise.
- A 401 from an old session epoch cannot tear down a newly logged-in session.
- Public-page 401s (for example a wrong password on `/login`) do not wipe an active session or IndexedDB.

### 4.4 Refresh failure and lost-response policy

Any refresh failure — HTTP 401, network failure, timeout, or malformed response — is terminal for that in-memory session. The client does **not** retry refresh with the same refresh token because the server may already have rotated it; replaying a consumed token would trigger reuse detection and revoke the session. The client clears memory, wipes cached API data/offline queue via `clearAllData()`, removes legacy keys, and redirects to `/login`.

### 4.5 Offline queue and cached data

- IndexedDB schema is bumped to v2; the upgrade strips legacy `token` fields from queued sync items.
- `queueOfflineRequest` no longer accepts or stores a token.
- Queued writes survive a reload but cannot be replayed without a live in-memory session; after reauthentication, replay uses the live bearer token and checks the auth epoch.
- Login/platform login clears request cache and wipes IndexedDB data from any prior session so tenant data and queued writes cannot leak across accounts.

### 4.6 Logout

`AuthContext.logout()` calls the backend logout endpoint first (client refreshes once if access expired), then always clears memory, request cache, legacy localStorage keys and IndexedDB, even if the network call fails. Server-side revocation is attempted; if offline, local credentials are still destroyed and the server session expires by its own TTL.

## 5. Honest limitations

1. **Page reload requires reauthentication.** In-memory credentials are lost.
2. **Browser restart requires reauthentication.**
3. **Multi-tab sessions are independent.** Because no storage carries credentials across tabs, each tab must sign in separately; there is no cross-tab token broadcast or shared single-flight. This is a consequence of refusing persistent browser storage and HttpOnly cookies.
4. **XSS remains capable of reading in-memory tokens** while a session is active. HttpOnly cookies would reduce that exposure but are excluded by the stated constraint.
5. **Lost refresh response is ambiguous.** The client terminates the session rather than risk replay; the user reauthenticates.
6. **Session-management API is implemented backend + frontend API helpers**, but this change does not add a new end-user device-management screen.
7. **Operational production validation is separate** from local test verification (see `TEST_VERIFICATION.md` and `FINAL_SECURITY_ASSESSMENT.md`).
