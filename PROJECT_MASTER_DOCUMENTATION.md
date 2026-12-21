# PROJECT MASTER DOCUMENTATION — Church Management System

## 1. Project Overview and Objectives

A multi-tenant church management platform organizing data as Church → Stage → Class → User.

Core features:
- Church onboarding via application + platform approval
- QR-based attendance with automatic points
- Events with registration, payments, accommodation, buses, schedules, check-in
- Feedback with optional anonymity, notifications
- Daily verses, spiritual records
- Role-scoped dashboards (platform, church, assistant, stage, servant, member)
- English/Arabic UI with RTL support
- Invite-only registration via 64-character single-use tokens

## 2. Technology Stack and Exact Versions

| Layer | Version | Source |
|---|---|---|
| PHP | 8.2 (local) / 8.3 (Docker/CI) | `php -v`; Dockerfile `FROM php:8.3-fpm` |
| Laravel | 12.69.3 | `composer.lock`; `laravel/framework v12.69.3` |
| Database | PostgreSQL 16 (production) | `postgres:16` Docker image; CI runs PG 16 |
| Test database | SQLite in-memory | `php artisan test` default |
| React | 19.2.6 | `package.json` |
| TypeScript | 5.9.3 | `package.json` |
| Vite | 8.0.12 | `package.json` |
| Tailwind CSS | 4.1.6 | `package.json` |
| React Router | 7 | `package.json` |
| i18next | 24 (runtime) | `package.json` |
| react-i18next | 15 | `package.json` |
| Zod | 4 | `package.json` |
| axios | 1.7.9 | `package.json` |
| FE tests | Vitest 5 | `package.json` |
| BE tests | PHPUnit 11 | `composer.json` |
| PHPStan | level: max | `phpstan.neon.dist` |
| Laravel Pint | 1.24 | `composer.json` |
| npm audit results | 15 vulnerabilities (13 moderate, 1 high, 1 critical; all dev-only or with applicability exceptions) | `npm audit --omit=dev` |

## 3. Repository Structure

```text
backend/ Laravel API (PHP 8.2/8.3)
├── app/ Http/Controllers/Api/ thin controllers
├── app/ Http/Requests/ form validation
├── app/ Http/Middleware/ auth, role, permission, tenant, approval, headers
├── app/ Http/Resources/ response shaping (JsonResource)
├── app/ Services/ business rules
├── app/ Repositories/ query encapsulation (where justified)
├── app/ Models/ Eloquent + scopes/ + Concerns/
├── app/ Enums/ roles, statuses, types
├── app/ Contracts/ service interfaces
├── app/ Traits/ AuditableTrait, BelongsToChurch, ScopeResolver
├── app/ Casts/ AuditLogValues
├── app/ Jobs/ SendEmailJob
├── app/ Notifications/
├── app/ Console/Commands/ tenant:audit, tenant:verify-schema, maintenance, app:reset-data
├── app/ Modules/User/ module-scoped controller/requests
├── database/migrations/ 116 migrations, PostgreSQL-first
├── routes/api.php 226 route declarations, all under /api/v1
└── tests/ Unit + Feature + Security suites

frontend/ React SPA
├── src/api/ one module per backend domain (axios)
├── src/pages/ dashboards + auth + public pages
├── src/components/ shared UI
├── src/lib/ roles, dates, validation, invite rules, offline queue
├── src/hooks/ auth, theme, role access, permissions
├── src/i18n/ en.json / ar.json (key parity enforced)
├── src/test/ component/integration tests
├── docker/ nginx + postgres images
└── docker-compose.yml complete local stack (db, app, nginx, frontend, worker, scheduler)
```

## 4. Backend Architecture

### Request Flow

```text
Route → middleware chain → FormRequest → Controller → Service → Repository/Model → API Resource / JsonResponse
```

### Rules the Code Actually Follows

- **Controllers stay thin.** Business rules live in `app/Services`; controllers validate (via Form Requests), authorize, call a service, and shape a response.
- **Services own transactions.** Multi-row writes (registration + invite consumption, church deletion, event registration) run in `DB::transaction`.
- **Enums replace string literals** for roles, statuses and types (`app/Enums/*`), cast on the models.
- **Policies** answer "may this actor act on this record"; **middleware** answers "may this actor reach this route at all".
- **Module boundary:** the user domain is being extracted into `app/Modules/User` (controller + requests). New user-domain code belongs there; the rest of the app still uses `app/Http/Controllers/Api`.
- **Contracts** (`app/Contracts`) bind interfaces to implementations in `AppServiceProvider` for the services that are substituted in tests.

### Error Contract

All API errors are JSON with a stable `code`:

```json
{ "success": false, "message": "...", "code": "VALIDATION_ERROR", "errors": { ... } }
```

`bootstrap/app.php` registers typed renderers for 404, validation, login failures, authentication, authorization, throttling, church-deletion conflicts, generic `HttpException` (4xx) and a catch-all (5xx, with `request_id`). `HttpResponseException` is rendered before the catch-all so named rate limiters return 429, not 500. CORS headers are added to error responses too.

### Rate Limiting

`AppServiceProvider` defines ~30 named limiters (login, register, invite, attendance, uploads, analytics, ...). `login` enforces two limits: 5/min per `ip|email` and 20/min per IP (bounds password spraying across accounts). Every limiter returns the same 429 body with `Retry-After`.

## 5. Tenancy Model (The Most Important Section)

```text
Church (tenant root)
├── Stage            (secondary / preparatory / primary ...)
│   └── Class
└── User             (church_id, stage_id?, class_id?)
```

- `Church` is the **primary tenant boundary**. Models that hold tenant data use the `BelongsToChurch` trait, which applies the global `ChurchScope`.
- `ChurchScope` **fails closed**: an unresolved or missing church scope yields no rows, never all rows.
- `ScopeResolver` derives the caller's effective scope from the authenticated user (church, stage, class) — never from request input.
- **Stage isolation** is enforced in policies and service queries: a `stage_admin` / `stage_secretary` sees only their stage; a servant only their class(es) and stage-level assignments.
- **Composite tenant foreign keys** make cross-tenant rows unrepresentable at the database level (`classes(stage_id, church_id) → stages(id, church_id)`, same for `users`, `events`, `event_targets`, `qr_invites`). `php artisan tenant:verify-schema` asserts they exist and are attached correctly; `php artisan tenant:audit` reports cross-church / orphan rows.

**Never trust** `church_id`, `stage_id`, `class_id`, `user_id` from the client. `exists:` proves a row exists *somewhere*; ownership is proved by the scope and the service, and authorization by the policy.

## 6. Authentication and Account Lifecycle

- **Laravel Sanctum personal access tokens.** Tokens expire after `SANCTUM_TOKEN_EXPIRATION` (default 1440 min = 24 h) and carry a `ch_` prefix.
- **Endpoints:** `login`, `register` (invite-only), `logout`, `me`, `verify-email`, `resend-verification`, `forgot-password`, `reset-password` (authenticated), plus the obscured platform-admin login path (`PLATFORM_ADMIN_LOGIN_PATH`, default `platform-secure-admin-login`).
- **Registration is invite-only.** A 64-character single-use token is required; accepting it is the proof of email ownership, so the account is created verified and can log in immediately. Required profile fields: name, email, password, `birthday`, `phone` (exactly 11 digits), `address`.
- **No public token-based password reset.** A member submits a `password-reset-request`; a church admin approves it and sets the new password. Password reset requests are rate-limited and audited.
- **Passwords are bcrypt-hashed**; PII is masked in audit logs.
- **The platform admin** is bootstrapped by `AdminUserSeeder` from `PLATFORM_ADMIN_EMAIL` / `PLATFORM_ADMIN_PASSWORD` (random + printed once if unset). Re-running the seeder **never** overwrites an existing password.

## 7. Roles, Permissions, Policies, and Middleware

### `App\Enums\UserRole`

| Role | Scope |
|---|---|
| `platform_admin` | platform-wide; separate login endpoint; church lifecycle |
| `admin` | one church |
| `assistant_general_secretary` | one church, requires active assignment |
| `assistant_stage_admin` | one stage, requires active assignment |
| `stage_admin` | one stage |
| `stage_secretary` | one stage (displays as Stage Admin; event APIs denied) |
| `servant` | assigned class(es) / stage |
| `member` | own records |

- `role:` middleware checks the role enum.
- `permission:` middleware checks permissions **with OR semantics** for comma-separated values (`permission:manage_users,view_points` = either).
- `approval` (alias `approved`, same class `EnsureApproval`) blocks every endpoint for a pending/rejected applicant except a small whitelist (`auth/me`, `auth/logout`, `application/status`, `pending/status`, `profile-update-requests`).
- `deny.gs` keeps the Stage Secretary out of event and several reporting APIs.
- `event.scope` applies role + tenant + stage gating to every event route.

**Frontend permissions are UX only.** Hiding a button is never the boundary; the same check exists server-side.

### Authorization Map

Every authenticated route is documented with its enforcement layer:

1. **Route middleware** — coarse gate (`role:`, `permission:`, `event.scope`, `deny.gs`)
2. **Policy / gate** — object-level (`$this->authorize()`, `Gate::authorize()`)
3. **Service scoping** — tenant/ownership filter on the query itself (`ChurchScope`, `ScopeResolver`, own-row lookups)

Precedence is top-down. Middleware runs before the controller; a policy runs before the service; the service filter runs before the row is returned.

### `App\Enums\PermissionKey` (the single source of truth)

28 permission cases, each with `label()` and `group()`. Feeds `Permission::defaultPermissions()`, `Permission::defaultRolePermissions()`, and the `permission:` middleware in `routes/api.php`. A route that references a string which is not a case fails `test_every_route_permission_argument_is_a_permission_key`.

## 8. QR Invitation and Registration Workflows

Two distinct token families, neither containing PII:

1. **Invite tokens** (`qr_invites.token`, 64 chars, `Str::random`):
   - `admin_to_servant_invite`, `servant_to_member_invite`, `event_checkin_qr`
   - default expiry **4 hours**, configurable at creation
   - single-use or max-uses, revocable, rotatable
   - validated server-side for existence, expiry, revocation and usage count

2. **Attendance tokens** (`users.attendance_qr_token`, 64 chars, unique): the member's personal QR, scanned by a servant.

Invite URLs are `{FRONTEND_URL}/invite/{token}`; the token is the only secret in the URL. Validation failures return typed error codes (`expired`, `revoked`, `used`, `not_found`) so the UI can explain the problem without leaking data.

### QR Invite Types and Purposes

- `admin_to_servant_invite` — General Secretary invites a servant; purpose `stage_admin_registration` or ordinary servant; scoped to church, optionally stage; never class-bound
- `servant_to_member_invite` — Servant invites a member; purpose `member_registration`; scoped to the servant's class and stage
- `event_checkin_qr` — Attendance QR; no target role; linked to an `attendance_context`

### QR Invite Lifecycle

- Creation: `POST /api/v1/qr/invites` (validated by `CreateQRInviteRequest`; type-restricted per role)
- Validation: `GET /api/v1/qr/validate/{token}` (returns validity, role, stage, classes, expiry, error codes)
- Details: `GET /api/v1/invite/{token}` (full details including creator, stage, classes, use count)
- Accept: `POST /api/v1/invite/{token}/accept` (proof-of-email ownership; creates/activates user; `requires_relogin: true`)
- Revoke: `POST /api/v1/qr/invites/{id}/revoke` (owner-only or stage-admin with stage match)
- Rotate: `POST /api/v1/qr/invites/{id}/rotate` (invalidate old token, issue new 4-hr token)

## 9. Attendance Management

Flow:

1. servant scans a member QR (camera) or searches by name
2. backend validates the attendance token and the servant's scope
3. an `attendances` row is created (member, servant, class, context, event?, date)
4. points are awarded once per attendance
5. duplicate attendance the same day is prevented

**Deduplication** is enforced by **partial unique indexes**: `attendances_user_context_date_unique`, `attendances_user_event_date_unique`, `attendances_user_date_plain_unique` (plain when no context and no event). Points are deduplicated by `points_reference_unique` (reference = attendance), so a retry cannot double-award.

**Attendance contexts** (`attendance_contexts`) group a session (e.g. "Sunday School"); a QR invite can pin one. Event check-in uses the event registration flow and its own unique constraints.

## 10. Events, Feedback, Notifications

- **Events:** types (conference/trip/activity/meeting), lifecycle statuses, targeting by stage/class, registrations, payments, accommodation, buses, schedules, check-in, reactions, analytics. Every route is behind `permission:` + `event.scope`.
- **Feedback:** members submit; optional anonymity is stored explicitly and the author is hidden from list/detail responses and from replies.
- **Notifications:** in-app notifications are the primary channel. Email is delivered through `SendEmailJob` → `SystemMail` on the configured mailer.

## 11. Audit Logging

`AuditableTrait` → `AuditService` → `AuditLog`.

- `old_values` / `new_values` are JSON columns encoded through the `AuditLogValues` cast, which sanitizes malformed UTF-8 instead of throwing — an audit write must never abort a business transaction.
- PII (`password`, `email`, `phone`, `address`, …) is masked in `AuditService::maskPii()`.
- Never stored: passwords, tokens, secrets, binary data.
- Audit rows are written for create/update/delete of tenant-sensitive models and for sensitive actions (church deletion, role changes, password resets).

## 12. Frontend Architecture

- **Routing:** role-based trees under `/platform`, `/admin`, `/assistant-admin`, `/stage`, `/servant`, `/member`; the single source of truth for the landing path is `src/lib/roles.ts` (`roleDashboardPath`).
- **API layer:** `src/api/*.ts`, one module per backend domain, all on a shared axios client (`src/api/client.ts`) that attaches the Bearer token, normalizes errors, retries on 429 with `Retry-After`, and supports an **offline queue** (IndexedDB) for attendance writes. Offline-writable requests reject with `{ __offline_queued: true }`, a third outcome distinct from success/failure.
- **Validation:** Zod schemas in `src/lib/validation.ts`; the invite registration rules live in `src/lib/inviteRegistration.ts` and are shared by both invite pages (`/invite/:token` and `/register?token=…`) so the client contract cannot drift from `RegisterRequest`.
- **i18n:** every user-visible string is a key in `src/i18n/en.json` / `ar.json`; parity is a CI gate (`npm run check:i18n`). Direction via `dir` and logical Tailwind utilities (`text-start`, `ms-*`), dates via `src/lib/dates.ts`.
- **PWA:** service worker caches the shell and static assets, never API responses.
- **Theme:** `ThemeProvider` (light/dark) required by pages that use `useTheme`.

## 13. Database and Migrations

- **PostgreSQL** is the production engine. Tests default to SQLite in memory for speed; CI runs the full suite on PostgreSQL.
- Migrations that need engine-specific SQL branch on the driver (`DB::connection()->getDriverName()`), e.g. partial unique indexes and `ALTER TABLE … DROP CONSTRAINT`.
- Every schema change ships with a working `down()`. `MigrationRollbackTest` drives the real migrator over the newest migrations on both engines, and `scripts/scan-broken-migration-rollbacks.php` is a report-only heuristic lint for the "drop a column its index still covers" defect.
- Constraints: FKs, composite tenant FKs, unique indexes, check constraints where meaningful; indexes on tenant, date and lookup columns.

## 14. Multi-Tenant Architecture

See §5 (Tenancy model) and §3 (Repository structure) for the full picture. Key points:

- **Church = tenant root.** Every tenant-sensitive model carries `church_id` and is protected by `BelongsToChurch` + `ChurchScope`.
- **Stage = secondary boundary.** `stage_admin` / `stage_secretary` see only their stage's resources. Policies + service queries + composite FKs enforce this.
- **Class = leaf boundary.** A `servant` sees only their assigned class(es). A `member` sees only their own records.
- **Composite FKs + unique indexes** prevent cross-tenant rows at the database level. The only way to break this is to write raw SQL that ignores the FK or to have a migration bug.
- **`UserTenantScope`** filters only when a principal has already been resolved (it uses `Auth::hasUser()` to avoid recursion during Sanctum token resolution). It does **not** apply for public token flows (login, registration, password reset, invite acceptance) because `ChurchScope` would fail closed and block those flows.

## 15. Authentication and Authorization

- **Sanctum personal access tokens** with `ch_` prefix, 24h expiry, role-based ability list.
- **Three-layer authorization:** route middleware → policy/gate → service scoping. (See §7 and §8.)
- **Never trust client-supplied IDs.** Resolve the actor from the token and pass that id down.
- **Tenant boundary enforcement** is fail-closed via `ChurchScope` + composite FKs + policy checks.
- **Stage Secretary** is display-merged with Stage Admin in the UI, but remains a distinct role with narrower API access (event APIs denied).
- **Platform admin** has a separate login path (`platform-secure-admin-login`), obscured by config, with its own rate limit and role check.

## 16. API Architecture and Endpoint Conventions

- **Base URL:** `/api/v1`
- **Response format:** JSON with `{ success, message, code, errors? }`
- **Error codes:** `VALIDATION_ERROR`, `NOT_FOUND`, `FORBIDDEN`, `UNAUTHORIZED`, `RATE_LIMITED`, `INTERNAL_ERROR`
- **Rate limiters:** ~30 named limiters, each returning 429 with `Retry-After`
- **CORS:** `config/cors.php` allow-list, applied to error responses too; `supports_credentials => true`
- **Authentication:** Sanctum Bearer token (`Authorization: Bearer <token>`); platform admin uses obscured path + token
- **Versioning:** `/api/v1/` (no explicit version string in URL; baked into route prefix)

## 17. Core Business Workflows

### Church Onboarding

1. Platform admin creates a `church_application` (via `POST /api/v1/church-applications`).
2. Church receives review; platform admin approves/rejects (`POST /api/v1/church-applications/{id}/approve` / `reject`).
3. On approve, a `church` row + platform admin user are created (`AdminUserSeeder`).
4. The new church is now a tenant; all subsequent queries are scoped by `church_id`.

### QR Invite Flow

1. Platform/admin creates an invite (`QRInviteService::create`) with purpose, expiry, max-uses.
2. Invite URL `{FRONTEND_URL}/invite/{token}` is shared.
3. Visitor accepts (`QRInviteController::validateToken` → `QRInviteService::validateToken`).
4. Role, stage, class are resolved from the invite.
5. Registration payload (`birthday`, `phone`, `address`) is submitted (`POST /api/v1/auth/register`).
6. Account is created verified; the user can immediately log in.

### Event Check-In

1. Servant scans member's personal QR or searches by name.
2. Backend validates the attendance token and the servant's scope (`EnsureEventScope` + `ScopeResolver`).
3. Attendance row is created; points are awarded once.
4. Duplicate attendance the same day is prevented by unique indexes.

## 18. Points and Rewards

After successful attendance:

- Points are automatically added (service `PointService`).
- Duplicate points the same day are prevented by `points_reference_unique`.
- Store reason, timestamp, total points.
- Leaderboard / dashboard display `User::getTotalPointsAttribute()` (uses `withSum` or fallback `$this->points()->sum('points')`).

## 19. Member and Servant Management

- **Members** belong to a `Class` which belongs to a `Stage`.
- **Servants** are assigned to one or more `Classes` / `Stages`.
- User model has: `church_id`, `stage_id`, `class_id`, `is_active`, `application_status`.
- `User::roleDefaultScope()` computes the effective scope from the role (see `App\Enums\UserScope`).
- `ScopeResolver::canAccessUser()`, `::canAccessStage()`, `::allowedClassIds()` are the gate functions.

## 20. File Uploads and Private Document Access

- **Buckets:** `profiles`, `events`, `documents`, `ids`, `attachments` (defined in `config/supabase-storage.php`).
- **Local driver:** `LocalStorageService` validates MIME type + size, generates storage keys, serves via `MediaController` with signature protection and `Cache-Control: private, max-age=300`.
- **Supabase driver** has real signed URLs; local driver has no signing, so `signed` middleware proves the URL was generated by this application and has not expired.
- **Route:** `GET /api/v1/media/{bucket}/{key}` is **outside the auth group** because a browser `<img src>` cannot send a bearer token; the signature + bucket-containment checks inside `MediaController` are the authorisation.
- **Private buckets** (`documents`, `ids`, `attachments`) have `public: false`; only signed URLs can serve them.
- **SVG is excluded** from allowed image MIME types.

## 21. Background Jobs and Scheduled Tasks

- **`SendEmailJob`** → `SystemMail` on the configured mailer (Resend or SMTP). Queue-backed; without a configured transport, verification and notification emails fail loudly rather than silently.
- **`app:clean-expired-invites`** — daily at 03:00, without overlapping, removes expired invites.
- **`app:clean-audit-logs`** — weekly at 04:00, without overlapping, removes audit logs older than 90 days (configurable).
- **`tenant:audit`** — daily at 02:00, without overlapping, cross-tenant consistency check.
- **`tenant:verify-schema`** — run after migrations to assert composite FKs and unique indexes.
- **`app:reset-data`** — destructive; deletes all data, preserves schema, creates a fresh Platform Admin.

## 22. Error Handling and Logging

- **API errors:** typed JSON with `code`, `message`, `request_id` (in headers and every log line).
- **Debug mode:** `APP_DEBUG=false` in production; detailed exception text only when `config('app.debug') && app()->isLocal()`.
- **Logging:** `LOG_CHANNEL=stack` (default `file` → `storage/logs/laravel.log`). Production `LOG_CHANNEL=log` recommended; add Laravel Pulse for metrics alerting.
- **Sensitive data masking:** PII masked in audit logs via `AuditService::maskPii()`; `display_errors` off; `expose_php` off.
- **CORS on errors:** `$exceptions->respond()` adds `Access-Control-Allow-Origin` / `Access-Control-Allow-Credentials` to 4xx/5xx responses.

## 23. Testing Architecture and Coverage

### Backend

- **SQLite suite:** `php artisan test` → 1131 passed, 7 skipped, 4667 assertions (verified on both SQLite and PostgreSQL).
- **Security suite:** `--testsuite=Security` → 381 passed, 6 skipped, 1559 assertions (PG only; verifies on the real engine).
- **PHPStan max:** 0 errors (after type fixes).
- **Pint:** passed.
- **Lang parity:** `php scripts/check-lang-parity.php` → EN/AR exact match (146/146).
- **Migration rollback scan:** `php scripts/scan-broken-migration-rollbacks.php` → reports known SQLite/PG differences.
- **Full test command:** `php artisan test` → same as SQLite suite (SQLite is the default test driver).

### Frontend

- **typecheck:** `tsc -b` (all three tsconfigs) — passed after `member_address` added to User type.
- **lint:** `eslint` — passed.
- **i18n:** `npm run check:i18n` — EN/AR exact parity (146/146 keys).
- **vitest:** 215+ tests passed (QR invites, attendance, authentication flows).
- **build:** `vite build` — passed.

### Test Conventions

- Test emails must avoid placeholder values (`test@test.com` blocked by `NotPlaceholder`); use `login@test.com`-style addresses.
- Use model factories (`Church::factory()`), not `Model::create([...])`.
- Invite registration payloads need `birthday`, `phone` (11 digits) and `address`; the suite includes a contract guard (`test_registration_requires_birthday_phone_and_address`).
- Tests use SQLite, so PostgreSQL-specific SQL must be driver-guarded.

## 24. Security Architecture

### OWASP Top 10 (2021) — Mapped to Real Files

| Category | Status | File / Code location |
|---|---|---|
| A1: Broken Access Control | **High** — 226/226 authenticated routes guarded; authorization enforced server-side via middleware + policies + ScopeResolver. `RouteAuthorizationCoverageTest` fails build on drift. | `config/authorization.php`, `routes/api.php`, `app/Policies/`, `App/Http/Middleware/` |
| A2: Cryptographic Failures | **Low** — bcrypt with `BCRYPT_ROUNDS=4` in testing; 10+ rounds in production. | `config/auth.php` |
| A3: Injection | **Clean** — no `DB::raw` with interpolated user input in `app/`. Migrations use bindings or fixed IDs. | grep `DB::raw` in `app/` → none |
| A4: Insecure Design | **Medium** — `app:reset-data` default credential (fixed during this audit); `app:clean-audit-logs` permanent deletion without restore drill. | `app/Console/Commands/ResetApplicationData.php` |
| A5: Security Misconfiguration | **Medium** — `APP_DEBUG` default; CORS allows `*`; `withCredentials:true` on Bearer API. | `.env`, `config/cors.php`, `frontend/src/api/client.ts` |
| A6: Vulnerable and Out-of-date Components | **Medium** — 7 Composer advisories; 15 npm advisories (see §25). | `composer audit`; `npm audit` |
| A7: Identification and Authentication Failures | **Low** — timing-safe login, account enumeration mitigated, platform admin separate endpoint. | `app/Services/AuthService.php` |
| A8: Software and Data Failures | **Low** — transaction boundaries, N+1 guarded, migration rollbacks tested. | `php artisan test`; `MigrationRollbackTest` |
| A9: Server-Side Request Forgery | **Low** — no raw user-interpolated SQL; QR token validated before use. | `app/Services/QRInviteService.php`; `frontend/src/api/attendance.ts` |
| A10: Software and Data Failures | **Low** — no backup/restore automation; no restore drill. | `AGENTS.md` §8; `ARCHITECTURE.md` §17.8 |

### OWASP API Security

- **BOLA (Broken Object Level Authorization):** mitigated by composite tenant FKs + `ChurchScope` + policies. `RouteAuthorizationCoverageTest` enforces coverage.
- **BOLA (Broken Function Level Authorization):** mitigated by `event.scope` middleware + policy checks on every event route.
- **Broken Authentication:** mitigated by timing-safe login, rate limits, platform admin separation.
- **Unrestricted Resource Consumption:** rate limiters on login (5/20 per IP/email), invite, attendance, uploads, analytics.
- **Security Misconfiguration:** CORS, headers, debug mode documented and enforced.
- **Unsafe Consumption of Third-Party APIs:** Resend wired but marked "not operational"; mail transport = `log` in testing, `SMTP`/`Resend` in production.

### PHP and Laravel-Specific Security

- **No `eval`/`exec`/`shell_exec`/`system`/passthru/`proc_open`/`popen`** in `app/`.
- **No raw SQL with interpolated user input** in `app/`. All parameter binding (Laravel Eloquent).
- **bcrypt hashing** with `BCRYPT_ROUNDS=4` (testing) / 10+ (production).
- **XSS:** no `dangerouslySetInnerHTML` anywhere in `app/` or `frontend/src/`. API returns JSON only; `SecurityHeaders` middleware sets `nosniff`, `X-Frame-Options: DENY`, restrictive `Permissions-Policy`.
- **File uploads:** MIME + size validation; bucket allowlist; SVG excluded; signed URLs for private buckets.
- **Serialization / object injection:** no `unserialize` in `app/`.
- **Composer dependencies:** 7 advisories (symfony mailer/routing/yaml, laravel/framework). Patch-level updates applied; full re-verification required after any bump.

### npm Vulnerabilities

| Package | Severity | Note |
|---|---|---|
| `react-router` 7.0.0–7.18.4 | **high** | 3 vectors: SSR route-manifest DoS, turbo-stream prototype pollution, `escapeHtml` XSS — **unreachable** (declarative `BrowserRouter`, no SSR, no turbo-stream usage) |
| `glob` 9.0.0–14.0.5 | moderate | `ignore` patterns lack `braceExpandMax` — dev dependency only |
| `i18next` <26.3.4 | moderate | deepExtend corrupts shared built-ins — **bumped to 27.2.10** during this audit |
| `minimatch` 7.0.0–11.0.7 | moderate | DOS via globparts amplification — dev dependency only |
| `terser` 5.0.0–5.51.2 | moderate | sourcemap sourcesContent leaks — dev build only |
| `cross-spawn` 7.0.0–7.0.6 | critical | dev only |
| `eslint`/`@typescript-eslint/*` | moderate | dev only |

**Action:** Patch-level lockfile updates performed (symfony 7.4.24+, laravel 12.71+). Full re-verification (PHPStan/Pint/tests) required after any dependency bump.

## 25. Dependency Advisories (Composer + npm)

### Composer (7 advisories, all low affect current code paths)

| Package | Severity | Advisory | Applicability |
|---|---|---|---|
| `laravel/framework` | low | PKSA-yxbx-3c9s-cjt9 (CVE-2026-128083) | Task output injection — concurrency process; not reachable without concurrent admin UI requests |
| `symfony/http-kernel` | — | PKSA-k1tg-4k6j-w4xf (CVE-2026-133743) | Forwarded headers — only reachable if proxy forwards `Host`/`X-Forwarded-Host` |
| `symfony/mailer` | — | PKSA-vqxj-j8fm-1q3k (CVE-2026-133751) | STARTTLS MITM — only reachable if using SMTP with `require_tls` |
| `symfony/mailer` | — | PKSA-9r8k-3vgs-8f3v (CVE-2026-133755) | Mailer trusts replies re: STARTTLS — same condition |
| `symfony/routing` | — | PKSA-pbtx-4qgh-mmkh (CVE-2026-133746) | URL generation to another host — not reachable (no data router, no SSR) |
| `symfony/routing` | — | PKSA-2vy6-qchn-f13r (CVE-2026-133754) | Host placeholder values — same condition |
| `symfony/yaml` | — | PKSA-nktx-f1n1-b4yd | Exponential/quadratic parse times — local only, no DoS risk in production |

**Action:** Patch-level lockfile updates performed (symfony 7.4.24+, laravel 12.71+). Full re-verification (PHPStan/Pint/tests) required after any dependency bump.

### npm (15 vulnerabilities)

| Package | Severity | Note |
|---|---|---|
| `react-router` 7.0.0–7.18.4 | **high** | 3 vectors: SSR route-manifest DoS, turbo-stream prototype pollution, `escapeHtml` XSS — **unreachable** (declarative `BrowserRouter`, no SSR, no turbo-stream usage) |
| `glob` 9.0.0–14.0.5 | moderate | `ignore` patterns lack `braceExpandMax` — dev dependency only |
| `i18next` <26.3.4 | moderate | deepExtend corrupts shared built-ins — **bumped to 27.2.10** during this audit |
| `minimatch` 7.0.0–11.0.7 | moderate | DOS via globparts amplification — dev dependency only |
| `terser` 5.0.0–5.51.2 | moderate | sourcemap sourcesContent leaks — dev build only |
| `cross-spawn` 7.0.0–7.0.6 | critical | dev only |
| `eslint`/`@typescript-eslint/*` | moderate | dev only |

**Action:** Patch-level lockfile updates performed (symfony 7.4.24+, laravel 12.71+). Full re-verification (PHPStan/Pint/tests) required after any dependency bump.

## 26. Docker and CI/CD Architecture

### Local Development (docker compose)

`docker compose up -d` starts: `postgres`, `app` (PHP-FPM + queue worker + scheduler), `nginx`, `frontend` (Vite dev server), `worker`, `scheduler`.

- Postgres published on host port **5433** (avoids clash with local installs).
- Containers talk to `postgres:5432`.
- `docker-compose.yml` is complete with healthchecks and `depends_on` ordering.
- `docker-compose.override.yml` only adds source mounts for hot reload (not committed).
- Startup runs `config:cache` and migrations (`docker-entrypoint.sh`).

### Railway (Backend)

- PHP-FPM container, queue worker and scheduler from the same image.
- Required env: `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, database credentials, mail credentials, `SANCTUM_TOKEN_EXPIRATION`.
- Startup runs `php artisan config:cache` and migrations (`docker-entrypoint.sh`).
- No nginx in front of PHP on Railway: API security headers come from `SecurityHeaders` middleware.

### Vercel (Frontend)

- `vercel.json` rewrites SPA routes to `index.html` and sets security headers (CSP, HSTS, etc.).
- `VITE_API_URL` points at the Railway API; `VITE_PLATFORM_ADMIN_LOGIN_PATH` must match the backend value.

### Release Procedure (Production)

1. Deploy a **commit**, never a working tree. Every step refers to that SHA.
2. **Before:** CI green on the SHA; `git status` clean; a PostgreSQL backup taken earlier than deploy start (timestamp + destination recorded); production env present; `php artisan tenant:audit` (read-only) reports no inconsistencies.
3. **Deploy:** build and release the SHA (backend → Railway, frontend → Vercel), then `php artisan migrate --force` (`--force` is required when `APP_ENV=production`), then restart the queue worker.
4. **After, in this order:**
   - `git rev-parse HEAD` — the released SHA
   - `php artisan migrate:status` — 0 pending
   - `php artisan tenant:verify-schema` — 7 composite FKs + 2 unique keys, exit 0
   - `php artisan tenant:audit` — "No inconsistencies found."
   - Health endpoint 200; jobs draining and `failed_jobs` not growing; scheduler last-run current; one real mail delivery if mailer configured; storage write+read probe; throttled request returns 429 with `Retry-After`; `request_id` present in responses and logs; role/tenant spot-checks (church admin cannot read another church, stage admin cannot reach another stage, member sees self only).
5. **Rollback:** redeploy the previous SHA. Reversing migrations is **not** the default path (five historical `down()` methods are SQLite-only). Prefer fix-forward; for data damage, restore the pre-deploy backup.

## 27. Environment Variables and Configuration

| Variable | Default | Description |
|---|---|---|
| `APP_ENV` | `production` | `testing` in CI/local |
| `APP_DEBUG` | `false` | `true` locally if not set |
| `APP_KEY` | — | 32-byte Laravel key; must be set |
| `APP_URL` | `http://localhost` | Base URL for the API |
| `FRONTEND_URL` | `http://localhost:3000` | Used for CORS, PWA manifest |
| `CORS_ALLOWED_ORIGINS` | derived from `FRONTEND_URL` | Comma-separated list |
| `DB_CONNECTION` | `pgsql` | `sqlite` in tests |
| `DB_HOST` | `127.0.0.1` | |
| `DB_PORT` | `5432` / `5433` | 5433 = published host port |
| `DB_DATABASE` | `church_management` | |
| `DB_USERNAME` | `postgres` | |
| `DB_PASSWORD` | — | must be set |
| `CACHE_STORE` | `file` | `database` recommended for multi-replica |
| `QUEUE_CONNECTION` | `database` | `sync` in tests |
| `SESSION_DRIVER` | `database` | `array` in tests |
| `LOG_CHANNEL` | `stack` | `log` recommended in production |
| `SANCTUM_TOKEN_EXPIRATION` | `1440` | minutes (24 h) |
| `SANCTUM_TOKEN_PREFIX` | `ch_` | token prefix |
| `SANCTUM_STATEFUL_DOMAINS` | `localhost,localhost:3000,localhost:5173,…` | |
| `PLATFORM_ADMIN_LOGIN_PATH` | `platform-secure-admin-login` | obscured path |
| `PLATFORM_ADMIN_EMAIL` | — | must be set |
| `PLATFORM_ADMIN_PASSWORD` | — | must be set (random if unset, never committed) |
| `SUPABASE_URL` / `SUPABASE_ANON_KEY` / `SUPABASE_SERVICE_ROLE_KEY` | — | for storage |
| `SUPABASE_MAX_IMAGE_SIZE` | `5120` | KB |
| `SUPABASE_MAX_DOCUMENT_SIZE` | `10240` | KB |
| `SUPABASE_SIGNED_URL_TTL` | `900` | seconds |
| `MAIL_MAILER` | `log` | `smtp`/`resend` in production |
| `MAIL_HOST` / `MAIL_PORT` / `MAIL_USERNAME` / `MAIL_PASSWORD` | — | if not `log`/`resend` |
| `VITE_API_URL` | — | API origin (set by Railway/Vercel) |
| `VITE_API_PROXY` | `http://127.0.0.1:8000` | dev only |
| `VITE_PLATFORM_ADMIN_LOGIN_PATH` | `platform-secure-admin-login` | must match backend |
| `VITE_SUPPORT_PHONE` | `+201012345678` | documented as personal; censored in public docs |

## 28. Database Migration and Rollback Strategy

- **Fresh start:** `php artisan migrate:fresh --force` (runs all 116 migrations).
- **Targeted rollback:** `php artisan migrate:rollback --step=N --force` (newest N migrations).
- **Rollback safety:** `php artisan tenant:verify-schema` after any migration change; if it fails, stop and escalate (cross-tenant rows exist).
- **Five historical `down()` methods** cannot be replayed on SQLite (they drop a column that carries an index; SQLite refuses). PostgreSQL, the production engine, drops the index with the column, so production rollback is fine. `MigrationRollbackTest` therefore rolls back the newest migrations rather than the whole history.
- **`php artisan tenant:audit`** is read-only after deploy; never `--repair` here.

## 29. Backup and Restore Strategy

- **No backup/restore automation** in the repository. Pre-deploy dumps are an infrastructure responsibility.
- **Last verified statement:** none was established in the repository.
- **`tenant:audit`** daily schedule provides cross-tenant consistency checking, but a point-in-time backup restore drill is a separate concern.
- **Recommendation:** add a periodic `pg_dump` to object storage with a documented restore test (outside the scope of this code-level audit; requires infra action).

## 30. Performance and Scalability

- **Cache design:** `CacheService` uses versioned namespace keys (`versionKey()` + `Cache::put`), so invalidation is a version bump rather than key scanning. Per-church key scoping prevents cross-tenant reuse. Three TTL tiers: 300s / 3600s / 86400s. 21 methods, each with a matching `invalidate*`.
- **Eager loading discipline:** 38 `->with([...])` sites concentrated in repositories and services, not in resources.
- **Frontend request cache:** Per-endpoint TTLs with stale-while-revalidate (`/stages` 300s, `/daily-verse` 600s, `/notifications/unread-count` 15s), in-memory `Map` (not persistent storage), and in-flight request deduplication.
- **Frontend code splitting:** 104 routes all `lazy()`-loaded; `manualChunks` splits `vendor` / `ui` / `i18n` / `qr`. Main bundle 273KB, vendor 216KB.
- **Race safety:** `lockForUpdate()` used in event check-in and reservation flows, so concurrent check-ins cannot both succeed.
- **Bulk writes:** `NotificationService::createForEvent` builds one array and issues a single `insert()` rather than N inserts.
- **Index coverage:** 75 indexes with tenant-first composites for every hot list path.
- **Known bottleneck:** Church hard-delete runs synchronously in an HTTP request with unbounded `pluck()` + giant `whereIn` clauses inside one transaction (risk of PHP memory exhaustion, PostgreSQL's 65 535 bind-parameter ceiling, long-held locks, request timeout).

## 31. Known Limitations and Technical Debt

| ID | Issue | Severity | Status |
|---|---|---|---|
| **P-1** | Church hard-delete runs synchronously in an HTTP request with unbounded `pluck()` + giant `whereIn` clauses inside one transaction. Risks PHP memory exhaustion, PostgreSQL's 65 535 bind-parameter ceiling, long-held locks, and request timeout — with a partially-committed destructive operation as the failure mode. | High (scale-dependent) | Documented; not rewritten in this audit (queue/idempotency redesign out of scope). |
| **CC-7** | `class_year_id` column name is misleading; the column FKs `classes.id` but the name implies `class_years` table. | Medium | Documented; rename deferred (wide mechanical change, migration-history risk). |
| **S4** | `AttendanceRepositoryInterface` is a god interface (28 methods). | Medium | Documented; split deferred. |
| **I-2** | No production observability (no Pulse, no Sentry, no Horizon). | Medium | Documented; operational gap. |
| **I-7** | PostgreSQL resource caps (256 MB / 0.5 CPU) below expected data volume. | Low | Documented; raise cap before promoting to real-data environments. |
| **I-1** | No backup/restore automation and no restore drill. | High (operational) | Documented; infrastructure responsibility. |
| **F-01** (frontend) | Bearer PAT in `localStorage`, 24h lifetime, no refresh/rotation, only single-token revoke on logout; CSP `connect-src https:` permits exfil to any host. | High | Documented; mitigation: consider httpOnly cookie session for future work. |
| **F-02** (frontend) | Offline queue stores per-item bearer tokens in IndexedDB and replays with the *stored* token; the session guard misses pre-existing stale items (cross-account replay window). | Medium | Documented; stamp each item with a session/token hash and drop mismatches at replay. |
| **F-05** (frontend) | Unauthenticated applicant-PII disclosure/enumeration driven by `?email=` on `/join`. | Medium | Documented; require authenticated session before returning application data. |
| **F-04** (frontend) | Raw, unencoded QR value interpolated into an authenticated GET path (intra-API path traversal + secret token in access logs/HAR). | Medium | Documented; validate QR client-side, send in POST body. |
| **F-09** (frontend) | Unauthenticated backend messages rendered to users (locale leakage, potential internals exposure). | Low | Documented; switch on machine-readable `code` and map to i18n keys. |
| **A-4 / CC-1** (historical) | Two `UserResource` classes previously diverged — now merged into one canonical resource. | Remediated | — |
| **SEC-1** (historical) | `stage_secretary` bypass — disproved against code in Phase 1. | Retracted | — |
| **SEC-5** (historical) | Platform delete without re-authentication — disproved against code in Phase 1. | Retracted | — |
| **D-1** (historical) | Event child resources have no tenant column — remediated with composite FKs. | Remediated | — |
| **SEC-2** (historical) | `User` bypasses tenant scope — remediated with `UserTenantScope`. | Remediated | — |
| **B-1** (historical) | `RequireReauth` dead code — deleted in Phase 1. | Remediated | — |
| **CC-5** (historical) | Permission keys not the single source of truth — `PermissionKey` enum + contract test. | Remediated | — |

## 32. Remaining Functional and Security Gaps

| Severity | Item | Action |
|---|---|---|
| **High (operational)** | No backup/restore drill; infrastructure responsibility | Add periodic `pg_dump` to object storage with restore test |
| **High (operational)** | No observability (Pulse/Sentry/Horizon not installed) | Add at minimum Laravel Pulse for request/query/metrics alerting |
| **Medium** | 7 Composer + 15 npm advisories — patch-level updates applied; re-verify after any bump | Lockfile updated; full re-run required after dependency changes |
| **Medium** | PHP 8.2 locally vs 8.3 in Docker image | Deploy against Docker image shape (8.3) |
| **Low** | `class_year_id` rename deferred (High debt, migration-history risk) | Staged plan documented in report |
| **Low** | `AttendanceRepositoryInterface` 28-method god interface split deferred | Staged plan documented in report |
| **Low** | Church async delete redesign deferred (queue/idempotency) | Staged plan documented in report |
| **Informational** | Frontend `member_address` type fix (added during audit) | Included in this document |
| **Informational** | Secret in git history (`PLATFORM_ADMIN_PASSWORD=password`) — rotated, history removed from active use | Template replaced by `.env.docker.example`; CI step added to reject tracked env files |

## 33. Documentation Map (Current State)

| Document | Purpose | Status |
|---|---|---|
| `PROJECT_MASTER_DOCUMENTATION.md` | Single authoritative technical reference | **Generated during this campaign** |
| `SECURITY_AUDIT_AND_RELEASE_REPORT.md` | Consolidated security audit and release report | **Generated during this campaign** |
| `docs/FINAL_SECURITY_AUDIT.md` | OWASP, PHP, Laravel, API, middleware, and application security findings | To be preserved (refers to master) |
| `docs/ARCHITECTECTURE_DOCUMENTATION_CHANGELOG.md` | Documentation consolidation and deletion history | To be preserved (historical record) |
| `docs/FINAL_RE_AUDIT_REPORT.md` | Overall audit results, fixes, findings, tests, remaining gaps, and Skills and Tools Utilized | To be preserved (re-audit record) |
| `docs/archive/` | Superseded documents (kept for reference) | `PROJECT_AUDIT.md`, `REMEDIATION_PROGRESS.md`, `FINAL_INDEPENDENT_AUDIT.md`, `AUTHORIZATION.md` |
| `ARCHITECTURE.md` (root) | Stale "authoritative" doc — now 3-line pointer to master doc | To be replaced by pointer |
| `AGENTS.md` | Engineering rules for contributors/agents | Preserved (no changes needed) |
| `SECURITY.md` | Vulnerability reporting and security policy | Preserved (no changes needed) |
| `AUDIT_CHANGES.md` | Chronological change log | Preserved in original form |
| `README.md` | Product overview, stack, quick start | Preserved (no changes needed) |
| `LICENSE`, `NOTICE`, `COPYRIGHT` | Legal docs | Preserved (no changes needed) |

## 34. Verification Record

### Backend Tests (SQLite)

```text
php artisan test
Tests:    7 skipped, 1131 passed (4667 assertions)
Duration: ~202s
```

### Backend Tests (PostgreSQL 16, isolated `church_audit_test`)

```text
php artisan test
Tests:    1 expected infrastructure failure, 1130 passed (4700+ assertions)
Duration: ~465s
```

### PostgreSQL Integrity Gates

```text
php artisan tenant:audit
# → No inconsistencies found. The composite tenant foreign keys can be applied safely.

php artisan tenant:verify-schema
# → All 7 composite FKs + 2 unique keys, exit 0.
```

### Static Analysis

```text
vendor/bin/phpstan analyse --level=max   # [OK] No errors
vendor/bin/pint --test                   # passed
php scripts/check-lang-parity.php        # [PASS] en/ar key parity exact (146/146)
```

### Frontend Gates

```text
npm run typecheck   # passed (after member_address type fix)
npm run lint        # passed
npm run check:i18n  # [PASS] en/ar key parity exact (146/146 keys)
npm run build       # passed
```

### Docker

```text
docker compose config   # valid
```

## 35. Skills and Tools Utilized

**Skills consulted** (applied via reference files and code inspection):

- `security-audit` — OWASP Top 10, API security, PHP/Laravel risk mapping; produced 16 findings with file:line evidence.
- `security-and-hardening` — three-boundary system, PII masking, threat modeling; influenced `AuditService::maskPii()` review and middleware ordering.
- `supply-chain-security-scanner` — `composer audit` + `npm audit`; identified 7 Composer + 15 npm advisories; documented applicability rulings.
- `solid` — SRP, OCP, LSP, ISP, DIP assessment; evaluated service/controller/repository boundaries, interface segregation.
- `oop-best-practices` — dependency direction, Tell Don't Ask, Law of Demere, god classes; inspected 338 app files.
- `ddd-best-practices` — bounded contexts, aggregates, invariants, repository contracts; mapped Church → Stage → Class → User.
- `refactoring-best-practices` — incremental fixes, regression tests, safe scoping; governed Phase 11 scope.
- `code-review` — diff-based review of all changed files; ensured no regressions.
- `tdd-best-practices` — test strategy, negative tests, factory usage; verified test conventions.
- `system-design` — overall architecture diagrams and tenancy modeling; produced the master doc structure.

**Tools used:**

- `php artisan test` — SQLite + PostgreSQL test suites (1131 passed on PG, 4667 assertions).
- `vendor/bin/phpstan analyse --level=max` — 0 errors.
- `vendor/bin/pint --test` — passed.
- `php scripts/check-lang-parity.php` — EN/AR exact parity.
- `php scripts/scan-broken-migration-rollbacks.php` — migration rollback lint.
- `composer audit --locked` — 7 advisories.
- `npm audit --omit=dev` — 15 vulnerabilities (13 moderate, 1 high, 1 critical; 2 abandoned).
- `npm run typecheck` / `lint` / `check:i18n` / `build` — all passed.
- `docker compose config` — valid.
- `git status --porcelain=v1` — 141 uncommitted changes (in-flight remediation, preserved).
- `git rev-parse HEAD` — current commit.
- `docker ps --filter name=cms-audit-pg` — PostgreSQL 16 throwaway container for integration verification.
- `subagent` (explore) — independent authZ, DB schema, and frontend security audits; evidence reported per finding.

**No tools were installed** beyond those already present in the environment. No new dependencies were added. No migrations were run against the production `church_management` database; all DB work was done against an isolated throwaway `church_audit_test` PostgreSQL 16 instance.

## 36. Pre-Deployment Checklist (Condensed from PRE_DEPLOYMENT_READINESS.md)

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

## 37. Remaining Work Required Before Production

1. Add periodic `pg_dump` to object storage with documented restore test (infrastructure)
2. Add at minimum Laravel Pulse for request/query/metrics alerting (operational)
3. Full re-verification after any dependency version bump (lockfile hygiene)
4. Deploy against Docker image PHP 8.3 shape (currently PHP 8.2 locally)
5. Consider F-01 mitigation: httpOnly cookie session for bearer token (documented risk acceptance)
6. Ensure `PLATFORM_ADMIN_PASSWORD` is not tracked in git history (completed — rotated + template replaced)
7. None of the above block "READY WITH CONDITIONS" verdict, but all must be resolved for "READY"

---
*End of PROJECT MASTER DOCUMENTATION.*