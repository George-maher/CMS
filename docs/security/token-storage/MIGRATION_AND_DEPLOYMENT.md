# Migration, Compatibility, and Deployment Plan

## 1. Scope and safety statement

This plan documents how to deploy the short-lived access-token and rotating refresh-token architecture. No production database, cloud configuration, environment file, or deployment was modified while preparing this document. Commands assume an operator with authorized access to the target environment.

## 2. Authentication client / API consumer inventory

Before designing the rollout, authentication consumers in the repository were inspected:

| Consumer | Behavior |
| --- | --- |
| `frontend/src/api/auth.ts` | SPA calls `POST /auth/login`, platform login path, `POST /auth/logout`; added refresh/session helpers |
| `frontend/src/api/client.ts` | Adds `Authorization: Bearer` from in-memory store; calls `POST /auth/refresh` with JSON body |
| `frontend/src/contexts/AuthContext.tsx` | On login stores additive token fields in memory; logout revokes then clears state |
| `frontend/src/lib/authStore.ts`, `db.ts`, `sync.ts` | Memory-only credentials; legacy localStorage/IndexedDB cleanup; offline replay uses live token |
| Backend feature tests | Call `/api/v1/auth/login` and inspect token; additive fields do not break old assertions; new lifecycle tests use refresh/session endpoints |
| Playwright/browser test tooling | Drives the SPA login UI, not direct token storage (no `auth_token` usage found) |
| External/unknown clients | Not present in this repository. If any external mobile/desktop integration calls the API directly, it must be identified before production rollout: old clients can still use the returned `token` but will not refresh it |

No hardcoded API consumers beyond the SPA and tests were found. The existing `VITE_PLATFORM_ADMIN_LOGIN_PATH` / backend `PLATFORM_ADMIN_LOGIN_PATH` secret-path pairing is unchanged; they must keep matching.

## 3. Database migrations

Three additive migrations are introduced:

1. `2026_12_21_000001_create_auth_sessions_table.php`
   - creates `auth_sessions` with indexes;
   - `down()` drops `auth_sessions`.
2. `2026_12_21_000002_create_auth_refresh_tokens_table.php`
   - creates `auth_refresh_tokens` with unique `token_hash` FK to `auth_sessions`;
   - `down()` drops `auth_refresh_tokens`.
3. `2026_12_21_000003_add_auth_session_id_to_personal_access_tokens_table.php`
   - adds nullable `auth_session_id` + index;
   - on PostgreSQL adds FK to `auth_sessions(id) ON DELETE SET NULL`;
   - backfills existing rows with `expires_at IS NULL` to `now() + legacy_token_grace_minutes` (default 1 day);
   - `down()` drops FK (PostgreSQL, `DROP CONSTRAINT IF EXISTS`), index, and column; it does **not** restore `expires_at` to null (intentional irreversible expiry normalization).

Migrations are driver-aware for PostgreSQL/SQLite. The new concurrency proof and lifecycle suite run on the dedicated PostgreSQL test database only.

### Existing active sessions

Existing Sanctum tokens have no `auth_session_id` and (from previous releases) null `expires_at`. The backfill gives them a bounded grace period so production users are not immediately logged out at deploy time, while preventing non-expiring legacy tokens from surviving forever. Legacy tokens remain accepted by the new backend; on logout they are deleted directly because there is no session family to revoke.

## 4. Environment variables

No new mandatory secret is introduced. New configuration values have safe defaults in `backend/config/auth_tokens.php`:

| Variable | Default | Meaning |
| --- | --- | --- |
| `AUTH_ACCESS_TOKEN_TTL_MINUTES` | `10` | Access-token lifetime (minutes), capped by session absolute expiry |
| `AUTH_REFRESH_TOKEN_IDLE_MINUTES` | `10080` (7 days) | Sliding idle expiry for refresh/session |
| `AUTH_SESSION_ABSOLUTE_MINUTES` | `43200` (30 days) | Hard session lifetime cap |
| `AUTH_LEGACY_TOKEN_GRACE_MINUTES` | `1440` (24 hours) | Grace window applied by migration to pre-existing null-expiry Sanctum tokens |
| `SANCTUM_TOKEN_EXPIRATION` (existing) | `1440` | Retained unchanged for legacy Sanctum compatibility; new tokens carry explicit short `expires_at`, which governs validity |
| `PLATFORM_ADMIN_LOGIN_PATH` / `VITE_PLATFORM_ADMIN_LOGIN_PATH` (existing) | `platform-secure-admin-login` | Must continue to match between backend and frontend build |
| `VITE_API_URL` (existing) | `/api` in Docker, production origin without `/api` | Frontend API origin |
| `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS` (existing) | deployment-specific | CORS contract unchanged |

Notes:

- `refresh_token_bytes` is fixed at 32 bytes in config (no env override).
- After changing env values in a cached configuration deployment, run `php artisan config:cache` as part of normal release startup (existing container behavior).
- Do not log values of environment files; no secrets are added by this change.
- Choose shorter absolute/idle values only with product sign-off; choosing very long values weakens the security contract.

## 5. Deployment order

### Recommended: coordinated backend + frontend release with a short migration gate

The API contract is additive, but the full security contract requires the new frontend (memory-only, refresh-aware) and new backend (rotation/revocation) together. A coordinated release in the same change window is **required for the intended security properties**.

Sequence:

1. **Pre-flight**
   - Review current environment values; set `AUTH_*` values if defaults are not desired.
   - Verify PostgreSQL connectivity and target DB.
   - Take an authorized database backup/snapshot per existing operational procedure (outside this change; not performed here).
   - Confirm no other deployment is issuing tokens against the target DB.
2. **Enter maintenance mode / stop old backend writers** (short window recommended)
   - This prevents the old application code from creating `personal_access_tokens` rows with `expires_at = NULL` *after* the backfill migration has already run. Those rows would otherwise be treated as non-expiring legacy tokens by the new backend.
   - If full maintenance is impossible, run a post-deploy one-off backfill for any `personal_access_tokens` rows created during the overlap:
     ```sql
     UPDATE personal_access_tokens
     SET expires_at = NOW() + INTERVAL '1440 minutes'
     WHERE expires_at IS NULL;
     ```
     Run only after the old backend is fully stopped; adjust interval to `AUTH_LEGACY_TOKEN_GRACE_MINUTES`. This is a documented operational action, not executed by this change.
3. **Run migrations before starting new backend code**
   ```bash
   php artisan migrate --force
   ```
   The new backend queries `auth_sessions`/`auth_refresh_tokens` and writes `auth_session_id`; it must not start before migrations complete.
4. **Deploy/start new backend**
   - If using cached config: `php artisan config:cache`.
   - Verify health endpoint and login response includes additive token fields.
   - Do not log response bodies containing tokens in reverse proxies/access logging.
5. **Deploy new frontend build**
   - `npm ci --legacy-peer-deps` (if needed), `npm run build`, publish static bundle per existing Vercel/Nginx process.
   - Ensure `VITE_API_URL` and platform-login path env were present at build time.
6. **Exit maintenance / route traffic.**
7. **Post-deploy smoke checks** (record pass/fail without printing tokens):
   - login succeeds; response contains `token`, `expires_at`, `refresh_token`, `refresh_expires_at`, `session_id`;
   - browser localStorage has no legacy keys and no token values; session works until page reload; reload requires login;
   - `POST /api/v1/auth/refresh` rotates and old token replay returns 401 `INVALID_REFRESH_TOKEN`;
   - DB rows in `auth_refresh_tokens` contain 64-char hashes only, no plaintext;
   - logout revokes current session; another device stays active;
   - rate-limit 429 shape if exercised in staging.

### Emergency/alternative orders (documented trade-offs)

- **Backend first, frontend later:** old frontend can still log in using `data.token`, but it ignores refresh fields and stores token in localStorage; its token expires after 10 minutes by default and the old client has no refresh path, so users are repeatedly signed out. Security hardening is incomplete until frontend deploys. If this order is unavoidable, temporarily set `AUTH_ACCESS_TOKEN_TTL_MINUTES` to match old session behavior, then shorten it after frontend rollout; still complete the migration/backend overlap handling above.
- **Frontend first, backend later:** new frontend calls old login endpoint, receives no `refresh_token`; it keeps tokens in memory only, works until reload/401, and does not attempt refresh (`getRefreshToken() === null`). This improves token storage but has no rotation/revocation and no refresh. Acceptable only briefly; old backend issues non-expiring tokens.
- **Migration applied while old backend keeps running:** extra tables/columns are harmless to old code, but old logins create null-expiry rows not covered by the migration backfill (see step 2). Avoid or run post-stop backfill.
- **New backend before migration:** unsupported; queries will fail.

## 6. Rollback plan

Rollback is not destructive-only; token behavior changes must be communicated.

### Application rollback only (database left migrated)

1. Stop new backend, deploy previous backend release.
2. Previous backend ignores `auth_sessions`/`auth_refresh_tokens` and the nullable `auth_session_id` column; Sanctum bearer auth continues for tokens in `personal_access_tokens`.
3. Consequences:
   - New access tokens issued before rollback have short `expires_at` and will expire within the configured access TTL; old backend has no refresh endpoint, so users reauthenticate.
   - Existing legacy tokens with backfilled `expires_at` expire within the grace window.
   - Refresh-token/session management endpoints disappear (404); new frontend handles failed refresh/401 by clearing session.
   - Old frontend (if rolled back too) returns to localStorage token persistence and long-lived token behavior; this is a security regression until the fix is redeployed.
   - New backend role/permission revocation hooks no longer run; separate controls still apply.
4. If old backend runs for long with the new schema, tokens it creates with null `expires_at` will be long-lived; avoid leaving this state, or plan an expiry backfill.

### Full rollback including database

1. Stop new backend (and route traffic away).
2. Roll back the three new migrations in reverse order:
   ```bash
   php artisan migrate:rollback --step=3 --force
   ```
   This drops `personal_access_tokens.auth_session_id` (and its FK/index on PostgreSQL), drops `auth_refresh_tokens`, then drops `auth_sessions`.
3. Consequences:
   - All active sessions and refresh-token chains in the new tables are permanently lost; users must reauthenticate.
   - Access tokens remaining in `personal_access_tokens` are still present, but no longer tied to `auth_session_id`; tokens with a non-null `expires_at` still obey Sanctum expiry, so short-lived tokens expire soon.
   - Legacy tokens that the migration gave `expires_at` values keep those values; expiries are not reset to null by `down()`.
   - Re-applying migrations later creates empty auth tables and backfills any remaining null-expiry tokens with a fresh grace window; old refresh tokens cannot be recovered (they were hashed and dropped).
4. Deploy previous backend and frontend if not already rolled back.
5. Verify smoke login and tenant isolation against the rolled-back build.

CI includes rollback/re-apply coverage via `migrate:rollback --step=4` and `MigrationRollbackTest`; local migration rollback must be verified before release (see `TEST_VERIFICATION.md`).

## 7. Frontend/backend compatibility matrix

| Frontend | Backend | Behavior |
| --- | --- | --- |
| New (memory + refresh) | New | Full intended contract: short access, single-flight refresh, rotation/reuse revocation, memory-only |
| New | Old (no refresh endpoint) | Login gets no `refresh_token`; memory-only session until reload/401; no refresh attempted; no server-side rotation/session deletion; logout deletes existing Sanctum token |
| Old (localStorage, no refresh) | New | Login succeeds with old `token` field; access token expires in ~10 min and old client cannot refresh/rotate; repeated reauth; localStorage still used; legacy/session endpoints unused |
| Old | Old | Pre-change behavior (not the target security state) |

This is why a **coordinated frontend/backend release is required** for the intended implementation; mixed-version operation is degraded and documented above.

## 8. Operational and security checks after deployment

- Confirm HTTPS-only delivery; refresh token body must never appear in proxy/access logs, error trackers, or analytics.
- Confirm trusted proxy configuration yields client IPs to the `refresh` limiter; otherwise all traffic may share one IP bucket.
- Monitor 401 `INVALID_REFRESH_TOKEN` rates for unexpected spikes (could indicate replay/theft or client clock/timeout issues) and 429 `RATE_LIMITED` spikes.
- Monitor auth_sessions/auth_refresh_tokens growth; establish a retention/pruning policy longer than max refresh/session lifetime to preserve reuse detection.
- Do not print or log login/refresh response bodies.
- Do not run `migrate:fresh` or destructive commands on production.

## 9. Local verification context (not production proof)

Local verification used the dedicated PostgreSQL test database `church_management_test`; Docker runtime and production checks remain blocked as recorded in `TEST_VERIFICATION.md` and `FINAL_SECURITY_ASSESSMENT.md`. Passing local tests does not substitute for staging/production migration rehearsal, TLS/CORS validation, backup/restore verification, or security review of deployment configuration.
