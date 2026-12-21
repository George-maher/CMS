# Final Deployment Checklist

**Date:** 2026-12-20
**Release decision:** **NO-GO** — do not deploy
**Authoritative report:** [`FINAL_PRODUCTION_READINESS_REPORT.md`](./FINAL_PRODUCTION_READINESS_REPORT.md)
**Findings:** [`FINAL_FINDINGS_REGISTER.md`](./FINAL_FINDINGS_REGISTER.md)

**Status key:** `[x]` verified locally · `[ ]` not satisfied / blocked / open

> This checklist is **not** deployment authorization. Any unchecked critical/high item below prevents deployment. Never mark Supabase TLS, backup/restore, or Docker/browser runtime checks complete without executed evidence from the real target environment.

## 1. Local Quality and Preservation Gates (Completed)

- [x] **PF-06 / PHPStan level max** — exit `0`, no errors, no suppressions/baselines.
  - `docs/production/evidence/phaseD/phpstan-final.txt`, `phpstan-final.exit.txt`
- [x] **PF-07 / Pint** — `--test` exit `0`; debug scripts archived outside active backend path.
  - `docs/production/evidence/phaseD/pint-final.txt`, `pint-final.exit.txt`
- [x] **PF-06 / Full PHPUnit on PostgreSQL** — exit `0`, 1131 tests / 4669 assertions.
  - `docs/production/evidence/phaseD/phpunit-postgres-full.txt`, `.exit.txt`, `phpunit-postgres-summary.txt`
- [x] **PF-09 / Security suite** — exit `0`, 381 tests / 1538 assertions against local test PostgreSQL on port 5432.
  - `docs/production/evidence/phaseG/phpunit-security.txt`, `.exit.txt`, `phpunit-security-summary.txt`
  - Diagnostic of initial wrong-port attempt retained at `docs/production/evidence/phaseG/phpunit-security-diagnostic.txt` (environment connection failure, not a test result).
- [x] **Frontend i18n** — exit `0`; EN/AR key parity 1495/1495.
  - `docs/production/evidence/phaseG/frontend/i18n.txt`, `.exit.txt`
- [x] **Frontend TypeScript** — exit `0`.
  - `docs/production/evidence/phaseG/frontend/typecheck.txt`, `.exit.txt`
- [x] **Frontend ESLint** — exit `0`.
  - `docs/production/evidence/phaseG/frontend/lint.txt`, `.exit.txt`
- [x] **Frontend Vitest** — exit `0`; 219 tests passed.
  - `docs/production/evidence/phaseG/frontend/vitest.txt`, `.exit.txt`
- [x] **Frontend production build** — exit `0`.
  - `docs/production/evidence/phaseG/frontend/build.txt`, `.exit.txt`
- [x] **PF-04 / Compose configuration validation** — dev, merged dev, and production configs exit `0` using explicit placeholder values.
  - `docs/production/evidence/phaseA/compose-dev.exit.txt`
  - `docs/production/evidence/phaseA/compose-dev-merged.exit.txt`
  - `docs/production/evidence/phaseA/compose-production-quiet.exit.txt`
  - `docs/production/evidence/phaseA/compose-production-structure.txt`
- [x] **PF-04 / Production environment boundary** — no `env_file`, no active `DB_SUPABASE_*` keys; explicit production settings; `DB_SSLMODE=verify-full`; CA path set; secure cookies/session encryption; `LOG_CHANNEL=stderr`; `TRUSTED_PROXIES=172.16.0.0/12` for the verification stack.
  - `docs/production/evidence/final-focused-checks.txt`
- [x] **Entrypoint syntax** — `bash -n backend/docker-entrypoint.sh` exit `0`.
- [x] **Preservation** — 656 baseline files unchanged; 11 intentional edits; 3 intentional hash-verified archives removed from active paths.
  - `docs/production/evidence/final-preservation-check.txt`
  - `docs/production/evidence/phase0/00-preservation-sha256-before.txt`
- [x] **Archive integrity** — archived legacy controller and debug scripts match baseline hashes; legacy controller has 0 active references.
  - `docs/production/evidence/final-focused-checks.txt`

## 2. Release Artifact and Owner Authorization (Blocking)

- [ ] **PF-07 / Immutable release candidate created** from deliberate staging/commit of intended files only.
  - Current HEAD `1100c88c71a27e7872f5c8ffcdceb3fa2b38b482` does not contain the dirty/uncommitted work; there is no immutable artifact to deploy or roll back to.
  - Owner must decide how to split/package the 670+ pre-existing dirty/untracked paths without destructive cleanup.
- [ ] **PF-10 / Production topology confirmed** by owner: Railway/Vercel + Supabase, or another approved topology.
  - `docker-compose.production.yml` is a local PG/TLS verification stack, not Supabase/Railway.
- [ ] **Explicit deployment authorization recorded** by release owner only after all blockers below are closed.
- [ ] **Domains/TLS ownership, DNS, CORS origins, Sanctum stateful domains, and trusted proxy ranges** confirmed for the real production entry points.

## 3. Supabase Database and TLS (Blocking — PF-01/PF-02)

- [ ] **Authorized Supabase project access** available through secret manager/platform variables (do not paste secrets into chat or commit them).
- [ ] **Least-privilege runtime role `church_app` provisioned/verified remotely**:
  - [ ] Runtime DML only; no DDL/table ownership/BYPASSRLS/superuser.
  - [ ] Dedicated PostgreSQL role password, never the Supabase `service_role` API key or `anon` key.
  - [ ] Optional `church_backup` role read-only for backups verified separately.
- [ ] **Production DB env configured**:
  - [ ] `DB_CONNECTION=pgsql`
  - [ ] `DB_HOST` = real Supabase Direct Connection host
  - [ ] `DB_PORT=5432`
  - [ ] `DB_DATABASE` = approved Supabase database
  - [ ] `DB_USERNAME=church_app`
  - [ ] `DB_PASSWORD` supplied from secret manager
  - [ ] `DB_SSLMODE=verify-full`
  - [ ] `PGSSLROOTCERT` points to readable mounted Supabase CA certificate
- [ ] **IPv6 egress verified** from the actual production runtime to Supabase Direct Connection (or approved alternative architecture documented and tested).
- [ ] **Executed Laravel PDO positive proof** from production runtime:
  - [ ] Connection succeeds through Laravel's `pgsql` connection using `verify-full` and CA.
  - [ ] `SELECT pg_backend_pid()` and `SELECT ssl, version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid()` return `ssl=true` with expected protocol/cipher.
  - [ ] Runtime query confirms current user is `church_app`.
- [ ] **Executed negative proofs** all fail closed:
  - [ ] Plaintext/`sslmode=disable` or `prefer` rejected/downgraded guard behavior verified.
  - [ ] Invalid CA rejected.
  - [ ] Hostname mismatch rejected.
  - [ ] Missing/unreadable CA fails startup.
- [ ] Evidence stored with commands (redacted), timestamps, and exact exit codes.
- [ ] **Currently BLOCKED:** no real Supabase host/credentials/CA in this environment; no candidate `.crt`/`.pem` files; no executed Supabase PDO proof.
  - `docs/production/evidence/final-external-prerequisites.txt`

## 4. Backup, Restore, and Disaster Recovery (Blocking — PF-03)

- [ ] **Encrypted backup implementation** (age/gpg or approved equivalent) integrated into backup job; encryption keys held separately from backup storage.
- [ ] **External versioned private storage** configured (offsite/cloud storage with retention/lifecycle; no plaintext dumps left on shared/cloud-synced local paths).
- [ ] **Scheduled execution** configured with documented retention/RPO/RTO.
- [ ] **Failure alerting** configured and tested.
- [ ] **SHA-256 and backup metadata** recorded for each artifact; no secrets in logs.
- [ ] **Isolated disposable restore drill executed** into a non-production test/restore database:
  - [ ] Restore succeeds with exact command/tool versions.
  - [ ] `verify_restore`-style parity checks pass: schema/migrations/tables/rows/FKs/orphans.
  - [ ] Measured restore duration supports documented RTO/RPO.
  - [ ] Evidence and artifact hashes stored.
- [ ] **Currently FAIL/BLOCKED:** `scripts/backup_postgres.ps1` marks `encrypted = $false`, has no external upload or encryption-tool indicators, and there is no schedule/alert/restore evidence. Supabase Free Plan has no automatic backups/PITR.
  - `docs/production/evidence/final-external-prerequisites.txt`

## 5. Docker and Runtime Security Verification (Blocking — PF-05)

- [ ] **Docker daemon/runtime available** or approved external runner accessible.
- [ ] **Production images built** from the approved immutable candidate; image digests recorded.
- [ ] **Isolated Compose project booted** (never reuse production data/volumes for verification).
- [ ] **Entrypoint fail-closed boot tests executed**:
  - [ ] Missing/invalid `APP_KEY`, `APP_ENV!=production`, debug enabled, unsafe `DB_SSLMODE`, missing/unreadable CA, missing DB credentials fail startup with no secret output.
  - [ ] Valid production environment reaches DB and `healthcheck.txt` health passes.
- [ ] **TLS/proxy checks:** HTTPS listener, HTTP→HTTPS redirect, certificate chain/hostname, HSTS/security headers, CORS allowed/denied origins, Sanctum stateful domains.
- [ ] **Container hardening checks:** non-root where practical, `no-new-privileges`, internal backend network/no data-tier egress, resource limits, bounded logs, no baked `.env`/uploads/logs, healthcheck/restart/shutdown behavior.
- [ ] **Browser/Playwright role and tenant matrix** against the isolated stack: public/auth flows, admin/assistant/stage admin/servant/member/platform admin dashboards, cross-church/cross-stage denial, 401/403/404 policy, QR invites, attendance/points, storage authorization, audit logs, console/network errors.
- [ ] **Currently BLOCKED:** final `docker info` exit `1`; daemon unreachable (`dockerDesktopLinuxEngine` unavailable). Only Compose config and entrypoint syntax were verified.
  - `docs/production/evidence/final-docker-info.exit.txt`

## 6. Deployment Execution and Post-Deploy Verification (Not Authorized)

- [ ] Fresh encrypted backup taken before any production migration and restore drill confirmed.
- [ ] Migration execution plan approved (prefer separate privileged migration job; runtime `RUN_MIGRATIONS=false` in verification stack) with rollback/forward-fix plan.
- [ ] Production secret manager entries populated; no secrets in repo, images, logs, or evidence.
- [ ] Rollback plan reviewed and on-call/incident roles assigned (`FINAL_ROLLBACK_PLAN.md`).
- [ ] Deploy immutable artifact only after all prerequisite checks above are `[x]`.
- [ ] Post-deploy smoke tests: health endpoints, auth/401, tenant/role boundaries, DB TLS `ssl=true`/`church_app`, audit logs, storage, queues/scheduler, backup schedule/alert test.
- [ ] Rollback trigger thresholds and monitoring dashboards active.
- [ ] Final production evidence recorded and release decision re-issued.

## 7. Stop Rule and Sign-off

**Deployment must not proceed while any of the following remain true:**

- Any critical finding PF-01, PF-02, or PF-03 is BLOCKED/FAIL.
- PF-05 Docker runtime/browser verification is BLOCKED.
- PF-07 has no immutable release candidate.
- PF-10 topology/authorization is OPEN.

| Role | Required action before GO |
|---|---|
| Repository owner | Package immutable candidate; confirm topology/artifact handling |
| Supabase/DB owner | Provide authorized access; provision/verify roles; execute TLS proof |
| Backup/DR owner | Implement encrypted offsite backups, schedules, alerts, restore drill |
| Runtime/Docker owner | Provide daemon/runner and execute container/runtime/browser checks |
| Security owner | Review executed evidence and confirm no policy regression |
| Release owner | Re-run final audit and explicitly authorize deployment |

**Current result: NO-GO. No deployment authorized.**
