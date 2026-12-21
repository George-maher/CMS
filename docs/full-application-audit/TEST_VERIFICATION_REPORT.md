# Test Verification Report

All executable checks below were run in this audit session on 2026-12-21. Logs/JSON are stored under `docs/full-application-audit/evidence/`. No check was skipped silently; items that could not be executed are listed under Limitations.

## 1. Backend Verification Matrix

| # | Command | Exit | Result | Evidence |
|---|---|---|---|---|
| B1 | `composer validate --strict` | 0 | `./composer.json is valid` | `evidence/composer-validate.log` |
| B2 | `composer audit --locked` | 0 | No security vulnerability advisories found | `evidence/composer-audit-locked.log` |
| B3 | `composer audit --locked --no-dev` | 0 | No security vulnerability advisories found | `evidence/composer-audit-locked-nodev.log` |
| B4 | `vendor/bin/phpstan analyse --level=max --memory-limit=1G --no-progress` | 0 | `[OK] No errors` | `evidence/backend-phpstan.log` |
| B5 | `vendor/bin/pint --test` | 0 | `{"tool":"pint","result":"passed"}` | `evidence/backend-pint.log` |
| B6 | `php scripts/scan-broken-migration-rollbacks.php` | 0 | Scanned 120 migrations; advisory output only | `evidence/migration-rollback-lint.log` |
| B7 | `php artisan migrate:fresh --force` (local PG `church_management_test`) | 0 | All migrations applied | `evidence/ci-local-migrate-fresh.log` |
| B8 | `php artisan tenant:audit` | 0 | 0 cross-church / 0 no-church / 0 orphaned | `evidence/ci-local-tenant-audit.log`, `evidence/tenant-audit.log` |
| B9 | `php artisan tenant:verify-schema` | 0 | All composite tenant FKs OK | `evidence/ci-local-tenant-schema.log`, `evidence/tenant-verify-schema.log` |
| B10 | `php artisan migrate:rollback --step=4 --force` | 0 | 4 migrations rolled back | `evidence/ci-local-rollback-4.log` |
| B11 | `php artisan migrate --force` | 0 | Re-migrated | `evidence/ci-local-remigrate.log` |
| B12 | `php artisan tenant:verify-schema` (post-rollback) | 0 | All composite tenant FKs OK | `evidence/ci-local-tenant-schema-after-rollback.log` |
| B13 | `php artisan test` (PostgreSQL, full suite) | 0 | **1169 passed (4787 assertions)**, 499.01s | `evidence/backend-phpunit-postgres.log` |
| B14 | `php artisan test --testsuite=Security` (PostgreSQL) | 0 | **407 passed (1606 assertions)**, 151.86s | `evidence/backend-security-suite.log` |
| B15 | `php artisan test --filter="PhpunitSuiteConfigurationTest|CorsOriginValidationTest"` | 0 | **31 passed (234 assertions)**, 5.04s | `evidence/backend-config-and-cors-tests.log` |
| B16 | CI YAML parse (`Symfony\Component\Yaml\Yaml::parseFile`) | 0 | `CI_YAML_VALID` | session output |

Backend test env overrides used locally (not modifying repository files):
`DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_USERNAME=postgres`, `DB_PASSWORD=postgres`, `DB_DATABASE=church_management_test`, `DB_SSLMODE=prefer`, `APP_ENV=testing`.

## 2. Frontend Verification Matrix

| # | Command | Exit | Result | Evidence |
|---|---|---|---|---|
| F1 | `npm ci --legacy-peer-deps` | 0 | 557 packages added, 0 vulnerabilities, 39s | `evidence/frontend-npm-ci.log` |
| F2 | `npm audit --json` | 0 | `vulnerabilities.total: 0` | `evidence/npm-audit-after-remediation.json` |
| F3 | `npm audit --omit=dev --json` | 0 | `vulnerabilities.total: 0` | `evidence/npm-audit-prod-after-remediation.json` |
| F4 | `npm run typecheck` | 0 | pass | `evidence/frontend-typecheck.log` |
| F5 | `npm run lint` | 0 | pass | `evidence/frontend-lint.log` |
| F6 | `npm run check:i18n` | 0 | EN 1495 / AR 1495 keys | `evidence/frontend-i18n.log` |
| F7 | `npm run build` | 0 | built in 1.42s; PWA precache 140 entries (1848.60 KiB); `dist/sw.js` | `evidence/frontend-build.log` |
| F8 | `npx vitest run` | 0 | **26 files / 219 tests passed**, 23.54s | `evidence/frontend-vitest.log` |
| F9 | `npx playwright test playwright-tests/02-login-test.spec.ts playwright-tests/03-explore-ui.spec.ts playwright-tests/05-my-class-servants.spec.ts --reporter=list` | 0 | **7 passed (31.9s)** | `evidence/playwright-local-e2e.log`, `evidence/playwright-local-last-run.json` |

## 3. Docker / Compose Verification

| # | Command | Exit | Result | Evidence |
|---|---|---|---|---|
| D1 | `docker compose config` (dev + override) | 0 | valid rendered config | session output |
| D2 | `docker compose -f docker-compose.production.yml config` (dummy `P11_*` env vars) | 0 | rendered: `DB_SSLMODE=verify-full`, `APP_DEBUG=false`, `DB_USERNAME=church_app`, `/var/www/pg-tls/server.crt`, no `env_file` | `evidence/production-compose-config.log` |
| D3 | Docker daemon connectivity | failure | `failed to connect to docker API at npipe:////./pipe/dockerDesktopLinuxEngine` | session output |

## 4. Repository Hygiene / Secret Checks

| Check | Result |
|---|---|
| `git ls-files -- '.env' '.env.docker' 'backend/.env' 'backend/.env.docker' 'frontend/.env' 'frontend/.env.docker'` | empty (0 tracked) |
| `git ls-files -- '.env*' 'backend/.env*' 'frontend/.env*'` | only `backend/.env.example`, `frontend/.env.example` |
| `git check-ignore -v .env .env.docker backend/.env backend/.env.docker` | all ignored by `.gitignore` / `backend/.gitignore` |
| Tracked-file secret pattern scan (private keys, `sk-*`, `service_role`, JWT-like, hardcoded passwords) | 0 hits |
| Dangerous PHP execution functions in `backend/app` | 0 hits |
| Frontend XSS sinks scan | only `container.innerHTML = ''` in `frontend/src/pages/servant/ScanQR.tsx:216` |

## 5. Historical Evidence Reviewed (not re-executed this session)
- `docs/security/PHASE_12_5_FINDINGS.md` / `RELEASE_DECISION.md` — historical NO-GO (Supabase production/connectivity/backups/roles blocked; PHPStan/Pint failures since resolved and verified passing above).
- `docs/audit/FINAL_LIFECYCLE_GO_NO_GO.md` + `docs/audit/evidence/docker-playwright-lifecycle-20261217-114217/` — Dec 17 Docker-native Playwright lifecycle evidence (historical).
- `docs/code-finalization/UNRESOLVED_FINDINGS.md` — prior unresolved items context.

## 6. Limitations / Not Executed
1. Docker image builds, Compose up, container healthchecks, and entrypoint runtime validation — Docker daemon unavailable.
2. Nginx runtime `nginx -t`, TLS termination, security headers at runtime — no local Nginx binary / no container runtime.
3. Production Supabase connectivity, least-privilege role `church_app` application, TLS `verify-full` CA, encrypted offsite backup/restore verification — no credentials/authorized remote access (BLOCKED).
4. Docker-stack Playwright E2E — Docker daemon unavailable; local Playwright smoke executed instead.
5. `playwright-tests/04-ags-test.spec.ts` and `cms_lifecycle.spec.ts` — not executed (stale selectors / require Docker lifecycle stack).
6. SQLite PHPUnit run — not executed this session; PHPUnit was verified against PostgreSQL (production driver), which is the stronger verification for production behavior.
7. Load/stress/soak performance testing — not in scope/available.
8. First local Playwright attempt failed (`MissingAppKeyException` because spawned backend had no `APP_KEY`); fixed in test harness command and re-run successfully.

## 7. Test Repairs & New Tests
- **New:** `backend/tests/Feature/CorsOriginValidationTest.php` — 26 tests covering exact-origin CORS validation and preflight authorization safety; registered in `phpunit.xml` `Security` suite and excluded from default `Feature` to avoid double execution.
- **Repaired:** `backend/tests/Feature/LoginTimingParityTest.php` — corrected preflight assertions for Laravel `HandleCors` handling.
- **Repaired:** `backend/tests/Feature/AdminUserSeederTest.php` — rewritten with `RefreshDatabase` and real seeder assertions.
- **Config parity:** `PhpunitSuiteConfigurationTest` enforces registration parity (passing).
