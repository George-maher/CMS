# Architecture — Church Management System

**⚠️ This document is stale. The single authoritative technical reference is
`docs/MASTER_PROJECT_DOCUMENTATION.md`, generated during the 2026-12-02 re-audit.**

For the current architecture, security model, tenancy, API conventions,
and all operational details, refer to the master doc above. This file is
preserved for historical reference only; do not make decisions based on it.

A multi-tenant church management platform:

- church onboarding by application + platform approval
- organisational structure: **Church → Stage → Class → User**
- QR-based attendance with points, contexts and events
- role-scoped dashboards (platform, church, assistant, stage, servant, member)
- events (conference, trip, activity, meeting) with registration, payments,
  accommodation, buses, schedules and check-in
- feedback with optional anonymity, notifications, daily verses, spiritual records
- English/Arabic UI with RTL support

It is **proprietary software**. See `LICENSE`, `NOTICE`, `COPYRIGHT`.

---

## 2. Runtime topology

```
Browser (React SPA, Vercel)
   │  HTTPS, Bearer token
   ▼
Laravel 12 API (Railway, PHP-FPM + queue worker + scheduler)
   │
   ├─ PostgreSQL (primary datastore)
   ├─ Supabase Storage (avatars, documents, event images)
   └─ Laravel Mail transport (Resend or SMTP, queue-backed)
```

Local development uses `docker compose` (see §13). Nginx serves the SPA bundle
and can reverse-proxy `/api`; in production the SPA is on Vercel and the API is
on Railway, so **CORS and API security headers are enforced by the application,
not only by nginx**.

### Versions (from the lockfiles, not assumptions)

| Layer | Version |
|---|---|
| PHP | 8.2+ (CI uses 8.3) |
| Laravel | 12.x (`laravel/framework ^12.0`, installed 12.69.3) |
| Database | PostgreSQL 15 (Docker image) — validated locally on **PostgreSQL 18.4** |
| Test database | SQLite in-memory (default), PostgreSQL in CI |
| React | 19.2 |
| TypeScript / Vite | TS 5.x / Vite 8 |
| Tailwind CSS | 4.1 |
| React Router | 7 |
| i18next | 24 / react-i18next 15 |
| Validation (FE) | Zod 4 |
| HTTP (FE) | axios 1.7 |
| Tests (FE) | Vitest 5 + Testing Library |

---

## 3. Repository layout

```
backend/                     Laravel API
├── app/
│   ├── Http/Controllers/Api/  thin controllers
│   ├── Http/Requests/         validation + normalization
│   ├── Http/Middleware/       auth, role, permission, tenant, approval, headers
│   ├── Http/Resources/        response shaping
│   ├── Services/              business rules (AuthService, QRInviteService, …)
│   ├── Repositories/          query encapsulation where it earns its keep
│   ├── Models/                Eloquent + scopes/ + Concerns/
│   ├── Policies/              record-level authorization
│   ├── Enums/                 roles, statuses, types
│   ├── Contracts/             service interfaces
│   ├── Traits/                AuditableTrait, BelongsToChurch
│   ├── Casts/                 AuditLogValues
│   ├── Jobs/                  SendEmailJob
│   ├── Notifications/
│   ├── Console/Commands/      tenant:audit, tenant:verify-schema, maintenance
│   └── Modules/User/          module-scoped controller/requests for the user domain
├── database/migrations/       115 migrations, PostgreSQL-first
├── routes/api.php             226 route declarations, all under /api/v1
└── tests/                     Unit, Feature, Security suites

frontend/                    React SPA
├── src/api/                 one module per backend domain (axios)
├── src/pages/               dashboards + auth + public pages
├── src/components/          shared UI
├── src/lib/                 roles, dates, validation, invite rules, offline queue
├── src/hooks/               auth, theme, role access, permissions
├── src/i18n/                en.json / ar.json (key parity enforced)
└── src/test/                component/integration tests

docker/                      nginx + postgres images
docker-compose.yml           complete local stack (db, app, nginx, frontend, worker, scheduler)
```

---

## 4. Backend architecture

Request flow:

```
Route → middleware chain → FormRequest → Controller → Service → Repository/Model
      → API Resource / JsonResponse
```

Rules that the code actually follows:

- **Controllers stay thin.** Business rules live in `app/Services`; controllers
  validate (via Form Requests), authorize, call a service, and shape a response.
- **Services own transactions.** Multi-row writes (registration + invite
  consumption, church deletion, event registration) run in `DB::transaction`.
- **Enums replace string literals** for roles, statuses and types
  (`app/Enums/*`), cast on the models.
- **Policies** answer "may this actor act on this record"; **middleware**
  answers "may this actor reach this route at all".
- **Module boundary:** the user domain is being extracted into
  `app/Modules/User` (controller + requests). New user-domain code belongs
  there; the rest of the app still uses `app/Http/Controllers/Api`.
- **Contracts** (`app/Contracts`) bind interfaces to implementations in
  `AppServiceProvider` for the services that are substituted in tests.

### Error contract

All API errors are JSON with a stable `code`:

```json
{ "success": false, "message": "…", "code": "VALIDATION_ERROR", "errors": { … } }
```

`bootstrap/app.php` registers typed renderers for 404, validation, login
failures, authentication, authorization, throttling, church-deletion conflicts,
generic `HttpException` (4xx) and a catch-all (5xx, with `request_id`).
`HttpResponseException` is rendered before the catch-all so named rate limiters
return 429, not 500. CORS headers are added to error responses too.

### Rate limiting

`AppServiceProvider` defines ~30 named limiters (login, register, invite,
attendance, uploads, analytics, …). `login` enforces **two** limits: 5/min per
`ip|email` and 20/min per IP (bounds password spraying across accounts).
Every limiter returns the same 429 body with `Retry-After`.

---

## 5. Tenancy model (the most important section)

```
Church (tenant root)
├── Stage            (secondary / preparatory / primary …)
│   └── Class
└── User             (church_id, stage_id?, class_id?)
```

- `Church` is the **primary tenant boundary**. Models that hold tenant data use
  the `BelongsToChurch` trait, which applies the global `ChurchScope`.
- `ChurchScope` **fails closed**: an unresolved or missing church scope yields
  no rows, never all rows.
- `ScopeResolver` derives the caller's effective scope from the authenticated
  user (church, stage, class) — never from request input.
- **Stage isolation** is enforced in policies and service queries: a
  `stage_admin` / `stage_secretary` sees only their stage; a servant only their
  class(es) and stage-level assignments.
- **Composite tenant foreign keys** make cross-tenant rows unrepresentable at
  the database level (`classes(stage_id, church_id) → stages(id, church_id)`,
  same for `users`, `events`, `event_targets`, `qr_invites`).
  `php artisan tenant:verify-schema` asserts they exist and are attached
  correctly; `php artisan tenant:audit` reports cross-church / orphan rows.

**Never trust** `church_id`, `stage_id`, `class_id`, `user_id` from the client.
`exists:` proves a row exists *somewhere*; ownership is proved by the scope and
the service, and authorization by the policy.

---

## 6. Roles, permissions and the approval gate

`App\Enums\UserRole`:

| Role | Scope |
|---|---|
| `platform_admin` | platform-wide; separate login endpoint; church lifecycle |
| `admin` | one church |
| `assistant_admin` | one church, admin-equivalent |
| `stage_admin` | one stage |
| `stage_secretary` | one stage (displays as Stage Admin; event APIs denied) |
| `servant` | assigned class(es) / stage |
| `member` | own records |

- `role:` middleware checks the role enum.
- `permission:` middleware checks permissions **with OR semantics** for
  comma-separated values (`permission:manage_users,view_points` = either).
- `approval` (alias `approved`, same class `EnsureApproval`) blocks every
  endpoint for a pending/rejected applicant except a small whitelist
  (`auth/me`, `auth/logout`, `application/status`, `pending/status`,
  `profile-update-requests`).
- `deny.gs` keeps the Stage Secretary out of event and several reporting APIs.
- `event.scope` applies role + tenant + stage gating to every event route.
- `reauth` requires a fresh password confirmation for sensitive operations.

**Frontend permissions are UX only.** Hiding a button is never the boundary;
the same check exists server-side.

---

## 7. Authentication and account lifecycle

- **Laravel Sanctum personal access tokens.** Tokens expire after
  `SANCTUM_TOKEN_EXPIRATION` (default 1440 min = 24 h) and carry a `ch_` prefix.
- Endpoints: `login`, `register` (invite-only), `logout`, `me`,
  `verify-email`, `resend-verification`, `forgot-password`,
  `reset-password` (authenticated), plus the obscured platform-admin login path
  (`PLATFORM_ADMIN_LOGIN_PATH`, default `platform-secure-admin-login`).
- **Registration is invite-only.** A 64-character single-use token is required;
  accepting it is the proof of email ownership, so the account is created
  verified and can log in immediately. Required profile fields: name, email,
  password, `birthday`, `phone` (exactly 11 digits), `address`.
- **No public token-based password reset.** A member submits a
  `password-reset-request`; a church admin approves it and sets the new
  password. Password reset requests are rate-limited and audited.
- Passwords are bcrypt-hashed; PII is masked in audit logs.
- The platform admin is bootstrapped by `AdminUserSeeder` from
  `PLATFORM_ADMIN_EMAIL` / `PLATFORM_ADMIN_PASSWORD` (random + printed once if
  unset). Re-running the seeder **never** overwrites an existing password.

---

## 8. QR system

Two distinct token families, neither containing PII:

1. **Invite tokens** (`qr_invites.token`, 64 chars, `Str::random`):
   `admin_to_servant_invite`, `servant_to_member_invite`,
   `event_checkin_qr`, plus purposes for stage/class binding.
   - default expiry **4 hours**, configurable at creation
   - single-use or max-uses, revocable, rotatable
   - validated server-side for existence, expiry, revocation and usage count
2. **Attendance tokens** (`users.attendance_qr_token`, 64 chars, unique):
   the member's personal QR, scanned by a servant.

Invite URLs are `{FRONTEND_URL}/invite/{token}`; the token is the only secret in
the URL. Validation failures return typed error codes (`expired`, `revoked`,
`used`, `not_found`) so the UI can explain the problem without leaking data.

---

## 9. Attendance and points

Flow:

1. servant scans a member QR (camera) or searches by name
2. backend validates the attendance token and the servant's scope
3. an `attendances` row is created (member, servant, class, context, event?, date)
4. points are awarded once per attendance
5. duplicate attendance the same day is prevented

Deduplication is enforced by **partial unique indexes**:
`attendances_user_context_date_unique`, `attendances_user_event_date_unique`,
`attendances_user_date_plain_unique` (the plain one applies when there is no
context and no event). Points are deduplicated by `points_reference_unique`
(reference = attendance), so a retry cannot double-award.

Attendance contexts (`attendance_contexts`) group a session (e.g. "Sunday
School"); a QR invite can pin one. Event check-in uses the event registration
flow and its own unique constraints.

---

## 10. Events, feedback, notifications

- **Events**: types (conference/trip/activity/meeting), lifecycle statuses,
  targeting by stage/class, registrations, payments, accommodation, buses,
  schedules, check-in, reactions, analytics. Every route is behind
  `permission:` + `event.scope`.
- **Feedback**: members submit; optional anonymity is stored explicitly and the
  author is hidden from list/detail responses and from replies.
- **Notifications**: in-app notifications are the primary channel. Email is
  delivered through `SendEmailJob` → `SystemMail` on the configured mailer.

---

## 11. Audit logging

`AuditableTrait` → `AuditService` → `AuditLog`.

- `old_values` / `new_values` are JSON columns encoded through the
  `AuditLogValues` cast, which sanitizes malformed UTF-8 instead of throwing —
  an audit write must never abort a business transaction.
- PII (`password`, `email`, `phone`, `address`, …) is masked in
  `AuditService::maskPii()`.
- Never stored: passwords, tokens, secrets, binary data.
- Audit rows are written for create/update/delete of tenant-sensitive models and
  for sensitive actions (church deletion, role changes, password resets).

---

## 12. Frontend architecture

- **Routing**: role-based trees under `/platform`, `/admin`,
  `/assistant-admin`, `/stage`, `/servant`, `/member`; the single source of
  truth for the landing path is `src/lib/roles.ts` (`roleDashboardPath`).
- **API layer**: `src/api/*.ts`, one module per domain, all on a shared axios
  client (`src/api/client.ts`) that attaches the Bearer token, normalizes
  errors, retries on 429 with `Retry-After`, and supports an **offline queue**
  (IndexedDB) for attendance writes. Offline-writable requests reject with
  `{ __offline_queued: true }`, a third outcome distinct from success/failure.
- **Validation**: Zod schemas in `src/lib/validation.ts`; the invite
  registration rules live in `src/lib/inviteRegistration.ts` and are shared by
  both invite pages (`/invite/:token` and `/register?token=…`) so the client
  contract cannot drift from `RegisterRequest` again.
- **i18n**: every user-visible string is a key in `src/i18n/en.json` /
  `ar.json`; parity is a CI gate (`npm run check:i18n`). Direction via `dir` and
  logical Tailwind utilities (`text-start`, `ms-*`), dates via
  `src/lib/dates.ts`.
- **PWA**: service worker caches the shell and static assets, never API
  responses.
- **Theme**: `ThemeProvider` (light/dark) required by pages that use `useTheme`.

---

## 13. Database and migrations

- **PostgreSQL is the production engine.** Tests default to SQLite in memory for
  speed; CI runs the full suite on PostgreSQL.
- Migrations that need engine-specific SQL branch on the driver
  (`DB::connection()->getDriverName()`), e.g. partial unique indexes and
  `ALTER TABLE … DROP CONSTRAINT`.
- Every schema change ships with a working `down()`. `MigrationRollbackTest`
  drives the real migrator over the newest migrations on both engines, and
  `scripts/scan-broken-migration-rollbacks.php` is a report-only heuristic lint
  (it exits 0 with warnings) for the "drop a column its index still covers"
  defect.
- Constraints: FKs, composite tenant FKs, unique indexes, check constraints
  where meaningful; indexes on tenant, date and lookup columns.

Local PostgreSQL validation (never against `church_management`):

```bash
# isolated database
psql -U postgres -c "CREATE DATABASE church_audit_test"
cd backend
DB_CONNECTION=pgsql DB_DATABASE=church_audit_test DB_USERNAME=postgres \
  DB_PASSWORD=… php artisan migrate:fresh --force
DB_CONNECTION=pgsql DB_DATABASE=church_audit_test … php artisan tenant:audit
DB_CONNECTION=pgsql DB_DATABASE=church_audit_test … php artisan tenant:verify-schema
DB_CONNECTION=pgsql DB_DATABASE=church_audit_test … php artisan migrate:rollback --step=4 --force
DB_CONNECTION=pgsql DB_DATABASE=church_audit_test … php artisan migrate --force
DB_CONNECTION=pgsql DB_DATABASE=church_audit_test … php artisan test
```

---

## 14. Security controls

| Control | Where |
|---|---|
| Tenant scope (fail-closed) | `ChurchScope`, `BelongsToChurch`, `ScopeResolver` |
| Stage/class isolation | policies + service queries + composite FKs |
| Route authorization | `role`, `permission`, `approval`, `deny.gs`, `event.scope` |
| Token lifecycle | Sanctum, 24 h expiry, `ch_` prefix, hashed at rest |
| Login abuse | dual rate limit (per account, per IP) |
| Registration abuse | invite-only + `register` limiter |
| API headers | `SecurityHeaders` middleware (`nosniff`, `DENY` framing, referrer policy, permissions policy, HSTS over TLS) |
| SPA headers | nginx `security-headers.conf` + Vercel config (CSP, HSTS, …) |
| CORS | `config/cors.php` allow-list, applied to error responses too |
| Uploads | mime + size validation, generated storage keys, SVG excluded |
| SQL | parameter binding everywhere; no user input interpolated into raw SQL |
| XSS | no `dangerouslySetInnerHTML` with user data |
| Audit | PII-masked audit log |
| Secrets | env only; no credentials in the repository |

Deliberate choices worth knowing:

- `permission:a,b` means **OR** (either permission is enough).
- The platform-admin login path is obscured, not secret; the real control is the
  credential + rate limit + role check.
- The API sends no CSP (it serves JSON); the SPA document owns the CSP.

---

## 15. Testing and quality gates

Backend:

```bash
cd backend
composer install
php artisan test                                   # Unit + Feature + Security
php artisan test --testsuite=Security              # security gate
vendor/bin/phpstan analyse --level=max             # 0 errors required
vendor/bin/pint --test                             # 0 style issues required
php scripts/check-lang-parity.php                  # EN/AR backend keys
php scripts/scan-broken-migration-rollbacks.php
```

Frontend:

```bash
cd frontend
npm ci --legacy-peer-deps
npm run typecheck
npm run lint
npm run check:i18n
npm test
npm run build
```

CI (`.github/workflows/ci.yml`):

1. **backend** — SQLite suite, PHPStan max, Pint, lang parity, migration scan.
2. **postgres** — dependency audit, `migrate:fresh`, `tenant:audit`,
   `tenant:verify-schema`, rollback/re-apply, Security suite, full suite.
3. **frontend** — typecheck, lint, i18n, build (artifact assertions), tests.

Test conventions:

- Test emails must avoid placeholder values (`test@test.com` is rejected by
  `NotPlaceholder`); use `login@test.com`-style addresses.
- Use model factories (`Church::factory()`), not `Model::create([...])`.
- Invite registration payloads need `birthday`, `phone` (11 digits) and
  `address`; the suite includes a contract guard
  (`test_registration_requires_birthday_phone_and_address`).
- Tests use SQLite, so PostgreSQL-specific SQL must be driver-guarded.

---

## 16. Deployment

### Railway (backend)

- PHP-FPM container, queue worker and scheduler from the same image.
- Required env: `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`,
  `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, database credentials, mail
  credentials, `SANCTUM_TOKEN_EXPIRATION`.
- Startup runs `config:cache` and migrations (`docker-entrypoint.sh`).
- No nginx in front of PHP on Railway: API security headers come from
  `SecurityHeaders` middleware.

### Vercel (frontend)

- `vercel.json` rewrites SPA routes to `index.html` and sets security headers.
- `VITE_API_URL` points at the Railway API; `VITE_PLATFORM_ADMIN_LOGIN_PATH`
  must match the backend value.

### Docker Compose (local)

`docker-compose.yml` is complete: `postgres`, `app`, `nginx`, `frontend`,
`worker`, `scheduler`, with healthchecks and `depends_on` ordering. The
gitignored `docker-compose.override.yml` only adds source mounts for hot reload.

```bash
cp backend/.env.example backend/.env     # then fill in APP_KEY etc.
docker compose up -d
# API: http://localhost:8000   SPA: http://localhost:5173
```

PostgreSQL is published on host port **5433** to avoid clashing with a local
installation; containers talk to `postgres:5432`.

### Release procedure (production)

Deploy a **commit**, never a working tree. Every step refers to that SHA.

**Before** — CI green on the SHA; `git status` clean; a PostgreSQL backup taken
*earlier than the deploy start* (timestamp + destination recorded); production
env present (`APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL`,
`FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, `DB_*`, `SANCTUM_TOKEN_EXPIRATION`,
mail credentials); `php artisan tenant:audit` (read-only) reports no
inconsistencies.

**Deploy** — build and release the SHA (backend → Railway, frontend → Vercel),
then `php artisan migrate --force` (`--force` is required when
`APP_ENV=production`), then restart the queue worker. If the composite-FK
migration refuses to run, **stop**: it means cross-tenant rows exist. Do not
force it; audit read-only and escalate.

**After, in this order** —

```bash
git rev-parse HEAD                  # == the released SHA
php artisan migrate:status          # 0 pending
php artisan tenant:verify-schema    # 7 composite FKs + 2 unique keys, exit 0
php artisan tenant:audit            # "No inconsistencies found." — never --repair here
```

Then: health endpoint 200; `jobs` draining and `failed_jobs` not growing;
scheduler last-run current (`app:clean-expired-invites` 03:00,
`app:clean-audit-logs`); one real mail delivery if a mail transport is
configured (record it explicitly if the mailer is intentionally `log`); storage
write+read probe; a throttled request returns **429 with `Retry-After`** (never
500); `request_id` present in responses and logs; role/tenant spot-checks
(church admin cannot read another church, stage admin cannot reach another
stage, member sees self only).

**Rollback** — redeploy the previous SHA. Reversing migrations is **not** the
default path: five historical `down()` methods are SQLite-only (§17.8). Prefer
fix-forward; for data damage, restore the pre-deploy backup.

**Operational gaps to know about:** the repository contains no backup
automation — pre-deploy dumps are an infrastructure responsibility, and a
restore drill is still unperformed. And `CACHE_STORE=file` is the default, so
rate-limit counters and `retry_after` live on one node: switch to `database` or
`redis` before running more than one replica.

---

## 17. Known limitations and deliberate decisions

1. **Invite-only registration.** There is no open sign-up; churches are created
   through the application + platform approval flow.
2. **Admin-mediated password reset.** No public emailed reset link exists; this
   is intentional (no email deliverability dependency for account recovery).
3. **Email is queue-backed.** Without a configured transport, verification and
   notification emails fail loudly rather than silently logging in production.
4. **SQLite test parity is not PostgreSQL parity.** Engine-specific behaviour is
   covered by the CI PostgreSQL job; locally, validate against PostgreSQL before
   releasing schema changes.
5. **The frontend hides actions it cannot perform, but hiding is not
   authorization.** Server-side middleware/policies are the boundary.
6. **Stage Secretary is display-merged with Stage Admin** in the UI, but remains
   a distinct role with narrower API access (events denied).
7. **Five 2025-era `down()` methods cannot be replayed on SQLite** (they drop a
   column that carries an index; SQLite refuses). PostgreSQL, the production
   engine, drops the index with the column, so production rollback is fine.
   `MigrationRollbackTest` therefore rolls back the newest migrations rather
   than the whole history, and the scanner reports these five as known
   warnings. Fixing them would rewrite migration history for no production
   benefit.
8. **No backup/restore automation and no restore drill.** Backups are an
   infrastructure responsibility; the last verified statement is that none was
   established in the repository.
9. **`request_id` is in the response headers and in every log line, not in the
   JSON body** of typed 4xx responses or the unknown-route 404. Correlation
   works; only the body key is missing.

---

## 18. Documentation map

| Document | Purpose |
|---|---|
| `ARCHITECTURE.md` (this file) | authoritative system description |
| `README.md` | product overview, stack, quick start |
| `AGENTS.md` | engineering rules for contributors/agents |
| `SECURITY.md` | vulnerability reporting and security policy |
| `CONTRIBUTING.md` | contribution workflow |
| `AUDIT_CHANGES.md` | chronological change log |
| `backend/docs/TENANT_RULES.md` | tenancy rules, scope semantics, composite FKs, offline/session isolation, migration safety |

There is no separate `/docs` tree: this file, `README.md`,
`backend/docs/TENANT_RULES.md` and `AUDIT_CHANGES.md` are the whole
documentation set. Superseded audit reports were deleted rather than archived —
they are recoverable from git history up to commit `ff050d4` if ever needed.

---

## 19. Verification record — 2026-11-25

| Check | Result |
|---|---|
| `php artisan test` (SQLite) | **958 passed**, 7 skipped, 3855 assertions |
| `php artisan test` (PostgreSQL 18.4, isolated `church_audit_test`) | **965 passed**, 0 failed, 178.5 s, 3879 assertions |
| `tenant:audit` (PostgreSQL) | 0 cross-church, 0 orphaned |
| `tenant:verify-schema` (PostgreSQL) | all composite FKs OK |
| rollback `--step=4` + re-migrate (PostgreSQL) | clean |
| `phpstan --level=max` | 0 errors |
| `pint --test` | passed |
| `npm run typecheck` / `lint` / `check:i18n` | passed |
| `npm test` | passed (215 tests) |
| `npm run build` | passed |
| `docker compose config` | valid |
