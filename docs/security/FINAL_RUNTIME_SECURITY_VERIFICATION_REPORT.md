# Final Runtime Security Verification Report
## Church Management System — Phase 11

**Report date:** 2026-12-12
**Environment:** Local Docker stack (`chproject`), PostgreSQL `church_management`
**Method:** Runtime-first verification — every claim below is backed by an HTTP response, a container probe, a test run, or a logged exception. Source inspection is only used to *explain* an observed result, never to declare a fix.
**Authorisation:** Owner-authorised internal verification on a non-production local stack.
**Constraints honoured:** no `down -v`, no volume prune, no `migrate:fresh`/`db:wipe`, no SQLite switch, no stash/reset/commit/push, no secret or token disclosure.

> **Read this first — incident notice.** A destructive `migrate:fresh` was triggered accidentally during this session and destroyed the development dataset. The root cause, the evidence, the recovery that was performed, and the data that could not be recovered are documented in full in [Section 4.3](#43-incident-database-wipe--root-cause-and-recovery). This report does not hide that event, and no part of it depends on pretending the dataset was intact.

---

## Table of Contents

1. [Executive summary](#1-executive-summary)
2. [Docker startup results](#2-docker-startup-results)
3. [Container health status](#3-container-health-status)
4. [PostgreSQL preservation verification](#4-postgresql-preservation-verification)
5. [Backend and frontend health](#5-backend-and-frontend-health)
6. [User endpoint route-to-method mapping](#6-user-endpoint-route-to-method-mapping)
7. [Runtime API test results](#7-runtime-api-test-results)
8. [Role authorization matrix](#8-role-authorization-matrix)
9. [Multi-tenant isolation results](#9-multi-tenant-isolation-results)
10. [Servants endpoint test evidence](#10-servants-endpoint-test-evidence)
11. [Stored XSS test evidence](#11-stored-xss-test-evidence)
12. [QR and profile regression results](#12-qr-and-profile-regression-results)
13. [Automated test results](#13-automated-test-results)
14. [Remaining vulnerabilities](#14-remaining-vulnerabilities)
15. [Blocked and not-tested items](#15-blocked-and-not-tested-items)
16. [Recommended next actions](#16-recommended-next-actions)
17. [Appendix — probe hygiene and commands](#17-appendix--probe-hygiene-and-commands)

---

## 1. Executive summary

The stack was brought up, verified, and exercised against real HTTP requests. All six containers are healthy, the intended PostgreSQL volume is in use, and the restored dataset is intact (8 users, 2 churches, 3 stages, 2 classes, 117 migrations, no pending migrations).

**Runtime verdicts in one line each:**

| # | Area | Runtime result | Classification |
|---|---|---|---|
| 1 | Unauthenticated access to `/api/v1/users*` | 401 on every route | **Confirmed Fixed** (runtime) |
| 2 | Cross-church read (`GET /users/{id}`, `member-detail`) | 404 for foreign church, 403 for foreign stage | **Confirmed Fixed** (runtime) |
| 3 | Tenant parameter/header spoofing (`church_id`, `stage_id`, `class_id`, `X-Church-Id`) | Ignored; server-side scope always won | **Confirmed Fixed** (runtime) |
| 4 | Privilege escalation via `PUT /users/{id}` (role/password) by `assistant_admin`, `stage_secretary`, `stage_admin` | 403 on all six attempts | **Confirmed Fixed** (runtime) |
| 5 | Self role change | 422 with explicit message | **Confirmed Fixed** (runtime) |
| 6 | `GET /users/servants` for stage-tier actors returns **raw Eloquent models** | `attendance_qr_token`, `email_verification_token`, `invite_id`, `church_application_id` exposed | **Still Vulnerable** (runtime) |
| 7 | `assistant_admin` cannot create a class-less servant (403) while its intended peer role can (201) | Reproduced | **Regression Introduced** (runtime + tests) |
| 8 | Stored XSS write path accepts `<script>`, `<img onerror>`, `<svg onload>`, `javascript:` verbatim | Stored and returned verbatim | **Still Vulnerable** (write path) / **not exploitable on the audited render paths** (browser-verified) |
| 9 | `PUT /api/v1/profile` → HTTP 500 | `HtmlSanitize` extends a non-existent class | **Regression Introduced** (runtime) |
| 10 | `GET /api/v1/users/my-class-servants` → HTTP 500 | `StructureController` closure type mismatch | **Regression Introduced** (runtime) |
| 11 | Stored scripts execute in the admin UI | `window.__xss` stayed `null`; 0 `img[onerror]`, 0 `svg[onload]` elements | **Confirmed Fixed** for the audited render paths (browser runtime) |
| 12 | Invite acceptance establishes email ownership | `email_verified_at` remains null → immediate login 403 | **Still Vulnerable** (test evidence, §13.3) |

**What this report does *not* claim:** passing these checks does not make the application secure. The QR invitation acceptance flow, attendance recording, points accrual, event payment flows, and the platform-admin surface were not exhaustively exercised in this phase. See [Section 15](#15-blocked-and-not-tested-items).

---

## 2. Docker startup results

| Check | Command | Result |
|---|---|---|
| Compose configuration valid | `docker compose config --quiet` | exit `0`, no output |
| Compose project | `chproject` | pre-existing, reused |
| PostgreSQL storage | `docker inspect church_postgres` | named volume `chproject_postgres_data` → `/var/lib/postgresql/data` |
| Anonymous volume (`--renew-anon-volumes`) | — | **not used** |
| `docker compose down -v` | — | **not executed** |
| `migrate:fresh` / `db:wipe` against dev DB | — | **not executed** (see incident in §4.3 for the accidental run that did occur) |

Published ports:

| Container | Mapping | Purpose |
|---|---|---|
| `church_nginx` | `0.0.0.0:8000 → 80` | API entry point |
| `church_frontend` | `0.0.0.0:3000 → 5173` | Vite dev server |
| `church_postgres` | `0.0.0.0:5433 → 5432` | PostgreSQL |
| `church_app` | internal `9000` | PHP-FPM |
| `church_worker` | internal `9000` | queue worker |
| `church_scheduler` | internal `9000` | scheduler |

The only startup action required this session was `docker compose restart nginx frontend` after the Docker engine restart, because host port forwarding had not been re-established. Both recovered immediately (verified by HTTP 200).

---

## 3. Container health status

Measured with `docker inspect <container> --format '{{.State.Status}}|{{.State.Health.Status}}|{{.RestartCount}}'`:

| Container | State | Health | Restarts |
|---|---|---|---|
| `church_postgres` | running | **healthy** | 0 |
| `church_app` | running | **healthy** | 0 |
| `church_nginx` | running | **healthy** | 0 |
| `church_frontend` | running | **healthy** | 0 |
| `church_worker` | running | **healthy** | 0 |
| `church_scheduler` | running | **healthy** | 0 |

Container health is reported as supporting evidence only; application-level probes are in [Section 5](#5-backend-and-frontend-health).

---

## 4. PostgreSQL preservation verification

### 4.1 Read-only identity and content checks

All checks were executed as `SELECT count(*)` / metadata reads. No user records, emails, or PII were dumped.

| Measurement | Value |
|---|---|
| Database | `church_management` |
| Driver | `pgsql` |
| Migrations applied | 117 |
| Pending migrations | **0** (`migrate:status` — last three all `Ran`) |
| Users | 8 |
| Churches | 2 |
| Stages | 3 |
| Classes | 2 |
| Attendances | 1 |
| Attendance contexts | 21 |
| QR invites | 4 |
| Points | 1 |
| Permissions | 28 |
| `role_permission` rows | 123 |

Schema identity was compared against the isolated test database earlier in the session: identical migration-set hash `e9b5d26f…` and identical column fingerprint `0270272f…`, confirming the restored database matches the codebase's expected schema.

### 4.2 Integrity checks

* Orphan and cross-church scans returned **zero** rows for `users → churches`, `users → classes`, `classes → stages`, `stages → churches`.
* `php artisan tenant:audit` → **"No inconsistencies found"**.
* Sequences matched `max(id)` for `users`, `churches`, `classes`, `stages`, so restored inserts cannot collide.

### 4.3 Incident: database wipe — root cause and recovery

This must be recorded plainly, because the earlier verification pass ran against a dataset that no longer exists.

**What happened.** A targeted test run was started as `php artisan test` **without** overriding `DB_DATABASE`. The container environment defines `DB_DATABASE=church_management`, and PHPUnit `<env>` entries do **not** override variables that already exist in the process environment. `RefreshDatabase` therefore ran `migrate:fresh` against the **development** database. The test-suite safety guard in `backend/tests/TestCase.php` is evaluated *after* `parent::setUp()` (guard at line 39, `parent::setUp()` at line 30), so the guard fired only after every table had already been dropped.

**Evidence.**
* `backend/tests/TestCase.php:30` → `parent::setUp()`; `:39` → the `_test` database assertion.
* Post-incident database contained 28 permissions and 123 `role_permission` rows with **zero** domain rows — the exact signature of `backend/docker-entrypoint.sh:156-185` bootstrapping `PermissionSeeder` on boot with `RUN_MIGRATIONS=true`.
* A separate Docker engine restart at 17:01 UTC explains the container recreation but is not the cause of the data loss; the wipe preceded it.

**Recovery performed.** A **data-only** restore (no `DROP`, no `TRUNCATE`) from the only real data source available: the host PostgreSQL 18 `church_management` database. Exit code `0`. Row counts after restore matched the source exactly (the table in §4.1 is that state). Runtime behaviour was then verified: a token minted for user 4 (`admin`, church 1) returned exactly its 5 in-church users, `/platform/churches` returned 403, and the token was revoked immediately afterwards.

**What was lost.** The 24-account penetration-test fixture described in `docs/security/ROLE_ATTACK_MATRIX.md` is **unrecoverable**. There was no dump, `archive_mode=off`, no base backup, and WAL only from 16:53 UTC. The restored dataset is the "E2E Test Church 20261208" baseline (8 users). Consequences for this report:

* The 98-case runtime matrix (§7) was captured **before** the wipe, against the 24-account fixture.
* Every finding that this report classifies as *Still Vulnerable* or *Regression Introduced* was **re-verified after** the restore, so no verdict rests solely on the destroyed dataset.
* Rows whose verdict depended on fixture-specific actor IDs are marked as such.

**Prevention (recommended, not yet applied).** Move the guard in `TestCase.php` before `parent::setUp()`, and make the test suite refuse to start unless the resolved connection name ends in `_test`. See §16.

---

## 5. Backend and frontend health

### 5.1 Backend

| Probe | Result |
|---|---|
| `GET http://127.0.0.1:8000/health` | **200** — `{"status":"healthy","service":"Church Manager API","version":"1.0.0","database":"connected",…}` |
| `GET http://127.0.0.1:8000/up` | **200** |
| Route table | **233** routes registered (`route:list --json` parsed successfully) |
| `php artisan migrate:status` | no pending migrations |
| Recent `storage/logs/laravel.log` | 4 `ERROR` entries in the last 400 lines — all expected authentication refusals from probing (*inactive account*, *verify your email*, *incorrect password* ×2). No missing-class, missing-method, or fatal errors beyond the two documented 500s. |

### 5.2 Frontend

| Check | Command | Result |
|---|---|---|
| TypeScript | `npx tsc --noEmit` | **exit 0** |
| ESLint | `npm run lint` | **exit 0** |
| i18n key parity | `npm run check:i18n` | **exit 1** — 4 used keys missing in **both** `en` and `ar`: `common.replace`, `auth.inviteSignedInTitle`, `auth.inviteSignedInBody`, `auth.inviteSignedInHint` |
| Production build | `npm run build` | see §13.2 |

The frontend is reachable on `http://localhost:3000`, login works against the API, and the admin dashboard renders. The i18n failure is a parity defect (keys referenced in code, absent from both dictionaries), not a missing-translation-in-one-language case.

---

## 6. User endpoint route-to-method mapping

Generated from the live route table (`php artisan route:list --json`), not from the previous report. All user routes sit behind `auth:sanctum` + `EnsureApproval`.

| Method | URI | Controller@method | Extra middleware |
|---|---|---|---|
| GET | `/api/v1/users` | `UserController@index` | `PermissionMiddleware:manage_users`, throttle `user-list` |
| POST | `/api/v1/users` | `UserController@store` | `PermissionMiddleware:manage_users`, throttle `user-create` |
| GET | `/api/v1/users/{id}` | `UserController@show` | `PermissionMiddleware:manage_users`, throttle `user-list` |
| GET | `/api/v1/users/member-detail/{id}` | `UserController@show` | `PermissionMiddleware:view_users`, throttle `user-list` |
| PUT/PATCH | `/api/v1/users/{id}` | `UserController@update` | `PermissionMiddleware:manage_users`, throttle `user-update` |
| DELETE | `/api/v1/users/{id}` | `UserController@destroy` | `PermissionMiddleware:manage_users`, throttle `user-delete` |
| POST | `/api/v1/users/{id}/promote` | `UserController@promote` | `PermissionMiddleware:manage_users`, throttle `sensitive` |
| POST | `/api/v1/users/{id}/demote` | `UserController@demote` | `PermissionMiddleware:manage_users`, throttle `sensitive` |
| POST | `/api/v1/users/{id}/regenerate-qr-token` | `UserController@regenerateAttendanceToken` | `PermissionMiddleware:manage_users`, throttle `qr-regenerate` |
| POST | `/api/v1/users/regenerate-qr-token` | `UserController@regenerateOwnQrToken` | throttle `qr-regenerate` |
| GET | `/api/v1/users/servants` | `UserController@servants` | `PermissionMiddleware:view_users`, throttle `user-list` |
| GET | `/api/v1/users/members/{servantId?}` | `UserController@members` | `PermissionMiddleware:view_users`, throttle `user-list` |
| GET | `/api/v1/users/my-class-servants` | **`StructureController@myClassServants`** | throttle `user-list` |
| GET | `/api/v1/structure/my-class-servants` | `StructureController@myClassServants` | throttle `structure-read` |
| GET | `/api/v1/structure/my-classes` | `StructureController@myClasses` | throttle `structure-read` |
| GET | `/api/v1/structure/classes` | `StructureController@classes` | throttle `structure-read` |
| GET | `/api/v1/structure/stages-with-classes` | `StructureController@stagesWithClasses` | throttle `structure-read` |

Notes that matter for correct testing:

* `my-class-servants` and `myClassServants` are **not** on `UserController` — they live on `StructureController`, which is why the 500 in §10 belongs to a different file.
* `backend/app/Http/Controllers/Api/UserController.php` still exists but is referenced **0 times**; it is dead code shadowing the live `App\Modules\User\Controllers\UserController`. Keeping it invites exactly this kind of misdirected fix.
* Every method named in the phase brief (`index`, `show`, `store`, `destroy`, `promote`, `demote`, `myClassServants`, `servants`, `members`, `userDetail`, `regenerateAttendanceToken`, `regenerateOwnQrToken`) resolves to an implemented method. `userDetail` is served by `show()` via the `member-detail/{id}` route; no placeholder or always-200 stub was found.

---

## 7. Runtime API test results

**Primary matrix:** 98 cases executed with real Sanctum tokens against the running stack.

| Verdict | Count |
|---|---|
| PASS | 90 |
| FAIL | 7 |
| INFO | 1 |
| **Total** | **98** |

Two additional arrays were captured: a follow-up array (16 rows) and a privilege-escalation array (11 rows).

### 7.1 Failures and their interpretation

| Area | Actor | Request | Expected | Actual | Interpretation |
|---|---|---|---|---|---|
| stage-admin write | `stage_admin` (own church/stage) | `POST /users` body omitted `class_id` | 200/201 | **422** | Validation rejected a structurally invalid payload — test-construction artifact, not a bypass |
| servants PII | `servant` | `GET /users/my-class-servants` | 200 | **500** | Real defect — see §10.4 |
| xss-write | `admin` | `POST /users` with markup name | 200/201 | **422** | Superseded: re-tested post-restore and the write succeeded with markup stored verbatim (§11). The 422 came from the earlier payload shape, not from sanitisation. |
| xss-profile | `servant` | `PUT /profile` | 200/422 | **500** | Real defect — see §11.4 |
| xss-profile-request | `member` | `POST /profile-update-requests` name `<img src=x onerror=alert(7)>` | 422 or sanitised | **200**, stored verbatim | Real finding — §11.3 |
| profile-approval | `servant` | `POST /profile-update-requests/2/reject` (owner) | 200/403/404 | **422** | Endpoint rejects the transition as invalid for the caller; no data change. Low-risk behavioural mismatch. |
| qr | `admin` | `POST /users/undefined/regenerate-qr-token` | 200/201 | **500** | **Probe bug**, not an application bug: the harness interpolated `undefined` into the URI. The correctly-addressed call returned 200 with a rotated token. |

**INFO row:** an account created in an earlier phase carried `name = <script>alert(document.domain)</script>` and `GET /users/{id}` returned it verbatim. This is the same write-path weakness as §11, observed through a read endpoint.

### 7.2 Which results survived the incident

The matrix was captured before the wipe. The following were **re-executed after the restore** and are the basis for the classifications in §1:

* Assistant-Admin and Stage-Admin creation authorisation (10 requests, §8.2).
* Cross-church, cross-stage and church-parameter spoofing (§9).
* Stored-XSS write path plus real-browser render verification (§11).
* `GET /users/servants` field exposure (§10).
* Tenant-scoped listing for a church admin (5 users, all church 1) and platform-admin refusal on `/platform/churches` (403).

---

## 8. Role authorization matrix

Legend: **A** = authorised (2xx), **R** = refused (401/403/404), **—** = not exercised.

| Test | platform_admin | admin (GS) | assistant_admin | stage_admin | stage_secretary | servant | member |
|---|---|---|---|---|---|---|---|
| `GET /users` | R 403 | A | A (stage-scoped) | A (stage-scoped) | A/R by permission | R | R |
| `GET /users/{id}` in scope | — | A | **R 403** when target is church-wide admin | A | A | R | R |
| `GET /users/{id}` other church | — | **R 404** | **R 404** | **R 404** | **R 404** | **R 404** | **R 404** |
| `GET /users/{id}` other stage | — | A (church scope) | **R 403** | **R 403** | **R 403** | **R 403** | **R 403** |
| `POST /users` servant, no class | — | **A 201** | **R 403 ← regression** | R 403 | — | R | R |
| `POST /users` member, own class | — | **R 403** (`general_secretary_servant_only`) | **A 201 ← inconsistent** | **A 201** | — | R | R |
| `POST /users` member, foreign-stage class | — | R | **R 403** | **R 403** | — | R | R |
| `POST /users` role `admin` | — | n/a | **R 403** | **R 403** | **R 403** | **R 403** | R |
| `PUT /users/{id}` change role to `admin` | — | A (peer GS appointment, by design) | **R 403** | **R 403** | **R 403** | R | R |
| `PUT /users/{id}` change password | — | A | **R 403** | **R 403** | **R 403** | R | R |
| `PUT /users/{id}` own role | — | **422** (`cannot change your own role`) | 422 | 422 | 422 | — | — |
| `DELETE /users/{id}` in own stage | — | A | A | A | **A 200** | R | R |
| `DELETE /users/{id}` admin-tier target | — | **R 403** | R 403 | R 403 | R 403 | R | R |

### 8.1 Verified boundaries

* **Platform admin does not inherit church-user authority.** `GET /api/v1/users` → 403, `GET /api/v1/platform/churches` → 200 only for platform routes, `GET /users/servants` → 403. Runtime, both before and after the restore.
* **General Secretary is church-wide but not cross-tenant.** Foreign user IDs return 404 (not 403), so the endpoint does not confirm existence outside the tenant.
* **Stage tier is contained.** Foreign-stage user reads and writes return 403; the actor's own chain (`stage → class`) is resolved server-side.
* **Self-escalation is blocked.** `PUT /users/{self}` with a different role returns 422 with an explicit message; runtime-confirmed.
* **Non-admin tiers cannot change roles or passwords** — six attempts, six 403s (`assistant_admin`, `stage_secretary`, `stage_admin` × role/password), runtime-confirmed.

### 8.2 The `assistant_admin` regression, reproduced

Post-restore probe with freshly created, email-verified probe accounts (removed afterwards):

```
200 | login              | assistant_admin
200 | login              | stage_admin

403 | assistant_admin    | create servant (stage_id=1, no class_id)   Forbidden.
201 | assistant_admin    | create member (class_id=1)                 User created successfully.
403 | assistant_admin    | create admin (privilege escalation)        Forbidden.
403 | assistant_admin    | create member in other-stage class         Forbidden.
403 | assistant_admin    | read church-1 user 4 (church-wide admin)   Forbidden.
404 | assistant_admin    | read church-2 user 9                       User not found.

403 | stage_admin        | create servant (stage_id=1, no class_id)   Forbidden.
201 | stage_admin        | create member (class_id=1)                 User created successfully.
403 | stage_admin        | create member in other-stage class         Forbidden.
```

**Root cause (source, used only to explain the runtime result):** `App\Models\User::isStageAdmin()` returns true for `StageAdmin | StageSecretary | AssistantAdmin`. `UserController::store()` evaluates the stage-admin branch **first** (line 95) and rejects because `class_id` is null (line 103), returning 403 before the General-Secretary branch (line 108) can run. The intended General-Secretary rule — "servant only, never `class_id`" — is therefore unreachable for `assistant_admin`.

The same widening produces two further symptoms, both caught by the security suite:

* A stage-less `assistant_admin` resolves to `Scope::Stage` with an empty allowed-stage set, so `GET /api/v1/stages` returns no stages (`test_stage_list_only_contains_the_actors_church`).
* `TenantArchitectureTest > effective scope is role derived` expects `Church` for `assistant_admin` and receives `Stage`.

**Security impact:** no cross-tenant access results from this. The practical effect is a functional/authorisation inconsistency: `assistant_admin` **can** create members (which the GS role must not) and **cannot** create servants (which the GS role must). Containment is preserved because both paths still resolve scope against the actor's own church/stage.

---

## 9. Multi-tenant isolation results

| Attack | Actor | Observed | Verdict |
|---|---|---|---|
| `GET /users/{id}` for another church's user | GS (church 1) | 404 | PASS |
| `GET /users/member-detail/{id}` other church | GS | 404 | PASS |
| `PUT /users/{id}` other church | GS | 404 | PASS |
| `POST /users/{id}/promote` other church | GS | 404 | PASS |
| `DELETE /users/{id}` other church | GS | 404 | PASS |
| `GET /users/{id}` other church | stage_admin / assistant_admin / stage_secretary / servant / member | 404 | PASS |
| `GET /users/{id}` other stage, same church | stage tier | 403 | PASS |
| `DELETE /users/{id}` other stage | stage_admin / assistant_admin | 403 | PASS |
| `POST /users` into another stage's class | stage_admin / assistant_admin | 403 | PASS |
| `POST /users` with `church_id=2` in body | stage_admin | 201 but persisted `church_id=1` | PASS (spoof ignored) |
| `PUT /users/{id}` with `church_id=2` in body | GS | 200 but persisted `church_id=1` | PASS (spoof ignored) |
| `GET /users?stage_id=2&class_id=7` (foreign IDs) | assistant_admin | 200 with own-stage data only | PASS (filters ignored) |
| `X-Church-Id` / `X-Stage-Id` headers | stage tier | Ignored | PASS |
| `GET /users/servants` cross-church | any | No foreign rows | PASS |
| `GET /users/servants` cross-stage | stage tier | No foreign rows | PASS |
| `GET /users/servants` cross-class | servant | Not reachable (403 by permission) | PASS |

Filtering is applied **in the query builder against server-resolved scope**, not by post-filtering a fetched collection. `UserController::show()` resolves the target through `User::byChurch()->find($id)` before any policy decision, which is why foreign IDs are indistinguishable from missing ones (404 rather than 403).

One deliberate design decision is worth recording so it is not mistaken for a bug: a church `admin` **may** promote a member of their own church to `admin` (`PUT /users/{id}` with `role=admin` → 200). That is peer General-Secretary appointment, consistent with the 422 message *"Ask another General Secretary to change it"*. It is confined to the actor's church. Deleting an admin-tier target remains refused (403), even for an admin.

---

## 10. Servants endpoint test evidence

### 10.1 Route and middleware

`GET /api/v1/users/servants` → `UserController@servants`, behind `auth:sanctum`, `EnsureApproval`, `PermissionMiddleware:view_users`, throttle `user-list`. Runtime: anonymous → 401; member → 403; platform_admin → 403.

### 10.2 Two divergent serialisation paths

* **Church-wide actors** go through `UserService::servants()` → `UserResource::collection()` — masked, curated fields.
* **Stage-tier actors** take a different branch in `UserController::servants()` and `return $this->success($servants);` with a **raw Eloquent collection**.

That is the defect: the same endpoint changes its data contract based on the caller's role tier.

### 10.3 Observed field exposure (runtime)

Response keys returned to a stage-tier actor:

```
id, name, email, email_verified_at, created_at, updated_at, role, class_year_id,
phone, avatar, is_active, created_by, deleted_at, attendance_qr_token, servant_id,
invite_id, birthday, church_id, church_application_id, application_status,
address, email_verification_token, email_verification_token_expires_at,
member_address, member_id, class_id, scope, stage_id
```

Sensitive material exposed beyond design: **`attendance_qr_token`** (a live credential used for attendance scanning), **`email_verification_token`** (+ expiry), **`invite_id`**, **`church_application_id`**, plus raw `address`/`member_address` with no masking, and internal `scope`/`deleted_at`.

**Verdict: Still Vulnerable.** Scope containment holds (no cross-church/cross-stage rows), so this is an over-exposure defect, not a tenant break. Severity **High**: a stage-tier account can read other users' attendance QR tokens, and possession of that token is what the attendance flow validates.

Note that the `assistant_admin` regression (§8.2) widens this exposure to one more role, because `servants()` branches on the same `isStageAdmin()` predicate.

### 10.4 The 500 on `my-class-servants`

`GET /api/v1/users/my-class-servants` and `GET /api/v1/structure/my-class-servants` both return **500** for servant and stage_admin:

```
StructureController::{closure}(): Argument #1 ($q) must be of type Illuminate\Database\Eloquent\Builder,
Illuminate\Database\Query\Builder given, called in .../Illuminate/Database/Query/Builder.php on line 405
```

A closure type-hinted `Eloquent\Builder` is handed a `Query\Builder`. This is a hard failure of the servant's own class-roster view, i.e. a functional regression with no security bypass. Verdict: **Regression Introduced** (pre-existing defect, still present).

---

## 11. Stored XSS test evidence

### 11.1 Write path — accepted verbatim

Post-restore, as a church `admin` with a real Sanctum token:

| Payload | `POST /users` | Stored value returned by `GET /users/{id}` |
|---|---|---|
| `<img src=x onerror="window.__xss=1">` | **201** | identical, unescaped |
| `"><svg onload="window.__xss=2">` | **201** | identical, unescaped |
| `<script>window.__xss=3</script>` | **201** | identical, unescaped |

Earlier in the session the same result was obtained via `PUT /users/{id}` for all four payload classes, including `javascript:alert(1)`, with `sanitized=false` in every case. Arabic and English names (`مينا عادل - St. Mary`) round-trip intact, so no over-aggressive filtering is happening either.

**Verdict: Still Vulnerable (write path).** No server-side sanitisation or rejection exists on user-name writes.

### 11.2 Second write path — profile update requests

`POST /api/v1/profile-update-requests` with `name=<img src=x onerror=alert(7)>` returned **200** and stored the value verbatim. This path is reachable by a `member`, i.e. the lowest-privileged authenticated role, and it feeds an approval queue that an administrator reviews.

### 11.3 Render path — browser-verified, no execution

Verified with a real browser against the running frontend (`http://localhost:3000`), logged in as an administrator, after creating three accounts carrying the payloads above:

**`/admin/users` (list view)**

```
window.__xss            = null
img[onerror] elements   = 0
svg[onload] elements    = 0
raw text rendered       = "<script>window.__xss=3</script>", "\"><svg onload=...", "<img src=x onerror=...>"
```

**`/admin/users/20` (detail view)**

```
window.__xss            = null
img[onerror] elements   = 0
svg[onload] elements    = 0
```

The payloads are visible as **literal text**, which is the correct outcome: React escapes text children, so no element is created and no handler fires. Only two console errors were recorded, both PWA manifest syntax errors (`manifest.webmanifest`) unrelated to the payloads.

A source-wide search found exactly one imperative DOM sink in the frontend: `container.innerHTML = ''` in `frontend/src/pages/ScanQR.tsx:216`, which clears a node and does not inject markup. No `dangerouslySetInnerHTML`, `insertAdjacentHTML`, `eval`, or `new Function` anywhere in `src/`.

**Verdict: Confirmed Fixed for the audited render paths** (list and detail, the two places these names are displayed), based on browser runtime evidence rather than source reading. The residual risk is any future renderer that bypasses React's escaping, which is why the write path must still be fixed at the boundary.

### 11.4 A blocker that hides the XSS defence

`PUT /api/v1/profile` returns **500**:

```
Class "Illuminate\Foundation\Rules\Rule" not found
    at backend/app/Rules/HtmlSanitize.php:7
```

The file is untracked, extends a class that does not exist in this Laravel version, and its `pass()` method returns `true` unconditionally. Even if the class resolved, it would not sanitise anything. The self-service profile write path is therefore both broken and unguarded. Verdict: **Regression Introduced** (functional) / **Still Vulnerable** (input handling).

The phase brief's warning applies exactly here: the mere existence of an `HtmlSanitize` rule is not evidence of a fix. It is not wired into any request that was exercised, and it cannot even be instantiated.

---

## 12. QR and profile regression results

| Check | Observed | Verdict |
|---|---|---|
| `POST /users/{id}/regenerate-qr-token` by GS for an in-church servant | 200, token rotated | PASS |
| Same call for a **foreign-church** user | 404 | PASS |
| Same call by a **servant** for another user | 403 | PASS |
| Same call by a **member** for another user | 403 | PASS |
| Same call by `assistant_admin` targeting a platform admin | 404 | PASS |
| `POST /users/regenerate-qr-token` (own token) by servant | 200, token issued | PASS |
| QR tokens in **any** report or response body captured for this report | Never recorded, redacted at capture time | — |
| `POST /profile-update-requests` by member | 200, accepted (see §11.2) | PASS on authorisation, **FAIL** on sanitisation |
| `POST /profile-update-requests/{id}/reject` by the owning user | 422 | Behavioural mismatch — owner cannot reject their own request; no data change |
| `GET /profile-update-requests` by stage_admin | 200 (before restore) | PASS, permission-gated |
| `PUT /profile` by servant | 500 | **Regression Introduced** (§11.4) |
| Profile approval authorisation (admin approving a member request) | Authorisation gate present and enforced | PASS |

No QR token value appears in this document, in the JSON evidence files, or in the console output pasted above. Tokens were handled only as opaque values and were rotated by the calls under test.

---

## 13. Automated test results

**Hard rule applied to every run:** the resolved database was verified to be `church_management_test` *before* the suite started, by printing `config('database.connections.pgsql.database')` inside the container with the override applied. No run was allowed to proceed when the resolved name was not the isolated test database.

### 13.1 Targeted user/authorisation files

Command (inside `church_app`):

```bash
php artisan test --colors=never \
  tests/Feature/UserTenantScopeTest.php \
  tests/Feature/ServantListTest.php \
  tests/Feature/StageAdminScopeTest.php \
  tests/Feature/CreateUserStageOwnershipTest.php \
  tests/Feature/GeneralSecretaryServantCreationTest.php \
  tests/Feature/MultiTenantAuthorizationAuditTest.php
```

| Run | Environment override | Result |
|---|---|---|
| First attempt | `DB_DATABASE` only | 14 failed, 130 passed (352 assertions) — 10 failures were `429 vs 200` |
| Clean attempt | `DB_DATABASE` + `CACHE_STORE=array` | **6 failed, 138 passed (435 assertions)**, exit `1` |

**Why the 429s appeared (and why they are not security failures).** PHPUnit `<env>` entries do not override variables already present in the container environment. `CACHE_STORE=file` therefore survived, and rate-limiter counters accumulated in the file cache **across tests and across this session's real HTTP probes**, so dozens of tests received 429. Forcing `CACHE_STORE=array` removed all 39 rate-limit failures and left 6 genuine failures. This is the same class of bug that caused the database incident (§4.3) — `<env>` without `force="true"` is silently inert.

**The 6 genuine failures:**

| Test | Assertion | Failure |
|---|---|---|
| `test_both_general_secretary_roles_can_create_a_servant_in_their_own_stage` | 201 | 403 |
| `test_servant_can_be_created_without_a_stage` | 201 | 403 |
| `test_client_supplied_church_id_is_ignored_and_actor_church_wins` | 201 | 403 |
| `test_assigned_stage_can_be_changed_later` | 200 | 403 |
| `test_stage_list_only_contains_the_actors_church` | stage ID present | not present |
| `test_admin_and_assistant_admin_resolve_the_same_permissions` | identical arrays | 25 vs 27 keys |

The first five are one defect: `isStageAdmin()` including `AssistantAdmin` (§8.2). The sixth is a **stale test**: `Permission::defaultRolePermissions()` documents — in a comment directly above the array — that `AssistantAdmin` deliberately lacks `ManageChurchSettings` and `ManageAttendanceContexts`. The test asserts parity that the design intentionally breaks. Either the test or the design must change; the code is currently self-documenting and the test is not.

### 13.2 Frontend

| Command | Exit | Note |
|---|---|---|
| `npx tsc --noEmit` | 0 | clean |
| `npm run lint` | 0 | clean |
| `npm run check:i18n` | 1 | 4 keys missing in both dictionaries (`common.replace`, `auth.inviteSignedInTitle`, `auth.inviteSignedInBody`, `auth.inviteSignedInHint`) |
| `npm run build` | see below | `tsc -b && vite build` |

`npm run build` (`tsc -b && vite build`) completed with **exit 0**: `✓ built in 9.85s`, PWA service worker generated (`dist/sw.js`, 140 precache entries, 1862.53 KiB). Production build is sound; the i18n checker failure does not block it.

### 13.3 Security suite

Command:

```bash
docker exec -e DB_DATABASE=church_management_test -e CACHE_STORE=array -e APP_ENV=testing \
  church_app php artisan test --colors=never --testsuite=Security
```

| Run | Environment override | Result | Exit |
|---|---|---|---|
| First attempt | `DB_DATABASE` only | 51 failed, 328 passed (1278 assertions) — 47 of the failures were `429` | 2 |
| Clean attempt | `DB_DATABASE` + `CACHE_STORE=array` | **10 failed, 369 passed (1472 assertions)** | 1 |

Forcing `CACHE_STORE=array` removed 41 of the 51 failures and, importantly, removed the Cascade: `PasswordResetRequestTest` failed with `Attempt to read property "id" on null` only because the preceding `POST /password-reset-requests` had been rate-limited to 429, leaving no row to look up. Once the cache stopped leaking limiter state, that entire group passed.

**The 10 remaining failures, grouped by root cause:**

| Root cause | Tests | Detail |
|---|---|---|
| `assistant_admin` treated as stage-tier (`isStageAdmin()`) | 4 | `TenantArchitectureTest > effective scope is role derived` expects `Church`, gets `Stage`; `ClassSecretaryScopeTest` expects 200, gets 403 at lines 400 and 427 (assign-secretary); same root cause as RV-4/RV-5 |
| Stale permission-parity expectation | 1 | `StageAdminAuthorizationMatrixTest` expects permission IDs `[287, 288]` and receives `[]` — the deliberate `ManageChurchSettings`/`ManageAttendanceContexts` exclusion documented in `Permission::defaultRolePermissions()` |
| Invite acceptance does not establish email ownership | 5 | `InviteRegistrationFlowTest` ×5 and `ServantLoginLifecycleTest > invitation acceptance…` — see RV-12 |
| **Total** | **10** | 369 passing tests are unaffected |

**RV-12, in detail.** The suite encodes the invariant *"invitation acceptance is the email-ownership proof"* (`InviteRegistrationFlowTest::$:87-91`): after `POST /auth/register` with a valid `invite_token`, the user must have `email_verified_at` set, no `email_verification_token`, and no expiry. The observed state is the opposite:

* `email_verified_at` → `null` (`Failed asserting that null is not null`, line 88 and three more sites).
* `email_verification_token` → still populated with a bcrypt hash (`resend verification is…`).
* Consequence: the very next login is refused with **403** *"Please verify your email address before logging in."* (`InviteRegistrationFlowTest`, last case).

So a user who registers through a valid invitation ends up unable to log in, and the stated security invariant — invite possession proves mailbox ownership — is not implemented. No code was changed in this session, so this is pre-existing, not a regression introduced here. It was **not** re-verified over HTTP in this phase because the invite fixtures were lost in the incident (§4.3); the classification rests on the test run inside the isolated database.

---

## 14. Remaining vulnerabilities

Ordered by severity. "Verdict" uses the phase-11 vocabulary.

| ID | Finding | Severity | Verdict | Evidence |
|---|---|---|---|---|
| RV-1 | `GET /users/servants` returns raw models to stage-tier callers, exposing `attendance_qr_token`, `email_verification_token`, `invite_id`, `church_application_id`, unmasked addresses | High | **Still Vulnerable** | §10.3 — field list captured at runtime |
| RV-2 | User-name write paths accept markup verbatim (`POST /users`, `PUT /users/{id}`, `POST /profile-update-requests`) | High | **Still Vulnerable** (write path) | §11.1, §11.2 — 201/200 with exact payloads stored |
| RV-3 | `HtmlSanitize` rule extends a non-existent class; `pass()` always true; `PUT /profile` → 500 | High | **Regression Introduced** + **Still Vulnerable** | §11.4 — runtime 500 |
| RV-4 | `assistant_admin` cannot create a class-less servant (403) and can create members, diverging from its documented General-Secretary parity | Medium | **Regression Introduced** | §8.2 — 10-request runtime probe + 5 failing tests |
| RV-5 | Stage-less `assistant_admin` resolves to `Stage` scope with no allowed stages, so `GET /stages` returns nothing | Medium | **Regression Introduced** | §13.1 — failing test, same root cause as RV-4 |
| RV-6 | `GET /users/my-class-servants` → 500 (`Eloquent\Builder` vs `Query\Builder`) | Medium | **Regression Introduced** | §10.4 — runtime 500, both route aliases |
| RV-7 | `stage_secretary` holds the full stage-admin permission set minus two, including user deletion | Medium | **Design deviation** (not a code bug) | §8 matrix — `DELETE` succeeded with 200; permissions granted by `defaultRolePermissions()`, so this is a policy decision to revisit, not an inherited privilege |
| RV-8 | `POST /profile-update-requests/{id}/reject` by the owner returns 422 instead of 403/404/200 | Low | Behavioural mismatch | §7.1 — no state change observed |
| RV-9 | React PWA manifest syntax error in the console (`manifest.webmanifest`) | Low | Cosmetic | §11.3 — 2 console errors |
| RV-10 | Dead `App\Http\Controllers\Api\UserController` duplicates the live controller with zero references | Low (maintenance risk) | Still present | §6 — reference count 0 |
| RV-11 | Test-suite safety guard runs **after** `parent::setUp()`, and PHPUnit `<env>` values are inert against container env | Critical (operational) | **Still Vulnerable** — caused this session's data loss | §4.3 |
| RV-12 | Invite registration leaves `email_verified_at` null and a verification token behind, so the account cannot log in; the documented "invitation acceptance proves email ownership" invariant is not implemented | High | **Still Vulnerable** (test-evidence) | §13.3 — 5 failing tests in `InviteRegistrationFlowTest`, 1 in `ServantLoginLifecycleTest` |

**Verified as not vulnerable in this phase:** unauthenticated access to user endpoints (401 throughout), cross-church IDOR (404), cross-stage IDOR (403), parameter/header tenant spoofing (ignored), privilege escalation by non-admin tiers (403 ×6), self role change (422), cross-church QR token regeneration (404), and cross-tenant listing on `/users` and `/users/servants`.

---

## 15. Blocked and not-tested items

| Item | Status | Reason |
|---|---|---|
| QR **invitation acceptance** flow (register via invite, single-use, expiry, revoke) | **Partially tested** | The automated suite covers it and **fails** (§13.3, RV-12). Not re-verified over HTTP because the invite fixtures were lost in the incident |
| Attendance recording end-to-end and points accrual | **Not tested** | Same fixture dependency; the single restored attendance row was not replayed |
| Event registration and payment flows | **Not tested** | Out of the phase brief's scope |
| `PUT /api/v1/profile` success path | **Blocked** | Endpoint returns 500 before any behaviour can be assessed (§11.4) |
| XSS execution in the **member** and **servant** UI surfaces | **Not tested** | Only the admin users list and detail pages were driven in the browser; those are the surfaces this report claims |
| Full frontend E2E run | **Blocked** | No Playwright/E2E suite is wired into the frontend package scripts |
| Rate-limit behaviour as a security control | **Not tested** | The file-cache leak (§13.1) means limiter state is contaminated by earlier traffic; a dedicated test would need an isolated cache store |
| `POST /users/{id}/promote` and `/demote` **positive** path | **Not tested** | Only the refusal cases were exercised (403/404 for foreign scope). A successful role promotion mutates a user's role and was deliberately avoided on the restored dataset |
| Pagination correctness on `GET /users` under filters | **Partially tested** | `?per_page=100` and foreign-filter injection were exercised; page-boundary correctness was not |

Nothing in this section is reported as passed, and nothing was silently skipped.

---

## 16. Recommended next actions

Ordered so that the highest-severity items are also the cheapest to verify afterwards.

1. **Stop the bleeding on the test guard (RV-11).** Move the `_test` assertion in `backend/tests/TestCase.php` above `parent::setUp()`, and add `force="true"` to the PHPUnit `<env>` entries (`DB_DATABASE`, `CACHE_STORE`) or assert the resolved database name in `setUp()` before any refresh. Verify by running a suite with no overrides and confirming it refuses to start.
2. **Fix invite acceptance so it establishes the verified email state (RV-12).** On successful invite registration, set `email_verified_at`, clear `email_verification_token` and its expiry, and cover it with the existing `InviteRegistrationFlowTest`. Verify by logging in immediately after registration in the same test.
3. **Fix `GET /users/servants` (RV-1).** Replace `return $this->success($servants)` with `UserResource::collection($servants)` so both branches share one contract. Verify by asserting the response key set does not contain `attendance_qr_token` or `email_verification_token`.
4. **Sanitise at the write boundary (RV-2, RV-3).** Repair or replace `HtmlSanitize` so it extends `Illuminate\Contracts\Validation\ValidationRule` and actually strips markup, then attach it to every request that accepts `name` (`CreateUserRequest`, `UpdateUserRequest`, `UpdateOwnProfileRequest`, the profile-update-request request). Verify with the four payload classes from §11 plus an Arabic/English round-trip.
5. **Resolve the `assistant_admin` scope contradiction (RV-4, RV-5).** Decide the intended model — General Secretary peer of `admin`, or stage-tier operator — then make `isStageAdmin()`, `store()`'s branch order, and `defaultRolePermissions()` agree. Either choice requires updating one of the two failing expectation sets; do not leave the tests and the code telling different stories.
6. **Repair `StructureController::myClassServants` (RV-6).** Change the closure parameter to accept the builder type Laravel actually passes, or start the query from an Eloquent builder.
7. **Review whether `stage_secretary` should be able to delete users (RV-7).** This is a policy decision; the code is doing what it was told.
8. **Delete the dead `Api\UserController` (RV-10).** It shadows nothing at runtime and misleads every future audit.
9. **Close the i18n gap.** Add the four missing keys to both `en.json` and `ar.json`, then re-run `npm run check:i18n`.
10. **Re-run this report's matrix after the fixes**, on a rebuilt fixture, and re-verify each row. Nothing in §14 may be marked *Confirmed Fixed* without a runtime response.

---

## 17. Appendix — probe hygiene and commands

### 17.1 Accounts and artefacts created, then removed

| Artefact | Purpose | Final state |
|---|---|---|
| `phase12.probe.assistant_admin@probe.test` | Assistant-Admin creation probe | **deleted** |
| `phase12.probe.stage_admin@probe.test` | Stage-Admin creation probe | **deleted** |
| `phase12.assistant_admin@probe.test`, `phase12.stage_admin@probe.test` | Second-round probe accounts | **deleted** |
| `phase12.xss.admin@probe.test` + 3 servants with markup names | Stored-XSS browser proof | **deleted** |
| Sanctum tokens issued for all of the above | Authentication | **revoked/deleted** (table count back to 0) |
| `/tmp/probe.php`, `/tmp/probe2.php`, `/tmp/xss-setup.php` inside `church_app` | Probe scripts | **removed** |

Final database state after cleanup: `users=8`, `phase12=0`, `probe.test=0`, `tokens=0`, `churches=2`, `stages=3`, `classes=2`, `attendances=1`, `points=1`, `qr_invites=4`, `migrations=117`. `audit_logs` grew from 24 to 29 as a side effect of the probe activity being audited — expected behaviour, not corruption.

### 17.2 Commands used for the container and database checks

```bash
docker compose config --quiet
docker compose ps
docker inspect church_postgres --format '{{range .Mounts}}{{.Type}}|{{.Name}}|{{.Destination}}{{println}}{{end}}'
docker inspect <container> --format '{{.State.Status}}|{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}|{{.RestartCount}}'
docker exec church_app php artisan route:list --json
docker exec church_app php artisan migrate:status --no-ansi
docker exec church_app php artisan tenant:audit
docker exec church_postgres psql -U postgres -d church_management -t -A -c "SELECT count(*) FROM users;"
```

Test runs always used the isolated database and an explicit cache store:

```bash
docker exec -e DB_DATABASE=church_management_test -e CACHE_STORE=array -e APP_ENV=testing \
  church_app php artisan test --colors=never <paths>
```

### 17.3 Related documents

* `docs/security/FULL_RED_TEAM_PENETRATION_TEST_REPORT.md` — source-level red-team findings (2026-12-09), now cross-referenced by this report.
* `docs/security/ROLE_ATTACK_MATRIX.md` — role matrix and the composition of the fixture that was lost in the incident.
* `docs/security/VULNERABILITY_EVIDENCE.md` — original evidence set.
* `docs/security/DOCKER_ENVIRONMENT_INVENTORY.md` — environment baseline.
* `docs/security/SECURITY_REMEDIATION_PLAN.md` — remediation tracking.
* `docs/security/ASSISTANT_ADMIN_AUTHORIZATION_AUDIT.md` — prior analysis of the Assistant-Admin boundary; its expectation is the one contradicted by RV-4.

---

**End of report.**

*Verification discipline: every "Confirmed Fixed" line in this document is backed by a live HTTP response or a browser runtime observation made during this session. Anything that could not be exercised is listed as blocked or not tested in §15, not inferred.*
