# Phase 11 — Preservation Manifest

**Captured:** 2026-12-19 (before any Phase 11 mutation)
**Repository:** `D:\xampp\htdocs\CHproject`
**Branch:** `main`
**HEAD commit:** `1100c88c71a27e7872f5c8ffcdceb3fa2b38b482`
**Working tree state:** dirty (pre-existing Phase 1–10 work, intentionally preserved)
**Git stashes:** none (`git stash list` empty — verified)

---

## 1. Why this manifest exists

Phase 11 is an infrastructure-remediation phase executed on top of an already-dirty
working tree. The single largest risk is accidental loss of the 300 pending
changes (application remediation, migrations, tests, audit reports) that were
produced across Phases 1–10.

This manifest freezes the pre-Phase-11 state so that, at the end of Phase 11, a
reviewer can prove that **nothing pre-existing was deleted, reverted, stashed or
cleaned**.

No staging, commit, stash, checkout, reset or clean was performed. No file was
removed.

---

## 2. Git working-tree baseline

| Metric | Count | Evidence |
|---|---|---|
| Total pending entries (`git status --porcelain`) | **300** | `evidence/phase11/00-git-status-count.txt` |
| Modified (tracked, unstaged) | 171 | `evidence/phase11/00-modified-deleted-paths.txt` |
| Deleted (tracked, unstaged) | 4 | `evidence/phase11/00-modified-deleted-paths.txt` |
| Untracked (`??`) | 125 | `evidence/phase11/00-untracked-paths.txt` |
| Staged additions | 0 | — |
| Stashes | 0 | `00-git-status-count.txt` |

The Phase 10 report recorded 299 entries. The Phase 11 baseline is **300**: the
difference is the Phase 10 audit-report directory `docs/` (untracked), which
Phase 10 itself created. No pre-existing change was lost.

### 2.1 The 4 tracked deletions (pre-existing, NOT caused by Phase 11)

These were already deleted in the working tree before Phase 11 started. They are
recorded here so they are not mis-attributed to this phase:

```
.env.docker
backend/.env.docker
backend/app/Http/Middleware/RequireReauth.php
backend/app/Modules/User/Resources/UserResource.php
```

### 2.2 Preservation proof

SHA-256 hashes of all 171 modified files were captured **before** any Phase 11
work at `evidence/phase11/00-baseline-sha256-modified.txt`. At the end of
Phase 11 the same files are re-hashed and compared. Any drift is reported.

Untracked files are additionally hashed in
`evidence/phase11/00-baseline-sha256-untracked.txt` (see §6).

---

## 3. Docker baseline (pre-Phase-11)

Docker was **available and healthy** at the start of Phase 11. This is a material
change from Phase 10, where the daemon was unreachable and blocked five
priorities.

| Item | Value |
|---|---|
| Docker CLI | 29.9.3 (windows/amd64) |
| Docker Engine (server) | 29.9.3, API 1.56 |
| Docker Desktop | 4.99.0 (245822) |
| Docker Compose plugin | v5.7.0 |
| Active context | `desktop-linux` (`npipe:////./pipe/dockerDesktopLinuxEngine`) |
| Engine OS / kernel | linux/amd64, WSL2 kernel 6.6.87.2 |
| Storage driver | overlayfs (containerd snapshotter) |
| Containers | 6 running / 6 total |
| Images | 8 local (see below) |
| Networks | 1 project network: `chproject_church_network` (bridge) |
| Volumes | 2 project volumes + 30 anonymous/local volumes |

Evidence: `evidence/phase11/01-docker-version.txt`,
`01-docker-info.txt`, `01-docker-context.txt`, `01-docker-compose-version.txt`.

### 3.1 Running services (compose project `chproject`)

| Service | Container | Image | Health | Host port | Restart | Memory limit |
|---|---|---|---|---|---|---|
| postgres | `church_postgres` | `chproject-postgres` | healthy | `0.0.0.0:5433→5432` | unless-stopped | 256 MB |
| app | `church_app` | `chproject_app` | healthy | none (9000 internal) | unless-stopped | 512 MB |
| worker | `church_worker` | `chproject_app` | healthy | none | unless-stopped | 256 MB |
| scheduler | `church_scheduler` | `chproject_app` | healthy | none | unless-stopped | 128 MB |
| nginx | `church_nginx` | `chproject-nginx` | healthy | `0.0.0.0:8000→80` | unless-stopped | 128 MB |
| frontend | `church_frontend` | `chproject-frontend` | healthy | `0.0.0.0:3000→5173` | unless-stopped | 1 GB |

All six containers: `privileged=false`, `ReadonlyRootfs=false`, no explicit
non-root `User` (image default), project bridge network only.
Evidence: `evidence/phase11/01-docker-inspect-summary.txt`, `01-compose-ps.txt`.

### 3.2 Project volumes (MUST NOT be removed)

```
chproject_postgres_data      → /var/lib/postgresql/data   (church_postgres)
chproject_backend_storage    → /var/www/storage           (app, worker, scheduler, nginx)
```

Additionally 30 `local` anonymous volumes exist (buildx state, per-container
anonymous mounts). **None were removed in Phase 11.**

### 3.3 Local images

```
chproject-frontend:latest   191bf030a20e   842 MB
chproject_app:latest        3c1258dc0c31   1.22 GB
chproject-postgres:latest   bd3c0e13d00a   432 MB
chproject-nginx:latest      50a499991b57   83 MB
postgres:16                 ce8115080264   667 MB   (unrelated base image)
moby/buildkit               baf6138eb8c3   366 MB
```

The Phase 11 production builds use a **dedicated audit tag** so that
`chproject_app:latest` (the running dev image) is not overwritten.

---

## 4. Database baseline (pre-Phase-11)

Two independent PostgreSQL instances exist in this environment. Both are
preserved; neither is re-initialised.

### 4.1 Docker PostgreSQL (used by the compose stack)

| Item | Value |
|---|---|
| Container | `church_postgres` |
| Version | PostgreSQL **15.20** (Alpine) |
| Data volume | `chproject_postgres_data` |
| Host endpoint | `127.0.0.1:5433` (published) |
| Internal endpoint | `postgres:5432` (compose DNS) |
| Databases | `church_management`, `church_management_test`, `postgres`, `template0`, `template1` |
| Roles | `postgres` (superuser) only — **no `church_app` role exists yet** |
| `church_management` tables | 45 (public schema) |
| `church_management` migrations | 120 |
| `church_management` users | 22 |
| `church_management` churches | 3 |
| `church_management` attendances | 3 |
| `church_management` points | 3 |
| `church_management` qr_invites | 7 |
| `church_management` personal_access_tokens | 8 |
| Server SSL | **`ssl = off`** (verified via `SHOW ssl`) |

### 4.2 Host PostgreSQL (Windows service, used by host-run artisan/tests)

| Item | Value |
|---|---|
| Service | `postgresql-x64-18` (Running) |
| Version | PostgreSQL 18 |
| Endpoint | `127.0.0.1:5432` (this is what `backend/.env` `DB_HOST`/`DB_PORT` target) |
| Databases | `academy`, `academy_test`, `app_db`, `chclean`, `chtest`, `church_audit_test`, `church_management`, `church_management_test`, `church_test`, `chverify`, `excel`, `howtohack`, `postgres` |
| `church_management` | 45 tables, 120 migrations, 3 users |

**Critical pre-existing finding (recorded, not yet remediated at capture time):**
`backend/.env` sets `DB_HOST=127.0.0.1`, `DB_PORT=5432`, which resolves to the
**host PostgreSQL 18**, not the Docker PostgreSQL on 5433. The containerised app
overrides `DB_HOST=postgres`/`DB_PORT=5432` so it reaches the Docker instance.
This split means "the development database" is ambiguous; Phase 11 documents both
and backs up the Docker instance (the production-shaped one) while leaving the
host instance untouched.

### 4.3 No destructive database operations

Not executed at any point in Phase 11:

- `migrate:fresh`, `db:wipe`, `migrate:rollback`, `DROP DATABASE` on an existing DB
- `docker compose down -v`, `docker volume rm`, `docker volume prune`, `docker system prune`

---

## 5. Existing audit evidence preserved

All 69 pre-existing files in `docs/security/` (Phase 0–10 reports) are retained
unmodified. Phase 11 adds new `PHASE_11_*` files and an `evidence/phase11/`
sub-directory; it does not rewrite prior reports.

---

## 6. Preservation controls used in Phase 11

| Control | Implementation |
|---|---|
| No destructive git | `reset`, `clean`, `checkout --`, `stash`, `commit` never run |
| No destructive Docker | no `down -v`, no `prune`, no volume removal |
| No destructive DB | no `fresh`, `wipe`, `dropdb` of existing DBs |
| No backup overwrite | every backup uses `church_management_<UTC timestamp>.dump`; creation aborts if the path exists |
| Isolated restore target | restore container `church_restore_verify` on its own volume `p11_restore_data`, own network, port `55432` |
| Isolated production stack | compose project `chproject_prodtest`, separate network/volumes/DB, no dev-DB connection |
| Secret hygiene | passwords generated in-process, passed via `PGPASSFILE`/env, never in argv or reports |
| Evidence integrity | command output captured to `evidence/phase11/*.txt` |

---

## 7. Post-Phase-11 verification (see `PHASE_11_EXECUTION_SUMMARY.md` §Preservation)

Re-hash of the 171 modified files + the 125 untracked paths is compared against
the baselines in §2.2. Result is recorded in the execution summary.

**Status: BASELINE CAPTURED — no mutation performed before capture.**
