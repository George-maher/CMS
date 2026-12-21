# Security Audit

## 1. Scope

Security review covered authentication, authorization, tenant isolation, CORS, rate limiting, headers, input handling, secret exposure, dependency advisories, audit logging, QR/invite/attendance flows, and local environment/repository hygiene. This audit mutated no production data and made no network calls to production systems.

## 2. Verification Evidence

| Security Control | Verification | Result | Evidence |
|---|---|---|---|
| Automated security tests | `php artisan test --testsuite=Security` | **407 passed (1606 assertions)**, 151.86s | `evidence/backend-security-suite.log` |
| Full backend suite | `php artisan test` (PostgreSQL) | **1169 passed (4787 assertions)** | `evidence/backend-phpunit-postgres.log` |
| CORS origin validation | `CorsOriginValidationTest` (26 tests) in `Security` suite | 26/26 passed | `evidence/backend-config-and-cors-tests.log`, `evidence/backend-security-suite.log` |
| Route authz coverage | `RouteAuthorizationCoverageTest` invariant | passing | included in full/Security runs |
| Backend dependency audit | `composer audit --locked`, `--no-dev` | 0 advisories | `evidence/composer-audit-locked.log`, `evidence/composer-audit-locked-nodev.log` |
| Frontend dependency audit | `npm audit`, `npm audit --omit=dev` | 0 vulnerabilities | `evidence/npm-audit-after-remediation.json`, `evidence/npm-audit-prod-after-remediation.json` |
| Secret scan (tracked files) | Pattern scan over git-tracked source/config for private keys, `sk-*`, `service_role`, JWT-like tokens, hardcoded passwords | **0 hits** | this audit (command recorded in `TEST_VERIFICATION_REPORT.md`) |
| Tracked env files | `git ls-files -- '.env' '.env.docker' 'backend/.env' 'backend/.env.docker' 'frontend/.env'` | **empty (0 tracked)** | this audit |
| Ignore rules verified | `git check-ignore -v .env .env.docker backend/.env backend/.env.docker` | all ignored by root/backend `.gitignore` | this audit |
| Frontend XSS sink scan | Scan `frontend/src` for `dangerouslySetInnerHTML`, `innerHTML`, `eval`, `new Function`, `document.write` | Only constant clear `container.innerHTML = ''` (`ScanQR.tsx:216`) | `FRONTEND_AUDIT.md` |
| Backend command execution scan | Scan `backend/app` for `eval`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen` | **0 hits** | this audit |
| Docker production config render | `docker compose -f docker-compose.production.yml config` with dummy secrets | `DB_SSLMODE=verify-full`, `APP_DEBUG=false`, `DB_USERNAME=church_app`, no `env_file` | `evidence/production-compose-config.log` |
| CI workflow hardening | `.github/workflows/ci.yml` | `permissions: contents: read`; tracked-env-file guard step | `.github/workflows/ci.yml` lines 8–9, 53–60 |

## 3. Findings

### S-01 — CORS origin allow-list prefix/lookalike bypass (HIGH) — FIXED
- **Component:** `backend/app/Http/Middleware/CorsPreflightMiddleware.php:36`, `backend/config/cors.php:26-27`, `backend/bootstrap/app.php` exception responder.
- **Root cause:** Origin matching must be exact. Validation was hardened to strict full-string comparison (`in_array($origin, $allowedOrigins, true)`), excluding prefix/suffix lookalikes (`https://cms-flame-eta.vercel.app.evil.example`), alternate ports, schemes, subdomains, trailing slashes, appended paths, `null` and empty origins.
- **Behavior verified:**
  - Disallowed origins receive no CORS grant headers.
  - Preflight middleware passes disallowed origins to the router and does not bypass authentication/authorization on real requests.
  - `supports_credentials => true` only applies to allowed origins; single allowed origin never echoes an untrusted `Origin`.
  - `OPTIONS` route does not expose anonymous business data.
- **Regression tests:** 26 tests in `backend/tests/Feature/CorsOriginValidationTest.php`; included in `Security` suite and excluded from default `Feature` to avoid double counting (parity checked by `PhpunitSuiteConfigurationTest`).
- **Verification:** 26/26 passed, 31/31 for config+CORS filter run, and within 1169-test full run.

### S-02 — Authentication & token handling (CRITICAL boundary) — VERIFIED
- Laravel Sanctum personal access tokens; login/register/logout; bcrypt hashing; role middleware; protected routes; platform admin separate login endpoint.
- Login timing parity test (`LoginTimingParityTest`) verifies unknown-email and wrong-password failures are identical (15 tests passing after repair).
- **Residual architecture note:** frontend stores bearer token in `localStorage` (`frontend/src/api/client.ts:212,233,247`; `frontend/src/contexts/AuthContext.tsx`). Risk mitigated by verified absence of HTML injection sinks and strict CORS, but remains an owner decision for migration to HttpOnly cookies (`REMAINING_FINDINGS.md`, F-02).

### S-03 — Rate limiting (HIGH) — VERIFIED
- Named limiters in `app/Providers/AppServiceProvider.php`: `api` 300 req/min per user/IP; `guest` 60 req/min per IP; both declare `->response(...)` returning 429 JSON with localized message and `Retry-After`/rate headers.
- `RateLimitResponseTest` drives real registered limiters and asserts HTTP 429 (not 500), including exception renderer path. Passing in full and Security suites.
- `routes/api.php` applies `throttle:api` to authenticated `/api/v1` groups and targeted throttles to auth endpoints.

### S-04 — Authorization coverage & tenant isolation (CRITICAL) — VERIFIED
- `RouteAuthorizationCoverageTest` enforces every authenticated `/api/v1` route declares authorization or is explicitly listed in `config/authorization.php`.
- 12 policies in `app/Policies`; `PermissionMiddleware`, `RoleMiddleware`, `EnsureApproval`, `EnsureEventScope`, `DenyGeneralSecretary`.
- Tenant scoping: `BelongsToChurch` + `ChurchScope`; `tenant:audit` reports 0 cross-church/no-church/orphaned rows; composite tenant FKs verified OK.
- Stage isolation tests/coverage included in passing Security suite.

### S-05 — Security headers (MEDIUM) — VERIFIED PRESENT
- API middleware `backend/app/Http/Middleware/SecurityHeaders.php` sets `X-Content-Type-Options: nosniff` (line 32), `X-Frame-Options: DENY` (line 35), `Referrer-Policy: strict-origin-when-cross-origin` (line 39), `Permissions-Policy` (line 42), `X-Permitted-Cross-Domain-Policies: none` (line 47), `Strict-Transport-Security` (line 52).
- Production Nginx config sets `server_tokens off`, TLSv1.2/1.3, HSTS, nosniff, CSP, `frame-ancestors 'none'`, immutable asset caching with headers re-declared (not runtime-executed this session; static review).

### S-06 — Secret / environment file hygiene (HIGH) — VERIFIED & CI-GUARDED
- No tracked `.env*` files exist; local ignored root `.env`, `.env.docker`, `backend/.env`, `backend/.env.docker` are not tracked and were not printed or modified.
- `git ls-files` returns 0 for all env filenames; `.gitignore` / `backend/.gitignore` ignore them.
- CI now fails if `.env.docker` or `backend/.env.docker` ever becomes tracked (`.github/workflows/ci.yml` lines 53–60).
- `backend/.env.example` documents that `DB_PASSWORD` is the PostgreSQL role password and never a service-role/anon key; compose examples use `DB_SSLMODE=prefer` for local use and production requires `verify-full`.

### S-07 — CI workflow permissions (MEDIUM supply chain) — FIXED
- `.github/workflows/ci.yml` now declares top-level `permissions: contents: read` (lines 8–9), limiting `GITHUB_TOKEN` scope for push/PR triggers.
- Only one workflow file exists in `.github/workflows`; no `pull_request_target`, no secret interpolation into shell, no `${{ secrets.* }}` usage in workflow.

### S-08 — Dependency supply chain (HIGH) — FIXED
- Composer and npm advisories cleared to 0; lockfiles updated only via package-manager commands; `npm ci` reproducibility verified.
- Details: `DEPENDENCY_REMEDIATION.md`.

### S-09 — Production Supabase access, secrets, role, backup verification (CRITICAL, external) — BLOCKED
- Historical security phase (`docs/security/PHASE_12_5_FINDINGS.md`, `RELEASE_DECISION.md`) recorded NO-GO due to untested Supabase production connectivity, least-privilege DB role application, and encrypted offsite backup/restore verification.
- These remain unverified in this session: no production credentials/authorization/network. Static production compose and entrypoint fail-closed checks were validated as far as possible.
- **Status:** BLOCKED — requires infrastructure owner action (see `REMAINING_FINDINGS.md`, `FINAL_APPLICATION_READINESS_REPORT.md`).

### S-10 — Audit logging safety (HIGH) — VERIFIED
- `AuditableTrait` → `AuditService` → `AuditLog`; `AuditLogValues` cast; PII masking (password, email, phone, address); invalid UTF-8 sanitization. No raw secret/token fields stored per review and tests.
- Full suite passes with audit logging enabled, including malformed/Unicode data paths.

## Security Verdict
All locally executable security verification passed: 407 security tests (0 failures), 1169 full-suite tests, 0 dependency advisories, 0 secret-scan hits, no XSS/command-execution sinks, exact CORS validation, verified rate-limit 429 behavior, and enforced route authorization coverage. Production-only external security checks (Supabase least-privilege role, TLS CA, encrypted backups/restore) remain BLOCKED and must be completed before production deployment.
