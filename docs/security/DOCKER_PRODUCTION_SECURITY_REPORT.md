# Docker Production Security Report

**Audit Date:** 2026-12-17
**Project:** Church Management System
**Infrastructure:** Docker Compose (6 services, bridge network)

## 1. Container Hardening Assessment

### Container User Configuration

| Service | User | Status | Risk |
|---------|------|--------|------|
| postgres | `postgres` (default) | ✅ Non-root | Image default; no `user` directive in compose |
| app (PHP-FPM) | `www-data` (default) | ✅ Non-root | Image default; no `user` directive in compose |
| nginx | `root` (default) | ⚠️ Runs as root | Nginx master process needs root for port 80/443; worker processes can be restricted |
| frontend | `root` (default) | ⚠️ Runs as root | Development only; should not run in production |
| worker | `www-data` (via image) | ✅ Non-root | Inherited from app image |
| scheduler | `www-data` (via image) | ✅ Non-root | Inherited from app image |

### ⚠️ Nginx as Root
- **Standard practice:** Nginx master process runs as root to bind to ports < 1024 (80, 443)
- **Worker processes:** Can and should run as non-root user
- **Current config:** No `user` directive specified in nginx.conf
- **Recommendation:** Add `user www-data;` to nginx.conf to restrict worker processes
- **Risk level:** Low (expected behavior for port binding), but should be explicit

### ✅ Positive: No Privileged Mode
- No `privileged: true` in docker-compose
- No `cap_add: [ALL]` or similar
- No `devices:` device mappings
- Attack surface minimized by default capabilities only

## 2. Image Security Analysis

### Base Images

| Service | Image | Tag | Vulnerability Status | Notes |
|---------|-------|-----|---------------------|-------|
| postgres | `postgres:15-alpine` | 15-alpine | ✅ Current (as of audit date) | Minimal attack surface; musl libc vs glibc |
| nginx | `nginx:1.25-alpine` | 1.25-alpine | ✅ Current | Minimal; may have known alpine CVEs |
| backend (app/worker/scheduler) | `chproject_app` | `${IMAGE_TAG:-chproject_app}` | ⚠️ Build-dependent | Depends on local Docker build |
| frontend | `node:22-alpine` | 22-alpine | ✅ Current (dev) | Development only; production uses built artifacts |

### ⚠️ Build Context Concern
- **Backend image** built from `./backend` Dockerfile with `target: ${APP_TARGET:-development}`
- **Default target is `development`** - production builds may not be configured
- **Risk:** `docker compose up` may inadvertently use development-stage build
- **Fix:** Set `APP_TARGET=production` in production environment

### ✅ Alpine Minimal Base
- Both postgres and nginx use Alpine Linux
- Smaller attack surface than full Debian/Ubuntu
- `musl libc` may differ from glibc (affects some exploits)
- Standard practice for Docker production deployments

## 3. Network Security

### Bridge Network Topology
- **Network name:** `church_network`
- **Driver:** `bridge`
- **Scope:** Local to host/docker daemon
- **Inter-container communication:** Allowed by default
- **External access:** Only through published port mappings

### ✅ Positive Network Findings
- Isolation: Containers communicate via DNS hostnames, not IP addresses
- No host network mode used
- No external networking (host networking not enabled)
- DNS resolution via Docker embedded DNS (127.0.0.11)

### ⚠️ Bridge Network Risks
- **All containers can communicate with each other** by hostname
- **No implicit access control:** Any container can reach any other
- **DNS caching:** `resolver 127.0.0.11 valid=10s` in nginx may cache stale IPs
- **Container recreation:** If app container restarts, nginx cached IP may become stale (known issue documented in docker-compose.yml comments)

### Published Ports Analysis

| Service | Host→Container | Protocol | Exposure Level | Purpose |
|---------|---------------|----------|----------------|---------|
| postgres | 5433→5432 | TCP | ⚠️ Host-exposed | DB access for debugging/admin; not for production direct access |
| nginx | 8000→80 | TCP | ✅ Required | Public HTTP entry point |
| nginx | 443→SSL | TCP | ✅ Required | Public HTTPS entry point |
| frontend | 5173→5173 | TCP | ⚠️ Dev-only | Vite dev server; must be behind nginx in production |
| worker/scheduler | None | N/A | ✅ Not exposed | Internal only |

### ⚠️ Host PostgreSQL Exposure
- **Port 5433 mapped to host**
- **Risk:** If developer has PostgreSQL on host port 5432, conflict occurs
- **Recommendation:** Remove host port mapping in production; access via Docker DNS only
- **Use case justifications:** Migration tools, direct DB access for admin

## 4. Volume & File System Security

### Volume Configuration

| Volume | Type | Mount Path | Access | Purpose |
|--------|------|------------|--------|---------|
| `backend_storage` | Named volume | `/var/www/storage` | Read-write (app) | Laravel storage (sessions, queues, files) |
| `postgres_data` | Named volume | `/var/lib/postgresql/data` | RW (postgres) | PostgreSQL data directory |
| `backend_public` | Bind mount (ro) | `/var/www/public` | Read-only (nginx) | Static assets, images |
| `./backend/public` → `/var/www/public:ro` | Bind mount (ro) | `/var/www/public` | Read-only (nginx) | Public folder |
| `backend_storage` → `/var/www/storage:ro` | Bind mount (ro) | `/var/www/storage` | Read-only (nginx) | Storage assets via nginx |

### ✅ Positive: Read-Only Web Roots
- `backend_public:ro` mounted to nginx → prevents nginx from writing to public
- `backend_storage:ro` mounted to nginx → prevents nginx from modifying storage
- Prevents web-based file upload attacks from modifying system files

### ⚠️ App Container Write Access
- App (PHP-FPM) writes to `backend_storage` (named volume) ✅
- App writes to `./backend/public` - should be via storage link only
- ⚠️ Risk: If storage link not properly configured, app may write to public directory

### Recommendations
1. Add `user www-data;` to nginx.conf for worker process restriction
2. Set `APP_TARGET=production` in all production env files
3. Remove host port 5433 mapping in production; access via Docker DNS
4. Remove or restrict frontend 5173 port mapping in production
5. Implement runtime security scanning (trivy, hadolint) in CI pipeline

## 5. Resource Controls

### Current Limits

| Service | Memory Limit | CPU Limit | Swap |
|---------|-------------|-----------|------|
| postgres | 256M | 0.5 | - |
| app | 512M | 1.0 | - |
| nginx | 128M | 0.3 | - |
| frontend | 1G | 1.0 | - |
| worker | 256M | 0.5 | - |
| scheduler | 128M | 0.3 | - |

### ⚠️ Potential Insufficiency
- **PostgreSQL 256M:** May be insufficient for church_management database with growth
- **Nginx 128M:** May limit concurrent connections under load
- **Worker 256M:** May kill queue workers under heavy load
- **Scheduler 128M:** May not hold long-running scheduled tasks

### Recommendations
1. **Monitor actual usage** before finalizing limits
2. **Set memory limits** to 2-3x expected peak usage
3. **Set CPU limits** based on concurrent request profile
4. **Configure memory swap** behavior if needed

## 6. Docker Production Security Status: CONDITIONAL GO

### Pass
- ✅ No privileged mode or extra capabilities
- ✅ Non-root users for app, worker, scheduler (www-data, postgres)
- ✅ Bridge network isolation
- ✅ Read-only volume mounts for nginx web roots
- ✅ Health checks on all services
- ✅ Minimal base images (Alpine)
- ✅ No host network mode

### Fail
- ❌ `APP_TARGET` defaults to `development`; production target not configured
- ❌ Host port 5433 exposed (may conflict with host PostgreSQL)
- ❌ Frontend port 5173 exposed (should be behind nginx in production)
- ❌ Nginx worker processes run as root (no `user` directive)
- ❌ No resource limit monitoring or tuning

### Conditional
- ⚠️ Bridge network allows all-to-all communication (no implicit segmentation)
- ⚠️ DNS caching may cause stale IP issues on container recreation
- ⚠️ Build target default may cause wrong image deployment
- ⚠️ Resource limits may be insufficient for production workload

### Required Actions
1. **Set `APP_TARGET=production`** in docker-compose.yml env overrides or production .env
2. **Remove host port mapping for PostgreSQL** (access via Docker DNS only)
3. **Remove or restrict frontend 5173 port** in production compose
4. **Add `user www-data;` to nginx.conf** for worker process restriction
5. **Review and tune resource limits** based on production workload profiling
6. **Add security scanning** (trivy, hadolint) to CI pipeline

### Production Decision
**CONDITIONAL GO** - Docker production security has several critical configuration issues that must be resolved before production deployment, primarily the development default target and exposed host ports.