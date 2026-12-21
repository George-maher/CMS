# Production Readiness Mission Plan

**Date:** 2026-12-20
**Repository:** `D:\xampp\htdocs\CHproject`
**Baseline branch / HEAD:** `main` / `1100c88c71a27e7872f5c8ffcdceb3fa2b38b482`
**Plan basis:** Read-only Phase Zero inspection, prior Phase 12.5 audit reports, and independent reproduction of PHPStan, Pint, Docker daemon, and configuration state.
**Preservation manifest:** `docs/production/evidence/phase0/`

> This plan does not overwrite historical Phase 11/12/12.5 evidence. New evidence and decisions are recorded under `docs/production/`.

## 1. Decision Context

The repository is **NO-GO** for production at mission start. Local tests and frontend checks were reported passing in earlier evidence, but the current dirty tree has not yet been re-verified end-to-end, and the following gates remain open or blocked:

- Supabase Direct Connection, certificate validation, and `ssl=true` have never been executed from Laravel against the real Supabase database.
- Supabase least-privilege roles (`church_app`, optional `church_backup`) are not provisioned or verified remotely.
- Backups are unencrypted, local-only, unscheduled, and have no external storage or alerting; Supabase restore is untested.
- Docker daemon is unavailable, so production build/boot/runtime/browser evidence cannot be produced yet.
- PHPStan level max fails with 118 errors in 7 files; Pint fails on two untracked debug scripts.
- Production environment inheritance and example configuration are unsafe/fragile.
- The worktree contains 673 changed/untracked paths and no immutable release candidate.

## 2. Phase Ordering and Effort

| Phase | Objective | Effort estimate | Starts after |
|---|---|---:|---|
| 0 | Preservation manifest, baseline evidence, execution log | 0.5 day | — |
| A | Dev/test/prod environment isolation and fail-closed production config | 1 day | Phase 0 |
| D | PHPStan/Pint root-cause remediation and release hygiene | 1–2 days | Phase 0 |
| E | Independent application security review and regression | 1–2 days | Phase D (coordinate edits) |
| B | Supabase Direct Connection / TLS runtime proof | 0.5 day + owner wait | Phase A + owner credentials/CA |
| C | Encrypted backup, external storage, schedule, alerting, restore drill | 1.5–2.5 days + external wait | Phase B + backup infrastructure |
| F | Docker production image/runtime hardening and verification | 1 day | Phase A + Docker daemon |
| G | Full backend/frontend/security/Docker/Playwright regression | 1 day | A, B, C, D, E, F as applicable |
| H | Fresh final audit, evidence index, release decision | 0.5–1 day | Phase G |

Phases A and D can run in parallel after Phase 0. Phase E can begin review while A runs but edits should be coordinated with D to avoid conflicting file changes. Phase B has a local code-review component but its acceptance is blocked by external credentials. Phase C depends on B for production proof. Phase F depends on the Docker daemon and Phase A configuration. Phase G requires the available implementation phases to be complete. Phase H must not reuse remediation claims without checking evidence.

## 3. Dependency Graph

```text
Phase 0 Preservation
  ├── Phase A Environment Isolation ──> Phase B Supabase TLS ──> Phase C Backup/DR
  │        └── Phase F Docker Runtime
  ├── Phase D PHPStan/Pint/Hygiene ──> Phase E Security Review
  └── A + B + C + D + E + F ──> Phase G Full Regression + Playwright ──> Phase H Final Audit
```

**Critical path:** Phase 0 → Phase A → Phase B/C (owner inputs) and Phase F (Docker daemon) → Phase G → Phase H. Local code quality work (D/E) is parallelizable but cannot unblock external evidence.

## 4. Acceptance Criteria by Phase

### Phase A — Environment isolation

- Production Compose does not load the development `backend/.env` or rely on fragile per-variable overrides.
- `backend/.env.example`, root/backend Docker examples, and production Compose agree on the deployment shape.
- Dead `DB_SUPABASE_*` placeholders are removed or explicitly wired; runtime reads only real `DB_*` settings.
- Development and testing use `DB_SSLMODE=prefer`; production requires `verify-full` with readable CA.
- Production entrypoint fails closed on missing/unsafe DB, APP_ENV, APP_DEBUG, APP_KEY, and TLS settings.
- Cached config tests pass and production cannot fall back to local development DB credentials.

### Phase B — Supabase production database

- Real Laravel PDO connection from the intended production runtime reaches Supabase Direct Connection on port 5432.
- `SELECT pg_backend_pid()` followed by `SELECT ssl, version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid()` returns `ssl=true`.
- Plaintext, invalid CA, and hostname mismatch fail; valid CA succeeds.
- IPv6 egress/hostname resolution is verified in the production hosting environment.
- Runtime role is `church_app` (least privilege), not `postgres`; `service_role` is never used as a DB password.
- All results are stored as evidence with commands and exit codes. **BLOCKED until owner supplies project host, credentials, CA, and authorization.**

### Phase C — Backup and disaster recovery

- Encrypted full logical backup (`pg_dump -Fc`) is written to external, versioned/private storage with SHA-256 recorded.
- Encryption keys are separate from backup storage; no plaintext backup is left on shared/cloud-synced paths.
- Backup runs on a documented schedule and alerts on failure; retention matches the backup plan.
- Isolated disposable restore (`_test`/`_restore` target) passes schema/table/migration/row/FK-orphan parity checks.
- RPO/RTO are documented from the implemented schedule and measured restore time. **BLOCKED until external storage, key material, and restore target exist.**

### Phase D — PHPStan, Pint, and hygiene

- PHPStan level max exits 0 with 0 errors, no baseline/ignore additions for application errors.
- Verify reachability of legacy `App\Http\Controllers\Api\UserController` before removing or repairing it.
- Fix active model/service typing root causes without runtime weakening.
- Pint exits 0; untracked debug scripts are inspected, preserved with hashes, and excluded from the release candidate without deleting user work.
- Release candidate contains only intentional application/configuration files; temporary reports, backups, and debug scripts are excluded from build context.

### Phase E — Application security

- Independently review authentication, authorization, tenant isolation, role hierarchy/delegation, legacy `assistant_admin`, IDOR, XSS, CSRF, SQL injection, sessions/Sanctum, QR invites, rate limits, audit logging, file upload/download access, 404 concealment, and API response consistency.
- Preserve policy: 401 unauthenticated; 404 for concealed resources/out-of-scope objects; 403 only for safe capability denials; no client-controlled tenant/role escalation.
- Security suite and targeted regressions pass; any verified defect is fixed and re-tested.

### Phase F — Docker and production infrastructure

- Production image builds; container boots with fail-closed entrypoint; health checks pass.
- Verify least privilege (non-root where practical, no-new-privileges, read-only filesystems where practical), network isolation, TLS termination/headers, CORS, trusted proxies, logs, resource limits, restart/shutdown.
- Preserve existing volumes/containers; use an isolated Compose project name and disposable test data.
- **BLOCKED while Docker daemon is unavailable.**

### Phase G — Full regression and browser verification

- Backend: full PHPUnit, Security suite, PHPStan, Pint, migration/schema checks, exit codes captured.
- Frontend: i18n parity, TypeScript, ESLint, Vitest, production build.
- Infrastructure: Compose config validation, Docker build/runtime checks when available.
- Browser: Playwright real browser, role matrix, cross-tenant denial, critical church workflows, console/network/API/DB persistence checks.
- Local evidence is kept separate from Supabase evidence.

### Phase H — Final release

- Fresh independent audit verifies every finding and evidence path.
- Create `FINAL_PRODUCTION_READINESS_REPORT.md`, `FINAL_FINDINGS_REGISTER.md`, `FINAL_DEPLOYMENT_CHECKLIST.md`, `FINAL_ROLLBACK_PLAN.md`, `FINAL_EVIDENCE_INDEX.md`.
- Append a reference/superseding note to `docs/security/PHASE_12_5_RELEASE_DECISION.md` without rewriting history.
- Decision is **GO**, **CONDITIONAL GO**, or **NO-GO** strictly per mission rules. Missing Supabase/backup/Docker evidence cannot be marked PASS.

## 5. Risks

- The worktree is heavily dirty; edits must be minimal and preservation hashes must be compared before/after.
- Test databases must remain isolated; never run `migrate:fresh`, `db:wipe`, or destructive restore against production or existing non-test data.
- Authz/type fixes can change runtime behavior; run targeted and full regression after each batch.
- Removing environment inheritance may break local production-mode Compose if required variables are not supplied explicitly; test configuration validation and entrypoint logic.
- External credentials, storage, encryption keys, and Docker runtime are not under repository control.
- Time pressure must not convert unverified external claims into PASS.

## 6. Required Owner Inputs

1. Confirm actual production target/topology (Railway + Supabase vs Docker Compose stack) and domain/TLS ownership.
2. Supabase project host/ref, database name, `church_app` credentials, CA certificate, and explicit authorization for remote role changes (do not paste secrets into chat; provision via secret manager).
3. External backup storage destination, encryption recipient/public key/secret-manager reference, failure-alert destination, and permission for isolated restore drills.
4. Docker daemon availability or an accessible runner for production image build/runtime checks.
5. Confirmation of how to preserve/archive untracked debug scripts and how to form the release candidate commit/branch.
6. Explicit deployment authorization after final gates are evidenced.

## 7. Rollback Strategy

- No `git reset`, `git clean`, `git stash`, `migrate:fresh`, `db:wipe`, volume pruning, or destructive database operations.
- Preserve originals via hashes and staged copies; apply changes in small, isolated, reversible edits.
- Revert individual file edits/patches if a regression appears; rerun affected tests before continuing.
- Do not run destructive migrations; migration changes require an isolated test database and verified backup/recovery plan.
- Release rollback requires a previously verified artifact and a tested, forward-compatible database plan; deployment itself requires explicit owner authorization.
