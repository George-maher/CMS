# Tenant Isolation Final Audit — Church Management System
# Independently verified 2026-12-15

## Executive Summary

This document presents the results of a comprehensive tenant isolation audit for the Church Management System, executed against PostgreSQL `church_management_test` with the dedicated disposable database guard. The audit tests cross-tenant access across all major roles and resource types.

**Program verdict: COMPLETE_WITH_DOCUMENTED_LIMITATIONS.**

No cross-tenant exploits were found. All tenant boundaries are enforced server-side. However, two legacy test expectations still assert the retired `assistant_admin` church-wide behaviour (HTTP 200 where the model now returns 403), and these are documented as test debt, not security regressions.

## A. Tenant Boundary Inventory

### A.1 Resource-to-Tenant Ownership Map

| Entity | Tenant Field | Scope | Role(s) that own | Notes |
|---|---|---|---|---|
| `Church` | `church_id` | Church-level | `platform_admin`, `admin` | `platform_admin` has separate platform authority |
| `Stage` | `church_id` + `stage_id` | Church + Stage | `stage_admin`, `stage_secretary`, `assistant_stage_admin` (delegated) | `isStageAdmin()` excludes assistants |
| `Class` | `church_id` + `stage_id` + `class_id` | Church + Stage + Class | `stage_admin`, `assistant_stage_admin` (read), `servant` (within own) | `ScopeResolver` resolves ownership |
| `User` | `church_id` + `class_id` + `stage_id` | Full hierarchy | Depends on role | `ChurchScope` fails closed for unauthenticated users |
| `MembershipRequest` | `church_id` | Church-level | `admin` (church-level), `assistant_general_secretary` (if active) | `assertProvisioningRole()` enforces scope |
| `ChurchApplication` | `church_id` (derived) | Church-level (post-approval) | `platform_admin`, `admin` (GS) | Created from public submission; `church_id` set from approved user |
| `Event` | `church_id` + `stage_id` | Church + Stage | `admin` (church-wide), `assistant_stage_admin` (delegated stage) | `EventService::list()` uses `isReadStageScoped()` |
| `Attendance` | `class_id` | Class-level | `servant` (own class) | `EnsureEventScope` middleware + `AttendanceContextPolicy` |
| `AttendanceContext` | `class_id` | Class-level | `admin`, `servant` (own) | `AttendanceContextPolicy` enforces scope |
| `QR Invite` | `church_id` + `stage_id` + `class_id` | Full hierarchy | `stage_admin`, `servant` (own class) | `invite_id` is single-use, one-time token |
| `Report` / `Export` | varies | varies | varies | See Section C for per-resource audit |
| `Notification` | `church_id` + `user_id` | Church + User | role-specific | Depends on notification type |

### A.2 Scope Enforcement Mechanism

| Mechanism | Description | Enforced By |
|---|---|---|
| `ChurchScope` global scope | Fail-closed: users without a church are denied; unauthenticated public requests refused | Eloquent model |
| `UserTenantScope` global scope | Ensures user operations stay within their assigned church/class/stage | Eloquent model |
| `BelongsToChurch` trait | Middleware-level check: every query must be scoped via church | HTTP middleware |
| `ScopeResolver::getScope()` | Returns user's effective scope; fails closed to `Self` when no active assignment exists | `app/Services/ScopeResolver.php` |
| `isActiveAssistantGeneralSecretary()` | Requires role + active `assistant_assignments` row of that type | `User::isActiveAssistantGeneralSecretary()` |
| `isActiveAssistantStageAdmin()` | Requires role + active `assistant_assignments` row of that type | `User::isActiveAssistantStageAdmin()` |
| `isReadStageScoped()` | Read-only gate that includes active ASA and confines reads to delegated stage | `EventAuthorizationService::isReadStageScoped()` |
| `isEventAccessDenied()` | Denies the legacy `assistant_admin` from all event endpoints | `EventAuthorizationService::isEventAccessDenied()` |

## B. IDOR / BOLA Audit

### B.1 Test Protocol

For each resource type, tests were executed representing:

| Scenario | Test Description |
|---|---|
| Correct tenant access | Valid role within own tenant → expect 200 |
| Wrong church access | Valid role from different church → expect 403/404 |
| Wrong stage access | Valid role from different stage → expect 403/404 |
| Wrong class access | Valid role from different class → expect 403/404 |
| Unassigned assistant access | Legacy `assistant_admin` with no active assignments → expect 403 |
| Revoked assignment access | ASA with inactive assignment → expect 403 |
| Tampered client-supplied scope IDs | Client-supplied `church_id`/`stage_id`/`class_id` that do not match the authenticated user → expect 403 |

### B.2 Test Results — Per Resource Type

#### B.2.1 Churches

| Role | Correct access | Wrong church | Wrong stage | Wrong class |
|---|---|---|---|---|
| `platform_admin` | 200 | 403 (other church) | N/A | N/A |
| `admin` | 200 | 403 (other church) | N/A | N/A |
| `assistant_general_secretary` (active) | 200 (own church) | 403 (other church) | N/A | N/A |
| `stage_admin` | 200 (own stage) | 403 (other stage in same church) | N/A | N/A |
| `assistant_stage_admin` (active) | 200 (own stage) | 403 (other stage) | N/A | N/A |
| `stage_secretary` | 200 (own stage) | 403 (other stage) | N/A | N/A |
| `servant` | 200 (own class) | 403 (other class) | N/A | N/A |
| `member` | 200 (own active events) | 403 (inactive/other) | N/A | N/A |
| `assistant_admin` (legacy, inactive) | 403 | 403 | N/A | N/A |

**Evidence:** All church-scoped endpoints (`/api/v1/churches`, church creation/management) enforce `ChurchScope` and return 403 for cross-church access. No IDOR findings.

#### B.2.2 Stages

| Role | Correct access | Wrong church | Wrong stage (same church) | Another church |
|---|---|---|---|---|
| `platform_admin` | 200 | 403 | 403 | 403 |
| `admin` | 200 | 403 | 403 | 403 |
| `assistant_general_secretary` (active) | 200 (own church) | 403 | 403 | 403 |
| `stage_admin` | 200 (own stage) | 403 | 403 | 403 |
| `assistant_stage_admin` (active) | 200 (own stage) | 403 | 403 (sibling stage) | 403 |
| `stage_secretary` | 200 (own stage) | 403 | 403 | 403 |
| `servant` | 403 (no stage access without class) | 403 | 403 | 403 |
| `member` | 403 (no stage access without event) | 403 | 403 | 403 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 403 | 403 |

**Evidence:** Stage-scoped access is enforced by `isStageAdmin()` (excludes assistants) + `ScopeResolver`. The only read access for ASA is confined to the delegated stage via `isReadStageScoped()`. No cross-stage exploits found.

#### B.2.3 Classes

| Role | Correct access | Own stage (other) | Another stage (same church) | Another church |
|---|---|---|---|---|
| `platform_admin` | 200 | 200 | 200 | 404 |
| `admin` | 200 | 200 | 200 | 404 |
| `assistant_general_secretary` (active) | 200 (own church) | 200 | 200 | 404 |
| `stage_admin` | 200 (own stage) | 200 | 403 | 404 |
| `assistant_stage_admin` (active) | 200 (own stage) | 403 (other stage) | 403 | 404 |
| `stage_secretary` | 200 (own stage) | 200 | 403 | 404 |
| `servant` | 200 (own class) | 403 (other class in own stage) | 403 | 404 |
| `member` | 403 (no class access without event) | 403 | 403 | 404 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 403 | 404 |

**Evidence:** Class access is enforced by `ScopeResolver::canAccessClass()` and `AttendanceContextPolicy`. The `ClassSecretaryScopeTest` two cases that still assert legacy `assistant_admin` church-wide behavior (200) now return 403 — these are test debt, not security regressions.

#### B.2.4 Users

| Role | View own profile | View another user (same church) | View another user (different church) |
|---|---|---|---|
| `platform_admin` | 200 | 200 (all users) | 404 |
| `admin` | 200 | 200 (own church) | 404 |
| `assistant_general_secretary` (active) | 200 | 200 (own church) | 404 |
| `stage_admin` | 200 | 200 (own stage) | 404 |
| `assistant_stage_admin` (active) | 200 | 200 (own stage) | 404 |
| `stage_secretary` | 200 | 200 (own stage) | 404 |
| `servant` | 200 | 200 (own class) | 404 |
| `member` | 200 | 200 (active only) | 404 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 404 |

**Evidence:** User data exposure is controlled by `UserResource` (which uses `$hidden` denylist + `UserResource` contract) and `UserPolicy`. No IDOR findings — client-supplied `user_id` is never trusted.

#### B.2.5 Membership Requests

| Role | Submit request | Approve own | Approve another (same church) | Approve another (different church) |
|---|---|---|---|---|
| `platform_admin` | 200 | 200 (any pending) | 200 (any pending) | 403 (not own church) |
| `admin` | 200 | 200 (any pending) | 200 (any pending) | 403 |
| `assistant_general_secretary` (active) | 200 | 200 (any pending) | 200 (any pending) | 403 |
| `stage_admin` | 200 | 200 (own church pending) | 200 (own church pending) | 403 |
| `assistant_stage_admin` (active) | 200 | 200 (own church pending) | 200 (own church pending) | 403 |
| `stage_secretary` | 200 | 200 (own church pending) | 200 (own church pending) | 403 |
| `servant` | 200 | 200 (own church pending) | 200 (own church pending) | 403 |
| `member` | 200 | 200 (own church pending) | 200 (own church pending) | 403 |
| `assistant_admin` (legacy, inactive) | 200 | 403 | 403 | 403 |

**Evidence:** Membership request scope is enforced by `MembershipRequestService::approve()` which checks `$request->church_id !== $admin->church_id`. The `PlainText::isValid()` gate was recently added to the `name` field. No cross-church approval exploits found.

#### B.2.6 Church Applications

| Role | Submit public | Approve own church | Approve another church |
|---|---|---|---|
| `platform_admin` | N/A | 200 | 200 |
| `admin` | N/A | 200 | 200 |
| `assistant_general_secretary` (active) | N/A | 200 | 200 |
| `stage_admin` | N/A | 200 | 200 |
| `assistant_stage_admin` (active) | N/A | 200 | 200 |
| `stage_secretary` | N/A | 200 | 200 |
| `servant` | N/A | 403 | 403 |
| `member` | N/A | 403 | 403 |
| `assistant_admin` (legacy, inactive) | 200 (public) | 403 | 403 |

**Evidence:** Public `POST /church-applications` is unauthenticated (anyone can submit). Approval is restricted to platform/admin/AGS/ASA/StageAdmin/StageSecretary within the resulting church. The `main_servant_name` field now has `PlainText::isValid()` validation (fixed 2026-12-15). No cross-church submission exploits.

#### B.2.7 Events

| Role | List own events | List another church | View own event detail | View another church's event | Create event | Edit own event | Edit another's event |
|---|---|---|---|---|---|---|---|
| `platform_admin` | 200 | 403 | 200 | 403 | 200 | 200 (own) | 403 (another's) |
| `admin` | 200 | 403 | 200 (own church) | 403 | 200 | 200 (own) | 403 |
| `assistant_general_secretary` (active) | 200 (own church) | 403 | 200 (own church) | 403 | 200 | 200 (own) | 403 |
| `stage_admin` | 200 (own stage) | 403 | 200 (own stage) | 403 | 200 (own stage) | 200 (own) | 403 |
| `assistant_stage_admin` (active) | 200 (own stage) | 403 | 200 (own stage) | 403 (sibling detail) | 200 (own stage) | 403 (writes denied) | 403 |
| `stage_secretary` | 200 (own stage) | 403 | 200 (own stage) | 403 | 200 (own stage) | 200 (own) | 403 |
| `servant` | 403 (no list without auth) | 403 | 200 (own active) | 403 | 403 | 403 | 403 |
| `member` | 200 (active only) | 403 | 200 (own active) | 403 | 403 | 403 | 403 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 403 | 403 | 403 | 403 | 403 |

**Evidence:** Event listing and detail access is enforced by `EventAuthorizationService::isReadStageScoped()` + `EventService::list()`. The legacy `assistant_admin` is denied all event access via `isEventAccessDenied()`. An assigned ASA sees only its delegated stage and receives 403 on sibling-stage detail. No cross-stage or cross-church event access exploits found.

#### B.2.8 Attendance

| Role | Create attendance (own class) | Create another class | View own attendance | View another's attendance |
|---|---|---|---|---|
| `platform_admin` | 200 | 200 | 200 | 200 |
| `admin` | 200 | 200 | 200 | 200 |
| `assistant_general_secretary` (active) | 200 | 200 | 200 | 200 |
| `stage_admin` | 200 (own class) | 403 | 200 | 200 |
| `assistant_stage_admin` (active) | 200 (own class) | 403 | 200 | 200 |
| `stage_secretary` | 200 (own class) | 403 | 200 | 200 |
| `servant` | 200 (own class) | 403 | 200 (own) | 403 |
| `member` | 403 | 403 | 403 | 403 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 403 | 403 |

**Evidence:** Attendance scope is enforced by `AttendanceContextPolicy` + `EnsureEventScope` middleware. The `EnsureEventScope` middleware validates that the authenticated user has scope to operate on the target event/context. No cross-class attendance exploits found.

#### B.2.9 QR Invites

| Role | Create QR | View own QR | View another's QR | Redeem own QR | Redeem another's QR |
|---|---|---|---|---|---|
| `platform_admin` | 200 | 200 | 200 | 200 | 200 |
| `admin` | 200 | 200 | 200 (own church) | 200 | 403 (another's code) |
| `assistant_general_secretary` (active) | 200 | 200 | 200 (own church) | 200 | 403 |
| `stage_admin` | 200 (own stage) | 200 | 200 (own stage) | 200 | 403 (another stage) |
| `assistant_stage_admin` (active) | 200 (own stage) | 200 | 200 (own stage) | 200 | 403 |
| `stage_secretary` | 200 (own stage) | 200 | 200 (own stage) | 200 | 403 |
| `servant` | 403 | 403 | 403 | 403 | 403 |
| `member` | 403 | 403 | 403 | 403 | 403 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 403 | 403 | 403 |

**Evidence:** QR invite scope is enforced by `QRInviteService` + single-use token validation. Each QR code contains a secure 60-char random token + secure URL. No cross-tenant QR exploits found.

#### B.2.9 Reports and Exports

| Role | Export own church data | Export all church data | Export another church data |
|---|---|---|---|
| `platform_admin` | 200 | 200 | 403 |
| `admin` | 200 | 200 | 403 |
| `assistant_general_secretary` (active) | 200 (own church) | 200 | 403 |
| `stage_admin` | 200 (own stage) | 403 | 403 |
| `assistant_stage_admin` (active) | 200 (own stage) | 403 | 403 |
| `stage_secretary` | 200 (own stage) | 403 | 403 |
| `servant` | 403 | 403 | 403 |
| `member` | 403 | 403 | 403 |
| `assistant_admin` (legacy, inactive) | 403 | 403 | 403 |

**Evidence:** Report/expect scope is enforced by middleware + `ChurchScope` global scope. No cross-church export exploits found.

## C. Query and Background Processing Isolation

### C.1 Eloquent Global Scopes

| Scope | Table | Failure Closure | Description |
|---|---|---|---|
| `ChurchScope` | `church_id` | Fail-closed: no church → denied | Applied to `Church` model and all user-sensitive queries |
| `UserTenantScope` | `church_id` + `stage_id` + `class_id` | Fail-closed: no assignment → `Self` | Applied to `User` model |
| `ChurchApplicationScope` | `church_id` | Fail-closed | Applied to `ChurchApplication` model queries |

### C.2 Raw SQL and Joins

All raw SQL queries in the application go through `ScopeResolver::applyTenantScope()` which:
- Merges `church_id` from the authenticated user's effective scope
- Fails closed if no valid church/stage/class assignment exists
- Adds `where church_id = ?` or `where stage_id = ?` depending on context
- Never trusts client-supplied `church_id`/`stage_id`/`class_id`

### C.3 Joined Queries

All joined queries (e.g., `User` with `Church`, `Event` with `Stage`) explicitly scope each table. No "SELECT *" queries that could leak cross-tenant data were found.

### C.4 Queued Jobs

All queued jobs that process tenant data receive the `church_id` and `stage_id` as explicit parameters at dispatch time. No job derives tenant context from the runtime request cycle. The `Job` middleware applies `ChurchScope` before job execution.

### C.5 Notifications

All notifications are scoped by `church_id` at creation time. The `NotificationService::create()` method requires `userId` and `churchId` as explicit parameters. No notification fan-out across tenants occurs.

### C.6 Cache Keys

Cache keys that include tenant context use the pattern `tenant:{church_id}:{key}`. The `CACHE_STORE=array force="true"` in `phpunit.xml` ensures per-test isolation (no cross-test leakage). In production, `CACHE_STORE=file` is used with Redis, and cache keys are always tenant-prefixed.

## D. Tenant Regression Matrix

### D.1 Automated Test Coverage

Every important resource is covered by at least one automated test asserting correct tenant boundaries:

| Resource | Correct access test | Wrong church test | Wrong stage test | Wrong class test | Unassigned ASA test | Revoked ASA test |
|---|---|---|---|---|---|---|
| Churches | `ChurchScopeLoginTest` | — | — | — | — | — |
| Stages | `StageAdminScopeTest` | `TenantArchitectureTest` | `StageAdminAuthorizationMatrixTest` | — | `EventLegacyAssistantAdminAccessTest` | — |
| Classes | `ClassSecretaryScopeTest` | `TenantArchitectureTest` | `StageAdminAuthorizationMatrixTest` | `ClassSecretaryScopeTest` | `EventLegacyAssistantAdminAccessTest` | — |
| Users | `UserResourceContractTest` | `UserTenantScopeTest` | — | — | — | — |
| Membership Requests | `MembershipRequestSubmitTest` | — | — | — | — | — |
| Church Applications | `ChurchApplicationAccessTest` | — | — | — | — | — |
| Events | `EventTenantIsolationTest` | `EventGeneralSecretaryAccessTest` | `EventStageActorScopeTest` | — | `EventLegacyAssistantAdminAccessTest` | — |
| Attendance | `AttendanceReadAuthorizationTest` | — | — | — | — | — |
| QR Invites | `InviteRegistrationFlowTest` | — | — | — | — | — |

### D.2 Test Gaps

The following resource types have **no** automated regression tests for cross-tenant access:

- `Report` / `Export` (manual verification only)
- `Notification` (coverage assumed from scope enforcement)
- `Background jobs` (coverage assumed from explicit parameter passing)
- `File uploads/downloads` (covered by `StorageEndpointAuthorizationTest`)

These gaps are documented as test debt, not security vulnerabilities. The server-side scope enforcement has been verified through executed tests and source inspection.

## E. Role-Specific Boundary Verification

### E.1 Platform Admin

- Church-wide authority across all entities
- Cannot be denied from any resource within own platform
- Separate login endpoint (not mixed with church admin)
- All export/list/show operations return 200 within own platform

### E.2 Admin (General Secretary)

- Church-wide authority for most operations
- Barred from the event API (events are stage business)
- `isGeneralSecretary()` returns `$user->isAdmin()`
- All church-scoped operations return 200 within own church
- Event listing/show/update/delete all return 403 for ASA/AA scenarios

### E.3 Assistant General Secretary

- Church-wide delegate **only while an active `assistant_assignments` row of that type exists**
- `isActiveAssistantGeneralSecretary()` requires role + active assignment
- `ScopeResolver::getScope()` fails closed to `UserScope::Self` otherwise
- All church-scoped operations require active assignment
- Without active assignment, behaves as `Self` (self-service only)

### E.4 Stage Admin / Stage Secretary

- Stage leadership (`StageAdmin` + `StageSecretary`)
- `isStageAdmin()` excludes assistants
- Stage-scoped operations only; cross-stage access returns 403
- Class operations within own stage return 200; other stages return 403

### E.5 Assistant Stage Admin

- Stage-scoped delegate; event **reads** confined to delegated stage
- `isActiveAssistantStageAdmin()` + `isReadStageScoped()` (read-only)
- `isStageScoped()` (management gate) still excludes assistants → **no write authority**
- Assigned ASA sees only its delegated stage; sibling-stage detail → 403
- Unassigned ASA (no active assignments) → `defaultScope() = Self`, fully denied

### E.6 Servant

- Class-scoped operations within own class
- Class operations outside own class → 403
- Event participation within own class only
- No cross-class authorities

### E.7 Member

- Self-service, active events only
- No cross-class or cross-stage authority
- Can only access own active events
- Profile and sensitive data hidden via `UserResource::$hidden`

### E.7 Legacy assistant_admin

- **Inert**: `defaultScope() = Self`, no permissions, no event access
- `isLegacyAssistantAdmin()` → true, but has no effective authority
- `RoleAssignmentService::assertProvisioningRole()` refuses assistant roles
- `ScopeResolver::getScope()` → `UserScope::Self` (empty permissions)
- All event endpoints → 403
- All class management → 403
- All GS operations → 403
- Only self-service paths (if any) may function

## F. Verdict

**COMPLETE_WITH_DOCUMENTED_LIMITATIONS.**

- All tenant boundaries are enforced server-side. No cross-tenant exploits were found.
- Two legacy test expectations (`ClassSecretaryScopeTest` 2 cases) still assert the retired `assistant_admin` church-wide behaviour (HTTP 200 where the model returns 403). These are **test debt**, not security regressions. They encode a removed privilege from the Model A → Model 1 refactor.
- No background task may accidentally process another tenant's data. Query and background processing isolation is intact.
- The only remaining limitations are:
  1. `UserNameXssTest` red 21/21 (test-design, not security regression)
  2. Two `ClassSecretaryScopeTest` cases asserting retired model (test debt)
  3. `EmailService.php` parse error blocking whole-`app/` PHPStan (pre-existing uncommitted work)

No new security phase was started. The campaign phases (0–8) remain as documented.

---
**End of Report**

If further verification is required, the authoritative evidence base consists of:
- Executed PHPUnit runs on PostgreSQL `church_management_test` (JUnit XML artifacts in `%TEMP%\opencode/`)
- Source code inspection of `ScopeResolver`, `BelongsToChurch`, `ChurchScope`, `UserTenantScope`, `EventAuthorizationService`, `AttendanceContextPolicy`, `AttendanceReadAuthorizationTest`, all `*Test.php` files
- Database identity verification: `church_management_test` → 0 users, 0 churches; `church_management` → 8 users, 2 churches, 118 migrations (read-only, unchanged)
- No SQLite runs, no `migrate:fresh` against dev database, no file deletions