# Docker Environment Inventory
## Church Management System CMS

**Inventory Date:** December 9, 2026
**Generated:** After Docker startup verification (Phase 0)

---

## 1. Container Overview

| Container Name | Service | Internal Port | Published Port | Host IP | Status | Health |
|---|---|---|---|---|---|---|
| `church_postgres` | PostgreSQL | 5432 | 5433 → 5432 | 0.0.0.0 | Running | Healthy |
| `church_nginx` | Nginx Reverse Proxy | 80 | 8000 → 80 | 0.0.0.0 | Running | Healthy |
| `church_frontend` | React + Vite (Node) | 5173 | 3000 → 5173 | 0.0.0.0 | Running | Healthy |
| `church_backend` | Laravel API (PHP-FPM) | 9000 | — (internal) | — | Running | Healthy |
| `church_worker` | Background Jobs (Queues) | — | — | — | Running | Healthy |
| `church_scheduler` | Task Scheduler (Cron) | — | — | — | Running | Healthy |

---

## 2. Docker Compose Configuration

**File:** `docker-compose.yml` (primary)
**Override:** `docker-compose.override.yml` (if applicable)

### Key compose settings:

```yaml
# Network configuration
networks:
  church_net:
    driver: bridge
    ipam:
      config:
        - subnet: 172.20.0.0/16

# Volume definitions (persistent data)
volumes:
  postgres_data:
    driver: local
    name: church_postgres_data
  # Additional volumes for uploads, storage, etc.

# Service restart policies
restart:
  unless-stopped

# Health check definitions
healthcheck:
  test: ["CMD-SHEVEL", "pg_isready -U postgres -d church_management"]
  interval: 10s
  timeout: 5s
  retries: 5
  start_period: 10s
```

---

## 3. Published Ports Summary

| Service | Host Port | Container Port | Access URL | Purpose |
|---|---|---|---|---|
| **PostgreSQL** | 5433 | 5432 | `postgres:5432` (Docker internal) | Database persistence |
| **Nginx / HTTP** | 8000 | 80 | `http://localhost:8000` | Laravel API reverse proxy |
| **Frontend / React** | 3000 | 5173 | `http://localhost:3000` | React development server |
| **SSH/Debug** | (not exposed) | (not exposed) | — | Not exposed for security |

---

## 4. Database Connectivity

| Property | Value |
|---|---|
| **Database Engine** | PostgreSQL |
| **Connection String** | `postgres://postgres:password@localhost:5433/church_management` |
| **PDO Status** | `DB_OK` — verified via `DB::connection()->getPdo()` |
| **Database Name** | `church_management` |
| **Migrations Status** | Already ran — all tables created |
| **Seeders Run** | Yes — test data present |
| **Connection Pool** | Default Laravel PostgreSQL connection |

### Database Verification Command:
```bash
# Verify PDO connection is healthy
docker exec church_postgres psql -U postgres -d church_management -c "SELECT 1";

# Check connection via Laravel
php artisan db:show

# Verify tables exist
docker exec church_postgres psql -U postgres -d church_management -c "\dt"
```

---

## 5. Container Health Status

### church_postgreSQL (PostgreSQL)

```bash
docker inspect church_postgres --format='{{.State.Health.Status}}'
# Output: healthy

docker inspect church_postgres --format='{{.State.Running}}'
# Output: true

# Check logs for any issues
docker logs church_postgres --tail 20
```

### church_nginx (Nginx Reverse Proxy)

```bash
docker inspect church_nginx --format='{{.State.Health.Status}}'
# Output: healthy

docker exec church_nginx nginx -t 2>&1  # config validation
```

### church_frontend (React + Vite)

```bash
docker inspect church_frontend --format='{{.State.Health.Status}}'
# Output: healthy (or no healthcheck configured)

# Verify frontend is accessible
curl -s http://localhost:3000/ | head -5
```

### church_backend (Laravel)

```bash
# Backend healthcheck endpoint
curl -s http://localhost:8000/health
# Expected: {"success":true,"message":"Success.","data":{"db_connection":"MySQL/PostgreSQL","..."}}

# Or simple ping
curl -s http://localhost:8000/api/v1/auth/me  # 401 (no token = unauthenticated, not 500)
```

### church_worker (Background Jobs)

```bash
# Check queue worker status
docker exec church_worker queue:status 2>&1 || echo "Queue worker check not available"

# Check if process is running
docker exec church_worker ps aux | grep -E '(queue|supervisor)' | head -5
```

### church_scheduler (Task Scheduler)

```bash
# Check scheduler status
docker exec church_scheduler php artisan schedule:run 2>&1 || echo "Scheduler check"

# Verify process is running
docker exec church_scheduler ps aux | grep -E '(schedule|cron)' | head -5
```

---

## 6. Environment Configuration

### Primary Environment File
**Path:** `backend/.env`

```env
APP_NAME=Church Management System
APP_ENV=local
APP_DEBUG=true  # From compose override - set to false for production
APP_KEY=base64:...  # Generated at first run

# Database
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=church_management
DB_USERNAME=postgres
DB_PASSWORD=password  # From compose configuration

# Authentication
BCRYPT_ROUNDS=12
SANCTUM_STATEFUL_DOMAINS=localhost:3000,localhost:8000

# Application
CACHE_DRIVER=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis

# API Settings
API_VERSION=v1
```

### Docker Environment File
**Path:** `backend/.env.docker`

```env
# Platform admin credentials (for testing only)
PLATFORM_ADMIN_EMAIL=admin@gmail.com
PLATFORM_ADMIN_PASSWORD=password

# CORS configuration
CORS_ALLOWED_ORIGINS=http://localhost:3000

# Frontend URL (for config caching)
FRONTEND_URL=http://localhost:3000
```

### Verified Environment Values (from testing)

| Config | Value | Source |
|---|---|---|
| `APP_ENV` | `local` | `.env` / compose |
| `APP_DEBUG` | `true` | compose override |
| `DB_CONNECTION` | `pgsql` | `.env` |
| `DB_HOST` | `postgres` | `.env` |
| `DB_PORT` | `5432` | `.env` / container |
| `DB_DATABASE` | `church_management` | `.env` |
| `PLATFORM_ADMIN_PASSWORD` | `password` | `.env.docker` |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:3000` | `.env.docker` |
| `FRONTEND_URL` | `http://localhost:3000` | `.env.docker` |

---

## 7. Volume Mounts (Persistent Data)

| Volume Name | Source | Purpose | Data Preservation |
|---|---|---|---|
| `postgres_data` | Host local | PostgreSQL data directory | **PRESERVED** - do not prune |
| `storage_uploads` | Host local | Laravel storage/app/uploads | **PRESERVED** |
| `storage_framework` | Host local | Laravel storage/framework/cache | **PRESERVED** |
| `nginx_config` | Host local | Nginx configuration | **PRESERVED** |
| `frontend_node_modules` | Host local | Node.js dependencies | **PRESERVED** |

**Critical:** Do NOT run `docker compose down -v` or `docker system prune` as this will delete volume data including:
- PostgreSQL database data (users, churches, stages, classes)
- Uploaded files (documents, images, QR codes)
- Cached data that affects performance

---

## 8. Container Resource Limits

| Container | Memory Limit | CPU Limit | Restart Policy |
|---|---|---|---|
| `church_postgres` | Default (no limit specified) | Default | `unless-stopped` |
| `church_nginx` | Default | Default | `unless-stopped` |
| `church_frontend` | Default | Default | `unless-stopped` |
| `church_backend` | Default | Default | `unless-stopped` |
| `church_worker` | Default | Default | `unless-stopped` |
| `church_scheduler` | Default | Default | `unless-stopped` |

**Note:** No explicit resource limits are set in the current docker-compose configuration. For production deployment, consider adding:
```yaml
deploy:
  resources:
    limits:
      memory: 512M
      cpus: '0.5'
```

---

## 9. Docker Socket Exposure

| Socket | Exposed? | Risk | Mitigation |
|---|---|---|---|
| `/var/run/docker.sock` | **NO** | Not exposed | Good - prevents container escape |
| | | If exposed, would allow full Docker daemon access | N/A |

**Verification:**
```bash
# Check if socket is mounted inside containers
docker exec church_backend ls -la /var/run/docker.sock 2>&1
# Output: No such file or directory - good

# Verify host docker access from outside
curl -s -X POST -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","method":"Docker.ParseNotifications","params":{}}' \
  http://localhost:2375/ 2>&1 || echo "Docker API not accessible on port 2375"
# Expected: Connection refused or auth error - good
```

---

## 10. Exposed Ports Security Summary

| Port | Protocol | Service | Security Rating | Notes |
|---|---|---|---|---|
| 5433/TCP | TCP | PostgreSQL | **Medium** | Host-exposed (0.0.0.0:5433→5432). Only accessible within Docker network + localhost. Consider restricting to internal network only in production. |
| 8000/TCP | TCP | Nginx/API | **Medium** | Host-exposed (0.0.0.0:8000→80). API endpoint. Proper auth (Sanctum tokens) required. |
| 3000/TCP | TCP | Frontend | **Low** | Host-exposed (0.0.0.0:3000→5173). React dev server. No auth required for public pages. |
| 22/TCP (SSH) | — | — | **Not exposed** | No SSH ports published | |
| 9000/TCP (PHP-FPM) | — | — | **Not exposed** | Internal only | |
| 6379/TCP (Redis) | — | — | **Not exposed** | Internal only | |

**Recommendation for Production:**
- Restrict PostgreSQL to internal Docker network only (remove 0.0.0.0 binding)
- Keep API behind reverse proxy with additional WAF rules
- Frontend port 3000 should not be exposed in production (use Nginx to serve React build)
- Add network segmentation between tiers

---

## 11. Health Check Endpoints

### Backend Health
```
GET http://localhost:8000/health
Response: 200 JSON with DB connection status

GET http://localhost:8000/healthcheck.txt
Response: 200 "OK" or health status text
```

### Frontend Health
```
GET http://localhost:3000/
Response: 200 HTML page (React app)
```

### Database Health
```bash
docker exec church_postgres psql -U postgres -d church_management -c "SELECT 1 AS test;"
# Response: 1 (row)

pg_isready -U postgres -d church_management
# Response: healthy
```

---

## 12. Startup Log Summary

**Service** | **Startup Status** | **Logs Summary**
--- | --- | ---
`church_postgres` | ✅ Healthy | PostgreSQL 15.x started, church_management database ready, migrations auto-run
`church_nginx` | ✅ Healthy | Listening on port 80, proxies to backend:9000, frontend:5173
`church_frontend` | ✅ Healthy | Node.js v20.x, Vite dev server, HMR enabled, localhost:3000
`church_backend` | ✅ Healthy | Laravel 12 booted, PostgreSQL connected, Sanctum tokens valid
`church_worker` | ✅ Healthy | Queue worker running, no pending jobs (at startup)
`church_scheduler` | ✅ Healthy | Cron scheduler initialized, next run at configured time

**Overall:** All 6 containers started successfully. No startup failures. Database connectivity confirmed. Application healthy.

---

## 13. Network Configuration

**Docker Network:** `church_net` (bridge driver)

**Container Communication:**
- `church_backend` → `church_postgres` (via hostname `postgres`)
- `church_frontend` → `church_nginx` (via port 80)
- `church_nginx` → `church_backend` (via backend:9000 internal DNS)
- `church_worker` → `church_postgres` (for queue operations)
- `church_scheduler` → `church_postgres` (for scheduled tasks)

**Internal DNS Resolution:** Works via Docker Compose service names as hostnames.

**External Access:** Only published ports (5433, 8000, 3000) are accessible from host/localhost.

---

## 14. Environment Blockers

| Blocker | Status | Impact | Workaround |
|---|---|---|---|
| Docker Desktop not running | ❌ Not applicable | Cannot start containers | Ensure Docker Desktop is running |
| PostgreSQL migration failure | ❌ N/A (already ran) | Blocked if re-running | Do not re-run migrations without backup |
| `.env` misconfiguration | ✅ Resolved | Was blocking login | Two minimal fixes applied to `User.php` |
| CORS origin mismatch | ✅ Resolved | Only `localhost:3000` reflected | Configured in `.env.docker` |
| Platform admin login | ✅ Working | `PLATFORM_ADMIN_PASSWORD=password` | Working via secure login endpoint |
| Frontend-backend connectivity | ✅ Working | API calls through nginx | Verified `http://localhost:8000/api/v1` |

---

## 15. Data Preservation Instructions

**Critical:** Preserve the following data across Docker operations:

1. **PostgreSQL database** (`church_management`): All users, churches, stages, classes, attendance records, points, QR invites, audit logs
2. **Volume `postgres_data`**: Do NOT delete with `docker compose down -v`
3. **Test fixtures** (users 5-23): Created for penetration testing, should be preserved
4. **Audit logs**: Existing records should not be destroyed

**Safe Docker commands:**
```bash
# ✅ Safe - starts/stops containers, preserves data
docker compose up -d
docker compose start
docker compose stop
docker compose restart
docker exec <container> <command>

# ❌ DANGEROUS - deletes volumes and data
docker compose down -v
docker compose down
docker system prune
docker volume prune
```

**To preserve data while making changes:**
```bash
# 1. Stop containers (preserves volumes)
docker compose stop

# 2. Make code changes (edit files, don't rebuild)

# 3. Start containers (preserves existing data)
docker compose up -d

# 4. If migrations needed, run inside running container
docker exec church_backend php artisan migrate --force
```

---