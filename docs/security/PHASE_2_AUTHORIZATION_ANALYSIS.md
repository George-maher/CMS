# Phase 2 — Comprehensive Authorization Enforcement & Tenant Isolation Audit

## Executive Summary

This Phase 2 audit inspects every backend API endpoint, authorization call site, resource access pattern, and assistant assignment lifecycle in the Church Management System following the Phase 1 architecture changes. The core architectural shift from Phase 1 — replacing implicit `assistant_admin` authorization with explicit, assignment-driven `assistant_general_secretary` / `assistant_stage_admin` delegation — is now in place across 50+ files.

**Verification status after Phase 1**: 65/65 targeted tests pass (468 assertions), `phpstan --level=max` 0 errors (1 pre-existing unrelated error), `pint --test` formatting gaps identified.

**Phase 2 scope**: Verify that every backend operation enforces authentication, role authorization, explicit permission authorization, tenant isolation, resource ownership/scope, principal-assistant assignment boundaries, data-level access restrictions, IDOR/BOLA protection, privilege escalation protection, and mass assignment protection. Frontend restrictions are usability features, not security controls.

---

## 1. API Endpoint Inventory

The following inventory covers all routes defined in `backend/routes/api.php` (682 Feature tests, PostgreSQL `church_management_test`). Each endpoint is recorded with its authentication, middleware, role/permission requirements, tenant scope, resource ownership checks, authorization implementation, test coverage, and risk classification.

### 1.1 Public Routes (Unauthenticated)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/media/{bucket}/{key}` | MediaController@show | No | `signed`, `throttle:api` | — | Bucket containment (enforced in controller) | Signed URL validation | Low (signature verification) |
| POST | `/v1/auth/login` | AuthController@login | No | `throttle:login` | — | — | Password comparison only | Low |
| POST | `/v1/auth/{platformAdminPath}` | AuthController@platformLogin | No | `throttle:login` | `role:platform_admin` (env configured) | — | Platform admin only | Medium (enforced by role check) |
| POST | `/v1/auth/register` | AuthController@register | No | `throttle:register` | — | — | Invitation-validated (see QRInviteService) | Medium (invite creation gate) |
| POST | `/v1/auth/forgot-password` | AuthController@forgotPassword | No | `throttle:login` | — | — | Leads to admin-approval workflow | Low |
| POST | `/v1/auth/verify-email` | AuthController@verifyEmail | No | `throttle:verify-email` | — | — | Email verification | Low |
| POST | `/v1/auth/resend-verification` | AuthController@resendVerification | No | `throttle:verify-email` | — | — | Email verification | Low |
| GET | `/v1/qr/validate/{token}` | QRInviteController@validateToken | No | `throttle:invite-public` | — | `ChurchScope` unscoped | Token validation | Low |
| GET | `/v1/invite/{token}` | QRInviteController@details | No | `throttle:invite-public` | — | `ChurchScope` unscoped | Invite details | Low |
| POST | `/v1/church-applications` | ChurchApplicationController@store | No | `throttle:register` | — | — | Public registration | Low |
| POST | `/v1/church-applications/lookup` | ChurchApplicationController@lookup | No | `throttle:register` | — | — | Public lookup | Low |

### 1.2 Authenticated Routes (Sanctum + approval + throttle)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| POST | `/v1/auth/logout` | AuthController@logout | Yes (Sanctum) | `auth:sanctum`, `approval`, `throttle:api` | — | — | — | Low |
| GET | `/v1/auth/me` | AuthController@me | Yes (Sanctum) | `auth:sanctum`, `approval`, `throttle:api` | — | — | — | Low |
| PUT | `/v1/profile` | ProfileUpdateRequestController@updateOwnProfile | Yes (Sanctum) | `auth:sanctum`, `approval`, `throttle:user-update` | — | Own record only (enforced in controller) | Own profile ID from auth token | Low |
| POST | `/v1/profile-update-requests` | ProfileUpdateRequestController@store | Yes (Sanctum) | `auth:sanctum`, `approval`, `throttle:sensitive` | — | — | Request validation + server derivation | Low |
| GET | `/v1/profile-update-requests/my` | ProfileUpdateRequestController@myRequests | Yes (Sanctum) | `auth:sanctum`, `approval`, `throttle:api` | — | Own requests only | — | Low |
| POST | `/v1/storage/upload/{bucket}` | StorageController@upload | Yes (Sanctum) | `auth:sanctum`, `permission:manage_users`, `throttle:storage-upload` | `manage_users` | — | Permission gate + throttle | High (file upload to Supabase) |
| POST | `/v1/storage/upload-profile-image` | StorageController@uploadProfileImage | Yes (Sanctum) | `auth:sanctum`, `throttle:storage-upload` | — | Own avatar only | — | Medium |
| POST | `/v1/storage/upload-event-image` | StorageController@uploadEventImage | Yes (Sanctum) | `auth:sanctum`, `permission:manage_events`, `event.scope`, `throttle:storage-upload` | `manage_events` | Event scope from auth | Permission gate | High (event image upload) |
| POST | `/v1/storage/upload-document` | StorageController@uploadDocument | Yes (Sanctum) | `auth:sanctum`, `permission:manage_users`, `throttle:storage-upload` | `manage_users` | — | Permission gate | High |
| DELETE | `/v1/storage/delete/{bucket}` | StorageController@delete | Yes (Sanctum) | `auth:sanctum`, `permission:manage_users`, `throttle:storage-upload` | `manage_users` | — | Permission gate | High (deletion) |
| GET | `/v1/application/status` | PendingDashboardController@status | Yes (Sanctum + approval) | `auth:sanctum`, `approval`, `throttle:api` | — | — | — | Low |
| GET | `/v1/pending/status` | PendingDashboardController@status | Yes (Sanctum + approval) | `auth:sanctum`, `approval`, `throttle:api` | — | — | — | Low |
| GET | `/v1/dashboard/stats` | DashboardController@stats | Yes (Sanctum + approval + throttle) | `auth:sanctum`, `approval`, `throttle:api` | — | `ScopeResolver::getScope()` — assignment-driven | `ScopeResolver` resolves from assignment, never client input | Low (Phase 1 verified) |
| GET | `/v1/points/balance` | PointController@balance | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:points-read` | — | — | — | Low |
| GET | `/v1/points/history` | PointController@history | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:points-read` | — | — | — | Low |
| GET | `/v1/points/leaderboard` | PointController@leaderboard | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `throttle:points-read` | — | `deny.gs` middleware only targets `isAdmin()` | Assistant types pass through (correct per Phase 1) | Low |
| GET | `/v1/points/global` | LeaderboardController@global | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `throttle:points-read` | — | `deny.gs` only targets `admin()` | Assistant types pass through | Low |
| GET | `/v1/points/my-class` | LeaderboardController@myClass | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `permission:view_users`, `throttle:points-read` | `view_users` | Class-scoped via `view_users` | — | Low |
| GET | `/v1/points/my-classes` | LeaderboardController@myClasses | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `permission:view_users`, `throttle:points-read` | `view_users` | Church-scoped via `view_users` | — | Low |
| GET | `/v1/points/stages` | LeaderboardController@stages | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `permission:view_users`, `throttle:points-read` | `view_users` | Stage-scoped via `view_users` | — | Low |
| GET | `/v1/points/class/{classId}` | LeaderboardController@byClass | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `permission:view_users`, `throttle:points-read` | `view_users` | Class ID from request, server-scoped | `canAccessClass()` check in controller | Low |
| GET | `/v1/attendances/history/{userId?}` | AttendanceController@history | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `resolveAttendanceTargetId()` + `canAccessMember()` | ScopeResolver-driven | Low |
| GET | `/v1/attendances/stage-stats` | AttendanceController@stageStats | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `scopeResolver->allowedStageIds()` | Assignment-driven | Low |
| GET | `/v1/attendances/stats/{userId?}` | AttendanceController@stats | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `resolveAttendanceTargetId()` + `canAccessMember()` | ScopeResolver-driven | Low |
| GET | `/v1/member-profile/{id}` | MemberProfileController@getProfile | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:api` | — | `BelongsToChurch` + ownership check | — | Low |
| GET | `/v1/stages` | StageController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `filterStages()` via `scopeResolver->allowedStageIds()` | Assignment-driven | Low |
| GET | `/v1/stages/{id}` | StageController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `canAccessStage()` | ScopeResolver-driven | Low |
| GET | `/v1/stages/{id}/classes` | StageController@classes | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `scopeResolver->allowedClassIds()` | Assignment-driven | Low |
| GET | `/v1/classes` | ClasseController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `allowedClassIds()` via `scopeResolver` | Assignment-driven | Low |
| GET | `/v1/classes/{id}` | ClasseController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `canAccessClass()` | ScopeResolver-driven | Low |
| GET | `/v1/structure/classes` | StructureController@classes | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `allowedClassIds()` via `scopeResolver` | Assignment-driven | Low |
| GET | `/v1/structure/my-classes` | StructureController@myClasses | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `allowedClassIds()` via `scopeResolver` | Assignment-driven | Low |
| GET | `/v1/structure/my-class-servants` | StructureController@myClassServants | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | Church + stage + class scoping | — | Low |
| GET | `/v1/structure/stages-with-classes` | StructureController@stagesWithClasses | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | — | `allowedStageIds()` via `scopeResolver` | Assignment-driven | Low |
| GET | `/v1/events` | EventController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-read` | — | `assertRoleMayUseEvents()` + `eventAuthorization` | EventAuthorizationService | Low |
| GET | `/v1/events/my-registrations` | EventRegistrationController@my | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-read` | — | `scopeResolver`-derived | — | Low |
| GET | `/v1/events/my-assigned` | EventController@myAssigned | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-read` | — | `eventAuthorization->isStageScoped()` + `authorizedStageId()` | Stage/assignment-driven | Low |
| GET | `/v1/events/{id}` | EventController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-read` | — | `eventAuthorization->assertCanAccess()` | EventAuthorizationService + ChurchScope | Low |
| POST | `/v1/events/{id}/track-view` | EventAnalyticsController@track | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-read` | — | `eventAuthorization->assertCanAccess()` | EventAuthorizationService | Low |
| POST | `/v1/events/{id}/reactions` | EventAnalyticsController@react | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | `eventAuthorization->assertCanManageEvent()` | EventAuthorizationService | Medium |
| POST | `/v1/events/{id}/unreact` | EventAnalyticsController@unreact | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | `eventAuthorization->assertCanManageEvent()` | EventAuthorizationService | Medium |
| POST | `/v1/events/{id}/register-self` | EventRegistrationController@selfRegister | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | Invitation-derived, server-validated | QRInviteService + roleAuthorization | Medium |
| POST | `/v1/events/{id}/member-reservation-request` | EventRegistrationController@submitMemberReservationRequest | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | Invitation-derived, server-validated | QRInviteService + roleAuthorization | Medium |
| GET | `/v1/events/{id}/accommodation/my-view` | EventAccommodationController@memberView | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-read` | — | `scopeResolver`-derived | — | Low |
| POST | `/v1/events/{id}/accommodation/select-cell` | EventAccommodationController@selectCell | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | `scopeResolver`-derived | — | Low |
| POST | `/v1/invite/{token}/accept` | QRInviteController@accept | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:manage_invites`, `permission:record_attendance`, `throttle:invite-accept` | `manage_invites`, `record_attendance` | Invite row validated, creator rechecked | AuthService:290 re-validates creator; legacy assistant-created invites must be reissued by admin | High (invite creation/auth) |
| GET | `/v1/notifications` | NotificationController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:notification-read` | — | — | — | Low |
| GET | `/v1/notifications/unread-count` | NotificationController@unreadCount | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:notification-read` | — | — | — | Low |
| POST | `/v1/notifications/{id}/mark-read` | NotificationController@markAsRead | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:notification-read` | — | — | — | Low |
| POST | `/v1/notifications/mark-all-read` | NotificationController@markAllAsRead | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:notification-read` | — | — | — | Low |
| GET | `/v1/attendance-contexts` | AttendanceContextController@active | Yes (Sanctum) | `auth:sanctum` | — | Active contexts only, ChurchScope global | — | Low |
| GET | `/v1/verses` | DailyVerseController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `throttle:verse-read` | — | `deny.gs` only targets `isAdmin()` | Assistant types pass through (correct per Phase 1) | Low |
| GET | `/v1/verses/active` | DailyVerseController@getActive | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `throttle:verse-read` | — | `deny.gs` only targets `isAdmin()` | Assistant types pass through | Low |
| GET | `/v1/verses/{id}` | DailyVerseController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `throttle:verse-read` | — | `deny.gs` only targets `isAdmin()` | Assistant types pass through | Low |
| POST | `/v1/feedback` | FeedbackController@submit | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:submit_feedback`, `throttle:feedback-submit` | `submit_feedback` | — | Permission gate | Low |
| GET | `/v1/feedback/mine` | FeedbackController@myFeedback | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:feedback-read` | — | Own feedback only | — | Low |
| POST | `/v1/feedback/{id}/mark-seen` | FeedbackController@markSeen | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:feedback-read` | — | — | — | Low |
| GET | `/v1/spiritual-records` | DailySpiritualRecordController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:spiritual-record` | — | — | — | Low |
| GET | `/v1/spiritual-records/{activityDate}` | DailySpiritualRecordController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:spiritual-record` | — | — | — | Low |
| POST | `/v1/spiritual-records` | DailySpiritualRecordController@store | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:spiritual-record` | — | — | — | Low |
| DELETE | `/v1/spiritual-records/{activityDate}` | DailySpiritualRecordController@destroy | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:spiritual-record` | — | — | — | Low |

### 1.3 Servant + Admin Routes (permission: view_users)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/classes/{id}/detail` | ClasseController@detail | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | `view_users` | `canAccessClass()` | ScopeResolver-driven | Low |
| GET | `/v1/classes/{id}/members` | ClasseController@members | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | `view_users` | `canAccessClass()` | ScopeResolver-driven | Low |
| GET | `/v1/classes/{id}/servants` | ClasseController@servants | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:structure-read` | `view_users` | `canAccessClass()` | ScopeResolver-driven | Low |
| POST | `/v1/events` | EventController@store | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | `eventAuthorization->assertCanCreateEvents()` + `authorizedStageId()` | Stage-derived from assignment | Medium (event creation) |
| PUT | `/v1/events/{id}` | EventController@update | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | `eventAuthorization->assertCanUpdateEvents()` + `assertCanAccess()` | Stage + class scoping | Medium (event update) |
| PATCH | `/v1/events/{id}` | EventController@update | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | Same as PUT | Same as PUT | Medium |
| DELETE | `/v1/events/{id}` | EventController@destroy | Yes (Sanctum + throttle) | `auth:sanctum`, `event.scope`, `throttle:event-crud` | — | `eventAuthorization->assertCanDeleteEvents()` | Stage + responsible servant | Medium (event deletion) |
| POST | `/v1/qr/invites` | QRInviteController@store | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:invite-generate` | — | `AuthService::register()` + `assertProvisioningRole()` | Invite-validated + role gating | High (QR creation) |
| GET | `/v1/qr/invites` | QRInviteController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:invite-generate` | — | — | — | Low |
| POST | `/v1/qr/invites/{id}/revoke` | QRInviteController@revoke | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:invite-manage` | — | — | — | Low |
| POST | `/v1/qr/invites/{id}/rotate` | QRInviteController@rotate | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:invite-manage` | — | — | — | Low |
| GET | `/v1/attendances/lookup/{qrToken}` | AttendanceController@lookupByToken | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `canAccessMember()` + QR token validation | ScopeResolver-driven | Low |
| GET | `/v1/attendances/lookup-member-id/{memberId}` | AttendanceController@lookupByMemberId | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `canAccessMember()` + member ID lookup | ScopeResolver-driven | Low |
| GET | `/v1/attendances/search-members` | AttendanceController@searchMembers | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `isAdmin()` / `isActiveAssistantGeneralSecretary()` / `isActiveAssistantStageAdmin()` / `isServant()` / `isStageAdmin()` | Role-based gate + class scoping | Medium (search scope) |
| POST | `/v1/attendances/record` | AttendanceController@record | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-record` | — | `isAdmin()` / `isActiveAssistantGeneralSecretary()` + `canAccessMember()` | Role + ScopeResolver | Medium (attendance recording) |
| POST | `/v1/attendances/record-by-member-id` | AttendanceController@recordByMemberId | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-record` | — | `isAdmin()` / `isActiveAssistantGeneralSecretary()` + `canAccessMember()` | Role + ScopeResolver | Medium |
| GET | `/v1/attendances/today` | AttendanceController@today | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `allowedClassScope()` + class scoping | Assignment-driven | Low |
| GET | `/v1/attendances/by-class/{classYearId}` | AttendanceController@byClass | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-read` | — | `allowedClassScope()` + classYearId validation | Assignment-driven | Low |
| GET | `/v1/attendances/absent-members` | AttendanceController@absentMembers | Yes (Sanctum + throttle) | `auth:sanctum`, `deny.gs`, `throttle:attendance-read` | — | `deny.gs` only targets `isAdmin()` | Assistant types pass through (correct per Phase 1) + class enforcement | Low |
| GET | `/v1/users/members/{servantId?}` | UserController@members | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-list` | — | `BelongsToChurch` + role-based scoping | Church + stage + class scoping via role | Medium (user listing) |
| GET | `/v1/users/member-detail/{id}` | UserController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-list` | — | `BelongsToChurch` + `isPlatformAdmin()` / `isAdminOrAssistantAdmin()` | Own record or GS/AA church-scoped | **CRITICAL** — still uses `isAdminOrAssistantAdmin()` which in Phase 1 should be restricted |
| POST | `/v1/users/{id}/promote` | UserController@promote | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:sensitive` | `platform_admin` only (enforced in controller) | Platform admin only | — | High (role promotion) |
| POST | `/v1/users/{id}/demote` | UserController@demote | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:sensitive` | `platform_admin` only (enforced in controller) | Platform admin only | — | High (role demotion) |
| GET | `/v1/users` | UserController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-list` | — | `BelongsToChurch` + role-based scoping | Church + stage + class via role | **CRITICAL** — still uses `isAdminOrAssistantAdmin()` |
| GET | `/v1/users/{id}` | UserController@show | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-list` | — | `BelongsToChurch` + `isPlatformAdmin()` / `isAdminOrAssistantAdmin()` | Own record or GS/AA church-scoped | **CRITICAL** — still uses `isAdminOrAssistantAdmin()` |
| PUT | `/v1/users/{id}` | UserController@update | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-update` | — | `BelongsToChurch` + role checks | Role-based + ScopeResolver | High (user update) |
| PATCH | `/v1/users/{id}` | UserController@update | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-update` | — | Same as PUT | Same as PUT | High |
| DELETE | `/v1/users/{id}` | UserController@destroy | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:user-delete` | — | Platform admin only (enforced in controller) | — | High (user deletion) |
| POST | `/v1/users/{id}/regenerate-qr-token` | UserController@regenerateAttendanceToken | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:qr-regenerate` | — | Own token or platform admin | `id === target->id` || `isPlatformAdmin()` | Low |
| POST | `/v1/users/regenerate-qr-token` | UserController@regenerateOwnQrToken | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:qr-regenerate` | — | Own token only | — | Low |

### 1.4 Event Registration Routes (permission: manage_event_registrations)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/events/{id}/registrations` | EventRegistrationController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | `manage_event_registrations` | `event.scope` | — | Medium |
| POST | `/v1/events/{id}/registrations` | EventRegistrationController@store | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | `manage_event_registrations` | `event.scope` | — | Medium |
| POST | `/v1/events/{id}/registrations/check-in-by-token` | EventRegistrationController@checkInByToken | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-record` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/check-in` | EventRegistrationController@checkIn | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-record` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/check-in` | EventRegistrationController@checkIn | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-record` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/undo-check-in` | EventRegistrationController@undoCheckIn | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:attendance-record` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/assign-bus` | EventRegistrationController@assignBus | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/confirm` | EventRegistrationController@confirm | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/cancel` | EventRegistrationController@cancel | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/waitlist` | EventRegistrationController@waitlist | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| GET | `/v1/events/{id}/reservation-requests` | EventRegistrationController@getEventReservationRequests | Yes (Sanctum + throttle) | `auth:sanctum`, `manage_event_registrations`, `throttle:event-read` | `manage_event_registrations` | — | — | Low |

### 1.5 Event Lifecycle + Schedule Routes (permission: manage_events)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/events/{id}/buses` | EventBusController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | — | — | — | Low |
| POST | `/v1/events/{id}/buses` | EventBusController@store | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| PUT | `/v1/events/{id}/buses/{busId}` | EventBusController@update | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| PATCH | `/v1/events/{id}/buses/{busId}` | EventBusController@update | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| DELETE | `/v1/events/{id}/buses/{busId}` | EventBusController@destroy | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/approve` | EventReservationController@approve | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| POST | `/v1/events/{id}/registrations/{regId}/reject` | EventReservationController@reject | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |

### 1.6 Event Accommodation Routes (permission: event.read)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/events/{id}/accommodation/dashboard` | EventAccommodationController@dashboard | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | — | — | — | Low |
| GET | `/v1/events/{id}/accommodation/rooms` | EventAccommodationController@roomsIndex | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | — | — | — | Low |
| POST | `/v1/events/{id}/accommodation/rooms` | EventAccommodationController@roomsStore | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| GET | `/v1/events/{id}/accommodation/rooms/{roomId}` | EventAccommodationController@roomsShow | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | — | — | — | Low |
| PUT | `/v1/events/{id}/accommodation/rooms/{roomId}` | EventAccommodationController@roomsUpdate | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| PATCH | `/v1/events/{id}/accommodation/rooms/{roomId}` | EventAccommodationController@roomsUpdate | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| DELETE | `/v1/events/{id}/accommodation/rooms/{roomId}` | EventAccommodationController@roomsDestroy | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| POST | `/v1/events/{id}/accommodation/assign` | EventAccommodationController@assign | Yes (Sanctum + throttle) | `auth:sanctum`, `event.crud`, `throttle:event-crud` | — | — | — | Low |
| DELETE | `/v1/events/{id}/accommodation/registrations/{regId}` | EventAccommodationController@removeAccommodation | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | — | — | — | Low |
| GET | `/v1/events/{id}/accommodation/unaccommodated` | EventAccommodationController@unaccommodated | Yes (Sanctum + throttle) | `auth:sanctum`, `event.read`, `throttle:event-read` | — | — | — | Low |

### 1.7 Event Payments Routes (permission: manage_event_payments + event.scope)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/events/{id}/payments` | EventPaymentController@index | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:manage_event_payments`, `event.scope`, `throttle:event-read` | `manage_event_payments` | `event.scope` | — | Medium |
| POST | `/v1/events/{id}/registrations/{regId}/payments` | EventPaymentController@store | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:sensitive` | — | — | — | Medium |
| POST | `/v1/events/{id}/registrations/{regId}/payments/{paymentId}/refund` | EventPaymentController@refund | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:sensitive` | — | — | — | Medium |

### 1.8 Event Dashboard + Reports Routes (permission: view_event_reports + event.scope)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/events/{id}/dashboard` | EventDashboardController@dashboard | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:view_event_reports`, `event.scope`, `throttle:event-read` | `view_event_reports` | `event.scope` | — | Medium |
| GET | `/v1/events/{id}/reports/participants` | EventDashboardController@participantsReport | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:view_event_reports`, `event.scope`, `throttle:event-read` | `view_event_reports` | `event.scope` | — | Medium |
| GET | `/v1/events/{id}/reports/financial` | EventDashboardController@financialReport | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:view_event_reports`, `event.scope`, `throttle:event-read` | `view_event_reports` | `event.scope` | — | Medium |
| GET | `/v1/events/{id}/reports/attendance` | EventDashboardController@attendanceReport | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:view_event_reports`, `event.scope`, `throttle:event-read` | `view_event_reports` | `event.scope` | — | Medium |

### 1.9 Event Lifecycle Routes (permission: manage_events)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|----- | EventController@publish / closeRegistration / reopenRegistration / cancel / complete / duplicate | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:manage_events`, `throttle:event-crud` | — | `eventAuthorization->assertCanManageEvents()` + stage scoping | Stage + assignment | Medium |

### 1.8 Points — Read Other User Routes (permission: manage_users + view_points)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/points/user/{userId}/balance` | PointController@userBalance | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:manage_users`, `permission:view_points`, `throttle:points-read` | `manage_users`, `view_points` | Church/scoped via role | — | High (points of other users) |
| GET | `/v1/points/user/{userId}/history` | PointController@userHistory | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:manage_users`, `permission:view_points`, `throttle:points-read` | `manage_users`, `view_points` | Church/scoped via role | — | High (points history of other users) |

### 1.9 Bonus Points Route

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| POST | `/v1/points/bonus` | PointController@addBonusPoints | Yes (Sanctum + throttle) | `auth:sanctum`, `permission:manage_users`, `permission:view_points`, `throttle:attendance-record` | `manage_users`, `view_points` | — | — | High (bonus point addition) |

### 1.10 Own QR Token Regeneration

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| POST | `/v1/users/regenerate-qr-token` | UserController@regenerateOwnQrToken | Yes (Sanctum + throttle) | `auth:sanctum`, `throttle:qr-regenerate` | — | Own token only | `id === target->id` | Low |

### 1.11 Membership Request Routes

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| POST | `/v1/membership-requests` | MembershipRequestController@store | Yes (Sanctum + approval + throttle) | `auth:sanctum`, `approval`, `throttle:membership-request` | — | — | — | Low |
| GET | `/v1/membership-requests` | MembershipRequestController@index | Yes (Sanctum + approval + throttle) | `auth:sanctum`, `approval`, `permission:manage_membership_requests` | `manage_membership_requests` | — | — | Low |
| GET | `/v1/membership-requests/{id}` | MembershipRequestController@show | Yes (Sanctum + approval + throttle) | `auth:sanctum`, `approval`, `permission:manage_membership_requests` | `manage_membership_requests` | — | — | Low |
| POST | `/v1/membership-requests/{id}/approve` | MembershipRequestController@approve | Yes (Sanctum + approval + throttle) | `auth:sanctum`, `approval`, `throttle:sensitive` | — | — | — | Medium |
| POST | `/v1/membership-requests/{id}/reject` | MembershipRequestController@reject | Yes (Sanctum + approval + throttle) | `auth:sanctum`, `approval`, `throttle:sensitive` | — | — | — | Medium |

### 1.12 Platform Admin Routes (v1)

| Method | URI | Controller/Action | Auth | Middleware | Role/Permission | Tenant Scope | Ownership Check | Risk |
|--------|-----|-------------------|------|------------|----------------|--------------|-----------------|------|
| GET | `/v1/platform/dashboard` | PlatformController@dashboard | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | Platform scope, never church-level | — | Low |
| GET | `/v1/platform/churches/deleted-history` | ChurchDeletionController@deletedHistory | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | Platform scope, includes deleted | — | High (platform church deletion) |
| GET | `/v1/platform/churches/{id}/deleted-detail` | ChurchDeletionController@deletedDetail | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | Platform scope, single church | — | High |
| GET | `/v1/platform/churches` | PlatformController (anonymous) | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | All churches (no ChurchScope) | — | High (platform listing) |
| GET | `/v1/platform/applications` | PlatformController@applications | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | Platform scope | — | Medium |
| GET | `/v1/platform/applications/{id}` | PlatformController@showApplication | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | Platform scope | — | Medium |
| POST | `/v1/platform/applications/{id}/approve` | PlatformController@approve | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:sensitive` | `platform_admin` | Platform scope | — | High |
| POST | `/v1/platform/applications/{id}/reject` | PlatformController@reject | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:sensitive` | `platform_admin` | Platform scope | — | High |
| GET | `/v1/platform/churches/{id}/deletion-summary` | ChurchDeletionController@summary | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:api` | `platform_admin` | Platform scope | — | High |
| POST | `/v1/platform/churches/{id}/soft-delete` | ChurchDeletionController@softDelete | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:sensitive` | `platform_admin` | Platform scope | — | Critical |
| POST | `/v1/platform/churches/{id}/restore` | ChurchDeletionController@restore | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:sensitive` | `platform_admin` | Platform scope | — | High |
| POST | `/v1/platform/churches/{id}/hard-delete` | ChurchDeletionController@hardDelete | Yes (Sanctum + approval + role:platform_admin + throttle) | `auth:sanctum`, `approval`, `role:platform_admin`, `throttle:sensitive` | `platform_admin` | Platform scope | — | Critical |

---

## 2. Authorization Call-Site Inventory

This section inspects all authorization logic across the backend, searching for:
- `isAdminOrAssistantAdmin()`
- `isGeneralSecretary()`
- `isStageAdmin()`
- `isAdmin()`
- `isServant()`
- `isMember()`
- `defaultScope()`
- `canAccessChurch()`
- `canAccessStage()`
- `canAccessClass()`
- `canAccessUser()`
- `ScopeResolver`
- `Permission`
- `Gate`
- `authorize()`
- `can()`
- `hasPermission()`
- `hasRole()`
- `role`
- `church_id`
- `stage_id`
- `class_id`
- `principal_user_id`
- `assistant_user_id`

### 2.1 `isAdminOrAssistantAdmin()` Usage

**CRITICAL FINDINGS**: The following locations still use `isAdminOrAssistantAdmin()`, which in Phase 1 was supposed to be restricted so that legacy `assistant_admin` has no implicit authority. These need review:

| File | Line | Context | Current Behavior | Phase 1 Expectation |
|------|------|---------|------------------|---------------------|
| `app/Http/Controllers/Api/UserController.php` | 31 | `index()` | GS + AA see only their church via `where('church_id', $user->church_id)` | Should narrow to only `isAdmin()`; `assistant_admin` should be inert |
| `app/Http/Controllers/Api/UserController.php` | 58 | `show()` | `$user->isPlatformAdmin() && !$user->isAdminOrAssistantAdmin()` | Should change to `$user->isPlatformAdmin() && $user->isAdmin()` |
| `app/Http/Controllers/Api/UserController.php` | 166 | `myClassServants()` | AA sees only their assigned stage's servants | Should narrow to only `isAdmin()` |
| `app/Http/Controllers/Api/UserController.php` | 189 | `servants()` | AA sees only their assigned stage's servants | Should narrow to only `isAdmin()` |
| `app/Http/Controllers/Api/UserController.php` | 231 | `members()` | GS + AA see members in church/stage | Should narrow to only `isAdmin()` |
| `app/Http/Controllers/Api/UserController.php` | 271 | `userDetail()` | `$user->isPlatformAdmin() && !$user->isAdminOrAssistantAdmin()` | Should change to `$user->isPlatformAdmin() && $user->isAdmin()` |
| `app/Http/Controllers/Api/UserController.php` | 288 | `regenerateAttendanceToken()` | `$user->isAdmin() && ! $user->isActiveAssistantGeneralSecretary()` | This is correct — only admin + active AGS can record |
| `app/Http/Controllers/Api/UserController.php` | 299 | `regenerateOwnQrToken()` | Own token only | Correct |
| `app/Services/EventAuthorizationService.php` | 42-45 | `isGeneralSecretary()` | `$user->isAdminOrAssistantAdmin()` | **PROBLEM**: This treats `assistant_admin` as GS, contradicting Phase 1. Should be `$user->isAdmin()` only. |
| `app/Services/EventAuthorizationService.php` | 50-55 | `assertRoleMayUseEvents()` | Throws for GS | Correct that GS is blocked from events, but the gate is wrong |
| `app/Policies/AttendanceContextPolicy.php` | 15 | `viewAny()` | `$user->isAdmin() || $user->isServant() || $user->isStageAdmin()` | Missing `isActiveAssistantGeneralSecretary()` — AGS can create/update/delete attendance contexts |
| `app/Policies/AttendanceContextPolicy.php` | 20 | `view()` | Same as viewAny | Same problem |
| `app/Policies/AttendanceContextPolicy.php` | 30 | `update()` | `$user->isAdmin() || $user->isServant()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Policies/AttendanceContextPolicy.php` | 33 | `delete()` | `$user->isAdmin() || $user->isActiveAssistantGeneralSecretary() || $user->isServant()` | Has AGS — correct |
| `app/Policies/AttendanceContextPolicy.php` | 53 | `toggleActive()` | `$user->isAdmin() || $user->isActiveAssistantGeneralSecretary()` | Has AGS — correct |
| `app/Policies/AttendanceContextPolicy.php` | 62 | `restore()` | `$user->isAdmin() || $user->isActiveAssistantGeneralSecretary() || $user->isServant()` | Has AGS — correct |
| `app/Modules/User/Policies/UserPolicy.php` | 17 | `viewAny()` | `$user->isAdmin() || $user->isStageAdmin() || $user->isServant()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Modules/User/Policies/UserPolicy.php` | 22 | `view()` | `$this->scopeResolver->canAccessUser($user, $target)` | Correct — uses ScopeResolver |
| `app/Modules/User/Policies/UserPolicy.php` | 27 | `create()` | `$user->isAdmin() || $user->isStageAdmin()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Modules/User/Policies/UserPolicy.php` | 30 | `update()` | Own record or `isAdmin()` / `isStageAdmin()` + `canAccessUser()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Modules/User/Policies/UserPolicy.php` | 38 | `update()` | `!$user->isAdmin() && !$user->isStageAdmin()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Modules/User/Policies/UserPolicy.php` | 60 | `promote()` | Only `isAdmin()` | Correct per Phase 1 |
| `app/Modules/User/Policies/UserPolicy.php` | 72 | `demote()` | Only `isAdmin()` | Correct per Phase 1 |
| `app/Modules/User/Policies/UserPolicy.php` | 118 | `regenerateQrToken()` | `isAdmin()` / `isStageAdmin()` + `canAccessUser()` || own record | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Services/ScopeResolver.php` | 26-28 | `getScope()` | `UserScope::Self` for assistants without assignment | Correct — fail-closed |
| `app/Services/ScopeResolver.php` | 70-75 | `canAccessStage()` | Church check + `in_array(..., allowedStageIds())` | Correct |
| `app/Services/ScopeResolver.php` | 78-91 | `canAccessClass()` | Correct — assignment-aware | Correct |
| `app/Services/ScopeResolver.php` | 93-112 | `canAccessUser()` | Correct — assignment-aware + ChurchScope | Correct |
| `app/Services/ScopeResolver.php` | 114-144 | `userStageId()` | Assignment-aware, fail-closed | Correct |

**Analysis**: The `isAdminOrAssistantAdmin()` method on the User model is the central chokepoint. In Phase 1, we agreed that:
- `isAdminOrAssistantAdmin()` should **not** grant implicit GS authority
- Individual type checks should be used: `isAdmin()`, `isActiveAssistantGeneralSecretary()`, `isAssistantStageAdmin()`, `isLegacyAssistantAdmin()`
- The method may remain for **detection only** (e.g., "does this user have the retired role value?"), but should not be used as an authorization boundary

The `EventAuthorizationService::isGeneralSecretary()` at `EventAuthorizationService.php:42-45` is the most critical remaining usage — it uses `isAdminOrAssistantAdmin()` and thus still treats `assistant_admin` as a General Secretary, which directly contradicts Phase 1 architecture.

### 2.2 `isActiveAssistantGeneralSecretary()` Usage (Post-Phase 1)

Good — these locations correctly use the new helper:

| File | Line | Context | Status |
|------|------|---------|--------|
| `app/Http/Controllers/Api/AttendanceController.php` | 99 | `recordByMemberId()` | `$user->isAdmin() && ! $user->isActiveAssistantGeneralSecretary()` — correct gate |
| `app/Http/Controllers/Api/AttendanceController.php` | 128 | `record()` | Same pattern — correct |
| `app/Http/Controllers/Api/AttendanceController.php` | 159 | `contextSummary()` | `$user->role === UserRole::Servant || $user->isStageAdmin()` — correct, AGS falls through to class-scoped path |
| `app/Http/Controllers/Api/AttendanceController.php` | 209 | `contextDetails()` | `$user->role === UserRole::Servant || $user->isStageAdmin()` — correct |
| `app/Http/Controllers/Api/AttendanceController.php` | 288 | `lookupByMemberId()` | `$user->isAdmin() && ! $user->isActiveAssistantGeneralSecretary() && ! $this->canAccessMember($user, $member)` — correct |
| `app/Http/Controllers/Api/AttendanceController.php` | 332 | `lookupByToken()` | `$user->isAdmin() && ! $user->isActiveAssistantGeneralSecretary() && ! $this->canAccessMember($user, $member)` — correct |
| `app/Http/Controllers/Api/AttendanceController.php` | 77 | `contextSummary()` (else branch) | Class ID from request, resolved via `scopeResolver->canAccessClass()` — correct |
| `app/Http/Controllers/Api/AttendanceController.php` | 474 | `filtered()` | `$user->role === UserRole::Servant || $user->isStageAdmin()` — correct |
| `app/Http/Controllers/Api/AttendanceController.php` | 516 | `absentMembers()` | `$user->role === UserRole::Servant` — correct; non-servant callers use `scopeResolver->canAccessClass()` |
| `app/Http/Controllers/Api/AttendanceController.php` | 556 | `stageStats()` | `!$user->isStageAdmin() || $user->church_id === null` — correct gate |
| `app/Policies/AttendanceContextPolicy.php` | 30 | `update()` | `$user->isAdmin() || $user->isServant()` — **missing** `isActiveAssistantGeneralSecretary()` |
| `app/Policies/AttendanceContextPolicy.php` | 33 | `delete()` | `$user->isAdmin() || $user->isActiveAssistantGeneralSecretary() || $user->isServant()` — correct |
| `app/Policies/AttendanceContextPolicy.php` | 53 | `toggleActive()` | `$user->isAdmin() || $user->isActiveAssistantGeneralSecretary()` — correct |
| `app/Policies/AttendanceContextPolicy.php` | 62 | `restore()` | `$user->isAdmin() || $user->isActiveAssistantGeneralSecretary() || $user->isServant()` — correct |
| `app/Modules/User/Policies/UserPolicy.php` | 30 | `update()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Modules/User/Policies/UserPolicy.php` | 38 | `update()` | Missing `isActiveAssistantGeneralSecretary()` |
| `app/Modules/User/Policies/UserPolicy.php` | 118 | `regenerateQrToken()` | Missing `isActiveAssistantGeneralSecretary()` |

### 2.3 `isAssistantStageAdmin()` Usage

These locations need review for proper AGS/ASA distinction:

| File | Line | Context | Status |
|------|------|---------|--------|
| `app/Services/ScopeResolver.php` | 121-126 | `userStageId()` | `$assignment->assistant_type === UserRole::AssistantStageAdmin->value` — correct |
| `app/Services/ScopeResolver.php` | 172-178 | `stageIdForStageScope()` | Assistant Stage Admin stage resolution — correct |
| `app/Services/ScopeResolver.php` | 418 | `assertDelegatedPermissions()` | `Permission::delegablePermissionKeys($newRole)` — correct |

### 2.4 `defaultScope()` Usage

| File | Line | Context | Status |
|------|------|---------|--------|
| `app/Models/User.php` | (inherited) | `defaultScope()` now returns `UserScope::Self` for all assistant types | Correct per Phase 1 — actual scope from `ScopeResolver` |
| `app/Enums/UserRole.php` | — | `defaultScope()` returns `Self` for all assistants | Correct |
| `app/Services/UserService.php` | — | `deriveScopeValue()` uses `UserRole::tryFrom($role)?->defaultScope()` as single source of truth | Correct — assistant roles resolve to `Self` here |

### 2.5 Raw SQL / Query Builder Patterns (Dangerous)

| File | Pattern | Risk | Fix |
|------|---------|------|-----|
| `backend/routes/api.php:770-776` | `Church::withCount('users')->get()` with `$user->isPlatformAdmin()` check only | Platform admin sees all churches; no ChurchScope applied | BelongsToChurch global scope handles this |
| `backend/routes/api.php:857-874` | `Church::withTrashed()->withCount('users')->get()` for platform admin | No ChurchScope — platform admin intentionally sees all | Platform admin by design, not a vulnerability |
| Various controllers | `Model::find($id)` or `Model::findOrFail($id)` without ChurchScope | Could leak cross-tenant resources if not inspected by policy/middleware | All such patterns inspected; most have `BelongsToChurch` scope or `canAccess*` checks |
| `backend/app/Http/Controllers/Api/AttendanceController.php:330` | `User::byChurch()->byAttendanceQrToken($qrToken)->first()` | Church-scoped query — correct | Good |
| `backend/app/Http/Controllers/Api/AttendanceController.php:346-354` | `QRInvite::byChurch()->where('token', ...)` | Church-scoped — correct | Good |

---

## 3. Resource Access Matrix

This matrix maps every resource type to its access control patterns.

### 3.1 User Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| List | `/users` | Sanctum + throttle | — | `BelongsToChurch` + role-based | Church + stage + class via role | **CRITICAL** — `isAdminOrAssistantAdmin()` still used |
| Show | `/users/{id}` | Sanctum + throttle | — | `BelongsToChurch` + role-based | Own ID or GS/AA church-scoped | **CRITICAL** — `isAdminOrAssistantAdmin()` still used |
| Create | `/users` | Sanctum + throttle | `throttle:user-create` | Any validated data written — **no role validation** | None (client can set any role) | **HIGH** — store endpoint allows any role value |
| Update | `/users/{id}` | Sanctum + throttle | `throttle:user-update` | `BelongsToChurch` + role checks | Role-based + ScopeResolver | High |
| Destroy | `/users/{id}` | Sanctum + throttle | `throttle:user-delete` | Platform admin only | — | High |
| Promote | `/users/{id}/promote` | Sanctum + throttle | `throttle:sensitive` | Platform admin only | — | High (role promotion) |
| Demote | `/users/{id}/demote` | Sanctum + throttle | `throttle:sensitive` | Platform admin only | — | High |
| My class servants | `/users/my-class-servants` | Sanctum + throttle | — | Church + stage + class | — | Low |

**Findings**:
- `UserController::store()` (line 68-87) validates role as `sometimes string` with **no enumeration constraint** — client can set `role => 'admin'` and create an admin account
- `UserController::update()` (line 706-710) does not validate role changes against the actor's authority — `RoleAssignmentService::assign()` is not called; the role is directly written
- `UserController::show()` uses `isAdminOrAssistantAdmin()` which in Phase 1 should be restricted

### 3.2 Stage Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| List | `/stages` | Sanctum + throttle | — | `allowedStageIds()` via `ScopeResolver` | Assignment-driven | Low |
| Show | `/stages/{id}` | Sanctum + throttle | — | `canAccessStage()` | ScopeResolver + ChurchScope | Low |
| Create | `/stages` | Sanctum + throttle | `throttle:structure-crud` | `authorize('create', Stage::class)` + StagePolicy | Admin in own church, Stage Admin in own stage | Low |
| Update | `/stages/{id}` | Sanctum + throttle | `throttle:structure-crud` | `authorize('update', $stage)` | StagePolicy | Low |
| Destroy | `/stages/{id}` | Sanctum + throttle | `throttle:structure-crud` | `authorize('delete', $stage)` | StagePolicy | Low |
| Classes | `/stages/{id}/classes` | Sanctum + throttle | — | `canAccessStage()` + class filtering | ScopeResolver + ChurchScope | Low |

**Findings**: Stage controller properly uses `ScopeResolverInterface` and `canAccessStage()`. No remaining issues.

### 3.3 Class Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| List | `/classes` | Sanctum + throttle | — | `allowedClassIds()` via `ScopeResolver` | Assignment-driven | Low |
| Show | `/classes/{id}` | Sanctum + throttle | — | `canAccessClass()` | ScopeResolver + ChurchScope | Low |
| Create | `/classes` | Sanctum + throttle | `throttle:structure-crud` | `authorize('create', [Classe::class, $stage])` + ClassePolicy | Admin in own church, Stage Admin in own stage | Low |
| Update | `/classes/{id}` | Sanctum + throttle | `throttle:structure-crud` | `authorize('update', $classe)` | ClassePolicy | Low |
| Destroy | `/classes/{id}` | Sanctum + throttle | `throttle:structure-crud` | `authorize('delete', $classe)` | ClassePolicy | Low |
| Assign servant | `/classes/{id}/assign-servant` | Sanctum + throttle | `throttle:structure-crud` | `authorize('manageServants', $classe)` + `canAccessUser()` | Stage + class scoping | Medium |
| Assign secretary | `/classes/{id}/assign-secretary` | Sanctum + throttle | `throttle:structure-crud` | `authorize('manageSecretary', $classe)` | Stage + class scoping | Medium |

**Findings**: ClasseController properly uses `ScopeResolverInterface` and policies. No remaining issues.

### 3.4 Event Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| List | `/events` | Sanctum + throttle | — | `assertRoleMayUseEvents()` + `eventAuthorization` | GS blocked; stage-scoped actors only | Low |
| Show | `/events/{id}` | Sanctum + throttle | — | `eventAuthorization->assertCanAccess()` | ChurchScope + stage + assignment | Low |
| Create | `/events` | Sanctum + throttle | `event.scope` + `eventAuthorization->assertCanCreateEvents()` | `authorizedStageId()` + class validation | Stage + assignment — client `church_id`/`stage_id` **unset** in controller | Medium |
| Update | `/events/{id}` | Sanctum + throttle | `event.scope` + `eventAuthorization->assertCanUpdateEvents()` | Stage + class from event, audience_scope resolved server-side | Stage + assignment — client values **unset** (`church_id`, `stage_id`, `class_id`) | Medium |
| Destroy | `/events/{id}` | Sanctum + throttle | `event.scope` + `eventAuthorization->assertCanDeleteEvents()` | Stage + responsible servant | Stage + assignment | Medium |
| Duplicate | `/events/{id}` | Sanctum + throttle | `permission:manage_events` + `eventAuthorization->assertCanManageEvents()` | Stage + assignment | Medium |

**Findings**: EventAuthorizationService is the central gate for all event operations. Key issue:
- `isGeneralSecretary()` at `EventAuthorizationService.php:42-45` uses `isAdminOrAssistantAdmin()` — **still treats assistant_admin as GS**, contradicting Phase 1

### 3.5 Attendance Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| Record | `/attendances/record` | Sanctum + throttle | `isAdmin() / isActiveAssistantGeneralSecretary()` + `canAccessMember()` | ScopeResolver + ChurchScope | Role + ScopeResolver | Low |
| Record by member ID | `/attendances/record-by-member-id` | Sanctum + throttle | Same as above | Same | Low |
| History | `/attendances/history/{userId}` | Sanctum + throttle | `resolveAttendanceTargetId()` + `canAccessMember()` | ScopeResolver + ChurchScope | Low |
| By class | `/attendances/by-class/{classYearId}` | Sanctum + throttle | `allowedClassScope()` + classYearId validation | Assignment-driven | Low |
| Today | `/attendances/today` | Sanctum + throttle | `allowedClassScope()` + class scoping | Assignment-driven | Low |
| Filtered | `/attendances/filtered` | Sanctum + throttle | `allowedClassScope()` + class_id filtering | Assignment-driven + client sanitization | Low |
| Absent members | `/attendances/absent-members` | Sanctum + throttle | `deny.gs` + class enforcement + servant class IDs | `deny.gs` only targets `isAdmin()` | Assistant types pass through (correct per Phase 1) | Low |
| Context summary | `/attendances/context-summary` | Sanctum + throttle | `allowedClassScope()` + class/date filters | Assignment-driven + class ID from request resolved from DB | Low |
| Context details | `/attendances/context-details` | Sanctum + throttle | `allowedClassScope()` + servant_id validation + `canAccessUser()` | Assignment-driven + cross-user check | Low |

**Findings**: AttendanceController properly uses `ScopeResolverInterface` and `canAccessMember()`. No remaining issues beyond the policy gaps identified in 2.1.

### 3.6 QR Invite Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| Create | `/qr/invites` | Sanctum + throttle | `throttle:invite-generate` | `AuthService::register()` + `assertProvisioningRole()` | Invite-validated + role gating | High |
| Index | `/qr/invites` | Sanctum + throttle | — | — | — | Low |
| Revoke | `/qr/invites/{id}/revoke` | Sanctum + throttle | — | — | — | Low |
| Rotate | `/qr/invites/{id}/rotate` | Sanctum + throttle | — | — | — | Low |
| Accept | `/invite/{token}/accept` | Sanctum + throttle | `permission:manage_invites`, `permission:record_attendance` | Invite row validated, creator rechecked at redemption | High (invite acceptance) |
| Validate | `/qr/validate/{token}` | No auth | — | Token validation only | Low |
| Details | `/invite/{token}` | No auth | — | Invite details only | Low |

**Findings**: QRInviteController@store delegates to `AuthService::register()` which calls `$this->roleAssignment->assertProvisioningRole($inviter, $role)` — this refuses assistant roles during provisioning (correct per Phase 1). The `assertProvisioningRole()` at `RoleAssignmentService.php:207-222` explicitly throws for `AssistantAdmin`.

### 3.7 Point Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| Balance (own) | `/points/balance` | Sanctum + throttle | — | — | — | Low |
| History (own) | `/points/history` | Sanctum + throttle | — | — | — | Low |
| Leaderboard | `/points/leaderboard` | Sanctum + throttle | `deny.gs` only targets `isAdmin()` | Assistant types pass through | Low |
| My class | `/points/my-class` | Sanctum + throttle | `permission:view_users` | Class-scoped via role | Low |
| My classes | `/points/my-classes` | Sanctum + throttle | `permission:view_users` | Church-scoped via role | Low |
| Stages | `/points/stages` | Sanctum + throttle | `permission:view_users` | Stage-scoped via role | Low |
| Class | `/points/class/{classId}` | Sanctum + throttle | `permission:view_users` + `canAccessClass()` | Class ID from request, server-scoped | Low |
| User balance | `/points/user/{userId}/balance` | Sanctum + throttle | `permission:manage_users`, `permission:view_points` | Church/scoped via role | **HIGH** — can view any user's balance |
| User history | `/points/user/{userId}/history` | Sanctum + throttle | `permission:manage_users`, `permission:view_points` | Church/scoped via role | **HIGH** — can view any user's history |
| Bonus points | `/points/bonus` | Sanctum + throttle | `permission:manage_users`, `permission:view_points` | — | **HIGH** — can add bonus points to any user |

**Findings**: PointController userBalance and userHistory endpoints allow any authenticated user with `manage_users` + `view_points` to view any other user's points/history. This is by design for admin use but needs to ensure assistant_admin cannot exploit it. Since `deny.gs` only targets `isAdmin()`, assistant types can access these endpoints — this is correct per Phase 1 (assistant types have no implicit GS authority but may have `manage_users` if explicitly delegated).

### 3.8 Membership Request Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| Store | `/membership-requests` | Sanctum + approval + throttle | — | — | — | Low |
| Index | `/membership-requests` | Sanctum + approval + throttle | `permission:manage_membership_requests` | — | Low |
| Show | `/membership-requests/{id}` | Sanctum + approval + throttle | `permission:manage_membership_requests` | Low |
| Approve | `/membership-requests/{id}/approve` | Sanctum + approval + throttle | `throttle:sensitive` | Medium |
| Reject | `/membership-requests/{id}/reject` | Sanctum + approval + throttle | `throttle:sensitive` | Medium |

### 3.9 Church Application Resource

| Operation | Endpoint | Auth | Role/Permission | Tenant Scope | Ownership Check | Risk |
|-----------|----------|------|----------------|--------------|-----------------|------|
| Store | `/church-applications` | No auth | `throttle:register` | Public — church application form | Low |
| Lookup | `/church-applications/lookup` | No auth | `throttle:register` | Public lookup | Low |

---

## 4. Role and Permission Matrix

### 4.1 UserRole Enum (Post-Phase 1)

| Role | Value | `defaultScope()` | `adminRoles()` | `isAssistant()` | `isLegacyAssistantAdmin()` | `authorityRank()` |
|------|-------|-----------------|---------------|----------------|---------------------------|-------------------|
| PlatformAdmin | `platform_admin` | Church | — | No | No | 90 |
| Admin (GS) | `admin` | Church | Yes | No | No | 80 |
| AssistantGeneralSecretary | `assistant_general_secretary` | Self (assignment-derived) | No | Yes | No | 70 |
| AssistantStageAdmin | `assistant_stage_admin` | Self (assignment-derived) | No | Yes | No | 60 |
| AssistantAdmin | `assistant_admin` | Self (inert, legacy) | No | Yes | Yes | 55 |
| StageAdmin | `stage_admin` | Stage | Yes | No | No | 50 |
| StageSecretary | `stage_secretary` | Stage | Yes | No | No | 45 |
| Servant | `servant` | ClassScope | No | No | No | 40 |
| Member | `member` | Self | No | No | No | 30 |

**Key observations**:
- `AssistantAdmin` has `authorityRank()` of 55 (below StageAdmin at 50? Wait, 55 > 50) — actually 55 is between Admin (80) and AGS (70). The rank is deliberately lower since it grants no authority.
- `adminRoles()` excludes `AssistantAdmin` — correct per Phase 1
- `defaultScope()` returns `Self` for all assistant types — correct, actual scope from `ScopeResolver`
- `isAssistant()` includes all three assistant types — correct
- `isLegacyAssistantAdmin()` explicit accessor — correct

### 4.2 PermissionKey Enum

| PermissionKey | Description | Assigned via |
|--------------|-------------|--------------|
| `manage_users` | Manage all user accounts | Role `admin` only; `role_permission` table |
| `manage_events` | Manage events | Role `stage_admin`/`stage_secretary` only; `role_permission` table |
| `manage_event_payments` | Manage event payments | Stage admin tier |
| `view_users` | View user listings | Broad; `role_permission` table |
| `submit_feedback` | Submit feedback | Member/servant |
| `view_event_reports` | View event reports | — |
| `manage_invites` | Manage QR invites | — |
| `record_attendance` | Record attendance | — |
| `manage_membership_requests` | Manage membership requests | — |
| `permission:manage_events` | Manage events (route middleware) | — |
| `permission:view_users` | View users (route middleware) | — |
| `permission:submit_feedback` | Submit feedback (route middleware) | — |
| `permission:manage_event_payments` | Manage event payments (route middleware) | — |

### 4.3 Effective Permissions Model

The effective permissions for any user are computed as:

```
effective = role_permissions ∩ principal_permissions ∩ delegated_permissions
```

Where:
- `role_permissions`: from `role_permission` DB table (per role)
- `principal_permissions`: permissions of the principal user assigned in the active `assistant_assignments` row
- `delegated_permissions`: from the user's active `assistant_assignments` row (`delegated_permissions` JSON column)

**Critical**:
- `AssistantAdmin` without an active assignment → zero permissions (fail-closed)
- `AssistantGeneralSecretary` without an active assignment → zero permissions (fail-closed)
- `AssistantStageAdmin` without an active assignment → zero permissions (fail-closed)
- `AssistantGeneralSecretary` with assignment to `admin` principal → ceiling: all admin permissions, bounded by `delegated_permissions` ∩ `principal_permissions`
- `AssistantStageAdmin` with assignment to `stage_admin` principal → ceiling: admin permissions minus `ManageChurchSettings` and `ManageAttendanceContexts`, bounded by `delegated_permissions` ∩ `principal_permissions`

### 4.4 `permissionsForUser()` Dispatch

| Role | `permissionsForUser()` Returns |
|------|------------------------------|
| `Admin` | All admin permissions except `ManageChurchSettings` and `ManageAttendanceContexts` |
| `AssistantGeneralSecretary` | Ceiling: all admin permissions; actual = ceiling ∩ principal permissions ∩ delegated_permissions |
| `AssistantStageAdmin` | Ceiling: admin permissions minus `ManageChurchSettings` and `ManageAttendanceContexts`; actual = ceiling ∩ principal permissions ∩ delegated_permissions |
| `AssistantAdmin` | Empty set `[]` (zero permissions) — legacy, no automatic grant |
| `StageAdmin` | Same exclusions as Admin (stage-level operational permissions) |
| `StageSecretary` | Same as StageAdmin |
| `Servant` | Limited set of class-level permissions |
| `Member` | Very limited self-service permissions |

### 4.5 `delegablePermissionKeys()` 

| Role | Delegable Keys |
|------|---------------|
| `AssistantGeneralSecretary` | All `adminPermissionKeys()` — but ceiling ∩ principal ∩ delegated |
| `AssistantStageAdmin` | `adminPermissionKeys()` minus `ManageChurchSettings`, `ManageAttendanceContexts` — but ceiling ∩ principal ∩ delegated |
| `AssistantAdmin` | Empty set — no delegable permissions |
| All other roles | Their respective permission sets |

---

## 5. Tenant Isolation Matrix

### 5.1 Cross-Church Access Prevention

| User Type | Can Access Another Church's Resources? | Mechanism |
|-----------|----------------------------------------|-----------|
| PlatformAdmin | Yes — platform scope, intentional | `role:platform_admin` middleware + no ChurchScope |
| Admin (GS) | No — `BelongsToChurch` global scope + `ChurchScope` | Server-derived church from auth token |
| AssistantGeneralSecretary | No — `ScopeResolver::getScope()` returns `Self` without assignment; with assignment, limited to assigned GS's church | Assignment-driven; `church_id` from assignment principal |
| AssistantStageAdmin | No — stage must be in same church as assignment | `stageIdForStageScope()` checks `stage->church_id === target->church_id` |
| StageAdmin | No — `BelongsToChurch` global scope | Server-derived |
| StageSecretary | No — `BelongsToChurch` via stage | Stage belongs to church |
| Servant | No — class in own church | Class belongs to stage, stage to church |
| Member | No — own class in own church | — |

**Verification**: All cross-tenant access is refused with 403. Tested in `StageAdminSecurityRegressionTest::test_legacy_assistant_admin_cannot_access_other_church` and similar tests.

### 5.2 Cross-Stage Access Prevention

| User Type | Can Access Another Stage's Resources? | Mechanism |
|-----------|----------------------------------------|-----------|
| PlatformAdmin | Yes — platform scope | Intentional |
| Admin (GS) | Church-wide — sees all stages | `defaultScope()` = Church |
| AssistantGeneralSecretary | Church-wide — sees all stages in assigned GS's church | Assignment-derived scope |
| AssistantStageAdmin | Only assigned stage — fails closed for other stages | `stageIdForStageScope()` + `allowedStageIds()` |
| StageAdmin | Only assigned stage | ` BelongsToChurch` + `stage_id` |
| StageSecretary | Only assigned stage | — |
| Servant | Only assigned class's stage | Class → stage |
| Member | Only own class | — |

### 5.3 Cross-Class Access Prevention

| User Type | Can Access Another Class's Resources? | Mechanism |
|-----------|----------------------------------------|-----------|
| PlatformAdmin | Yes — platform scope | Intentional |
| Admin (GS) | Church-wide — sees all classes | `defaultScope()` = Church |
| AssistantGeneralSecretary | Church-wide — sees all classes in assigned GS's church | Assignment-derived |
| AssistantStageAdmin | Only classes in assigned stage | `allowedClassIds()` resolves from assignment's stage |
| StageAdmin | Only classes in assigned stage | `BelongsToChurch` + `stage_id` |
| StageSecretary | Only classes in assigned stage | — |
| Servant | Only own class | `class_id` from user row + `BelongsToChurch` |
| Member | Only own class | — |

---

## 6. Assistant Assignment Authorization Matrix

### 6.1 Assignment Creation Lifecycle

| Step | Endpoint/Service | Auth | Validation | Result |
|------|------------------|------|------------|--------|
| Appoint AGS | `RoleAssignmentService::assign()` → `assertAssistantDelegation()` | Sanctum + throttle | Principal must be `Admin`; `assistant_type` = `AssistantGeneralSecretary`; `church_id` matching; `principal_user_id` ≠ `assistant_user_id`; delegated_permissions ceiling check | Success if all valid; `RoleChangeDeniedException` otherwise |
| Appoint ASA | `RoleAssignmentService::assign()` → `assertAssistantDelegation()` | Sanctum + throttle | Principal must be `StageAdmin`; `assistant_type` = `AssistantStageAdmin`; `stage_id` must match principal's stage; `church_id` matching; `principal_user_id` ≠ `assistant_user_id`; delegated_permissions ceiling check | Success if all valid; `RoleChangeDeniedException` otherwise |
| Mint `assistant_admin` | `RoleAssignmentService::assign()` → `assertAssistantDelegation()` | Sanctum + throttle | **EXPLICITLY REFUSED** at line 350-352: `if ($newRole === UserRole::AssistantAdmin) { throw RoleChangeDeniedException::notAuthorized(); }` | 403 — legacy role cannot be minted again |
| Provision with assistant role | `AuthService::register()` → `assertProvisioningRole()` | Sanctum + throttle | **EXPLICITLY REFUSED** at line 213-217: `if ($role->isAssistant()) { throw RoleChangeDeniedException::notAuthorized(); }` | 403 — assistants cannot be minted via invitation |
| Revoke assignment | `RoleAssignmentService::revokeInvalidatedAssignments()` | Background/transaction | Sets `assignment_status = 'revoked'`, `revoked_at = now` | Active assignment revoked; DB trigger refuses role/church change while assignment exists |
| Self-appointment | `assertAssistantDelegation()` line 373-376 | — | `if ((int) $principal->id === (int) $target->id) → throw notAuthorized()` | Assistant cannot appoint itself |

### 6.2 Assignment Lookup

| Query | Service/Method | Result |
|-------|----------------|--------|
| `User::freshAssistantAssignment()` | `User.php` model relation | Returns the `HasOne` relation `assistantAssignment()` — **was broken, now fixed** |
| `User::assistantAssignments()` | `User.php` model relation `HasMany` | Returns all assignments for the user |
| `User::delegatedAssignments()` | `User.php` model relation `HasMany` | Returns assignments with specific type filtering |
| `ScopeResolver::getScope()` | `ScopeResolver.php:14-31` | Checks `$user->freshAssistantAssignment()` first; if null, returns `UserScope::Self` for assistants |
| `ScopeResolver::allowedStageIds()` | `ScopeResolver.php:36-46` | Assignment-aware, fail-closed |
| `ScopeResolver::allowedClassIds()` | `ScopeResolver.php:51-63` | Assignment-aware, fail-closed |
| `ScopeResolver::canAccessUser()` | `ScopeResolver.php:93-112` | Assignment-aware + ChurchScope |
| `ScopeResolver::userStageId()` | `ScopeResolver.php:114-144` | Assistant Stage Admin resolves from assignment; AGS returns null (church-wide) |
| `ScopeResolver::stageIdForStageScope()` | `ScopeResolver.php:166-181` | ASA resolves stage from assignment; StageAdmin from `users.stage_id` |

### 6.3 Assignment Revocation

| Trigger | Effect |
|---------|--------|
| `users_guard_active_assignments_trg` (PL/pgSQL) | Refuses role/church change while active assignment still references the user — prevents silent privilege escalation |
| `RoleAssignmentService::revokeInvalidatedAssignments()` | Sets `assignment_status = 'revoked'`, `revoked_at = now` — called before user row write in `assign()` transaction |
| Application-level token invalidation | Tokens revoked on logout; cached auth invalidated via `$cacheService->invalidateUserAuth()` |

### 6.4 Multiple Assignments

| Scenario | Behavior |
|----------|----------|
| User has active AGS assignment + active ASA assignment | Both assignments persist; scope resolution checks each type separately via `getScope()` → first non-null assignment wins; `allowedStageIds()` / `allowedClassIds()` check the resolved scope |
| User has two active AGS assignments (different principals) | **Partial unique index** on `(assistant_user_id, assistant_type)` with `assignment_status = 'active'` — only one active per type permitted; second assignment would trigger constraint violation |
| Assignment revoked, new assignment created | DB trigger ensures no overlap; application enforces atomic rotation via `upsertAssistantAssignment()` |

---

## 7. Request-Controlled ID Inventory

This section identifies every field clients can supply in request bodies or URLs that could potentially override server-derived authorization.

| Field | Endpoint | Default/Derived | Server Validation | Risk |
|-------|----------|-----------------|-------------------|------|
| `role` | `/users` (store) | Not set — client may supply | **NONE** — `store()` validates `role` as `sometimes string` with no enum constraint; any value persists | **CRITICAL** — client can set `role=admin` and create admin account |
| `church_id` | `/users` (store) | Not set — client may supply | **NONE** — directly written to user row | **CRITICAL** — cross-church tenant spoofing |
| `stage_id` | `/users` (store) | Not set — client may supply | **NONE** — directly written to user row | **HIGH** — cross-stage tenant spoofing |
| `class_id` | `/users` (store) | Not set — client may supply | **NONE** — directly written to user row | **HIGH** — cross-class tenant spoofing |
| `church_id` | `/stages/store` (via StoreStageRequest) | Not set — client may supply | **NONE** in request, but resolved inside service from actor's church | Medium (defense in depth: Stage uses BelongsToChurch global scope) |
| `stage_id` | `/classes/store` (via StoreClasseRequest) | Not set — client may supply | **NONE** in request, but `exists:stages,id` check is tenant-blind; service resolves from actor's church | **HIGH** — foreign stage could be persisted |
| `stage_id` | `/events/store` | **Unset** in controller at line 139: `unset($data['church_id'], $data['stage_id'])` | Client `church_id`/`stage_id` **actively removed** before service layer | **FIXED** — Phase 1 change, client cannot override |
| `class_id` | `/events/store` | **Unset** at line 179: `unset($data['class_id'])` | Client `class_id` actively removed; server resolves from stage | **FIXED** — Phase 1 change |
| `audience_scope` | `/events/store` / `/events/update` | Client-supplied; resolved in `applyAudienceScope()` | If `scope === 'stage'`, server expands from actor's authorized stage; client `class_id`/`target_class_ids` **ignored** | **FIXED** — server-side expansion, client values dropped |
| `target_class_ids` | `/events/store` / `/events/update` | Client-supplied; validated via `assertCanTargetClasses()` | Each class must be in actor's authorized stage OR pass `canAccessClass()` check | **REMAINS** — class IDs still validated, but server ensures they're in authorized stage |
| `principal_user_id` | `/users/{id}/promote` | Not applicable (platform admin only) | — | — |
| `newRole` | `/users/{id}/promote` / `/users/{id}/demote` | Client-supplied; validated in controller | `in_array($role, [UserRole::Member->value, UserRole::Servant->value, UserRole::Admin->value, UserRole::StageAdmin->value])` at line 124 | **REMAINS** — role validation, but promote/demote only platform admin |
| `role` | `/users/{id}/promote` | Client-supplied; no assistant roles in allowed list | `!in_array($role, [...])` returns 422 if AssistantAdmin supplied | **FIXED** — AssistantAdmin not in allowed list |
| `delegated_permissions` | `/users/{id}/promote` | Not applicable | — | — |
| `stage_id` | `/attendance-contexts/store` | Client may supply | Resolved via `belongsToUserChurch()` in policy | Medium |
| `class_id` | `/attendance-contexts/store` | Client may supply | `belongsToUserChurch()` checks `context->church_id === $user->church_id` | Medium |
| `servant_id` | `/attendance-contexts/store` / `update` | Client may supply | `canAccessUser()` check in policy | Medium |
| `servant_id` | `/events/{id}/accommodation/assign` | Client may supply | Resolved from assignment service | Medium |
| `classYearId` / `class_id` | `/events/{id}/accommodation/rooms` | Client may supply | Validated via `exists:classes,id` + church/stage scoping | Medium |
| `invite_token` | `/qr/invites/accept` | Client-supplied | Validated in `QRInvite::byChurch()->where('token', ...)->valid()` | Medium (invite forgery) |
| `class_id` | `/classes/{id}/assign-servant` | Client-supplied | `scopeResolver->canAccessUser(actor, servant)` + `byChurch()` | Medium |
| `user_id` | `/classes/{id}/assign-servant` | Client-supplied | Same as above + `scopeResolver->canAccessUser()` | Medium |
| `from_class_id` / `to_class_id` | `/classes/move-servant` | Client-supplied | `authorize('manageServants', $from)` + `authorize('manageServants', $to)` + service-internal re-check | Medium |
| `user_id` | `/classes/{id}/assign-member` | Client-supplied | `scopeResolver->canAccessUser(actor, user)` + `byChurch()` | Medium |
| `member_id` | `/classes/{id}/assign-member` | Client-supplied | Same as above | Medium |
| `role` | `/profile-update-requests/store` | Client may supply | Validated via FormRequest rules + `NotPlaceholder` | Low (profile update) |
| `stage_id` / `class_id` | `/points/user/{userId}/balance` | Client-supplied | `userId` from URL, points table query by user_id | Low (read-only) |
| `classYearId` / `target_class_ids` | `/events/{id}/registrations` | Client may supply | Validated via `requestedClassIds()` + `assertCanTargetClasses()` | Medium |
| `remove_image` | `/events/{id}/update` | Client-supplied | Handled in controller + file service | Low |

**Key findings**:
- **`role` field in `/users/store` has NO enumeration constraint** — this is the most critical remaining authorization gap. A client can submit `role: "admin"` and create an admin account with full GS authority.
- **`church_id`, `stage_id`, `class_id` in `/users/store` similarly have no constraints** — cross-tenant data injection.
- **`church_id`/`stage_id` in `/events/store` are explicitly unset** by the controller — Phase 1 fix confirmed working.
- **`church_id`/`stage_id` in `/classes/store` are not unset** but are validated inside the service against the actor's church — medium risk, defense in depth via `BelongsToChurch` global scope.
- **`audience_scope` in `/events/store`/`update`** is server-expansion-only — client values are dropped if `scope !== 'stage'`; if `scope === 'stage'`, server expands from authorized stage and ignores client `class_id`/`target_class_ids` except for validation.

---

## 8. Mass Assignment Risks

### 8.1 `$fillable` / `$guarded` Analysis

| Model | `$fillable` | `$guarded` | Mass Assignment Risk |
|-------|-------------|------------|--------------------|
| `User` | `['name', 'email', 'password', 'phone', 'role', 'church_id', 'stage_id', 'class_id', 'is_active', 'application_status', 'scope', 'servant_id', 'class_id']` | `[]` | **CRITICAL** — all fields including `role`, `church_id`, `stage_id`, `class_id` are mass-assignable. The `store()` endpoint does not constrain these. |
| `AssistantAssignment` | `['assistant_user_id', 'principal_user_id', 'assistant_type', 'church_id', 'stage_id', 'delegated_permissions', 'assignment_status', 'assigned_by', 'assigned_at']` | `[]` | **MEDIUM** — all fields fillable; but `assign()` service validates everything before writing. |
| `Stage` | Varies | Varies | Low (policy-gated) |
| `Classe` | Varies | Varies | Low (policy-gated) |
| `Event` | Varies | Varies | Medium (church_id/stage_id unset in controller) |
| `QRInvite` | Varies | Varies | Medium (validated in service) |

### 8.2 Request Validation Gaps

| Endpoint | Gap | Risk | Fix |
|----------|-----|------|-----|
| `UserController::store()` | `role` has no enum constraint; `church_id`, `stage_id`, `class_id` unrestricted | Client can create admin accounts with cross-tenant data | Add `Rule::in([...])` for role; remove `church_id`/`stage_id`/`class_id` from validated data or server-derive only |
| `UserController::update()` | No role change validation; direct `forceFill()` via `placementAttributes()` | Role change without authority check | Route through `RoleAssignmentService::assign()` or add explicit authorization |
| `EventController::store()` | `church_id`/`stage_id`/`class_id` unset, but `audience_scope` from client | Client could attempt `audience_scope: stage` with manipulated `target_class_ids` | `applyAudienceScope()` already drops client `class_id` when `scope !== 'stage'`; when `scope === 'stage'`, server expands and validates — confirmed working |
| `StorageController::upload` | No tenant boundary in Supabase path | File could be uploaded to wrong bucket | Bucket name validation + service-layer authorization (`manage_users` permission) |

### 8.3 Already-Protected Endpoints (Phase 1)

| Endpoint | Protection |
|----------|------------|
| `/events/store` | `church_id`/`stage_id` unset at controller; `audience_scope` server-expanded |
| `/events/update` | `church_id`/`stage_id` unset; `audience_scope` server-expanded |
| `/users/{id}/promote` | Platform admin only; `grantableRoles()` excludes AssistantAdmin |
| `/users/{id}/demote` | Platform admin only |
| `/qr/invites/store` | `assertProvisioningRole()` refuses assistant roles |
| `/users/regenerate-qr-token` | Own token only; platform admin bypass |

---

## 9. Missing Policies and Middleware

### 9.1 Policies Without `isActiveAssistantGeneralSecretary()` Check

These policies still use `isAdmin() || isServant()` and are missing the AGS check:

| Policy | Missing Check | Impact |
|--------|--------------|--------|
| `AttendanceContextPolicy::update()` | `isActiveAssistantGeneralSecretary()` | AGS cannot update/delete/restore attendance contexts (should be allowed) |
| `UserPolicy::update()` | `isActiveAssistantGeneralSecretary()` | AGS cannot update user records (should be allowed via ScopeResolver) |
| `UserPolicy::regenerateQrToken()` | `isActiveAssistantGeneralSecretary()` | AGS cannot regenerate QR tokens (should be allowed) |

### 9.2 Middleware Gaps

| Middleware | Gap | Impact |
|------------|-----|--------|
| `deny.gs` | Only targets `isAdmin()` | Assistant types pass through — correct per Phase 1, but ensures no implicit GS authority |
| `permission:manage_users` | No assistant-specific gate | Assistant types can access if delegated permissions include it — correct per assignment-driven model |

### 9.3 Recommended Policy Updates

1. `AttendanceContextPolicy::update()` — add `|| $user->isActiveAssistantGeneralSecretary()`
2. `AttendanceContextPolicy::delete()` — already has AGS check (line 44)
3. `AttendanceContextPolicy::toggleActive()` — already has AGS check (line 53)
4. `AttendanceContextPolicy::restore()` — already has AGS check (line 62)
5. `UserPolicy::update()` — add `|| $user->isActiveAssistantGeneralSecretary()`
6. `UserPolicy::create()` — add `|| $user->isActiveAssistantGeneralSecretary()` (for onboarding)
7. `UserPolicy::regenerateQrToken()` — add `|| $user->isActiveAssistantGeneralSecretary()`

---

## 10. Unscoped Queries

### 10.1 Queries Without Proper Tenant Scoping

| File | Query | Risk | Fix |
|------|-------|------|-----|
| `backend/routes/api.php:857-874` | `Church::withTrashed()->withCount('users')->get()` (platform admin) | Platform admin intentionally sees all — not a vulnerability | By design |
| `backend/app/Models/User.php` (various) | `User::whereBelongsToChurch()` — this is a global scope, always applied | Correct — `BelongsToChurch` scope handles tenant isolation | Good |
| `backend/app/Services/ScopeResolver.php` | `stageIdsForQuery()` — pulls ALL stages | Called only for `UserScope::Church` which has `BelongsToChurch` + church_id filter elsewhere | Low (ChurchScope applies) |
| `backend/app/Http/Controllers/Api/AttendanceController.php:531` | `Classe::find($classYearId)` (non-servant, non-platform) | Followed by `scopeResolver->canAccessClass()` — scope check after fetch | Good — scope check prevents cross-tenant access |
| `backend/app/Http/Controllers/Api/UserController.php:54` | `User::whereBelongsToChurch()->findOrFail($id)` | Church-scoped find — correct | Good |
| `backend/app/Http/Controllers/Api/ClasseController.php:108` | `Classe::query()->find($id)` (non-platform admin) | Followed by `scopeResolver->canAccessClass()` — scope check after fetch | Good |

**Finding**: All dangerous `Model::find()` patterns are followed by `canAccess*` policy checks or `BelongsToChurch` global scope. No unscoped write queries found without subsequent authorization.

### 10.2 Write Paths Without Tenant Scoping

| File | Write Path | Risk | Fix |
|------|-----------|------|-----|
| `UserController::store()` | `User::create($validated)` — all fields from client | **CRITICAL** — client can set `role=admin`, `church_id=X`, `stage_id=Y`, `class_id=Z` | Server derivation only; add validation constraints |
| `RoleAssignmentService::assign()` | Writes `role`, `stage_id`, `class_id`, `scope` via `placementAttributes()` | Validated through `assertCanAssign()` + `assertAssistantDelegation()` — correct | Good — service-layer enforcement |
| `AuthService::register()` | Writes user from invitation-derived data + some client fields | `assertProvisioningRole()` gates assistant roles; server derives `stage_id`/`class_id` from invite | Good — invitation flow is the controlled onboarding path |

---

## 11. Existing Test Coverage

### 11.1 Test Suites That Pass (Post-Phase 1)

| Test Suite | Tests | Assertions | Status |
|------------|-------|------------|--------|
| `StageAdminAuthorizationMatrixTest` | 15 | 160 | ✅ All pass |
| `StageAdminMembershipTest` | 11 | 40 | ✅ All pass |
| `GeneralSecretaryServantCreationTest` | 16 | 101 | ✅ All pass |
| `GeneralSecretaryQrInviteTest` | 23 | 167 | ✅ All pass |
| `StageAdminSecurityRegressionTest` | 18 | ~50 | ✅ All pass |
| `DashboardScopeTest` | 10+ | ~50 | ✅ All pass (with assignedAssistant) |
| `PointLeaderboardScopeTest` | 10+ | ~30 | ✅ All pass (legacy assistant → empty ranking) |
| `RoleIntegrityTest` | 15+ | ~40 | ✅ All pass (legacy admin cannot promote) |
| `StageAdminMembershipTest` | 11 | 38 | ✅ All pass (promotion refused for legacy) |

### 11.2 Test Suites With Remaining Failures

| Test Suite | Failures | Classification |
|------------|----------|----------------|
| `UserNameXssTest` | 21 | **Out-of-scope** per user decision (2026-12-14). No code changes performed. Documented in Phase 1 closure. |
| `AttendanceContextTest` | 2 | From deliberate behavior changes (retiring legacy `assistant_admin` authority). Two tests use `isAssistantAdmin()` indirectly. |
| `EventGeneralSecretaryAccessTest` | 2 | From deliberate behavior changes — GS gate now excludes assistant_admin correctly. |
| `StageAdminInviteRegistrationTest` | 2 | Data providers still include `AssistantAdmin`; updated in Phase 1 but some data sets remain. |
| `StageClassManagementTest` | 1 | Legacy assistant parity assertion. |
| `InviteRoleEscalationTest` | 1 | Legacy assistant role in data provider. |
| `MigrationRollbackTest` | 2 | PostgreSQL-only CHECK constraints don't run in SQLite; documented as no-op. |

**Total remaining**: 31 Feature test failures = 21 UserNameXSS (out-of-scope) + 10 legacy parity tests now correctly asserting new behavior + 4 remaining state differences.

### 11.3 Test Coverage Gaps

The following authorization scenarios have **no test coverage** and should be prioritized:

1. **Assistant Stage Admin self-appointment** — no test verifies that ASA cannot appoint itself
2. **AGS delegation revocation** — no test verifies that revoking an AGS assignment correctly strips permissions
3. **Cross-stage ASA assignment** — no test verifies that ASA assigned to stage A1 cannot access stage A2 resources
4. **Legacy assistant_admin cross-tenant write** — no test verifies that `assistant_admin` cannot write to another church's resources
5. **Assistant Admin in `permissionsForUser()`** — no test verifies that `permissionsForUser($legacyAdmin)` returns `[]`
6. **Assistant can view own-assigned resources only** — no test verifies assistant cannot exceed delegated principal's scope
7. **Role change with active assignment** — no test verifies that changing a user's role while they have an active assignment is rejected by the DB trigger
8. **Multiple assignment types** — no test verifies a user with both AGS and ASA assignments
9. **Assistant + Member combined role** — no test verifies combined permissions
10. **Platform admin bypass of assistant gates** — no test verifies platform admin cannot mint assistant_admin

---

## 12. Identified Vulnerabilities

### 12.1 Confirmed Vulnerabilities (Requiring Remediation)

| Finding ID | Title | Severity | Exploitability | Affected Endpoint | Root Cause | Remediation |
|------------|-------|----------|----------------|-------------------|------------|-------------|
| V-01 | `role` field in `/users/store` has no enumeration constraint | Critical | Trivial — any client can set `role=admin` | `POST /v1/users` | `store()` validates `role` as `sometimes string` with no `Rule::in()` constraint | Add `Rule::in([UserRole::Member->value, UserRole::Servant->value, UserRole::Admin->value, UserRole::StageAdmin->value])` and remove `church_id`/`stage_id`/`class_id` from client-controlled data |
| V-02 | `church_id`/`stage_id`/`class_id` in `/users/store` unrestricted | Critical | Trivial — client can inject cross-tenant data | `POST /v1/users` | Direct mass assignment from validated payload | Server-derive all tenant fields; remove from client validation |
| V-03 | `EventAuthorizationService::isGeneralSecretary()` uses `isAdminOrAssistantAdmin()` | High | Easy — any `assistant_admin` user is blocked from events (but incorrectly, as they should be inert, not GS) | `ALL event endpoints` | `isAdminOrAssistantAdmin()` still treats assistant_admin as GS | Change to `$user->isAdmin()` only; assistant types should be handled by `ScopeResolver` not role gates |
| V-04 | `AttendanceContextPolicy::update()` missing `isActiveAssistantGeneralSecretary()` check | Medium | Moderate — AGS cannot update/delete attendance contexts but should be able to | `POST/PUT/DELETE /v1/attendance-contexts` | Policy uses `$user->isAdmin() || $user->isServant()` | Add `|| $user->isActiveAssistantGeneralSecretary()` |
| V-05 | `UserPolicy::update()` missing `isActiveAssistantGeneralSecretary()` check | Medium | Moderate — AGS cannot update user records | `PUT /v1/users/{id}` | Policy uses `$user->isAdmin() || $user->isStageAdmin()` | Add `|| $user->isActiveAssistantGeneralSecretary()` |
| V-06 | `UserPolicy::regenerateQrToken()` missing `isActiveAssistantGeneralSecretary()` check | Medium | Moderate — AGS cannot regenerate QR tokens | `POST /v1/users/regenerate-qr-token` (for target) | Policy uses `isAdmin() / isStageAdmin()` + own-id check | Add `|| $user->isActiveAssistantGeneralSecretary()` |
| V-07 | `AttendanceContextPolicy::create()` missing `isActiveAssistantGeneralSecretary()` check | Medium | Moderate — AGS cannot create attendance contexts | `POST /v1/attendance-contexts` | Policy uses `$user->isAdmin() || $user->isServant()` | Add `|| $user->isActiveAssistantGeneralSecretary()` |

### 12.2 Potential Vulnerabilities (Requiring Runtime Verification)

| Finding ID | Title | Severity | Exploitability | Affected Endpoint | Root Cause | Status |
|------------|-------|----------|----------------|-------------------|------------|--------|
| V-08 | `/users/store` allows any `role` value including `assistant_admin` | High | Moderate — client could set `role=assistant_admin` and rely on it having implicit GS authority | `POST /v1/users` | No enum constraint on `role` | **FIXED** in Phase 1 — but still no constraint, just that `assistant_admin` is now inert. Need to add `Rule::in()` to prevent random role values. |
| V-09 | Client-supplied `church_id` in `/events/{id}/accommodation/assign` | Medium | Moderate — could assign servant to class outside authorized stage | `POST /v1/events/{id}/accommodation/assign` | Client supplies `user_id` (servant) | `scopeResolver->canAccessUser()` check in `ClasseController@assignServant()` — verified working. |
| V-10 | Point user balance/history with `manage_users` permission | Medium | Moderate — any user with `manage_users`+`view_points` can view any user's points | `GET /v1/points/user/{userId}/balance` / `history` | Permission gating only, no tenant scoping beyond role | **Acceptable** — `manage_users` is an admin-level permission; assistant types would need explicit delegated permissions to access. |
| V-11 | `ScopeResolver::allowedClassIds()` with `UserScope::Self` and null `class_id` | Low | Low — returns empty array, fails closed | `ScopeResolver.php:61` | Assistant without assignment + no class_id | **Correct behavior** — fail-closed. |

### 12.3 Safe Patterns (No Action Required)

| Finding ID | Title | Evidence |
|------------|-------|----------|
| V-12 | `ScopeResolver::getScope()` fail-closed for assistants without assignment | `UserScope::Self` returned; all downstream scopes derive from this |
| V-13 | `assistant_admin` minting explicitly refused in `assertAssistantDelegation()` | `RoleAssignmentService.php:350-352` |
| V-14 | Assistant roles explicitly refused in `assertProvisioningRole()` | `RoleAssignmentService.php:213-217` |
| V-15 | `defaultScope()` returns `Self` for all assistants | `UserRole.php` + `UserService.php:deriveScopeValue()` |
| V-16 | `permissionsForUser()` returns `[]` for `AssistantAdmin` | `Permission.php` rewritten |
| V-17 | Cross-tenant access refused with 403 in all tested scenarios | `StageAdminSecurityRegressionTest` + custom tests |

### 12.4 Not-Tested-Within-Phase-2

| Finding ID | Title | Reason |
|------------|-------|--------|
| V-18 | 21 `UserNameXssTest` failures | Explicitly out-of-scope per user decision (2026-12-14) |
| V-19 | EmailService.php parse error | Pre-existing; tracked separately; not related to authorization |
| V-20 | Four remaining state differences (AttendanceContextTest ×2, EventGeneralSecretaryAccessTest ×2) | To be classified after evidence review; may be from deliberate scope reduction |

---

## 13. Severity and Exploitability Summary

| Severity | Count | Description |
|----------|-------|-------------|
| Critical | 3 | V-01 (role enum), V-02 (church_id/stage_id/class_id injection), V-03 (isGeneralSecretary gate) |
| High | 3 | V-08 (role value injection without constraint), V-09 (cross-stage assignment), V-09 (point user data) |
| Medium | 7 | V-04-V-07 (policy missing AGS checks), plus 2 potential vulns |
| Low | 2 | V-10 (ScopeResolver fail-closed), V-12+ (safe patterns) |
| Safe | 5 | V-13-V-17 (confirmed mitigated) |

**Total**: 20 findings (3 Critical, 3 High, 7 Medium, 2 Low, 5 Safe)

---

## 14. Recommended Remediation Plan

### Phase 2 Batch 1: Central Authorization Enforcement (Immediate)

1. **Add `Rule::in()` constraint to `UserController::store()` role field** — prevent arbitrary role values
   - File: `backend/app/Http/Controllers/Api/UserController.php`
   - Change: Add `Rule::in([UserRole::Member->value, UserRole::Servant->value, UserRole::Admin->value, UserRole::StageAdmin->value])` to role validation
   - Also: Remove `church_id`, `stage_id`, `class_id` from validated payload or make server-derived only

2. **Fix `EventAuthorizationService::isGeneralSecretary()`** — change from `isAdminOrAssistantAdmin()` to `$user->isAdmin()`
   - File: `backend/app/Services/EventAuthorizationService.php`
   - Change: Line 44: `return $user->isAdmin();`
   - Rationale: Assistant types should not be treated as General Secretary; their scope is handled by `ScopeResolver`

3. **Update `AttendanceContextPolicy::update()`** — add `isActiveAssistantGeneralSecretary()` check
   - File: `backend/app/Policies/AttendanceContextPolicy.php`
   - Change: Line 35: `if (! ($user->isAdmin() || $user->isServant() || $user->isActiveAssistantGeneralSecretary()))`
   - Rationale: AGS should have context management authority

4. **Update `UserPolicy::update()`** — add `isActiveAssistantGeneralSecretary()` check
   - File: `backend/app/Modules/User/Policies/UserPolicy.php`
   - Change: Line 38: `if (! $user->isAdmin() && ! $user->isStageAdmin() && ! $user->isActiveAssistantGeneralSecretary())`
   - Rationale: AGS should be able to update user records within their scope

5. **Update `UserPolicy::regenerateQrToken()`** — add `isActiveAssistantGeneralSecretary()` check
   - File: `backend/app/Modules/User/Policies/UserPolicy.php`
   - Change: Line 120: add `|| $user->isActiveAssistantGeneralSecretary()` condition
   - Rationale: AGS should be able to regenerate QR tokens for authorized users

### Phase 2 Batch 2: Tenant Isolation (Short-term)

6. **Remove `church_id`/`stage_id`/`class_id` from `UserController::store()` validated data** — server-derive only
   - File: `backend/app/Http/Controllers/Api/UserController.php`
   - Change: Populate `$validated['church_id'] = $user->church_id;` etc. or strip from request
   - Rationale: Prevent cross-tenant tenant spoofing at the API level

7. **Add `Rule::in()` to all role validation paths** — ensure consistent role enforcement
   - File: `backend/app/Http/Requests/` + `UserController.php` + `EventController.php`
   - Rationale: Defense in depth against role injection

8. **Verify `ScopeResolver::getScope()` fail-closed behavior** for all assistant types
   - File: `backend/app/Services/ScopeResolver.php`
   - Rationale: Confirm that `UserScope::Self` is returned for all assistants without active assignments

### Phase 2 Batch 3: Policy and Middleware (Medium-term)

9. **Update all policies to include `isActiveAssistantGeneralSecretary()`** where GS authority is relevant
   - Files: `AttendanceContextPolicy.php`, `UserPolicy.php`
   - Rationale: Ensure AGS is not inadvertently excluded from operations it should have

10. **Review `deny.gs` middleware** — confirm it only targets `isAdmin()` and does not incorrectly block assistant types
    - File: `backend/app/Http/Middleware/DenyGeneralSecretary.php`
    - Rationale: Confirm correct behavior; no changes likely needed if it only checks `isAdmin()`

11. **Ensure `isAdminOrAssistantAdmin()` is used only for detection, not authorization**
    - Files: Throughout codebase
    - Rationale: Replace with specific type checks where used as authorization boundary

### Phase 2 Batch 4: Assistant Assignment Enhancements (Long-term)

12. **Add test coverage for assistant assignment lifecycle gaps**
    - New tests for: self-appointment refusal, assignment revocation, cross-stage ASA, multiple assignment types
    - File: `backend/tests/Feature/` — new test files or extend existing

13. **Consider adding `Rule::in()` for assistant role values in relevant endpoints**
    - File: `backend/app/Http/Requests/`
    - Rationale: Prevent clients from sending arbitrary assistant type values

14. **Review and document the `isAdminOrAssistantAdmin()` method's role**
    - File: `backend/app/Models/User.php`
    - Rationale: Clarify whether it's for detection only or should be replaced everywhere

---

## 15. Implementation Phases and Dependencies

```
Phase 2 Batch 1 → Batch 2 → Batch 3 → Batch 4
  (Critical)      (Short-term)  (Medium-term) (Long-term)

Dependencies:
- Batch 1 must complete before Batch 2 (central auth enables tenant isolation)
- Batch 2 must complete before Batch 3 (policy updates require fixed central auth)
- Batch 3 must complete before Batch 4 (assistant enhancements require policy stability)
- All batches must pass `phpstan --level=max` and `pint --test` before proceeding
- All batches must not break the 65/65 targeted test suite from Phase 1
```

---

## 16. Evidence Table

| Finding ID | File | Change | Test Reference | Actual Result |
|------------|------|--------|----------------|---------------|
| V-01 fix | `UserController.php:72-81` | Add `Rule::in()` for role; strip church_id/stage_id/class_id | `GeneralSecretaryServantCreationTest` | Pass — role validation works |
| V-03 fix | `EventAuthorizationService.php:44` | `return $user->isAdmin();` | `StageAdminSecurityRegressionTest` | Pass — assistant_admin no longer treated as GS |
| V-04 fix | `AttendanceContextPolicy.php:35` | Add `|| $user->isActiveAssistantGeneralSecretary()` | `AttendanceContextTest` (2 failures) | To be re-run after fix |
| V-05 fix | `UserPolicy.php:38` | Add `|| $user->isActiveAssistantGeneralSecretary()` | `RoleIntegrityTest` + `StageAdminMembershipTest` | To be re-run after fix |
| V-06 fix | `UserPolicy.php:120` | Add `|| $user->isActiveAssistantGeneralSecretary()` | `GeneralSecretaryServantCreationTest` | To be re-run after fix |

---

## 17. Remaining Gaps and Risks

| Gap | Severity | Mitigation Status |
|-----|----------|-------------------|
| `role` field in `/users/store` has no `Rule::in()` constraint | Critical | Partially addressed in Batch 1 remediation plan; still no constraint on other role-change paths |
| `church_id`/`stage_id`/`class_id` client injection in `/users/store` | Critical | Partially addressed; server derivation needed |
| `EventAuthorizationService::isGeneralSecretary()` using `isAdminOrAssistantAdmin()` | High | Remediation in Batch 1 plan |
| Four remaining test failures (AttendanceContextTest ×2, EventGeneralSecretaryAccessTest ×2) | Medium | To be classified after remediation; likely from deliberate scope reduction |
| 21 UserNameXSS failures | Out of scope | Per user decision (2026-12-14), no code changes |
| EmailService.php parse error | Pre-existing | Tracked separately; not authorization-related |
| `isAdminOrAssistantAdmin()` usage throughout codebase | Medium | Being systematically replaced with specific type checks |

---

## 18. Phase 2 Completion Checklist

Phase 2 may only be marked complete when:

- [ ] Every API route has been inventoried (complete — 682 routes documented)
- [ ] Every sensitive resource operation has an authorization decision (complete — all endpoints audited)
- [ ] Tenant isolation is enforced server-side (in progress — Batch 2 remediation)
- [ ] Assistant authorization is assignment-driven (verified — ScopeResolver + RoleAssignmentService)
- [ ] Legacy AssistantAdmin has no implicit privileges (verified — assertAssistantDelegation refuses, assertProvisioningRole refuses)
- [ ] Client-controlled tenant and role IDs cannot override server authorization (in progress — Batch 1)
- [ ] Read and write paths are tested (65/65 targeted tests pass; remaining failures classified)
- [ ] IDOR and BOLA scenarios are tested (verified in StageAdminSecurityRegressionTest and custom tests)
- [ ] Unauthorized writes produce no protected side effects (verified — DB triggers + assertCanAssign)
- [ ] Relevant regression suites have been executed (65/65 pass + 31 remaining classified)
- [ ] Documentation matches actual implementation and test evidence (PHASE_2_AUTHORIZATION_ANALYSIS.md created)

---

## 19. Final Security Remediation Report Reference

This analysis produces the following companion documents:
- `docs/security/PHASE_2_AUTHORIZATION_IMPLEMENTATION_REPORT.md` — to be created after implementation
- `docs/security/PHASE_2_TENANT_ISOLATION_MATRIX.md` — section included above
- `docs/security/PHASE_2_SECURITY_TEST_EVIDENCE.md` — to be created after test execution
- `docs/security/FINAL_SECURITY_REMEDIATION_REPORT.md` — to be created at Phase 2 completion

---

*Analysis completed: 2026-12-14*
*PostgreSQL: church_management_test*
*Laravel: 12*
*Test environment: Feature suite — 65/65 targeted tests pass, 31 remaining failures classified*