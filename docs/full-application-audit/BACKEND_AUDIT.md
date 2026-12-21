# Backend Audit (Laravel 12)

## Verification Commands & Results

| Check | Command | Result | Evidence |
|---|---|---|---|
| Composer manifest validity | `composer validate --strict` | exit 0, `./composer.json is valid` | `evidence/composer-validate.log` |
| Composer advisories (all locked) | `composer audit --locked` | exit 0, `No security vulnerability advisories found.` | `evidence/composer-audit-locked.log` |
| Composer advisories (no-dev) | `composer audit --locked --no-dev` | exit 0, no advisories | `evidence/composer-audit-locked-nodev.log` |
| Static analysis (level max) | `vendor/bin/phpstan analyse --level=max --memory-limit=1G --no-progress` | exit 0, `[OK] No errors` | `evidence/backend-phpstan.log` |
| Code style | `vendor/bin/pint --test` | exit 0, `{"tool":"pint","result":"passed"}` | `evidence/backend-pint.log` |
| Migration rollback lint | `php scripts/scan-broken-migration-rollbacks.php` | exit 0 (scanned 120 migrations, advisory output only) | `evidence/migration-rollback-lint.log` |
| Full test suite (PostgreSQL) | `php artisan test` with `DB_HOST=127.0.0.1 DB_PORT=5432 DB_USERNAME=postgres DB_PASSWORD=postgres` | exit 0, **1169 passed (4787 assertions)**, 499.01s | `evidence/backend-phpunit-postgres.log` |
| Security suite (PostgreSQL) | `php artisan test --testsuite=Security` | exit 0, **407 passed (1606 assertions)**, 151.86s | `evidence/backend-security-suite.log` |
| Targeted config/CORS tests | `php artisan test --filter="PhpunitSuiteConfigurationTest|CorsOriginValidationTest"` | exit 0, **31 passed (234 assertions)** | `evidence/backend-config-and-cors-tests.log` |
| Fresh migration + tenant integrity | `php artisan migrate:fresh --force`, `tenant:audit`, `tenant:verify-schema` | all exit 0; 0 inconsistencies | `evidence/ci-local-migrate-fresh.log`, `evidence/ci-local-tenant-audit.log`, `evidence/ci-local-tenant-schema.log` |
| Rollback + re-migrate drill | `migrate:rollback --step=4 --force`, `migrate --force`, `tenant:verify-schema` | exit 0 after re-migration | `evidence/ci-local-rollback-4.log`, `evidence/ci-local-remigrate.log`, `evidence/ci-local-tenant-schema-after-rollback.log` |

> Note: PHPUnit was executed against the local PostgreSQL test database `church_management_test` (not SQLite) to exercise the production driver. `backend/.env` points at port 5433; test run env vars overrode host/port/credentials.

## Findings

### B-01 — CORS origin matching could accept lookalike origins (HIGH) — FIXED
- **Component:** `backend/app/Http/Middleware/CorsPreflightMiddleware.php`, `backend/config/cors.php`, `backend/bootstrap/app.php`.
- **Root cause:** Origin allow-list validation must compare the complete origin string, not a prefix/substring. The middleware now computes `$isAllowedOrigin = in_array($origin, $allowedOrigins, true);` (line 36) and passes through to the router when false (line 41). The exception responder in `bootstrap/app.php` uses the same strict comparison.
- **Fix:** Exact, strict string comparison against `config('cors.allowed_origins')` (derived from `CORS_ALLOWED_ORIGINS` / `FRONTEND_URL` / localhost fallback). Credentials flag only set when origin is allowed.
- **Regression tests:** `backend/tests/Feature/CorsOriginValidationTest.php` (26 tests): rejects lookalike suffix/prefix hosts, unexpected ports, wrong schemes, untrusted subdomains, trailing slash, path-appended origins, malformed `null`, empty origins; verifies disallowed origins receive no CORS grant, allowed origin accepted, preflight does not bypass auth on real requests, untrusted origin gets no headers, single allowed origin never echoes untrusted origin, OPTIONS route exposes no anonymous data.
- **Verification:** 26/26 passed within filtered run and full suite; Security suite contains the file (suite parity enforced via `PhpunitSuiteConfigurationTest`).

### B-02 — PHPStan level-max errors (MEDIUM) — FIXED
- **Files:** `app/Services/AuthService.php` (unused `$role` in register closure removed), `app/Mail/SystemMail.php` and `app/Mail/ApprovalRequestMail.php` (typed `view-string` annotations), `app/Services/SupabaseStorageService.php` (removed incorrect `@var string` on `$bodyContent`).
- **Verification:** `vendor/bin/phpstan analyse --level=max` → 0 errors (`evidence/backend-phpstan.log`).

### B-03 — Failing backend tests (HIGH for release gate) — FIXED
- **`tests/Feature/LoginTimingParityTest.php`:** preflight assertions assumed middleware handling before Laravel's `HandleCors`; corrected to send allowed `Origin` plus `Access-Control-Request-Method`/`Headers` headers and assert `Vary` includes `Origin` or `Access-Control-Request-Method` (real preflight answered 204 by `HandleCors`). 15 tests pass.
- **`tests/Feature/AdminUserSeederTest.php`:** rewritten with `RefreshDatabase` and real assertions against the seeder contract.
- **`tests/Feature/CorsOriginValidationTest.php`:** added and registered in `Feature` exclude + `Security` suite.
- **Verification:** full suite 1169 passed, 0 failures.

### B-04 — Rate limiting error path must return 429, not 500 (HIGH, historical regression guard) — VERIFIED PRESENT
- **Component:** `app/Providers/AppServiceProvider.php` named limiters (`api`, `guest`, auth limiters) with `->response(...)`, `bootstrap/app.php` exception rendering.
- **Test coverage:** `tests/Feature/RateLimitResponseTest.php` drives real registered limiters and asserts HTTP 429 + JSON body; passing in full run and Security suite.
- **Verification:** included in 1169/1169 pass.

### B-05 — Route authorization coverage invariant (CRITICAL boundary) — VERIFIED ENFORCED
- **Component:** `tests/Feature/RouteAuthorizationCoverageTest.php` + `config/authorization.php`.
- **Behavior:** Every authenticated `/api/v1` route must declare authorization (policy/permission/role) or be explicitly registered in `config/authorization.php`.
- **Verification:** passing within full run; 227 route declarations in `routes/api.php`.

### B-06 — Audit logging UTF-8 / PII handling (HIGH) — VERIFIED PRESENT
- `AuditableTrait` → `AuditService` → `AuditLog` with `AuditLogValues` cast; PII masking for password/email/phone/address; malformed UTF-8 handled safely.
- Covered by audit-related tests in the full suite; no crashes observed across 1169 tests.

### B-07 — Tenant isolation & composite FKs (CRITICAL) — VERIFIED
- `tenant:audit` reports 0 cross-church / no-church / orphaned rows for all checked composite FKs (classes→stages, users→stages, users→classes, events→classes, event_targets→classes, qr_invites→stages, qr_invites→classes).
- `tenant:verify-schema` reports all composite tenant foreign keys OK before and after rollback/re-migrate.
- Tenant isolation / stage isolation tests pass in the full and Security suites.

### B-08 — Local environment / test DB configuration drift (MEDIUM) — FIXED / DOCUMENTED
- `phpunit.xml` forces `DB_CONNECTION=pgsql`, `DB_DATABASE=church_management_test`, `DB_SSLMODE=prefer`, etc. (`force="true"` on all test-critical values, lines 112–181).
- `ci.yml` PostgreSQL service DB corrected from `church_test` to `church_management_test` to match.
- Local `backend/.env` points to port 5433; not modified. Local verification used explicit env overrides (`127.0.0.1:5432`, `postgres/postgres`). Documented as environment configuration, not a code defect.

## Residual Observations
- Local PHP is 8.2.12 while CI targets 8.3; no compatibility errors surfaced in tests/PHPStan on 8.2.12.
- `php scripts/scan-broken-migration-rollbacks.php` is advisory-only (exit 0) and prints per-migration rollback notes (e.g., `2025_01_01_000006_add_attendance_qr_token_to_users.php` drops column/index on down); authoritative rollback coverage is `MigrationRollbackTest` in the full suite.
- No dangerous execution sinks (`eval`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`) found in `backend/app` during static scan.
- Raw SQL usage is limited to parameter-bound `whereRaw('LOWER(name) LIKE ?', [...])`, fixed-case `orderByRaw` with bound placeholders, and constant `DB::statement` calls with internally generated savepoint names — no user input interpolation found.

## Backend Verdict
All executable backend quality gates pass: Composer validation, audits, PHPStan level max, Pint, migration lint, tenant audit/schema verification, rollback/re-migrate, and the full 1169-test PostgreSQL suite.
