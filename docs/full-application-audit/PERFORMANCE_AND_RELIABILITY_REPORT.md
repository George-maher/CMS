# Performance and Reliability Report

## 1. Measured Timings & Build Outputs

| Metric | Result | Evidence |
|---|---|---|
| Frontend typecheck | exit 0 | `evidence/frontend-typecheck.log` |
| Frontend lint | exit 0 | `evidence/frontend-lint.log` |
| Frontend production build | exit 0, built in ~1.42s; PWA precache **140 entries / 1848.60 KiB**; `dist/sw.js` + workbox emitted | `evidence/frontend-build.log` |
| Vitest unit tests | **26 files / 219 tests**, 23.54s wall | `evidence/frontend-vitest.log` |
| Backend Security suite | **407 tests**, 151.86s | `evidence/backend-security-suite.log` |
| Backend full suite (PostgreSQL) | **1169 tests / 4787 assertions**, 499.01s | `evidence/backend-phpunit-postgres.log` |
| PHPStan level max | 0 errors (memory limit 1G) | `evidence/backend-phpstan.log` |
| Composer update | 61 updates + 1 install completed | `evidence/composer-update.log` |
| npm ci | 557 packages installed in 39s, 0 vulnerabilities | `evidence/frontend-npm-ci.log` |
| Local Playwright smoke | 7 tests, 31.9s | `evidence/playwright-local-e2e.log` |

## 2. Performance Controls Reviewed

### Rate limiting and abuse protection
- `app/Providers/AppServiceProvider.php`:
  - `api` limiter: 300 requests/min keyed by user ID or IP.
  - `guest` limiter: 60 requests/min keyed by IP.
  - Login/auth-sensitive endpoints use dedicated limiters and return 429 via `RateLimitResponseTest`-verified response callbacks.
- Verified by passing `RateLimitResponseTest` in full and Security suites.

### Database query patterns
- Static scan of `backend/app` for raw SQL/injection and query construction:
  - Parameter-bound `whereRaw('LOWER(name) LIKE ?', ...)` in `AttendanceController.php:316`.
  - Fixed case expression in `EventRegistrationController.php:93` with bound placeholders.
  - Atomic numeric increments via `DB::raw('amount_paid + ...')` / `use_count` with server-formatted numeric values.
  - Constant session/savepoint statements in maintenance commands.
- Composite tenant FKs and supporting unique indexes verified by `tenant:verify-schema`; tenant audit indexes align with church-scoped queries.
- No obvious pathological cartesian queries found in the targeted scan. A full query-log/N+1 profiling run was not executed (no running app traffic/profiling dataset in scope); this is documented as a limitation rather than a defect.

### Frontend performance
- PWA precaching generates 140 entries (~1.85 MB) supporting offline shell caching while `pwaIsolation.test.ts` enforces that `/api/` responses are never runtime-cached (tenant-isolation safeguard).
- Vite build succeeds quickly; no chunk-size error thresholds configured to fail build in logs.

## 3. Reliability Findings

### R-01 — Local stack startup requires explicit `APP_KEY` (LOW, operational) — DOCUMENTED
- First local E2E launch failed with `MissingAppKeyException` because the spawned backend process inherited no usable `APP_KEY`.
- **Resolution in verification:** supplied test `APP_KEY` in process environment; all subsequent startup and probes succeeded.
- **Operational recommendation:** ensure deployment/local scripts always load `.env` or explicit secrets; production entrypoint already fails closed when `APP_KEY` is invalid/missing.

### R-02 — PHPStan/Pint previously failing, now clean (MEDIUM) — FIXED
- Historical Phase 12.5 findings recorded static analysis/style failures. After fixes (see `BACKEND_AUDIT.md` B-02), PHPStan level max returns `[OK] No errors` and Pint passes.
- **Verification:** both commands exit 0.

### R-03 — Full test suite stable on production database driver (HIGH) — VERIFIED
- 1169/1169 tests passed against PostgreSQL 18.4 after migration fresh, rollback of last 4 migrations, and re-migration.
- `tenant:audit` reports 0 inconsistencies; `tenant:verify-schema` reports all composite FKs OK pre- and post-rollback.

### R-04 — Vite `__dirname` deprecation warnings (LOW) — DOCUMENTED
- Non-blocking warnings from `configLoader: 'native'` for `vite.config.ts:127` and `vitest.config.ts:14`. Build and tests succeed; future Vite major may require migration to `import.meta.dirname`.

### R-05 — Test reliability repairs (MEDIUM) — FIXED
- `LoginTimingParityTest` preflight assertions aligned with Laravel `HandleCors` behavior (real preflight answered 204 before middleware when headers present).
- `AdminUserSeederTest` rewritten with `RefreshDatabase` and real assertions instead of previously vacuous assertions.
- Config parity test (`PhpunitSuiteConfigurationTest`) enforces suite registration for `CorsOriginValidationTest`.

## 4. Limitations
- No load/stress/soak testing or APM profiling was performed (not available in this environment).
- Docker runtime resource limits (`cpus: 1`, memory ~640 MiB) rendered in production config but not exercised under load.
- Nginx caching/TLS performance and entrypoint timing not runtime-measured (Docker daemon unavailable).

## Performance & Reliability Verdict
No blocking performance or reliability defects found in the executable verification. Static query/rate-limit/PWA-isolation controls reviewed; all reliability gates (static analysis, tests, migrations, build) pass. Load/soak and runtime-container performance verification remain not executed.
