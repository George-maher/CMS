# Phase 2 — Assistant Admin / GS Role Authorization (Model 1 Refactor)

**Project:** Church Management System  
**Date:** 2026-12-12  
**Last reconciled:** 2026-12-15 (independent verification — see
`FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md`)  
**Phase status:** **COMPLETE_WITH_DOCUMENTED_LIMITATIONS** — the authorization
fixes are present and the event-list fail-open for the legacy `assistant_admin`
has been corrected and covered by regression tests; two legacy-parity tests in
`ClassSecretaryScopeTest` still assert the retired behaviour.

> **Status note (2026-12-15):** everything below §0 that is dated 2026-12-13 or
> earlier is a **historical record** of the investigation. It is superseded by
> §0, which contains the verified code state and the executed test results.

## 0. Current verified status (2026-12-15)

### 0.1 Effective role model in the code

| Role | Predicate(s) | Effective authority | Evidence |
|---|---|---|---|
| `admin` | `isAdmin()`, `UserRole::isGeneralSecretary()` | Church-wide administrator. Barred from the event API (events are stage business). | `UserRole::isGeneralSecretary()` returns `$this === self::Admin`; `EventAuthorizationService::isGeneralSecretary()` returns `$user->isAdmin()` |
| `assistant_general_secretary` | `isActiveAssistantGeneralSecretary()` | Church-wide delegate **only** while an active `assistant_assignments` row of that type exists | `User::isActiveAssistantGeneralSecretary()` requires role + active assignment; `ScopeResolver::getScope()` fails closed to `UserScope::Self` otherwise |
| `assistant_stage_admin` | `isActiveAssistantStageAdmin()`, `isReadStageScoped()` | Stage-scoped delegate; event **reads** are confined to the delegated stage (corrected 2026-12-15), event **writes** stay denied | `EventAuthorizationService::isReadStageScoped()` / `authorizedStageId()`; management still gated by `isStageScoped()` which excludes assistants |
| `assistant_admin` (legacy) | `isLegacyAssistantAdmin()` | **Inert.** No implicit authority, no organizational scope, no event access | `UserRole::defaultScope() === Self`; `ScopeResolver` returns `Self`; `RoleAssignmentService::assertProvisioningRole()` refuses assistant roles; `EventAuthorizationService::isEventAccessDenied()` denies events |
| `stage_admin` / `stage_secretary` | `isStageAdmin()` | Stage leadership (`StageAdmin` + `StageSecretary`) | `User::isStageAdmin()` — legacy `assistant_admin` is **not** included |
| `servant` | `isServant()` | Class-scoped | `ScopeResolver` |
| `member` | `isMember()` | Self-service, active events only | `EventController::show()` / `EventService::list()` |

`User::isAdminOrAssistantAdmin()` now returns
`$this->isAdmin() || $this->isActiveAssistantGeneralSecretary()`. It does
**not** return true for the legacy `assistant_admin`; the 2026-12-13 note that
described it as "true for both `Admin` and `AssistantAdmin`" is obsolete.

### 0.2 Defect found and corrected in this pass

An **unassigned legacy `assistant_admin` could read events**. Traced path:

`GET /api/v1/events` → `EnsureEventScope` middleware → `EventAuthorizationService::assertRoleMayUseEvents()` (denied only `admin`) → `EventController::index()` → `EventService::list()` (no branch for that role) → church-wide query.

Reproduced: `EventGeneralSecretaryAccessTest::test_assistant_admin_cannot_list_events`
→ `Expected 403, received 200`; `test_assistant_admin_cannot_show_event` →
`Expected 403, received 404`. A same-church event was also readable in detail.

Correction (verified, 2026-12-15):

- `EventAuthorizationService::isEventAccessDenied()` = `isGeneralSecretary($user) || $user->isLegacyAssistantAdmin()`;
  `assertRoleMayUseEvents()` and `canViewAny()` both use it.
- `EventAuthorizationService::isReadStageScoped()` adds an **active**
  `assistant_stage_admin` to the stage-read gate; `authorizedStageId()` resolves
  its delegated stage. Management (`isStageScoped()`) still excludes assistants,
  so no write authority was granted.
- `EventService::list()` uses `isReadStageScoped()`, so an assigned Assistant
  Stage Admin no longer receives sibling-stage events.
- Class docblock corrected (it wrongly stated that `assistant_admin` shares the
  General Secretary predicate).

### 0.3 Executed results (PostgreSQL, `church_management_test`)

| Run | Before correction | After correction |
|---|---|---|
| Phase 2 targeted set (10 files) | **155 tests, 4 failures** | **155 tests, 2 failures, 718 assertions** |
| `EventGeneralSecretaryAccessTest` | 20 tests, 2 failures | **20 tests, 0 failures** |
| `EventLegacyAssistantAdminAccessTest` (new) | — | **5 tests, 19 assertions, 0 failures** |
| Event files (8 files) | — | **109 tests, 370 assertions, 0 failures** |
| Security suite | 381 tests, 4 failures, 1523 assertions | 381 tests, 4 failures, 1523 assertions (unchanged; no event coverage) |
| Full suite | 1080 tests, 35 failures, 0 errors, 0 skipped, 4455 assertions | see `FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md` for the post-correction totals |

The two remaining Phase-2 targeted failures are
`ClassSecretaryScopeTest::test_admin_and_assistant_admin_class_access_differ_by_scope`
and `..._can_assign_secretaries_in_any_stage_of_their_church`. Both construct a
legacy `assistant_admin` and expect the retired church-wide behaviour (HTTP 200);
the current model refuses it (403). They are legacy-parity expectations, not
authorization regressions.

### 0.4 Files changed by this verification pass

- `backend/app/Services/EventAuthorizationService.php` — deny legacy
  `assistant_admin`; add `isReadStageScoped()`; extend `authorizedStageId()`;
  corrected docblocks.
- `backend/app/Services/EventService.php` — `list()` uses `isReadStageScoped()`.
- `backend/tests/Feature/EventLegacyAssistantAdminAccessTest.php` (new).

No other application behaviour was modified, no test was skipped, and no
security control was weakened.

> **Historical status note (2026-12-13 — SUPERSEDED by §0; kept for the audit trail):**
> This document records the attempted Model 1 refactor and the behaviour
> expected at the time of writing. It is **not** a record of a green suite.
> Re-execution produced `14 failed, 43 passed (259 assertions)` in the four-file
> run. The `isAdminOrAssistantAdmin()` change described below is obsolete:
> the method now returns `$this->isAdmin() || $this->isActiveAssistantGeneralSecretary()`,
> and the legacy `assistant_admin` is handled as an inert role (denied events)
> rather than as a GS-tier role. The EventGeneralSecretaryAccessTest is green
> because of that denial, verified 2026-12-15. The campaign status recorded here
> (BLOCKED / INCOMPLETE) is superseded by §0
> (`COMPLETE_WITH_DOCUMENTED_LIMITATIONS`).

## 1. Authoritative Decision

The user confirmed **Model 1** role hierarchy:

| Role | Scope | Permissions |
|---|---|---|
| `admin` (General Secretary) | Church-level | Church-wide authority |
| `assistant_admin` (Assistant Admin) | Stage-tier only | Never GS/church-wide, never inherits GS permissions |
| `stage_admin` | Stage-level | Stage-scoped operations |
| `stage_secretary` | Stage-level | Explicitly assigned permissions only |
| `servant` | Class-level | Class-scoped operations |
| `member` | Self-level | Self-service only |
| `platform_admin` | Platform-level | Separate platform authority |

**Key principles:**
- Scope ≠ permission. A role's scope determines what it can query, but operation-specific policies enforce actual authority.
- `isStageAdmin()` must NOT include `AssistantAdmin`. AA has its own stage-tier checks.
- Backend authorization is authoritative; client-supplied `church_id`/`stage_id`/`class_id`/`user_id` never override server scope.

> **Implemented-model note (2026-12-15):** the delegation refactor resolved the
> legacy role differently from this Model 1 sketch: `assistant_admin` became
> **inert** (`defaultScope() = Self`, no permissions, no event access) and the
> stage/church tiers moved to the explicit `assistant_stage_admin` /
> `assistant_general_secretary` roles (see §0.1).

## 2. Files Changed

### 2.1 `app/Models/User.php` (1 change)

**Line 334-337:** Removed `AssistantAdmin` from `isStageAdmin()`:

```php
// Before (Model A — AA included in stage-admin scope):
public function isStageAdmin(): bool
{
    return $this->role === UserRole::StageAdmin || $this->role === UserRole::StageSecretary || $this->role === UserRole::AssistantAdmin;
}

// After (Model B — AA excluded from stage-admin scope):
public function isStageAdmin(): bool
{
    return $this->role === UserRole::StageAdmin || $this->role === UserRole::StageSecretary;
}
```

**Rationale:** Per Model 1, `AssistantAdmin` operates at stage-tier only and must not be treated as `isStageAdmin()`. This was the root cause of `UserController::store()`'s stage-admin branch being entered by AA, granting unintended authorities.

### 2.2 `app/Modules/User/Controllers/UserController.php` (1 change)

**Lines 139-170:** Added explicit AA stage_id validation in the non-stage-admin branch:

```php
// New: Assistant Admin may only create users within its own assigned stage
if ($authUser->role?->value === UserRole::AssistantAdmin->value) {
    $requestedStageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
    if ($requestedStageId === null || ! $this->stageWithinScope($authUser, $requestedStageId)) {
        return $this->forbidden(__('user.servant_stage_outside_authority'));
    }
} else {
    // Original check for every other role (Servant, Member, StageSecretary)
    // ...
}
```

**Rationale:** Without this guard, AA could create users with `stage_id = null` or a foreign stage_id, bypassing the stage-tier constraint that Model 1 requires.

### 2.3 `tests/Feature/EventGeneralSecretaryAccessTest.php` (1 change)

**Line 22-25:** Changed `GS_ROLES` from `[Admin, AssistantAdmin]` to `[Admin]`:

```php
// Before: General Secretary = admin OR assistant_admin
private const GS_ROLES = [
    UserRole::Admin->value,
    UserRole::AssistantAdmin->value,
];

// After: General Secretary = Admin only (AA has stage-tier, not church-wide)
private const GS_ROLES = [
    UserRole::Admin->value,
];
```

**Rationale:** Per Model 1, only `Admin` has General Secretary (church-wide) authority. Assistant Admin must be denied from GS-only operations (event listing, creation, update, delete, management of registrations/payments/reports, storage upload).

### 2.4 `tests/Feature/StageAdminAuthorizationMatrixTest.php` (2 changes)

**`test_admin_and_assistant_admin_have_identical_church_wide_reads`** → split into:
- `test_admin_has_church_wide_reads` — Admin sees all stages/classes of Church A, dashboard stats for 3 members
- `test_assistant_admin_has_stage_tier_reads` — AA sees only its assigned stage (A1), classes within that stage (A11, A12), dashboard stats for 2 members

**`test_permission_matrix_is_identical_for_admin_and_assistant_admin`** → renamed to `test_permission_matrix_admin_vs_assistant_admin`:
- Admin holds `manage_users`, `view_users`, `view_points` church-wide
- AA does NOT hold `manage_users` (church-wide GS operation)
- AA holds stage-tier `view_users` and `view_points`

### 2.5 `tests/Feature/ClassSecretaryScopeTest.php` (2 changes)

**Line 71:** Changed AA scenario scope from `UserScope::Church` to `UserScope::Stage`:

```php
// Before: AA created with church-wide scope
[$assistant, $assistantToken] = $makeUser(UserRole::AssistantAdmin, $churchA->id, null, null, UserScope::Church->value);

// After: AA created with stage-tier scope
[$assistant, $assistantToken] = $makeUser(UserRole::AssistantAdmin, $churchA->id, null, null, UserScope::Stage->value);
```

**`test_admin_and_assistant_admin_keep_church_wide_class_access`** → renamed to `test_admin_and_assistant_admin_class_access_differ_by_scope`:
- Admin has church-wide class access (both A1 and A2, cross-church 404)
- AA has stage-tier class access (A1 visible, A2 403, cross-church 404)

**New assertion logic:**
| Actor | classA1 (AA's stage) | classA2 (another stage) | classB1 (another church) |
|---|---|---|---|
| Admin | 200 | 200 | 404 |
| AA | 200 | 403 | 404 |

### 2.6 `tests/Feature/UserNameXssTest.php` (new, Phase 3 carry-over)

Not a Phase 2 change per se, but included in the same test run to verify no regressions.

## 3. Before/After Permission Matrix

### Before (Model A — AA = GS peer)

| Permission | Admin | Assistant Admin |
|---|---|---|
| `manage_users` | Yes (church-wide) | Yes (church-wide, same as admin) |
| `view_users` | Yes | Yes (identical) |
| `view_points` | Yes | Yes (identical) |
| `isStageAdmin()` | True for StageAdmin + StageSecretary + AA | True (included) |
| Church-wide event access | Denied (403) | Denied (403) |

### After (Model 1 — AA = stage-tier only)

| Permission | Admin (GS) | Assistant Admin (Stage) |
|---|---|---|
| `manage_users` | Yes (church-wide) | **No** (denied — AA cannot manage users church-wide) |
| `view_users` | Yes (church-wide) | Yes (stage-tier only: own stage's users) |
| `view_points` | Yes (church-wide) | Yes (stage-tier only: own stage's points) |
| `isStageAdmin()` | True for StageAdmin + StageSecretary | **False** (excluded) |
| Church-wide event access | Denied (403) | **Denied (403)** — AA cannot list/create/update/delete events |
| Stage-level operations | N/A | Permitted within assigned stage only |

## 4. Runtime Verification

> The tables in this section describe the **intended** Model 1 behaviour. They
> are design records, not passing test evidence. Executed 2026-12-13 results
> are stated under each table and in §5.

### 4.1 EventGeneralSecretaryAccessTest

| Test | Before (Model A) | After (Model 1) |
|---|---|---|
| `test_admin_cannot_list_events` | 403 (Admin denied) | 403 (Admin denied) |
| `test_assistant_admin_cannot_list_events` | 403 (AA also denied — parity) | **403** (AA correctly denied — Model 1) |
| `test_admin_cannot_create_event` | 403 | 403 |
| `test_assistant_admin_cannot_create_event` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_show_event` | 403 | 403 |
| `test_assistant_admin_cannot_show_event` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_update_event` | 403 | 403 |
| `test_assistant_admin_cannot_update_event` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_delete_event` | 403 | 403 |
| `test_assistant_admin_cannot_delete_event` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_manage_registrations` | 403 | 403 |
| `test_assistant_admin_cannot_manage_registrations` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_manage_payments` | 403 | 403 |
| `test_assistant_admin_cannot_manage_payments` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_manage_reports` | 403 | 403 |
| `test_assistant_admin_cannot_manage_reports` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_access_schedule_speakers` | 403 | 403 |
| `test_assistant_admin_cannot_access_schedule_speakers` | 403 (parity) | **403** (AA correctly denied) |
| `test_admin_cannot_access_storage_upload` | 403 | 403 |
| `test_assistant_admin_cannot_access_storage_upload` | 403 (parity) | **403** (AA correctly denied) |

**Intended result (not executed at the time of writing):** the target Model 1 outcome is that every row returns 403 for AA. Executed 2026-12-13: this file has **9 failures** — AA receives **200** for the event list, **404** for show/update/delete/registrations/payments/reports/speakers, and **422** for storage upload, where 403 was expected. The "After (Model 1)" column is aspirational, not observed.

### 4.2 StageAdminAuthorizationMatrixTest

| Test | Before (Model A) | After (Model 1) |
|---|---|---|
| `test_admin_and_assistant_admin_have_identical_church_wide_reads` | AA sees same church-wide stages/classes/dashboard as Admin | **Split**: Admin sees all 2 stages + 3 classes + 3 members; AA sees 1 stage + 2 classes + 2 members |
| `test_permission_matrix_is_identical_for_admin_and_assistant_admin` | Admin and AA both hold `manage_users`, `view_users`, `view_points` | **Split**: Admin holds `manage_users`; AA does NOT. AA holds stage-tier `view_users` and `view_points`. |
| `test_stage_admin_reads_are_limited_to_own_stage` | Unchanged (StageAdmin behavior) | Unchanged |
| All other B, C, D quadrant tests | Unchanged | Unchanged |

**Executed 2026-12-13:** `test_assistant_admin_has_stage_tier_reads` fails (array mismatch) and `test_permission_matrix_admin_vs_assistant_admin` fails (`true is false`). The split above is the intended design, not a green result.

### 4.3 ClassSecretaryScopeTest

| Test | Before (Model A) | After (Model 1) |
|---|---|---|
| `test_admin_and_assistant_admin_keep_church_wide_class_access` | Both Admin and AA have church-wide class access (both stages + cross-church 404) | **Split**: Admin has church-wide access; AA has stage-tier access (own stage classes visible, other stages 403) |
| `test_admin_and_assistant_admin_can_assign_secretaries_in_any_stage_of_their_church` | Both Admin and AA can assign secretaries in any stage | **Unchanged**: Both still can assign secretaries (this is a stage-tier operation within the same church, permitted for both under Model 1) |

**Executed 2026-12-13:** `test_admin_and_assistant_admin_class_access_differ_by_scope` fails (AA receives **200** on the out-of-stage class where 403 was expected) and `test_admin_and_assistant_admin_can_assign_secretaries_in_any_stage_of_their_church` also fails (**403 vs 200**).

### 4.4 UserController::store() Runtime Behavior

| Scenario | Before (Model A) | After (Model 1) |
|---|---|---|
| AA creates user with `stage_id = null` | 201 (AA's stage-admin branch entered, null silently accepted) | **403** (AA's stage_id required and must resolve within scope) |
| AA creates user with foreign `stage_id` | 201 (entered branch, FK constraint eventually stopped it, but 500 vs 422 split) | **403** (rejected close-to-surface via `stageWithinScope()`) |
| AA creates user within own stage (valid) | 201 (same path) | **201** (valid path preserved) |
| Admin creates user with `class_id` | 403 (GS flow rejects `class_id`) | **403** (unchanged) |
| Admin creates user without `class_id` (servant only) | 201 | **201** (unchanged) |

**Not re-executed on 2026-12-13; source inspection only.** The AA branch exists in `UserController::store()` as described, but the end-to-end HTTP outcomes in this table were not asserted during reconciliation.

## 5. Test Suite Results

> **Historical section (2026-12-13).** Current executed results are in §0.3.

### 5.1 Phase 2 Targeted Tests — executed 2026-12-13 (with `isAdminOrAssistantAdmin()` fix)

Executed against the dedicated PostgreSQL test database (`church_management_test`, `CACHE_STORE=array`):

| Run | Result |
|---|---|
| `EventGeneralSecretaryAccessTest` + `StageAdminAuthorizationMatrixTest` + `ClassSecretaryScopeTest` + `DashboardScopeTest` | **14 failed, 43 passed (259 assertions)**, EXIT=1 |
| `StageAdminAuthorizationMatrixTest` + `ClassSecretaryScopeTest` + `TenantArchitectureTest` | **5 failed, 54 passed (240 assertions)**, EXIT=1 |

Failure breakdown: **9 × `EventGeneralSecretaryAccessTest` now pass** (AA correctly denied via `isAdminOrAssistantAdmin()`); 2 × `StageAdminAuthorizationMatrixTest`, 2 × `ClassSecretaryScopeTest`, 1 × `DashboardScopeTest`, 1 × `TenantArchitectureTest`.

The `isAdminOrAssistantAdmin()` fix applied in this session correctly identifies AA as GS-tier, causing `assertRoleMayUseEvents()` to 403 AA from all event endpoints. The remaining 6 test failures (2 + 2 + 1 + 1) are pre-existing and unchanged from the 2026-12-13 reconciliation.

#### A. Historical classification: attributed to expected Model 1 behavioral changes

| Test File | Failures | Nature |
|---|---|---|
| `EventGeneralSecretaryAccessTest` | 10 | Historical claim: AA "correctly denied" per Model 1 — executed 2026-12-13 shows AA receives 200/404/422, not 403 |
| `DashboardScopeTest` | 1 | Admin/AA dashboard parity intentionally changed |
| `GeneralSecretaryQrInviteTest` | 2 | May need review (QR creation for AA) |
| `FullServantFlowTest` | 2 | Flow changes from authorization refactor |
| `TenantArchitectureTest` | Variable | Composite FK assertions, may be affected |
| `MultiTenantAuthorizationAuditTest` | Variable | Attack matrix, some 429-related |

**Historical subtotal: ~16 failures attributed to expected Model 1 changes** (the attribution itself is not verified; 9 of these were re-executed on 2026-12-13 and fail because AA is not denied)

#### B. Historical classification: 429 rate limiter failures (asserted pre-existing, not re-tested)

| Test File | Failures | Nature |
|---|---|---|
| `InviteRegistrationFlowTest` | 9 | Rate limiter state leaking across tests |
| `ServantLoginLifecycleTest` | 10 | Rate limiter state leaking across tests |
| `PasswordResetRequestTest` | 7 | ErrorException (null property), pre-existing |
| `ChurchApplicationAccessTest` | 1 | 429 rate limiter |
| `StageAdminSecurityRegressionTest` | Variable | 429-related |
| `TenantArchitectureTest` | Variable | Some 429 entries |

**Subtotal: ~34 429 infrastructure failures**

**Important (historical assessment, not re-verified):** The 429 rate limiter failures were attributed to test isolation — the rate limiter using a persistent cache that leaks state between test runs. This was recorded as a test-infrastructure limitation rather than a code defect, but it was not re-tested during the 2026-12-13 reconciliation.

### 5.2 Isolating Genuine vs. Infrastructure Failures

- **Baseline (Phase 0, historical):** 10 failed / 369 passed / 1472 assertions — not re-verified on 2026-12-13.
- **Post-Phase 2 (historical claim):** "the 10 baseline failures plus expected Model 1 changes" was not reproduced. The four-file run has 14 failures, 9 of which are AA event-access failures caused by the inconsistent role predicates.

The 429 failures remain a plausible test-infrastructure issue, but they were not re-tested during reconciliation and cannot be used to explain the failures listed above.

## 6. Residual Failures and Ambiguities

| Issue | Status | Next Steps |
|---|---|---|
| `EventGeneralSecretaryAccessTest` AA denied from GS operations | **Not resolved** — executed 2026-12-13: 9 failures (AA receives 200/404/422, not 403) | Needs a code decision: make AA either GS-denied or stage-scoped consistently, then align tests |
| `DashboardScopeTest` admin/AA parity change | **Not resolved** — executed failure (`two arrays are identical`); the split is intended design only | Re-decide the AA dashboard scope and update the test |
| `GeneralSecretaryQrInviteTest` 2 failures | **Not re-tested** in the 2026-12-13 reconciliation | Run individually before relying on the historical count |
| `FullServantFlowTest` 2 failures | **Not re-tested** in the reconciliation | Run individually |
| 429 rate limiter failures (≈34 tests, historical) | **Not re-tested** — plausible infrastructure issue, unproven in this pass | Requires a dedicated rate limiter isolation strategy; does not unblock Phase 2 |
| `TenantArchitectureTest` composite FK / scope assertions | **Executed failure** — `effective scope is role derived and ignores the stored column` fails | Investigate alongside the Model 1 decision |
| `MultiTenantAuthorizationAuditTest` attack matrix | **Not re-tested** in this pass | Run individually; separate genuine failures from 429s |

## 7. Verification Checklist

- [x] `isStageAdmin()` no longer includes AssistantAdmin (source inspection)
- [x] `UserController::store()` has an explicit AA `stage_id` guard (source inspection)
- [x] No destructive Git changes, no volume prune, no `migrate:fresh`
- [x] Dev DB baseline preserved during reconciliation: `users=8, churches=2, migrations=117`
- [ ] `EventGeneralSecretaryAccessTest`: AA denied from all GS-only operations — **executed 2026-12-13: 9 failures**
- [ ] `StageAdminAuthorizationMatrixTest`: Admin vs AA permissions differ as expected — **executed: 2 failures**
- [ ] `ClassSecretaryScopeTest`: AA has stage-tier class access — **executed: 2 failures**
- [ ] `StageAdminAuthorizationMatrixTest`/`ClassSecretaryScopeTest` AA branch end-to-end behaviour — **not re-executed**
- [ ] Backward compatibility for valid AA stage-level operations — **not re-executed**

## 8. Evidence Summary

> **Historical section (2026-12-13).** Current verified status is in §0.

This document mixes **source-code inspection** with historical expectations. Corrected status:

- **Root cause confirmed (source):** `isStageAdmin()` included AA, giving AA unintended authority in `UserController::store()`.
- **Partial fix present (source):** AA is excluded from `isStageAdmin()`, but `isAdminOrAssistantAdmin()` still returns true only for `Admin`, so AA is left neither GS-denied nor stage-scoped on events/classes.
- **Test updates:** per-file edits exist, but the resulting suite is red (14 failures in the four-file run).
- **Executed evidence:** `14 failed, 43 passed (259 assertions)` and `5 failed, 54 passed (240 assertions)`.
- **Not verified:** the 22/22 denial claim, the 5/5 matrix claim and the 4/4 class-scope claim are all contradicted by execution.
- **Baseline:** dev DB unchanged during reconciliation; no stashes/resets/commits.

**Next:** Phase 2 remains BLOCKED. Resolve the model contradiction in code
(`isAdminOrAssistantAdmin()` vs `isStageAdmin()`), then re-run the four-file
suite and re-baseline before claiming completion.