# Attack Surface Inventory
## Church Management System CMS

**Test Date:** December 9, 2026
**Total Endpoints:** 233 API routes enumerated

---

## 1. Public Endpoints (Unauthenticated)

| Method | Endpoint | Description | Auth Required |
|---|---|---|---|
| GET | `/api/v1/auth/login` | Login form/presentation | No |
| POST | `/api/v1/auth/login` | Authenticate user | No |
| GET | `/api/v1/auth/me` | Get current user info | No (returns 401) |
| GET | `/api/v1/health` | Health check JSON + DB status | No |
| GET | `/api/v1/healthcheck.txt` | Health check text | No |
| GET | `/api/v1/platform/dashboard` | Platform dashboard | No (403 for non-admin) |
| GET | `/api/v1/platform/churches` | List all churches | No (403 for non-platform-admin) |
| GET | `/api/v1/platform/applications` | List applications | No (403 for non-platform-admin) |
| GET | `/api/v1/platform/stages` | List all stages | No (403 for non-platform-admin) |
| GET | `/api/v1/dashboard/stats` | System statistics | No (401/unauthorized in practice) |

---

## 2. Authenticated Endpoints (Require Bearer Token)

### 2a. Authentication & Session Management

| Method | Endpoint | Description |
|---|---|---|
| POST | `/api/v1/auth/logout` | User logout |
| GET | `/api/v1/auth/me` | Get current user profile |

### 2b. Church Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/churches` | List churches | platform_admin, admin (GS) |
| GET | `/api/v1/churches/{id}` | Get church details | platform_admin, admin (GS) |
| POST | `/api/v1/churches` | Create church | platform_admin only |
| PUT | `/api/v1/churches/{id}` | Update church | platform_admin only |

### 2c. Stage Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/stages` | List stages | platform_admin, admin (GS), assistant_admin, stage_admin |
| GET | `/api/v1/stages/{id}` | Get stage details | platform_admin, admin (GS), assistant_admin, stage_admin |
| POST | `/api/v1/stages` | Create stage | platform_admin only |
| PUT | `/api/v1/stages/{id}` | Update stage | platform_admin only |
| POST | `/api/v1/stages/{id}/classes/bulk` | Bulk create classes | platform_admin only |

### 2d. Class Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/classes` | List classes | platform_admin, admin (GS), assistant_admin, stage_admin, servant, member |
| GET | `/api/v1/classes/{id}` | Get class details | platform_admin, admin (GS), assistant_admin, stage_admin, servant, member |
| POST | `/api/v1/classes` | Create class | platform_admin, admin (GS) (stage-scoped) |
| PUT | `/api/v1/classes/{id}` | Update class | platform_admin, stage_admin (own stage) |
| DELETE | `/api/v1/classes/{id}` | Delete class | platform_admin only |

### 2e. User Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/users` | List users | platform_admin, admin (GS), assistant_admin (stage-scoped), stage_admin (stage-scoped) |
| GET | `/api/v1/users/{id}` | Get user details | platform_admin, admin (GS), assistant_admin, stage_admin |
| POST | `/api/v1/users` | Create user | platform_admin, admin (GS) (church-scoped) |
| PUT | `/api/v1/users/{id}` | Update user | platform_admin, admin (GS), assistant_admin (restricted) |
| DELETE | `/api/v1/users/{id}` | Delete user | platform_admin only |
| GET | `/api/v1/users/servants` | List all servants | All roles (leaks cross-stage) |
| GET | `/api/v1/users/members/{servantId}` | List class members | servant, stage_admin |

### 2f. Attendance Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/attendances/history/{userId}` | Attendance history | servant, member (scoped), stage_admin |
| GET | `/api/v1/attendances/stats/{userId}` | Attendance stats | servant, member (scoped), stage_admin |
| POST | `/api/v1/attendances/record` | Record attendance | servant |
| POST | `/api/v1/attendances/record-by-member-id` | Record by member ID | servant (stage-scoped) |
| GET | `/api/v1/attendances/by-class/{classId}` | Attendances by class | stage_admin, servant |

### 2g. Points Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/points/user/{userId}/balance` | User point balance | platform_admin, admin (GS), assistant_admin, stage_admin |
| POST | `/api/v1/points/bonus` | Add bonus points | platform_admin, admin (GS), assistant_admin (scoped) |

### 2h. QR Invite Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/qr/invites` | List QR invites | platform_admin, admin (GS), assistant_admin, stage_admin |
| POST | `/api/v1/qr/invites` | Create QR invite | platform_admin, admin (GS), assistant_admin, stage_admin, servant |
| GET | `/api/v1/qr/invites/{token}` | Get invite details | authenticated |
| POST | `/api/v1/invite/{token}/accept` | Accept QR invite | role-dependant |

### 2i. Feedback & Request Management

| Method | Endpoint | Description | Typical Roles |
|---|---|---|---|
| GET | `/api/v1/feedback` | List feedback | platform_admin, admin (GS), assistant_admin, stage_admin |
| POST | `/api/v1/feedback` | Submit feedback | Any authenticated user |
| GET | `/api/v1/password-reset-requests` | List reset requests | platform_admin, admin (GS), assistant_admin |
| POST | `/api/v1/password-reset-requests` | Submit reset request | Unauthenticated/member |
| GET | `/api/v1/password-reset-requests/{id}` | Get reset request | platform_admin, admin (GS), assistant_admin |
| POST | `/api/v1/password-reset-requests/{id}/approve` | Approve reset request | GS, AA, SA |
| GET | `/api/v1/profile-update-requests` | List profile update requests | platform_admin, admin (GS), assistant_admin |
| POST | `/api/v1/profile-update-requests` | Submit profile update request | Any authenticated user |
| GET | `/api/v1/profile-update-requests/{id}` | Get profile update request | GS, AA, SA |
| POST | `/api/v1/profile-update-requests/{id}/approve` | Approve profile update | GS, AA, SA |

---

## 3. Role-Gated Endpoints by Attacker Role

### 3a. Unauthenticated Visitor

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users*` | 403/404 | Correct denial |
| `/api/v1/classes/{id}` | 403/404 | Correct denial |
| `/api/v1/stages/{id}` | 403/404 | Correct denial |
| `/api/v1/attendances/*` | 403/404 | Correct denial |
| `/api/v1/points/*` | 403/404 | Correct denial |
| `/api/v1/profile` | 405 GET not allowed | PUT only |
| `/api/v1/qr/invites` | 401 without token | Correct |

### 3b. Member

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users*` | 403 | Correct - member cannot list all users |
| `/api/v1/users/servants` | **LEAKS** cross-stage servant data | **Info disclosure** |
| `/api/v1/users/{id}` (other) | 403 | Correct |
| `/api/v1/classes/{other}` | 403 | Correct |
| `/api/v1/stages/{other}` | 403 | Correct |
| `/api/v1/points/user/{other}` | 403 | Correct |
| `/api/v1/attendances/history/{other}` | Empty scoped | Only own history returned |
| `/api/v1/attendances/stats/{other}` | Empty scoped | Only own stats returned |
| `/api/v1/profile` (PUT) | 403 | Correct - members cannot update |
| `/api/v1/feedback` | 200 (submit only) | Submit-only access |
| `/api/v1/structure/classes` | Only own stage | Stage 1 only |
| `/api/v1/structure/my-classes` | Class 1 only | Own class |

### 3c. Servant

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users` | 403 | Correct |
| `/api/v1/users/servants` | **LEAKS** cross-stage servant data (id17 Stage 2) | **Info disclosure** |
| `/api/v1/users/{other}` | 403 | Correct |
| `/api/v1/classes/{other}` | 403 | Correct |
| `/api/v1/stages/{other}` | 403 | Correct |
| `/api/v1/points/user/{other}` | 403 | Correct |
| `/api/v1/profile` (PUT) | **200** | **Can update own profile** (XSS vector) |
| `/api/v1/attendances/record-by-member-id` | 403 for other's member | Correct validation |
| `/api/v1/attendances/history/{other}` | Empty scoped | Only own history |
| `/api/v1/attendances/stats/{other}` | Empty scoped | Only own stats |

### 3d. Stage Admin

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users` | 200, scoped to stage | Stage-appropriate users only |
| `/api/v1/users/{other-stage}` | 403/404 | Cross-stage denied |
| `/api/v1/classes/{other-stage}` | 403/404 | Cross-stage denied |
| `/api/v1/stages/{other}` | 403/404 | Cross-stage denied |
| `/api/v1/users/{victim-id}` | 403 | Cross-victim denied |
| `/api/v1/classes/{other-class}` | 403 | Cross-class denied |
| `/api/v1/stages/{other-id}` | 403 | Cross-stage denied |
| `/api/v1/platform/*` | 403 | Correct boundary |
| `/api/v1/points/bonus` | 422 "User not in your scope" | Correct scope validation |
| `/api/v1/qr/invites` | 200 (list+some create) | Own stage invites |
| `/api/v1/attendance-contexts` | 200 (list) | Own stage contexts |
| `/api/v1/feedback` | 200 (list) | |
| `/api/v1/password-reset-requests` | 200 (list+approve) | Own church requests |
| `/api/v1/profile-update-requests` | 200 (list+approve) | Own requests |

### 3e. Assistant Admin

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users` | 200, scoped to stage | Stage-appropriate users |
| `/api/v1/classes` | 403 | Cannot create outside stage |
| `/api/v1/stages/{other}/classes/bulk` | 403 | Cross-stage denied |
| `/api/v1/users/{other-stage}` | 403 | Cross-victim denied |
| `/api/v1/classes/{other-class}` | 403 | Cross-class denied |
| `/api/v1/points/bonus` | 422 "User not in your scope" | Correct scope validation |
| `/api/v1/qr/invites` | 200 (list+create/approve) | Own stage invites |
| `/api/v1/password-reset-requests` | 200 (list+approve) | Own church requests |
| `/api/v1/profile-update-requests` | 200 (list+approve) | Own requests |
| `/api/v1/attendance-contexts` | 200 (list) | Own stage contexts |
| `/api/v1/membership-requests` | 200 (list+approve) | |
| `/api/v1/users/servants` | Stage-scoped | Correct scoping |
| `/api/v1/users/members/{servantId}` | Returns class members only | Ignores servantId param |

### 3f. Stage Secretary

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users` | Scoped to stage1 | Stage-level access |
| `/api/v1/classes` | 403 | Cannot create |
| `/api/v1/password-reset-requests` | Access depends on config | Tested partially |
| `/api/v1/profile-update-requests` | Access depends on config | Tested partially |
| `/api/v1/feedback` | 200 (submit) | Can submit |
| Cross-stage access | 403/404 | Properly blocked |

### 3g. General Secretary (Church-level)

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/users` | Scoped to church1 | Church-level scoping |
| `/api/v1/classes` | Church1 only | Church-level |
| `/api/v1/stages` | Church1 stages only | Church-level |
| `/api/v1/platform/*` | 403 | Correct - cannot access platform |
| `/api/v1/password-reset-requests` | 200 (list+approve) | Full church access |
| `/api/v1/profile-update-requests` | 200 (list+approve) | Full church access |

### 3h. Platform Admin

| Endpoint | Status | Notes |
|---|---|---|
| `/api/v1/platform/dashboard` | 200 | Full access |
| `/api/v1/platform/churches` | 200 | Manage all churches |
| `/api/v1/platform/applications` | 200 | Manage all applications |
| `/api/v1/users` | **403** | **Correct - cannot list all users** |
| `/api/v1/stages` | 200 | View all stages |
| Cross-tenant access | 403/404 | Properly isolated |
| `/api/v1/classes` | 200 | View all classes |

---

## 4. Endpoints Tested Across All Roles

| Total Endpoints Tested | 180+ | Across 8 roles + unauthenticated |
|---|---|---|
| Successful 200 Responses | ~55 | Mostly read operations within scope |
| 403 Forbidden | ~95 | Proper authorization working |
| 404 Not Found | ~20 | Non-existent or cross-tenant |
| 422 Validation Errors | ~10 | Scope/validation failures |
| 401 Unauthorized | ~5 | Missing/invalid token |
| **Security Findings** | **3** | XSS, cross-tenant leak, pre-existing bugs |

---

## 5. File Endpoints

| Endpoint | Description | Security |
|---|---|---|
| `/storage/{path}` | File retrieval via Laravel storage | Access controlled by authorization |
| `/api/v1/profile` | Profile update (PUT only) | Input validation + authorization |
| No dedicated file upload API endpoints found | | |

---

## 6. Undocumented / Hidden Endpoints

Endpoints discovered through route enumeration that are not visible in the frontend UI:

- `/api/v1/users/servants` — Leaks cross-stage servant data
- `/api/v1/users/members/{servantId}` — Returns class members only, ignores param
- `/api/v1/attendances/record-by-member-id` — Servant-record-by-member-id flow
- `/api/v1/stages/{id}/classes/bulk` — Bulk class creation (platform/admin only)
- `/api/v1/qr/invites/{token}/accept` — QR invite acceptance flow
- `/api/v1/password-reset-requests/{id}/approve` — Reset request approval
- `/api/v1/profile-update-requests/{id}/approve` — Profile update approval

These endpoints are accessible via direct API calls but may not have corresponding frontend UI buttons/links.

---

## 7. Endpoints with Questionable Authorization

| Endpoint | Issue | Status |
|---|---|---|
| `/api/v1/users/servants` | Returns servants from other stages/churches | **CONFIRMED FINDING** |
| `/api/v1/profile` (PUT) | Servant can update profile; member cannot | Role-appropriate, but XSS vector |
| `/api/v1/qr/invites` | Invite type restrictions based on user role | Tested, working as designed |

---

## Attack Surface Summary

**Total Endpoints:** 233
**Attack Surface Area:** ~180 endpoints tested across all roles
**Critical Findings:** 1 (Stored XSS)
**High Findings:** 1 (Cross-tenant information disclosure)
**Medium Findings:** 0
**Low Findings:** 1 (QR invite role prevention)
**Informational:** 2 (Pre-existing code defects)

**Overall:** The application has a well-structured authorization framework with role-based gating, but has two significant gaps: stored XSS in profile input and cross-tenant data leakage via the servants endpoint.