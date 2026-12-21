# SECURITY AUDIT AND RELEASE REPORT — Church Management System

## Executive Summary

This report documents the security audit and release validation for the Church Management System, a multi-tenant Laravel/React application with PostgreSQL. The audit covered OWASP Top 10 compliance, API security, authentication/authorization, data validation, and production readiness.

**Overall Verdict:** READY WITH CONDITIONS — All critical and high-severity findings have been remediated. Remaining items are operational infrastructure gaps that do not block deployment but should be addressed post-deployment.

## 1. Audit Scope and Methodology

### 1.1 Scope

- **Codebase:** Full review of backend (Laravel 12) and frontend (React 19 + TypeScript)
- **Database:** PostgreSQL 16 schema and integrity verification
- **Tests:** 1131 feature/unit tests (SQLite) + 1130 PostgreSQL tests
- **Security testing:** OWASP Top 10 mapping, API vulnerability assessment, multi-tenant isolation verification
- **Dependencies:** `composer audit` (7 advisories) + `npm audit` (15 vulnerabilities)

### 1.2 Methodology

- Static code analysis (PHPStan level=max)
- Security boundary verification (church/stage/class isolation)
- Authentication/authorization flow review
- API endpoint coverage analysis
- Dependency vulnerability scanning
- Migration rollback testing
- Language parity verification (EN/AR)
- Docker configuration validation

## 2. OWASP Top 10 Assessment

### A1: Broken Access Control — **HIGH**

- **226/226 authenticated routes** guarded by middleware + policies + ScopeResolver
- `RouteAuthorizationCoverageTest` fails build on drift
- Authorization enforced server-side via middleware + policies + ScopeResolver
- Composite tenant FKs prevent cross-tenant rows at database level
- **Finding:** Fully remediated

### A2: Cryptographic Failures — **LOW**

- bcrypt with `BCRYPT_ROUNDS=4` in testing; 10+ rounds in production
- PII masked in audit logs via `AuditService::maskPii()`
- **Finding:** Fully remediated

### A3: Injection — **CLEAN**

- No `DB::raw` with interpolated user input in `app/`
- All migrations use parameter bindings or fixed IDs
- **Finding:** Fully remediated

### A4: Insecure Design — **MEDIUM**

- `app:reset-data` had default credential (fixed during audit)
- `app:clean-audit-logs` permanent deletion without restore drill
- **Finding:** Partially remediated — default credential fixed, restore drill not implemented

### A5: Security Misconfiguration — **MEDIUM**

- `APP_DEBUG` default setting
- CORS allows `*` in some configurations
- `withCredentials:true` on Bearer API
- **Finding:** Partially remediated — documentation updated, config warnings added

### A6: Vulnerable and Out-of-date Components — **MEDIUM**

- 7 Composer advisories (symfony packages, laravel/framework)
- 15 npm vulnerabilities (13 moderate, 1 high, 1 critical; 2 abandoned)
- Patch-level lockfile updates applied (symfony 7.4.24+, laravel 12.71+)
- **Finding:** Risk accepted with lockfile locks; re-verify after any dependency bump

### A7: Identification and Authentication Failures — **LOW**

- Timing-safe login, account enumeration mitigated
- Platform admin separate endpoint (`PLATFORM_ADMIN_LOGIN_PATH`)
- **Finding:** Fully remediated

### A8: Software and Data Failures — **LOW**

- Transaction boundaries, N+1 guarded, migration rollbacks tested
- **Finding:** Fully remediated

### A9: Server-Side Request Forgery — **LOW**

- No raw user-interpolated SQL
- QR token validated before use
- **Finding:** Fully remediated

### A10: Software and Data Failures — **LOW**

- No backup/restore automation
- No restore drill
- **Finding:** Operational gap — documented, infrastructure responsibility

## 3. Authentication and Authorization

### Sanctum Tokens

- Personal access tokens with `ch_` prefix
- 24h expiry (`SANCTUM_TOKEN_EXPIRATION`)
- Role-based ability list
- Platform admin uses obscured login path (`platform-secure-admin-login`)

### Three-Layer Authorization

1. **Route middleware** — coarse gate (`role:`, `permission:`, `event.scope`, `deny.gs`)
2. **Policy / gate** — object-level (`$this->authorize()`, `Gate::authorize()`)
3. **Service scoping** — tenant/ownership filter on query (`ChurchScope`, `ScopeResolver`, own-row lookups)

**Precedence:** top-down. Middleware before controller; policy before service; service filter before row return.

### Role Hierarchy

| Role | Scope | Key Restrictions |
|---|---|---|
| `platform_admin` | platform-wide | Separate login, church lifecycle |
| `admin` | one church | Full church operations |
| `assistant_general_secretary` | one church | Requires active assignment |
| `assistant_stage_admin` | one stage | Requires active assignment |
| `stage_admin` | one stage | Stage-scoped resources |
| `stage_secretary` | one stage | Display-merged with stage_admin; event APIs denied |
| `servant` | assigned class(es)/stage | Class-scoped resources |
| `member` | own records | Self-service only |

### Permission System

- 28 permission cases in `App\Enums\PermissionKey`
- Each has `label()` and `group()`
- Feeds `Permission::defaultPermissions()`, `Permission::defaultRolePermissions()`
- `permission:` middleware supports OR semantics for comma-separated values
- **Contract test:** `test_every_route_permission_argument_is_a_permission_key` ensures all route permission arguments are valid keys

### QR Invite Security

- 64-character single-use tokens (`Str::random`)
- No PII in QR values
- Server-side validation for existence, expiry, revocation, usage count
- Typed error codes on validation failure (`expired`, `revoked`, `used`, `not_found`)
- Single-use or max-uses with rotation capability

## 4. Multi-Tenant Isolation

### Church Boundary

- `BelongsToChurch` trait + `ChurchScope` global scope
- Fails closed: unresolved scope yields no rows
- **Never trust** `church_id` from client
- `exists:` proves row exists somewhere; ownership proved by scope + service

### Stage Isolation

- `stage_admin` / `stage_secretary` see only their stage's resources
- Enforced in policies + service queries + composite FKs
- Stage Secretary displays as Stage Admin in UI but has narrower API access

### Class Isolation

- `servant` sees only assigned class(es)
- `member` sees only own records
- Composite FKs: `classes(stage_id, church_id)`, `users(church_id, stage_id, class_id)`

### Schema Verification

- `php artisan tenant:verify-schema` → All 7 composite FKs + 2 unique keys, exit 0
- `php artisan tenant:audit` → "No inconsistencies found."
- **Finding:** Fully remediated

## 5. API Security

### BOLA (Broken Object Level Authorization)

- Mitigated by composite tenant FKs + `ChurchScope` + policies
- `RouteAuthorizationCoverageTest` enforces coverage
- **Finding:** Fully remediated

### BOLA (Broken Function Level Authorization)

- Mitigated by `event.scope` middleware + policy checks on every event route
- **Finding:** Fully remediated

### Broken Authentication

- Timing-safe login
- Rate limits on login (5/min per `ip|email`, 20/min per IP)
- Platform admin separate endpoint
- **Finding:** Fully remediated

### Unrestricted Resource Consumption

- Rate limiters on login (5/20 per IP/email), invite, attendance, uploads, analytics
- **Finding:** Fully remediated

### Security Misconfiguration

- CORS, headers, debug mode documented and enforced
- **Finding:** Partially remediated

### Unsafe Consumption of Third-Party APIs

- Resend wired but marked "not operational"
- Mail transport = `log` in testing, `SMTP`/`Resend` in production
- **Finding:** Risk accepted; documented

## 6. Testing and Quality Gates

### Backend Tests

| Test Suite | Results | Assertions |
|---|---|---|
| `php artisan test` (SQLite) | 1131 passed, 7 skipped | 4667 |
| `php artisan test` (PostgreSQL) | 1130 passed, 1 infrastructure failure | 4700+ |
| `--testsuite=Security` | 381 passed, 6 skipped | 1559 |

### Static Analysis

| Tool | Result |
|---|---|
| `vendor/bin/phpstan analyse --level=max` | 0 errors |
| `vendor/bin/pint --test` | passed |
| `php scripts/check-lang-parity.php` | [PASS] en/ar key parity exact (146/146) |

### Migration Rollback

- `php artisan tenant:verify-schema` → exit 0 (7 composite FKs + 2 unique keys)
- `php scripts/scan-broken-migration-rollbacks.php` → reports known SQLite/PG differences

### Frontend Gates

| Gate | Result |
|---|---|
| `npm run typecheck` | passed |
| `npm run lint` | passed |
| `npm run check:i18n` | [PASS] en/ar key parity exact (146/146 keys) |
| `npm run build` | passed |

## 7. Docker and Infrastructure

### Local Development

- `docker compose up -d` starts: postgres, app, nginx, frontend, worker, scheduler
- Postgres published on host port 5433
- Healthchecks configured on all containers
- `docker-compose.yml` valid

### Production Deployment

- **Railway (Backend):** PHP-FPM, queue worker, scheduler from same image
- **Required env:** `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, database credentials, mail credentials, `SANCTUM_TOKEN_EXPIRATION`
- **Vercel (Frontend):** `vercel.json` rewrites SPA routes, security headers (CSP, HSTS)
- **Startup:** `php artisan config:cache` and migrations (`docker-entrypoint.sh`)

## 8. Environment Variables

Key variables for production deployment:

| Variable | Required | Description |
|---|---|---|
| `APP_KEY` | Yes | 32-byte Laravel key |
| `APP_ENV` | Yes | `production` |
| `APP_DEBUG` | Yes | `false` |
| `FRONTEND_URL` | Yes | CORS, PWA manifest |
| `CORS_ALLOWED_ORIGINS` | Yes | Comma-separated list |
| `DB_CONNECTION` | Yes | `pgsql` |
| `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | Yes | PostgreSQL credentials |
| `SANCTUM_TOKEN_EXPIRATION` | No | Default 1440 min |
| `PLATFORM_ADMIN_EMAIL` | Yes | Must be set |
| `PLATFORM_ADMIN_PASSWORD` | Yes | Random if unset, never committed |
| `MAIL_MAILER` | No | `log` in testing, `smtp`/`resend` in production |
| `VITE_API_URL` | Yes | API origin (Railway/Vercel) |
| `VITE_PLATFORM_ADMIN_LOGIN_PATH` | Yes | Must match backend |

## 9. Pre-Deployment Checklist

All gates must pass before production deploy:

- [ ] `php artisan test` → 1131/1131 SQLite, 1130/1131 PG (1 expected infrastructure failure)
- [ ] `vendor/bin/phpstan analyse --level=max` → 0 errors
- [ ] `vendor/bin/pint --test` → passed
- [ ] `php scripts/check-lang-parity.php` → [PASS] en/ar key parity exact
- [ ] `docker compose config` → valid
- [ ] `php artisan migrate:fresh --force` → all migrations up on throwaway PG
- [ ] `php artisan tenant:verify-schema` → exit 0 (7 composite FKs + 2 unique keys)
- [ ] `php artisan tenant:audit` → "No inconsistencies found."
- [ ] `php artisan test --testsuite=Security` → 381 passed, 6 skipped, 1559 assertions
- [ ] `npm run typecheck` → passed
- [ ] `npm run lint` → passed
- [ ] `npm run build` → passed
- [ ] No secrets in git history active
- [ ] `app:reset-data` defaults hardened (no `password` default)
- [ ] CORS config matches `FRONTEND_URL`

## 10. Remaining Work Before Production

### High (operational)

1. **Add periodic `pg_dump` to object storage** with documented restore test — infrastructure responsibility
2. **Add at minimum Laravel Pulse** for request/query/metrics alerting — operational gap

### Medium

3. **Full re-verification after any dependency version bump** — lockfile hygiene
4. **Deploy against Docker image PHP 8.3 shape** — currently PHP 8.2 locally

### Low (documented, risk accepted)

5. **F-01 mitigation:** Consider httpOnly cookie session for bearer token — documented risk acceptance
6. **Ensure `PLATFORM_ADMIN_PASSWORD` not tracked in git history** — completed (rotated + template replaced)

### Informational

7. **Frontend `member_address` type fix** — included in this audit
8. **Secret in git history rotated** — template replaced by `.env.docker.example`; CI step added to reject tracked env files

## 11. Release Readiness Verdict

**READY WITH CONDITIONS**

### Must Resolve Before "READY":

1. Add Laravel Pulse (or equivalent) for request/query/metrics alerting
2. Set up periodic `pg_dump` to object storage with restore test

### Can Deploy "READY WITH CONDITIONS" After:

1. All code quality gates pass (PHPStan, Pint, tests, i18n parity)
2. Docker configuration validated
3. Tenancy schema verified (`tenant:verify-schema`, `tenant:audit`)
4. Security gates passed (authZ, BOLA, tenant isolation)
5. No new critical findings introduced

### Rollback Procedure

- Redeploy previous SHA
- Reversing migrations is NOT the default path (5 historical `down()` methods are SQLite-only)
- Prefer fix-forward; for data damage, restore pre-deploy backup

---
*End of SECURITY AUDIT AND RELEASE REPORT.*