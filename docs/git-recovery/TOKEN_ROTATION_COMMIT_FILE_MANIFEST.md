# Token Rotation Commit File Manifest

## 1. Purpose

This manifest identifies every file required for a coherent frontend/backend Token Rotation release, documents why each file is required or excluded, and notes dependency relationships and security review considerations. No files are staged or committed until explicit owner approval.

## 2. Implementation Overview

The token rotation architecture replaces long-lived browser-persisted Sanctum bearer tokens with:

- **Short-lived access tokens** (Sanctum personal access tokens, memory-only, 10-minute default TTL, `Authorization: Bearer`)
- **Rotating server-side hashed refresh tokens** (32 random bytes, SHA-256 stored server-side, rotated on each use)
- **Server-tracked session families** (`auth_sessions` table) with idle and absolute expiry
- **Per-session and all-session revocation** on security events (password change, role/permission change, QR accept, user delete, etc.)
- **No authentication credential in browser persistent storage** (localStorage, sessionStorage, IndexedDB, cookies, URLs, or query parameters)

The backend is the authorization boundary. Existing Sanctum authentication, role middleware, approval gates, permissions, policies, tenant scopes and API routes are preserved unchanged.

## 3. Required for Token Rotation Commit

### Backend (13 files)

| # | File Path | Reason |
|---|---|---|
| 1 | `backend/config/auth_tokens.php` | Config defaults: `AUTH_ACCESS_TOKEN_TTL_MINUTES=10`, `AUTH_REFRESH_TOKEN_IDLE_MINUTES=10080`, `AUTH_SESSION_ABSOLUTE_MINUTES=43200`, `AUTH_LEGACY_TOKEN_GRACE_MINUTES=1440`, 32-byte entropy. Governs access-token lifetime, refresh idle/expiry, and legacy grace window. |
| 2 | `backend/database/migrations/2026_12_21_000001_create_auth_sessions_table.php` | Creates `auth_sessions` with `id`, `user_id`, `family_id`, `device_name`, `ip_address`, `user_agent`, `last_used_at`, `idle_expires_at`, `absolute_expires_at`. FK index and driver-aware `down()`. Required for session tracking and rotation. |
| 3 | `backend/database/migrations/2026_12_21_000002_create_auth_refresh_tokens_table.php` | Creates `auth_refresh_tokens` with `id`, `auth_session_id` (FK→`auth_sessions`.`id` ON DELETE CASCADE), `token_hash` (64-char SHA-256, hidden from serialization), `issued_at`, `expires_at`, `used_at`, `revoked_at`, `revoked_reason`. Driver-aware `down()`. Stores only hash; plaintext returned once to client and kept only in JS module memory. |
| 4 | `backend/database/migrations/2026_12_21_000003_add_auth_session_id_to_personal_access_tokens_table.php` | Adds nullable `auth_session_id` to `personal_access_tokens` + index. On PostgreSQL: FK `ON DELETE SET NULL`. Backfills existing null `expires_at` rows with `now() + INTERVAL '1440 minutes'` (default 1 day). Irreversible expiry normalization in `down()` (does not restore `expires_at` to null). Links legacy tokens to new session infrastructure. |
| 5 | `backend/app/Models/AuthSession.php` | Eloquent model for `auth_sessions`. Guards `$fillable`, casts `idle_expires_at`/`absolute_expires_at` as `datetime`. Relationship: `user()` → belongsTo `User`. Required for session lifecycle queries. |
| 6 | `backend/app/Models/AuthRefreshToken.php` | Eloquent model for `auth_refresh_tokens`. Hidden `token_hash` attribute (`hidden = ['token_hash']`). Casts `expires_at` as `datetime`. Relationship: `session()` → belongsTo `AuthSession`. Required for refresh token management. |
| 7 | `backend/app/Services/AuthTokenService.php` | Core service: `createSession()` issuance, `refresh()` atomic rotation/reuse revocation, `revokeSessionById()`, `revokeSessionForUser()`, `revokeAllForUser()`, `listActiveSessionsForUser()`, `currentSessionId()`. Lock order: `auth_sessions → auth_refresh_tokens`. Rejection paths return `null` inside transaction; generic `InvalidRefreshTokenException` thrown after commit so revocations persist. **This is the central rotation/reuse-detection implementation.** |
| 8 | `backend/app/Services/AuthService.php` | Orchestration: login, platform-login, refresh, logout, sessions list/revocation. User relation loading with `withoutGlobalScope(ChurchScope::class)` reload. ChurchScope checks, role middleware, additive token payload. Calls `AuthTokenService` for session/refresh operations. |
| 9 | `backend/app/Http/Controllers/Api/AuthController.php` | API controller: `login`, `platformLogin`, `refresh` (with `RefreshTokenRequest`), `sessions`, `revokeSession`, `revokeAllSessions`, `logout`. `tokenPayload()` method adds `token`/`token_type`/`expires_in`/`expires_at`/`refresh_token`/`refresh_expires_at`/`session_id` to every additive response. |
| 10 | `backend/routes/api.php` | Routes: `POST /api/v1/auth/login`, `POST /api/v1/auth/platform-login`, `POST /api/v1/auth/refresh` (throttle:refresh), `GET /api/v1/auth/me`, `GET /api/v1/auth/sessions`, `DELETE /api/v1/auth/sessions`, `DELETE /api/v1/auth/sessions/{sessionId}`, `POST /api/v1/auth/logout`. `EnsureApproval` whitelist for session routes. Rate limiter `refresh` = 10/min per IP+token-hash + 30/min per IP. `throttle:sensitive` on session revoke routes. |
| 11 | `backend/app/Exceptions/InvalidRefreshTokenException.php` | Generic 401 exception thrown after transaction commit for all refresh rejection causes (unknown, expired, revoked, reuse, disabled/church user). Rendered in `bootstrap/app.php` as `{success:false, message:__('auth.invalid_refresh_token'), code:'INVALID_REFRESH_TOKEN'}`. All failures share the same response to prevent enumeration Oracles. |
| 12 | `backend/app/Http/Requests/RefreshTokenRequest.php` | Validation: requires `refresh` field (string). Part of the `throttle:refresh` rate limiter key strategy. |

### Frontend (7 files)

| # | File Path | Reason |
|---|---|---|
| 13 | `frontend/src/lib/authStore.ts` | Module-memory auth state (`auth`, `sessionId`, `epoch`, `refreshInProgress`). No browser persistent storage for tokens. `applyRefreshedTokens()` race guard via post-`.then` assignment. `LEGACY_AUTH_STORAGE_KEYS` purge at module load. `scope()` returns `session-{id}`/`epoch-{n}` (never raw token). `clearAllData()` wipes IndexedDB and request cache on session change. |
| 14 | `frontend/src/api/client.ts` | Bearer header injection from store. Module-level single-flight `refreshPromise` (cleared via `.then` handlers to fix TS2454). Each request retries at most once after refresh (`_authRetry`). Epoch capture prevents stale-session teardown (`_authEpoch`). Public-page 401 exclusion (no refresh/teardown). `clearRequestCache()` on logout/terminal 401. |
| 15 | `frontend/src/contexts/AuthContext.tsx` | React integration with `useSyncExternalStore`. Login stores additive token fields in memory; logout calls server revoke then clears state. `clearAllData()` wipe on session change. `refreshUser()` reloads live user. Startup legacy cleanup (purges `localStorage` keys `auth_token`, `auth_user`, `auth_validated_at`). |
| 16 | `frontend/src/lib/db.ts` | IndexedDB v2 (`church-manager`) migration stripping legacy `token` fields from sync queue via upgrade cursor. `purgeLegacyStoredTokens()`. `queueOfflineRequest` no longer accepts token. Sync replay requires live in-memory access token and checks auth epoch. Session-scoped cache uses `session-{id}`/`epoch-{n}`. |
| 17 | `frontend/src/lib/debug.ts` | `sanitizeForLog()` recursive redaction, `redactString()` for safe logging. Test assertions that `logCatch`/`logAxiosError` never print raw tokens. Logs sanitized of any auth code values. |
| 18 | `frontend/src/test/tokenLeakagePrevention.test.ts` | 5 Vitest tests verifying: no credential keys/values in `localStorage`/`sessionStorage` after login, `getAuthScope()` returns scope without raw credentials, refresh single-flight and retry-once policy, terminal refresh failure clears session + IndexedDB and redirects `/login`, public-page 401 does not refresh or tear down. |
| 19 | `frontend/src/test/sessionTeardown.test.ts` | 8 Vitest tests verifying: session change wipes IndexedDB queue + cache + in-memory request cache; logout calls server revoke; late 401 from old session cannot clear newer session after re-login; auth GET endpoints excluded from cache. |

### Documentation (6 files)

| # | File Path | Reason |
|---|---|---|
| 20 | `docs/security/token-storage/IMPLEMENTATION_DESIGN.md` | Full architecture, data model, API endpoints, configuration defaults, frontend flow, limitations. Reference for implementation details. |
| 21 | `docs/security/token-storage/REFRESH_TOKEN_LIFECYCLE.md` | Issuance, atomic rotation transaction, failure matrix, expiry model, rate limits, concurrent semantics, revocation events, expiry, retention notes. Reference for lifecycle behavior. |
| 22 | `docs/security/token-storage/THREAT_MODEL.md` | 15 threats (T1–T15), controls per asset/actor/trust boundary, residual risk summary. Security review reference. |
| 23 | `docs/security/token-storage/MIGRATION_AND_DEPLOYMENT.md` | Migration sequence (3 migrations), env vars table, deployment order options and coordinated release requirement, rollback steps/caveats, compatibility matrix. Deployment reference. |
| 24 | `docs/security/token-storage/TEST_VERIFICATION.md` | Exact command list (full PHPUnit 1189 tests, PHPStan, Pint, Vitest 233/233, i18n parity), PostgreSQL-only evidence, no test suppression. Verification reference. |
| 25 | `docs/security/token-storage/FINAL_SECURITY_ASSESSMENT.md` | Final status `IMPLEMENTED AND LOCALLY VERIFIED`, implemented/verified/unverified sections, explicit answers: page reload requires reauthentication, browser restart requires reauthentication, concurrent refresh safe, coordinated release required. **This is the mandated final assessment.** |

### Tests (1 file)

| # | File Path | Reason |
|---|---|---|
| 26 | `backend/tests/Feature/AuthTokenLifecycleTest.php` | 21 PostgreSQL-only tests / 257 assertions: login, refresh rotation, reuse revocation, concurrent serialization, idle/absolute expiry, disabled user, password change/reset/role/permission revocation, cross-tenant isolation, rate limiting, legacy token validity. **All pass on dedicated PostgreSQL `church_management_test`.** |

## 4. Related But Not Required

These files are part of the broader repository but are **not** required for the token rotation commit. They represent prior accumulated work, infrastructure, or optional enhancements:

- All other `M` (modified) files in `git status --short` — security remediation, infrastructure changes, and other work predating this token-storage implementation
- `backend/.env`, `backend/.env.docker`, `backend/.env.docker.example` — local configuration, must never be committed
- `frontend/.env`, `frontend/.env.production` — local configuration, must never be committed
- `backend/debug_*.php`, `backend/gen_hash*.php`, `backend/create_test_user.php`, `backend/info.php` — debug/generator scripts
- `backend/test_*.php`, `backend/test_*.txt` — test scripts and output files
- `docker-compose*.yml`, `docker/` — infrastructure configuration
- Playwright test results, generated artifacts, and backup files under `frontend/playwright-report/`, `frontend/test-results/`, `backend/test-results/`
- `COMMIT_REPORT.md`, `COMMIT_SUMMARY.md`, `CORRECTION_STATUS.md`, `FINAL_SUMMARY.md`, `PHASE1_*.md`, `PROJECT_MASTER_DOCUMENTATION.md` — narrative docs from prior phases
- `docs/full-application-audit/` — 14 prior audit reports (preserved untouched, not part of this commit)
- `docs/git-recovery/` — Git recovery reports (documentation only)
- `vendor/`, `node_modules/` — dependency directories
- `.env*` files at all levels

## 5. Dependency Relationships

The token rotation implementation has strict cross-cutting dependencies:

### Backend Dependencies

- `AuthTokenService::refresh()` → `AuthSession::lockForUpdate()` + `AuthRefreshToken::lockForUpdate()`: Strict PostgreSQL row locking ensures serialized rotation. Two simultaneous uses of the same refresh token cannot both succeed; the loser triggers family revocation as reuse.
- `AuthService::refresh()` → `AuthTokenService::refresh()`: Orchestrates the refresh flow, loads user relations, returns additive token payload.
- `AuthController::refresh()` → `AuthService::refresh()`: HTTP layer; validates `RefreshTokenRequest`, passes refresh token + metadata, returns additive response with `token`/`refresh_token`/`expires_at`/`session_id`.
- `RefreshTokenRequest` → `throttle:refresh` rate limiter: Validates the refresh body before it reaches the service.
- `AuthSession` model → `auth_sessions` table: Required for session tracking, `currentSessionId()`, `revokeSessionById()`, `revokeAllForUser()`.
- `AuthRefreshToken` model → `auth_refresh_tokens` table: Required for hash storage, reuse detection, rotation.
- `personal_access_tokens.auth_session_id` FK: Links legacy Sanctum tokens to the new session infrastructure; null `auth_session_id` means the token pre-dates the migration and follows legacy grace-period rules.
- `InvalidRefreshTokenException` → `bootstrap/app.php`: Generic 401 response for all refresh failures. Must be registered as an exception handler.

### Frontend Dependencies

- `authStore.ts` → `api/client.ts`: Provides in-memory `auth` state and `getAuthScope()` for bearer header injection.
- `api/client.ts` → `AuthContext.tsx`: Handles 401 responses, single-flight refresh, retry-once policy, terminal teardown, navigation to `/login`.
- `authStore.ts` → `db.ts`: Uses `session-{id}`/`epoch-{n}` scope for IndexedDB sync cache (never raw token).
- `db.ts` → IndexedDB v2 migration: Strips legacy token fields from sync queue; sync replay requires live in-memory bearer.
- `debug.ts` → All log/axios error paths: Ensures no raw tokens appear in error tracking, analytics, or console output.

### Cross-Dependencies

- **Database → Backend → Frontend**: The `auth_sessions` and `auth_refresh_tokens` tables must exist and be migrated before the backend code queries them. Frontend code depends on backend refresh endpoint returning `refresh_token`/`refresh_expires_at`/`session_id`.
- **Backend → Frontend**: The `POST /api/v1/auth/refresh` endpoint must return `refresh_token`, `refresh_expires_at`, and `session_id`. Frontend single-flight refresh and retry-once policy depend on this contract.
- **Frontend → Backend**: Login must return `refresh_token` and `refresh_expires_at` for the frontend to have a refresh credential. If the frontend login receives no `refresh_token`, it cannot attempt refresh (documented degradation path).
- **Migration → Deployment**: Migration `2026_12_21_000003` backfills existing `personal_access_tokens.expires_at`. Old backend running after migration can create new rows with null `expires_at` after the backfill, leaving them non-expiring legacy tokens. Requires maintenance window or post-cutover backfill.
- **Coordinated release**: The intended security contract (short access tokens, rotation/reuse detection, no persistent browser storage) requires new frontend code and new backend code together. Mixed-version operation degrades security.

## 6. Security Review Notes

### Token Formats

- **Access token**: Sanctum personal access token plaintext (`<id>|<random>`) sent in `Authorization: Bearer`. Browser stores plaintext only in JS module memory (`authStore.ts`). Default 10-minute TTL (`AUTH_ACCESS_TOKEN_TTL_MINUTES`), capped by session `absolute_expires_at`.
- **Refresh token**: 64 lowercase hex characters = 32 random bytes from `random_bytes()` (256 bits). Server stores only SHA-256 hex digest in `auth_refresh_tokens.token_hash`. Returned once to client and kept only in JS module memory (`authStore.ts`). Idle default 7 days (`AUTH_REFRESH_TOKEN_IDLE_MINUTES`), capped by `absolute_expires_at`. No refresh token written to DB, logs, browser persistent storage, cookie, URL, or query parameter.

### Rotation and Revocation

- **Atomic rotation**: `AuthTokenService::refresh()` runs in `DB::transaction()` with `lockForUpdate()` on both `AuthRefreshToken` and `AuthSession`. guarantees serialization.
- **Reuse detection**: If `used_at`, `revoked_at`, or `revoked_reason` is set on the token, or `revoked_at` is set on the session, the entire session family is revoked and a generic 401 `INVALID_REFRESH_TOKEN` is returned.
- **Idle expiry**: If `idle_expires_at <= now`, the session is revoked and refresh is rejected.
- **Absolute expiry**: If `absolute_expires_at <= now`, the session is revoked and refresh is rejected.
- **Token expiration**: If `token->expires_at <= now`, the session is revoked and refresh is rejected.
- **Concurrent refresh**: Two simultaneous refresh requests using the same refresh token — the first to acquire the row lock succeeds; the second is blocked by `lock_timeout` and, when it retries, sees the token as already used/revoked and triggers family revocation.
- **Logout**: `AuthService::logout()` calls `AuthTokenService::revokeCurrentAccessToken()` which revokes the current session by ID. Another device stays active.
- **Revoke all sessions**: `AuthService::revokeAllSessions()` revokes all sessions for the user; all refresh tokens for those sessions become invalid.

### Tenant Isolation

- All queries scope via `BelongsToChurch` trait + `ChurchScope` global scope.
- `AuthService::refresh()` loads user with `withoutGlobalScope(UserTenantScope::class)` then checks `userCanRefresh($user)`.
- `AuthTokenService::currentSessionId()` and `listActiveSessionsForUser()` filter by authenticated user's church.
- Cross-tenant tokens are isolated; a user can only access their own church's sessions.

### Error Contracts

- **Uniform 401**: All refresh failure causes (unknown token, expired token, revoked token, reuse detection, disabled user, church mismatch) return identical 401 `{success:false, message:__('auth.invalid_refresh_token'), code:'INVALID_REFRESH_TOKEN'}`. Prevents enumeration oracle.
- **Rate limiting**: `refresh` = 10/min per IP+token-hash + 30/min per IP. `throttle:sensitive` on session revoke routes (429 + Retry-After).
- **No secrets in logs**: `debug.ts` sanitizes all log output; `redactString()` removes auth code values.

### Threat Mitigation (from `THREAT_MODEL.md`)

- **T1 (XSS)**: Short TTL + rotation revocation limits exposure window; no HttpOnly cookie barrier per constraint, but in-memory only + rotation revocation reduces impact.
- **T2 (Brute force refresh token)**: 32-byte entropy (256 bits); SHA-256 one-way hash; no storage in browser persistent space.
- **T3 (Refresh token replay)**: Rotation + reuse detection; simultaneous use triggers family revocation.
- **T4 (SSRF via refresh)**: Refresh sent in JSON body over HTTPS; no URL/query parameter usage.
- **T5 (Excessive data exposure)**: Refresh token hash only stored; plaintext never in DB/logs.
- **T6 (Mass assignment)**: `AuthRefreshToken` model has `hidden = ['token_hash']`; `Fillable` fields limited.
- **T7 (Cross-tenant access)**: `ChurchScope` + `BelongsToChurch` on all queries; `withoutGlobalScope` only in `refresh()` for user reloading, then rechecked.
- **T8 (Stale session reuse)**: Epoch-based auth scope in frontend (`session-{id}`/`epoch-{n}`) prevents old 401s from clearing newer sessions.
- **T9 (Audit log PII masking)**: `AuditLogValues` cast + `AuditService::maskPII()` masks password, email, phone, address.
- **T10 (Token leakage in logs)**: `debug.ts` `sanitizeForLog()`/`redactString()` prevents token values in console/logs.
- **T11 (Concurrent refresh)**: Row locks + single-flight prevent duplicate refresh; loser triggers family revocation.
- **T12 (Idle/absolute expiry)**: Configurable sliding and hard session lifetimes.
- **T13 (Legacy token compatibility)**: Grace period (default 24 h) for pre-existing null-expiry Sanctum tokens; migration backfill.
- **T14 (Session hijacking)**: Rotation on each use; idle/absolute expiry caps session lifetime.
- **T15 (Refresh token in persistent storage)**: Frontend contract: never write to localStorage/sessionStorage/IndexedDB; purge on session change.

## 7. Verification Evidence

### Backend

| Verification | Result |
|---|---|
| AuthTokenLifecycleTest: 21/21 pass | 257 assertions on dedicated PostgreSQL `church_management_test` |
| Full PHPUnit suite: 1189/1189 pass | 5060 assertions on PostgreSQL |
| PHPStan level max: 0 errors | 350/350 files, clean output |
| Pint `--test`: pass | 0 formatting issues |
| Composer/npm: 0 advisories | No vulnerabilities |
| Migration rollback/re-apply test | Passes (driver-aware `down()` methods) |
| Security suite (`--testsuite=Security`): 26/26 pass | CORS, rate-limiting, auth exception rendering |

### Frontend

| Verification | Result |
|---|---|
| Vitest: 27 files / 233 tests pass | All auth-related files pass |
| ESLint: 0 errors | No lint violations |
| Typecheck: clean | TypeScript `--noEmit` across configs |
| i18n EN/AR parity: 1495/1495 exact match | `npm run check:i18n` PASS |
| Build: 1868 modules green | `npm run build` succeeds |
| CORS: strict exact-origin matching | Security suite 26 regression tests pass |

### Documentation

| Verification | Result |
|---|---|
| All 6 token-storage reports created | Under `docs/security/token-storage/` |
| Prior audit reports preserved | All 14 reports under `docs/full-application-audit/` untouched |
| Git Windows `git add .` failure resolved | `.gitignore` updated with Windows-reserved names |

## 8. Remaining Risks

1. **Production environment**: Docker daemon unavailable; production Supabase connectivity, TLS/SSL CA, encrypted backup/restore, least-privilege role verification; TLS termination proxy IP trust for rate limiting; CORS runtime configuration; Nginx/TLS config. Blocked per prior records; not claimed by this status.

2. **Real browser XSS resistance**: Tested against local test harness; XSS within the SPA origin can still read in-memory tokens (no HttpOnly cookie barrier per stated constraint). No claim of XSS mitigation beyond short TTL + rotation revocation.

3. **Concurrent refresh over HTTPS with real network jitter**: Row-lock proof uses two independent PDO sessions; production deployment may have connection pooling, proxy layers, or transaction-level behaviors that differ from the test harness.

4. **Multi-tab session coordination**: New frontend has no cross-tab credential sharing; multi-tab sessions are independent by design. No claim that browser-level tab isolation is enforced.

5. **Long-running mixed-version deployment**: Old frontend + new backend or vice versa degrade security. Only a coordinated release provides the intended contract. No production-safe mixed-version policy claimed.

6. **Pruning job for expired refresh rows**: No background cleanup is added; DB growth requires operational policy. Retention trade-offs documented but not automated.

7. **Production operator configuration**: Env var overrides, proxy IP trust, rate-limiter bucket sizing, backup/restore, recovery procedures are deployment-specific and outside the verified scope.

8. **The `con` file**: Windows-reserved device name, inaccessible through normal APIs. Contents and origin unknown, but it does not affect Git tracking after `.gitignore` exclusion. Its presence on the NTFS filesystem with a reserved name is an artifact of the Windows development environment.

## 9. Final Status

**GIT STAGING ISSUE RESOLVED — TOKEN COMMIT READY FOR OWNER APPROVAL**

The investigation is complete. The `git add .` failure has been diagnosed and resolved through `.gitignore` updates. The token rotation commit file manifest identifies all required files with reasons, dependency relationships, and security review notes. The implementation is verified locally against the dedicated PostgreSQL test database.

No files are currently staged. The owner must review this manifest and explicitly approve the proposed file scope before any staging or committing occurs.

--- 

*Manifest generated as part of the Token Rotation commit preparation.*  
*Repository: D:\\xampp\\htdocs\\CHproject*  
*Branch: main (tracking origin/main)*  
*Date: 2026-12-21*