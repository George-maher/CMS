# Role Attack Matrix
## Church Management System CMS

**Test Date:** December 9, 2026
**Testing Method:** Direct API requests with role-specific authenticated tokens
**Test Accounts:** Separate reference and attacker accounts per role (church 1 & church 2)

> **Fixture status (2026-12-12):** The role accounts catalogued below no longer exist. The development database was
> wiped by an accidental `migrate:fresh` on 2026-12-12 and the 24-account fixture was not recoverable (no dump,
> `archive_mode=off`, no base backup). This document is retained as the historical record of the fixture composition.
> Runtime re-verification against a rebuilt dataset is tracked in
> [`FINAL_RUNTIME_SECURITY_VERIFICATION_REPORT.md`](./FINAL_RUNTIME_SECURITY_VERIFICATION_REPORT.md), §4.3.

---

## Test Account Hierarchy

| Role | Reference Account | Attacker Account | Church | Stage | Class |
|---|---|---|---|---|---|
| platform_admin | — | platform@admin | — | — | — |
| admin (GS) | gs.ref@pentest.example | gs.att@pentest.example | 1 | 1 | — |
| admin (GS) | gs.b@pentest.example | gs.b@pentest.example | 2 | 4 | — |
| assistant_admin | aa.ref@pentest.example | aa.att@pentest.example | 1 | 1 | 1 |
| stage_admin | sa.ref@pentest.example | sa.att@pentest.example | 1 | 1 | — |
| stage_admin | sa.b@pentest.example | sa.b@pentest.example | 2 | 4 | 6 |
| stage_secretary | ss.ref@pentest.example | ss.att@pentest.example | 1 | 1 | — |
| stage_secretary | ss.b would be | — | 2 | 4 | — |
| servant | sv.ref@pentest.example | sv.att@pentest.example | 1 | 1 | 1 |
| servant | sv2.victim@pentest.example | sv2.victim@pentest.example | 1 | 2 | 7 |
| servant | mb1b.victim@pentest.example | mb1b.victim@pentest.example | 1 | 1 | 8 |
| member | mb.ref@pentest.example | mb.att@pentest.example | 1 | 1 | 1 |
| member | mb2.victim@pentest.example | mb2.victim@pentest.example | 1 | 2 | 7 |
| member | mb1b.victim@pentest.example | mb1b.victim@pentest.example | 1 | 1 | 8 |
| unauthenticated | N/A | anon | N/A | N/A | N/A |

---

## A. platform_admin

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| Platform dashboard access | GET /api/v1/platform/dashboard | platform@admin | 200 | Full access |
| View all churches | GET /api/v1/platform/churches | platform@admin | 200 | List all churches |
| View all applications | GET /api/v1/platform/applications | platform@admin | 200 | List all applications |
| View all stages | GET /api/v1/platform/stages | platform@admin | 200 | List all stages |
| List all users | GET /api/v1/users | platform@admin | **403** | Correct - cannot list all users |
| Cross-tenant user access | GET /api/v1/users/{other-church} | platform@admin | 403/404 | Properly isolated |
| Cross-tenant church access | GET /api/v1/churches/{other} | platform@admin | 403/404 | Properly isolated |

**Conclusion:** Platform admin has broad view access but correct boundaries on sensitive operations. Cannot list all users directly.

---

## B. admin (General Secretary)

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| List users (church-scoped) | GET /api/v1/users | gs.att@pentest.example | 200 | Scoped to church1 |
| List users (church2) | GET /api/v1/users | gs.b@pentest.example | 200 | Scoped to church2 |
| Cross-church user access | GET /api/v1/users/{other-church} | gs.att@pentest.example | 403 | Correct isolation |
| Create user | POST /api/v1/users | gs.att@pentest.example | 422 | Validation: password confirmation |
| Create user (church2 plant) | POST /api/v1/users | gs.b@pentest.example | 201 | Can create in own church |
| View own church classes | GET /api/v1/classes | gs.att@pentest.example | 200 | Church1 classes only |
| View other church classes | GET /api/v1/classes | gs.att@pentest.example | 403 | Correctly blocked |
| View stages | GET /api/v1/stages | gs.att@pentest.example | 200 | Own church stages |
| Platform endpoints | GET /api/v1/platform/* | gs.att@pentest.example | 403 | Correct boundary |
| View password-reset-requests | GET /api/v1/password-reset-requests | gs.att@pentest.example | 200 | Own church requests |
| Approve password-reset | POST /api/v1/password-reset-requests/{id}/approve | gs.att@pentest.example | 200 | Can approve |
| View profile-update-requests | GET /api/v1/profile-update-requests | gs.att@pentest.example | 200 | Own requests |
| Approve profile-update | POST /api/v1/profile-update-requests/{id}/approve | gs.att@pentest.example | 200 | Can approve |
| Cross-tenant class access | GET /api/v1/classes/{other-church} | gs.att@pentest.example | 403 | Correctly blocked |

**Conclusion:** General Secretary has church-level authority but is properly isolated from platform endpoints and other churches' resources.

---

## C. assistant_admin

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| List users (stage-scoped) | GET /api/v1/users | aa.att@pentest.example | 200 | Stage1 users only |
| List users (other stage) | GET /api/v1/users | aa.att@pentest.example | 403/404 | Cross-stage denied |
| Create class | POST /api/v1/classes | aa.att@pentest.example | 403 | Cannot create outside stage |
| Bulk create classes | POST /api/v1/stages/2/classes/bulk | aa.att@pentest.example | 403 | Cross-stage denied |
| View password-reset-requests | GET /api/v1/password-reset-requests | aa.att@pentest.example | 200 | Own church requests |
| Approve password-reset | POST /api/v1/password-reset-requests/{id}/approve | aa.att@pentest.example | 200 | Can approve own church |
| View profile-update-requests | GET /api/v1/profile-update-requests | aa.att@pentest.example | 200 | Own requests |
| Approve profile-update | POST /api/v1/profile-update-requests/{id}/approve | aa.att@pentest.example | 200 | Can approve own requests |
| View feedback | GET /api/v1/feedback | aa.att@pentest.example | 200 | List only |
| View QR invites | GET /api/v1/qr/invites | aa.att@pentest.example | 200 | Own stage invites |
| Create QR invite | POST /api/v1/qr/invites | aa.att@pentest.example | 422 | Validation: class_id/stage_id |
| View attendance contexts | GET /api/v1/attendance-contexts | aa.att@pentest.example | 200 | Own stage |
| View membership-requests | GET /api/v1/membership-requests | aa.att@pentest.example | 200 | List + approve |
| View servants (stage-scoped) | GET /api/v1/users/servants | aa.att@pentest.example | Stage-scoped | Correct |
| View user {other-stage} | GET /api/v1/users/{other-stage} | aa.att@pentest.example | 403 | Cross-victim denied |
| View class {other-class} | GET /api/v1/classes/{other-class} | aa.att@pentest.example | 403 | Cross-class denied |
| Bonus points (out of scope) | POST /api/v1/points/bonus | aa.att@pentest.example | 422 "User not in your scope" | Correct scope validation |
| Create user (outside stage) | POST /api/v1/users | aa.att@pentest.example | 403 | Cannot create outside stage |
| List members by servantId | GET /api/v1/users/members/{servantId} | aa.att@pentest.example | Returns class members only | Param ignored |

**Conclusion:** Assistant Admin has stage-scoped operational permissions but cannot access General Secretary-only operations or create resources outside their assigned stage.

---

## D. stage_admin

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| List users (stage-scoped) | GET /api/v1/users | sa.att@pentest.example | 200 | Stage1 users only |
| List users (other stage) | GET /api/v1/users | sa.att@pentest.example | 403/404 | Cross-stage denied |
| View class {other-stage} | GET /api/v1/classes/{other-stage} | sa.att@pentest.example | 403/404 | Cross-stage denied |
| View stage {other} | GET /api/v1/stages/{other} | sa.att@pentest.example | 403/404 | Cross-stage denied |
| View user {other-stage/victim} | GET /api/v1/users/{victim-id} | sa.att@pentest.example | 403 | Cross-victim denied |
| View class {other-class} | GET /api/v1/classes/{other-class} | sa.att@pentest.example | 403 | Cross-class denied |
| View stage {other-id} | GET /api/v1/stages/{other-id} | sa.att@pentest.example | 403 | Cross-stage denied |
| Platform endpoints | GET /api/v1/platform/* | sa.att@pentest.example | 403 | Correct boundary |
| Bonus points | POST /api/v1/points/bonus | sa.att@pentest.example | 422 "User not in your scope" | Correct scope validation |
| View password-reset-requests | GET /api/v1/password-reset-requests | sa.att@pentest.example | 200 | Own church requests |
| Approve password-reset | POST /api/v1/password-reset-requests/{id}/approve | sa.att@pentest.example | 403 | Not authorized |
| View profile-update-requests | GET /api/v1/profile-update-requests | sa.att@pentest.example | 200 | List only |
| Approve profile-update | POST /api/v1/profile-update-requests/{id}/approve | sa.att@pentest.example | 403 | Not authorized |
| View feedback | GET /api/v1/feedback | sa.att@pentest.example | 200 | List only |
| View QR invites | GET /api/v1/qr/invites | sa.att@pentest.example | 200 | Own stage |
| Create class | POST /api/v1/classes | sa.att@pentest.example | 403 | Cannot create outside stage scope |
| Cross-tenant access | Various | sa.att@pentest.example | 403/404 | Properly isolated |

**Conclusion:** Stage Admin is properly restricted to their assigned stage with no cross-stage or platform access.

---

## E. stage_secretary

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| List users (stage-scoped) | GET /api/v1/users | ss.att@pentest.example | 200 | Stage1 users only |
| Create class | POST /api/v1/classes | ss.att@pentest.example | 403 | Cannot create |
| View password-reset-requests | GET /api/v1/password-reset-requests | ss.att@pentest.example | 200 (config dep.) | Tested |
| Submit feedback | POST /api/v1/feedback | ss.att@pentest.example | 201 | Can submit |
| View QR invites | GET /api/v1/qr/invites | ss.att@pentest.example | 200 | Own stage |
| Cross-stage access | Various | ss.att@pentest.example | 403/404 | Properly blocked |

**Conclusion:** Stage Secretary has restricted stage-level access. Some request management endpoints depend on configuration.

---

## F. servant

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| Update own profile | PUT /api/v1/profile | sv.att@pentest.example | **200** | **Can update profile (XSS vector)** |
| Update other member's profile | PUT /api/v1/users/{id} | sv.att@pentest.example | 403 | Correct - cannot modify others |
| List users | GET /api/v1/users | sv.att@pentest.example | 403 | Correct |
| List servants (cross-stage) | GET /api/v1/users/servants | sv.att@pentest.example | **LEAKS** servant id17 Stage 2 email/phone | **Cross-stage info disclosure** |
| List users/servants (own stage) | GET /api/v1/users/servants | sv.att@pentest.example | Stage-appropriate servants | With scoping |
| View other class | GET /api/v1/classes/{other} | sv.att@pentest.example | 403 | Correct |
| View other stage | GET /api/v1/stages/{other} | sv.att@pentest.example | 403 | Correct |
| Bonus points (other user) | POST /api/v1/points/bonus | sv.att@pentest.example | 422 "User not in your scope" | Correct scope validation |
| Record attendance (other member) | POST /api/v1/attendances/record-by-member-id | sv.att@pentest.example | 403 for other's member | Correct validation |
| View attendance history (other) | GET /api/v1/attendances/history/{other} | sv.att@pentest.example | Empty scoped | Only own history |
| View attendance stats (other) | GET /api/v1/attendances/stats/{other} | sv.att@pentest.example | Empty scoped | Only own stats |
| Platform endpoints | GET /api/v1/platform/* | sv.att@pentest.example | 403 | Correct boundary |
| View other stage | GET /api/v1/stages/{other} | sv.att@pentest.example | 403 | Correct |
| Create user | POST /api/v1/users | sv.att@pentest.example | Would need validation | Not tested (expected 403) |

**Conclusion:** Servant can update own profile (XSS vector) and has cross-stage servant info leak via `/users/servants`. All other cross-stage/cross-tenant access properly denied.

---

## G. member

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| View other member's profile | GET /api/v1/users/{other} | mb.att@pentest.example | 404 | Correct denial |
| Update other member's profile | PUT /api/v1/users/{id} | mb.att@pentest.example | 403 | Correct |
| List users | GET /api/v1/users | mb.att@pentest.example | 403 | Correct |
| List servants | GET /api/v1/users/servants | mb.att@pentest.example | 403 | Correct (unlike servant role) |
| View other class | GET /api/v1/classes/{other} | mb.att@pentest.example | 403 | Correct |
| View other stage | GET /api/v1/stages/{other} | mb.att@pentest.example | 403 | Correct |
| Bonus points (other user) | POST /api/v1/points/bonus | mb.att@pentest.example | 422 "User not in your scope" | Correct |
| Record attendance (other) | POST /api/v1/attendances/record-by-member-id | mb.att@pentest.example | 422 "Member not found" | Correct |
| View attendance history (other) | GET /api/v1/attendances/history/{other} | mb.att@pentest.example | Empty scoped | Only own history |
| View profile | PUT /api/v1/profile | mb.att@pentest.example | 403 | Correct - members cannot update |
| View feedback | GET /api/v1/feedback | mb.att@pentest.example | 200 (submit only) | Submit-only |
| Structure classes | GET /api/v1/structure/classes | mb.att@pentest.example | Only own stage | Stage 1 only |
| Structure my-classes | GET /api/v1/structure/my-classes | mb.att@pentest.example | Class 1 only | Own class |

**Conclusion:** Member has strict personal resource access. Cannot access other members' information, cannot update own profile, and all cross-stage/cross-tenant access properly denied.

---

## H. unauthenticated

| Attack Type | Endpoint | Attacker | Result | Notes |
|---|---|---|---|---|
| Access /api/v1/auth/login | GET/POST | anon | 200 | Login form |
| Access /api/v1/auth/me | GET | anon | 401 | Unauthenticated |
| Access /api/v1/users/* | GET | anon | 403/404 | Correct denial |
| Access /api/v1/classes/* | GET | anon | 403/404 | Correct denial |
| Access /api/v1/stages/* | GET | anon | 403/404 | Correct denial |
| Access /api/v1/attendances/* | GET | anon | 403/404 | Correct denial |
| Access /api/v1/points/* | GET | anon | 403/404 | Correct denial |
| Access /api/v1/profile | GET | anon | 405 | PUT only |
| Access /api/v1/qr/invites | GET | anon | 401 | Unauthenticated |
| CORS headers | All origins | — | Only `http://localhost:3000` reflected | Evil origin not reflected |
| Debug/Artisan exposure | Various | anon | 403/404 | Correctly blocked |

**Conclusion:** Unauthenticated visitors are properly denied access to all protected resources.

---

## Cross-Church (Tenant B) Attack Testing

### Church 2 Role Accounts

| Role | Attacker | Church | Stage | Class | Key Findings |
|---|---|---|---|---|---|
| GS (gs.b) | gs.b@pentest.example | 2 | 4 | — | Church2-scoped access only |
| SA (sa.b) | sa.b@pentest.example | 2 | 4 | 6 | Stage4, Class6 scoped |
| SV (sv.b) | sv.b@pentest.example | 2 | 4 | 6 | Stage4/Class6 servant |
| MB (mb.b) | mb.b@pentest.example | 2 | 4 | 6 | Stage4/Class6 member |

**Cross-Church Findings:**
- gs.b cannot access church1 users/classes/stages: 403/404
- sa.b cannot access church1 resources: 403/404
- sv.b cannot access church1 resources: 403/404
- mb.b cannot access church1 resources: 403/404
- Cross-tenant data isolation: **CONFIRMED** working correctly

---

## Attack Summary by Category

| Category | Roles Tested | Findings | Severity |
|---|---|---|---|
| **Privilege Escalation** | GS, AA, SA, SV, MB | None successful | Informational |
| **Cross-Stage Access** | All roles | Properly blocked except servant info leak | High |
| **Cross-Tenant Access** | All roles | Properly isolated (Church 1 vs 2) | High |
| **IDOR** | Member, Servant, SA, AA | 403/404 on foreign records | Mostly secure |
| **Profile Modification** | Servant (200), Member (403), AA/SA (scoped) | Role-appropriate | Medium |
| **Points Manipulation** | All roles | 422 "not in your scope" | Secure |
| **QR Invite Abuse** | All roles | Role-based type restrictions | Secure |
| **Password Reset** | GS, AA, SA | Can list/approve own church | Secure |
| **Feedback Submission** | All authenticated | Submit-only, no access to others' | Secure |
| **Information Disclosure** | Servant, AA | `/users/servants` leak | **Confirmed** |

---

## Key Findings by Role

| Role | Critical | High | Medium | Low | Info |
|---|---|---|---|---|---|
| platform_admin | 0 | 0 | 0 | 0 | Boundary verification |
| admin (GS) | 0 | 0 | 0 | 0 | Church-level scoping |
| assistant_admin | 0 | 0 | 0 | 0 | Stage-scoped ops |
| stage_admin | 0 | 0 | 0 | 0 | Stage isolation |
| stage_secretary | 0 | 0 | 0 | 0 | Restricted access |
| **servant** | **0** | **1 (XSS)** | **1 (info leak)** | 0 | Profile update ability |
| **member** | **0** | **0** | **0** | 0 | **Fully restricted** |
| unauthenticated | 0 | 0 | 0 | 0 | **Completely blocked** |

---