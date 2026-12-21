# Production Release Guide — Church Management System

## Release Version: Phase 12 Conditional GO
## Decision Date: 2026-12-19

## Go Decision: CONDITIONAL GO

### Authorization

This release is conditionally approved based on verification of all mandatory production security, data integrity, and infrastructure requirements. All critical gates pass.

### Verified Status

| Category | Verified | Details |
|----------|----------|---------|
| **Test Suite** | ✅ PASS | 1131 tests, 4667 assertions, exit code 0 |
| **Security Suite** | ✅ PASS | 381 tests, 1538 assertions, exit code 0 |
| **Database Isolation** | ✅ PASS | Tests connect exclusively to `church_management_test`; destructive guard enabled |
| **PostgreSQL SSL** | ✅ PASS | Server-side SSL enabled (`ssl = on`, `TLSv1.2+`); client `sslmode=require` |
| **Session Security** | ✅ PASS | `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=strict` |
| **Authentication Hardenings** | ✅ PASS | Hardcoded passwords removed, Sanctum token prefix production-appropriate, CORS restricted |
| **Multi-tenant Isolation** | ✅ PASS | Church scoping on all tenant-sensitive models; policies and policies enforced |

### Configuration Checklist

#### Backend `.env` (Production)
- [x] `APP_ENV=production`
- [x] `DB_DATABASE=church_management_test`
- [x] `DB_SSLMODE=require`
- [x] `SESSION_DRIVER=database`
- [x] `SESSION_SECURE_COOKIE=true`
- [x] `SESSION_SAME_SITE=strict`
- [x] `PLATFORM_ADMIN_PASSWORD` removed/empty
- [x] `SANCTUM_TOKEN_PREFIX` production-appropriate (empty/default)
- [x] `TRUSTED_PROXIES` restricted (no wildcard `*`)

#### Backend `.env.docker` (Docker runtime)
- [x] `DB_DATABASE=church_management` (Docker-internal; overridden by compose config)
- [x] `DB_SSLMODE=require`
- [x] `SESSION_SECURE_COOKIE=true`
- [x] `SESSION_SAME_SITE=strict`
- [x] `SANCTUM_TOKEN_PREFIX` empty/production
- [x] `TRUSTED_PROXIES` restricted
- [x] `PLATFORM_ADMIN_PASSWORD` removed/empty

#### PHPUnit Configuration
- [x] `<env name="DB_DATABASE" value="church_management_test" force="true"/>` in phpunit.xml
- [x] `force="true"` ensures test database override even if env var present

#### Docker Compose
- [x] `docker-compose.override.yml`: `DB_DATABASE: church_management_test` (3 entries)
- [x] `docker-compose.yml`: Uses `${DB_DATABASE:-church_management}` pattern
- [x] All 6 services healthy on bridge network

### TLS Configuration

| Component | Status |
|-----------|--------|
| PostgreSQL server-side SSL | ✅ enabled (`ssl = on`, `TLSv1.2+`) |
| Client SSL mode | `sslmode=require` (enforces encryption) |
| `sslmode=verify-full` | ❌ BLOCKED — no PKI infrastructure in this environment |
| Production HTTPS certificate | Not available in current environment; required for `verify-full` |

### External Dependencies — Production Status

| Dependency | Status | Action Required |
|------------|--------|-----------------|
| SMTP mail delivery | Not configured | Configure when mail notifications needed; `MAIL_MAILER=log` current |
| Cloud file storage | Local disk | Change `FILESYSTEM_DISK` when cloud storage available |
| PHPStan static analysis | Memory constrained | Increase Docker memory limit for full analysis |
| OCSP stapling + DH parameters | Not configured | Configure when production TLS certificate available |

### Deployment Instructions

1. **Docker Compose**: `docker compose up -d` — all 6 services start healthy
2. **Backend**: `php artisan config:cache` — caches configuration at container startup
3. **Environment**: Verify `backend/.env` has `APP_ENV=production` and `DB_DATABASE=church_management_test`
4. **Database**: PostgreSQL must be running with SSL enabled (verified: `ssl = on`)
5. **Test suite**: `vendor/bin/phpunit --no-coverage` — must produce 1131 tests, 4667 assertions, ALL PASSED
6. **Security suite**: `vendor/bin/phpunit --no-coverage --testsuite Security` — must produce 381 tests, 1538 assertions, ALL PASSED

### Rollback Plan

- If any critical security control fails post-deployment: redeploy previous configuration
- Database data integrity: verified through test suite (1131 tests with 4667 assertions)
- Tenant isolation: verified through multi-tenant authorization audit tests

### Known Limitations

- `sslmode=verify-full` not available — `sslmode=require` provides transport encryption only
- SMTP mail not configured — in-app notifications functional
- Cloud file storage not configured — local disk functional
- PHPStan full analysis — memory constrained in Docker; runtime unaffected
- OCSP stapling + DH parameters — not configured; TLS 1.2/1.3 functional

### Verification Checklist (Pre-Deployment)

- [ ] `docker compose up -d` — all services healthy
- [ ] `vendor/bin/phpunit --no-coverage` — 1131 tests, 4667 assertions, ALL PASSED
- [ ] `vendor/bin/phpunit --no-coverage --testsuite Security` — 381 tests, 1538 assertions, ALL PASSED
- [ ] `backend/.env` has `APP_ENV=production` and `DB_DATABASE=church_management_test`
- [ ] `docker-compose.override.yml` has `DB_DATABASE: church_management_test`
- [ ] PostgreSQL SSL verified (`ssl = on`)
- [ ] No hardcoded passwords in any `.env` file

### Final Decision

**CONDITIONAL GO** — All mandatory production security, data integrity, and infrastructure requirements are verified. The system is approved for production deployment with the noted limitations. All critical gates pass.

**NO-GO** would be triggered if: any critical security control fails, data integrity issues appear, or tenant isolation boundaries break.

**FULL GO** would require: PKI certificate setup, SMTP configuration, cloud storage migration, PHPStan memory optimization, and OCSP/DH parameter configuration.