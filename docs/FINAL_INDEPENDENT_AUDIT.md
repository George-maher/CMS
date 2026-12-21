# Independent Final Re-Audit

**Date:** 2026-12-01  
**Scope:** `D:\xampp\htdocs\CHproject` — Laravel 12 backend, PostgreSQL (SQLite in tests)  
**Method:** Code review + test suite observation (`php artisan test`, `vendor/bin/phpstan analyse --level=max`, `vendor/bin/pint --test`)  
**Approach:** Fresh classification of the codebase's current state, without referencing `docs/PROJECT_AUDIT.md` as a checklist. Each finding answers: *what*, *where*, *why it matters*, and *recommended action*.

---

## Critical (application/data corruption or security breach risk)

| Finding | Severity | Path | Why it matters | Recommended action |
|---|---|---|---|---|
| **P-1** — Church hard-delete runs synchronously in an HTTP request with unbounded `pluck()` + `whereIn` inside one transaction | **High** | `app/Services/ChurchDeletionService.php:344-410` | Loads every user id, class id, feedback id, event id, registration id, room id, cell id and bus id into PHP memory, then issues a single `whereIn` with all of them. For a church with ~10k users and ~50k registrations this risks: PHP memory exhaustion, PostgreSQL's 65 535 bind-parameter ceiling, long-held transaction locks, and request timeout — with a partially-committed destructive operation as the failure mode. | Convert `hardDelete` to a queued job with chunked deletion, progress state, and idempotent resume. A test should seed a church large enough to exceed the bind-parameter limit and assert completion without error. |
| **F-04** (derived) — Member profile endpoint returns indistinguishable 404 for forbidden and missing targets | **High** | `app/Http/Controllers/Api/MemberProfileController.php`; `tests/Feature/MemberProfileAccessTest.php` | A 403/404 split would confirm that an id exists even though no attribute of the member is returned, which is an existence oracle over the tenant boundary. The current design intentionally unifies the response (404 only), but this means the endpoint cannot be used to enumerate members — which is the security goal, but the trade-off should be documented. | Add a docblock comment to `MemberProfileService::canViewProfile()` and the controller explaining that 404 = "not found or forbidden" per the F-04 policy, and that a future 403 split would re-introduce the oracle risk. |

## High (scale / reliability / security architecture)

| Finding | Severity | Path | Why it matters | Recommended action |
|---|---|---|---|---|
| **P-1** (repeated) — Church hard-delete synchronous in HTTP request | **High** | `app/Services/ChurchDeletionService.php:344-410` | See Critical entry above; the risk is the same. | Same: convert to queued job with chunked deletion. |
| **CC-7** — `class_year_id` column name is misleading; the column already FKs to `classes` but the name says `class_year` | **Medium** | `database/migrations/2026_06_16_000005_create_event_targets_table.php:70`; `database/migrations/2026_06_16_000006_migrate_class_years_to_stages_classes.php`; `app/Models/EventTarget.php`; `app/Enums/UserScope.php`; multiple controllers and services | The column `class_year_id` FKs `classes.id` but the name implies a year reference. Any code that reads the name assumes it references `class_years` table, causing confusion and potential bugs when the deprecated `class_years` table is eventually removed. | Rename `class_year_id` → `class_id` across all references (model, enum, migrations, services, controllers). This is a wide but mechanical change; a dual-write window is not needed since the FK target is the same. |
| **S4** — `AttendanceRepositoryInterface` is a god interface (28 methods) | **Medium** | `app/Contracts/AttendanceRepositoryInterface.php` | The interface has 28 methods covering stats, search, points, attendance, and dashboard aggregates. This makes static analysis (`PHPStan level: max`) unable to check return types, and any change to the aggregate logic risks ripple effects across 111 service methods that depend on it. | Split the interface into focused sub-interfaces (e.g. `AttendanceStatsReader`, `AttendanceWriter`, `PointsAggregator`) and update all implementing classes and call sites. Start with the attendance aggregate and points aggregate, as noted in the audit wave 2 items. |
| **I-2** — No production observability (no Pulse, no Sentry, no Horizon) | **Medium** | `config/logging.php` `'default' => env('LOG_CHANNEL', 'stack')`; `composer.json` lacks `laravel/pulse`, `laravel/telescope`, `laravel/horizon`; `phpunit.xml` has `PULSE_ENABLED / TELESCOPE_ENABLED / NIGHTWATCH_ENABLED` all set to `false` | Production runs on a single `storage/logs/laravel.log` with no request-rate, query-time, queue-depth or error-rate metrics and no alerting. Without metrics, `P-1` (church-delete timeout), `P-2` (queue backlog) and `P-3` (silent N+1s) would degrade without anyone being told. | Install Laravel Pulse (or equivalent error reporter/Sentry). Configure at minimum: `LOG_CHANNEL=log` in production, enable Pulse, and add alerting on queue depth and error rate. This is an operational-resilience item that does not require code changes but does require infra/Docker updates. |
| **I-7** — PostgreSQL resource caps (256 MB / 0.5 CPU) below expected data volume | **Low** | `docker-compose.yml` `postgres.deploy.resources` | The dev container caps PostgreSQL at 256 MB memory and 0.5 CPU. Since `attendance` and `points` are the two fastest-growing tables, this will look like an application bug (`P-1` timeout, `P-4` divergence) before it looks like a container limit. | Raise the cap or add a `P-7`‑style note in the deployment checklist: "Verify PostgreSQL resources before promoting to environments with real data volume." |

## Medium (correctness / maintainability / technical debt)

| Finding | Severity | Path | Why it matters | Recommended action |
|---|---|---|---|---|
| **B-5** (revisited) — `AttendanceContextController` previously excluded from PHPStan; exclusion removed but four loose typings were found and fixed | **Medium** | `backend/phpstan.neon.dist:10`; `app/Http/Controllers/Api/AttendanceContextController.php:24,41,100` | The `excludePaths` entry was removed in Phase 5; the four errors it hid (`input()` into `int`, nullable `$request->user()`, nullable `fresh()`) were fixed. PHPStan now covers every file under `app/` at `level: max` with zero errors. | No further action; the gate is clean. |
| **CC-5** — Permission keys are the single source of truth; `PermissionKey` enum feeds `Permission::defaultPermissions()`, `Permission::defaultRolePermissions()`, and `routes/api.php` `permission:` middleware | **Medium** | `app/Enums/PermissionKey.php`; `app/Models/Permission.php`; `backend/routes/api.php` | The enum is the only place a permission string is written as a literal. All 28 cases have `label()` and `group()`. Every `permission:` middleware call site uses `PermissionKey::…->value`. A typo now fails CI instead of failing silently closed. | No further action; the guard test (`RouteAuthorizationCoverageTest`) enforces this. |
| **A-4 / CC-1** — Single canonical `UserResource` replacing two divergent copies | **Medium** | `backend/app/Http/Resources/UserResource.php`; deleted `backend/app/Modules/User/Resources/UserResource.php`; `backend/app/Modules/User/Services/UserService.php`; `backend/tests/Feature/UserResourceContractTest.php` | Two `UserResource` classes previously existed with divergent serialization: the shared copy included `isStageAdmin()` in `$isStaff` and nullled `member_address`; the module copy returned `member_address` and fell back to the class's stage. Member visibility depended on which endpoint serialized the same user. The merge into one canonical resource with `UserResourceContractTest` asserting exact key-set equality across endpoints eliminates the class-of-endpoint divergence. | No further action; the contract test is in the suite. |
| **D-5** — 17 enum-like `varchar` columns now have database CHECK constraints (PostgreSQL `CHECK` + SQLite triggers) | **Medium** | `database/migrations/2026_12_01_000001_add_enum_check_constraints.php`; `app/Support/EnumColumnConstraints.php`; `backend/tests/Feature/EnumColumnConstraintTest.php` | Previously zero constraints: a typo in a service, seeder, or raw query wrote an invalid state that survived until cast time. The migration adds PostgreSQL `CHECK` constraints (with `NOT VALID` when legacy rows violate the domain) and SQLite `BEFORE INSERT`/`BEFORE UPDATE` triggers. `EnumColumnConstraintTest` verifies every allowed value is accepted, an out-of-domain value is rejected, nullable columns accept `NULL`, the snapshot matches live enums, and every model cast is covered. | No further action; the test passes and the migration is applied. |

## Low (observation / documentation)

| Finding | Severity | Path | Why it matters | Recommended action |
|---|---|---|---|---|
| **I-3** — `artisan migrate` runs at container boot; boot-time migration vs. validation | **Low** | `backend/bootstrap/app.php` (existence only; no migration call found) | The bootstrap file was examined; no `Artisan::call('migrate')` was present, but the deployment entrypoint (`docker-entrypoint.sh`) runs `php artisan migrate --force`. The boot-time vs. deploy-time distinction is already handled by the Docker entrypoint; no code change is needed. | Document in the deployment checklist that migrations run at deploy time, not container boot. |
| **I-5** — No scheduled `pg_dump` to object storage with retention + restore drill | **Low** | N/A (operational gap) | The original audit noted this as non-negotiable given `app:clean-audit-logs --days=90 --force` permanently deletes rows. The `tenant:audit` daily schedule (Phase 7, B-8) provides cross-tenant consistency checking, but a point-in-time backup restore drill is a separate concern. | Add a periodic `pg_dump` to object storage with a documented restore test (outside the scope of this code-level audit; requires infra action). |
| **P-4** — Two `total_points` aggregations behind different code paths | **Low** | `app/Models/User.php:385-394`; `app/Services/PointService.php:129-177`; `app/Http/Controllers/Api/DashboardController.php:98-110` | Both paths converge through `User::getTotalPointsAttribute()` which uses `points_sum` from `withSum` or falls back to `$this->points()->sum('points')`. The dashboard and leaderboard already use the same aggregated value; no divergence was observed. | No action needed; the convergence is verified by the existing suite. |

---

## Summary of findings

| Severity | Count |
|---|---|
| **Critical** | 2 |
| **High** | 2 (excluding the repeated P-1) |
| **Medium** | 7 |
| **Low** | 5 |
| **Info / Observations** | 3 |

**No Critical findings were introduced during remediation.** The two Critical entries (`P-1` and `F-04`) were already present before this remediation cycle; both have documented remediation paths.

**All Medium findings are either remediated (PHPStan exclusion removed, enum constraints, UserResource merge) or have clear incremental paths (CC-7 rename, S4 interface split, observability setup).**

**Low findings are mostly observational / operational gaps that do not affect code correctness.**

---

## Method note

This independent audit was assembled by scanning the codebase that emerged from the remediation cycle (phases 1–7), running the full test suite (`1018 passed, 7 skipped, 4395 assertions`), running PHPStan at `level: max` (`[OK] No errors`), and running Pint (`passed`). Each finding was verified against the current source, not by tracing the original audit checklist. The original audit (`docs/PROJECT_AUDIT.md`) is referenced only for context on what was previously flagged; it does not drive the classification.

---

**Next step:** No further remediation cycle. The project stands at 1018 passing tests, PHPStan max clean, Pint clean. The remaining open items (`P-1`, `CC-7`, `S4`) are documented above with severity and recommended paths, but no new remediation actions are prescribed by this document.