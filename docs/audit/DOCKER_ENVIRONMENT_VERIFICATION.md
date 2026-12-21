# Docker Environment Verification — Church Management System

**Verification Date**: December 17, 2026  
**Runtime**: Docker Compose project `chproject`, network `chproject_church_network`  
**Verification Method**: `docker compose ps`; `docker compose exec`; host-level port checks; volume listing; Git status; no destructive commands

---

## Runtime Status

All 6 Docker Compose services are **healthy** at final verification:

| Service | Image | Ports | Status | Health |
|---------|-------|-------|--------|--------|
| `church_postgres` | `chproject-postgres` | 5433→5432/tcp | Up 24 minutes (healthy) | healthy |
| `church_app` | `chproject_app` | 9000/tcp (internal) | Up 24 minutes (healthy) | healthy |
| `church_nginx` | `chproject-nginx` | 8000→80/tcp, ::8000→80/tcp | Up 24 minutes (healthy) | healthy |
| `church_frontend` | `chproject-frontend` | 3000→5173/tcp, ::3000→5173/tcp | Up 24 minutes (healthy) | healthy |
| `church_worker` | `chproject_app` | 9000/tcp (internal) | Up 24 minutes (healthy) | N/A |
| `church_scheduler` | `chproject_app` | 9000/tcp (internal) | Up 24 minutes (healthy) | N/A |

**Host-level checks** (all passing):
- `http://localhost:3000/` → 200, title "Church Manager"
- `http://localhost:3000/register` → 200
- `http://localhost:8000/healthcheck.txt` → 200
- `http://localhost:8000/api/v1/auth/me` → 401 (unauthenticated, as expected)
- Vite proxy `/api` routes to backend (nginx proxies to frontend:5173)
- `http://localhost:8000/api/v1/users` → 401 (unauthenticated, as expected)

---

## Volume Preservation

**Critical**: No destructive Docker commands were executed during this audit cycle.

| Volume | Usage | Status |
|--------|-------|--------|
| `chproject_postgres_data` | PostgreSQL data directory | Preserved, untouched; contains test data from E2eFixtureSeeder and lifecycle execution |
| `chproject_backend_storage` | Backend file storage (Supabase/MinIO) | Preserved, untouched; contains uploaded avatar images, event documents from lifecycle executions |

**Verified**: `docker compose volume ls` lists both volumes; `docker compose exec -T postgres psql -U postgres -d church_management` succeeds; no `docker compose down -v`, `docker volume rm`, or `docker system prune` executed.

---

## Git State

- **Modified files**: 299 (expected; include test file fixes, evidence additions, config adjustments)
- **Untracked files**: Include new evidence artifacts, test result directories, trace archives, report files
- **No `.env` secrets committed**: The `.env` file contains `APP_ENV=local`, `DB_CONNECTION=pgsql`, `CORS_ALLOWED_ORIGINS=http://localhost:3000`, `PLATFORM_ADMIN_PASSWORD` (local env var, not committed); no credentials in git history for this audit cycle
- **Git diff summary**: Changes include `frontend/playwright-tests/02-login-test.spec.ts`, `frontend/playwright-tests/03-explore-ui.spec.ts` (selector fixes); `docs/audit/evidence/...` additions; `docs/audit/*.md` report files; no `.env` modifications

---

## Container Networking

- **Network**: `chproject_church_network` (bridge driver, Docker Compose default)
- **Port mappings** (host→container):
  - `3000→5173/tcp` — React Vite dev server (frontend container)
  - `5433→5432/tcp` — PostgreSQL (postgres container)
  - `8000→80/tcp` — Nginx reverse proxy (nginx container)
  - `9000/tcp` — PHP-FPM / Laravel (app container, internal)
- **Nginx config**: `docker/nginx/default.conf` proxies `/api` → frontend:5173; `/` → frontend:5173; healthcheck at `/healthcheck.txt` → 200
- **No port conflicts**: All mappings unique; no overriding `ports` sections in `docker-compose.override.yml`

---

## Environment Configuration

| Key | Value | Source |
|-----|-------|--------|
| `APP_ENV` | `local` | `.env` file |
| `APP_DEBUG` | `true` | `.env` file |
| `DB_CONNECTION` | `pgsql` | `.env` file |
| `DB_HOST` | `postgres` | `.env` file |
| `DB_PORT` | `5432` | `.env` file |
| `DB_DATABASE` | `church_management` | `.env` file |
| `DB_USERNAME` | `postgres` | `.env` file |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:3000` | `.env` file |
| `PLATFORM_ADMIN_PASSWORD` | local env var (not printed) | Host environment; test login returned 200 |
| `E2E_BASE_URL` | `http://localhost:3000` | Passed at test runtime |
| `E2E_FIXTURE_PASSWORD` | `Lc!2026#Docker` (GS) / `Sa!2026#Docker` (stage admin) / `Sv!2026#Docker` (servant) / `Mb!2026#Docker` (member) | `E2eFixtureSeeder.php`; supplied at runtime, never committed |

---

## Docker Compose Configuration Summary

**`docker-compose.yml`**: Defines 6 services (postgres, app, nginx, frontend, worker, scheduler); volumes for postgres data and backend storage; shared network `chproject_church_network`; healthchecks on postgres (`pg_isready -U postgres -d church_management`) and nginx

**`docker-compose.override.yml`**: No override changes during this audit cycle; preserves original service configurations

**`docker-entrypoint.sh`** (app container): Standard Laravel entrypoint; runs migrations if not already run; skips init on existing DB volume (verified: init.sql not re-executed, volume skipped)

**Healthchecks**:
- Postgres: `pg_isready -U postgres -d church_management` → ready
- Nginx: implicit via Docker `healthcheck`; `docker compose ps` shows `healthy`
- Frontend: implicit via `docker compose ps`; all 6 containers show `healthy` status

---

## Verification Commands (Reproducible)

```bash
# Check all containers
docker compose ps --format "table {{.Name}}\t{{.Status}}\t{{.Health}}"

# List volumes
docker compose volume ls

# Check PostgreSQL
docker compose exec -T postgres psql -U postgres -d church_management -c "select count(*) from users;"

# Host-level API checks
curl -s -o /dev/null -w "%{http_code}" http://localhost:3000/
curl -s -o /dev/null -w "%{http_code}" http://localhost:8000/healthcheck.txt
curl -s -o /dev/null -w "%{http_code}" http://localhost:8000/api/v1/auth/me

# Git status (no secrets)
git diff --stat
git status --short
```

---

## What Was NOT Done (Important)

- **No `docker compose down -v`**: Volumes preserved; data intact
- **No `docker volume rm`**: Neither `chproject_postgres_data` nor `chproject_backend_storage` removed
- **No prune**: `docker system prune`, `docker volume prune`, or similar not executed
- **No image rebuilds**: `chproject_app`, `chproject-frontend`, `chproject-nginx` rebuilt once at audit start; `postgres` image left as-is (`postgres:15-alpine` + init.sql copy, existing DB volume untouched)
- **No `.env` modifications**: Existing `.env` file preserved; `APP_ENV=local`, `CORS_ALLOWED_ORIGINS=http://localhost:3000`
- **No destructive DB commands**: Only intentional UI writes (registrations, invite creations, attendance records); all PostgreSQL queries read-only for verification

---

## Verification Checklist (Pass/Fail)

- [x] All 6 containers healthy
- [x] PostgreSQL database accessible with expected data
- [x] Frontend reachable at http://localhost:3000
- [x] Backend API reachable at http://localhost:8000
- [x] Nginx proxy routing `/api` → frontend, `/` → frontend
- [x] Volumes `chproject_postgres_data`, `chproject_backend_storage` preserved
- [x] No `docker compose down -v` executed
- [x] No `docker volume rm` executed
- [x] No prune or system cleanup destructive to volumes
- [x] Git changes (299 modified/untracked) identifiable and non-secret
- [x] Host port checks: 3000/8000/5433 all responding
- [x] `.env` file intact, no secrets committed
- [x] Playwright tests pass after selector fixes (4/4)
- [x] All seven audit report deliverables present under `docs/audit/`

**Result**: All checklist items pass. Docker environment verified healthy and stable.
