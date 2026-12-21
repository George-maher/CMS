# CI/CD and Docker Audit

## 1. CI Workflow (`.github/workflows/ci.yml`)

### Verified Configuration
- Single workflow file under `.github/workflows/` (`ci.yml`).
- Triggers: `push` to `main`, `pull_request`.
- **YAML validity:** parsed successfully with Symfony YAML (`CI_YAML_VALID`, exit 0).
- **Job `backend`:**
  - `composer validate --strict`
  - `composer audit --locked` / `composer audit --locked --no-dev`
  - `vendor/bin/phpstan analyse --level=max --memory-limit=1G --no-progress`
  - `vendor/bin/pint --test`
  - **No committed environment secrets** guard: fails if `git ls-files -- '.env.docker' 'backend/.env.docker'` is non-empty (lines 53–60).
  - Migration rollback lint (`php scripts/scan-broken-migration-rollbacks.php`).
  - PostgreSQL service container with `POSTGRES_DB: church_management_test` (lines 93–95).
  - DB env `DB_DATABASE: church_management_test` (line 113), matching `backend/phpunit.xml` forced env.
  - `php artisan migrate:fresh --force`, `php artisan tenant:audit`, `php artisan tenant:verify-schema`.
  - `php artisan test --testsuite=Security`, then full `php artisan test`.
- **Job `frontend`:**
  - `npm ci`, `npm run typecheck`, `npm run lint`, `npm run check:i18n`, `npm run build`, Vitest, and `npm audit --audit-level=high` (line 210).

### Findings

#### C-01 — Test database name mismatch between CI and PHPUnit (HIGH) — FIXED
- **Root cause:** CI provisioned/exported `church_test` while `phpunit.xml` forced `church_management_test`, so steps in the same job targeted different databases.
- **Fix:** Updated `.github/workflows/ci.yml` PostgreSQL service `POSTGRES_DB` and job env `DB_DATABASE` to `church_management_test` (with explanatory comments).
- **Verification:** YAML parses; local PostgreSQL run of the same sequence on `church_management_test` passes (migrate:fresh → tenant:audit → tenant:verify-schema → full suite 1169 passed).

#### C-02 — Missing explicit GitHub token permissions (MEDIUM) — FIXED
- **Root cause:** Workflow did not declare `permissions`, leaving default token permissions dependent on repository settings.
- **Fix:** Added top-level `permissions: contents: read`.
- **Verification:** YAML passes parse; workflow reviewed for `pull_request_target`/secret interpolation — none present.

#### C-03 — Tracked environment-file regression guard (HIGH) — FIXED
- **Root cause:** Historical incident where `.env.docker` was tracked despite `.gitignore`, shipping debug/password defaults (per workflow comment).
- **Fix:** CI step fails when `.env.docker` / `backend/.env.docker` is tracked.
- **Verification:** `git ls-files -- '.env' '.env.docker' 'backend/.env' 'backend/.env.docker' 'frontend/.env'` returns nothing; ignore rules confirmed with `git check-ignore -v`.

#### C-04 — `phpunit.xml` forced-env documentation drift (LOW) — FIXED
- `phpunit.xml` previously documented `DB_DATABASE` as not forced while CI targeted its own DB. Now `DB_DATABASE=church_management_test` is forced (`force="true"`) and the explanatory comment matches CI provisioning.
- Config parity is enforced by `PhpunitSuiteConfigurationTest` (passing).

## 2. Docker & Compose

### Static Validation Performed
| Check | Command | Result | Evidence |
|---|---|---|---|
| Dev compose render | `docker compose config` | exit 0 | `evidence/` (session output; compose override tracked) |
| Production compose render | `docker compose -f docker-compose.production.yml config` with dummy `P11_*` secrets | exit 0 | `evidence/production-compose-config.log` |

Production compose render confirmed:
- `APP_DEBUG=false`
- `DB_SSLMODE=verify-full`
- `DB_USERNAME=church_app`
- DB TLS certificate mounted at `/var/www/pg-tls/server.crt`
- P11 secrets provided via Docker secrets (no `env_file` in production compose)
- Resource limits present (`cpus: 1`, memory limit ~640 MiB for app service).

### Findings

#### C-05 — Docker daemon unavailable — runtime verification BLOCKED
- **Observed:** Docker CLI could not connect to `npipe:////./pipe/dockerDesktopLinuxEngine` (daemon not running in this environment).
- **Impact:** Could not build images, start Compose stacks, execute container entrypoint/healthchecks, validate Nginx runtime/TLS termination, or re-run the Docker-native Playwright E2E lifecycle.
- **Mitigation performed:** All static configuration checks (`docker compose config` dev + production, YAML parse, entrypoint/config/nginx static review) were completed; local non-Docker Playwright smoke was executed instead.
- **Status:** BLOCKED (infrastructure), documented in `REMAINING_FINDINGS.md`.

#### C-06 — Entrypoint/nginx fail-closed configuration — REVIEWED (STATIC)
- `backend/docker-entrypoint.sh`: fails closed if `DB_SSLMODE != verify-full`, `APP_DEBUG=true`, `APP_KEY` invalid/missing, or CA unreadable in production; hardens root-process ownership.
- `docker/nginx/production.conf`: `server_tokens off`, TLSv1.2/1.3, HSTS, CSP `default-src 'none'; frame-ancestors 'none'`, nosniff, `^~` static block with re-declared headers to preserve inheritance, client max body 20M.
- `docker-compose.yml`, `docker-compose.override.yml`, `docker-compose.production.yml` reviewed; no secrets committed; examples use `DB_SSLMODE=prefer` for local development, production requires `verify-full`.
- **Limitation:** Nginx runtime config test (`nginx -t`) was not executed because Docker daemon and local Nginx binary are unavailable.

#### C-07 — `.env.docker.example` / `backend/.env.docker.example` — REVIEWED
- Tracked examples are safe templates; local ignored `.env` / `.env.docker` files present on disk were not read/printed beyond metadata and were not modified.

## 3. Environment Toolchain Drift (LOW) — DOCUMENTED
- Local PHP 8.2.12 vs CI 8.3; local Node 24.14.1 vs CI Node 22; local SQLite/PG 18.4 vs CI service container.
- All local checks passed on these versions; CI-only steps (remote action execution, service container networking) could not be executed locally.

## CI/CD & Docker Verdict
CI workflow is valid, consistent with `phpunit.xml`, least-privilege, and guarded against tracked env files. Compose configurations render statically for dev and production. Container runtime, image builds, Nginx runtime, and Docker-native E2E remain unverified due to the unavailable Docker daemon and are documented as limitations.
