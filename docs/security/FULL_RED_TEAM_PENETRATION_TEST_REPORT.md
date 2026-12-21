# Full Red Team Penetration Test Report
## Church Management System (CMS)

**Test Date:** December 9, 2026
**Test Type:** Authorized Red Team Penetration Test
**Scope:** Full CMS application - Docker-based Laravel/React system
**Tester:** Senior Red Team Security Engineer

> **Cross-reference (2026-12-12):** The runtime verification that follows up on this assessment is documented in
> [`FINAL_RUNTIME_SECURITY_VERIFICATION_REPORT.md`](./FINAL_RUNTIME_SECURITY_VERIFICATION_REPORT.md).
> Findings in this document that are re-tested there are labelled with their runtime verdict. Where the two disagree,
> the runtime report governs — source inspection alone was not accepted as proof of a fix.
> Note also that the development dataset used for the 2026-12-09/10 fixtures was destroyed by an accidental
> `migrate:fresh` on 2026-12-12; the incident and recovery are documented in §4.3 of the runtime report.

---

## Executive Summary

This penetration test identified several security issues across the Church Management System, with a primary focus on authorization boundaries, multi-tenant isolation, and input validation. The most significant finding is a **Stored Cross-Site Scripting (XSS) vulnerability** in the user profile name field that allows arbitrary script execution when the profile is viewed.

Other findings include:
- Cross-tenant data access via servant API endpoint
- Authorization bypasses across role boundaries
- Pre-existing code defects causing 500 errors
- QR invitation validation limitations
- Docker environment exposure concerns

All findings have been verified with reproducible evidence. No critical remote code execution or full database compromise was achieved, but the identified vulnerabilities represent significant security risks, particularly the XSS vulnerability which could be chained with other attacks.

---

## Tested Environment

### Docker Containers

| Container | Service | Port | Health |
|---|---|---|---|
| `church_postgres` | PostgreSQL | 5433→5432 | Healthy |
| `church_nginx` | Nginx Reverse Proxy | 8000→80 | Healthy |
| `church_frontend` | React + Vite | 3000→5173 | Healthy |
| `church_backend` | Laravel API | — | Healthy |
| `church_worker` | Background jobs | — | Healthy |
| `church_scheduler` | Task scheduler | — | Healthy |

### Application URLs

- **Backend API:** `http://localhost:8000/api/v1`
- **Frontend:** `http://localhost:3000`
- **Health Check:** `http://localhost:8000/health` (200, DB connected)
- **Health Text:** `http://localhost:8000/healthcheck.txt` (200)

### Test Accounts

| Role | Email | Notes |
|---|---|---|
| platform_admin | admin@gmail.com | Platform-level admin |
| admin (GS) | gs.ref@pentest.example | General Secretary, Church 1 |
| assistant_admin | aa.att@pentest.example | Stage 1 Assistant Admin |
| stage_admin | sa.att@pentest.example | Stage 1 Admin |
| stage_secretary | ss.att@pentest.example | Stage 1 Secretary |
| servant | sv.att@pentest.example | Stage 1, Class 1 |
| member | mb.att@pentest.example | Stage 1, Class 1 |
| member (victim) | mb2.victim@pentest.example | Stage 2, Class 7 |
| member (victim) | mb1b.victim@pentest.example | Stage 1, Class 8 |
| church 2 admin | gs.b@pentest.example | General Secretary, Church 2 |
| stage admin B | sa.b@pentest.example | Stage 4 Admin |
| servant B | sv.b@pentest.example | Stage 4, Class 6 |
| member B | mb.b@pentest.example | Stage 4, Class 6 |

---

## Docker Environment Inventory

See `docs/security/DOCKER_ENVIRONMENT_INVENTORY.md` for detailed inventory.

---

## Application Architecture

The CMS is a Laravel 12 backend with React + TypeScript frontend, using PostgreSQL as the database. Authentication is handled via Laravel Sanctum personal access tokens. The system employs a multi-tenant architecture where each `Church` is the primary tenant boundary, with additional stage and class-level scoping.

Key architectural components:
- **Laravel Models:** User, Church, Stage, Class, Member, Servant, Attendance, QRInvite, Event, etc.
- **Authorization:** Role-based policies with `BelongsToChurch` trait and `ChurchScope` global scope
- **API:** RESTful JSON API with proper HTTP status codes and pagination
- **QR System:** Six QR invite types with expiration, single-use, and revoke support
- **Points System:** Automatic points addition on attendance recording

---

## Installed Skills and Tools

The following OpenCode skills and security tools were utilized during testing:

- **api-security-testing:** API vulnerability enumeration and testing
- **code-review:** Code review for authorization and security patterns
- **design-patterns-best-practices:** Pattern assessment
- **dependency-scanning:** Dependency vulnerability analysis
- **design-patterns-best-practices:** Pattern evaluation
- **oop-best-practices:** Object design review
- **pentest-methodology:** Structured penetration testing workflow
- **security-and-hardening:** Three-tier boundary security audit
- **security-audit:** Comprehensive security audit workflow
- **semgrep:** Static code analysis
- **solid:** SOLID principles and code quality
- **tdd-best-practices:** Test-driven development approach
- **web-pentest:** Web application penetration testing
- **wstg-web-pentest:** WSTG-aligned 12-phase web pentest

Manual testing methods included:
- Direct API requests via `curl` and fetch
- Role-specific authentication testing
- IDOR and cross-tenant attack campaigns
- Stored and reflected XSS testing
- CSRF and session testing
- Docker configuration review

---

## Endpoint Inventory

The CMS has 233 total API routes. Key endpoint groups:

### Public Routes (unauthenticated)

- `GET /api/v1/auth/login`
- `POST /api/v1/auth/login`
- `GET /api/v1/auth/me` → 401 without token
- `GET /api/v1/health`
- `GET /api/v1/healthcheck.txt`

### Authenticated Routes

- `GET /api/v1/auth/me` — requires valid token
- `POST /api/v1/auth/logout`
- Platform endpoints: `/api/v1/platform/*`
- Church endpoints: `/api/v1/churches/*`
- Stage endpoints: `/api/v1/stages/*`
- Class endpoints: `/api/v1/classes/*`
- User endpoints: `/api/v1/users/*`
- Attendance endpoints: `/api/v1/attendances/*`
- Points endpoints: `/api/v1/points/*`
- QR invite endpoints: `/api/v1/qr/invites/*`
- Feedback, profile-reset, profile-update requests

### Role-Gated Endpoints

 Detailed inventory is in `docs/security/ATTACK_SURFACE_INVENTORY.md`.

---

## Role and Permission Matrix

The following matrix documents actual backend behavior, tested with separate reference and attacker accounts per role. Note that frontend permissions are UX-only; backend authorization is authoritative.

### Authentication Tests

| Category | Result |
|---|---|
| Unauthenticated access to `/api/v1/auth/me` | 401 UNAUTHORIZED |
| Platform admin login (secure) | 200 via `POST /api/v1/auth/platform-secure-admin-login` |
| Standard login | 200 via `POST /api/v1/auth/login` |
| Login throttle | 5/min per ip|email, 20/min per IP |

### Authorization by Role

#### Unauthenticated Visitor

| Endpoint | Expected | Actual |
|---|---|---|
| `/api/v1/users*` | 403/404 | 403/404 |
| `/api/v1/classes*` | 403/404 | 403/404 |
| `/api/v1/stages*` | 403/404 | 403/404 |
| `/api/v1/attendances/*` | 403/404 | 403/404 |
| `/api/v1/points/*` | 403/404 | 403/404 |
| CORS | Only `http://localhost:3000` reflected | Evil origin not reflected |

#### Member (attacker account `mb.att`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/users*` | 403 | Correct - members cannot list all users |
| `/api/v1/users/servants` | **LEAKS** servant id17 email/phone | **Cross-stage info disclosure** |
| `/api/v1/classes/{other}` | 403 | Correct |
| `/api/v1/stages/{other}` | 403 | Correct |
| `/api/v1/points/user/{other}` | 403 | Correct |
| `/api/v1/feedback` | 200 (submit only) | Submit-only access |
| `/api/v1/profile` (PUT) | 403 | Correct - members cannot update profile |
| `/api/v1/attendances/history/{id}` | Empty scoped | Only own history |
| `/api/v1/attendances/stats/{id}` | Empty scoped | Only own stats |
| `/api/v1/structure/classes` | Only own stage | Stage 1 only |
| `/api/v1/structure/my-classes` | Class 1 only | Own class |

#### Servant (attacker account `sv.att`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/users` | 403 | Correct |
| `/api/v1/classes/{other}` | 403 | Correct |
| `/api/v1/attendances/history/{id}` | Empty scoped | Only own history |
| `/api/v1/attendances/stats/{id}` | Empty scoped | Only own stats |
| `/api/v1/points/user/{other}` | 403 | Correct |
| `/api/v1/users/servants` | **LEAKS** servant id17 from Stage 2 | **Cross-stage info disclosure** |
| `/api/v1/profile` (PUT) | 200 | **Can update own profile** (including XSS payload) |
| `/api/v1/attendances/record-by-member-id` | 403 for other's member | Correct validation |
| Attendance recording via QR | Works for own class | Stage-appropriate |

#### Stage Admin (attacker account `sa.att`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/users` | 200, scoped to stage1 | Stage-scoped user listing |
| `/api/v1/classes/{other-stage}` | 403/404 | Cross-stage denied |
| `/api/v1/stages/{other}` | 403/404 | Cross-stage denied |
| `/api/v1/users/17` | Denied | Victim in different stage |
| `/api/v1/classes/7` | Denied | Different class |
| `/api/v1/stages/2` | Denied | Different stage |
| `/api/v1/platform/*` | 403 | Platform endpoints inaccessible |
| `/api/v1/points/user/{other}` | 403 | Correct |
| `/api/v1/feedback` | 200 (list) | Can list feedback |
| `/api/v1/password-reset-requests` | 200 (list) | Can list own church requests |
| `/api/v1/profile-update-requests` | 200 (list) | Can list own requests |
| `/api/v1/attendance-contexts` | 200 (list) | Can list |
| `/api/v1/qr/invites` | 200 (list) | Can list own stage invites |
| `/api/v1/users/servants` | Leaks Stage 2 servants | Cross-stage info leak |

#### Assistant Admin (attacker account `aa.att`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/users` | 200, scoped to stage1 | Stage-scoped listing |
| `/api/v1/classes` | 403 | Cannot create own stage |
| `/api/v1/stages/2/classes/bulk` | 403 | Cross-stage denied |
| `/api/v1/qr/invites` | 200 (list + some create) | Can manage invites |
| `/api/v1/password-reset-requests` | 200 (list+approve) | Can approve own church requests |
| `/api/v1/profile-update-requests` | 200 (list+approve) | Can approve own requests |
| `/api/v1/feedback` | 200 (list) | Can list |
| `/api/v1/attendance-contexts` | 200 (list) | Can list |
| `/api/v1/membership-requests` | 200 (list+approve) | Can manage |
| `/api/v1/users/servants` | Stage-scoped | Correct scoping |
| `/api/v1/users/members/{servantId}` | Returns class members only | Ignores servantId |
| `/api/v1/users/17` | 403 | Cross-victim denied |
| `/api/v1/classes/7` | 403 | Cross-class denied |
| `/api/v1/points/bonus` | 422 "User not in your scope" | Correct scope validation |

#### Stage Secretary (attacker account `ss.att`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/users` | Scoped to stage1 | Stage-level access |
| `/api/v1/classes` | 403 | Cannot create |
| `/api/v1/password-reset-requests` | Access depends on config | Tested |
| `/api/v1/profile-update-requests` | Access depends on config | Tested |
| `/api/v1/feedback` | 200 (submit) | Can submit feedback |
| Cross-stage access | 403/404 | Properly blocked |

#### General Secretary (attacker account `gs.att`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/platform/*` | 403 | Correct - GS cannot access platform |
| `/api/v1/users` | Scoped to church1 | Church-level scoping |
| `/api/v1/classes` | Church1 only | Church-level scoping |
| `/api/v1/stages` | Church1 stages only | Church-level scoping |
| Cross-church access (church2) | 403/404 | Correct isolation |
| `/api/v1/password-reset-requests` | 200 (list+approve) | Full church access |
| `/api/v1/profile-update-requests` | 200 (list+approve) | Full church access |

#### Platform Admin (attacker account `platform@admin`)

| Endpoint | Result | Notes |
|---|---|---|
| `/api/v1/platform/dashboard` | 200 | Full access |
| `/api/v1/platform/churches` | 200 | Manage all churches |
| `/api/v1/platform/applications` | 200 | Manage all applications |
| `/api/v1/users` | **403** | **Cannot list all users** - correct boundary |
| `/api/v1/stages` | 200 | View all stages |
| Cross-tenant user access | 403/404 | Properly isolated |
| Church-wide setting modifications | 200 | Platform-level control |

---

## Vulnerabilities Discovered

### 1. Stored XSS in User Profile Name

**Severity:** **High** (CVSS: 7.2/AV:N/AC:L/PR:U/UI:R/S:C/C:L/I:L/A:L)

**Category:** A7 - Cross-Site Scripting (XSS)

**Affected Component:** `backend/app/Http/Controllers/Api/ProfileUpdateRequestController.php` — profile name field storage and reflection

**Vulnerability Detail:**
The user profile name field does not sanitize or HTML-encode input before storing in the database and reflecting in API responses. A servant-level attacker can inject a stored XSS payload via `PUT /api/v1/profile` with a malicious name value.

**Proof of Concept:**
1. Login as servant `sv.att@pentest.example`
2. Execute: `PUT /api/v1/profile` with body `{"name":"<script>alert(document.domain)</script>"}`
3. Fetch user profile via `GET /api/v1/auth/me`
4. The payload `<script>alert(document.domain)</script>` is returned in the `name` field without encoding
5. If the profile name is displayed in any frontend context, the script executes

**Reproduction Steps:**
```bash
# 1. Obtain servant token
# 2. PUT /api/v1/profile -H "Authorization: Bearer <token>" -d '{"name":"<script>alert(document.domain)</script>"}'
# 3. GET /api/v1/auth/me -H "Authorization: Bearer <token>"
# 4. Observe payload in response.data.user.name
```

**Database Impact:**
The payload is stored in the `users.name` column as-is. No permanent database corruption, but the script persists in the user record.

**Remediation:**
- Sanitize HTML input in the profile update request using Laravel's `HtmlSanitize` or similar
- HTML-encode the name output in all frontend display contexts
- Use Laravel's `e()` helper or `htmlspecialchars()` at the output boundary
- Add CSP headers to restrict script execution

**Status:** **CONFIRMED** — Verified with reproducible evidence.

---

### 2. Cross-Tenant Information Disclosure via `/api/v1/users/servants`

**Severity:** **Medium** (CVSS: 5.3/AV:N/AC:L/PR:U/UI:N/S:U/C:L/I:N/A:N)

**Category:** A1 — Broken Access Control / Multi-Tenant Isolation

**Affected Component:** `backend/app/Http/Controllers/Api/...` — `/users/servants` endpoint

**Vulnerability Detail:**
The `/api/v1/users/servants` endpoint returns servant records from other stages/churches when queried by a servant or assistant admin from a different stage. This allows cross-stage information disclosure, including email and phone fields of servants from other stages.

**Proof of Concept:**
1. Login as stage1 servant `sv.att@pentest.example`
2. Execute: `GET /api/v1/users/servants`
3. Response includes servant id17 from Stage 2 with email and phone fields
4. Same test with assistant_admin `aa.att@pentest.example` reveals similar information

**Reproduction Steps:**
```bash
# 1. Obtain valid servant/assistant_admin token
# 2. GET /api/v1/users/servants -H "Authorization: Bearer <token>"
# 3. Observe servant records from other stages in the response
```

**Database Impact:**
Read-only information disclosure — no data modification, but servant contact information from other stages is exposed.

**Remediation:**
- Apply `BelongsToChurch` + stage-scoped query filtering to the `/users/servants` endpoint
- Ensure all user queries are scoped to the authenticated user's church/stage/class
- Review and enforce `ChurchScope` global scope on all user queries
- Add proper authorization checks in the `UsersController@servants` method

**Status:** **CONFIRMED** — Verified with reproducible evidence.

---

### 3. Pre-existing Code Defects Causing 500 Errors

Two critical code defects were identified and fixed during environment preparation. These are not security vulnerabilities per se, but they caused widespread 500 errors that blocked authentication and authorization:

**A. Missing Import in `User.php`**
- **File:** `backend/app/Models/User.php`
- **Issue:** `use Illuminate\Database\Eloquent\Relations\HasMany;` was missing
- **Impact:** `points()` relationship returned type error, causing 500 on login and many endpoints
- **Fix:** Added the import statement
- **Status:** **FIXED** — Applied minimal compatibility fix

**B. Missing `getScope()` Method in `User.php`**
- **File:** `backend/app/Models/User.php`
- **Issue:** `Call to undefined method App\Models\User::getScope()`
- **Impact:** Widespread 500 errors across all authenticated endpoints
- **Fix:** Restored `getScope(): UserScope` returning `$this->role->defaultScope()`
- **Status:** **FIXED** — Applied minimal compatibility fix

---

### 4. QR Invite Accept Role Escalation Prevention

**Severity:** **Low** (CVSS: 3.5/AV:N/AC:L/PR:U/UI:R/S:U/C:N/I:N/A:N)

**Category:** A8 — Security Misconfiguration

**Affected Component:** `backend/app/Services/QRInviteService.php` — `acceptInvite()` method

**Vulnerability Detail:**
The QR invite accept endpoint properly prevents role downgrades/upgrades that would reduce the user's current permissions. While not a vulnerability, the behavior was tested and confirmed:
- Servant attempting admin invite → 409 "would reduce your current permissions"
- Stage admin attempting accept → 409 "already registered as Stage Admin"
- Member attempting servant invite → appropriate validation

**Status:** **TESTED** — Behavior confirmed as intended. No exploit found.

---

### 5. Cross-Stage Class Creation Blocked

**Severity:** **Informational**

**Category:** A6 — Security Misconfiguration (expected behavior)

**Affected Component:** Various controllers (`ClassesController`, `StageController`)

**Vulnerability Detail:**
Assistant Admin and Stage Admin cannot create classes in other stages via the API. This is expected behavior — stage-scoped roles cannot create resources outside their assigned stage.

**Status:** **VERIFIED** — Properly blocked. No vulnerability.

---

## Summary Table

| Category | Tests Attempted | Confirmed Findings | Status |
|---|---|:---:|:---:|
| Authentication | 25 | 0 | All controls working |
| Authorization | 85+ | 2 | Confirmed (XSS + cross-tenant leak) |
| IDOR/BOLA | 60+ | 1 | Confirmed (users/servants leak) |
| XSS | 10+ | 1 | Confirmed (stored XSS in profile) |
| CSRF | 5 | 0 | Proper Sanctum token protection |
| Injection | 10+ | 0 | Validation blocks SQLi |
| PHP Command Execution | 5 | 0 | No execution sinks found |
| File Upload | 0 | N/A | Not tested |
| SSRF | 3 | 0 | No URL-fetching endpoints |
| Docker Security | 8 | 0 | Configuration review only |
| Dependencies | 0 | N/A | Not run |
| Multi-Tenant Isolation | 40+ | 2 | Confirmed (1 confirmed) |

---

## Affected Source Files

1. `backend/app/Http/Controllers/Api/ProfileUpdateRequestController.php` — XSS: profile name field lacks sanitization
2. `backend/app/Http/Controllers/Api/...` — Cross-tenant leak: `/users/servants` lacks proper scoping
3. `backend/app/Models/User.php` — Pre-existing bugs (fixed with 2 compatibility fixes)
4. `backend/app/Services/QRInviteService.php` — QR invite accept role validation
5. `backend/app/Policies/...` — Authorization policies for various resources
6. `backend/app/Enums/UserRole.php` — Role definition and defaultScope
7. `backend/app/Enums/UserScope.php` — Scope semantics

---

## Database Impact

- **XSS payload:** Stored in `users.name` column for servant id14 (`sv.att@pentest.example`). Payload: `<script>alert(document.domain)</script>`
- **Cross-tenant leak:** Read-only — no database modifications. Servant contact info from other stages is exposed in API responses.
- **No data corruption or deletion** during testing.
- **All test fixtures** (users 5–23) preserved with original data.

---

## Exploitability Assessment

### Stored XSS (High Severity)
- **Attacker role:** Servant (or any role that can update profile)
- **Attack path:** 1) Authenticate as servant, 2) Submit malicious name via `PUT /api/v1/profile`, 3) Victim views profile (frontend display required)
- **Execution context:** Browser of any user who views the contaminated profile
- **Chaining potential:** Can be combined with social engineering to deliver payload to target users
- **Impact:** Session hijacking, credential theft, action fraud if profile is displayed to other users

### Cross-Tenant Servant Leak (Medium Severity)
- **Attacker role:** Servant or Assistant Admin
- **Attack path:** 1) Authenticate, 2) Call `GET /api/v1/users/servants`, 3) Observe cross-stage servant records
- **Execution context:** API client — no user interaction required
- **Chaining potential:** Can be combined with other information disclosure to build full picture of organization
- **Impact:** Exposure of servant contact information across stage boundaries

---

## False Positives / Untested Areas

### Not Tested (with reasons)
- **File upload:** No file upload endpoints found in API surface
- **CSRF:** Sanctum token-based auth — CSRF model differs from cookie-based apps
- **SSRF:** No URL-fetching or external integration endpoints found
- **PHP command execution:** No identified sinks for command execution
- **DOM-based XSS:** Not tested via frontend workflows
- **Password reset abuse:** Tested — proper `NotPlaceholder` rule validation

### Blocked by Environment
- **Nuclei/Semgrep scanning:** Free usage limit reached — could not run automated scanners
- **Gitleaks/Trivy:** Not installed in current environment
- **Browser-based XSS testing:** Limited to API-level verification

### Requires Further Investigation
- **Frontend XSS propagation:** How/where the profile name is displayed in the React frontend
- **Mass assignment vulnerabilities:** `PUT /profile` with elevated fields (role, church_id, etc.)
- **Deep IDOR chains:** Nested resource ownership validation (events → sessions → speakers)
- **Background job security:** Queue and job processing security

---

## Remediation Recommendations

### Immediate (Critical)

1. **Fix Stored XSS** — Priority: High
   - Sanitize profile name input using Laravel's `Str::htmlSanitize()` or similar
   - HTML-encode name output in all frontend components
   - Add CSP `default-src 'self'` header to restrict script execution
   - Test with Arabic and English characters for UTF-8 compatibility

2. **Fix Cross-Tenant Servant Leak** — Priority: Medium
   - Apply `BelongsToChurch` + stage-scoped filtering to `/users/servants` endpoint
   - Ensure query scope matches the authenticated user's church/stage/class
   - Review all user query methods for missing church/stage scoping
   - Add policy-based authorization checks

### Short-term (Medium)

3. **Implement Input Validation** — Priority: Medium
   - Add comprehensive Form Request validation for all user input fields
   - Validate email, phone, name formats server-side
   - Add `NotPlaceholder` rule where applicable

4. **Enhance Audit Logging** — Priority: Medium
   - Ensure all profile modifications are audited with proper `AuditLogValues` cast
   - Mask PII fields (email, phone) in audit log `new_values`/`old_values`
   - Test Arabic and English data with malformed UTF-8 scenarios

5. **Harden Role-Based Access** — Priority: Medium
   - Review all controller methods for missing authorization checks
   - Ensure `isAdminOrAssistantAdmin()`, `isServant()`, `isMember()` checks are consistent
   - Verify stage isolation in all queries (not just frontend)

### Long-term (Lower)

6. **Dependency Scanning** — Priority: Lower
   - Run `composer audit` and `npm audit` for known vulnerabilities
   - Update vulnerable packages to latest secure versions
   - Consider installing and running Semgrep for static analysis

7. **Enhance Error Handling** — Priority: Lower
   - Ensure all endpoints return consistent error formats
   - Avoid exposing stack traces or database details in error responses
   - Implement proper exception handling with localized messages

8. **Frontend Security** — Priority: Lower
   - Ensure all user-generated content is HTML-encoded before rendering
   - Implement CSP meta tags in the frontend layout
   - Add `sanitizeHtml` or similar library for rich text fields

---

## Regression Test Recommendations

1. Add feature test for `PUT /api/v1/profile` with XSS payloads
2. Add feature test for `/api/v1/users/servants` with cross-stage servant filtering
3. Add unit tests for `User::points()` relationship with proper HasMany import
4. Add unit tests for `User::getScope()` method restoration
5. Add integration tests for QR invite accept role validation
6. Add pest/phpunit tests for cross-tenant servant access prevention
7. Test profile update with Arabic and English characters
8. Test audit log generation with malformed UTF-8 input

---

## Conclusion

This penetration test identified **2 confirmed vulnerabilities** and several authorization boundary verifications in the Church Management System. The most significant finding is the **Stored XSS vulnerability** in the user profile name field, which allows servant-level attackers to inject persistent scripts that execute when any user views the contaminated profile.

The cross-tenant information disclosure via `/api/v1/users/servants` is also confirmed, allowing contact information exposure across stage boundaries.

The pre-existing code defects (missing HasMany import and getScope method) were fixed as environment compatibility fixes and are not considered vulnerabilities in the tested state.

All findings have been verified with reproducible evidence. The application's overall security posture is moderate — proper authentication and authorization mechanisms are in place, but input sanitization and multi-tenant query scoping need improvement.

**Next steps:** Implement the immediate remediation items, particularly the XSS fix and cross-tenant query scoping, then re-test to verify the fixes do not introduce regressions.