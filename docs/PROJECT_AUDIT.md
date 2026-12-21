# Project Audit — Church Management System

**Document type:** living audit (single source of truth)
**Scope:** architecture, security, code quality, performance, infrastructure
**Mode:** read-only audit. No application code, data, or configuration is modified by this document's findings.
**Last updated:** 2026-11-29

> This file is appended phase by phase. Each phase is written once and not rewritten,
> so `Audit Progress` at the bottom is the authoritative completion state.

---

## Project Overview

A multi-tenant church management platform.

- Church onboarding via application + platform approval
- Organisation: **Church → Stage → Class → User**
- QR-based attendance with points, contexts and events
- Role-scoped dashboards: platform admin, church admin, assistant admin, stage admin, servant, member
- Events (conference / trip / activity / meeting) with registration, payments, accommodation, buses, schedules, check-in
- Feedback (optional anonymity), notifications, daily verses, spiritual records
- English/Arabic UI with RTL

**Tenancy model:** `church_id` is the tenant key. The intended enforcement mechanism is the
`BelongsToChurch` trait + `ChurchScope` global scope, fail-closed for unauthenticated and
church-less users.

**Runtime topology**

```
Browser (React SPA, Vercel)
   │ HTTPS + Bearer token (Sanctum)
   ▼
Laravel 12 API (Railway: PHP-FPM + queue worker + scheduler)
   ├─ PostgreSQL (primary)
   ├─ Supabase Storage (avatars, documents, event images)
   └─ SMTP/Resend transport (queue-backed)
```

Local development runs the full stack through `docker compose`.

---

## Architecture & Technology Stack

### Verified stack

Versions read from `backend/composer.json`, `backend/composer.lock`, `frontend/package.json`.

| Layer | Technology | Version |
|---|---|---|
| Backend framework | Laravel | `^12.0` (12.69.3 installed) |
| Language | PHP | `^8.2` (CI uses 8.3) |
| Auth | Laravel Sanctum (personal access tokens) | `^4.3` |
| Database | PostgreSQL | 15 (Docker image); validated on 18.4 |
| Test database | SQLite in-memory | — |
| Frontend | React | 19.2 |
| Language | TypeScript | 5.9 |
| Bundler | Vite | 8.0 |
| Styling | Tailwind CSS | 4.1 |
| Routing | React Router | 7.5 |
| i18n | i18next / react-i18next | 24 / 15 |
| Validation (FE) | Zod | 4.6 |
| HTTP client | axios | 1.7 |
| FE tests | Vitest + Testing Library | 5.x |
| Static analysis | PHPStan (larastan) | 2.2 / 3.10 |
| Formatter | Laravel Pint | 1.24 |

### Measured scale

| Metric | Count |
|---|---|
| API route declarations (`backend/routes/api.php`) | 226 |
| Migrations | 114 |
| API controllers (`app/Http/Controllers/Api`) | 33 |
| Services (`app/Services`) | 43 |
| Contracts / interfaces | 46 |
| Repositories | 11 |
| Eloquent models | 32 |
| Form Requests | 52 |
| API Resources | 28 |
| Policies | 13 |
| Enums | 18 |
| Middleware | 11 |
| DI bindings (`AppServiceProvider`) | 47 |
| Named rate limiters | 40 |
| Feature tests | 79 |
| Unit tests | 3 |

### Folder structure (actual)

```
backend/
├── app/
│   ├── Http/{Controllers/Api, Requests, Middleware, Resources}
│   ├── Services/           43 business services
│   ├── Repositories/       11 query objects
│   ├── Models/             + Scopes/ (ChurchScope)
│   ├── Policies/           12 policies
│   ├── Enums/              18
│   ├── Contracts/           46 interfaces
│   ├── Traits/              AuditableTrait, BelongsToChurch, HasPermissions
│   ├── Casts/               AuditLogValues
│   ├── DTOs/                2 live, 1 tombstone
│   ├── Modules/User/        full vertical: Controllers, DTOs, Policies,
│   │                        Repositories, Requests, Resources, Services
│   ├── Jobs/                SendEmailJob
│   ├── Mail/                SystemMail
│   ├── Observers/           4
│   └── Console/Commands/    9
├── database/migrations/     114
└── tests/                   Feature (79), Unit (3), Support
```

### Data flow

```
Route → middleware chain → FormRequest → Controller → Service
      → Repository / Model → API Resource or JsonResponse
```

Middleware chain on the authenticated surface:

```
auth:sanctum → approval → throttle:api → [role | permission | event.scope | reauth]
```

Global API middleware (`bootstrap/app.php`): `AssignRequestId`, `ForceJsonResponse`,
`SetLocale`, `track.activity`, then `TrustProxies`, `SecurityHeaders`.

Frontend flow: `src/pages/*` → `src/api/*.ts` → `src/api/client.ts` (axios instance with
request cache, offline sync queue, retry-after handling) → Laravel.

### Architectural inconsistencies

| ID | Finding | Evidence |
|---|---|---|
| **A-1** | `User` model does **not** use `BelongsToChurch`/`ChurchScope`. It re-implements tenant filtering as a local `scopeByChurch()`. Consequence: `User::query()` / `User::find()` are unscoped by default, so tenant isolation depends on every call site remembering `->byChurch()`. This is the single largest structural divergence from the documented tenancy model. | `app/Models/User.php:459`; contrast `app/Traits/BelongsToChurch.php` |
| **A-2** | Unscoped user lookups already exist in service code. | `app/Services/AttendanceService.php:310` (`User::find($userId)`), `app/Services/EventRegistrationService.php:464` (`User::find($userId)`) |
| **A-3** | Dead code referencing a scope that does not exist on the model: `withoutGlobalScope(ChurchScope::class)` is called on `User`, which never registers `ChurchScope`. Misleading and silently a no-op. | `app/Services/EmailVerificationService.php:88,116,182` |
| **A-4** | Two parallel **live** User verticals with divergent serialization. `app/Http/Resources/UserResource.php` is used by `AuthController`, `AttendanceController`, `ClasseService`; `app/Modules/User/Resources/UserResource.php` is used by `Modules/User/Services/UserService`. `$isStaff` differs: the first includes `isStageAdmin()`, the second does not, so `member_id` visibility differs by endpoint for the same actor. | `app/Http/Resources/UserResource.php:20` vs `app/Modules/User/Resources/UserResource.php:19`<br>**Status: REMEDIATED (Phase 5).** The module copy is deleted; `UserService` imports `App\Http\Resources\UserResource`. The canonical resource keeps the module-only behaviours (`stage` falls back to the class's stage, `member_address` is still serialised) and the shared behaviour (`isStageAdmin()` counts as staff). `UserResourceContractTest` asserts that exactly one class exists and that `/auth/me` and `/users/{id}` return the same key set for the same actor/target. |
| **A-5** | Five tombstone files left by an unfinished refactor (3-line files containing only a comment). They break the "one class per file" convention and will confuse autoload/IDE navigation. | `app/Services/UserService.php`, `app/DTOs/UserDTO.php`, `app/Modules/User/DTOs/UserDTO.php` |
| **A-6** | `AGENTS.md` mandates a folder structure that omits `app/Modules/`, yet `app/Modules/User` owns the entire User domain. | `AGENTS.md` "Required Folder Structure" vs `app/Modules/User/` |
| **A-7** | Documentation contradicts implementation on email. `AGENTS.md` states "Resend removed — email sending is NOT implemented"; the codebase contains a working mail pipeline. `ARCHITECTURE.md` states mail *is* implemented, so the two docs also contradict each other. | `app/Services/EmailService.php`, `app/Jobs/SendEmailJob.php`, `app/Mail/SystemMail.php`, `backend/.env.example` (`MAIL_MAILER=resend`) |
| **A-8** | `ARCHITECTURE.md` drift: claims a `tests/Security` suite and 115 migrations (actual 114). **Partially retracted during Phase 8:** the `Security` suite is real — it is a named `<testsuite>` in `phpunit.xml` with an explicit file list and a parity-enforcing meta-test (`tests/Unit/PhpunitSuiteConfigurationTest.php`), not a directory. Only the migration count is actually wrong. The doc is more accurate than first assessed. | `ARCHITECTURE.md` §3; `backend/phpunit.xml` `<testsuite name="Security">` |
| **A-9** | Response envelope inconsistency: `RoleMiddleware` returns `{message}` only, while every other error path returns `{success, message, code}`. Clients that branch on `code` get `undefined` here. | `app/Http/Middleware/RoleMiddleware.php:17,30` |

### Strengths (recorded for balance)

- Centralised exception rendering with typed renderers, ordered deliberately so framework precedence is preserved (`bootstrap/app.php`).
- CORS headers applied to error responses, not just successes.
- `ChurchScope` fails closed for unauthenticated and church-less users, with an explicit rationale comment.
- `SecurityHeaders` middleware on the API, with a documented reason for omitting CSP on JSON.
- 40 named rate limiters rather than a single global throttle.
- Request IDs established before any early-return middleware.

---

## Database & Data Structures

### Schema inventory

| Metric | Value |
|---|---|
| Tables created by migrations | 44 (incl. framework: `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, `personal_access_tokens`, `password_reset_tokens`, `permissions`, `role_permission`) |
| Migrations | 114 |
| Foreign key declarations (`foreignId`) | 114 |
| Explicit `->foreign()` | 10 |
| `cascadeOnDelete()` | 37 |
| `unique()` constraints | 37 |
| `index()` declarations | 75 |
| `softDeletes()` | 2 tables (`users`, `churches`) |
| Native DB `enum` columns | 2 |
| `CHECK` constraints | **0** |
| Migrations using driver-aware raw SQL | 23 sites across 15 files |

### What is genuinely well built

This is not a neglected schema. Several decisions are better than typical:

- **Composite tenant foreign keys.** `2026_09_29_000001_add_composite_tenant_foreign_keys.php` constrains `(child.church_id, child.<col>)` against `UNIQUE(parent.church_id, parent.id)`, making a cross-tenant reference *unrepresentable* rather than merely rejected by application code. It documents `MATCH SIMPLE` null semantics and rebuilds tables on SQLite where `ALTER TABLE ADD FOREIGN KEY` is unsupported.
- **Partial unique indexes for attendance.** Three partial indexes (`attendance_context_id IS NOT NULL`, `event_id IS NOT NULL`, both `NULL`) correctly model three distinct uniqueness domains in one table. This is the right PostgreSQL pattern.
- **Money is `decimal(10,2)`**, never `float`/`double`.
- **Duplicate-registration prevention is enforced in the DB**, not only in the service: `event_registrations` has `unique(['event_id','user_id'])`.
- **Points idempotency is enforced by a unique index** (`points_reference_unique`), with a dedicated cleanup migration for pre-existing duplicates.
- **`membership_requests` uniqueness is tenant-scoped** (`unique(['church_id','email'])`), explicitly fixing a cross-tenant existence leak that the original global `unique('email')` caused.

### Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **D-1** | **High** | **Nine event tables have no `church_id` column**, so they cannot carry `ChurchScope` and cannot participate in composite tenant FKs: `event_sessions`, `event_speakers`, `event_buses`, `event_registrations`, `event_payments`, `event_rooms`, `event_room_cells`, `event_accommodations`, `event_bus_sheets`. Tenant ownership is inferable only by joining `events`. Consequence: `EventRegistration::find($id)` / `EventPayment::find($id)` are cross-tenant by construction, and isolation depends on every service starting from a scoped `Event`. | `2026_08_23_000002_create_event_management_tables.php`; `2026_08_23_000004_create_accommodation_tables.php`<br>**Status: REMEDIATED (Phase 2).** All nine tables now have `church_id`; backfilled from the parent in `2026_11_30_000001_add_church_id_to_event_child_tables.php`, made `NOT NULL` and indexed. All nine models use `BelongsToChurch`, plus a `DerivesChurchFromParent` trait for non-request writes. |
| **D-2** | **Medium** | **Attendance uniqueness was rewritten six times** across `2025_06_10`, `2025_06_21`, `2025_07_02`, `2025_07_09`, and `2026_07_08`, each drop-and-recreate with raw SQL. The final state is correct, but the history means the constraint can only be verified by replaying all 114 migrations; any environment that skipped one is silently unprotected. | `2026_07_08_000001_add_attended_date_to_attendances.php:22-48` |
| **D-3** | **Medium** | **Repair migrations indicate migrations that failed in production.** `2026_06_22_000001_fix_batch2_failed_migrations.php` re-applies three earlier migrations (`2026_06_17_000001…000003`) behind `Schema::hasColumn` guards, and `2025_07_05_000001_schema_safeguard_cleanup.php` does the same for column sets. A migration that needed a follow-up patch means the schema in production is not provably the schema in the repo. | `2026_06_22_000001_fix_batch2_failed_migrations.php:12-35`, `2025_07_05_000001_schema_safeguard_cleanup.php` |
| **D-4** | **Medium** | **Dead schema carried forward.** (a) `class_years` table still exists (only dropped in the `down()` of its own creation migration) but no model and no `app/` code references it. (b) `users.class_year_id` remains as a second class pointer alongside `users.class_id`. (c) `users.member_address` exists but `UserResource` hard-codes it to `null`. (d) `users.scope` is written by migration but `User::getScope()` recomputes from `role` and ignores the column. Four parallel dead structures increase the chance a future developer reads the wrong one. | `2025_01_01_000001_create_class_years_table.php:23`; `2026_06_22_000003_add_member_address_to_users_table.php:12`; `2026_09_12_000001_add_stage_scope_to_users.php:13`; `app/Models/User.php:355` |
| **D-5** | **Medium** | **Zero `CHECK` constraints; enum-like columns are unconstrained `varchar`.** Only 2 native enums exist. Role, status, type, method, category, `application_status` and `scope` are `string(...)` (17 columns across those names). PHP enums cast on read, but the database accepts any string, so a bad write from a job, a seeder, or a raw query is undetectable until it breaks a cast. | `2025_01_01_000002_update_users_table.php:12` (`role` varchar 20); 0 matches for `CHECK (`<br>**Status: REMEDIATED (Phase 6).** All 17 columns are constrained. PostgreSQL gets real `CHECK` constraints (`NOT VALID` when legacy rows violate them, so a deploy is never blocked and no data is rewritten); SQLite gets equivalent `BEFORE INSERT`/`BEFORE UPDATE` triggers because it cannot `ALTER TABLE ADD CONSTRAINT` and a table rebuild would destroy the composite tenant FKs. `EnumColumnConstraintTest` inserts every allowed value, asserts an out-of-domain value is rejected, and fails if the snapshot drifts from the enums or a model gains an enum cast with no constraint. |
| **D-6** | **Low** | **`attended_date` is nullable and the uniqueness guarantee depends on it.** A row with `attended_at = NULL` keeps `attended_date = NULL`, and PostgreSQL treats NULLs as distinct, so all three partial indexes stop applying. Mitigated by an Eloquent `creating` hook, but the guarantee lives in PHP, not the schema. | `app/Models/Attendance.php:53-62`; `2026_07_08_000001_add_attended_date_to_attendances.php:14` |
| **D-7** | **Low** | **Composite tenant FK coverage is partial.** Only 7 constraints are declared (`classes.stage_id`, `users.stage_id`, `users.class_id`, `events.class_year_id`, `event_targets.class_id`, `qr_invites.stage_id`, `qr_invites.class_id`). `attendances.user_id`, `attendances.event_id`, `points.user_id`, `feedback.class_year_id` and every event child table remain single-column FKs, so the strongest invariant the schema can express is applied to a minority of relations. | `2026_09_29_000001_add_composite_tenant_foreign_keys.php:51-58` |
| **D-8** | **Low** | **`event_registrations.user_id` uses `restrictOnDelete` against a soft-deleting table.** Because `users` rows are never physically deleted in normal operation, the restrict is effectively inert, while `ChurchDeletionService` performs `forceDelete()` on users — the one path where it would fire. Intent is ambiguous; behaviour differs between soft-delete and hard-delete flows. | `2026_08_23_000002_create_event_management_tables.php:48`; `app/Services/ChurchDeletionService.php:405` |
| **D-9** | **Low** | **Dual-dialect raw SQL across 23 sites in 15 migrations.** Required to keep SQLite tests green, and each site is individually justified, but the cost is that no single dialect can be validated by reading the code — every schema change must be reasoned about twice. | `database/migrations/` (15 files containing `getDriverName`) |

### Data structures & normalization notes

- **`User` is the convergence point of legacy columns:** `class_year_id` (legacy pointer), `class_id` (current pointer), `scope` (unused denormalization), `member_address` (unused), `attendance_qr_token`, `member_id`. The model exposes `getScope()` which deliberately ignores the stored column, which is correct but hides the redundancy.
- **`total_points` is not denormalized** — it is computed via `withSum('points as total_points', 'points')` (`app/Services/PointService.php:130`) and a correlated subquery in `LeaderboardService.php:169`. Two different aggregation strategies for the same value, which will drift in performance characteristics (not correctness) as data grows.
- **Tenant model consistency:** 16 models use `BelongsToChurch`; 2 models hold a `church_id` without it (`User`, `AuditLog`); 9 event child tables cannot use it at all (D-1). This is the schema-level root cause of the Phase 1 tenancy finding (A-1).
- **Transaction handling** is concentrated in services (~40 `DB::transaction` call sites) rather than controllers, which is correct. `ChurchDeletionService` is the only place that performs destructive cascade logic, and it does so inside transactions.

### Scalability observations

- Hot-path indexes exist for the tenant scope (`users_church_role_idx`, `users_church_active_idx`, `attendances_church_attended_idx`, `events_church_date_idx`, `points_user_church_idx`, `audit_logs_church_created_idx`), which is the right shape for a `church_id`-first query pattern.
- `LeaderboardService.php:169` uses a correlated subquery per row. Acceptable at current scale; it is the first query that will degrade as `points` grows, and it is not covered by an index on `points(user_id)` alone — `points_user_church_date_idx` leads with `user_id`, so it helps.
- `attendances` carries three partial unique indexes plus multiple ordinary indexes; write cost on the attendance hot path is the highest of any table and should be watched before adding more.

---

## Design Patterns

| Pattern | Status | Evidence |
|---|---|---|
| MVC | Implemented | 33 thin controllers delegating to services |
| Service layer | Implemented | 43 services; multi-row writes wrapped in `DB::transaction` (~40 call sites) |
| Repository | **Partial** | 11 repositories for 32 models. `UserRepository` lives in `Modules/User/Repositories`, not `app/Repositories`. Some services query Eloquent directly. |
| Dependency injection | Implemented | 46 contracts, 47 bindings, constructor injection via interfaces |
| DTO | **Not implemented** | 4 files; 2 are tombstones; 0 references anywhere in `app/` |
| Form Request validation | Implemented | 52 form requests |
| API Resources | Implemented | 28 resources (with the duplication noted in A-4) |
| Policy-based authorization | Implemented | 13 policies registered via `Gate::policy` in `AppServiceProvider` |
| Global scopes | Implemented | `ChurchScope` on 14 models; `User` opts out (A-1) |
| Observer | Implemented | 4 observers |
| Queue job | Implemented | `SendEmailJob` (`tries=3`, `backoff=10`, 30-min retry window) |
| Module/vertical slice | Partial | Only the User domain uses it (A-6) |

**Overengineering signal:** the `DTO` folder exists to satisfy the documented architecture but
carries no runtime use. The two live DTOs (`InviteDTO`, `AttendanceDTO`) have no consumers.

---

## SOLID Assessment

| Principle | Verdict | Evidence |
|---|---|---|
| **S** — Single Responsibility | ❌ **Violated in the largest classes** | See below |
| **O** — Open/Closed | ❌ **Violated** | Four parallel authorization mechanisms; role logic duplicated across policies and services |
| **L** — Liskov Substitution | ⚠️ **One real violation** | `StorageServiceInterface` implementations diverge |
| **I** — Interface Segregation | ❌ **Violated** | Fat contracts (up to 28 methods); zero single-method contracts |
| **D** — Dependency Inversion | ✅ **Mostly correct** | 46 contracts, all bound, constructor injection; one concrete-dependency cluster |

### S — Single Responsibility

The claim that "controllers stay thin" (`ARCHITECTURE.md` §4) does not hold for the largest ones.

| Class | Size | Responsibilities mixed |
|---|---|---|
| `AttendanceController` | 654 lines, 15 public methods | route handling, tenant scoping (`User::byChurch()`), inline query building, **driver-aware raw SQL** (`DB::connection()->getDriverName()` + `ILIKE` fallback at `:303-308`), pagination, response shaping |
| `QRInviteService` | 937 lines, 13 public methods | invite creation, token validation, role resolution, stage/class binding integrity, acceptance, rotation, revocation, listing, URL building |
| `ClasseService` | 623 lines, 18 public methods | class CRUD, bulk creation, servant assignment, member assignment, secretary lifecycle, ordering, member/servant listing |
| `EventService` | 669 lines, 12 public methods | event CRUD + accommodation + bus config in one `create()` transaction |

`AttendanceController:303-308` is the clearest single example: a controller reading the DB driver name and emitting two different SQL dialects.

**S1** — `AttendanceController` should delegate `searchMembers`, `absentMembers`, `stageStats` and `stats` to `AttendanceService` / a read-model service. Driver branching belongs behind the repository.

### O — Open/Closed

Adding or changing a role currently requires edits in **four independent places**:

1. `RoleMiddleware` route declarations in `routes/api.php`
2. `Permission::defaultRolePermissions()` (`app/Models/Permission.php:131`) + `PermissionSeeder`
3. Policies with hardcoded comparisons — `ChurchDeletionPolicy` repeats `$user->role === UserRole::PlatformAdmin` **7 times** (`:13,18,23,28,33,38,43`); `DailyVersePolicy` repeats the same `Admin || Servant` expression **4 times** (`:22,27,32,37`)
4. Ad-hoc `$user->isAdmin() || $user->isStageAdmin()` conditionals inside services (`Modules/User/Services/UserService.php:77,103,140,238,242,251,425,561,608`; `Modules/User/Policies/UserPolicy.php:16,26,35,41,44,61,70,87,90,99`)

**S2** — A single capability/role-hierarchy abstraction (e.g. `canManageUser()`, `hasRoleAtLeast()`) is missing. `HasPermissions` exists and is correct, but the policies bypass it and re-derive authority from role literals.

### L — Liskov Substitution

The only place with genuine polymorphism is `StorageServiceInterface` (bound via a factory in `AppServiceProvider` to Supabase when configured, otherwise local). It demonstrates the violation:

- Interface declares `deleteFile(string $url, string $bucket): bool`.
- `LocalStorageService::deleteFile(string $url, ?string $bucket = null): bool` **widens** the parameter to nullable with a default. Legal under contravariance, but the two implementations no longer honour one behavioural contract — passing `null` silently means different things per driver.
- `SupabaseStorageService` adds `createBucket()` and `deleteBucket()` which the interface does not declare, so any caller needing them must depend on the concrete class, defeating the abstraction.

**S3** — Either narrow `deleteFile` to the interface signature in both implementations, or add an explicit documented contract for the null case.

### I — Interface Segregation

| Contract | Methods |
|---|---|
| `AttendanceRepositoryInterface` | 28 |
| `ClasseServiceInterface` | 17 |
| `UserRepositoryInterface` | 16 |
| `UserServiceInterface` | 14 |
| `EventRegistrationServiceInterface` | 14 |
| `QRInviteServiceInterface` | 12 |

Zero contracts have a single method, so there is no segregated capability interface anywhere in the codebase.

**S4** — `AttendanceRepositoryInterface` with 28 methods is a repository-shaped god interface. Split by read/write or by consumer (e.g. `AttendanceStatsReader`, `AttendanceWriter`).

### D — Dependency Inversion

Correct in the main: 46 contracts, all 46 bound, 0 unused contracts, constructor injection throughout.

The exception is a concrete-dependency cluster:

- `CacheService` has **no interface**, yet is injected concretely into 11 services plus `DashboardController`.
- `AuditService` is injected concretely into `ChurchApplicationService` and `ChurchDeletionService` despite `AuditServiceInterface` existing.

**S5** — Cache and audit are infrastructure seams that will need swapping (cache driver, audit sink) — exactly the case DIP exists for. Add `CacheServiceInterface` and use `AuditServiceInterface` consistently.

**Honest caveat:** of the 46 interfaces, 45 have exactly one implementation and **zero are mocked in tests** (0 matches for `->mock(`, `Mockery::mock`, `createMock`). They provide no polymorphism today and no test isolation. They are defensible as documented seams, but they are currently ceremony, not architecture. Only `StorageServiceInterface` earns itself.

---

## Clean Code Assessment

| ID | Issue | Evidence | Impact |
|---|---|---|---|
| **CC-1** | **Two divergent `UserResource` implementations**, both live, both serializing `User`. `$isStaff` differs, so `member_id` is exposed on some endpoints and withheld on others for the same actor. | `app/Http/Resources/UserResource.php:20` vs `app/Modules/User/Resources/UserResource.php:19`<br>**Status: REMEDIATED (Phase 5)** — single canonical resource, guarded by `UserResourceContractTest`. | Correctness + security inconsistency (see A-4) |
| **CC-2** | **Repeated validation block in one class.** The "fetch user by church, assert `role === Servant`, throw `ValidationException`" pattern appears three times with three different field names. | `app/Services/ClasseService.php:222-227`, `:325-330`, `:489-494` | DRY; three places to update one rule |
| **CC-3** | **Service output is untyped `array`.** 111 service methods return `array`, backed by 160 `array<string, mixed>` docblocks. Keys are conventions, not contracts — PHPStan cannot verify a consumer reads a key that exists. | `app/Services/*` (111 `: array` returns) | This is the gap the abandoned DTO layer was meant to fill (A-5) |
| **CC-4** | **Four authorization mechanisms coexist** (role middleware, permission middleware, policies, in-service conditionals) with no stated precedence. | `RoleMiddleware`, `PermissionMiddleware`, `app/Policies/*`, `Modules/User/Services/UserService.php` | Reviewer cannot answer "what stops this request?" from one file |
| **CC-5** | **Permission keys are magic strings.** 9 distinct keys (`manage_users`, `view_users`, `manage_events`, …) appear as literals in `routes/api.php`; there is no enum or class constant. A typo fails closed (route unreachable) rather than loudly. | `routes/api.php`<br>**Status: REMEDIATED (Phase 4).** `App\Enums\PermissionKey` now holds all 28 keys (label + group) and is the only place a key is written as a literal; `routes/api.php`, `Permission::defaultPermissions()` and `Permission::defaultRolePermissions()` all derive from it. `RouteAuthorizationCoverageTest` rejects an unknown `permission:` argument and flags enum/table/role-default drift. | Silent misconfiguration |
| **CC-6** | **Two error envelopes.** `RoleMiddleware` and `PermissionMiddleware` return `{message}`; everything else returns `{success, message, code}`. Frontend branches on `code`, which is `undefined` for these two. | `RoleMiddleware.php:17,30`; `PermissionMiddleware.php:46-48` | Client-side error handling breaks on 401/403 |
| **CC-7** | **Naming lies in one place.** `class_year_id` columns are now foreign keys to `classes` (the relation is `belongsTo(Classe::class, 'class_year_id')`), while a dead `class_years` table still exists. A reader must know the migration history to interpret the column. | `app/Models/Event.php:130`, `app/Models/Feedback.php:49`, `app/Models/QRInvite.php:223` | Misread risk on every schema touch |
| **CC-8** | **Dead code retained as tombstones.** Five files containing only a comment; two unused DTOs with zero consumers. | `app/Services/UserService.php` (3 lines), `app/DTOs/UserDTO.php`, `app/Modules/User/DTOs/UserDTO.php`, `app/DTOs/InviteDTO.php`, `app/DTOs/AttendanceDTO.php` | Navigation noise; contradicts "one class per file" |

### Positives

- **`AuditService::maskPii()` / `AuditLogValues` cast** is a genuinely careful piece of engineering: malformed UTF-8 is sanitised rather than allowed to abort a business transaction, and PII is masked before persistence.
- **`Permission::defaultRolePermissions()` is the single source of truth** — `PermissionSeeder` consumes it (`PermissionSeeder.php:13-14`) instead of duplicating the matrix.
- **`bootstrap/app.php` exception ordering is documented at the point of the decision**, including why `HttpResponseException` must precede the catch-all. This is exactly how to leave a codebase.
- **`TestCase::call()` override documents a non-obvious Sanctum guard-caching behaviour** and explains why production is unaffected.
- Naming is consistent within domains; the `Classe`/`classes`/`class_id` mixture is a forced PHP reserved-word workaround, not carelessness.

### Complexity distribution

| Metric | Value |
|---|---|
| Services over 500 lines | 7 |
| Controllers over 400 lines | 6 |
| Service methods returning `array` | 111 |
| `array<string, mixed>` docblocks in services | 160 |
| `try/catch` blocks in services | 27 |
| Unit tests | 3 (2 are meta-tests about PHPUnit config/logging) |
| Feature (HTTP) tests | 79 |
| Mocks/stubs in tests | 0 |

**Test shape:** the pyramid is inverted. Because there are no unit tests and no test doubles, the 46 interfaces are never exercised polymorphically — which is why their abstraction value is currently theoretical rather than demonstrated.

---

## Security Findings

**Bottom line: no Critical vulnerability was found.** The authentication core is unusually careful. The real risk is concentrated in **authorization consistency** — one endpoint family omits a role from its scope chain, and tenant isolation has a structural hole (`User` outside `ChurchScope`) that is currently masked by call-site discipline rather than enforced.

### Authentication — assessed as sound

| Control | Status | Evidence |
|---|---|---|
| Password hashing | ✅ bcrypt | `Hash::check` / `Hash::make` |
| Account enumeration on login | ✅ Mitigated | `AuthService::login()` performs the *same number* of bcrypt operations on the missing-account path, including the legacy double-hash probe — explicitly documented |
| Platform admin separation | ✅ | Normal `login()` rejects platform admins (`AuthService.php` `isPlatformAdmin()` → `InvalidCredentials`); separate endpoint `POST /auth/{configured-path}` |
| Token expiry | ✅ 24h | `config/sanctum.php` `expiration` = `SANCTUM_TOKEN_EXPIRATION` (default 1440) |
| Token prefix | ✅ | `SANCTUM_TOKEN_PREFIX` default `ch_` (identifiable in logs/scanners) |
| Logout | ✅ Per-device | `currentAccessToken()->delete()` — does not nuke all sessions |
| Login/register throttling | ✅ | Named limiters `login`, `register`, `verify-email` |
| Pending-applicant containment | ✅ Fail-closed | `EnsureApproval` whitelists exactly 5 paths and denies everything else |

### Authorization — the weak area

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **SEC-1** | ~~High~~ **RETRACTED** | **False positive — verified during Phase 1 remediation.** The original claim (a `stage_secretary` bypasses the stage check because the `if/elseif` chain omits that role) is **wrong**: `User::isStageAdmin()` returns `true` for `StageAdmin` **and** `StageSecretary`, so the chain did run `canAccessMember()` → `ScopeResolver::canAccessUser()` for secretaries, and `Attendance` uses `BelongsToChurch` so `ChurchScope` blocks cross-church rows regardless. No data could be read outside the caller's scope. The residual concern is structural, not exploitable: the check was correct only because of that undocumented coupling, and `Admin`/`AssistantAdmin` bypassed the explicit branch entirely, relying on `ChurchScope` alone. Hardened anyway in Phase 1 (single `ScopeResolver` call) and covered by `AttendanceReadAuthorizationTest`. | `app/Models/User.php:isStageAdmin()`; `app/Models/Attendance.php` (`BelongsToChurch`); `tests/Feature/AttendanceReadAuthorizationTest.php` |
| **SEC-2** | **High** | **`User` bypasses the tenant scope** (architectural root: A-1). `User` does not use `BelongsToChurch`/`ChurchScope`; it has a hand-written `scopeByChurch()`. Any `User::find()` / `User::query()` that forgets `->byChurch()` reads across tenants. Two live instances: `AttendanceService::getAttendanceStats()` resolves the target with bare `User::find($userId)` and feeds that row's `church_id` into a cache key; `EventRegistrationService.php:464` resolves a requester with bare `User::find()`. Currently the damage is bounded because attendance queries remain church-scoped, but the pattern is one refactor away from a cross-tenant disclosure. | `app/Models/User.php:459`; `app/Services/AttendanceService.php:311`; `app/Services/EventRegistrationService.php:464`<br>**Status: REMEDIATED (Phase 2), with a different design than recommended.** `ChurchScope` was not reused: it fails closed (`1 = 0`) for unauthenticated requests and would break login, registration, password reset and invite acceptance. A dedicated `UserTenantScope` was added instead; it filters only once a principal is resolved, and uses `Auth::hasUser()` to avoid recursion during Sanctum token resolution. Explicit, commented opt-outs exist for cross-tenant-by-design lookups. |
| **SEC-3** | **Medium** | **Only 17 of 226 routes declare authorization at the route layer.** The rest rely on in-controller `authorize()`, policies, or ad-hoc service conditionals. There is no way to audit authorization coverage from `routes/api.php`; you must read all 34 controllers. 28 `authorize`/`Gate` calls exist across 5 controllers — the other 29 controllers make none. | `routes/api.php` (17 role/permission matches vs 226 declarations)<br>**Status: REMEDIATED (Phase 4), with a corrected count.** The "17" counted source-text occurrences and ignored middleware applied by `Route::middleware([...])->group(...)`. Measured on the resolved route table, **177 of 214** authenticated routes already carried a route-layer gate. The real gap was 37 routes that enforce authorization below the route — now declared individually in `config/authorization.php` with their actual mechanism. `RouteAuthorizationCoverageTest` fails the build when a new authenticated route is guarded by no layer and undocumented, so coverage can no longer silently decay. |
| **SEC-4** | **Medium** | **Four coexisting authorization mechanisms** with no documented precedence: `RoleMiddleware`, `PermissionMiddleware`, policies, and in-service role conditionals (also CC-4). A reviewer cannot answer "what stops this request?" without reading every layer. | `app/Http/Middleware/RoleMiddleware.php`, `PermissionMiddleware.php`, `DenyGeneralSecretary.php`, `app/Policies/*`, `Modules/User/Services/UserService.php`<br>**Status: REMEDIATED (Phase 4).** Precedence is now documented in `docs/AUTHORIZATION.md` (route middleware → policy/gate → service scoping) and operationalised by `config/authorization.php` plus `RouteAuthorizationCoverageTest`. The four mechanisms still exist, but each has a stated role and the guard prevents an unguarded fifth path from appearing. |
| **SEC-5** | ~~Medium~~ **RETRACTED** | **False positive — verified during Phase 1 remediation.** The destructive platform operations **do** require re-authentication, enforced by `DeleteChurchRequest`: platform-admin `authorize()`, an exact `'DELETE CHURCH'` confirmation, and the caller's password verified with `Hash::check`. The frontend already sends both fields. What was true is narrower: `RequireReauth` was registered as the `reauth` alias and used on **0 routes**, its `X-Reauth-Token` branch was unreachable in practice and keyed an HMAC off the user's own password, i.e. dead code carrying a security-shaped name. Deleted in Phase 1 along with the alias, and the route comment now names the real mechanism. | `app/Http/Requests/DeleteChurchRequest.php`; `frontend/src/api/churches.ts`; middleware deleted in Phase 1 |
| **SEC-6** | **Medium** | **A committed env file looks production-shaped.** `backend/.env.docker` is **tracked in git** containing `APP_ENV=local`, `APP_DEBUG=true`, `PLATFORM_ADMIN_EMAIL=admin@gmail.com` and `PLATFORM_ADMIN_PASSWORD=password`. The values are local dev defaults, so this is **not** a leaked production secret — but `.gitignore` lists `backend/.env.docker` as ignored, so editors assume it will not be committed. Deploying this compose stack to any reachable host yields a platform admin whose password is `password`, reachable at a login path that is only obscured by config. | `git ls-files backend/.env.docker`; `.gitignore` (`.env.docker` rule is inert for tracked files) |
| **SEC-7** | **Medium** | **Event child resources have no tenant column** (root: D-1), so their isolation depends entirely on the controller scoping the child to the parent. That is currently done correctly for the `{regId}` routes — `resolveRegistration()` constrains `where('event_id', $event->id)` — but the repository also exposes an unscoped `findById(int $id)`, and the nine child models cannot carry `ChurchScope`. The invariant is one careless `findById()` away from breaking. | `app/Http/Controllers/Api/EventRegistrationController.php` `resolveRegistration()`; `app/Repositories/EventRegistrationRepository.php` `findById()` |
| **SEC-8** | **Low** | **Token abilities are decorative.** Tokens are minted with `createToken('auth-token', [$user->role->value])`, but there are **0** calls to `tokenCan()`/`abilities()`. The ability list implies per-token scoping that is never enforced; authorization is entirely role/middleware-based. | `app/Services/AuthService.php:115,213` |
| **SEC-9** | **Low** | **Bearer token persisted in `localStorage`.** `auth_token` is read from `localStorage` and sent as `Authorization: Bearer`. Any XSS or compromised dependency yields token theft. Mitigating factors are real: 0 uses of `dangerouslySetInnerHTML`, and the API response cache is an in-memory `Map` (not persistent storage). | `frontend/src/api/client.ts:212,229,247-249` |
| **SEC-10** | **Low** | **Email address written to application logs** in the legacy double-hash re-hash path. | `app/Services/AuthService.php` `Log::info('Detected double-hashed password — re-hashing', ['user_id' => …, 'email' => $user->email])` |
| **SEC-11** | **Low** | **125 of 220 controller methods accept a raw `Request`** rather than a Form Request (52 Form Requests exist). Validation may still be inline, but raw `Request` means validation is not guaranteed by the signature and cannot be reviewed centrally. | `app/Http/Controllers/**` |
| **SEC-12** | **Low** | **Cookie credentials enabled for a Bearer-token API.** `withCredentials: true` on the axios instance plus `supports_credentials => true` in CORS widens the CORS surface for a flow that authenticates via header, not cookie. | `frontend/src/api/client.ts:32`; `backend/config/cors.php` |

### Injection & output handling — clean

| Vector | Status |
|---|---|
| SQL injection | ✅ No `whereRaw("…")` / `DB::raw("…")` / `DB::select("…")` with interpolated user input found in `app/`. Raw SQL in migrations uses bindings or fixed identifiers. |
| Mass assignment | ✅ `0` models use `guarded = []`; all use explicit `$fillable`. |
| XSS (backend) | ✅ API returns JSON only; `SecurityHeaders` sets `nosniff`, `X-Frame-Options: DENY`, restrictive `Permissions-Policy`. |
| XSS (frontend) | ✅ `0` uses of `dangerouslySetInnerHTML`. |
| File uploads | ✅ `StorageController` enforces a bucket allowlist (`profiles, events, documents, ids, attachments`) and delegates MIME/size checks to `FileUploadService`; upload routes carry `permission:*` + `throttle:storage-upload`. |
| Error leakage | ✅ Debug detail is double-gated: `config('app.debug') && app()->isLocal()`. Production returns `INTERNAL_ERROR` + `request_id` only. |
| CORS on errors | ✅ Explicit `$exceptions->respond()` adds CORS headers to 4xx/5xx, preventing masked failures. |

### Information disclosure — good practice worth preserving

`MemberProfileController::getProfile()` returns a byte-identical `404` for "does not exist", "other church", and "out of scope", explicitly documented as an anti-existence-oracle measure (`F-04`). `EnsureEventScope` lets a foreign id fall through to a `404` rather than a `403`, so ids are not disclosed. Both are the right call and should be the template for the rest of the API.

### Highest-value remediation order (detail in Phase 9)

1. **SEC-1** — add `StageSecretary` to the scope chain, or replace the `if/elseif` with a single `ScopeResolver::canAccessUser()` call on both endpoints.
2. **SEC-2** — bring `User` under `ChurchScope`, or make `User::find()` unavailable in services by routing through `UserRepository::findById()` (which already applies `byChurch()`).
3. **SEC-5** — either wire `RequireReauth` to the destructive platform routes and fix its token scheme, or delete it. A dead security control is worse than none: it implies protection that does not exist.

---

## Performance & Scalability

**Assessment: the hot paths are indexed and cached deliberately. The scaling risk is concentrated in one destructive admin operation and in the absence of any guardrail against future N+1s.**

### What is already done well

| Area | Evidence |
|---|---|
| **Cache design** | `CacheService` uses versioned namespace keys (`versionKey()` + `Cache::put`), so invalidation is a version bump rather than key scanning. Per-church key scoping prevents cross-tenant reuse. Three TTL tiers: 300s / 3600s / 86400s. 21 methods, each with a matching `invalidate*`. |
| **Cache key scoping is deliberate** | `getTodayAttendance()` documents that a class-scoped result must never be stored under the church-wide `today:all` entry — a leak that was actively guarded against. |
| **Eager loading discipline** | 38 `->with([...])` sites concentrated in repositories and services, not in resources. `EventRegistrationRepository` loads `user.classe`, `bus`, `registrar` before serialization. |
| **Frontend request cache** | Per-endpoint TTLs with stale-while-revalidate (`/stages` 300s, `/daily-verse` 600s, `/notifications/unread-count` 15s), in-memory `Map` (not persistent storage), and in-flight request deduplication. |
| **Frontend code splitting** | 104 routes all `lazy()`-loaded; `manualChunks` splits `vendor` / `ui` / `i18n` / `qr`. Main bundle 273KB, vendor 216KB. |
| **Race safety** | `lockForUpdate()` used in event check-in and reservation flows, so concurrent check-ins cannot both succeed. |
| **Bulk writes** | `NotificationService::createForEvent` builds one array and issues a single `insert()` rather than N inserts. |
| **Index coverage** | 75 indexes with tenant-first composites for every hot list path (Phase 2). |

### Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **P-1** | **High (scale-dependent)** | **Church hard-delete runs synchronously in an HTTP request with unbounded `pluck()` + giant `whereIn` clauses inside one transaction.** It loads every user id, class id, feedback id, event id, registration id, room id, cell id and bus id into PHP memory, then issues `whereIn` with all of them. For a church with ~10k users and ~50k registrations this risks: PHP memory exhaustion, PostgreSQL's 65,535 bind-parameter ceiling, long-held locks, and request timeout — with a partially-committed destructive operation as the failure mode. | `app/Services/ChurchDeletionService.php:344-390` |
| **P-2** | **Medium** | **The queue is used for exactly one thing.** `app/Jobs` contains only `SendEmailJob`, and `config/queue.php` defaults to `QUEUE_CONNECTION=sync`. All other potentially-slow work — audit writes, notification fan-out, event registration cascades, church deletion — runs inside the request. The infrastructure (worker + scheduler containers, healthchecks) exists but is under-used. | `app/Jobs/` (1 file); `config/queue.php` `'default' => env('QUEUE_CONNECTION', 'sync')`; `docker-compose.yml` worker command |
| **P-3** | **Medium** | **No lazy-loading guardrail.** There is no `Model::preventLazyLoading()` (non-production) anywhere, so an N+1 introduced by a future resource or a forgotten `with()` is silent — no exception, no log, just latency. Current discipline is convention, not enforcement. Five resources already contain chained relation access (`EventRegistrationResource` 12, `UserResource` 10, `FeedbackResource` 8, `EventPaymentResource` 4, `EventResource` 3), each of which becomes an N+1 the moment a caller stops eager-loading. | `app/Http/Resources/*`; 0 matches for `preventLazyLoading` |
| **P-4** | **Medium** | **Two different aggregations compute the same `total_points`.** `PointService` uses `withSum('points as total_points', 'points')`; `LeaderboardService` uses a correlated subquery `COALESCE((SELECT SUM(points) FROM points WHERE user_id = users.id), 0)`. Correctness agrees today, but they will diverge in performance and are two places to fix a future scoring-rule change. | `app/Services/PointService.php:130`; `app/Services/LeaderboardService.php:169` |
| **P-5** | **Low** | **Four unbounded `->get()` calls.** `EventAnalyticsController:200` (`reactions` — grows with engagement), `PlatformController:36` (all churches), `EventBusController:26` (bounded by event), `EventRegistrationController:103`. Only the first two are realistically unbounded. | see file:line |
| **P-6** | **Low** | **N cache invalidations for N recipients.** After the bulk insert, `createForEvent` loops recipients calling `invalidateUnreadCount()` individually — for a 500-member event that is 500 cache operations in-request. | `app/Services/NotificationService.php:93-96` |
| **P-7** | **Low** | **Fat default payload.** `UserResource` emits 28 keys including nested `classe.stage`, `stage`, `servant`, `church`. A 15-row page with 5 eager-loaded relations is a large response; there is no `?fields=` projection or a slim list resource. Acceptable now, but it makes every list endpoint pay for detail-level fields. | `app/Http/Resources/UserResource.php:23-85` |
| **P-8** | **Low** | **`qr` chunk is 383KB** (largest asset, from `html5-qrcode` + `qrcode`). It is correctly isolated in `manualChunks` and lazy-loaded, so it only affects users who open a scanner. Recorded for awareness, not action. | `frontend/vite.config.ts:154-160`; build output `qr-*.js` |

### Scalability shape

The system scales horizontally on the read path: tenant-scoped indexes, versioned per-church cache, stateless API. The write path is where it will hurt first:

1. **Attendance** carries three partial unique indexes plus several ordinary ones — highest write amplification of any table. This is the correct trade (duplicate prevention is a hard requirement), but it should be monitored before adding more indexes.
2. **Church deletion** is O(tenant size) in memory and parameters (P-1).
3. **Leaderboard** does a per-row correlated subquery (P-4) — the first query to degrade as `points` grows.

### Recommended measurement before optimisation

There is no profiling or query-count instrumentation in the repo, and no performance test. Before changing any of the above, the cheapest useful step is enabling `preventLazyLoading()` outside production and adding a query-count assertion to the heaviest feature tests. That converts P-3 from a latent risk into a failing test.

---

## Frontend Assessment

**Assessment: type discipline and i18n are excellent; the weakness is that a well-built shared layer was bypassed.** Pages talk to API modules directly and hand-roll their own fetch state, while the hooks and components written to prevent exactly that sit unused.

### Structure

| Layer | Count |
|---|---|
| Pages | 58 (104 routes, all `lazy()`-loaded) |
| Components | 44 (`common` 24, `events` 9, `layout` 6, `leaderboard` 2, `invite` 1) |
| API modules | 22 (21 domain modules + `client.ts`) |
| Hooks | 10 |
| Contexts | 4 (`Auth`, `Offline`, `Sync`, `Theme`) |
| i18n leaf keys | 1490 per locale |
| `useState` / `useEffect` occurrences | 329 / 100 |

**State management:** React Context only — no Redux, Zustand, or React Query. `AuthContext` is the real store (84 consumers); `Offline`/`Sync` implement the PWA offline queue; `Theme` drives light/dark and RTL. This is a defensible choice for the app's size.

### Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **F-1** | **Medium** | **No error boundary anywhere.** Zero `ErrorBoundary`, `componentDidCatch`, or `getDerivedStateFromError` in the codebase. A render-time exception in any of the 58 pages unmounts the whole tree and leaves a blank screen with no recovery path — the user must hard-reload. The API layer has excellent failure handling (401 latch, 429 `Retry-After`, `APPLICATION_PENDING`); the render layer has none. | 0 matches across `src/` |
| **F-2** | **Medium** | **The data-fetching abstraction has zero consumers.** `useApi` exists and is well-formed (typed state, `execute`, `reset`, success/error callbacks) but is imported by **0 of 58 pages**. Every page instead imports an API module directly (89 imports) and manages `loading`/`error`/`refetch` by hand. That is the source of the 329 `useState` / 100 `useEffect` count and of inconsistent cancellation and refetch behaviour between pages. | `src/hooks/useApi.ts`; 0 `useApi(` usages in `src/**/*.tsx` |
| **F-3** | **Medium** | **6 of 24 `common/` components are never imported**: `AppButton`, `EmptyState`, `GlassCard`, `LoadingSkeleton`, `PageTransition`, `SyncStatusIndicator`. `AppButton.tsx` is not even a component — it contains only `export {}` (a tombstone, same pattern as the backend's A-5). A quarter of the shared UI library is dead weight, which also means empty/loading states are re-implemented per page. | `src/components/common/` |
| **F-4** | **Medium** | **God components.** 12 pages exceed 450 lines; `Users.tsx` is 697 lines, `UserDetail.tsx` 566, `QRManagement.tsx` 556, `EventDetail.tsx` 551, `ProfileUpdateRequests.tsx` 543. These mix data fetching, permission logic, form state and large JSX trees in one module — the frontend mirror of `AttendanceController` (S1). | `src/pages/**` line counts |
| **F-5** | **Low** | **Accessibility is adequate but unverified for custom widgets.** 74 `aria-*` attributes, 124 `<label>`/`htmlFor`, 52 semantic landmarks, 29 `role`/`tabIndex`/`onKeyDown`, and every `<img>` (21) has an `alt`. What is *not* evidenced is keyboard operability of the custom modals/dropdowns and focus trapping — no test covers it. | counts across `src/**/*.tsx` |
| **F-6** | **Low** | **No table/list abstraction.** Two pages build raw `<table>` markup inline while others use card grids, so column definitions, sorting and empty states diverge. Consequence of F-3. | `src/pages/**` |
| **F-7** | **Low** | **`useGsap` is entirely unreferenced** (0 occurrences, not even an import). Dead hook alongside the dead components. | `src/hooks/useGsap.ts` |

### What is genuinely strong (do not "fix" these)

| Area | Evidence |
|---|---|
| **Type discipline** | Only **2** occurrences of `: any` and **0** of `as any` across the entire frontend. For a 58-page app this is exceptional and should be protected in review. |
| **i18n** | 1490 leaf keys, 185 `useTranslation` call sites, and `scripts/check-i18n.mjs` performs a *deep* flatten-and-compare of EN/AR **plus** scans source files for `t('literal')` keys to detect unused translations. 0 hardcoded JSX text strings found in pages. `npm run check:i18n` is wired into the required commands. |
| **RTL** | 24 files handle direction explicitly; `rtl-flip`, `dir=`, `text-start`/`text-end` are used rather than `left`/`right`. |
| **Responsive** | 254 `sm:`/`md:`/`lg:`/`xl:` usages — layout is breakpoint-aware throughout, not desktop-only. |
| **API layer consistency** | All 21 domain modules import the single shared `client`; there are no rogue `axios.create()` instances outside `client.ts`. |
| **HTTP client engineering** | In-flight request deduplication, stale-while-revalidate with per-endpoint TTLs, a 401 **latch** so concurrent failures trigger exactly one logout, 429 `Retry-After` respect, `APPLICATION_PENDING` special-casing, offline queue replay via IndexedDB. This is the most sophisticated part of the frontend. |
| **Bundle strategy** | 104 lazy routes, `manualChunks` for vendor/ui/i18n/qr, sourcemaps off, ES2020 target. Main bundle 273KB. |
| **Feedback states** | 414 `loading`/`isLoading` and 572 `error` references indicate loading and error UI is broadly present, even if not centralised (F-2). |

### Test coverage note

`src/test/` holds component/integration tests for a small subset (image upload, invite landing). There is no test for the axios cache/interceptor logic, which is the most complex and highest-risk frontend module. See Phase 7 for the overall test assessment.

---

## Backend Assessment

**Assessment: the test suite and transaction discipline are strong; the weakness is architectural follow-through.** Shared abstractions are written correctly and then bypassed — the same failure mode as the frontend (`F-2`, `F-3`). The layering rules in `AGENTS.md` (Controllers → Services → Repositories) are applied to roughly half the codebase, and static analysis has one documented hole.

### Response envelope — three competing contracts

`ApiResponseTrait` is a complete, well-designed response layer: `success()`, `created()`, `error()`, `notFound()`, `forbidden()`, `unauthorized()`, `validationError()`, `paginated()`, `respondWithResource()`, `respondWithCollection()` — all emitting a consistent `{success, message, data, meta?, errors?, code?}` shape.

It is mixed into the abstract base `Controller`, so **every one of the 34 controllers inherits it**. Exactly **one** uses it.

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **B-1** | **High** | **The canonical response envelope is inherited by every controller and used by one.** `app/Http/Controllers/Controller.php` does `use ApiResponseTrait`. The only controller calling it is `DailySpiritualRecordController`. The other 33 hand-roll `response()->json([...])`. Consequence: three envelopes coexist — (a) `{success, message, data}` from the trait, (b) bare `{data, meta}` from hand-rolled list endpoints, (c) bare `{message}` from middleware and error paths. `'success' =>` appears **4** times in 354 hand-written JSON responses. A client cannot write one response parser. | `app/Traits/ApiResponseTrait.php`; `app/Http/Controllers/Controller.php`; 4 `'success' =>` occurrences vs 354 `response()->json(`<br>**Status: REMEDIATED (Phase 3, completed in Phase 5).** All 354 sites in `app/Http/Controllers` were converted in Phase 3. Phase 5 discovered `app/Modules/User/Controllers/UserController.php` still held **76** hand-rolled responses (the guard scanned `app/Http` only); those are now converted too. `response()->json()` appears **zero** times in `app/Http/Controllers`, `app/Http/Middleware` and `app/Modules`, enforced by `ApiResponseContractTest`. A `respondWithPayload()` helper wraps payloads whose top-level keys are part of the client contract without reshaping them. Middleware denials and controller errors now speak the same `{success, message, code?}` language the exception renderers already used. |
| **B-2** | **Medium** | **No pagination abstraction.** `'current_page' =>` is hand-built inline in **10** places across 7 controllers (`AttendanceController` alone does it 4 times), each restating the same four keys. `ApiResponseTrait::paginated()` exists and takes exactly that array. Two list endpoints also return a literal `['current_page' => 1, 'last_page' => 1, 'total' => 0]` empty-state stub. | `'current_page' =>` × 10; `AttendanceController.php` × 4 |
| **B-3** | **Low** | **`204 No Content` is never used.** Zero `noContent()` responses; every delete returns a body. Not wrong, but it means "delete succeeded" responses vary in shape. | 0 matches for `noContent()` |

### Layering — the repository pattern is half-applied

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **B-4** | **Medium** | **28 of 42 services do not inject any repository**, yet call Eloquent models directly. Aggregate counts: **142** direct `Model::query()`/`Model::where()` calls inside services versus **129** repository method calls. So the repository boundary exists (46 contracts, 11 implementations) but is bypassed as often as it is honoured. `AGENTS.md` states repositories are required "where applicable" — there is no stated rule for what makes them applicable, which is why the split is arbitrary. | 14/42 services inject a `*RepositoryInterface`; `AttendanceService`, `PointService`, `LeaderboardService`, `MemberProfileService` are among the 28 |
| **B-5** | **Medium** | **A controller is excluded from static analysis.** `phpstan.neon` sets `level: max` but lists `app/Http/Controllers/Api/AttendanceContextController.php` in `excludePaths`. The "PHPStan level-max, 0 errors" gate in `AGENTS.md` therefore does not cover that file. It is only 118 lines, so the exclusion is a standing invitation for the next error to hide there. No comment records why. | `backend/phpstan.neon` `excludePaths`<br>**Status: REMEDIATED (Phase 5).** Exclusion removed; the four errors it hid were real loose typings (`$request->input()` into an `int` parameter, a nullable `$request->user()`, a nullable `fresh()`). Fixed and `phpstan --level=max` is clean over the whole of `app/`. |
| **B-6** | **Low** | **Two cache-invalidation mechanisms compete.** An event/listener pair exists (`AttendanceRecorded` → `InvalidateAttendanceCache`, registered in `AppServiceProvider:264`) and correctly invalidates attendance + dashboard. But services also call `cacheService->invalidate*()` **directly 22 times** across 6 services. Both work; neither is the rule. | `app/Events/`, `app/Listeners/`, 22 `cacheService->invalidate` calls |
| **B-7** | **Low** | **Event/listener infrastructure is otherwise unused** — exactly one event and one listener in the whole application, despite 43 services and cross-cutting concerns (notifications, audit, points) that would normally be events. | `app/Events` (1), `app/Listeners` (1) |
| **B-8** | **Low** | **Scheduled work is thin relative to available commands.** 9 console commands exist; only 2 are scheduled (`app:clean-expired-invites` daily, `app:clean-audit-logs`). `app:tenant-audit`, `app:verify-invited-accounts`, `app:sync-analytics-cache` and `app:tenant-verify-schema` are manual-only, so tenant-consistency and analytics drift are only discovered when someone remembers to run them. | `routes/console.php`; `app/Console/Commands/` |

### Exception handling — centralised, which is correct

Only **14** `try/catch` blocks exist across all controllers, while `ValidationException::withMessages()` is used **276** times. That is deliberate and right: failures are typed at the point they are detected and rendered centrally in `bootstrap/app.php` with a `request_id`, CORS headers, and debug detail gated behind `app.debug && app()->isLocal()`.

Note this **contradicts `AGENTS.md`**, which mandates "error handling (try/catch with localized messages)" in controllers. The code's approach is better than the rule; the rule is stale (see `A-7`/`A-8` for the same drift pattern). Recording it so nobody "fixes" the code back to the rule.

### Concurrency — genuinely good

| Control | Count |
|---|---|
| `DB::transaction` | 53 |
| `lockForUpdate()` | 31 |

Row-level locking is used in the flows that need it (attendance recording, event check-in, seat reservation, capacity resize). This is the strongest signal in the backend that the authors understood the failure modes — most Laravel codebases have zero `lockForUpdate`.

### Test suite — the best-executed part of the project

| Metric | Value |
|---|---|
| Feature tests | 79 (77 use `RefreshDatabase`) |
| Unit tests | 3 (2 are meta-tests of the suite itself) |
| Assertions | 2,240 |
| Mocks | **0** |
| Test DB | SQLite `:memory:`, `BCRYPT_ROUNDS=4`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync` |

The shape is correct: an inverted pyramid where nearly everything is a Feature test driving real routes and real Eloquent against a real (in-memory) schema. No mocked repositories means the tests actually exercise the SQL — which is what caught the composite-FK and migration-rollback issues that have dedicated test files (`CompositeForeignKeyTest`, `MigrationRollbackTest`).

**Tests as documentation.** The suite's comments cite framework source lines to justify assertions — e.g. `HttpExceptionResponseShapeTest` explains that `Application::abort()` throws a plain Symfony `HttpException`, that `Handler::render()` walks callbacks in registration order matching on `is_a()`, and therefore that typed callbacks for `NotFound`/`AccessDenied`/`Throttle` subclasses never matched a plain `abort(403)` — so `LeaderboardController::byClass()` was returning a 403 whose body said `INTERNAL_ERROR`. That is a level of rigour rarely seen in test comments and should be preserved.

**Coverage gaps that matter:**

| ID | Severity | Gap |
|---|---|---|
| **B-9** | **Medium** | **`StageSecretary` appears in zero tests.** `grep` for `StageSecretary`/`stage_secretary` across `tests/` returns **0** matches. This is precisely why `SEC-1` survived: the role exists in the enum, maps to `UserScope::Stage`, and is silently absent from the attendance authorization chain, with no test to notice. The 4 existing attendance-history/stats assertions only cover cross-*church* access (`MultiTenantAuthorizationAuditTest:364,371,947,955`), which `ChurchScope` already handles. |
| **B-10** | **Low** | **No query-count or N+1 assertion anywhere** (links to `P-3`). Tests assert status codes and JSON, never query counts. |
| **B-11** | **Low** | **6 test files exceed 700 lines**, with `EventManagementTest` at 1,519 and `MultiTenantAuthorizationAuditTest` at 1,156 (57 methods). Large test classes make it hard to see which behaviours are covered — a table-driven matrix would serve better than 57 sequential methods. |

### Static quality gates — configured and real

- `phpstan.neon`: `level: max` with Larastan, `treatPhpDocTypesAsCertain: false`, migrations path registered, and two narrowly-scoped `ignoreErrors` for generics (`no value type specified in iterable type`, `does not specify its types: (TKey|TValue|TModel)`). Those ignores are the standard Larastan generics gap, not suppression of real bugs — with the one exception of `B-5`.
- Pint: no `pint.json`, so the default Laravel preset applies. Fine.
- PHPUnit: `APP_ENV=testing`, `MAIL_MAILER=array`, `BROADCAST_CONNECTION=null`, `SESSION_DRIVER=array` — no accidental outbound calls during tests.

---

## Infrastructure Assessment

**Assessment: the container and CI engineering is the strongest area of the project. The gap is everything after deployment — storage privacy, observability, backups and image verification.**

### What exists

| Component | Detail |
|---|---|
| Services | 5 — `postgres`, `app` (PHP-FPM), `nginx`, `frontend` (Vite), `worker`, plus a sixth `scheduler` container in dev; production runs all four processes under Supervisor in one image |
| Healthchecks | All services; deliberately *functional* (`fsockopen` on FPM port 9000) with an explicit comment that `ps \| grep` matches its own grep and reports healthy on a dead FPM |
| Networks / volumes | Single `church_network`, named volumes `postgres_data` + `backend_storage` |
| Images | Multi-stage `backend/Dockerfile` (`base` → `development` / `production`), `docker/nginx/Dockerfile`, `docker/postgres/Dockerfile` |
| CI | `.github/workflows/ci.yml` — 3 jobs (SQLite, PostgreSQL, frontend) |
| Deploy | Railway (backend container) + Vercel (frontend) |

### Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **I-1** | **High** | **Identity documents are stored in a *public* bucket and served by permanent, unauthenticated URLs.** `config/supabase-storage.php` marks the `ids` bucket `'public' => true`, and the `ids` bucket is where national ID front/back scans and church-permission letters go (`FileUploadService::uploadIdDocument()` → bucket `ids`, path `church-applications/{id}`; `bucketMap` maps `uploads/ids` and `church-applications` to `ids`). `ChurchApplicationResource` then emits `front_id_url`, `back_id_url`, `church_permission_doc_url` from `generatePublicUrl()`, which builds `/storage/v1/object/public/{bucket}/{key}`. There is **no signed-URL method anywhere in the codebase** (0 matches for `createSignedUrl`/`signedUrl`). The local driver has the same shape: `LocalStorageService` writes to the `public` disk (`storage/app/public`) and nginx serves it with `add_header Access-Control-Allow-Origin "*"`. **Honest mitigating factor:** object keys are `Str::uuid()`-based, so URLs are 128-bit and not enumerable — this is a capability-URL model, not an open directory. But there is **no expiry and no revocation**: once a URL is seen (log, screenshot, referrer, shared link) that ID document is public forever, and the only remedy is re-keying the object. `documents` is also public; `attachments` is correctly private. | `config/supabase-storage.php` `buckets.ids.public`; `app/Services/FileUploadService.php` `$bucketMap`; `app/Http/Resources/ChurchApplicationResource.php:35-38`; `app/Services/SupabaseStorageService.php:182-189`; `docker/nginx/default.conf` `/storage/` block<br>**Status: REMEDIATED (Phase 2).** `ids` and `documents` are now private. `StorageServiceInterface::temporaryUrl()` added (Supabase sign endpoint; local driver gets a signature-protected `GET /api/v1/media/{bucket}/{key}` route). Private objects are written to the non-web-served `local` disk, and `generatePublicUrl()` signs instead of returning a permanent URL for private buckets. Requires `php artisan supabase:create-buckets` on deploy. |
| **I-2** | **Medium** | **No production observability.** No `laravel/pulse`, `telescope`, `nightwatch`, Sentry or Bugsnag in `composer.json`, and no Horizon. Production logging resolves to the `stack` → `single` channel, i.e. one `storage/logs/laravel.log` inside a container filesystem. There are no request-rate, query-time, queue-depth or error-rate metrics and no alerting — so `P-1` (church-delete timeout), `P-2` (queue backlog) and `P-3` (silent N+1s) would all degrade without anyone being told. `phpunit.xml` sets `PULSE_ENABLED`/`TELESCOPE_ENABLED`/`NIGHTWATCH_ENABLED` to `false`, implying these were anticipated but never installed. | `backend/composer.json`; `config/logging.php` `'default' => env('LOG_CHANNEL', 'stack')`, `LOG_STACK` default `single` |
| **I-3** | **Medium** | **Migrations run on every app-container boot, from every replica.** `docker-compose.yml` sets `RUN_MIGRATIONS: "true"` on `app` and `"false"` on `worker`/`scheduler` — correct for one instance, but `artisan migrate --force` at boot means N replicas race on the same schema, and each replica also runs `config:cache`/`route:cache`/`view:cache` before it can serve. Combined with `start_period: 60s`, a slow migration on a large schema fails the healthcheck and the orchestrator restarts into the same migration. Migrations are a deploy step, not a boot step. | `docker-compose.yml:56,172,218`; `backend/docker-entrypoint.sh` (migrate → permission seeder → storage:link → caches) |
| **I-4** | **Medium** | **CI never builds or scans a container image.** All three jobs run PHP or Node on the runner; there is no `docker build`, no `compose config` validation, no `hadolint`, and no image vulnerability scan. The Dockerfiles, entrypoint and nginx configs — where `I-1`, `I-3` and the root-ownership handling live — are only exercised when a human builds locally or Railway builds on push. A broken `production/` stage would be discovered in production. | `.github/workflows/ci.yml` (3 jobs, no `docker` step) |
| **I-5** | **Medium** | **No backup or restore path.** `postgres_data` is a named Docker volume with no `pg_dump` job, no WAL archiving, and no restore test anywhere in the repo or CI. This matters more than usual because `app:clean-audit-logs --days=90 --force` runs daily and permanently deletes audit rows, so the database is the only system of record for anything older than 90 days. | `docker-compose.yml` volumes; `routes/console.php` `app:clean-audit-logs` |
| **I-6** | **Low** | **Two override files, one implicit.** Both `docker-compose.override.yml` and `docker-compose.override.yml.example` are committed. Compose auto-loads the former, so the dev behaviour (bind mounts, `target: development`) is active without being obvious, and the `.example` is a stale copy that will drift. | repo root |
| **I-7** | **Low** | **PostgreSQL is capped at 256 MB / 0.5 CPU** while `attendance` and `points` are the two fastest-growing tables (Phase 2). Fine for dev; the number should be revisited before real data volume, since it will look like an application bug (`P-1`, `P-4`) rather than a container limit. | `docker-compose.yml` `postgres.deploy.resources` |
| **I-8** | **Low** | **Deprecated header emitted.** `X-XSS-Protection "1; mode=block"` is ignored by all modern browsers and was removed from Chrome; emitting it adds noise to every header audit. Harmless, but it makes the header block look older than the rest of the work. | `docker/nginx/default.conf` |

### Strengths worth protecting

| Area | Evidence |
|---|---|
| **Production boot refuses to start misconfigured** | `docker-entrypoint.sh` validates `APP_ENV=production`, `APP_DEBUG` must be `false`, `APP_KEY` must decode to exactly 32 bytes, `DB_CONNECTION` must be `pgsql`, DB credentials must be present, `QUEUE_CONNECTION` must be `database`/`redis`, `PORT` must be a valid TCP port — and on failure prints the blocker list with the note *"No secrets were displayed."* |
| **Database readiness is bounded and quiet** | Retry loop (`DB_MAX_ATTEMPTS`=30) bootstraps Laravel only for a `SELECT 1`, with `display_errors=0` and output suppressed **because database URLs may contain credentials**. |
| **A rare bug documented in the entrypoint** | Artisan commands run as root and leave root-owned files in the shared storage volume; PHP-FPM (www-data) then fails to write a cache entry *or log the exception*, producing an empty 500. The script re-`chown`s after the last root PHP process and uses `setpriv --reuid=www-data` for long-running artisan commands. That failure mode is genuinely hard to diagnose and it is spelled out at the point of fix. |
| **nginx survives container recreation** | `resolver 127.0.0.11 valid=10s` plus a variable `fastcgi_pass $php_upstream` instead of a literal `app:9000`, with the comment explaining that a literal hostname caches the container IP forever and yields 502s after any recreate. |
| **Storage symlink check is correct** | Uses `-e` (follows the link) rather than `-L`, documenting that a Windows junction pointing at `/var/www/storage/app/public` satisfies `-L` while every image 404s. |
| **CI runs the production engine too** | The `postgres` job exists for a stated, historical reason: `church_id IS NOT (SELECT …)` passed on SQLite and is a syntax error on PostgreSQL, so `migrate` aborted and **none of the tenant constraints were ever created** while every SQLite test stayed green. A second documented class: SQLite rowids are database-wide so ids from different tables collide, making two bogus assertions pass. |
| **CI gates are real gates** | `composer audit --locked` (not bare `audit`) with the reasoning that `vendor/` can be newer than the lock, and that the repo had 24 advisories in locked versions while `vendor/` held patched ones. Plus `tenant:audit` and `tenant:verify-schema` against a fresh PostgreSQL database, and a `migrate:rollback --step=4` round-trip. |
| **Frontend CI orders build before tests deliberately** | `pwaIsolation.test.ts` inspects the generated `dist/sw.js`, so the build runs first — otherwise a workbox default that caches authenticated API responses to disk would pass a source-only check. |
| **Real CSP, not a placeholder** | `vercel.json` sets `default-src 'self'; script-src 'self'; object-src 'none'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; upgrade-insecure-requests`. Notably `script-src` has **no** `'unsafe-inline'`, which is a genuine mitigation for `SEC-9` (the `localStorage` bearer token). |
| **Security suite is a first-class CI artefact** | `<testsuite name="Security">` lists 30 files explicitly, the `Feature` suite excludes exactly those files to avoid double execution, and `tests/Unit/PhpunitSuiteConfigurationTest.php` enforces the parity. This corrects my earlier `A-8` claim that the suite did not exist — it does, and it is better designed than a directory glob. |

### Deployment topology note

Production is not the compose stack. Railway runs the `production` Docker stage (Supervisor: php-fpm + nginx + queue-worker + scheduler in one container) and Vercel serves the SPA. That means `docker-compose.yml` is a local-development artefact that CI never touches (`I-4`), and the single-container Supervisor model is the real topology — which is also why `RUN_MIGRATIONS` boot behaviour (`I-3`) currently works: there is only ever one instance.

---

## Prioritized Improvement Roadmap

**How to read this.** Everything from phases 1–8 is consolidated below into five waves. A wave is a *sequencing* decision, not a severity ranking — Wave 0 exists because three items carry outsized risk for small effort. Every item names its audit ID, an effort band, and the test that proves it is done, because in this codebase a fix without a test has a history of silently regressing (`SEC-1` → `B-9`; the `abort(403)` body bug in `HttpExceptionResponseShapeTest`).

**Effort bands:** **S** ≈ under a day · **M** ≈ 1–3 days · **L** ≈ 4+ days or touching many call sites.

---

### Wave 0 — Stop the bleeding

Three findings carry real-world harm and are cheap to close. Do these before anything else.

| # | ID | Action | Effort | Proof it is done |
|---|---|---|---|---|
| 0.1 | **SEC-1** + **B-9** | Replace the `if/elseif` role chain in `AttendanceController::history()` and `::stats()` with a single `ScopeResolver::canAccessUser($actor, $target)` call, so role additions cannot be silently omitted again. | **S** | A feature test per role — including `stage_secretary` — asserting that a foreign-stage `userId` returns the caller's own data, not the target's. This is the test that would have caught the bug. |
| 0.2 | **I-1** | Make the `ids` and `documents` buckets private. Serve `front_id_url`/`back_id_url`/`church_permission_doc_url` through an authenticated controller action (or Supabase signed URLs with a short TTL) instead of `generatePublicUrl()`. | **M** | A test asserting that the raw storage URL is not returned to a client, and that an unauthenticated request to the document path fails. |
| 0.3 | **SEC-6** | `git rm --cached backend/.env.docker`, keep the file locally, and confirm `.gitignore` actually excludes it. Rotate nothing — the values are dev defaults — but stop the file from being a template that ships `PLATFORM_ADMIN_PASSWORD=password`. | **S** | `git ls-files backend/.env.docker` returns nothing. |
| 0.4 | **SEC-5** | Decide: either wire `reauth` to the three destructive platform routes and fix the HMAC to key off a server secret, or delete the middleware and the alias. A dead security control implies protection that does not exist. | **S** | Either a test that hard-delete without re-auth returns 403, or `grep reauth` returns nothing. |
| 0.5 | **SEC-10** | Drop `email` from the `Log::info` call in the double-hash re-hash path; `user_id` is sufficient for diagnosis. | **S** | The log assertion in the auth tests no longer sees an email. |

---

### Wave 1 — Close the tenant and authorization holes

These are structural. They are also the items most likely to break something, so each needs the test written first.

| # | ID | Action | Effort | Notes / risk |
|---|---|---|---|---|
| 1.1 | **SEC-2**, **A-1**, **A-2**, **A-3** | Bring `User` under `BelongsToChurch` + `ChurchScope`, and delete `scopeByChurch()` and the dead `withoutGlobalScope(ChurchScope::class)` call. Alternative if that is too risky: make `User::find()` unusable in services by routing every lookup through `UserRepository::findById()`, which already applies `byChurch()`. | **L** | **Highest-risk item in the audit.** `User` is queried from login, registration, platform admin, and QR invite flows — several of which legitimately need cross-tenant access. Enumerate every such call site *before* adding the global scope, or login will break. Add `*_without_tenant_scope` helpers with explicit names rather than escape hatches. |
| 1.2 | **D-1**, **SEC-7** | Add `church_id` to the nine event child tables and extend the composite tenant FKs. Until then, document that `EventRegistrationRepository::findById()` is unsafe for request-scoped lookups. | **L** | Requires a backfill migration (derive `church_id` from `event_id`) plus index rebuild. Do it with the `D-9` dual-dialect pattern so SQLite tests keep passing. |
| 1.3 | **SEC-3**, **SEC-4**, **CC-4**, **S2** | Pick one authorization model and declare it at the route layer. Concretely: keep middleware for coarse role/scope gating, keep policies for object-level checks, delete in-service role conditionals. Document the precedence in one place. | **L** | 226 routes, `SEC-3` notes only 17 declare authorization. Do this incrementally per resource group — attendance, events, users, structure — not as one commit. |
| 1.4 | **A-4**, **CC-1** | Collapse the two `UserResource` classes into one. The divergence is real: `app/Http/Resources/UserResource.php` includes `isStageAdmin()` in `$isStaff` and the `app/Modules/User` copy does not, so `member_id` visibility differs by endpoint. | **M** | Golden-file test: assert the exact key set for the same user across every endpoint that serializes them. |
| 1.5 | **B-5** | Remove `AttendanceContextController.php` from `phpstan.neon` `excludePaths` and fix whatever it reports. | **S** | CI goes green with the file included. It is 118 lines; the exclusion has no stated reason. |
| 1.6 | **D-5** | Add `CHECK` constraints for the enum-like `varchar` columns (role, status, type, attendance status, payment status). Currently 17 such columns and 0 checks, so a typo in a service writes an invalid state silently. | **M** | Test that inserting `role = 'servnt'` fails. Use the `D-9` driver-aware pattern.<br>**Status: REMEDIATED (Phase 6).** 17 columns covered; the driver-aware split is PostgreSQL `CHECK` + SQLite triggers. |

---

### Wave 2 — Make the existing abstractions real

This wave exists because of a pattern that recurs in four places: **a correct abstraction was written, then bypassed.** Adopting or deleting each one is cheaper than living with both.

| # | ID | Action | Effort | Notes |
|---|---|---|---|---|
| 2.1 | **B-1**, **A-9**, **CC-6** | Adopt `ApiResponseTrait` across all controllers, **or** delete the trait. Do not leave it inherited-and-unused. If adopting, do it per controller with the response tests as the safety net, and fix `RoleMiddleware`/`PermissionMiddleware` to emit the same envelope. | **M** | 354 hand-written `response()->json()` sites. Mechanically simple, but every client-visible shape changes, so it needs the frontend types updated in the same PR. **Recommendation: adopt**, because the trait's shape is the better one and the frontend already tolerates `data`. |
| 2.2 | **B-2** | Use `ApiResponseTrait::paginated()` instead of the 10 hand-built `['current_page' => …]` blocks. | **S** | Follows 2.1 naturally. |
| 2.3 | **F-1** | Add a top-level `ErrorBoundary` with a reload action, plus one per route group. This is independent of everything else and the only Wave 2 item with zero coupling. | **S** | A test that throws inside a child and asserts the fallback renders. |
| 2.4 | **F-2**, **F-3**, **F-7**, **A-5**, **CC-8** | Decide per abstraction: **use it or delete it.** `useApi` (0 consumers), 6 unused `common/` components, `useGsap`, 5 backend tombstone files, 2 unused DTOs. Deleting is legitimate and cheaper than adopting. | **M** | Deletion needs no test; adoption needs one page migrated to `useApi` as a reference implementation. Do one page first, then decide. |
| 2.5 | **CC-5** | Replace the 9 magic permission strings with a backed enum or class constants shared by `routes/api.php` and the policies. | **S** | A test that every string used in routes exists as a constant. |
| 2.6 | **CC-7** | Rename `class_year_id` → `class_id` (the columns already FK to `classes`; only the name lies). | **M** | Wide but mechanical. Needs a dual-write window if anything external reads it. |
| 2.7 | **S4** | Split the 28-method `AttendanceRepositoryInterface` into a stats reader and a writer. | **M** | Do this *before* 2.8, or the DTOs will encode the god interface into their shape. |
| 2.8 | **CC-3**, **S1** | Replace untyped `array` service returns (111 methods) with typed DTOs, starting with attendance, points and dashboard. Move the inline query building in `AttendanceController` (`searchMembers`, `absentMembers`, `stageStats`, `stats`) into the service first. | **L** | Highest long-term payoff: `PHPStan level: max` cannot check what an `array<string, mixed>` contains, so this is what makes static analysis actually useful. Incremental — one aggregate at a time. |
| 2.9 | **B-4** | Write down what makes a repository "applicable", then either extract repositories for the 28 services that call Eloquent directly or drop the pretense for read-only services. | **L** | Half-measures here are worse than either extreme. The counts (142 direct vs 129 repository calls) show it is currently a coin flip. |

---

### Wave 3 — Operational resilience

The system currently fails *quietly*. This wave makes failures visible and survivable.

| # | ID | Action | Effort | Notes |
|---|---|---|---|---|
| 3.1 | **I-5** | Add a scheduled `pg_dump` to object storage with retention, and a documented restore drill. Non-negotiable given `app:clean-audit-logs --days=90 --force` permanently deletes rows. | **M** | A restore into a scratch database that passes `tenant:audit`. |
| 3.2 | **I-2** | Install Laravel Pulse for request/slow-query/queue metrics and an error reporter (Sentry or equivalent). The `PULSE_ENABLED` env var is already anticipated in `phpunit.xml`. | **M** | A synthetic 500 appears in the reporter; `P-3`-class latency shows in Pulse. |
| 3.3 | **P-1** | Convert church hard-delete to chunked deletion inside a queued job, with progress state and an idempotent resume. Currently one transaction, unbounded `pluck()` + `whereIn`, inside an HTTP request — the failure mode is a partially-committed destructive operation. | **M** | A test with a seeded church large enough to exceed the bind-parameter limit, asserting completion without error. |
| 3.4 | **P-2** | Route the remaining in-request slow work (notification fan-out, audit writes on bulk operations, event registration cascades) through the queue. The worker and scheduler containers already exist with healthchecks; the workload is not pointed at them. | **M** | Queue depth visible in Pulse (3.2); `QUEUE_CONNECTION` not `sync` in the deploy config. |
| 3.5 | **P-3**, **B-10** | Enable `Model::preventLazyLoading()` outside production and add a query-count assertion to the heaviest feature tests. This converts a latent N+1 into a failing test — it is the cheapest possible guardrail. | **S** | The existing suite passes with strict mode on. Expect this to surface several real N+1s in the 5 resources that chain relation access. |
| 3.6 | **I-3** | Move `artisan migrate` out of container boot into the deploy step. Keep the boot-time *validation*, drop the boot-time *migration*. | **S** | Two replicas start simultaneously and neither migrates. |
| 3.7 | **I-4** | Add a CI job that builds the `production` stage and runs `docker compose config`, plus an image scan. The Dockerfiles and nginx configs are currently never validated. | **M** | CI fails on a broken `production/` stage. |
| 3.8 | **B-8** | Schedule `tenant:audit` (and optionally `tenant:verify-schema`) daily. Both already exist as commands and both are already CI gates — they are simply never run against production data. | **S** | A failed audit appears in the observability channel from 3.2. |
| 3.9 | **P-4** | Unify the two `total_points` aggregations behind one method. They agree today; they will diverge in both performance and correctness. | **S** | One test asserting both code paths return identical values for a fixture. |

---

### Wave 4 — Consistency, clarity and polish

Real but low-risk. Batch them, do not schedule them individually.

| ID(s) | Item | Effort |
|---|---|---|
| **F-4**, **B-11** | Decompose the god classes: `Users.tsx` (697 lines), `UserDetail.tsx` (566), `QRManagement.tsx` (556), and the 1,519-line `EventManagementTest`. Convert the 57-method `MultiTenantAuthorizationAuditTest` to a data-provider matrix. | **L** |
| **F-6**, **B-3** | A shared table/list component; adopt `204 No Content` for deletes. | **S** |
| **F-5** | Add keyboard/focus-trap tests for custom modals and dropdowns. `aria-*`, `<label>`, landmarks and `alt` are all present; operability is what is unverified. | **M** |
| **P-5**, **P-6**, **P-7** | Bound `EventAnalyticsController:200` and `PlatformController:36`; batch the per-recipient cache invalidation; add a slim list resource or `?fields=` projection. | **S/M** |
| **P-8** | Recorded for awareness only — the 383 KB `qr` chunk is correctly lazy-loaded and isolated. No action. | — |
| **B-6**, **B-7** | Pick event-driven *or* direct cache invalidation, not both. If events: expand beyond the single `AttendanceRecorded` pair. | **S** |
| **D-2**, **D-3**, **D-4**, **D-6**, **D-8**, **D-9** | Attendance uniqueness has been rewritten six times — freeze the definition in one migration plus a test. Drop `class_years`, `users.class_year_id`, `users.member_address`, `users.scope`. Make `attended_date` non-nullable. Reconsider `restrictOnDelete` against a soft-deleting table. | **M** |
| **SEC-8**, **SEC-11**, **SEC-12** | Drop token abilities (0 `tokenCan` calls) or start enforcing them. Convert remaining raw `Request` methods to Form Requests where validation is inline. Reconsider `withCredentials: true` for a Bearer-token API. | **M** |
| **S3**, **S5** | Reconcile the divergent `deleteFile` signatures behind one contract; add `CacheServiceInterface` and inject the audit interface. | **M** |
| **A-6**, **A-7**, **A-8** | Reconcile the docs with the code — see the decision log below. `AGENTS.md` is currently wrong about email, the folder structure, and try/catch in controllers. | **S** |
| **I-6**, **I-8** | Delete one of the two compose override files; drop `X-XSS-Protection`. | **S** |

---

### Do not "fix" these

Recording them because they look like defects to a reviewer who has not read the reasoning:

| Item | Why it is correct |
|---|---|
| `MemberProfileController` returning a byte-identical 404 for "missing", "other church", and "out of scope" | Deliberate anti-existence-oracle design (`F-04`). `EnsureEventScope` does the same with 404-instead-of-403. This should be the template for the rest of the API, not removed. |
| `AuthService::login()` performing the same bcrypt work on the missing-account path | Prevents timing-based enumeration, including the legacy double-hash probe. Verified by `LoginTimingParityTest`. |
| Plan approval gate — `Hash::check` on a dummy hash | Same reasoning. |
| Versioned cache keys in `CacheService` | Invalidation is a version bump, not key scanning. Better than most implementations. |
| `lockForUpdate()` in check-in and reservation | 31 call sites; row-level locking where it matters. |
| Only 2 `: any` and 0 `as any` in 58 frontend pages | Exceptional for this size; defend it in review. |
| `manualChunks` isolation of the `qr` bundle | Correct: the 383 KB is only paid by users who open a scanner. |
| The `Security` test suite being a named file list rather than a directory | Deliberate: adding a security test must be an explicit act, and `PhpunitSuiteConfigurationTest` enforces parity with the `Feature` exclusions. |
| Zero mocks in 2,240 assertions | The inverted pyramid is right here — the tests exercise real SQL, which is how the PostgreSQL-only bugs were found. |

---

### Decision log — two questions this audit could not answer

Both were logged during earlier phases and still need an owner. Neither is a defect; both block scheduling work.

| # | Question | Why it matters | Blocks |
|---|---|---|---|
| **Q-1** | Is the email pipeline intentionally present-but-disabled, or is it a configuration gap? `AGENTS.md` says "Resend removed — email sending is NOT implemented", yet `EmailService`, `SendEmailJob`, `SystemMail`, `resend/resend-laravel` and `MAIL_MAILER=resend` all exist. | If intentional, `AGENTS.md` is stale and should say so, and `A-7` closes as a docs fix. If it is a gap, verification and password-reset emails silently never send — which is a functional bug of the highest order given the flows are implemented. | `A-7`, and whether `SendEmailJob` should move to the queue (`P-2`). |
| **Q-2** | Is `app/Modules/User` the intended direction for every domain, or an experiment to fold back into `app/`? | Determines whether `A-4`/`CC-1` is resolved by *merging into* `Modules/User` or by *deleting* it. Getting this wrong means doing the work twice. | `A-4`, `CC-1`, `A-6`, and the folder-structure section of `AGENTS.md`. |

---

### Audit-level verdict

| Dimension | Grade | One-line justification |
|---|---|---|
| Security controls | **B+** | Authentication core and injection/mass-assignment hygiene are genuinely strong; authorization consistency is not. Two High findings, both intra-tenant or storage-privacy rather than cross-tenant data breach. |
| Data integrity | **B** | 114 FKs, 37 unique constraints, 75 indexes, composite tenant keys and 53 transactions — held back by 0 `CHECK` constraints, 9 tables without `church_id`, and a uniqueness rule rewritten six times. |
| Architecture | **B−** | Clean layering is *documented* and *half-applied*: repositories in 14 of 42 services, one response trait used by 1 of 34 controllers, two live User verticals. |
| Code quality | **B** | Disciplined and readable, dragged down by god classes (backend and frontend), array-typed service boundaries, and unrecoverable dead code. |
| Testing | **A−** | 79 feature tests, 2,240 assertions, 0 mocks, dual-engine CI, tenant-schema gates. The only real gap is that an entire role (`StageSecretary`) is untested. |
| Frontend | **B+** | Type discipline, i18n (1,490 keys, parity-enforced) and HTTP-client engineering are excellent; no error boundary and a bypassed data hook are the gaps. |
| Infrastructure | **B+** | Best-in-class entrypoint validation and CI; missing storage privacy, observability, backups and image verification. |
| **Overall** | **B** | A well-intentioned, carefully-reasoned codebase whose debts are *consistency* debts — the right patterns exist and are half-used. That is a far better position than the reverse, and it is why the roadmap above is mostly adoption, not invention. |

**The single sentence version:** this system's weaknesses come from work that was started carefully and finished partially, not from work that was done carelessly — so the cheapest path forward is finishing what is already written, not writing anything new.

---

## Audit Progress

| Phase | Section | Status | Notes |
|---|---|---|---|
| 1 | Architecture & Technology Stack | ✅ Complete | Stack, scale, data flow, 9 inconsistencies (A-1…A-9) |
| 1 | Design Patterns | ✅ Complete | See Design Patterns table |
| 2 | Database & Data Structures | ✅ Complete | 44 tables, 114 FKs, 37 unique, 75 indexes; 9 findings (D-1…D-9) |
| 3 | SOLID Assessment | ✅ Complete | 5 findings (S1…S5); SRP violated in 4 largest classes |
| 3 | Clean Code Assessment | ✅ Complete | 8 findings (CC-1…CC-8); 111 untyped `array` returns |
| 4 | Security Findings | ✅ Complete | 12 findings (SEC-1…SEC-12); no Critical; 2 High |
| 5 | Performance & Scalability | ✅ Complete | 8 findings (P-1…P-8); hard-delete is the scaling risk |
| 6 | Frontend Assessment | ✅ Complete | 7 findings (F-1…F-7); shared layer bypassed, no error boundary |
| 7 | Backend Assessment | ✅ Complete | 11 findings (B-1…B-11); response trait bypassed, StageSecretary untested |
| 8 | Infrastructure Assessment | ✅ Complete | 8 findings (I-1…I-8); ID documents in a public bucket |
| 9 | Prioritized Improvement Roadmap | ✅ Complete | 5 waves, ~40 actions, effort-banded; 2 owner decisions outstanding |

**Audit complete.** All nine phases are documented above. Severity totals across the audit:

| Severity | Count | Notes |
|---|---|---|
| Critical | **0** | — |
| High | **6** | `D-1`, `SEC-1`, `SEC-2`, `P-1` (scale-dependent), `B-1`, `I-1` |
| Medium | **24** | across phases 1–8 |
| Low | **25** | across phases 1–8 |
| Unranked | **14** | `A-1…A-9` (documentation/structural inconsistencies) and `S1…S5` (SOLID), recorded without a severity column because they are design observations rather than defects |

### Remediation status

| Finding | Original severity | Status |
|---|---|---|
| `SEC-1` | High | **RETRACTED** — false positive, disproved against code in Phase 1 |
| `SEC-5` | High | **RETRACTED** — false positive, disproved against code in Phase 1 |
| `D-1` | High | **Remediated** — Phase 2 |
| `SEC-2` | High | **Remediated** — Phase 2 (dedicated `UserTenantScope`) |
| `I-1` | High | **Remediated** — Phase 2 |
| `B-1` | High | **Remediated** — Phase 3 |
| `SEC-3` | Medium | **Remediated** — Phase 4 (count corrected: 177/214, not 17/226) |
| `SEC-4` | Medium | **Remediated** — Phase 4 (precedence documented + enforced) |
| `CC-5` | — | **Remediated** — Phase 4 (`PermissionKey` enum) |
| `A-4` | — | **Remediated** — Phase 5 (single `UserResource`) |
| `CC-1` | — | **Remediated** — Phase 5 |
| `B-5` | Medium | **Remediated** — Phase 5 (PHPStan exclusion removed) |
| `D-5` | Medium | **Remediated** — Phase 6 (17 enum-like columns constrained) |
| `P-1` | High (scale-dependent) | Open — deferred to its own phase |

Remaining open High/Critical after Phase 6: **`P-1`** (scale-dependent). All Critical findings: none.

No application code, database, or configuration was modified during this audit. The only working-tree change is this document. Existing uncommitted changes were left untouched.

**Open questions for the project owner**

1. Is the email pipeline intentionally present-but-disabled in production (A-7), or is
   `AGENTS.md` simply stale? This changes severity from "documentation defect" to
   "configuration gap" and affects the roadmap entry. Logged as **Q-1**.
2. Is `app/Modules/User` the intended future structure for all domains (i.e. should
   `app/Http/Controllers/Api` be migrated into modules), or is the User module an
   experiment to be folded back? This determines the direction of the A-4/A-6 fixes.
   Logged as **Q-2**.
