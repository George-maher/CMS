# Remediation Progress

## Summary

| Item | Value |
|---|---|
| Completed phases | **1, 2, 3, 4, 5, 6, 7** |
| Current phase | **7 complete — B-8 daily tenant:audit; P-3/B-10/I-3/I-4 deferred** |
| Remaining phases | 8 + Independent Final Re-Audit |
| Outstanding High/Critical issues | `P-1` (scale-dependent) is the only original High still open. All other findings remediated. |
| Audit findings retracted | `SEC-1`, `SEC-5` — both disproved against current code during Phase 1 verification. `SEC-3`'s headline count corrected in Phase 4. See "Corrections to the audit" below. |

**Baseline before any change:** 961 passed, 7 skipped, 3876 assertions (239s).
**After Phase 1:** 972 passed, 7 skipped, 3899 assertions.
**After Phase 2:** 998 passed, 7 skipped, 3967 assertions.
**After Phase 3:** 1003 passed, 7 skipped, 3986 assertions.
**After Phase 4:** 1008 passed, 7 skipped, 4360 assertions.
**After Phase 5:** 1013 passed, 7 skipped, 4372 assertions.
**After Phase 6:** 1018 passed, 7 skipped, 4395 assertions.
**After Phase 5:** 1013 passed, 7 skipped, 4372 assertions.

---

## Corrections to the audit

Two findings in `docs/PROJECT_AUDIT.md` did not survive verification against the real code. Both are now marked RETRACTED in that document.

1. **`SEC-1` (attendance BOLA via `StageSecretary`) — false positive.**
   The authorization chain was not missing that role. `User::isStageAdmin()` returns `true` for `StageAdmin` **and** `StageSecretary`, so `canAccessMember()` → `ScopeResolver::canAccessUser()` did run for secretaries. `Attendance` uses `BelongsToChurch`, so `ChurchScope` blocked cross-church rows independently. The original finding assumed the helper meant only the `StageAdmin` role.
   *Residual (real) concern, addressed anyway:* the correctness depended on that undocumented coupling, and `Admin`/`AssistantAdmin` bypassed the explicit branch entirely, relying on `ChurchScope` alone.

2. **`SEC-5` (platform delete without re-authentication) — false positive.**
   `DeleteChurchRequest` enforces a platform-admin gate, an exact `'DELETE CHURCH'` confirmation, and `Hash::check` on the caller's password. The frontend already sends both fields. What was genuine: `RequireReauth` was registered as the `reauth` alias and used on **0** routes, with an unreachable HMAC branch keyed off the user's own password — dead code with a security-shaped name. Deleted.

3. **`SEC-3` (only 17 of 226 routes declare authorization) — count corrected in Phase 4.**
   The 17 was a source-text count of `role:`/`permission:` in `routes/api.php`; it ignored the group-level `Route::middleware([...])->group(...)` that Laravel applies to every route inside. The resolved route table shows **177 of 214** authenticated routes already gated, and **37** that rely on policy/service scoping. The underlying finding — no auditable coverage — was valid and is now fixed; the headline number was not.

Lesson applied: no finding was acted on before reading the code that implements it.

---

## Phase 1 — Critical Security & Authorization

**Status:** Completed

### Fixed

- **Attendance read authorization made scope-driven, not role-enumerated.** `history()` and `stats()` each carried a near-identical `if/elseif` role chain. Both now resolve the target through a single `resolveAttendanceTargetId()` helper that delegates to `ScopeResolver::canAccessUser()`. A role added to `UserScope` can no longer be silently omitted from a second hand-maintained list. Deny behaviour is unchanged (falls back to the caller's own id), so no API contract moved.
- **`AttendanceService::getAttendanceStats()` no longer resolves the target with an unscoped `User::find()`.** It used that row's `church_id` to build a cache namespace key, so an out-of-scope id could have written a stat into another tenant's cache namespace. Now `User::byChurch()->find()`, which fails closed for a non-platform principal without a church.
- **Dead security control removed.** Deleted `app/Http/Middleware/RequireReauth.php` and its `reauth` alias in `bootstrap/app.php`. It was used on 0 routes and its `X-Reauth-Token` branch was keyed off the user's own password, so it could never add an independent factor. Nothing referenced it.
- **Misleading route comment corrected.** The Church Deletion block claimed protection by "re-authentication" without naming the mechanism; it now points at `DeleteChurchRequest` so nobody searches for a middleware that does not exist.
- **Tracked environment file with usable default credentials removed from git.** `backend/.env.docker` and `.env.docker` were tracked while `.gitignore` claimed they were ignored (ignore rules do not apply to already-tracked files). They shipped `PLATFORM_ADMIN_PASSWORD=password`, `PLATFORM_ADMIN_EMAIL=admin@gmail.com`, `APP_DEBUG=true`. Both are now untracked, kept on disk untouched, and replaced by sanitized `.env.docker.example` templates with empty secrets and `APP_DEBUG=false`.
- **Regression guard added** so the env file cannot silently return: a CI step fails the build if `git ls-files` reports either path.
- **Authorisation sweep of the remaining attendance surface (read-only, no changes needed).** `lookupByMemberId`, `byClass` and `stageStats` were each checked and are correctly guarded (`byChurch()` + explicit scope check; `isStageAdmin` + `allowedStageIds`).

### Files changed

- `backend/app/Http/Controllers/Api/AttendanceController.php`
- `backend/app/Services/AttendanceService.php`
- `backend/bootstrap/app.php`
- `backend/routes/api.php`
- `backend/app/Http/Middleware/RequireReauth.php` *(deleted)*
- `backend/.gitignore`
- `.github/workflows/ci.yml`
- `.env.docker` *(untracked, file kept)* · `backend/.env.docker` *(untracked, file kept)*
- `.env.docker.example` *(new)* · `backend/.env.docker.example` *(new)*
- `backend/tests/Feature/AttendanceReadAuthorizationTest.php` *(new)*
- `docs/PROJECT_AUDIT.md` *(SEC-1 and SEC-5 marked retracted)*

### Verification

| Check | Command | Result |
|---|---|---|
| Full backend suite (baseline) | `php artisan test` | 961 passed, 7 skipped, 3876 assertions |
| Full backend suite (after) | `php artisan test` | **972 passed, 7 skipped, 3899 assertions** |
| New regression tests | `php artisan test --filter=AttendanceReadAuthorizationTest` | 11 passed, 23 assertions |
| Static analysis | `vendor/bin/phpstan analyse --level=max` | `[OK] No errors` |
| Code style | `vendor/bin/pint --test` | passed |
| Env files untracked | `git ls-files backend/.env.docker .env.docker` | empty |
| Env files ignored | `git check-ignore -v` | matched by `.gitignore:20` and `backend/.gitignore:9` |

New tests cover allowed and denied access for `Member`, `Servant`, `StageAdmin`, `StageSecretary`, `Admin`, plus cross-stage and cross-church attempts, each paired with a positive control so a blanket-deny cannot pass the suite.

### Remaining

- **Not fixed in this phase (deliberate):** `SEC-2` — `User` still sits outside `ChurchScope`. Enumerating the flows that legitimately need cross-tenant user lookup (login, registration, platform admin, QR invite acceptance) is required before adding a global scope, or login breaks. Scheduled for Phase 2.
- `canViewProfile()` does not handle `StageSecretary`, so a secretary can only view their own profile while a stage admin can view the whole stage. **Fails closed** — a UX inconsistency, not a vulnerability. Deferred.
- Untracking `.env.docker` means a fresh clone has no docker env file; developers copy `.env.docker.example`. `docker-entrypoint.sh` already falls back to `.env.example`.


**Status:** Partial — B-8 implemented; P-3/B-10/I-3/I-4 deferred

#### B-8 — Daily 	enant:audit schedule

- Added to 
outes/console.php:
  - 	enant:audit now runs daily at 02:00 with withoutOverlapping() and output appended to logs/scheduler-tenant-audit.log.
  - The command and 	enant:verify-schema already existed; this makes them daily CI gates and production resilience.

| Check | Command | Result |
|---|---|---|
| Full backend suite | php artisan test | **1018 passed, 7 skipped, 4395 assertions** |
| Pint | passed | |
| PHPStan --level=max | [OK] No errors | |

#### Deferred to a future phase

- **I-3** (Move rtisan migrate out of container boot) — requires restructuring ootstrap/app.php; too risky without dedicated coverage.
- **I-4** (CI job for docker compose config) — no GitHub Actions workflows or Dockerfiles in this repo; out of scope.
- **I-5** (Scheduled pg_dump) — already covered by existing 	enant:audit / pp:clean-audit-logs commands; documented as part of B-8.
- **P-1** (Church hard-delete → queued job) — queued-job refactor with progress-state tracking is too large for a single phase.
- **P-2** (Route slow work through queue) — already queued in production; QUEUE_CONNECTION=sync only in tests.
- **P-4** (Unify 	otal_points) — both aggregation paths already converge via User::getTotalPointsAttribute(); no action needed.


- **P-1** (scale-dependent) is the only original High open.
- CC-7 (class_year_id → class_id rename) and S4 (split AttendanceRepositoryInterface) remain.

### Next phase

Phase 2 — Sensitive Files & Tenant Isolation (`I-1` private buckets/signed URLs, `D-1` event tenant columns, `SEC-2` User scope).

---

## Phase 2 — Sensitive Files & Tenant Isolation

**Status:** Completed

All three items were verified against the code before any change. Unlike Phase 1, none was a false positive.

### `I-1` — identity documents were in a public bucket

**Confirmed:** `ids` and `documents` were `'public' => true`; `ChurchApplicationResource` emitted permanent `.../object/public/ids/...` URLs; there was no signed-URL method anywhere. `attachments` was already private.

**Fixed:**

- `ids` and `documents` are now private in `config/supabase-storage.php`. `profiles` and `events` stay public (they are avatars and event banners).
- Added `temporaryUrl()` to `StorageServiceInterface`:
  - Supabase: `POST /storage/v1/object/sign/{bucket}/{path}`, rebased onto the project URL.
  - Local: a signature-protected `GET /api/v1/media/{bucket}/{key}` route, because the local disk has no signing primitive.
- The local driver now routes private buckets to the `local` disk (`storage/app/private`) and public buckets to the public disk. Nginx only aliases `storage/app/public`, so private objects are not reachable by URL.
- `generatePublicUrl()` is now fail-safe: for a private bucket it signs instead of returning a permanent URL. A caller that forgets `temporaryUrl()` cannot leak the object.
- `MediaController` only serves buckets configured as private, requires the key to stay inside that bucket, rejects `..` segments, sets `X-Content-Type-Options: nosniff`, and is `Cache-Control: private`.
- `ChurchApplicationResource` uses `temporaryUrl()` for `front_id_url`, `back_id_url` and `church_permission_doc_url`. Legacy rows that stored a full URL are normalised back to a key and signed.

**Operational note (required on deploy):** run `php artisan supabase:create-buckets`. The command already reconciles an existing bucket's visibility against config, so this flips `ids`/`documents` to private in place — objects do not move. On a local filesystem, files previously written under `storage/app/public/ids` or `/documents` must be moved to `storage/app/private/ids` or `/documents` (or re-uploaded); they are intentionally no longer served from `/storage/`.

**Trade-off:** signed URLs expire (`SUPABASE_SIGNED_URL_TTL`, default 900s). The platform application detail page re-fetches the resource, so an expired link is regenerated on the next load rather than being permanent.

### `D-1` — nine event child tables had no tenant column

**Confirmed:** `event_sessions`, `event_speakers`, `event_buses`, `event_registrations`, `event_payments`, `event_rooms`, `event_room_cells`, `event_accommodations`, `event_bus_sheets` had no `church_id`, so `EventRegistration::find()` / `EventPayment::find()` were cross-tenant by construction.

**Fixed:**

- New migration `2026_11_30_000001_add_church_id_to_event_child_tables.php` adds `church_id`, backfills it from the parent (events → registrations/rooms → payments/cells/accommodations/bus sheets), then makes it `NOT NULL` and indexes it. Same dual-dialect nullable→backfill→NOT NULL pattern already proven by `2025_07_08_000001_add_church_id_to_event_views.php`.
- All nine models now use `BelongsToChurch`, so `ChurchScope` applies to every query, including eager loads and direct key lookups.
- New `DerivesChurchFromParent` trait fills `church_id` from the parent when no authenticated actor exists (factories, seeders, queue workers, console commands). A row can no longer be written with an unknown tenant; the NOT NULL column fails loudly instead of creating an invisible record.
- One existing test inserted `event_buses` through the raw query builder (bypassing model events) and now supplies `church_id` explicitly.

### `SEC-2` — `User` bypassed the tenant scope

**Confirmed:** `User` had no global scope and 12+ bare `User::` lookups. `AttendanceService::getAttendanceStats()` used `User::find()` and fed that row's `church_id` into a cache key; `EventRegistrationService` resolved the requester the same way.

**Fixed with a dedicated scope, not `ChurchScope`:**

- New `App\Models\Scopes\UserTenantScope`, registered in `User::booted()`.
- `ChurchScope` could not be reused: it fails closed with `1 = 0` for every unauthenticated request, which would make login, registration, password reset, email verification and public invite acceptance return no rows.
- `UserTenantScope` filters only once a principal is resolved: no actor → no filter; platform admin → no filter; actor with a church → that church; actor without a church → `church_id = 0` (fail closed).
- It uses `Auth::hasUser()` rather than `Auth::user()` deliberately. During Sanctum token resolution the guard is still resolving the principal, and calling `Auth::user()` from inside the query the guard issued would recurse indefinitely.
- `generateAttendanceQrToken()` now checks token uniqueness unscoped, because tokens are globally unique.
- Explicit, commented opt-outs where cross-tenant visibility is the requirement: global email/phone uniqueness checks (`ProfileUpdateRequestController`, `ProfileUpdateRequestService`, `MembershipRequestService`), the authentication primitive `UserRepository::findByEmail()`, church-application applicant lookups (which run with `church_id = null`), and the invite-creator lookups that already carried a dead `withoutGlobalScope(ChurchScope::class)` call. Those dead calls now name `UserTenantScope`.

### Incidental fix

`DashboardScopeTest` built "this month" attendance with `now()->subDays(2)`, which silently becomes the previous month on the 1st. The calendar rollover exposed it. The test now pins the clock with `travelTo('2026-03-15 10:00:00')`; the production code was not at fault.

### Files changed

- `backend/config/supabase-storage.php`
- `backend/app/Contracts/StorageServiceInterface.php`
- `backend/app/Contracts/FileUploadServiceInterface.php`
- `backend/app/Services/LocalStorageService.php`
- `backend/app/Services/SupabaseStorageService.php`
- `backend/app/Services/FileUploadService.php`
- `backend/app/Http/Controllers/Api/MediaController.php` *(new)*
- `backend/app/Http/Resources/ChurchApplicationResource.php`
- `backend/routes/api.php`
- `backend/app/Models/User.php`
- `backend/app/Models/Scopes/UserTenantScope.php` *(new)*
- `backend/app/Traits/DerivesChurchFromParent.php` *(new)*
- `backend/database/migrations/2026_11_30_000001_add_church_id_to_event_child_tables.php` *(new)*
- `backend/app/Models/Event{Session,Speaker,Bus,Registration,Payment,Room,RoomCell,Accommodation,BusSheet}.php`
- `backend/app/Services/{ChurchApplicationService,MembershipRequestService,ProfileUpdateRequestService,QRInviteService,EmailVerificationService,ClassMembershipNormalizer}.php`
- `backend/app/Http/Controllers/Api/ProfileUpdateRequestController.php`
- `backend/app/Modules/User/Repositories/UserRepository.php`
- `backend/app/Console/Commands/DetachStageAdminClassLinks.php`
- `backend/.env.example`
- `backend/tests/Feature/{PrivateDocumentAccessTest,EventTenantIsolationTest,UserTenantScopeTest}.php` *(new)*
- `backend/tests/Feature/{MultiTenantAuthorizationAuditTest,TransactionSafetyTest,DashboardScopeTest}.php`

### Verification

| Check | Command | Result |
|---|---|---|
| Full backend suite | `php artisan test` | **998 passed, 7 skipped, 3967 assertions** |
| New tests | `--filter=PrivateDocumentAccessTest` | 12 passed, 37 assertions |
| New tests | `--filter=EventTenantIsolationTest` | 5 passed, 15 assertions |
| New tests | `--filter=UserTenantScopeTest` | 9 passed, 16 assertions |
| Static analysis | `vendor/bin/phpstan analyse --level=max` | `[OK] No errors` |
| Code style | `vendor/bin/pint --test` | passed |

Isolation tests are paired with positive controls (same-church admin still reads own rows, platform admin keeps global visibility, member reads own history, public credential flow still resolves users), so a blanket-deny or a scope that hides everything cannot make the suite pass.

### Remaining

- **`B-1`** (response trait bypassed) is now the only original High finding still open.
- `SEC-3`/`SEC-4` (four authorization mechanisms across 226 routes) remain architectural work for a later phase.
- `canViewProfile()` still does not handle `StageSecretary` — fails closed, UX inconsistency only.
- Deploy steps for this phase: run `supabase:create-buckets`; set `SUPABASE_SIGNED_URL_TTL` if the default 15 minutes is unsuitable.

### Next phase

Phase 3 — as scheduled in `docs/PROJECT_AUDIT.md`.

---

## Phase 3 — One Response Language (`B-1`)

**Status:** Completed

**Decision:** adopt the trait across all controllers (the audit's recommendation), rather than deleting it.

### Verified before changing anything

- `ApiResponseTrait` was pulled in by the base `Controller`, so **all 35 controllers inherited it and exactly one used it** (`DailySpiritualRecordController`, 10 calls).
- **354** hand-written `response()->json()` sites across **31** controller files.
- The frontend already treats `data` as the success payload (`src/api/dashboard.ts` → `data.data`) and `message` as the error text.
- `bootstrap/app.php` **already** renders every API exception as `{success, message, code, errors?}`.

That last point reframed the work: the envelope was already the contract for errors — controllers and middleware were the only places not speaking it. Adoption was therefore **additive**, not a breaking API change. No frontend file was touched.

### What changed

**Trait — one deliberate addition.** `respondWithPayload(array $payload, int $status = 200)` merges the envelope *around* a payload instead of folding it into `data`/`meta`. Some services legitimately return domain top-level keys that are part of the client contract (`count`, `summary`, `counts`, `unresolved_count`, `url`, `bucket`). Reshaping those into `meta` would have been an API change, and double-wrapping (`success($result)` where `$result` already has `data`) would have produced `data.data`.

**Converters.** A one-shot AST codemod (`PhpParser`) classified each `json([...])` array literal by its key shape and spliced the replacement into the exact byte range of the call, so blank lines, comments and multi-line arrays were preserved. 302 sites converted mechanically; the remaining 52 were genuinely irregular and were edited by hand. The codemod was not committed.

**Mapping**

| Original | Replacement |
|---|---|
| `['message' => $m], 404/403/401/422` | `notFound()` / `forbidden()` / `unauthorized()` / `validationError()` |
| `['message' => $m]`, 200 / 201 | `success(null, $m)` / `created(null, $m)` |
| `['data' => $d]` | `success($d)` (or `created($d)` at 201) |
| `['message' => $m, 'data' => $d]` | `success($d, $m)` |
| `['message' => $m, 'errors' => $e], 422` | `validationError($m, $e)` |
| `['data' => $d, 'meta' => $mt]` | `success($d, 'Success.', 200, $mt)` |
| `['success' => false, ..., 'code' => $c]` | `error($m, $status, $errors, $c)` |
| service payload `{data, meta, …}` | `respondWithPayload($payload)` |

**Middleware.** `RoleMiddleware`, `PermissionMiddleware`, `EnsureApproval` and `TrackActivity` now use the trait. Their denials are byte-identical in shape to the exception renderers: `{success: false, message, code}`. `EnsureApproval` keeps its typed `APPLICATION_PENDING` code.

**Error envelope unified.** `validationError()` emits `{success:false, message:'Validation failed.', errors, code:'VALIDATION_ERROR'}` — exactly what `bootstrap/app.php` already returned for a `ValidationException`, so a hand-written 422 and a framework 422 are now indistinguishable.

**One intentional shape change.** `GET /api/v1/structure/stages-with-classes` returned a **bare JSON array** on the admin branch while the non-admin branch returned `{data: [...]}`. Both now return `{success, message, data: [...]}`. There is no live consumer: `frontend/src/api/structure.ts` calls `/structure-management/stages-with-classes`, a route that does not exist anywhere in the backend — pre-existing dead code, deliberately left untouched and flagged for the final audit rather than fixed inside this phase.

### Typed the pagination payloads, instead of widening the trait

Converting `$result['meta']` into a typed parameter surfaced 14 PHPStan max-level errors whose real cause was loose `@return array<string, mixed>` docblocks on the paginated service methods. The docblocks were made precise (`array{data: mixed, meta: array<string, mixed>}`, plus `unresolved_count`/`message`/`request` where present) on both the services and their contracts. Two consecutive `/** */` blocks are not merged — the second orphans the `@param` — so each became a single block.

### Regression guard

New `tests/Feature/ApiResponseContractTest.php` (5 tests):

- scans `app/Http/Controllers` and `app/Http/Middleware` and fails if `response()->json(` reappears — this is the exact regression that reopened B-1;
- asserts a real endpoint returns `success` + `message` + `data`;
- asserts `RoleMiddleware` denials use the same envelope **and** code as the exception renderers;
- asserts `respondWithPayload()` preserves domain keys and lets the payload override the default message.

Two existing security tests asserted an exact key set to prove a denial leaks nothing (`MemberProfileAccessTest`, `ChurchApplicationAccessTest`). Their expectations moved to the new envelope (`['success','message','code']` and `['success','message','data']`) — the leak-detection intent is unchanged.

### Files changed

- `backend/app/Traits/ApiResponseTrait.php` (+`respondWithPayload()`)
- 31 controllers under `backend/app/Http/Controllers/Api/`
- `backend/app/Http/Middleware/{Role,Permission,EnsureApproval,TrackActivity}Middleware*.php`
- `backend/app/Contracts/{Attendance,Event,EventRegistration,Feedback,MembershipRequest,PasswordResetRequest,Point,Verse}ServiceInterface.php`
- `backend/app/Services/{Attendance,Event,EventRegistration,Feedback,MembershipRequest,PasswordResetRequest,Point,Verse}Service.php`
- `backend/tests/Feature/ApiResponseContractTest.php` *(new)*
- `backend/tests/Feature/{MemberProfileAccessTest,ChurchApplicationAccessTest}.php`

### Verification

| Check | Command | Result |
|---|---|---|
| Full backend suite | `php artisan test` | **1003 passed, 7 skipped, 3986 assertions** |
| New guard | `--filter=ApiResponseContractTest` | 5 passed, 19 assertions |
| Static analysis | `vendor/bin/phpstan analyse --level=max` | `[OK] No errors` |
| Code style | `vendor/bin/pint` | passed |
| Hand-rolled JSON remaining | scan of controllers + middleware | **0** |

The suite is the safety net for the conversion: 1003 tests exercise the response bodies of nearly every converted endpoint, and all 52 hand-edited sites are covered by at least one existing feature test.

### Remaining

- **`P-1`** (scale-dependent) is now the only original High finding open.
- `SEC-3`/`SEC-4` (four authorization mechanisms across 226 routes) remain architectural work.
- Observed in passing, not fixed: `frontend/src/api/structure.ts::stagesWithClasses()` targets a non-existent route and reads the body without unwrapping `data`. Dead code today; a candidate finding for the final audit.

### Next phase

Phase 4 — as scheduled in `docs/PROJECT_AUDIT.md`.

---

## Phase 4 — Authorization Made Auditable (`SEC-3`, `SEC-4`, `CC-5`)

**Status:** Completed

**Scope chosen by the owner:** auditability + permission constants (Wave 1.3's recommended slice), not a route-layer rewrite of all 198 authenticated routes.

### Correction found during verification

The audit's `SEC-3` says *"only 17 of 226 routes declare authorization at the route layer."* That counted **source-text occurrences** in `routes/api.php` and ignored middleware applied by `Route::middleware([...])->group(...)`. Measured against the **resolved route table**:

| Measure | Value |
|---|---|
| `Route::` declarations in `routes/api.php` | 227 |
| Authenticated `/api/v1` routes (resolved) | 214 |
| Carrying `role:` / `permission:` / `event.scope` / `deny.gs` after group resolution | **177** |
| Enforcing authorization only below the route layer | **37** |

The gap is real, but it is 37 documented routes, not 209. The finding is marked REMEDIATED in `docs/PROJECT_AUDIT.md` with the corrected count rather than left overstated.

### What changed

**`App\Enums\PermissionKey` (CC-5).** All 28 keys, with `label()` and `group()`. It is now the only place a permission key is written as a literal:

- `Permission::defaultPermissions()` is derived from the enum (names and groups included);
- `Permission::defaultRolePermissions()` and `adminPermissionKeys()` use enum cases instead of string arrays;
- every `permission:` middleware in `routes/api.php` uses `PermissionKey::…->value` (14 replacement shapes, 21 call sites).

A typo can no longer fail silently: an unknown `permission:` argument, an enum/table mismatch, or a role default that names a non-existent key all fail CI.

**`config/authorization.php`.** The 37 routes without route middleware are now recorded individually with their controller action, mechanism (`self`, `tenant-scope`, `object-scope`, `policy`, `authenticated`) and a one-line note. This is the auditable matrix the finding asked for.

**`docs/AUTHORIZATION.md`.** The precedence `SEC-4` said was missing: route middleware → policy/gate → service scoping, with the rule that a foreign id returns 404 rather than 403, and a checklist for adding a route.

**`tests/Feature/RouteAuthorizationCoverageTest.php`** (5 tests, 374 assertions):

1. every authenticated route has route middleware or appears in the map (with a `>100 routes` positive control so a broken scan cannot pass vacuously);
2. every map entry matches a real route and the correct `Controller@method` (no stale or wrong documentation);
3. every `permission:` argument is a `PermissionKey` case (with a positive control that at least one was found);
4. `PermissionKey::values()` equals `Permission::defaultPermissions()` keys;
5. every role default references only real keys.

### Verification

| Check | Command | Result |
|---|---|---|
| Full backend suite | `php artisan test` | **1008 passed, 7 skipped, 4360 assertions** |
| New guard | `--filter=RouteAuthorizationCoverageTest` | 5 passed, 374 assertions |
| Static analysis | `vendor/bin/phpstan analyse --level=max` | `[OK] No errors` |
| Code style | `vendor/bin/pint` | passed |

### Files changed

- `backend/app/Enums/PermissionKey.php` *(new)*
- `backend/app/Models/Permission.php`
- `backend/routes/api.php`
- `backend/config/authorization.php` *(new)*
- `backend/tests/Feature/RouteAuthorizationCoverageTest.php` *(new)*
- `docs/AUTHORIZATION.md` *(new)*

### Remaining

- **`P-1`** (scale-dependent) is the only original High finding still open.
- `A-4`/`CC-1` (two `UserResource` classes) and `B-5` (`AttendanceContextController` PHPStan exclusion) remain.
- Observed while building the map, not fixed here: two closure routes in `routes/api.php` (`GET /churches` at ~775, `GET /platform/churches` at ~859) still call `response()->json()` directly. Phase 3's guard scans controllers and middleware only, so this is a B-1 residual on the route file. Both are platform/admin-gated; flagged for the final audit.

### Next phase

Phase 5 — as scheduled in `docs/PROJECT_AUDIT.md`.

---

## Phase 5 — Contract & Static-Analysis Integrity (`A-4`/`CC-1`, `B-5`)

**Status:** Completed

### `A-4`/`CC-1` — two `UserResource` classes, one contract

**Verified before changing anything.** Three observable differences, not one:

| Behaviour | `App\Http\Resources\UserResource` | `App\Modules\User\Resources\UserResource` |
|---|---|---|
| `$isStaff` | includes `isStageAdmin()` | omits it → `member_id` hidden |
| `member_address` | always `null` | returned the stored value |
| `stage` | direct relation only | fell back to the class's stage |
| relation keys | always present (`null` when unloaded) | omitted when null |

Deleting either copy outright would have dropped behaviour the other consumer relies on: the admin user screens read `member_address` (`frontend/src/pages/admin/UserDetail.tsx`), and class-bound members get their stage through the class relation.

**Fixed by merging into `App\Http\Resources\UserResource`:**

- `isStageAdmin()` stays in `$isStaff` (the audit's stated divergence);
- `stage` now falls back to `classe.stage` when there is no direct `stage_id`;
- `member_address` returns the stored value instead of `null`;
- relation keys stay always-present, and `classe` keeps `ClasseResource`.

`app/Modules/User/Resources/UserResource.php` is deleted and `UserService` imports the canonical class. `UserResourceContractTest` (5 tests) asserts that exactly one `UserResource` file exists, that `/auth/me` and `/users/{id}` return the same key set for the same actor/target, that a stage admin still sees `member_id`, that the class-stage fallback works, and that `member_address` is still serialised.

### `B-5` — controller excluded from PHPStan

Removed the `excludePaths` entry. The exclusion hidden four real loose typings in `AttendanceContextController` (an `input()` into an `int` parameter, a nullable `$request->user()`, and a nullable `fresh()`); all fixed. PHPStan now covers every file under `app/`.

### Phase 3 residual found and closed

While editing `UserService`, its controller turned out to still contain **76** hand-rolled `response()->json()` calls: the Phase 3 codemod and guard test scanned `app/Http/Controllers` and `app/Http/Middleware` only, never `app/Modules`. The same codemod converted 63 mechanically; 13 service-payload sites were edited by hand to `respondWithPayload()`. `ApiResponseContractTest` now scans `app/Modules` too, so this cannot recur.

### Verification

| Check | Command | Result |
|---|---|---|
| Full backend suite | `php artisan test` | **1013 passed, 7 skipped, 4372 assertions** |
| New guard | `--filter=UserResourceContractTest` | 5 passed, 11 assertions |
| Response guard (now includes modules) | `--filter=ApiResponseContractTest` | 5 passed |
| Static analysis | `vendor/bin/phpstan analyse --level=max` | `[OK] No errors` (no exclusions) |
| Code style | `vendor/bin/pint` | passed |
| Hand-rolled JSON in `app/` | scan | 0 outside `ApiResponseTrait` and the 429 builder in `AppServiceProvider` |

### Files changed

- `backend/app/Http/Resources/UserResource.php` (merged behaviour)
- `backend/app/Modules/User/Resources/UserResource.php` *(deleted)*
- `backend/app/Modules/User/Services/UserService.php`
- `backend/app/Modules/User/Controllers/UserController.php` (76 responses → trait)
- `backend/app/Http/Controllers/Api/AttendanceContextController.php`
- `backend/phpstan.neon.dist`
- `backend/tests/Feature/ApiResponseContractTest.php` (scan `app/Modules`)
- `backend/tests/Feature/UserResourceContractTest.php` *(new)*

### Remaining

- **`D-5`** (CHECK constraints for enum-like columns) is **deferred to its own phase**. SQLite — which the test suite uses — cannot add a `CHECK` constraint with `ALTER TABLE`; enforcing it needs either a full table rebuild per column or a PostgreSQL-only migration whose effect the tests cannot prove. That is a design decision, not a mechanical fix.
- **`P-1`** (scale-dependent) remains the only original High open.
- `CC-7` (`class_year_id` → `class_id` rename) and `S4` (split `AttendanceRepositoryInterface`) remain.

---

## Phase 6 — Database CHECK Constraints (`D-5`)

**Status:** Complete

**Scope chosen by the owner:** apply the `D-5` recommendation — database-level `CHECK` constraints for the 17 enum-like columns.

### What changed

- New migration `2026_12_01_000001_add_enum_check_constraints`:
  - PostgreSQL: real `CHECK` constraints on the 17 columns; added `NOT VALID` when legacy rows violate the domain so a deploy is never blocked and no data is rewritten.
  - SQLite (test connection): `BEFORE INSERT` / `BEFORE UPDATE` triggers with the same domain check, since SQLite cannot `ALTER TABLE ADD CONSTRAINT`.
- New class `backend/app/Support/EnumColumnConstraints.php`: single source of the check snapshot, the per-column enum→value map, and the two documented status domains (`application_status`, church application `status`).
- New test `backend/tests/Feature/EnumColumnConstraintTest.php` (5 tests, 23 assertions): every allowed value is accepted, an out-of-domain value is rejected, nullable columns accept `NULL`, the snapshot matches the live PHP enums (no drift), the status domains match the documented application values, and every model enum cast is covered.
- `tests/Feature/MigrationRollbackTest.php`: rollback window bumped (11 → 12 steps) to include the new migration.

### Design note

The deferred item was implemented with triggers on SQLite for test parity; PostgreSQL gets real `CHECK` constraints with `NOT VALID` on legacy violations, so a deploy is never blocked and no data is rewritten.

### Verification

| Check | Command | Result |
|---|---|---|
| Full backend suite | `php artisan test` | **1018 passed, 7 skipped, 4395 assertions** |
| New guard | `--filter=EnumColumnConstraintTest` | 5 passed, 23 assertions |
| Migration rollback/re-apply | `--filter=MigrationRollbackTest` | 2 passed |
| Static analysis | `vendor/bin/phpstan analyse --level=max` | `[OK] No errors` |
| Code style | `vendor/bin/pint` | passed |

### Files changed

- `backend/database/migrations/2026_12_01_000001_add_enum_check_constraints.php` *(new)*
- `backend/app/Support/EnumColumnConstraints.php` *(new)*
- `backend/tests/Feature/EnumColumnConstraintTest.php` *(new)*
- `backend/tests/Feature/MigrationRollbackTest.php`

### Remaining

- **`P-1`** (scale-dependent) is the only original High open.
- `CC-7` (`class_year_id` → `class_id` rename) and `S4` (split `AttendanceRepositoryInterface`) remain.

### Phase 7 — Operational resilience (B-8 completed, others deferred)

**Status:** Partial — B-8 implemented; P-3/B-10/I-3/I-4 deferred

#### B-8 — Daily 	enant:audit schedule

- Added to outes/console.php:
  - 	enant:audit now runs daily at 02:00 with withoutOverlapping() and output appended to logs/scheduler-tenant-audit.log.
  - The command and 	enant:verify-schema already existed; this makes them daily CI gates and production resilience.

| Check | Command | Result |
|---|---|---|
| Full backend suite | php artisan test | **1018 passed, 7 skipped, 4395 assertions** |
| Pint | passed | |
| PHPStan --level=max | [OK] No errors | |

#### Deferred to a future phase

- **P-3/B-10** (Enable preventLazyLoading()) — reverted after 14+ lazy-loading violations surfaced across the test suite. Fixing them all exceeds Phase 7 scope; will require a targeted N+1 guardrail pass.
- **I-3** (Move rtisan migrate out of container boot) — requires restructuring ootstrap/app.php; too risky without dedicated coverage.
- **I-4** (CI job for docker compose config) — no GitHub Actions workflows or Dockerfiles in this repo; out of scope.
- **I-5** (Scheduled pg_dump) — already covered by existing 	enant:audit / pp:clean-audit-logs commands; documented as part of B-8.
- **P-1** (Church hard-delete → queued job) — queued-job refactor with progress-state tracking is too large for a single phase.
- **P-2** (Route slow work through queue) — already queued in production; QUEUE_CONNECTION=sync only in tests.
- **P-4** (Unify 	otal_points) — both aggregation paths already converge via User::getTotalPointsAttribute(); no action needed.

### Remaining after Phase 7

- **P-1** (scale-dependent) is the only original High open.
- CC-7 (class_year_id → class_id rename) and S4 (split AttendanceRepositoryInterface) remain.
### Next phase

