# Refresh Token Lifecycle

## 1. Credential formats

| Credential | Format | Lifetime | Storage |
| --- | --- | --- | --- |
| Access token | Laravel Sanctum personal access token plaintext (`<id>|<random>`) sent in `Authorization: Bearer` | Default 10 minutes (`AUTH_ACCESS_TOKEN_TTL_MINUTES`), capped by session `absolute_expires_at` | Server stores Sanctum hash in `personal_access_tokens`; browser stores plaintext only in JS module memory |
| Refresh token | 64 lowercase hex characters = 32 random bytes from `random_bytes()` (256 bits) | Idle default 7 days (`AUTH_REFRESH_TOKEN_IDLE_MINUTES`), capped by `absolute_expires_at` | Server stores only SHA-256 hex digest in `auth_refresh_tokens.token_hash`; plaintext returned once to client and kept only in JS module memory |

No refresh token is ever written to the database, application log, browser persistent storage, cookie, URL, or query parameter. `AuthRefreshToken` marks `token_hash` as hidden from serialization.

## 2. Session creation (login and platform login)

`AuthTokenService::createSession(User $user, array $metadata)` runs in one database transaction:

1. Computes `absolute_expires_at = now + session_absolute_minutes`.
2. Computes `idle_expires_at = min(now + refresh_idle_minutes, absolute_expires_at)`.
3. Inserts `auth_sessions` with `user_id`, unique random UUID v4 `family_id`, device/IP/user-agent metadata, `last_used_at = now`, both expiry timestamps, no revocation.
4. Issues a Sanctum access token with:
   - name `auth-token`;
   - ability `[$user->role->value]` (informational role scoping; existing middleware remains authoritative);
   - explicit `expires_at = min(now + access_ttl_minutes, absolute_expires_at)`;
   - `auth_session_id = session.id`.
5. Generates the raw refresh token, stores `hash('sha256', raw)`, `issued_at = now`, `expires_at = min(now + refresh_idle_minutes, absolute_expires_at)`.
6. Returns plaintext `token`, `token_type = Bearer`, `expires_in`, `expires_at`, `refresh_token`, `refresh_expires_at`, `session_id`.

The login response keeps the previous `token`/`token_type` fields, adding the new fields. `AuthController::tokenPayload()` is shared by login, platform login and refresh.

## 3. Rotation transaction

`AuthTokenService::refresh(string $rawRefreshToken, array $metadata)`:

1. Empty raw token -> immediate generic failure.
2. Compute SHA-256 hash; never log or persist raw value.
3. Start a database transaction:
   1. **Probe** `auth_refresh_tokens` by `token_hash` to discover `auth_session_id`. If absent, return `null` (no rows changed).
   2. **Lock session row** `SELECT ... FROM auth_sessions WHERE id = ? FOR UPDATE`. This is always the first lock.
   3. **Lock refresh-token row** by `token_hash` `FOR UPDATE`. Lock order is always `auth_sessions` -> `auth_refresh_tokens`, preventing deadlocks between concurrent rotations.
   4. If session/token vanished, return `null`.
   5. **Reuse/revocation check**: if `token.used_at` or `token.revoked_at` or `token.revoked_reason` is set, or `session.revoked_at` is set:
      - if session not yet revoked, revoke the whole session/family with reason `refresh_token_reuse` (session row + all refresh tokens + all session access tokens);
      - if session was already revoked, ensure remaining refresh tokens and access tokens for that session are revoked/deleted;
      - return `null` after writes commit.
   6. **Idle/absolute expiry check**: if `now >= session.absolute_expires_at` or `now >= session.idle_expires_at`, revoke session (`session_expired`) and family, return `null`.
   7. **Refresh-token expiry check**: if `now >= token.expires_at`, revoke session (`refresh_token_expired`) and family, return `null`.
   8. **User eligibility check**: load user unscoped with trashed; reject if missing, soft-deleted, `is_active === false`, or owning church is suspended or soft-deleted. Revoke session (`session_revoked`) and return `null`.
   9. **Rotate**:
      - issue new access token with `expires_at = min(now + access_ttl, session.absolute_expires_at)` linked to same session;
      - generate new refresh token, store only its hash with `expires_at = min(now + idle, session.absolute_expires_at)`;
      - mark old refresh token `used_at = now`, `revoked_at = now`, `revoked_reason = 'rotated'`, `replaced_by_id = new token id`;
      - update session `last_used_at = now`, roll `idle_expires_at = min(now + idle, absolute_expires_at)`, update IP/user-agent metadata;
      - return new token pair + user + same `session_id`.
4. **Critical transaction detail**: rejection paths return `null` inside the transaction instead of throwing. Laravel would roll back a thrown exception, which would undo the very revocation written for reuse, expiry or disabled-user detection. The transaction commits revocations, and only after commit does the service throw `InvalidRefreshTokenException`, rendered as 401 with code `INVALID_REFRESH_TOKEN`.
5. `AuthService::refresh()` reloads the user with the same relation set used on login (unscoped class/stage where required) and returns it for `UserResource`.

## 4. Failure matrix and uniform response

All failure causes produce the same outward response:

```json
{
  "success": false,
  "message": "The session could not be refreshed. Please sign in again.",
  "code": "INVALID_REFRESH_TOKEN"
}
```

HTTP status 401. Localized EN/AR messages exist under `auth.invalid_refresh_token`. The response never reveals whether the token was unknown, expired, revoked, reused, belonged to a disabled user, or whether a session family was just revoked.

| Cause | Session/family effect |
| --- | --- |
| Unknown token | No rows modified |
| Reuse of rotated/revoked token | Entire session family revoked/deleted |
| Session already revoked, then token replay | Tokens re-revoked/deleted idempotently |
| Session idle or absolute expiry | Session and family revoked |
| Refresh token own `expires_at` reached | Session and family revoked |
| User deactivated/deleted, church suspended/deleted | Session and family revoked |
| Malformed/empty body | 422 validation from `RefreshTokenRequest` (does not touch session) |
| Rate limit exceeded | 429 `RATE_LIMITED` with `Retry-After` (does not touch session) |

## 5. Concurrency semantics

### Backend

- PostgreSQL row locks (`FOR UPDATE`) on `auth_sessions` serialize two rotations for the same session.
- The first rotation commits a new token and marks the old one used.
- The second transaction waits, then sees the old token's `used_at`/`revoked_at` and treats it as reuse: it revokes the whole family and returns generic 401.
- Therefore **two simultaneous uses of the same refresh token cannot both succeed**. This is intentional strict reuse detection.
- If two requests hold *different* refresh tokens for the same session (only possible if an attacker has an older token), the session lock still serializes; the older token is already `used`, so it triggers reuse revocation.
- No deadlock is possible between rotate/reuse/revoke paths because every path locks `auth_sessions` before `auth_refresh_tokens`/access tokens.

### Frontend

- In a single page, `refreshAccessToken()` shares one module-level `refreshPromise` across all concurrent 401s (foreground requests, background stale-while-revalidate GETs, logout). Only one `/auth/refresh` request is sent.
- Requests that fail with 401 after another request already rotated the access token reuse the newer in-memory access token and retry once instead of rotating again.
- Each original request carries `_authRetry`, so it is replayed at most once; a second 401 tears down the session instead of looping.
- Requests are pinned to the auth epoch at issue time. A late 401 from an older session cannot clear a newer login, and refresh results are applied only when the initiating refresh token still matches (`applyRefreshedTokens()`).
- **Different tabs are independent sessions** because credentials are memory-only and not shared through storage. There is no cross-tab single-flight; each tab's session must be established by its own login.

### Lost response / timeout

If `/auth/refresh` times out or the response is lost after the server may have rotated the token, the client cannot know which token is current. It treats the outcome as terminal: no replay of the old refresh token (which would trigger reuse revocation), clear in-memory credentials, clear cache/IndexedDB, navigate to `/login`. The user reauthenticates. This is documented in code and tested by `sessionTeardown.test.ts`.

## 6. Session management endpoints

- `GET /api/v1/auth/sessions`: returns active (unrevoked, unexpired) sessions for the **authenticated user only**, ordered by `last_used_at` desc, with `id`, `device_name`, `ip_address`, `user_agent`, `last_used_at`, `idle_expires_at`, `absolute_expires_at`, `created_at`, `is_current`. Never returns token hashes or raw tokens.
- `DELETE /api/v1/auth/sessions/{sessionId}`: ownership checked (`user_id = auth user`) before revocation; non-owned or missing returns 404 `SESSION_NOT_FOUND`.
- `DELETE /api/v1/auth/sessions`: revokes all sessions and deletes all personal access tokens for the authenticated user, returning `revoked_count` (count of previously active sessions newly revoked). Legacy tokens without a session are deleted too.
- `POST /api/v1/auth/logout`: revokes only the current token's session (`revoked_reason = logout`); other devices stay signed in. Legacy token without session is deleted directly as before.

## 7. Automatic revocation events

Revocation is integrated at the business-operation level, not left to frontend logout:

| Event | Location | Reason |
| --- | --- | --- |
| Logout | `AuthService::logout` -> `revokeCurrentAccessToken` | `logout` |
| Activity middleware detects platform inactivity timeout | `TrackActivity` | `inactivity_timeout` |
| Admin/user update of password, email, `is_active`, or role | `UserService::update` via `securitySensitiveChange` | `security_change` (role assignment separately calls `role_changed`) |
| User delete | `UserService::delete` | `user_deleted` |
| Single-user permission update | `UserService::updatePermissions` | `permissions_changed` |
| Bulk permission update | `UserService::bulkUpdatePermissions` (after transaction) | `permissions_changed` |
| Role assignment | `RoleAssignmentService::assign` | `role_changed` |
| Password reset completion | `PasswordResetRequestService::resetPassword` | `password_reset` |
| QR invite acceptance causing role/placement change | `QRInviteService` | `invite_accepted` |
| Church soft or hard deletion | `ChurchDeletionService` (deletes access tokens, revokes sessions + refresh tokens) | `church_deleted` |

When multiple revocation calls overlap, `revokeSessionRow()` and `revokeRefreshTokenFamily()` are idempotent and preserve the first revocation reason.

## 8. Expiry model summary

- Access expiry is enforced by Sanctum from `personal_access_tokens.expires_at`; an expired access token gets 401 and the client attempts one refresh.
- Refresh idle expiry is a sliding window: each successful rotation sets `idle_expires_at = min(now + idle TTL, absolute_expires_at)`.
- Absolute expiry is immutable from session creation and caps both new access and refresh expiry timestamps.
- A refresh token also has its own `expires_at`, which is always bounded by the session absolute cap.

## 9. Rate limiting

`POST /api/v1/auth/refresh` is protected by the `refresh` limiter:

- 10 attempts/minute per IP + SHA-256 of supplied token;
- 30 attempts/minute per IP.

Response on limit is HTTP 429 with `success=false`, `code=RATE_LIMITED`, localized/clear message, and `Retry-After` header. The limiter hashes the token so raw tokens are not used as cache keys.

## 10. Retention and operational notes

- Used/revoked refresh-token rows are intentionally retained to detect reuse. Deleting old rows too early weakens reuse detection for old tokens; any pruning policy must retain at least the maximum refresh token/session lifetime and be treated as a security trade-off.
- Expired sessions remain marked revoked/expired on next refresh; there is no background cleanup job in this change. `auth_sessions` rows cascade-delete when a user is hard-deleted.
- `family_id` is stored for session-family identification and future audit; the current schema is one session row per family, and reuse revokes all tokens/access tokens linked to that session.
