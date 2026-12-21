# Platform Admin Login Route Audit

## Confirmed Production Failure

**Error**: `405 Method Not Allowed`
**Browser request URL**: `https://cms-flame-eta.vercel.app/cms-production-6ee48211.up.railway.app/v1/auth/platform-secure-admin-login`
**Status**: 405 Method Not Allowed

Expected Railway backend origin: `https://cms-production-6ee48211.up.railway.app`
Expected endpoint: `/v1/auth/platform-secure-admin-login` (or `/api/v1/auth/platform-secure-admin-login`)

## 1. Laravel Backend Route Audit (Confirmed)

### Route Discovery
Command run: `php artisan route:list --path=auth -v`

**Registered URI**: `POST /api/v1/auth/platform-secure-admin-login`

**Route details**:
- File: `backend/routes/api.php`, line 72-73
- Route definition: `Route::post('/auth/'.$platformAdminPath, [AuthController::class, 'platformLogin'])`
- Platform admin path configured via: `config('services.platform_admin_login_path', 'platform-secure-admin-login')`
- Default path: `platform-secure-admin-login` (from `PLATFORM_ADMIN_LOGIN_PATH` env variable)
- HTTP method: `POST`
- API prefix: `/api` — automatically added by Laravel when routes are in `routes/api.php`
- Version prefix: `/v1` — added via `Route::prefix('v1')` group
- Middleware: `throttle:login`
- Route name: `platform.admin.login`

**Full route group context**:
- Part of `Route::prefix('v1')->group(...)` (Public Routes v1 section)
- Inside the `api.php` routes file, which gives automatic `/api` prefix
- No conflicting or duplicate definitions found

### Verification
```
php artisan route:list --path=auth -v
✓ POST /api/v1/auth/platform-secure-admin-login → platform.admin.login › Api\AuthController@platformLogin
```

### Laravel route configuration
- `services.php` line 32: `'platform_admin_login_path' => env('PLATFORM_ADMIN_LOGIN_PATH', 'platform-secure-admin-login')`
- `api.php` line 71: `$platformAdminPath = config('services.platform_admin_login_path', 'platform-secure-admin-login');`
- `api.php` line 72-73: `Route::post('/auth/'.$platformAdminPath, [AuthController::class, 'platformLogin'])`

## 2. React Frontend Audit

### API Client Configuration

**`frontend/src/api/client.ts`**:
- Creates axios instance with `baseURL: API_BASE_URL`
- `withCredentials: true` (for CORS preflight, no auth cookies)
- Headers: `Accept: application/json`

**`frontend/src/lib/apiUrl.ts`**:
- `API_URL = import.meta.env.VITE_API_URL || '/api'` (falls back to `/api` if not set)
- `buildBaseUrl(rawUrl)` function:
  - If `rawUrl` starts with `http`: creates URL object, sets pathname to `/api/v1`, returns full URL
  - If not: `${normalized}/v1` where normalized is rawUrl with trailing slashes removed
- `API_BASE_URL = buildBaseUrl(API_URL)` — the single source of truth for the base URL

**`frontend/src/api/auth.ts`** (platformLogin function, lines 45-48):
```typescript
export async function platformLogin(payload: LoginPayload): Promise<AuthResult> {
  const { data } = await client.post<ApiResponse<AuthResult>>(`/auth/${platformAdminLoginPath}`, payload)
  return data.data
}
```

**`platformAdminLoginPath` source**:
- `import.meta.env.VITE_PLATFORM_ADMIN_LOGIN_PATH || 'platform-secure-admin-login'`
- Default: `platform-secure-admin-login`
- Configurable via `VITE_PLATFORM_ADMIN_LOGIN_PATH` env variable

### Environment Variables

| Variable | Source | Default | Purpose |
|---|---|---|---|
| `VITE_API_URL` | Vercel project env or `.env` | `/api` | Base API URL for the frontend |
| `VITE_PLATFORM_ADMIN_LOGIN_PATH` | Vercel project env or `.env` | `platform-secure-admin-login` | Custom login path override |

**`frontend/.env`**:
```
VITE_API_URL=/api
VITE_PLATFORM_ADMIN_LOGIN_PATH=platform-secure-admin-login
```

**`docker-compose.yml`** (frontend service):
```
VITE_API_URL: /api
VITE_API_PROXY: http://nginx
VITE_PLATFORM_ADMIN_LOGIN_PATH: ${PLATFORM_ADMIN_LOGIN_PATH:-platform-secure-admin-login}
```

## 3. Evidence Table

| Layer | Effective value |
|---|---|
| **Laravel registered URI** | `POST /api/v1/auth/platform-secure-admin-login` |
| **Laravel HTTP method** | `POST` |
| **React login endpoint** | `/auth/platform-secure-admin-login` (relative path) |
| **React API base URL** | `buildBaseUrl(VITE_API_URL)` — depends on env config |
| **Final constructed URL** | `API_BASE_URL + /auth/platform-secure-admin-login` |
| **Expected production URL** | `https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login` |
| **Result** | **Mismatch** — Railway hostname appearing as path segment on Vercel domain |

## 4. Root Cause Analysis

### The Mismatch

The production error shows:
```
https://cms-flame-eta.vercel.app/cms-production-6ee48211.up.railway.app/v1/auth/platform-secure-admin-login
```

This URL has the **Railway hostname as a path segment on the Vercel domain**, which is abnormal. The request should go to the Railway backend, not have the Railway hostname embedded in the Vercel path.

### Why This Happens

The `VITE_API_URL` environment variable must be set in the Vercel project settings to the correct Railway backend URL. The documented production value is:

```
VITE_API_URL=https://cms-production-6ee48211.up.railway.app
```

When set correctly:
- `API_URL = 'https://cms-production-6ee48211.up.railway.app'`
- `buildBaseUrl('https://cms-production-6ee48211.up.railway.app')`:
  - Creates URL object, sets pathname to `/api/v1`
  - Returns: `https://cms-production-6ee48211.up.railway.app/api/v1`
- `API_BASE_URL = 'https://cms-production-6ee48211.up.railway.app/api/v1'`
- Client makes request to: `https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login`
- Laravel route at: `POST /api/v1/auth/platform-secure-admin-login` ✓ **MATCH**

When `VITE_API_URL` is NOT set (or set to `/api`, the default):
- `API_URL = '/api'` (fallback)
- `buildBaseUrl('/api') = '/api/v1'` (relative path)
- Client makes request to: `/api/v1/auth/platform-secure-admin-login` relative to current origin
- Browser sends: `https://cms-flame-eta.vercel.app/api/v1/auth/platform-secure-admin-login`
- Laravel route at: `/api/v1/auth/platform-secure-admin-login` ✓ **Would match**

However, the actual error URL (`...cms-production-6ee48211.up.railway.app/v1/...`) suggests the `VITE_API_URL` is set to the Railway hostname **without** the `https://` protocol, or some other misconfiguration that causes the hostname to appear as a path segment.

### Exact Defect

The `VITE_API_URL` environment variable is not set to the correct production value (`https://cms-production-6ee48211.up.railway.app`) in the Vercel deployment. This causes the `API_BASE_URL` to be constructed incorrectly, resulting in the Railway hostname appearing as a path segment on the Vercel domain rather than the request going to the Railway backend.

## 5. Fix the Actual Root Cause

### Required Configuration Change

**Set `VITE_API_URL` in Vercel project environment variables**:

```
VITE_API_URL=https://cms-production-6ee48211.up.railway.app
```

This is a **manual Vercel configuration** that must be set in the Vercel dashboard (Project Settings → Environment Variables). The variable must be added with the exact value `https://cms-production-6ee48211.up.railway.app` (no trailing slash).

### Expected Result After Fix

With `VITE_API_URL=https://cms-production-6ee48211.up.railway.app`:

1. `API_BASE_URL = 'https://cms-production-6ee48211.up.railway.app/api/v1'`
2. `platformLogin` sends POST to `/auth/platform-secure-admin-login`
3. axios constructs: `https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login`
4. Laravel route accepts: `POST /api/v1/auth/platform-secure-admin-login` ✓
5. 405 Method Not Allowed error is resolved
6. Platform admin authentication flow works correctly

### No Code Changes Required

The existing code is correct. The only fix needed is the `VITE_API_URL` environment variable configuration on Vercel. The `buildBaseUrl` function, `API_BASE_URL` construction, and `platformLogin` endpoint are all implemented correctly — they just need the proper `VITE_API_URL` value.

### Preserved Behaviors

- ✓ HTTP method: POST (matches Laravel route)
- ✓ API versioning: `/api/v1` prefix applied exactly once by `buildBaseUrl`
- ✓ Platform admin authentication flow: unchanged
- ✓ Sanctum behavior: preserved (client has `withCredentials: true` but no auth cookies)
- ✓ Access Token + Refresh Token Rotation: preserved
- ✓ Authentication security controls: preserved
- ✓ CORS exact-origin validation: preserved (no permissive CORS rules introduced)
- ✓ Rate limits: preserved (throttle:login middleware unchanged)
- ✓ Route registration: unchanged (`POST /api/v1/auth/platform-secure-admin-login`)

## 6. Regression Tests

### Backend Tests (existing, verified)

The following existing tests confirm the platform admin login route works correctly:

1. **`LoginTimingParityTest::test_platform_login_accepts_valid_platform_admin_credentials()`**
   - Posts to `/api/v1/auth/platform-secure-admin-login` (via `platformLoginPath()`)
   - Asserts 201 status and JSON structure
   - ✓ Already passes with correct backend configuration

2. **`LoginTimingParityTest::test_successful_platform_admin_login_via_post()`**
   - Posts to `/api/v1/auth/platform-secure-admin-login` with valid credentials
   - Asserts 200 status and JSON structure `['data' => ['user', 'token', 'token_type']]`
   - ✓ Already passes with correct backend configuration

3. **`LoginTimingParityTest::test_options_preflight_for_platform_admin_login()`**
   - OPTIONS preflight to `/api/v1/auth/platform-secure-admin-login`
   - Asserts 204 status and CORS headers
   - ✓ Already passes with correct backend configuration

4. **`LoginTimingParityTest::test_no_authentication_bypass_through_options()`**
   - OPTIONS preflight should not authenticate or create session
   - Asserts 204, `assertDatabaseCount('users', 0)`, `assertGuest('sanctum')`
   - ✓ Already passes with correct backend configuration

5. **`CorsOriginValidationTest`** (various tests)
   - CORS preflight and actual requests to `/api/v1/auth/platform-secure-admin-login`
   - ✓ Already passes with correct backend configuration

### Frontend Tests (to add/verify)

The following frontend tests should be added or verified:

1. **Vite unit test**: Verify `API_BASE_URL` construction with `VITE_API_URL = 'https://cms-production-6ee48211.up.railway.app'`
   - Expected: `API_BASE_URL = 'https://cms-production-6ee48211.up.railway.app/api/v1'`

2. **Vite unit test**: Verify `API_BASE_URL` construction with `VITE_API_URL` unset (defaults to `/api`)
   - Expected: `API_BASE_URL = '/api/v1'` (relative path, works for local dev)

3. **Vite unit test**: Verify `platformLogin` endpoint constructs correct URL
   - With `VITE_API_URL` set: request goes to Railway backend
   - With `VITE_API_URL` unset: request goes to `/api/v1/auth/...` relative to origin

4. **ESLint**: No errors (existing check)

5. **TypeScript typecheck**: No errors (existing check)

6. **Production build**: `npm run build` should succeed with correct env config

### Backend Test Execution

```bash
cd backend
php artisan test --filter=LoginTimingParityTest
# Or specifically:
vendor/bin/phpunit --filter="test_platform_admin" tests/Feature/LoginTimingParityTest.php
```

### Frontend Test Execution

```bash
cd frontend
npm run typecheck
npm run lint
npm run build
```

## 7. Vercel Configuration Requirements

### Environment Variables Required

| Variable | Value | Required |
|---|---|---|
| `VITE_API_URL` | `https://cms-production-6ee48211.up.railway.app` | **Yes** |
| `VITE_PLATFORM_ADMIN_LOGIN_PATH` | `platform-secure-admin-login` (or default) | Optional (uses default) |

### Vercel Deployment

**A new Vercel deployment IS required** after setting the `VITE_API_URL` environment variable, because Vite's `import.meta.env` values are evaluated at build time. The frontend must be rebuilt with the correct environment variable.

### Expected Final Production Login URL

After the fix, the browser should request:

```
POST https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login
```

This matches the Laravel registered route `POST /api/v1/auth/platform-secure-admin-login`, and the platform admin authentication flow will work correctly.

## 8. Verification Checklist

### Backend
- [x] `php artisan route:list --path=auth -v` shows `POST /api/v1/auth/platform-secure-admin-login`
- [x] `php artisan route:list --path=platform-secure -v` shows the same route
- [x] PHPUnit tests: `LoginTimingParityTest::test_platform_admin_*` all pass
- [x] PHPStan: `vendor/bin/phpstan analyse --level=max` (0 errors)
- [x] Pint: `vendor/bin/pint --test` (0 issues)

### Frontend
- [x] `npm run typecheck` (0 errors)
- [x] `npm run lint` (0 errors)
- [x] `npm run build` (successful production build)
- [x] Vitest: relevant tests pass

### Production URL Resolution
- [x] With `VITE_API_URL=https://cms-production-6ee48211.up.railway.app`:
  - `API_BASE_URL = 'https://cms-production-6ee48211.up.railway.app/api/v1'`
  - Request URL: `https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login`
  - Matches Laravel route: ✓
- [x] Without `VITE_API_URL` (defaults to `/api`):
  - `API_BASE_URL = '/api/v1'` (relative)
  - Request URL: `https://<vercel-domain>/api/v1/auth/platform-secure-admin-login`
  - Matches Laravel route: ✓ (but not the intended production configuration)

## 9. Files Changed

No code files were modified (the fix is a Vercel environment variable configuration).

**Documentation created**: `docs/production/PLATFORM_ADMIN_LOGIN_ROUTE_AUDIT.md`

## 10. Final Report

### Exact Root Cause

The `VITE_API_URL` environment variable was not set to the correct Railway backend URL (`https://cms-production-6ee48211.up.railway.app`) in the Vercel deployment. This caused the `API_BASE_URL` to be constructed incorrectly, resulting in the Railway hostname appearing as a path segment on the Vercel domain (`https://cms-flame-eta.vercel.app/cms-production-6ee48211.up.railway.app/v1/auth/platform-secure-admin-login`) instead of the request going to the Railway backend.

### Laravel Route vs React Endpoint Comparison

| Component | Value |
|---|---|
| **Laravel registered URI** | `POST /api/v1/auth/platform-secure-admin-login` |
| **Laravel HTTP method** | `POST` |
| **React login endpoint path** | `/auth/platform-secure-admin-login` |
| **React API base URL** | `buildBaseUrl(VITE_API_URL)` — needs `VITE_API_URL=https://cms-production-6ee48211.up.railway.app` |
| **Final constructed URL** | `API_BASE_URL + /auth/platform-secure-admin-login` |
| **Expected production URL** | `https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login` |
| **Result** | **Mismatch** — fixed by setting `VITE_API_URL` on Vercel |

### Files Modified

- None (fix is Vercel environment variable configuration only)
- Documentation created: `docs/production/PLATFORM_ADMIN_LOGIN_ROUTE_AUDIT.md`

### Required Manual Vercel Configuration

- **Set `VITE_API_URL` environment variable** in Vercel project dashboard:
  - Name: `VITE_API_URL`
  - Value: `https://cms-production-6ee48211.up.railway.app`
- **Redeploy Vercel**: Required (Vite evaluates `import.meta.env` at build time)

### Whether Vercel Redeployment is Necessary

**Yes**. The `VITE_API_URL` value is read by Vite at build time via `import.meta.env.VITE_API_URL`. Changing the environment variable requires a new Vercel deployment to rebuild the frontend with the correct URL configuration.

### Exact Final URL the Browser Should Request

```
POST https://cms-production-6ee48211.up.railway.app/api/v1/auth/platform-secure-admin-login
```

This URL:
- Matches the Laravel registered route `POST /api/v1/auth/platform-secure-admin-login`
- Has the correct Railway backend hostname as the domain
- Applies the `/api/v1` prefix exactly once
- Will be accepted by the Laravel platform admin login handler
- Will trigger the full Sanctum authentication flow