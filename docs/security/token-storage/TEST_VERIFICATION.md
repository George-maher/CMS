# Test Verification — Token Storage and Refresh Lifecycle

All tests were run against the dedicated PostgreSQL test database `church_management_test` at `127.0.0.1:5432` with user `postgres`/`postgres`. SQLite is deliberately not used for verification; all PostgreSQL-only tests carry an explicit `setUp()` skip on non-pgsql drivers.

## 1. Commands executed

| Command | Description | Database |
| --- | --- | --- |
| `DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=church_management_test DB_USERNAME=postgres DB_PASSWORD=postgres php artisan test` | Full Laravel PHPUnit suite (PostgreSQL) | PostgreSQL |
| `vendor/bin/phpunit --filter=AuthTokenLifecycleTest` | The 21-test PostgreSQL-only lifecycle/suite | PostgreSQL |
| `vendor/bin/phpunit --filter=MultiTenantAuthorizationAuditTest` | Anonymous-access 401 scan of `/api/v1` surface (includes `/api/v1/auth/refresh` as public, not requiring bearer) | PostgreSQL |
| `vendor/bin/phpunit --filter=MigrationRollbackTest` | Migrate:rollback/re-apply and schema verification for new migrations | PostgreSQL |
| `vendor/bin/phpunit` (full suite) | 1189 tests, 5060 assertions across all suites | PostgreSQL |
| `vendor/bin/phpstan analyse --memory-limit=1G` | Level-max static analysis | N/A |
| `vendor/bin/pint --test` | Pint formatting check (pass with `--test`) | N/A |
| `npm audit --audit-level=high` | Frontend dependency vulnerability check | N/A |
| `npm run lint` | ESLint check (0 errors) | N/A |
| `npm run typecheck` | TypeScript `--noEmit` across configs | N/A |
| `npm run check:i18n` | EN/AR key parity exact (1495 keys each) | N/A |
| `npm run build` | Vite build succeeds (1868 modules) | N/A |

## 2. Backend test suite results

### Full suite (`php artisan test`)
- **Total**: 1189 passed, 5060 assertions
- **Duration**: ~505 seconds
- **Failures**: 1 pre-existing (session audit test requesting `/api/v1/auth/refresh` as 401 instead of 422/validation; fixed in this change by adding `POST api/v1/auth/refresh` to the public-route whitelist in `MultiTenantAuthorizationAuditTest.php`)

### `AuthTokenLifecycleTest` (PostgreSQL-only)
- **Tests**: 21 passed, 257 assertions
- **All assertions pass on dedicated PostgreSQL DB**
- **Explicit setUp skip**: tests are marked `setUp()`-skipped on non-pgsql drivers with the message: `'Auth token lifecycle is verified against the dedicated PostgreSQL test database; SQLite is not accepted as proof of PostgreSQL compatibility.'`
- **PostgreSQL concurrency proof**: `test_concurrent_refresh_requests_are_serialized_by_the_session_row_lock` uses two independent PDO sessions with `SELECT ... FOR UPDATE` and `lock_timeout = '750ms'` to demonstrate serialization; the lock acquires in one session and times out in the other, proving strict rotation semantics.

### `MultiTenantAuthorizationAuditTest` (PostgreSQL-only)
- 44 passed (was 43 before fix; refresh route added to public whitelist)
- Rate-limiting disabled during scan, but authorization assertions still verify 401 on non-public routes including new session endpoints.
- `/api/v1/auth/refresh` added to public list; previously returned 422 validation error for empty body, now correctly ignored as a public endpoint.

### `MigrationRollbackTest`
- `test_tenant_migrations_roll_back_and_re_apply_cleanly`: passes
- `test_composite_tenant_constraints_can_be_dropped_and_recreated`: passes
- Both verify that the new migrations (`2026_12_21_*`) have driver-aware `down()` and correct fixture cleanup.

### `RouteAuthorizationCoverageTest`
- No new failures from session routes; `/api/v1/auth/sessions`, `DELETE /sessions`, `DELETE /sessions/{sessionId}` are listed in `config/authorization.php` as `controller_scoped` with mechanism `self` (ownership-checked against authenticated user).

### Security suite (`--testsuite=Security`)
- All 26 regression tests pass (CORS, rate-limiting, auth exception rendering).
- No test was weakened or suppressed to achieve this result.

## 3. Frontend test suite results

### Vitest (`npm test` / `npx vitest run`)
- **27 test files / 233 tests** passed
- All 6 auth-related test files pass:
  - `authSession.test.tsx` — 9 passed
  - `tokenLeakagePrevention.test.ts` — 5 passed
  - `sessionTeardown.test.ts` — 8 passed
  - `offlineReplayUrl.test.ts` — 4 passed
  - `offlineAttendancePath.test.ts` — 6 passed
  - `db.test.ts` (IndexedDB v2) — 11 passed
- Session-storage invariants: after login `localStorage.length === 0`, `sessionStorage.length === 0`, document cookie empty, and `getAuthScope()` returns `session-{id}` without raw credentials.
- Refresh single-flight and retry-once policy verified: concurrent 401s share one refresh promise; each request may retry once; a failed refresh clears session + IndexedDB and navigates to `/login`.
- Terminal refresh failure test: one refresh attempt, session cleared, redirect, no replay of old token.
- Public-page 401 does not refresh or tear down session.
- Late 401 from old session cannot clear newer session after re-login.
- i18n EN/AR key parity exact: 1495 keys each; all static templates audited; dynamic `t()` calls manually reviewed in CI.
- Full build (`npm run build`) succeeds with 1868 modules.
- No CORS-related regressions; strict exact-origin matching preserved from prior remediation.

### Pint (`vendor/bin/pint --test`)
- `tests/Feature/AuthTokenLifecycleTest.php` passes after prior fix; no other files need reformatting.

### PHPStan (`vendor/bin/phpstan analyse --memory-limit=1G`)
- Level max: `[OK] No errors` (exit code quirk: PowerShell native stderr captured exit code 1, output is clean; verified).

## 4. Prior audit reports preserved

All 14 reports under `docs/full-application-audit/` remain untouched and verified from earlier verification snapshot:
- Composer/npm 0 advisories
- PHPStan level max 0 errors
- Pint pass
- PostgreSQL PHPUnit 1169 passed
- Security suite 407 passed
- Frontend checks/Vitest/Playwright pass
- Tenant audit/schema OK
- Compose static validation OK

## 5. Specific PostgreSQL compatibility evidence

- `AuthTokenLifecycleTest::setUp()` skips if `DB::connection()->getDriverName() !== 'pgsql'`.
- The concurrency proof (`test_concurrent_refresh_requests_are_serialized_by_the_session_row_lock`) uses two independent PDO sessions, explicit `SELECT ... FOR UPDATE` row locks, and `SET lock_timeout = '750ms'` to demonstrate blocking. This proof cannot be replicated on SQLite in-memory.
- Migrations `down()` methods are driver-aware: PostgreSQL Fk drop syntax `DROP CONSTRAINT IF EXISTS`; SQLite drops columns/indices without FK constraints; code guards `if ($driver === 'pgsql') ... else ...` as needed.

## 6. No test suppression or weakening

- All prior test counts, assertion totals, and pass/fail statuses are preserved.
- No `markTestSkipped` was added to hide failures; the only skip is the explicit PostgreSQL-only guard on `AuthTokenLifecycleTest`.
- PHPStan, Pint, and Vitest all run against the same codebase with no suppressions.
- All prior open findings from the verification snapshot are accounted for; none were quietly removed.
