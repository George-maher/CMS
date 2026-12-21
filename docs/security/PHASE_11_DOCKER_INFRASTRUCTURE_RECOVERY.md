# Phase 11 — Docker Infrastructure Recovery

**Section:** 1 (Priority 1)
**Date:** 2026-12-19
**Status:** ✅ **VERIFIED — Docker daemon recovered and healthy; all 6 services running**

---

## 1. What Phase 10 reported

Phase 10 (2026-12-17) recorded the Docker daemon as unreachable from its shell:

> "Docker daemon not running — `docker exec`, `docker run` not available"
> — `PHASE_10_REMEDIATION_SUMMARY.md` §Priority 2, 3, 4, 6, 7

That single environmental failure is the root cause of 5 of the 7 Phase 10
priorities being "designed but not verified". This section re-tests that
assumption instead of accepting it.

---

## 2. Diagnosis

### 2.1 Root cause of the Phase 10 failure

Docker Desktop was **installed** but its Linux engine was not running during the
Phase 10 session. The CLI existed (`docker.exe`), so `docker version` printed the
client block and then failed on the server block. Every compose/exec call
therefore failed, which was correctly recorded as "daemon unavailable".

At the start of Phase 11 the engine was already up (Docker Desktop auto-start).
No reinstall, no WSL reconfiguration, no system-wide setting change was needed or
performed.

### 2.2 Verification sequence (actual commands)

| # | Command | Result | Evidence |
|---|---|---|---|
| 1 | `docker version` | exit 0 — client 29.9.3 + **server 29.9.3** | `evidence/phase11/01-docker-version.txt` |
| 2 | `docker info` | exit 0 — 6 containers running, overlayfs, cgroup v2 | `evidence/phase11/01-docker-info.txt` |
| 3 | `docker compose version` | exit 0 — **v5.7.0** | `evidence/phase11/01-docker-compose-version.txt` |
| 4 | `docker context ls` | `desktop-linux *` active, endpoint `npipe:////./pipe/dockerDesktopLinuxEngine` | `evidence/phase11/01-docker-context.txt` |
| 5 | `docker compose ps` | exit 0 — 6/6 services `running`, all `healthy` | `evidence/phase11/01-compose-ps.txt` |
| 6 | `docker ps -a` | 6 containers, none stopped | `evidence/phase11/01-docker-ps.txt` |

**Docker endpoint resolution:** the active context is `desktop-linux`, not the
legacy `default` context. On Windows, the legacy `default` context points at
`npipe:////./pipe/docker_engine` and fails on modern Docker Desktop. Phase 10's
failure is consistent with a stopped engine, not with a wrong context.

**WSL2 integration:** the engine reports `KernelVersion 6.6.87.2-microsoft-standard-WSL2`,
`OperatingSystem Docker Desktop`, `OSType linux`. The WSL2 backend is working.

### 2.3 Recovery actions taken

**None required.** The daemon was healthy at capture time. Phase 11 performed a
read-only diagnosis to prove it, then proceeded. This is recorded explicitly so
that Phase 11 does not claim credit for a recovery it did not perform.

---

## 3. Environment baseline

```
Docker CLI            29.9.3 (windows/amd64), API 1.56
Docker Engine         29.9.3 (linux/amd64), containerd v2.4.2, runc 1.5.2
Docker Desktop        4.99.0 (245822)
Compose plugin        v5.7.0
Active context        desktop-linux
Engine storage        overlayfs (containerd snapshotter)
Cgroup                v2, cgroupfs
Host resources seen   12 CPU, 7.96 GB RAM
```

---

## 4. Service inventory (verified, not assumed)

Six services — matching the Phase 10 count — confirmed from the live engine and
from `docker-compose.yml` + `docker-compose.override.yml`.

| Service | Container | Image | Health | Published | Restart | Mem limit | Privileged | Rootfs RO |
|---|---|---|---|---|---|---|---|---|
| postgres | `church_postgres` | `chproject-postgres` | healthy | `5433→5432` | unless-stopped | 256M | no | no |
| app | `church_app` | `chproject_app` | healthy | — (9000) | unless-stopped | 512M | no | no |
| worker | `church_worker` | `chproject_app` | healthy | — | unless-stopped | 256M | no | no |
| scheduler | `church_scheduler` | `chproject_app` | healthy | — | unless-stopped | 128M | no | no |
| nginx | `church_nginx` | `chproject-nginx` | healthy | `8000→80` | unless-stopped | 128M | no | no |
| frontend | `church_frontend` | `chproject-frontend` | healthy | `3000→5173` | unless-stopped | 1G | no | no |

**Networks:** all six attach only to `chproject_church_network` (bridge,
`14eceb48c940`). No `host` network, no `network_mode: host`.

**Volumes (must never be removed):**

| Volume | Mount | Used by |
|---|---|---|
| `chproject_postgres_data` | `/var/lib/postgresql/data` | postgres |
| `chproject_backend_storage` | `/var/www/storage` | app, worker, scheduler, nginx (ro) |

**Images present at baseline:** `chproject_app:latest` (1.22 GB),
`chproject-frontend:latest` (842 MB), `chproject-postgres:latest` (432 MB),
`chproject-nginx:latest` (83 MB), plus unrelated `postgres:16` and buildkit.

Evidence: `evidence/phase11/01-docker-inspect-summary.txt`,
`01-docker-images.txt`, `01-docker-volumes.txt`, `01-docker-networks.txt`.

---

## 5. Findings that change the Phase 10 picture

Recovering Docker invalidates several "design only" claims. The following were
observed live and are carried into the relevant Phase 11 sections:

| # | Finding | Impact |
|---|---|---|
| F1 | The compose stack runs the **development** targets with host bind mounts (`./backend:/var/www`, Vite dev server on 5173). This is not a production runtime. | Section 5 must build and run the `production` targets separately. |
| F2 | PostgreSQL is published on `0.0.0.0:5433` — reachable from the LAN, not just localhost. | Section 3/4 network hardening. |
| F3 | PostgreSQL `ssl = off` on the running instance. | The `DB_SSLMODE=require` recorded as "✅ enabled" in Phase 10 is **not actually in force**; the compose override sets `DB_SSLMODE=prefer`, which silently falls back to plaintext. Section 4. |
| F4 | Frontend dev server published on `0.0.0.0:3000` in addition to nginx on 8000. | Production overlay must expose only the reverse proxy. |
| F5 | `docker/nginx/default.conf` contains **duplicated `add_header Content-Security-Policy` lines** (two identical CSP headers per server block). nginx emits the header twice. | Confirmed configuration defect; fixed in Section 3 without changing the policy. |
| F6 | `docker/nginx/ssl/` is empty in the repo; certs are generated **inside** the container at start by `generate-ssl.sh` (self-signed, CN=localhost). | Self-signed ≠ public TLS. Section 3. |
| F7 | `backend/.env` targets `127.0.0.1:5432` = the **host PostgreSQL 18**, while the stack uses Docker PG15 on 5433. | Two distinct dev databases; documented in the preservation manifest, both preserved. |
| F8 | Container images are unpinned (`php:8.3-fpm`, `nginx:1.25-alpine`, `node:22-alpine`, `postgres:15-alpine`) and no production image has been built. | Section 5. |

---

## 6. Preservation of the existing stack

Phase 11 did **not**:

- stop, remove or recreate the six development containers
- remove or prune any volume
- rebuild `chproject_app:latest` (production builds use tag `chproject_app:phase11-prod`)
- run `docker compose down` in any form

All new containers created in later sections are additive and isolated:
`church_restore_verify` (restore target), `chproject_prodtest_*` (production
stack), `church_pg_ssl_verify` (SSL verification).

---

## 7. Section verdict

| Requirement | Result |
|---|---|
| Docker CLI available | ✅ VERIFIED (29.9.3) |
| Engine reachable | ✅ VERIFIED (29.9.3, exit 0) |
| Compose available | ✅ VERIFIED (v5.7.0) |
| 6 services healthy | ✅ VERIFIED (6/6 healthy) |
| Existing volumes preserved | ✅ VERIFIED |
| Existing containers preserved | ✅ VERIFIED |
| Recovery needed | ⚠️ NOT APPLICABLE — daemon was already healthy |

**Docker-dependent sections (2, 3, 4, 5, 6, 7, 8) are therefore unblocked.**
