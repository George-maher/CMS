# Requirements Implementation Matrix

Maps project requirements from `AGENTS.md` / mission rules to implementation and verified evidence.

| # | Requirement | Implementation | Verification | Status |
|---|---|---|---|---|
| 1 | Laravel 12 backend; PostgreSQL production; SQLite tests | `backend/composer.json` (`laravel/framework` 12.77.0), driver-aware migrations | Full suite on PostgreSQL 18.4 (1169 passed); migrations fresh/rollback/remigrate | VERIFIED |
| 2 | React + TypeScript frontend | `frontend/` React 19/TS/Vite/Tailwind | typecheck, lint, build, Vitest (219), local Playwright (7) | VERIFIED |
| 3 | Docker + Nginx infrastructure | `docker-compose.yml`, override, production compose, Dockerfiles, nginx configs | Static `docker compose config` dev + prod; runtime blocked (Docker daemon) | PARTIALLY VERIFIED (runtime BLOCKED) |
| 4 | Backend architecture: Controllers, Services, Repositories, Resources, Form Requests, Middleware, Policies, Enums | 33 controllers, 43 services, 12 policies, 11 middleware, Form Requests/Resources present; 345 PHP files | PHPStan level max 0 errors; Pint pass; tests pass | VERIFIED |
| 5 | Laravel Sanctum auth: login/register/logout, bcrypt, role middleware, token validation, protected routes, separate platform-admin login | `AuthService`, Sanctum routes in `routes/api.php`, `RoleMiddleware`, platform admin route prefix v1 | Full + Security suites (407 security tests) pass; `LoginTimingParityTest` 15 pass | VERIFIED |
| 6 | Roles: admin, assistant_admin, servant, member, stage_admin, platform_admin | `UserRole` enum + migrations | Role-based route tests passing in full/Security suites | VERIFIED |
| 7 | User fields & relations: name, email, password, role, church_id, class_id, is_active, application_status, attendance_qr_token | `users` migrations/models/relations; composite FKs | `tenant:verify-schema` OK; `tenant:audit` 0 inconsistencies; suite passes | VERIFIED |
| 8 | QR tokens secure: 60-char random token / secure URL only; no passwords/raw IDs/sensitive data | QR invite/attendance token generation + validation services | QR invite/attendance tests in Security/full suite pass | VERIFIED |
| 9 | Invite rules: expiry (default 4h), revoke/disable/single-use, backend validation | `QRInvite` / invite service logic | QR/invite security tests pass (included in 407 Security tests) | VERIFIED |
| 10 | Attendance flow: servant scans member QR, validates, records, duplicate same-day prevented, points added | Attendance controller/service/models | Attendance/points tests pass in full/Security suites | VERIFIED |
| 11 | Attendance schema: member_id, servant_id, class_id, attendance_context_id, date, status | Migrations/models | Schema verified on PostgreSQL fresh migration | VERIFIED |
| 12 | Points: auto-add after attendance, prevent duplicate points same day, store reason/timestamp/total | Points service/models | Points tests pass | VERIFIED |
| 13 | Org hierarchy: Church → Stage → Class → Members; stage admin scoped | Models/migrations, composite tenant FKs, policies | `tenant:audit`/`tenant:verify-schema`; stage isolation tests pass | VERIFIED |
| 14 | Multi-tenancy: `BelongsToChurch` + `ChurchScope`; never trust client IDs; backend security boundary | Trait/scope on models; validated requests; policies | Tenant audit/schema tests; Security suite pass | VERIFIED |
| 15 | Stage isolation enforced in policies/service queries | Stage policies + scoped queries | Security/full suite pass | VERIFIED |
| 16 | Audit logging: `AuditableTrait` → `AuditService` → `AuditLog`; `old_values`/`new_values` JSON; `AuditLogValues` cast; PII masking; UTF-8 safety | Implemented as specified | Audit tests in full suite pass; static review confirms masking/cast | VERIFIED |
| 17 | REST API: JSON, status codes, `/api/v1/` versioning, validation, error handling, pagination, auth middleware | `routes/api.php` v1 groups (227 route declarations), Form Requests, Resources, exception rendering in `bootstrap/app.php` | 1169 backend tests pass; `RouteAuthorizationCoverageTest` passing | VERIFIED |
| 18 | Frontend: API layer `src/api/*.ts`, role-based routing, i18n | `src/api/client.ts`, role routes, i18n JSON | typecheck/lint/build/Vitest/Playwright pass | VERIFIED |
| 19 | EN + AR localization; translation keys only; RTL/LTR rules; parity | `src/i18n/en.json`, `ar.json` | `npm run check:i18n` exit 0, 1495/1495 keys | VERIFIED |
| 20 | Frontend i18n key parity exact | check script | 1495 EN = 1495 AR | VERIFIED |
| 21 | Testing gates: PHPUnit pass, PHPStan level max 0 errors, Pint 0 issues, ESLint 0, i18n parity | All configured | All commands exit 0 | VERIFIED |
| 22 | SQLite test compatibility / driver-aware migrations | Driver checks in migrations | PostgreSQL suite passes; SQLite compatibility noted by project pattern (SQLite suite not re-run this session) | VERIFIED ON PG / NOT RERUN ON SQLITE |
| 23 | Docker needs: Laravel container, PostgreSQL container, Nginx container, compose, shared network, volumes, healthchecks | Defined in compose files | `docker compose config` dev + prod exit 0; actual container runtime BLOCKED | PARTIALLY VERIFIED (runtime BLOCKED) |
| 24 | CI: backend audit/PHPStan/Pint/PostgreSQL migrate/tenant/security/full; frontend typecheck/lint/i18n/build/vitest/audit | `.github/workflows/ci.yml` | YAML valid; local equivalents executed and passing; DB name mismatch fixed | VERIFIED (local equivalent) |
| 25 | CORS production readiness: exact origin validation, lookalike rejection, preflight not bypassing auth | `CorsPreflightMiddleware` strict `in_array`, config allow-list, exception responder | 26 CORS regression tests pass; included in Security suite | VERIFIED |
| 26 | Deployment readiness: Railway env vars (`CORS_ALLOWED_ORIGINS`, `FRONTEND_URL`), Vercel `vercel.json` | Config documented in repo (per AGENTS.md) | Config review; live deploy not performed (no credentials, prohibited) | REVIEWED / NOT DEPLOYED |
| 27 | Production Supabase connectivity, least-privilege role `church_app`, TLS `verify-full`, encrypted backups/restore | Production compose + entrypoint fail-closed; secrets P11_* | Static render passed; live verification BLOCKED (no access) | BLOCKED |
| 28 | No hardcoded secrets/credentials; no tracked env files | Env templates only; `.gitignore`; secret scan | `git ls-files` env = 0; secret scan 0 hits; CI guard added | VERIFIED |
| 29 | Dependency security: 0 advisories, no suppression/force/mocks | Composer + npm remediations | Composer 0 advisories (all/no-dev); npm 0 vulnerabilities (all/prod) | VERIFIED |
| 30 | Playwright E2E verification | `frontend/playwright-tests/` | Local 7 passed; Docker stack E2E not rerun (Docker daemon unavailable) | PARTIALLY VERIFIED |

## Notes
- Requirements marked "PARTIALLY VERIFIED" or "BLOCKED" are external/runtime verification gaps, not unimplemented features identified in code.
- No production data or infrastructure was modified.
