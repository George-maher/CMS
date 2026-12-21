# Authentication, Sessions & CORS Security Report

**Audit Date:** 2026-12-17
**Project:** Church Management System
**Framework:** Laravel 12 + Sanctum + React + TypeScript

## 1. CORS (Cross-Origin Resource Sharing) Configuration

### Source: `backend/config/cors.php`

### Environment Variable Fallback Chain
```
CORS_ALLOWED_ORIGINS
  → FRONTEND_URL
  → http://localhost:3000
```

### Current Configuration Values

| File | CORS_ALLOWED_ORIGINS | Status |
|------|---------------------|--------|
| `backend/.env` | (not set) → falls back to FRONTEND_URL=http://localhost:3000 | ⚠️ Dev fallback |
| `backend/.env.docker` | CORS_ALLOWED_ORIGINS=http://localhost:3000 | ✅ Explicit |
| `backend/.env.docker` (production) | Must be set to production URLs | ❌ Not configured |

### CORS Settings Summary
| Setting | Value | Risk Assessment |
|---------|-------|-----------------|
| allowed_methods | `['*']` | ⚠️ Permissive; restrict to needed methods |
| allowed_headers | `['*']` | ⚠️ Permissive; could be more restrictive |
| exposed_headers | `[]` | ✅ No sensitive headers exposed |
| max_age | 86400 (24h) | ✅ Reasonable caching |
| allowed_origins_patterns | `[]` | ✅ No pattern-based origins |

### ⚠️ Production CORS Risk Assessment
1. **Frontend URL configuration:** `VITE_API_URL=/api` proxied by nginx
   - In development: Browser talks to nginx only → no CORS preflight needed ✅
   - In production: Must explicitly configure `CORS_ALLOWED_ORIGINS` with production frontend URL
   - ❌ Currently falls back to `http://localhost:3000` if env vars missing

2. **Wildcard methods/headers:** `allowed_methods => ['*'], allowed_headers => ['*']`
   - Allows any HTTP method/head from any origin
   - ❌ Not suitable for production with sensitive data
   - ✅ Acceptable for early development only

3. **Origin validation missing:** No validation that origins match expected patterns
   - ❌ No production origin whitelist
   - ⚠️ Only localhost fallback configured

### Recommendations
1. **Set CORS_ALLOWED_ORIGINS** in production `.env`:
   ```
   CORS_ALLOWED_ORIGINS=https://your-frontend.vercel.app,https://app.your-church.app
   ```
2. **Restrict allowed_methods** to needed methods:
   ```
   'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
   ```
3. **Restrict allowed_headers** to needed headers:
   ```
   'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
   ```
4. **Keep nginx proxy** for `/api` to minimize CORS needs in production

## 2. Sanctum Configuration

### Source: `backend/config/sanctum.php`

### Stateful Domains (from .env.docker)
```
SANCTUM_STATEFUL_DOMAINS=localhost,localhost:3000,localhost:5173,localhost:8000
```
+ appended: `127.0.0.1,127.0.0.1:8000,::1` + `APP_URL` host

### ⚠️ Development Prefix
- **SANCTUM_TOKEN_PREFIX=ch_dev_** (from .env.docker)
- **Risk:** Development prefix should never be used in production
- **Production requirement:** Use random prefix or omit (default)

### Sanctum Guards
- **Primary guard:** `web` (session-based)
- **SPA guard:** `sanctum` (token-based for SPAs)

### ✅ Positive Findings
- Clear stateful domain list prevents CSRF on unintended origins
- Separate guards for web and SPA authentication
- Configuration-driven (env-based) for easy modification

### ⚠️ Production Risks
1. **Development prefix in source:** `ch_dev_` prefix stored in .env.docker
   - Must be rotated for production
   - ❌ If used in production, reveals development environment

2. **Stateful domains must be updated** for production:
   - Replace `localhost` with production domains
   - Replace `localhost:3000` with production frontend URL
   - Replace `localhost:5173` with production frontend URL
   - Replace `localhost:8000` with production backend URL

### Recommendations
1. **Remove SANCTUM_TOKEN_PREFIX** or set to random production value
2. **Update SANCTUM_STATEFUL_DOMAINS** for production:
   ```
   SANCTUM_STATEFUL_DOMAINS=your-frontend.vercel.app,your-backend.railway.app
   ```
3. **Keep localhost entries** only if supporting offline/dev mode explicitly

## 3. Session Configuration

### Source: `backend/config/session.php`

| Setting | Value | Risk | Notes |
|---------|-------|------|-------|
| SESSION_DRIVER | `database` | ✅ | Scales across multiple instances |
| SESSION_LIFETIME | 120 minutes | ✅ | Reasonable default |
| SESSION_ENCRYPT | `false` (from .env.docker) | ⚠️ | Should be `true` for HTTPS |
| SESSION_PATH | `/` | ✅ | Standard |
| SESSION_DOMAIN | `null` | ✅ | No custom domain needed |
| SESSION_SECURE_COOKIE | **false** | ❌ **CRITICAL** | Must be `true` for HTTPS |
| SESSION_SAME_SITE | `lax` | ⚠️ | OK for HTTP; `strict` for HTTPS |

### ⚠️ Critical: SESSION_SECURE_COOKIE=false

#### Risk Analysis
- **Secure cookies** ensure cookies are only sent over HTTPS connections
- **With `SESSION_SECURE_COOKIE=false`:** Cookies transmitted over HTTP in plaintext
- **Production requirement:** Must be `true` when behind HTTPS/SSL
- **Current state:** `APP_ENV=development`, `APP_DEBUG=false`
  - ⚠️ Development setup may not enforce HTTPS
  - ❌ Production behind HTTPS must have this `true`

#### Interaction with Nginx TLS
- Nginx terminates TLS at 443 → forwards HTTP to app container (app:9000)
- **Flow:** User HTTPS → Nginx TLS → Nginx HTTP to app → app processes with session
- **⚠️ Risk:** If `SESSION_SECURE_COOKIE=false`, the app may set cookies without secure flag
- **⚠️ Risk:** Browser may accept cookies over subsequent HTTP connections

#### SameSite Interaction
| SESSION_SAME_SITE | Secure Cookie Required | Status |
|-------------------|----------------------|--------|
| `lax` | No | ✅ Current config works for HTTP+HTTPS mixed |
| `strict` | Yes | ✅ More secure, may break CSRF use cases |
| `none` | Yes | ⚠️ Requires Secure flag + same-origin plus HTTPS |

### Recommendations
1. **Set SESSION_SECURE_COOKIE=true** for production HTTPS deployments
2. **Set SESSION_SAME_SITE=strict** when using HTTPS with secure cookies
3. **Keep SESSION_DRIVER=database** for horizontal scalability
4. **Monitor session expiration** for user experience vs security balance

## 4. Authentication Security Concerns

### ❌ PII in Environment Files
| File | PII Found | Risk Level |
|------|-----------|------------|
| `backend/.env` | `E2E_FIXTURE_PASSWORD=password` | ❌ High |
| `backend/.env` | `PLATFORM_ADMIN_PASSWORD=password` | ❌ High |
| `backend/.env.docker` | `PLATFORM_ADMIN_PASSWORD=password` | ❌ High |
| `backend/.env.docker` | `SESSION_SECURE_COOKIE=false` | ❌ Critical (prod) |

### Remediation
1. **Remove raw passwords** from all environment files
2. **Use environment variable references** or secret management
3. **Rotate any passwords** that were previously stored in plaintext
4. **Add .env.docker to .gitignore** (already tracked issue, fixed in CI)

### ⚠️ E2E Fixture Password
- **Location:** `backend/.env` line: `E2E_FIXTURE_PASSWORD=password`
- **Risk:** Test fixture password in production config
- **Remediation:** Move to test-specific env file or remove if not needed
- **CI Context:** This is used by Playwright e2e tests; ensure test environment isolates credentials

### ⚠️ Platform Admin Password
- **Location:** `backend/.env` and `backend/.env.docker`: `PLATFORM_ADMIN_PASSWORD=password`
- **Risk:** Hardcoded admin password in config
- **Remediation:** 
  - Use `PLATFORM_ADMIN_PASSWORD` as environment variable only
  - Never commit actual password values
  - Consider password rotation after audit
  - Use secure password generator for initial setup

## 5. Authorization & Route Security

### Source: `backend/config/authorization.php`

#### Route Middleware Aliases
```
'role'           → coarse gate (before controller)
'permission'     → object-level decision
'event.scope'    → event scope authorization
'deny.gs'        → deny gate
```

#### Controller-Scoped Routes (with mechanisms)
| Route | Mechanism | Notes |
|-------|-----------|-------|
| `GET api/v1/auth/me` | `self` | Caller's own data only |
| `GET api/v1/auth/logout` | `self` | Token deletion only |
| `GET api/v1/attendance-contexts` | `tenant-scope` | Church-scoped lookup |
| `GET api/v1/classes` | `object-scope` | allowedClassIds() filter |
| `GET api/v1/stages` | `object-scope` | filterStages() narrowing |
| `GET api/v1/points/balance` | `self` | User's balance only |
| `POST api/v1/storage/upload-profile-image` | `authenticated` | No target user id |

#### ✅ Positive Findings
- Comprehensive route authorization map
- Each route documented with mechanism and scope
- Coverage test would fail if routes drift from this file
- Three-layer enforcement (middleware → policy → service scoping)

#### ⚠️ Gaps Identified
- No explicit public endpoint exceptions listed (public routes implied by absence)
- Reliance on service-layer scoping (ChurchScope, ScopeResolver)
- No rate limiting documented (relied on nginx)

### Recommendations
1. Ensure all authenticated routes have at least one documented authorization mechanism
2. Add rate limiting at Laravel level (beyond nginx)
3. Review `RouteAuthorizationCoverageTest` for any uncovered routes

## 6. Overall Auth/Sessions/CORS Status: CONDITIONAL GO

### Pass
- ✅ Comprehensive authorization map with mechanisms
- ✅ Clear Sanctum stateful domain configuration
- ✅ Database session driver for scalability
- ✅ CORS configuration with env fallback chain
- ✅ Route-level authorization documented per OWASP API Top 10
- ✅ Three-layer enforcement (middleware → policy → service)

### Fail
- ❌ `SESSION_SECURE_COOKIE=false` - critical for HTTPS production
- ❌ `SANCTUM_TOKEN_PREFIX=ch_dev_` - development prefix in source
- ❌ `PLATFORM_ADMIN_PASSWORD=password` - PII in config
- ❌ `E2E_FIXTURE_PASSWORD=password` - PII in config
- ❌ `CORS_ALLOWED_ORIGINS` fallback to localhost only
- ❌ `allowed_methods => ['*'], allowed_headers => ['*']` - overly permissive

### Conditional
- ⚠️ `SESSION_SAME_SITE=lax` - may need `strict` for HTTPS+secure cookies
- ⚠️ SSL certificate dependency for secure cookie behavior
- ⚠️ Development prefix and passwords must be removed for production
- ⚠️ CORS must be configured with production frontend URLs

### Required Actions for Production
1. **Set SESSION_SECURE_COOKIE=true** and SESSION_SAME_SITE=strict
2. **Remove SANCTUM_TOKEN_PREFIX** or set production-random value
3. **Remove PLATFORM_ADMIN_PASSWORD and E2E_FIXTURE_PASSWORD** from .env
4. **Configure CORS_ALLOWED_ORIGINS** with production frontend URLs
5. **Restrict allowed_methods and allowed_headers** in CORS config
6. **Rotate all previously-hardcoded passwords**

### Production Decision
**CONDITIONAL GO** - Authentication, sessions, and CORS are mostly configured but contain critical development-only settings that must be remediated before production deployment.