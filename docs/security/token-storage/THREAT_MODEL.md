# Threat Model — Short-Lived Access and Rotating Refresh Tokens

## 1. Scope and assumptions

This threat model covers the token architecture implemented in:

- backend: `AuthTokenService`, `AuthService`, `AuthController`, auth migrations/models/routes/middleware/config;
- frontend: `authStore.ts`, `api/client.ts`, `api/auth.ts`, `AuthContext.tsx`, IndexedDB/sync/debug handling.

In scope: authentication credential confidentiality, refresh-token replay/rotation, session expiry, revocation on security events, tenant isolation, rate limiting, browser storage leakage, logging leakage, and compatibility/rollback risks.

Out of scope / unchanged: password reset approval workflow, QR invite semantics, CORS policy, general authorization matrix, server/database infrastructure hardening, production TLS/Supabase configuration. Those are referenced only where they intersect token handling.

Assumptions:

- Production terminates HTTPS before the API; bearer and refresh credentials must never travel over plaintext.
- Refresh token is sent in JSON body over HTTPS, never URL/query.
- Application code and dependencies are trusted; XSS within the SPA origin is a threat, not eliminated by this design.
- PostgreSQL is the production/test database; row locking depends on real DB semantics.
- The frontend deliberately has no HttpOnly cookie-based session restore per requirement.

## 2. Assets

| Asset | Where it lives | Impact if compromised |
| --- | --- | --- |
| Access token plaintext | Browser JS module memory; HTTP `Authorization` header | API access as user until expiry (default 10 min) or revocation |
| Refresh token plaintext | Browser JS module memory; `/auth/refresh` JSON body | Ability to obtain new access tokens / rotate session |
| Refresh token hash | `auth_refresh_tokens.token_hash` (SHA-256) | Not directly usable; high-entropy token makes offline reversal infeasible |
| Sanctum access token hash | `personal_access_tokens.token` | Not directly usable; stored by Sanctum |
| Session metadata | `auth_sessions` rows | Device/IP history and revocation state |
| User data / tenant resources | API responses, IndexedDB response cache, sync queue | Tenant data leak or unauthorized mutation if session boundaries fail |
| Authorization decisions | Backend middleware/policies/scopes | Privilege escalation if client input trusted or stale role tokens accepted |
| Credentials in logs/errors | Server logs, browser debug output | Secondary credential exposure |

## 3. Actors and trust boundaries

| Actor | Trust | Capabilities / threats |
| --- | --- | --- |
| Legitimate user browser SPA | Semi-trusted | Holds tokens in memory; can be compromised by XSS/extension/devtools on the device |
| Anonymous internet attacker | Untrusted | Credential guessing, token replay, refresh endpoint probing/flooding, enumeration |
| Malicious authenticated user of another tenant | Authenticated but untrusted | Attempt IDOR/session hijack/cross-tenant access; tries to supply `church_id`/`stage_id`/role/user ids |
| Network attacker | Untrusted (on-path) | Token interception if TLS/proxy misconfigured |
| Stolen/offline DB snapshot attacker | Untrusted | Reads hashes/session metadata; cannot directly replay refresh tokens |
| Backend application | Trust boundary | Issues credentials, locks rows, enforces roles/tenant scopes |
| Browser persistent storage (previous versions) | Untrusted / leftover | Old `auth_token` in localStorage or token field in IndexedDB |

Trust boundaries:

1. Browser <-> HTTPS/TLS <-> Nginx/Railway/API.
2. SPA client-side state <-> API request/response bodies and headers.
3. API <-> PostgreSQL rows/locks.
4. Application logs/analytics <-> sensitive request data.

## 4. Threats, controls, and residual risk

### T1 — Access-token theft from persistent browser storage (historical risk)

**Threat:** Old builds stored bearer tokens in `localStorage`, accessible to any same-origin script and persistent across restarts/backups.

**Controls:**

- New sessions store access and refresh tokens only in module memory (`authStore.ts`); no `localStorage`/`sessionStorage`/cookie/IndexedDB writes.
- Startup and auth transitions call `purgeLegacyAuthStorage()` removing `auth_token`, `auth_user`, `auth_validated_at`.
- IndexedDB bumped to v2 with upgrade migration stripping `token` fields from legacy queued sync items; `queueOfflineRequest` no longer accepts tokens.
- Offline replay uses live in-memory token only; queue item without session does not replay.
- Tests assert no credential keys/values in localStorage/sessionStorage/cookies after real login/logout/refresh flows and direct store operations.

**Residual:** Old localStorage tokens may exist on a device until the new frontend loads once and purges them; server-side legacy expiry window (default 24 h from migration) bounds their usefulness. User bookmarks/older cached JS could persist until app update.

### T2 — XSS reads in-memory tokens

**Threat:** Same-origin script execution can read `authStore` memory, intercept fetch/axios calls, or call APIs as the user.

**Controls:**

- Short access TTL (default 10 min) limits stolen access-token utility.
- Refresh tokens rotate on use; strict reuse detection revokes family, so stolen-then-used refresh token or victim-use-after-theft can cause detectable family revocation and forced reauth.
- No credentials in URLs or logs; debug logging redacts credentials recursively.
- Backend authorization and tenant scoping remain authoritative; role/permission changes revoke sessions.

**Residual:** XSS during an active session can still use or steal the in-memory access and refresh token before detection. Without HttpOnly cookies, in-memory storage does not defend against active XSS; CSP, dependency hygiene and output encoding remain needed. A stolen refresh token used by attacker before victim rotates can keep the session alive until absolute expiry (30 days default); server-side session listing/revocation and reuse detection are the mitigations. Rotation alone does not immediately alert if attacker uses token and victim has no further refresh; this is an accepted trade-off of this constraint.

### T3 — Refresh token replay / rotation race / reuse

**Threat:** Attacker replays an old refresh token; or two legitimate concurrent requests submit same token, causing accidental reuse revocation.

**Controls:**

- Every refresh rotates; old row marked `used_at`/`revoked_at` (`rotated`) with `replaced_by_id`.
- Re-presenting used/revoked token revokes entire session family and deletes its access tokens, then returns generic 401.
- Transaction returns null instead of throwing before commit, guaranteeing revocation persists (verified by tests).
- PostgreSQL `FOR UPDATE` locks on session then token serialize requests; concurrent test uses independent PDO sessions and `lock_timeout` to prove blocking.
- Frontend single-flight shares one refresh promise across concurrent same-page 401s; another request that already saw rotated access token reuses newer token; each request retries at most once.
- Lost/timeout refresh response is terminal on client; no replay of old refresh token.

**Residual:** Strict rotation means simultaneous use of the exact same token cannot both succeed; the loser causes family revocation. Different tabs are independent sessions due to no shared storage, but if the same token were duplicated externally (e.g., copied from memory by malware), concurrent use revokes the session. Legitimate user reauthenticates after lost response.

### T4 — Refresh endpoint as token oracle / account enumeration

**Threat:** Attacker differentiates unknown, expired, revoked, reused, disabled-user tokens or learns which sessions exist.

**Controls:**

- `InvalidRefreshTokenException` always renders identical HTTP 401 body/code/message for all rejection causes.
- Tests assert unknown, expired, revoked, reuse, disabled-user failures use same code/message and do not echo raw token.
- Session revocation of another user's session returns same 404 as nonexistent session.
- Login failure timing paths keep equal bcrypt operations (existing controls preserved).

**Residual:** Timing side-channels in DB query paths are not exhaustively measured; network jitter and lock contention make practical exploitation harder, but no claim of constant-time DB execution. Rate limits reduce probing throughput.

### T5 — Brute-force / denial of service on refresh and session endpoints

**Threat:** Attacker floods `/auth/refresh` with guesses or garbage; targets authenticated session revocation with high volume.

**Controls:**

- `throttle:refresh`: 10/min per IP + SHA-256 token key and 30/min per IP; 429 `RATE_LIMITED` + `Retry-After`.
- Limiter key hashes token (raw secret not in cache key).
- Session delete routes use `throttle:sensitive`; logout/list under `throttle:api`.
- `RefreshToken` requires required string max 255; malformed body rejected 422 before DB.

**Residual:** IP-based limiter effectiveness depends on trusted proxy/client IP configuration at deployment; shared NAT can throttle many users together; token-key limiter can be abused to vary token values and exhaust IP bucket (bounded by 30/min IP). Distributed botnets remain possible. Tests verify limiter returns 429 but production proxy IP handling is deployment-dependent.

### T6 — Stolen/offline database snapshot

**Threat:** Attacker obtains DB dump; tries to use refresh tokens or access tokens.

**Controls:**

- Only SHA-256 of 256-bit random refresh token stored; no plaintext refresh token in DB.
- Sanctum stores hashed access-token value.
- Session metadata has no passwords; PII limited to user id/device/IP/user agent.
- Access tokens explicitly expire short term; refresh/session idle+absolute expiry bounded.

**Residual:** Database read access still exposes session activity metadata, user ids, IPs, user agents, and active session existence. High-entropy hash resists offline brute force; stolen token hash cannot be used as bearer credential without raw token.

### T7 — Cross-tenant / horizontal privilege escalation via session endpoints or client-supplied identifiers

**Threat:** User tries to revoke another user's session, pass another tenant's `church_id`, stage/class id, or role in login/refresh payload.

**Controls:**

- Session listing filters `user_id = authenticated user.id`; revoke checks `user_id` ownership before action.
- Auth endpoints ignore client-supplied user/church/stage/class/role identifiers; token/role derived from DB user; tenant scoping middleware and `BelongsToChurch`/`ChurchScope` unchanged.
- Refresh reloads user from session's user id, checks active/church status, and returns only that user's data.
- Existing role/permission middleware and policies remain enforcement point; frontend permissions are UX only.
- Tests include cross-tenant auth isolation test and unauthorized/other-user session revoke 404 test.

**Residual:** Full application tenant isolation has separate audit evidence; this change adds no new tenant boundary bypass known in local tests. Operational production Supabase/RLS checks remain outside local verification.

### T8 — Stale privileges after role/permission/account/credential changes

**Threat:** User retains access token after being disabled, demoted, password reset, deleted, or church deleted.

**Controls:**

- Access tokens expire in default 10 min and carry session link.
- Role/permission/password/email/active changes, user delete, role assignment, password reset, invite acceptance, church deletion revoke sessions/tokens.
- Refresh re-checks user active, soft-deleted, church suspended/deleted, and revokes session on failure.
- Tests cover disabled user login/refresh, password change, password reset service, role change, permission change revoking sessions.

**Residual:** Access token could remain valid up to the short TTL if a code path changes privileges without calling revocation hooks (e.g., direct DB edit outside app). Existing real-time permission checks on backend middleware/policies still apply, reducing window. `is_active` checks in auth middleware may further restrict.

### T9 — CSRF and cookie-based attacks

**Threat:** Cross-site page triggers authenticated state-changing requests or steals cookies.

**Controls:**

- No authentication cookie set or read; bearer token explicitly attached from memory. Cross-site forms/requests cannot automatically attach Authorization header; `withCredentials: true` remains only for existing CORS contract, not credential attachment.
- CORS exact-origin matching preserved from prior remediation.
- Refresh token in POST JSON body, not query string (not leaked in URLs/logs/referers).

**Residual:** If XSS exists, CSRF is moot. CORS/proxy config mistakes could allow malicious origins to read responses but without token they cannot authenticate; browser autofill/extension risks outside scope.

### T10 — Credential leakage through logs, errors, analytics, URLs, cache keys

**Threat:** Tokens appear in console logs, server logs, request cache keys, URL query strings, or error payloads.

**Controls:**

- Frontend debug helpers redact `token`, `access_token`, `refresh_token`, `password`, `authorization`, `cookie`, `secret` recursively and embedded credential-like strings in messages (`debug.ts`).
- Expected auth 401 codes (including `INVALID_REFRESH_TOKEN`) are not logged as Axios errors.
- Cache scope keys use `session-{id}`/`epoch-{n}`, never raw token; auth endpoints excluded from response cache.
- Backend never logs raw refresh token; generic error message doesn't echo input; `AuthRefreshToken` hides `token_hash`.
- Tests assert logCatch/logAxiosError don't print raw tokens, cache scope has no token, no tokens in storage.

**Residual:** Server access logs/proxies could record JSON body if configured to log bodies (deployment must avoid); analytics instrumentation not added by this change, but third-party scripts in app could observe network unless restricted. Authorization header exists in browser devtools for requests by design.

### T11 — Session restoration from browser persistent state by an attacker/legacy build

**Threat:** Leftover legacy token or cached queue replay lets someone resume old session after reload.

**Controls:**

- New frontend never reads persistent auth on boot; reload always unauthenticated.
- Legacy keys are purged; IndexedDB v2 strips queued token fields.
- Queued writes cannot replay without live in-memory session and matching epoch.
- Login/logout clears request cache + IndexedDB; request cache keyed to auth scope.

**Residual:** Offline queued business writes intentionally persist across reload, but cannot replay until reauthentication. They may contain business data (attendance payloads) on disk; existing data-at-rest exposure not changed except token removal.

### T12 — Multi-tab / concurrent UI confusion

**Threat:** User logs in on multiple tabs; 401s or logout in one tab conflict with another.

**Controls:**

- Because no credentials are shared via storage, each tab has independent in-memory session; logout/teardown in one tab cannot mutate another tab's memory.
- Within each tab, single-flight refresh, retry-once, epoch checks prevent refresh loops and stale-session teardown.
- Backend row locks keep server state consistent even if two requests with same token arrive.

**Residual:** No cross-tab session synchronization or broadcast logout UI; closing/reloading one tab requires reauth there while another tab stays signed in. This is a direct consequence of no persistent storage/HttpOnly cookie. If a browser duplicates a tab in a way that clones JS memory (implementation-specific), two tabs could hold same refresh token; backend strict reuse detection would revoke session on concurrent use, forcing reauth. Documented honestly; no claim of cross-tab seamless UX.

### T13 — Migration/rollback compatibility exposure

**Threat:** Old frontend with new backend or old backend with new DB creates unsafe token states (long-lived tokens, no refresh, legacy null expiry, localStorage persistence).

**Controls:**

- Login response additive; old fields preserved.
- Legacy Sanctum tokens remain valid until configurable grace window set by migration (default 24 h) rather than instant invalidation; logout still deletes legacy token.
- Frontend new code handles missing `refresh_token` gracefully (no refresh attempt; 401 clears session).
- Tests cover legacy token validity/logout and new lifecycle.

**Residual:** Old frontend still stores tokens in localStorage until replaced and cannot refresh, so it logs users out when access TTL expires; old backend running after migration can issue null-expiry tokens not covered by backfill. Deployment must use coordinated/maintenance-window procedure and migration sequence documented in `MIGRATION_AND_DEPLOYMENT.md`; not fully safe as a long-running mixed-version deployment.

### T14 — Malicious/abusive session metadata storage

**Threat:** Attacker sends huge `device_name`/`user_agent` to bloat DB or inject log/display payloads.

**Controls:**

- `device_name` trimmed and truncated to 255 (`mb_substr`); `user_agent` truncated to 1024; `ip_address` column 45; `RefreshTokenRequest` max 255.
- Session list returns metadata as JSON strings for frontend display; React escaping is standard.

**Residual:** User agent/device name are client-controlled text; stored XSS risk depends on rendering safety (React escapes by default). Rate limits on login/session operations bound volume.

### T15 — Resource exhaustion / unbounded rows

**Threat:** Repeated logins/refreshes create many rows; DB growth.

**Controls:**

- Login rate limits; refresh rate limits; row per login/rotation; 256-bit token unique constraint.
- Rows cascade delete on user delete; personal access token session FK `ON DELETE SET NULL`.

**Residual:** No automated pruning job added; long-lived active users generate refresh rows indefinitely until manual retention policy. Reuse detection retention trade-off documented.

### T16 — Misconfiguration of expiry/signing/secrets

**Threat:** Production sets very long TTL, disables grace, or exposes APP_KEY / DB creds.

**Controls:**

- Config values have safe defaults and minimum clamps (`max(1, ...)`); refresh entropy minimum 32 bytes.
- No secrets hardcoded; env-driven config only.
- Legacy grace default 1440 min.

**Residual:** Operator can set arbitrarily long env TTL; no hard upper policy check. Production env review required. `APP_KEY`/DB credentials handling outside scope.

## 5. Security requirements traceability

| Requirement | Control / evidence |
| --- | --- |
| Short-lived access token in memory only | Config default 10 min; Sanctum explicit `expires_at`; `authStore` memory only; tests |
| Refresh token random, hashed only | `random_bytes(32)` hex; SHA-256 unique `token_hash`; test asserts plaintext absent |
| Rotate every refresh, atomic revoke old | Transaction + lock order; test rotation/old invalidation/reuse |
| Session family tracking | `auth_sessions.family_id`, session id link on tokens; reuse revokes family |
| Idle and absolute expiry | Config + min-date capping; tests for both |
| Revoke one/all sessions | Ownership-checked endpoints + tests; user screen not added |
| No refresh token in persistent browser storage | Memory-only store, purge legacy, IndexedDB v2; tests |
| No HttpOnly cookie | No cookie code added; `withCredentials` retains CORS contract only |
| Single-flight refresh + retry once + terminal failure | `client.ts`; `sessionTeardown.test.ts` |
| Logout server revoke | `AuthContext.logout` calls API then clears local state; test asserts endpoint + clear |
| Token leakage prevention | Redaction, no URLs/cache keys, generic refresh errors, tests |
| Role/tenant enforcement unchanged | Sanctum + existing middleware/policies/scopes; cross-tenant and role tests |
| Rate limiting | `refresh` limiter 10/token/IP + 30/IP; 429 test |
| Account enumeration resistance | Uniform refresh failure; existing login timing controls; tests |
| PostgreSQL compatibility | Migrations driver-aware; tests run on dedicated PostgreSQL DB |
| Coordinated compatibility | Additive contract + legacy grace; deployment doc details mixed-version risk |

## 6. Residual risk summary

1. XSS can read in-memory tokens while session active; no HttpOnly cookie barrier.
2. Page reload/browser restart always requires reauthentication; multi-tab independent sessions and potential duplicated-memory reuse revocation edge case.
3. Lost refresh response forces reauthentication by design.
4. Production TLS, proxy IP trust for rate limiting, CORS runtime, container runtime, and Supabase/DB operational controls are not verified by these local tests.
5. Long-running mixed old/new deployments are risky; coordinated deployment or maintenance-window sequence is required.
6. No retention/pruning job for expired refresh rows; DB growth requires operational policy.
7. Session-management API has frontend API helpers but no new end-user device-management UI.
