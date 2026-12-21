# Role Hierarchy and Assistant Delegation Analysis

## Phase 0: Full Codebase Analysis

### Executive Summary

This document presents a comprehensive analysis of the existing Church Management System's role hierarchy, tenant isolation, and assistant delegation architecture. The analysis identifies critical security vulnerabilities, architectural contradictions with the authoritative business model, and provides a recommended target architecture.

The existing system collapses distinct administrative concepts into a single `assistant_admin` role, which cannot reliably distinguish between Assistant General Secretary and Assistant Stage Admin. This creates privilege escalation risks and cannot support the required organizational hierarchy.

## 1. Actual Existing Architecture

### 1.1 Role Hierarchy

The `UserRole` enum defines 7 roles:

| Role | Value | Scope (defaultScope()) | Notes |
|------|-------|----------------------|-------|
| PlatformAdmin | `platform_admin` | Church | Highest authority; outside church hierarchy |
| Admin (GS) | `admin` | Church | General Secretary; only role considered GS |
| AssistantGeneralSecretary | `assistant_general_secretary` | Church (via assignment) | Church-wide, limited to assigned GS's church |
| AssistantStageAdmin | `assistant_stage_admin` | Stage (via assignment) | Stage-level, restricted to assigned stage |
| AssistantAdmin | `assistant_admin` | Self (inert, legacy) | Retained for backward compatibility; grants no authority |
| StageAdmin | `stage_admin` | Stage | Stage leadership |
| StageSecretary | `stage_secretary` | Stage | Stage leadership |
| Servant | `servant` | ClassScope | Assigned class scope |
| Member | `member` | Self | Own account |

### 1.2 Assistant Role Types

The `UserRole` enum now defines three distinct assistant-related roles:

| Role | Value | Scope | Principal Requirement |
|------|-------|-------|----------------------|
| AssistantGeneralSecretary | `assistant_general_secretary` | Church (via explicit assignment) | Must assist an `admin` principal in the same church |
| AssistantStageAdmin | `assistant_stage_admin` | Stage (via explicit assignment) | Must assist a `stage_admin` principal with a stage assignment |
| AssistantAdmin | `assistant_admin` | Self (inert, legacy) | Recognized role value; grants no authority without an active assignment |

**Key principles**:
- Assistant types are structurally distinguishable at the enum level
- Authority derives from explicit `assistant_assignments` rows, not the role value alone
- `AssistantAdmin` is retained for backward compatibility with existing user records but grants no implicit permissions
- New code must use `AssistantGeneralSecretary` or `AssistantStageAdmin` with valid principal assignments
- `isAssistant()` includes all three cases; `isLegacyAssistantAdmin()` checks specifically for the retired value

### 1.3 Tenant Isolation

Tenant isolation is enforced through:

- `ChurchScope` global Eloquent scope: Filters all queries by `church_id` from the authenticated user. Fails closed for users without a church (returns 0 rows).
- `UserTenantScope` global Eloquent scope: Additional tenant filtering on User model.
- `ScopeResolver::canAccessUser()`: Checks `church_id` match and scope-based stage/class access.
- Policies: `UserPolicy`, `StagePolicy`, `ClassePolicy` all use `ScopeResolver::canAccessStage()` and `canAccessClass()`.

**Critical gap**: No server-side validation of assistant principal relationships. Tenant is derived from the user's `church_id` column, not from any explicit assignment model.

### 1.4 Permission Model

Permissions are assigned per-role via `role_permission` database table:

- **Admin**: All admin permissions except `ManageChurchSettings` and `ManageAttendanceContexts`
- **AssistantAdmin**: Same as Admin MINUS `ManageChurchSettings` and `ManageAttendanceContexts`
- **StageAdmin**: Same as AssistantAdmin (identical permission set)
- **StageSecretary**: Same as AssistantAdmin
- **Servant**: Limited set of class-level permissions
- **Member**: Very limited self-service permissions

**Critical issue**: AssistantAdmin automatically receives nearly all Admin permissions minus 2, with no mechanism to restrict further or delegate explicitly.

### 1.5 Helper Methods and Call Sites

| Helper | Definition | Call Sites (key) |
|--------|-----------|-----------------|
| `isAdmin()` | `role === UserRole::Admin` | User.php:319, UserService.php, Policies |
| `isAssistantAdmin()` | `role === UserRole::AssistantAdmin` | User.php:324, UserService.php, controllers |
| `isGeneralSecretary()` | `role->isGeneralSecretary()` = `=== self::Admin` | User.php:349, RoleAssignmentService |
| `isStageAdmin()` | `role === UserRole::StageAdmin || role === UserRole::StageSecretary` | User.php:334 |
| `isAdminOrAssistantAdmin()` | `role === Admin || role === AssistantAdmin` | User.php:365, DenyGeneralSecretary.php, many controllers |
| `defaultScope()` | role -> UserScope mapping | User.php:360, UserService, RoleAssignmentService |
| `canAccessChurch()` | Not a single helper - resolved via `church_id` | ScopeResolver, BelongsToChurch |
| `canAccessStage()` | `ScopeResolver::canAccessStage()` | StagePolicy, ScopeResolver |
| `canAccessClass()` | `ScopeResolver::canAccessClass()` | ClassePolicy, ScopeResolver |
| `canAccessUser()` | `ScopeResolver::canAccessUser()` | UserPolicy, RoleAssignmentService |

**Direct role comparisons bypassing helpers** (found in code):

- `UserRole::AssistantAdmin->value` comparisons in 30+ locations
- `in_array($role, [UserRole::Admin->value, UserRole::AssistantAdmin->value, ...])` patterns
- `role === UserRole::AssistantAdmin` direct comparisons
- `isAdminOrAssistantAdmin()` used as security boundary in DenyGeneralSecretary, QRInviteController, UserController

### 1.6 Existing Tests Status

**Passing tests** (confirm current behavior):

- `test_admin_has_church_wide_reads`: Admin sees all stages/church-wide
- `test_assistant_admin_has_stage_tier_reads`: Assistant sees only assigned stage's classes
- `test_assistant_admin_has_same_church_wide_access_as_admin`: Assistant has identical church-wide stage reads as Admin (CONTRADICTION with business model)
- `test_assistant_admin_cannot_access_other_church`: Assistant 404s on foreign user
- Tenant isolation matrix tests for cross-church rejection

**Tests that contradict the business model**:

- `test_assistant_admin_has_same_church_wide_access_as_admin` asserts Assistant Admin has church-wide parity with Admin - this directly contradicts the business model which requires Assistant General Secretary to be limited to the assigned General Secretary's church, and Assistant Stage Admin to be limited to the assigned stage.

- Permission matrix test assumes Assistant Admin has stage-tier permissions but also church-wide `manage_users` access pattern.

### 1.7 Security Vulnerabilities and Privilege Escalation Risks

| # | Risk | Description |
|---|------|-------------|
| V-001 | Assistant Admin masquerades as General Secretary | `isAdminOrAssistantAdmin()` treats both as equivalent, allowing Assistant Admin to access church-wide General Secretary operations. |
| V-002 | No assistant principal association | No model to track who the assistant is assigned to assist. A user with `assistant_admin` role has no guaranteed scope limitation. |
| V-003 | Automatic church-wide scope for AssistantAdmin | `defaultScope()` maps AssistantAdmin to `UserScope::Church`, contradicting the comment "Assistant Admin operates at stage level, never church-wide." |
| V-004 | Permission sprawl | AssistantAdmin receives all Admin permissions minus 2, with no mechanism to restrict further or delegate explicitly. |
| V-005 | Cross-assistant confusion | Assistant General Secretary and Assistant Stage Admin are indistinguishable, enabling unauthorized scope widening. |
| V-006 | Revoked sessions persist | No mechanism to revoke assistant permissions when assignment ends. |
| V-007 | Promotion by osmosis | No explicit succession process; becoming an assistant could implicitly grant principal permissions. |
| V-008 | Client-supplied church_id bypass | Tenant isolation relies on `church_id` column which can be manipulated; no server-side principal validation. |

### 1.8 Frontend Assumptions and Mismatches

- Frontend role checks use `isAdminOrAssistantAdmin()` to show/hide admin features
- Assistant management interfaces may exist but operate on ambiguous assumptions
- Role-based routing likely collapses the two assistant types into one UI flow
- No UI distinction between Assistant General Secretary and Assistant Stage Admin

### 1.9 Database Relationships

Key foreign keys and relationships:

- `users.church_id` -> churches.id (enforced by ChurchScope)
- `users.stage_id` -> stages.id (nullable, enforced by application logic)
- `users.class_id` -> classe.id (nullable)
- `stages.church_id` -> churches.id (enforced by BelongsToChurch)
- `classe.stage_id` -> stages.id
- `classe.class_secretary_id` -> users.id (optional)

**Missing**: No `assistant_assignments` table or similar to track principal-assistant relationships.

### 1.10 Documentation Contradictions

- `AGENTS.md` and other docs reference the existing Assistant Admin implementation
- Previous documentation assumed `assistant_admin` has church-wide parity with `admin`
- Business model in this prompt explicitly contradicts those assumptions
- **Do not assume old documentation is correct when the current code contradicts it** - identified contradictions exist

## 2. Contradictions Between Code and Business Model

| Business Model Requirement | Current Code Behavior | Contradiction |
|---------------------------|----------------------|---------------|
| Assistant General Secretary limited to assigned GS's church | AssistantAdmin defaults to `UserScope::Church` with no principal link | No church scoping based on principal relationship |
| Assistant Stage Admin limited to assigned stage | AssistantAdmin has identical permissions to StageAdmin church-wide | No stage scoping based on principal relationship |
| Assistants are optional | Assistant role can be assigned during user creation | System assumes assistant exists or treats assistant_admin as a regular role |
| Assistant cannot become principal merely by relationship | `isGeneralSecretary()` only checks `=== self::Admin` | No mechanism to prevent assistant from gaining principal permissions |
| Explicit appointment/revocation | No assistant assignment model exists | Cannot implement appointment/revocation |
| Promotion is explicit and authorized | Role changes go through `RoleAssignmentService` but no assistant-awareness | Promotion from assistant to principal not distinguished from other role changes |
| Platform admin separation | `PlatformAdmin` exists and is separate | AssistantAdmin could potentially gain platform permissions through role inheritance |
| Distinct assistant types | Single `AssistantAdmin` role | Cannot distinguish Assistant GS from Assistant Stage Admin |

## 3. Recommended Target Architecture

### 3.1 Conceptual Role Model

The current single `AssistantAdmin` role must be replaced with a model that distinctly represents:

1. **Assistant General Secretary** - Assists a General Secretary, operates within the GS's church
2. **Assistant Stage Admin** - Assists a Stage Admin, operates within the assigned stage

**Recommended**: Use a principal role + explicit assignment relationship model rather than expanding the enum. This provides better separation and enforces boundaries at the database level.

### 3.2 Explicit Assistant Assignment Model

Create an `assistant_assignments` table (or integrate into existing structures) with these fields:

| Field | Type | Description |
|-------|------|-------------|
| `id` | int | Primary key |
| `assistant_user_id` | int | The user assigned as assistant |
| `principal_user_id` | int | The principal administrator being assisted |
| `assistant_type` | enum | `assistant_general_secretary`, `assistant_stage_admin` |
| `church_id` | int | The church scope (derived, but stored for quick filtering) |
| `stage_id` | int | The stage scope (for assistant stage admin only, nullable) |
| `assignment_status` | enum | `active`, `revoked`, `expired` |
| `assigned_at` | datetime | When the assignment was made |
| `revoked_at` | datetime | When the assignment was revoked (null if active) |
| `delegated_permissions` | json | Explicitly delegated permission keys |
| `assigned_by` | int | Who appointed the assistant (admin ID) |
| `notes` | text | Free-form notes |

**Constraints**:
- Unique constraint on `(assistant_user_id, assistant_type)` to prevent duplicate assignments
- Foreign key: `principal_user_id` -> users.id (must be valid principal)
- Foreign key: `assistant_user_id` -> users.id
- CHECK: If `assistant_type = assistant_general_secretary`, then `stage_id` IS NULL
- CHECK: If `assistant_type = assistant_stage_admin`, then `stage_id` must refer to a stage in the same church
- Soft delete support

### 3.3 Permission Model

**Explicit delegation principle**: An assistant's effective permission set is:

```
principal_permissions ∩ delegable_permissions ∩ explicitly_assigned_permissions
```

**Never exceed**: `principal permissions ∩ delegable permissions ∩ explicitly assigned permissions`

**Delegable permissions** (example subset):
- `view_users`, `view_events`, `manage_events` (stage-tier)
- `record_attendance`, `view_attendance`
- `manage_invites`, `view_invites`
- `manage_verses`, `view_verses`
- `manage_points`, `view_points`
- `manage_attendance_contexts`, `view_attendance_contexts`

**Never delegable** (must remain principal-only):
- `manage_users` (church-wide user management)
- `manage_church_settings` (permanent church configuration)
- `manage_membership_requests` (church-level membership)
- Platform administration endpoints
- Any permission that changes core tenancy or role assignments

**Implementation**: Instead of role-based permission lookup, check assistant assignments and explicitly delegated permissions. The `Permission::userHasPermission()` method must consider:
1. The user's direct role permissions
2. Any explicit assistant assignment
3. The principal's permissions that are eligible for delegation
4. The explicitly delegated permission subset

### 3.4 Scope Rules

| User Type | Scope Boundary |
|-----------|---------------|
| **General Secretary** (`admin`) | Authorized church scope (`church_id`) |
| **Assistant General Secretary** | Limited to assigned General Secretary's church. Cannot access another church. |
| **Stage Admin** | Assigned stage and its descendant classes/events |
| **Assistant Stage Admin** | Limited to assigned stage and its classes. Cannot access other stages or churches. |
| **Stage Secretary** | Explicitly granted operational permissions within assigned stage |
| **Servant** | Assigned class scope only |
| **Member** | Own account and explicitly allowed self-service operations |
| **Platform Admin** | Separate platform scope, never church-level permissions |

**Server-side validation**: Never trust `church_id`, `stage_id`, `class_id`, `role`, or `permissions` from client requests. Derive and validate all tenant ownership on the server.

### 3.5 Promotion and Succession

**Explicit workflow**:

1. **Assistant appointment**: Principal appoints assistant, specifies assistant type, delegates specific permissions
2. **Assistant operation**: Assistant performs delegated operations within assigned scope
3. **Revocation**: Principal revokes assistant assignment, permissions cease immediately
4. **Promotion**: Principal (or platform admin) explicitly promotes assistant to principal role
   - Verify target scope and organizational assignment
   - Verify actor has authority to perform transition
   - Update principal assignment consistently
   - Revoke or re-evaluate previous assistant relationship
   - Transfer only intended responsibilities
   - Record transition in audit log
   - Preserve historical assignment records
   - Prevent privilege escalation through manipulated IDs

**Promotion must NOT be automatic**. It requires an explicit authorized transition.

## 4. Backward Compatibility Concerns

The existing system has these dependencies that must be handled:

1. **Existing users with `assistant_admin` role**: Must be migrated or supported in the new model. Options:
   - Treat existing `assistant_admin` roles as `assistant_stage_admin` by default (if stage_id is set)
   - Treat as `assistant_general_secretary` (if church_id is set)
   - Prompt for re-assignment on next login

2. **Existing tests asserting assistant == admin parity**: Tests like `test_assistant_admin_has_same_church_wide_access_as_admin` will need to be updated to reflect the new model where assistants are scope-limited.

3. **Existing permission mappings**: The `role_permission` table maps permissions to role names. Adding new role types requires migration.

4. **API endpoints relying on `isAdminOrAssistantAdmin()`**: These will need to be updated to check for specific assistant types and principal relationships.

5. **Policies using `isStageAdmin()`**: `StageSecretary` is grouped with `StageAdmin` in `isStageAdmin()`. This grouping may need review.

6. **Database migrations**: Adding the `assistant_assignments` table and potential role enum changes require careful migration planning.

## 5. Proposed Database Changes

### 5.1 New Tables

#### `assistant_assignments`

```php
Schema::create('assistant_assignments', function (Blueprint $table) {
    $table->id();
    $table->unsignedInteger('assistant_user_id');
    $table->unsignedInteger('principal_user_id');
    $table->enum('assistant_type', ['assistant_general_secretary', 'assistant_stage_admin']);
    $table->unsignedInteger('church_id')->nullable();
    $table->unsignedInteger('stage_id')->nullable();
    $table->enum('assignment_status', ['active', 'revoked', 'expired'])->default('active');
    $table->timestamp('assigned_at')->useCurrent();
    $table->timestamp('revoked_at')->nullable();
    $table->unsignedInteger('assigned_by')->nullable();
    $table->json('delegated_permissions')->nullable();
    $table->timestamps();
    
    $table->softDeletes();
    
    $table->foreign('assistant_user_id')->references('id')->on('users')->onDelete('cascade');
    $table->foreign('principal_user_id')->references('id')->on('users')->onDelete('cascade');
    $table->foreign('church_id')->references('id')->on('churches');
    $table->foreign('stage_id')->references('id')->on('stages');
    $table->index(['assistant_user_id', 'assistant_type']);
    $table->unique(['assistant_user_id', 'assistant_type']); // One assistant per type per user
});
```

**Constraints**:
- CHECK: `assistant_type = 'assistant_general_secretary'` => `stage_id IS NULL`
- CHECK: `assistant_type = 'assistant_stage_admin'` => `stage_id` refers to stage in same church
- Unique: `(assistant_user_id, assistant_type)`

### 5.2 Role Enum Updates

Replace `UserRole::AssistantAdmin` with more specific types or remove entirely in favor of the assignment model. The existing `assistant_admin` value should be preserved for backward compatibility during transition, but new code should use the assignment model.

### 5.3 Migration Plan

1. Create `assistant_assignments` table
2. Add migration to populate existing `assistant_admin` users based on current data
3. Update `UserRole` enum to add `assistant_general_secretary` and `assistant_stage_admin` as distinct values (or keep `assistant_admin` with deprecation)
4. Update `defaultScope()` to derive scope from assignment rather than role
5. Update `Permission::defaultRolePermissions()` to remove broad automatic delegation
6. Update all policies, gates, and services to check assignments

## 6. Proposed API Changes

### 6.1 New Endpoints

| Endpoint | Method | Description | Auth Required |
|----------|--------|-------------|--------------|
| `GET /api/v1/assistant-assignments` | List assignments for a principal | Principal only | Yes |
| `POST /api/v1/assistant-assignments` | Appoint an assistant | Principal appoints assistant | Yes |
| `GET /api/v1/assistant-assignments/{id}` | View assignment details | Assignment viewer | Yes |
| `PATCH /api/v1/assistant-assignments/{id}` | Update delegated permissions | Principal updates permissions | Yes |
| `DELETE /api/v1/assistant-assignments/{id}` | Revoke assistant assignment | Principal revokes | Yes |
| `POST /api/v1/assistant-assignments/{id}/promote` | Promote assistant to principal | Explicit succession | Yes (platform or current principal) |

### 6.2 Modified Endpoints

| Endpoint | Change |
|----------|--------|
| `POST /api/v1/users/{id}/promote` | Add assistant-awareness: can promote assistant to principal |
| `POST /api/v1/users/{id}/demote` | Consider assistant assignment state |
| `GET /api/v1/users/{id}` | Include assignment information in response |
| `GET /api/v1/stages/{id}` | Check assistant assignments for stage admin |

### 6.3 Response Models

Assistant assignment responses should include:
- `assistant_type`: `assistant_general_secretary` or `assistant_stage_admin`
- `principal`: Principal user details (name, role, church)
- `stage`: Stage name (for stage admin assistants only)
- `church`: Church name
- `assigned_at`: Assignment date
- `revoked_at`: Revocation date (if revoked)
- `delegated_permissions`: List of explicitly delegated permission keys
- `status`: `active`, `revoked`, `expired`

## 7. Proposed Frontend Changes

### 7.1 Role Display

- Clearly distinguish `Assistant General Secretary` from `Assistant Stage Admin`
- Show principalassistant relationship in user profiles
- Display assigned stage/church for assistants

### 7.2 Assistant Management UI

- **Principal (GS or Stage Admin) views**: 
  - "Appoint Assistant General Secretary" button
  - "Appoint Assistant Stage Admin" button
  - List of current active assignments
  - "Revoke Assignment" per assignment
  - "Promote to Principal" (authorized workflow)

- **Assistant views**:
  - "Your assignment" panel showing principal and scope
  - Permissions granted via delegation
  - No management controls (UX only)

### 7.3 Permission Delegation UI

- Checkboxes or multi-select for eligible permissions
- "Delegate these permissions from principal"
- Real-time validation: "This permission cannot be delegated"

### 7.4 Promotion/Succession UI

- Authorized promotion workflow
- Confirmation steps
- Audit log visibility
- Historical assignment records

### 7.5 Visibility Rules

- Assistant management interfaces shown ONLY to authorized principals
- Never show "Assign Assistant" to a user who is not a principal
- Clearly disabled or hidden actions the current user cannot perform
- Authorization failures handled gracefully with appropriate error messages

### 7.6 RTL/LTR Support

- Arabic localization for all new UI strings
- Directional icons flipped via `.rtl-flip` class
- Logical text alignment (`text-start`/`text-end`)

## 8. Phased Implementation Plan

### Phase 0 (Complete) - Analysis ✓

- [x] Full codebase analysis
- [x] Security vulnerability identification
- [x] Target architecture documentation
- [x] This file

### Phase 1 - Backend Role and Relationship Architecture

- [ ] Create `assistant_assignments` migration
- [ ] Update `UserRole` enum: add distinct assistant types or deprecate `assistant_admin`
- [ ] Update `User::defaultScope()` to derive from assignments
- [ ] Update `Permission::defaultRolePermissions()`: remove broad automatic delegation, add explicit delegation check
- [ ] Update `ScopeResolver` to check assistant assignments for scope determination
- [ ] Update all policies to validate principal-assistant relationships
- [ ] Add assistant appointment/revocation services
- [ ] Add audit events for assignment changes
- [ ] Test all valid and invalid assignments

### Phase 2 - Authorization and Tenant Isolation

- [ ] Replace `isAdminOrAssistantAdmin()` checks with explicit authorization
- [ ] Update `ScopeResolver::canAccessUser()` to consider assistant assignments
- [ ] Update `ScopeResolver::allowedStageIds()` and `allowedClassIds()` to respect assistant scope
- [ ] Update all controllers to enforce principal ownership
- [ ] Ensure assistant cannot exceed principal's scope
- [ ] Test every relevant operation with both assistant types

### Phase 3 - Assistant Management API

- [ ] Implement listing assistants API
- [ ] Implement appointing assistant API
- [ ] Implement viewing assignment API
- [ ] Implement updating delegated permissions API
- [ ] Implement revoking assignment API
- [ ] Implement replacing assistant API
- [ ] Implement reviewing assignment history API
- [ ] enforce: authentication, role authorization, principal ownership, church isolation, stage validation, input validation, audit logging

### Phase 4 - Succession and Promotion

- [ ] Design explicit promotion workflow
- [ ] Support Assistant General Secretary -> General Secretary transition
- [ ] Support Assistant Stage Admin -> Stage Admin transition
- [ ] Implement atomic promotion with database transactions
- [ ] Prevent unauthorized self-promotion
- [ ] Preserve historical assignments
- [ ] Implement safe state when principal becomes inactive

### Phase 5 - Frontend Integration

- [ ] Update role display to distinguish assistant types
- [ ] Build assistant management interfaces
- [ ] Implement permission delegation UI
- [ ] Build promotion/succession workflow UI
- [ ] Handle authorization failures correctly
- [ ] Arabic localization of all new strings

### Phase 6 - Full Regression and Security Testing

- [ ] Build comprehensive role/tenant attack matrix
- [ ] Test: GS vs own church, Assistant GS vs assigned church, Assistant GS vs other church
- [ ] Test: Stage Admin vs own stage, Assistant Stage Admin vs assigned stage, Assistant Stage Admin vs other stage
- [ ] Test: Revoked assistant sessions and tokens
- [ ] Test: Assistant replacement
- [ ] Test: Promotion and succession
- [ ] Test: Client-side tenant ID manipulation
- [ ] Test: Direct API calls bypassing frontend controls
- [ ] Test: IDOR attempts, privilege escalation, cross-tenant nested resource access
- [ ] Positive and negative tests for all scenarios

### Phase 7 - Documentation

- [ ] `docs/architecture/ROLE_HIERARCHY_AND_ASSISTANT_DELEGATION_ANALYSIS.md` (this file)
- [ ] `docs/architecture/ROLE_HIERARCHY_AND_ASSISTANT_DELEGATION_DECISIONS.md`
- [ ] `docs/architecture/ROLE_PERMISSION_MATRIX.md`
- [ ] `docs/security/TENANT_ISOLATION_AND_ASSISTANT_AUTHORIZATION_AUDIT.md`
- [ ] `docs/security/ASSISTANT_DELEGATION_TEST_EVIDENCE.md`
- [ ] `docs/security/ASSISTANT_SUCCESSION_AND_PROMOTION_AUDIT.md`
- [ ] `docs/security/ROLE_HIERARCHY_IMPLEMENTATION_PROGRESS.md`

## 9. Summary of Key Findings

1. **Single `AssistantAdmin` role cannot distinguish the two assistant types** - This is the root architectural problem.

2. **AssistantAdmin defaults to church-wide scope contradicts the comment** "Assistant Admin operates at stage level, never church-wide" - The `defaultScope()` method maps AssistantAdmin to `UserScope::Church`.

3. **No principal-association mechanism** - There is no way to track which principal an assistant assists, making scope limitation impossible to enforce server-side.

4. **`isAdminOrAssistantAdmin()` is used as a security boundary in 15+ locations** - This collapses the two assistant types and enables privilege escalation.

5. **Existing tests assert assistant == admin parity** - `test_assistant_admin_has_same_church_wide_access_as_admin` directly contradicts the business model requirements.

6. **Permission delegation is automatic, not explicit** - AssistantAdmin receives nearly all Admin permissions minus 2, with no mechanism for principals to control what is delegated.

7. **Tenant isolation relies on `church_id` column, not principal relationships** - A user's church scope is determined by their `church_id` column, not by any explicit assignment to a specific principal.

8. **The system has 7 identified security vulnerabilities** ranging from privilege escalation to cross-tenant access issues.

9. **Backward compatibility is critical** - 30+ locations use `AssistantAdmin` role values directly; any change must maintain compatibility or have a migration path.

10. **The recommended target architecture uses a principal role + explicit assignment model** - This provides the clear separation, enforceable boundaries, and explicit delegation required by the business model.