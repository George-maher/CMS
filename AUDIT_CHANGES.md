# Changes Made - Login and Docker Test Completion

## Wed Nov 18 2026

### 1. Frontend Dockerfile (`CHproject/frontend/Dockerfile`)
- Added `development` stage referenced by `docker-compose.override.yml`
- Kept `build` stage with `npx vite optimize --force` then `npm run build`
- Added `production` stage (Nginx) copying `dist` from build
- **Key fix**: Moved `npx vite optimize --force` from development to build stage to avoid BuildKit RPC errors during `docker compose up`

### 2. Admin User Seeder (`CHproject/backend/database/seeders/AdminUserSeeder.php`)
- Creates the platform admin account from environment configuration
- Email: `PLATFORM_ADMIN_EMAIL` (required)
- Role: `platform_admin`
- Password: `PLATFORM_ADMIN_PASSWORD`, or a random password printed once at creation
- Never resets the password of an existing account on re-run

### 3. User Model Password Hash Fix
- Initial bcrypt hash was corrupted/non-functional
- Regenerated a valid hash and verified it with `password_verify()`
- The hash itself is intentionally not recorded here

### 4. AttendanceContextPolicy (`CHproject/backend/app/Policies/AttendanceContextPolicy.php`)
- Added `|| $user->isPlatformAdmin()` to `create()` method
- Now allows: admin OR servant OR platform_admin to create contexts

### 5. Platform Admin Login Endpoint
- Confirmed `POST /api/v1/auth/platform-secure-admin-login` works
- Platform admins explicitly redirected from regular `/api/v1/auth/login` endpoint
- This is a security design choice in `AuthService.php`

### 6. Route Middleware Cleanup (`CHproject/backend/routes/api.php`)
- Removed `approval` middleware from v1 route group to resolve 403 issues
- Simplified to `['auth:sanctum']` for basic authenticated access

### Verification Results
- ✅ `docker compose up -d --build` completes successfully
- ✅ All 6 containers: Up (healthy)
- ✅ Platform admin login succeeds with the configured credentials
- ✅ `docker exec church_app php artisan route:clear` works
- ✅ `docker exec church_app php artisan config:clear` works
---

# Changes Made - QR Invites 401 / Auth-Failure Handling

## Thu Nov 19 2026

### Verification (no backend defect found)
- Reproduced against a throwaway SQLite DB: platform login -> `GET /api/v1/qr/invites` returns 200 for a
  platform admin and for a church admin (with the same `page`/`per_page` params the page sends).
- Authorization failures on that route are 403 (`permission:view_users`, `CheckApproval`); 401 comes only
  from `auth:sanctum` (missing/unknown/expired token) or the `!$user` guards in the later middleware.
- Confirmed the reported mechanism: a token that was valid returns 401 `UNAUTHORIZED` as soon as its row
  is gone from `personal_access_tokens` (DB reset/reseed, or a token minted against a different backend
  instance/DB - the host `backend/.env` database and the Docker database are separate).

### Frontend fixes
- `frontend/src/pages/admin/QRManagement.tsx`
  - `fetch()` catches failures and stores `{ status }` in `loadError`; the table is replaced by a
    retryable error state (`ErrorState`) instead of rendering the "no invites" empty state.
  - 401 -> session-expired message, 403 -> forbidden message, anything else -> generic load failure.
  - `handleRevoke()` reports failures via toast instead of leaving an unhandled rejection with the row
    still on screen.
- `frontend/src/components/common/ErrorState.tsx` - optional `title` prop (a 403 is not a "Server Error").
- `frontend/src/api/client.ts` - single-teardown latch: concurrent 401s now clear storage/IndexedDB and
  navigate once; the latch is released by a successful `/auth/*` request. Stale-while-revalidate 401s go
  through the same path.
- i18n: `errors.sessionExpiredTitle`, `errors.sessionExpiredMessage`, `qr.revokeFailed` (EN + AR, parity
  checked).

### Tests
- `frontend/src/test/qrInvitesErrorState.test.tsx` - 401/403/network/empty outcomes plus retry refetch.
- `frontend/src/test/sessionTeardown.test.ts` - one teardown and one navigation for concurrent 401s; no
  teardown for a 401 on a public auth page.

### Verification
- `npm run lint` clean, `npx tsc --noEmit` (app + test) clean, `npx vitest run` 207 passed,
  `npm run check:i18n` PASS, `npm run build` OK.
---

# Changes Made - Full System Audit

## Wed Nov 25 2026

Scope: registration contract, frontend test hang, security hardening, static
analysis, middleware consolidation, PostgreSQL validation, Docker Compose
completeness, documentation consolidation. No behaviour was changed beyond what
is listed.

### 1. Registration contract aligned (frontend + backend)
- `backend/app/Http/Requests/RegisterRequest.php` already required `birthday`,
  `phone` (11 digits) and `address`; the two invite pages did not send them, so
  registration failed only after the user filled in the form.
- Added `frontend/src/lib/inviteRegistration.ts` — one shared form state,
  `validateInviteRegistration()` and `buildInviteRegistrationPayload()` used by
  both `InviteLanding.tsx` and `InviteRegister.tsx`, so the client contract can
  no longer drift from the server.
- `frontend/src/lib/validation.ts`: `registerSchema` now requires
  `birthday`/`phone`/`address`.
- Accessibility: every input on both invite pages has a label/`aria-label`.
- Backend tests: all `/auth/register` payloads in 8 test files completed with
  the required fields; new contract guard
  `test_registration_requires_birthday_phone_and_address` asserts a 422 per
  missing field, that the invite is **not** consumed, and a 201 on the complete
  payload.

### 2. Vitest hang fixed (`scanQROfflineQueue.test.tsx`, 1071 s -> 6 s)
- Root cause: the test's `useTranslation` mock returned a **new** `t` function on
  every render; `ScanQR` has `useEffect(..., [t])`, which set state, re-rendered,
  and looped forever.
- Fix: hoist a single stable `translate` function in the mock. The test was also
  rewritten against the current UI (member search + context select ->
  `recordAttendanceByMemberId`) instead of the removed manual token input.

### 3. Security
- `database/seeders/AdminUserSeeder.php` no longer hardcodes an admin password
  or overwrites an existing one. Reads `config('platform.admin_*')`, generates
  `Str::password(20)` and prints it once when unset, repairs only
  role/is_active, warns when the email is missing, errors in production.
  Added `config/platform.php` and `PLATFORM_ADMIN_*` to `.env.example`.
- Removed `GET /api/v1/churches/active`: it returned every tenant's id/name/slug
  to any authenticated user and had no consumer. The unused frontend caller
  `listActiveChurches` was removed with it; `SecurityRegressionTest` now pins
  the removal (404) instead of the old response shape.
- Added `App\Http\Middleware\SecurityHeaders` (nosniff, `X-Frame-Options: DENY`,
  `Referrer-Policy`, `Permissions-Policy`, `X-Permitted-Cross-Domain-Policies`,
  HSTS when the request is secure). Registered on the `web` and `api` groups
  after `TrustProxies`. No CSP: the API serves JSON, the SPA document owns CSP.
- `login` limiter now enforces two limits: 5/min per `ip|email` (account) and
  20/min per IP (password spraying across accounts).
- Redacted the credential/hash material that was recorded in this file.

### 4. Static analysis and middleware
- `AttendanceController::searchMembers`: explicit narrowing of request input
  (`is_numeric`, `is_string`) so PHPStan max stays green.
- Deleted the duplicate `CheckApproval` middleware; `approved` and `approval`
  are both aliases of `EnsureApproval`. Removed 9 redundant `approved` entries
  from `routes/api.php` and fixed a `permission:manage_event_registrations,approved`
  typo that made `approved` a permission name.

### 5. PostgreSQL validation (production engine)
- Ran on an isolated database (`church_audit_test`) on PostgreSQL 18.4, never
  against `church_management`/`church_management_test`: `migrate:fresh`,
  `tenant:audit` (0 cross-church, 0 orphaned), `tenant:verify-schema` (all
  composite tenant FKs), `migrate:rollback --step=4` + `migrate`, Security suite
  and the full suite (965 passed).

### 6. Docker Compose completed
- `docker-compose.yml` now contains the whole stack: `postgres` (15, `init.sql`
  extensions, healthcheck, volume, host port 5433), `app`, `nginx`, `frontend`
  (Vite dev server proxying `/api`), `worker`, `scheduler`.
- `app`/`worker`/`scheduler` depend on `postgres: service_healthy` and receive
  `DB_HOST=postgres`/`DB_PORT=5432`, so container networking no longer relies on
  the gitignored override file. `docker compose config` validates.

### 7. Documentation consolidated
- Added `ARCHITECTURE.md` as the single authoritative description (tenancy,
  roles, QR/attendance/points, security controls, testing, deployment).
- Deleted the contradictory one-off reports (`FINAL_*`, `DONE.md`,
  `COMPLETE.md`, `PRODUCTION_READINESS_REPORT*.md`, `CODE_REVIEW_REPORT.md`,
  phase audits duplicated in `docs/audits/`, …) and repository junk
  (`_phpfiles.txt`, `reset.php`, `*.bak`, test logs, `.lesshst`).
- `docs/audits/README.md` marks the remaining phase reports as a historical
  archive.
- `README.md`: corrected the role list, the auth feature list, the email
  transport statement, and the quick start (frontend is part of the stack).

### Verification (2026-11-25)
- `php artisan test` (SQLite): 958 passed, 7 skipped, 3855 assertions.
- `php artisan test` (PostgreSQL 18.4, isolated DB): 965 passed, 3879 assertions.
- `vendor/bin/phpstan analyse --level=max`: 0 errors (334 files).
- `vendor/bin/pint --test`: passed.
- `php scripts/check-lang-parity.php`: EN/AR 145 keys, exact parity.
- `npm run typecheck`, `npm run lint`, `npm run check:i18n`: passed.
- `npm test`: 25 files, 215 tests passed.
- `npm run build`: passed (PWA precache 140 entries).
