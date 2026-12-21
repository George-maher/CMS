# Architecture and Dependency Map

## 1. High-Level Architecture

```
Browser (React 19 SPA / PWA)
        │  HTTPS + Bearer token (Laravel Sanctum)
        ▼
Nginx reverse proxy  ──►  Laravel 12 API (/api/v1, /up health)
                              │
                              ├─► PostgreSQL (primary production DB)
                              ├─► Cache / Queue (configured drivers)
                              └─► Audit logging (AuditableTrait → AuditService → AuditLog)
```

### Backend Layout (`backend/`)
- `routes/api.php` — versioned REST API (`/api/v1/...`), groups for Sanctum-authenticated, approval-gated and role/platform-admin routes.
- `app/Http/Controllers/Api/` — 33 API controllers.
- `app/Http/Middleware/` — `AssignRequestId`, `CorsPreflightMiddleware`, `DenyGeneralSecretary`, `EnsureApproval`, `EnsureEventScope`, `ForceJsonResponse`, `PermissionMiddleware`, `RoleMiddleware`, `SecurityHeaders`, `SetLocale`, `TrackActivity`.
- `app/Services/` — 43 domain/application services (Auth, ChurchApplication, Audit, Attendance, Points, QR/Invite, Dashboard, etc.).
- `app/Policies/` — 12 policies (attendance, attendance context, church deletion, class, daily spiritual record, daily verse, event, feedback, password reset request, profile update request, QR invite, stage).
- `app/Models/` — 33 tenant-aware models using `BelongsToChurch` / `ChurchScope` (per project rules).
- `app/Casts/AuditLogValues.php` + `app/Traits/AuditableTrait.php` — UTF-8-safe, PII-masked audit log persistence.
- `app/Mail/SystemMail.php`, `ApprovalRequestMail.php` — typed mailables (`view-string` annotations fixed for PHPStan level max).
- `database/migrations/` — 120 migrations; driver-aware SQL for PostgreSQL production and SQLite tests; composite tenant FKs enforced.
- `tests/` — 101 `*Test.php` files, including the `Security` PHPUnit testsuite (407 tests).

### Frontend Layout (`frontend/`)
- `src/api/client.ts` — fetch wrapper injecting `Authorization: Bearer <auth_token>` from `localStorage`, language header, error normalisation.
- `src/contexts/AuthContext.tsx` — auth state, token/user persistence in `localStorage`, login/logout.
- `src/pages/` — role-based dashboards (admin, assistant admin, servant, member, stage admin, platform admin) and feature pages.
- `src/i18n/en.json`, `src/i18n/ar.json` — 1495 keys each with parity check via `npm run check:i18n`.
- `vite.config.ts` — Vite + React + PWA; `VITE_API_PROXY` supports local dev proxy to Laravel.
- `scripts/check-i18n.mjs`, `scripts/generate-pwa-assets.mjs` — build-time checks/assets.
- `playwright-tests/` — browser smoke/feature specs.

### Infrastructure & CI
- `docker-compose.yml`, `docker-compose.override.yml` (dev), `docker-compose.production.yml` (prod), `backend/Dockerfile`, `backend/docker-entrypoint.sh`, `docker/nginx/*`, `frontend/nginx.conf`, `frontend/security-headers.conf`.
- `.github/workflows/ci.yml` — backend job (composer validate/audit, PHPStan max, Pint, env-secret guard, migration rollback lint, PostgreSQL migrate:fresh, tenant:audit, tenant:verify-schema, Security suite, full tests) and frontend job (npm ci, typecheck, lint, i18n, build, vitest, audit).

## 2. Tenancy & Authorization Model

- **Tenant boundary:** `church_id`. Tenant models use `BelongsToChurch` trait + global `ChurchScope`; `church_id` is never trusted from client payloads (project rule).
- **Org hierarchy:** Church → Stage → Class → Members/Servants; stage-scoped admins are restricted to their stage via scoped queries and policies.
- **Roles (enum `UserRole`):** `admin`, `assistant_admin`, `servant`, `member`, `stage_admin`, `platform_admin`.
- **Auth:** Laravel Sanctum personal access tokens; separate platform admin login endpoint; `approval` middleware gates accounts with `application_status`.
- **Authorization:** policies + permission middleware (`permission:<key>`) + `RouteAuthorizationCoverageTest` invariant requiring every authenticated `/api/v1` route to declare authorization (or be explicitly registered in `config/authorization.php`).
- **Rate limiting:** named limiters in `AppServiceProvider` (`api` 300/min per user/IP; `guest` 60/min per IP; auth-sensitive limiters) returning 429 with JSON error bodies.

## 3. QR / Attendance / Points Flow

1. Invite QR contains only a 60-char random token or secure URL — never IDs/passwords/sensitive data; invites expire (default 4h), support revoke/disable/single-use, and backend validates token existence/expiry/use.
2. Servant scans member `attendance_qr_token`; backend validates token, resolves tenant/class/stage, records attendance (`member_id`, `servant_id`, `class_id`, `attendance_context_id`, `date`, `status`).
3. Duplicate attendance for the same member/day is prevented.
4. On successful attendance, points are added once per day and stored with reason/timestamp/total.
5. All mutations participate in audit logging with PII masking.

## 4. Dependency Inventory

### Backend (Composer)
- Framework: `laravel/framework` upgraded `v12.69.3 → v12.77.0`; `symfony/http-foundation 7.4.23 → 7.4.27`; total **61 updates + 1 install** in the session reconciliation.
- Lock summary: **80 runtime + 38 dev packages** (HEAD baseline: 79 runtime + 38 dev).
- Audit (`composer audit --locked` and `--no-dev`): **0 advisories**.
- Evidence: `evidence/composer-update.log`, `evidence/composer-audit-locked.log`, `evidence/composer-audit-locked-nodev.log`, `evidence/composer-validate.log`.

### Frontend (npm)
- Removed vulnerabilities via `npm audit fix` (non-force), bumped `i18next` to `^26.3.4`, overrode `glob` to `^14.0.9`, moved `@playwright/test` (1.66.0) from dependencies to devDependencies.
- Lockfile entries: **634** (HEAD: 630); `npm ci --legacy-peer-deps` installs 557 packages cleanly.
- Audit (`npm audit` and `npm audit --omit=dev`): **0 vulnerabilities**.
- Evidence: `evidence/npm-audit-fix.log`, `evidence/npm-audit-after-fix.json`, `evidence/npm-audit-after-remediation.json`, `evidence/npm-audit-prod-after-remediation.json`, `evidence/frontend-npm-ci.log`.

## 5. Evidence Integrity

No lockfile was manually edited; all dependency changes were produced by Composer/npm commands. All generated logs/JSON live in `docs/full-application-audit/evidence/`.
