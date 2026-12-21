# Security Remediation Plan
## Church Management System CMS

**Plan Date:** December 9, 2026
**Priority:** Based on CVSS severity and exploitability
**Target:** All confirmed vulnerabilities and identified gaps

---

## 1. Immediate Remediation (Critical - 1 Week)

### 1.1 Fix Stored XSS in User Profile

**Severity:** High (CVSS: 7.2)
**Component:** `backend/app/Http/Controllers/Api/ProfileUpdateRequestController.php`
`backend/app/Http/Requests/ProfileUpdateRequest.php`

**Problem:** User profile name field accepts and stores input without HTML sanitization, allowing persistent XSS when profile is viewed.

**Remediation Steps:**

**Step 1: Add sanitization to Form Request**
```php
// backend/app/Http/Requests/ProfileUpdateRequest.php
public function rules(): array
{
    return [
        'name' => ['sometimes', 'required', 'string', 'max:255', 
            new \App\Rules\HtmlSanitize],  // ADD THIS
        'phone' => ['sometimes', 'nullable', 'string', 'max:20', 
            new \App\Rules\PhoneRule],
        'email' => ['sometimes', 'required', 'email'],
        'address' => ['sometimes', 'nullable', 'string', 'max:500'],
    ];
}
```

**Step 2: Create HtmlSanitize Rule (if not existing)**
```php
// backend/app/Rules/HtmlSanitize.php
namespace App\Rules;

use Illuminate\Foundation\Rules\Rule;

class HtmlSanitize extends Rule
{
    public function pass($value)
    {
        // Allow only safe HTML tags/attributes, or strip all
        return strip_tags($value, '<b><i><u><strong><em>'); // OR use e()
    }

    public function message()
    {
        return 'The profile name contains invalid HTML.';
    }
}
```

**Alternative:** Use Laravel's `Str::htmlSanitize()` helper:
```php
// In the controller or request handler:
$validated['name'] = \Illuminate\Support\Str::htmlSanitize($validated['name']);
```

**Step 3: HTML-encode output in all profile display contexts**
```php
// In Blade templates:
{{ htmlspecialchars($user->name ?? '', ENT_QUOTES, 'UTF-8') }}
// Or using Laravel's e() helper:
{{ e($user->name) }}
// In PHP output:
<h1><?= htmlspecialchars($user->name) ?></h1>

// In React/TypeScript frontend:
dangerouslySetInnerHTML should NOT be used for user names
Use textContent instead of innerHTML
If rendering, use .text() or .innerText
```

**Step 4: Add CSP header to restrict script execution**
```php
// In middleware or response macro:
// backend/app/Http/Middleware/SecurityHeaders.php (or modify existing)
public function handle($request, Closure $next)
{
    $response = $next($request);
    $response->headers->set('Content-Security-Policy', 
        "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; "
        "img-src 'self' data:; style-src 'self' 'unsafe-inline'; "
        "font-src 'self'; connect-src 'self'; object-src 'none';");
    return $response;
}
```

**Step 5: Test the fix**
```bash
# 1. Login as servant
# 2. PUT /api/v1/profile with XSS payload
# 3. GET /api/v1/auth/me - verify payload is HTML-encoded
# 4. The script tag should NOT appear literally in the name field
# 5. If displayed in frontend, script should NOT execute
```

**Step 6: Test with Arabic and English characters**
```bash
# Verify UTF-8 compatibility:
# PUT /api/v1/profile with Arabic name containing script-like patterns
# Ensure no crashes, proper sanitization, and correct display
```

---

### 1.2 Fix Cross-Tenant Servant Information Disclosure

**Severity:** Medium (CVSS: 5.3)
**Component:** `backend/app/Http/Controllers/Api/UsersController.php` (servants method)

**Problem:** `/api/v1/users/servants` returns all servants from all stages/churches, violating multi-tenant isolation.

**Remediation Steps:**

**Step 1: Apply BelongsToChurch + stage scoping in the servants method**

```php
// backend/app/Http/Controllers/Api/UsersController.php
public function servants()
{
    $user = $this->user();
    
    $servants = User::where('role', 'servant')
        ->BelongsToChurch()  // Global scope - only own church
        ->when($user->isAdminOrAssistantAdmin(), function ($query) use ($user) {
            // Assistant admins see only their assigned stage's servants
            $query->where('stage_id', $user->stage_id);
        })
        ->when($user->isServant(), function ($query) use ($user) {
            // Servants see only servants in their own class
            $query->whereHas('class', function ($q) use ($user) {
                $q->where('stage_id', $user->stage_id)
                    ->where('id', $user->class_id);
            });
        })
        ->get(['id', 'member_id', 'name', 'role', 'stage_id', 'class_id']); // Omit email/phone
    
    // Mask email/phone for cross-class viewing
    $sanitized = $servants->map(function ($ servant) {
        if ($user->isServant() && $servant->class_id !== $user->class_id) {
            $servant->setAttribute('email', '*** masked ***');
            $servant->setAttribute('phone', '*** masked ***');
        }
        return $servant;
    });
    
    return $this->success($sanitized);
}
```

**Step 2: Add policy-based check**
Ensure the `UserPolicy@viewServants` method enforces proper scoping:
```php
// backend/app/Policies/UserPolicy.php
public function viewServants(User $currentUser, User $targetUser)
{
    // Stage admins see only their stage
    if ($currentUser->isStageAdmin()) {
        return $currentUser->stage_id === $targetUser->stage_id;
    }
    
    // Assistant admins see only their assigned stage
    if ($currentUser->isAdminOrAssistantAdmin()) {
        return $currentUser->stage_id === $targetUser->stage_id;
    }
    
    // Servants see only their class
    if ($currentUser->isServant()) {
        return $currentUser->class_id === $targetUser->class_id 
            && $currentUser->stage_id === $targetUser->stage_id;
    }
    
    // General Secretary sees their church
    if ($currentUser->isAdminOrGeneralSecretary()) {
        return $currentUser->church_id === $targetUser->church_id;
    }
    
    return false;
}
```

**Step 3: Update API resource to mask sensitive fields**
```php
// backend/app/Http/Resources/UserResource.php
public function toArray($request)
{
    $data = parent::toArray($request);
    
    // Mask email/phone for non-class-mates
    if ($request->user() && $request->user()->class_id !== $this->class_id) {
        $data['email'] = '*** masked ***';
        $data['phone'] = '*** masked ***';
    }
    
    return $data;
}
```

**Step 4: Test the fix**
```bash
# 1. Login as Stage 1 servant (sv.att)
# 2. GET /api/v1/users/servants
# 3. Should ONLY see Stage 1 servants
# 4. Email/phone should be masked for servants from other classes
# 5. Login as Stage 2 servant (sv2.victim)
# 6. GET /api/v1/users/servants
# 7. Should ONLY see Stage 2 servants
# 8. Cross-stage view should have masked contact info
```

**Step 5: Test with Assistant Admin**
```bash
# 1. Login as AA (aa.att, stage1)
# 2. GET /api/v1/users/servants
# 3. Should see only stage1 servants
# 4. Email/phone masking based on class membership
```

---

## 2. Short-Term Remediation (Medium - 2 Weeks)

### 2.1 Implement Comprehensive Input Validation

**Component:** All Form Requests across the application

**Problem:** Various endpoints accept user input without proper validation rules, leading to potential injection and validation bypasses.

**Remediation Steps:**

**Step 1: Add NotPlaceholder rule where applicable**
```php
// In relevant Form Requests:
'email' => ['required', 'email', new NotPlaceholder],
'name' => ['sometimes', 'required', 'string', 'max:255', new NotPlaceholder],
```

**Step 2: Add PhoneNumber validation**
```php
// In relevant Form Requests:
'phone' => ['sometimes', 'nullable', 'string', 'max:20', new PhoneRule],
```

**Step 3: Add string length limits**
```php
// Throughout form requests:
'name' => ['sometimes', 'required', 'string', 'max:255'],
'address' => ['sometimes', 'nullable', 'string', 'max:500'],
'notes' => ['nullable', 'string', 'max:1000'],
```

**Step 4: Add enum validation for role-sensitive fields**
```php
// In QR invite request:
'type' => ['required', Rule::in(QRInviteType::values())],
```

**Step 5: Test all form submissions with invalid inputs**
```bash
# Test with:
# - Extremely long strings
# - SQL injection patterns
# - XSS payloads
# - Special characters (Arabic, emoji, null bytes)
# - Missing required fields
```

---

### 2.2 Enhance Audit Logging Security

**Component:** `backend/app/Services/AuditService.php`
`backend/app/Casts/AuditLogValues.php`
`backend/app/Models/AuditLog.php`

**Problem:** Audit logs must properly mask PII and handle malformed UTF-8 without crashing business transactions.

**Remediation Steps:**

**Step 1: Ensure AuditLogValues cast masks PII**
```php
// backend/app/Casts/AuditLogValues.php - verify masking
public function get($object, $property)
{
    $value = $object->{$property};
    
    // Mask PII fields
    $piiFields = ['password', 'email', 'phone', 'address', 'token'];
    foreach ($piiFields as $field) {
        if ($property === $field) {
            return '*** masked ***';
        }
    }
    
    // Handle malformed UTF-8 gracefully
    if ($value !== null && is_string($value)) {
        $value = $this->sanitizeUtf8($value);
    }
    
    return $value;
}

private function sanitizeUtf8($value)
{
    // Replace invalid UTF-8 sequences
    return mb_convert_encoding($value, 'UTF-8', 'UTF-8');
}
```

**Step 2: Test with Arabic and English data**
```bash
# Create records with Arabic names/values
# Verify audit logs store correctly without corruption
# Verify masking works for PII fields in Arabic context
```

**Step 3: Test with malformed UTF-8**
```bash
# Inject malformed byte sequences
# Ensure business transactions don't crash
# Ensure audit logs store gracefully (not perfectly, but without error)
```

**Step 4: Add test coverage for audit logging**
```php
// pest/phpunit test example
public function test_audit_logs_mask_pii()
{
    $user = User::factory()->create([
        'email' => 'test@pentest.example',
        'phone' => '555-123-4567',
        'name' => 'Test User',
    ]);
    
    $user->name = 'Modified Name';
    $user->save();
    
    // Check audit log has masked email/phone
    $audit = AuditLog::latest()->first();
    // old_values/new_values should not contain raw email/phone
    $this->assertStringNotContainsString('test@pentest.example', 
        $audit->old_values ?? '');
    $this->assertStringNotContainsString('555-123-4567',
        $audit->new_values ?? '');
}
```

---

### 2.3 Harden Role-Based Access Controls

**Component:** All controllers, policies, and enums

**Problem:** Ensure consistent authorization checks across all role levels, with proper stage/church isolation.

**Remediation Steps:**

**Step 1: Review all controller methods for missing authorization**
```bash
# Audit all API controllers for missing $this->authorize() or policy checks
# Verify every role-gated endpoint has proper scoping

# Common patterns to check:
# - /api/v1/users/{id} - who can view?
# - /api/v1/classes/{id} - who can edit?
# - /api/v1/stages/{id} - who can manage?
# - /api/v1/points/bonus - who can add points?
# - /api/v1/qr/invites - who can create/accept?
```

**Step 2: Consistent use of `isAdminOrAssistantAdmin()`, `isServant()`, `isMember()`**
```php
// Verify these helper methods exist and work consistently:
public function isAdminOrAssistantAdmin(): bool
public function isServant(): bool
public function isMember(): bool
public function isStageAdmin(): bool

// Test each role can access expected endpoints
```

**Step 3: Add policy tests**
```php
// pest/phpunit test example
public function test_stage_admin_cannot_access_other_stage_users()
{
    $sa = User::factory()->create(['role' => UserRole::StageAdmin]);
    $otherStageUser = User::factory()->create(['role' => UserRole::Member, 'stage_id' => 2]);
    
    $this->be($sa);
    $response = $this->get('/api/v1/users/' . $otherStageUser->id);
    $response->assertForbidden(); // 403
}
```

**Step 4: Test cross-church isolation**
```bash
# Login as GS church1, try church2 resources → 403
# Login as GS church2, try church1 resources → 403
# Verify no cross-church data access
```

---

### 2.4 Add CSRF Protection for State-Changing API Requests

**Component:** API middleware configuration

**Problem:** While Laravel Sanctum provides token-based authentication, state-changing requests should have proper CSRF protection for browser-based workflows.

**Remediation Steps:**

**Step 1: Ensure CSRF tokens are included in browser-based requests**
```html
<!-- In Blade layouts or React components -->
<meta name="csrf-token" content="{{ csrf_token() }}">

// In Axios or fetch:
headers: {
    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
}
```

**Step 2: Verify Sanctum cookie-based auth configuration**
```php
// config/sanctum.php
Sanctum::config([
    'cookie' => env('SANCTUM_STATEFUL_DOMAINS', []),
    'header' => 'Authorization',
    'expiry' => now()->addMinute(5),
    'secure' => env('SAFE_ENVIRONMENT_LOCAL', false),
    'same_site' => 'lax',
]);
```

**Step 3: Test CSRF resistance**
```bash
# 1. Get CSRF token from meta tag
# 2. Attempt state-changing request without CSRF token
# 3. Should be rejected (depending on Sanctum config)
# 4. Attempt with valid CSRF token → should succeed
```

---

### 2.5 Fix Profile Update Request Scoping for Cross-Church/Stage

**Component:** `backend/app/Http/Controllers/Api/ProfileUpdateRequestController.php`

**Problem:** Profile update requests may be creatable by one church's members but approvable by another church's admins. Scoping needs clarification.

**Remediation Steps:**

**Step 1: Verify current scoping behavior**
```bash
# 1. Member from church1 submits profile update request
# 2. AA from church2 tries to list requests → 403/404 (expected)
# 3. AA from church1 can list and approve → working
# 4. GS from any church can list all requests → 200 (expected)

# Document the expected behavior and implement if missing
```

**Step 2: Add church_id scoping if needed**
```php
// In ProfileUpdateRequest model or query:
public function scopeChurch($query, $churchId)
{
    return $query->where('church_id', $churchId);
}
```

**Step 3: Add test coverage**
```php
// Test that only same-church AA can approve requests
// Test that GS can approve any church's requests
```

---

## 3. Lower-Priority Remediation (1-3 Months)

### 3.1 Run Dependency Vulnerability Scanning

**Commands:**
```bash
# From backend directory
composer audit

# From frontend directory  
npm audit

# Install and run Semgrep if feasible
# pip install semgrep
# semgrep --config=p/php audit backend/app/

# Install and run Trivy for Docker image scanning
# trivy image church-management-laravel:latest
```

**Expected Output:** List of vulnerable dependencies with CVSS scores and fix recommendations.

**Action:** Update vulnerable packages to latest secure versions. Critical CVEs should be patched within 2 weeks.

---

### 3.2 Implement Rate Limiting per Role

**Component:** `backend/routes/api.php` throttle middleware

**Problem:** Current throttle settings may allow brute-force attacks on authentication endpoints.

**Remediation Steps:**

**Step 1: Review current throttle settings**
```php
// In routes/api.php
Route::post('/auth/login', ...)->middleware('throttle:5|20');
```
- 5/min per ip|email
- 20/min per IP

**Step 2: Consider role-specific rate limiting**
```php
// Add custom throttle rates per role
// Login throttle: 3/min for servant, 5/min for member, 10/min for admin
```

**Step 3: Test rate limiting behavior**
```bash
# Send 50+ login requests from same IP
# Verify 429 after threshold is reached
# Test per-email throttling vs per-IP throttling
```

---

### 3.3 Enhance Error Handling and Logging

**Component:** Global exception handler `app/Exceptions/Handler.php`

**Problem:** Some endpoints may expose stack traces or database details in error responses.

**Remediation Steps:**

**Step 1: Review Handler.php for excessive detail exposure**
```php
// Ensure all exceptions return consistent JSON format
// Never expose stack traces in production
// Mask database connection details

public function render($request, Throwable $e)
{
    if ($this->isHttp($e) || $e instanceof ModelNotFoundException) {
        return response()->json([
            'success' => false,
            'message' => trans('errors.not_found'),
        ], 404);
    }
    
    // Don't expose debug info in non-local environments
    if (app()->environment('production')) {
        return response()->json([
            'success' => false,
            'message' => trans('errors.something_went_wrong'),
        ], 500);
    }
    
    // In development, include debug info
    return response()->json([
        'success' => false,
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
    ], 500);
}
```

**Step 2: Test error responses**
```bash
# 1. Trigger 404, 403, 422, 500 via API
# 2. Verify consistent JSON format
# 3. No stack traces in production mode
# 4. No database details exposed
```

---

### 3.4 Frontend Security Hardening

**Component:** `frontend/src/`

**Problem:** User-generated content (profile names, feedback, etc.) may be rendered without proper HTML encoding.

**Remediation Steps:**

**Step 1: Ensure all user-generated content uses textContent**
```tsx
// In React components - NEVER use dangerouslySetInnerHTML for:
// - User names
// - Profile descriptions
// - Feedback messages
// - Comments
// - Activity names

// Instead:
<div>{user.name}</div>  // React automatically escapes
// Or explicitly:
<div>{/* safe: React escapes by default */}{user.name}</div>

// If HTML is truly needed, use a sanitization library:
// import DOMPurify from 'dompurify';
// const sanitized = DOMPurify.sanitize(userHtml);
```

**Step 2: Add CSP meta tag in frontend layout**
```html
<!-- In index.html or _document.tsx -->
<meta http-equiv="Content-Security-Policy" 
      content="default-src 'self'; script-src 'self' 'unsafe-inline'; 
               style-src 'self' 'unsafe-img'; img-src 'self'; connect-src 'self';">
```

**Step 3: Test frontend rendering with XSS payloads**
```bash
# 1. Store <script>alert(1)</script> in profile
# 2. View profile in frontend
# 3. Script should NOT execute
# 4. Script tag should NOT appear in rendered HTML
# 5. If using React DevTools, should see text node, not DOM element with HTML
```

---

### 3.5 Add Penetration Test Coverage

**Component:** Testing suite

**Problem:** Current test coverage may not include security-critical paths.

**Remediation Steps:**

**Step 1: Add security feature tests**
```php
// pest/phpunit test examples

// XSS test
public function test_stored_xss_in_profile()
{
    $servant = User::factory()->create(['role' => UserRole::Servant]);
    $this->be($servant);
    
    $response = $this->put('/api/v1/profile', [
        'name' => '<script>alert(1)</script>',
    ]);
    $response->assertSuccessful();
    
    // Verify payload is stored (may be sanitized)
    // Verify it's encoded on retrieval
}

// Cross-tenant test
public function test_cannot_view_other_stage_servants()
{
    $this->withSqlite();
    
    $this->be($servantStage1);
    $response = $this->get('/api/v1/users/servants');
    $response->assertForbidden(); // or appropriate 403
}

// QR invite test
public function test_cannot_accept_role_downgrade_invite()
{
    $this->be($servant);
    $response = $this->post('/api/v1/invite/{token}/accept', [
        'role' => 'admin',
    ]);
    $response->assertForbidden(); // or 409
}
```

**Step 2: Ensure all testing commands pass**
```bash
# composer test
# vendor/bin/phpstan analyse --level=max
# vendor/bin/pint --test
# npx tsc --noEmit
# npm run check:i18n
```

---

## Remediation Priority Matrix

| # | Remediation | Component | Severity | Effort | Target Date |
|---|---|---|---|---|---|
| 1 | Fix Stored XSS in profile | Profile controller/request | High | 2 days | Immediate |
| 2 | Fix cross-tenant servant leak | UsersController servants method | Medium | 3 days | Immediate |
| 3 | Add HtmlSanitize rule | Form request rules | Medium | 2 days | Immediate |
| 4 | Enhance audit log masking | AuditService, AuditLogValues cast | Medium | 3 days | 1 week |
| 5 | Consistent RBAC across controllers | All controllers, policies | Medium | 5 days | 1 week |
| 6 | Rate limiting review | Route middleware | Low | 2 days | 2 weeks |
| 7 | Dependency scanning | composer audit, npm audit | Low | 1 day | 2 weeks |
| 8 | Error handling hardening | Handler.php | Low | 3 days | 2 weeks |
| 9 | Frontend XSS protection | React components | Low | 3 days | 2 weeks |
| 10 | Security feature tests | pest/phpunit | Medium | 5 days | 3 weeks |

---

## Testing Verification

After implementing remediations, run the following to verify fixes:

```bash
# 1. Re-run penetration test same categories
# 2. XSS payload should be blocked/sanitized
# 3. Cross-tenant servant query should return only own stage/class
# 4. All existing feature tests pass
# 5. PHPStan level-max: 0 errors
# 6. Pint: 0 formatting issues
# 7. ESLint: 0 errors (frontend)
# 8. i18n EN/AR key parity: exact match

# 9. Manual verification test cases:
# - PUT /api/v1/profile with XSS payload → sanitized output
# - GET /api/v1/users/servants → only own stage/class, masked PII
# - Login still works with password 'password'
# - All role-specific endpoints return expected status codes
```

---

## Rollback Plan

If remediations cause regressions:

1. **Git revert** specific commit(s) if needed
2. **Database migration rollback** if schema changes were made
3. **Config cache clear:** `php artisan config:clear`
4. **Route cache clear:** `php artisan route:clear`
5. **Config republish:** `php artisan vendor:publish --force`
6. **Test all critical paths:**
   - Login/logout for all roles
   - Profile update (valid data)
   - User management (own only)
   - Attendance recording
   - QR invite flow

Document any regressions and adjust remediation approach accordingly.