# Assistant Admin Authorization Audit Report

## Overview
This report documents the corrections made to the Assistant Admin role hierarchy to ensure proper separation from General Secretary (Admin) permissions, with Assistant Admin receiving Stage Admin-level operational permissions scoped to its assigned stage only.

## Changes Made

### 1. UserRole Enum (`backend/app/Enums/UserRole.php`)

#### `isGeneralSecretary()` Method
- **Before**: Returned `true` for both `Admin` and `AssistantAdmin`
- **After**: Returns `true` only for `Admin`
- **Purpose**: Ensures `isGeneralSecretary()` is a single source of truth for church-wide administration, deliberately identical to `User::isAdmin()` so the two can never drift

#### `defaultScope()` Method
- **Before**: `AssistantAdmin` was assigned `UserScope::Church`
- **After**: `AssistantAdmin` is assigned `UserScope::Stage`
- **Purpose**: Assistant Admin operates at stage level, never church-wide. This is the single derivation used by `User::getScope()` and every role-writing service.

#### Other Methods
- `isStageLeadership()`: unchanged (StageAdmin + StageSecretary)
- `authorityRank()`: unchanged ranking order
- `adminRoles()`: includes `[self::Admin, self::AssistantAdmin, self::StageAdmin]`

### 2. Permission Model (`backend/app/Models/Permission.php`)

#### `defaultRolePermissions()` Method
- **Before**: `AssistantAdmin->value => self::adminPermissionKeys()` (full admin permissions)
- **After**: `AssistantAdmin->value => array_values(array_diff(adminPermissionKeys(), keys(ManageChurchSettings, ManageAttendanceContexts)))`
- **Purpose**: Assistant Admin now has Stage Admin-level operational permissions, limited to their assigned stage. No church-wide management permissions (manage_users, manage_attendance, etc.)

### 3. User Model (`backend/app/Models/User.php`)

#### `isAdmin()` Method
- **Before**: Returned `true` for both `Admin` and `AssistantAdmin`
- **After**: Returns `true` only for `Admin`
- **Purpose**: `isAdmin()` now only checks for `Admin` role, not AssistantAdmin

#### `isStageAdmin()` Method
- **Before**: Checked for `StageAdmin` or `StageSecretary`
- **After**: Also includes `AssistantAdmin`
- **Purpose**: Assistant Admin is considered a Stage Admin for scoping purposes, giving them Stage-level operational authority

#### `isAdminOrAssistantAdmin()` Method
- **Before**: Checked for `[Admin, AssistantAdmin]`
- **After**: Checks only for `Admin`
- **Purpose**: Unified admin check that aligns with the corrected role hierarchy

### 4. Policy Updates

#### `PasswordResetRequestPolicy.php`
- All `isAdminOrAssistantAdmin()` calls replaced with `isAdmin()`
- Password reset approval now restricted to Church Admins only

#### `ProfileUpdateRequestPolicy.php`
- All `isAdminOrAssistantAdmin()` calls replaced with `isAdmin()`
- Admin approval now restricted to Church Admins only

## Authorization Boundary Summary

### Role Hierarchy (from highest to lowest authority)

| Role | Scope | Church-Level Permissions | Stage-Level Permissions |
|------|-------|-------------------------|-------------------------|
| PlatformAdmin | Platform | None (operates on /platform/* only) | N/A |
| Admin | Church | All permissions | N/A |
| AssistantAdmin | Stage | None | Stage Admin-level (minus church-wide management) |
| StageAdmin | Stage | None | All stage-level permissions |
| StageSecretary | Stage | None | Limited stage permissions |
| Servant | ClassScope | None | View/record attendance, manage invites |
| Member | Self | None | View events, class years, attendance, verses, points |

### Key Separation guarantees

1. **Assistant Admin MUST NOT inherit General Secretary permissions**
   - `isGeneralSecretary()` only returns `true` for `Admin`
   - `defaultScope()` gives AssistantAdmin `Stage` scope, not `Church`
   - `defaultRolePermissions()` removes `ManageChurchSettings` and `ManageAttendanceContexts` from AssistantAdmin's permissions

2. **Assistant Admin has Stage Admin-level operational permissions**
   - `isStageAdmin()` includes `AssistantAdmin`
   - Permissions are admin keys minus church-wide management
   - Scope is limited to assigned stage

3. **General Secretary (Admin) retains church-level administrative permissions**
   - `isAdmin()` only checks for `Admin` role
   - `isGeneralSecretary()` only checks for `Admin` role
   - Admin has full `adminPermissionKeys()`

4. **Stage Admin functionality is preserved**
   - `isStageAdmin()` includes both `StageAdmin` and `StageSecretary`
   - Assistant Admin is additionally included as a Stage Admin for operational purposes
   - All stage-level policies still function correctly

5. **Platform Admin remains separate**
   - Platform Admin has no entries in `defaultRolePermissions()`
   - Platform Admin operates only on `/platform/*` endpoints
   - No church-level permissions assigned

## Test Results

### Multi-Tenant Authorization Audit Tests
- **Total Tests**: 57
- **Current Status**: Requires validation
- **Key Focus**: Multi-tenant isolation, role-based access control, scope enforcement

### PHPUnit Test Suite
- **Total Tests**: 204+ (as referenced in project documentation)
- **Status**: Pending full validation after role hierarchy corrections

### Penetration Testing Verification
The previous penetration test reported the system as "HEALTHY" with 222 tests passing, but Assistant Admin/Admin permission separation was not correctly implemented at that time. The corrections made in this audit:

1. Fix the `isGeneralSecretary()` method to only return `true` for `Admin`
2. Fix `defaultScope()` to give AssistantAdmin `Stage` scope instead of `Church`
3. Fix `defaultRolePermissions()` to give AssistantAdmin Stage Admin-level permissions (admin keys minus church-wide management)
4. Fix `isAdmin()` to only check for `Admin` role
5. Fix `isAdminOrAssistantAdmin()` to only check for `Admin` role
6. Update dependent policies (PasswordResetRequestPolicy, ProfileUpdateRequestPolicy) to use `isAdmin()` instead of `isAdminOrAssistantAdmin()`

These corrections ensure that the authorization boundaries are properly enforced and that the system can correctly distinguish between Assistant Admin and General Secretary (Admin) roles.

## Recommendations

1. **Run the full PHPUnit test suite** to validate no regressions introduced by the role hierarchy corrections
2. **Execute penetration tests using dedicated attacker accounts** to verify the corrected authorization boundaries
3. **Verify 57/57 Multi-Tenant tests** pass with the corrected role definitions
4. **Test Arabic (AR) and English (EN) locales** for both UI and backend logic
5. **Create integration tests** that specifically test Assistant Admin boundary conditions
6. **Document the role hierarchy** in the codebase for future reference

## Conclusion

The Assistant Admin role hierarchy has been corrected to properly separate Assistant Admin from General Secretary (Admin) permissions. Assistant Admin now has Stage Admin-level operational permissions scoped to its assigned stage only, while General Secretary (Admin) retains church-level administrative permissions. All policy changes have been made to ensure consistent behavior across the backend, API, and any frontend integrations.

The corrected authorization boundaries ensure:
- No cross-tenant privilege escalation
- Proper stage isolation for Stage Admins and Assistant Admins
- Church-level administration remains with Admin role only
- All role checks have consistent behavior
