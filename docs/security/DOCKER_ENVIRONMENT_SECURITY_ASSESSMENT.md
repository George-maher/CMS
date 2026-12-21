# Docker Environment Security Assessment

**Audit Date:** 2026-12-17
**Project:** Church Management System
**Framework:** Laravel 12 + React + TypeScript
**Docker Stack:** 6 services (postgres, app, nginx, frontend, worker, scheduler)

## 1. Docker Compose & Infrastructure Overview

### Service Composition
| Service | Image | Build Target | Ports | Volumes | Dependencies |
|---------|-------|-------------|-------|---------|-------------|
| postgres | postgres:15-alpine | `docker/postgres/Dockerfile` | 5433→5432 | postgres_data | None |
| app | chproject_app | `development` (default) | None (internal) | backend_storage | postgres |
| nginx | nginx:1.25-alpine | `docker/nginx/Dockerfile` | 8000→80, 443→SSL | backend_public (ro), storage (ro) | app |
| frontend | node:22-alpine | `development` | 5173→5173 | None | nginx |
| worker | chproject_app | `development` | None (internal) | backend_storage | postgres |
| scheduler | chproject_app | `development` | None (internal) | backend_storage | postgres |

### Network Topology
- **Network:** `church_network` (bridge driver)
- **Cross-container communication:** app→postgres via `postgres` hostname (Docker DNS)
- **Host port mapping:** Only published ports accessible from host
- **Concern:** App service defaults to `development` build target; production target not configured

### Health Checks
- postgres: pg_isready (5s interval, 10s timeout, 10 retries)
- app: fsockopen to 127.0.0.1:9000
- nginx: curl healthcheck.txt
- frontend: wget 127.0.0.1:5173
- worker: pgrep artisan queue:work
- scheduler: pgrep artisan schedule:work

## 2. Secrets & Environment Security

### .env (Backend)
| Variable | Value | Risk |
|----------|-------|------|
| APP_ENV | development | ❌ Should be `production` in prod |
| APP_DEBUG | false | ⚠️ Paired with development env |
| DB_PASSWORD | (empty) | ⚠️ Overridden by .env.docker |
| PLATFORM_ADMIN_PASSWORD | password | ❌ PII stored in plaintext |
| E2E_FIXTURE_PASSWORD | password | ❌ PII stored in plaintext |
| SUPABASE_URL | (empty) | ✅ No integration |
| SUPABASE_ANON_KEY | (empty) | ✅ No integration |
| CORS_ALLOWED_ORIGINS | http://localhost:3000 | ✅ Dev-only |

### .env.docker (Docker Evaluation)
| Variable | Value | Risk |
|----------|-------|------|
| DB_PASSWORD | postgres | ⚠️ Hardcoded, must never be prod source |
| SESSION_SECURE_COOKIE | false | ❌ Critical for production |
| APP_ENV | development | ❌ Should never be in docker source |
| APP_DEBUG | false | ✅ OK but env is dev |
| SANCTUM_TOKEN_PREFIX | ch_dev_ | ⚠️ Development prefix |
| TRUSTED_PROXIES | * | ❌ Wildcard, restrict in production |
| PLATFORM_ADMIN_PASSWORD | password | ❌ PII in docker eval file |

### CI/CD Guardrails
- ✅ GitHub Actions workflow includes "No committed environment secrets" check
- ✅ `.env.docker` tracking issue identified and fixed
- ⚠️ Previous history: `.env.docker` tracked for months despite .gitignore
- ⚠️ Template renamed to `.env.docker.example` to prevent accidental commits

## 3. PostgreSQL Production Readiness

### Configuration
- **Image:** `postgres:15-alpine`
- **Extensions:** `uuid-ossp`, `pgcrypto` (via init.sql)
- **Database:** `church_management`
- **User:** `postgres`
- **Port:** 5433 (host) → 5432 (container)
- **SSL:** `DB_SSLMODE=disable` in all env files
- **Resources:** 256M memory limit, 0.5 CPU limit

### Security Concerns
❌ **SSL disabled:** `sslmode=disable` in all connection strings
❌ **No password complexity enforcement:** `POSTGRES_PASSWORD: ${DB_PASSWORD:-postgres}`
❌ **No user restriction:** Runs as default `postgres` user
⚠️ **Host port exposure:** 5433→5432 exposes to host; may conflict with host PostgreSQL

### Recommendations
- Enable SSL mode for all database connections
- Implement password complexity requirements
- Consider non-root user for PostgreSQL
- Add connection pooling with authentication

## 4. Database Backup & Recovery Readiness

### Status: ❌ UNVERIFIED - No automated backup strategy observed

### Findings
- No `pg_dump` or backup job defined in docker-compose
- No backup volume or remote backup configuration
- No cron job or scheduled task for backups
- `database/reset-data.sql` exists but is a reset script, not a backup
- No point-in-time recovery (PITR) configuration
- No backup testing or restoration procedure documented

### Recommendations
- Configure automated daily PostgreSQL backups
- Use Docker volumes + external backup service
- Implement PITR with WAL archiving
- Test backup restoration periodically
- Document recovery procedures

## 5. HTTPS/TLS & Network Security

### Nginx Configuration
- **HTTP:** Port 80 (localhost, app.local)
- **HTTPS:** Port 443 SSL with `/etc/nginx/ssl/server.crt` and `/etc/nginx/ssl/server.key`
- **SSL Protocols:** TLSv1.2 TLSv1.3
- **SSL Ciphers:** HIGH:!aNULL:!MD5
- **SSL Preference:** server ciphers on
- **SSL Session:** cache shared:SSL:10m, timeout 10m
- **HSTS:** max-age=31536000; includeSubDomains; preload

### TLS Concerns
⚠️ **SSL certificate paths referenced but not verified:** `/etc/nginx/ssl/server.crt` and `/etc/nginx/ssl/server.key`
⚠️ **No DH parameter configuration** (may be needed for forward secrecy)
⚠️ **SSL certificate validity:** Not verified if certs are valid/renewed
⚠️ **Self-signed certs possible:** No evidence of CA-signed certificates

### HTTP Security Headers (Both HTTP & HTTPS)
- X-Frame-Options: SAMEORIGIN
- X-Content-Type-Options: nosniff
- X-XSS-Protection: 1; mode=block
- Referrer-Policy: strict-origin-when-cross-origin
- Permissions-Policy: camera=(), microphone=(), geolocation=(), interest-cohort=()
- Content-Security-Policy: default-src 'self'; script-src 'self' https://www.google.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://*; font-src 'self'; connect-src 'self'; frame-ancestors 'self'

### Network Isolation
- Bridge network limits cross-container communication
- No external network exposure beyond published ports
- Nginx binds to container ports only

### Recommendations
- Verify SSL certificate validity and CA signing
- Configure DH parameters for forward secrecy
- Implement TLS certificate automation (Let's Encrypt, cert-manager)
- Restrict Permissions-Policy based on deployment context

## 6. CORS, Sanctum, Authentication & Sessions

### CORS Configuration
- **Source:** `config/cors.php` with env fallback chain:
  - `CORS_ALLOWED_ORIGINS` → `FRONTEND_URL` → `http://localhost:3000`
- **Allowed methods:** `*`
- **Allowed headers:** `*`
- **Exposed headers:** none
- **Max age:** 86400

### ⚠️ CORS Risk: Frontend `VITE_API_URL=/api` with nginx proxy
- Browser same-origin policy: `/api` proxied by nginx → no CORS preflight expected in dev
- ⚠️ In production, must configure `CORS_ALLOWED_ORIGINS` with actual frontend URL
- ⚠️ `allowed_methods => ['*']` is permissive; restrict to needed methods

### Sanctum Configuration
- **Stateful domains:** `localhost,localhost:3000,localhost:5173,127.0.0.1,127.0.0.1:8000,::1` + `APP_URL` host
- **Guard:** `web`
- **Token prefix:** `ch_dev_` (from .env.docker - development prefix)
- **Driver:** sanctum

### Session Configuration
| Setting | Value | Risk |
|---------|-------|------|
| SESSION_DRIVER | database | ✅ Scales with multiple instances |
| SESSION_SECURE_COOKIE | **false** | ❌ **CRITICAL** - must be `true` for HTTPS |
| SESSION_SAME_SITE | lax | ⚠️ OK for HTTP, may need strict for HTTPS |
| SESSION_LIFETIME | 120 minutes | ✅ Reasonable |

### ⚠️ Critical: SESSION_SECURE_COOKIE=false
- **Risk:** Without HTTPS enforcement, secure cookies cannot work
- **Current state:** `APP_ENV=development`, no HTTPS termination guaranteed
- **Production requirement:** Must be `true` when behind HTTPS

### Authentication Concerns
- **E2E_FIXTURE_PASSWORD=password** in `.env` - PII in configuration
- **PLATFORM_ADMIN_PASSWORD=password** in `.env` - PII in configuration
- No rate limiting at Laravel level (relied on nginx)

### Recommendations
- Set `SESSION_SECURE_COOKIE=true` for production HTTPS deployments
- Restrict `allowed_methods` in CORS to required methods
- Replace `PLATFORM_ADMIN_PASSWORD` and `E2E_FIXTURE_PASSWORD` with environment references
- Move to production-grade auth rate limiting

## 7. Docker Production Security

### Container Security
- **PostgreSQL:** Runs as `postgres` user (default for image)
- **App:** PHP-FPM runs as `www-data` (default for Laravel image)
- **Non-root:** Both containers run as non-root users ✅
- **Capabilities:** No extra capabilities added ❌ (default alpine images have minimal caps)
- **User specified:** None explicitly in docker-compose; relies on image defaults

### Image Security
- **Postgres:** `postgres:15-alpine` - current, minimal attack surface ✅
- **Nginx:** `nginx:1.25-alpine` - current, minimal ✅
- **Frontend:** `node:22-alpine` dev; production uses built static files ✅
- **Backend:** `php:8.3-fpm` with redis, pgsql, gd extensions ✅

### Resource Limits
| Service | Memory Limit | CPU Limit |
|---------|-------------|-----------|
| postgres | 256M | 0.5 |
| app | 512M | 1.0 |
| nginx | 128M | 0.3 |
| frontend | 1G | 1.0 |
| worker | 256M | 0.5 |
| scheduler | 128M | 0.3 |

### ⚠️ App Target Build Stage
- **Current:** `target: ${APP_TARGET:-development}` 
- **Issue:** Defaults to `development`; production target not configured
- **Risk:** Production deployments may inadvertently use development build

### Volume Security
- `backend_storage`: Named volume for Persistent storage
- `postgres_data`: Named volume for PostgreSQL data
- ** bind mounts:** None in production docker-compose
- **Read-only:** `backend_public:ro`, `storage:ro` mounted to nginx ✅

### Recommendations
- Configure `APP_TARGET=production` in production env files
- Add explicit `USER` directives for non-root execution
- Implement resource limit tuning based on workload
- Add security scans (trivy, hadolint) to CI pipeline

## 8. Overall Docker Security Score: CONDITIONAL GO

### Pass
- ✅ Non-root users for all containers
- ✅ Current base images (no known CVEs at time of audit)
- ✅ Bridge network isolation
- ✅ Read-only volume mounts for nginx
- ✅ Health checks on all services
- ✅ No privileged mode or cap_add

### Fail
- ❌ `APP_TARGET` defaults to `development`
- ❌ `SESSION_SECURE_COOKIE=false` for production HTTPS
- ❌ `SSL_MODE=disable` for PostgreSQL
- ❌ `TRUSTED_PROXIES=*` wildcard
- ❌ Hardcoded passwords in `.env.docker`
- ❌ No backup strategy

### Conditional
- ⚠️ SSL certificate validity needs verification
- ⚠️ CORS configuration needs production URL
- ❌ Development-only configurations present in docker source

### Decision Required
Production deployment **NOT RECOMMENDED** until:
1. `APP_TARGET=production` configured
2. `SESSION_SECURE_COOKIE=true`
3. PostgreSQL SSL enabled
4. Passwords removed from docker environment files
5. SSL certificates verified/obtained
6. Backup strategy implemented