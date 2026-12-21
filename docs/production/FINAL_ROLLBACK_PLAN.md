# Final Rollback Plan — Church Management System

**Date:** 2026-12-20
**Baseline:** `main` at `1100c88c71a27e7872f5c8ffcdceb3fa2b38b482` (dirty worktree)
**Current release decision:** **NO-GO** — see [`FINAL_PRODUCTION_READINESS_REPORT.md`](./FINAL_PRODUCTION_READINESS_REPORT.md)

> No production deployment is authorized. No rollback was executed against a live environment. This plan defines safe handling for the current local remediation and the required process if a future deployment is approved.

## 1. Current Release and Preservation State

- The repository worktree was heavily dirty before remediation (673 status entries).
- Phase 0 captured preservation hashes for every dirty/untracked path in:
  - `docs/production/evidence/phase0/00-preservation-sha256-before.txt`
  - `docs/production/evidence/phase0/00-git-status-before.txt`
  - `docs/production/evidence/phase0/00-env-key-names-only.txt` (key names only; no values)
- Final comparison confirmed all pre-existing files remained byte-identical except the 11 intentional remediation edits:
  - `docs/production/evidence/final-preservation-check.txt`
- Three pre-existing files were deliberately archived before removing them from active paths. Archive copies match the baseline hashes exactly:
  - `backend/app/Http/Controllers/Api/UserController.php` → `docs/production/archive/legacy/Api_UserController.php` (SHA-256 `9ff53a2f6929d22e662a98da8522e1e6bf224ddebe0816a9dcb039ffedb835c8`)
  - `backend/test_conn.php` → `docs/production/archive/debug-scripts/test_conn.php` (SHA-256 `030f1335b151b77daa0b925ffc7ce1a93c68c48b6949cfd63f96c13a25e31f70`)
  - `backend/test_pdo.php` → `docs/production/archive/debug-scripts/test_pdo.php` (SHA-256 `0561b208fa12016f65bf95ac2e65dc0d8f3431b094480f5a4ef5fa3e299a1749`)
- Evidence: `docs/production/evidence/final-focused-checks.txt`.

## 2. Local Remediation Reversal (if required)

No destructive Git or filesystem commands are used. To reverse an individual application/config edit:

1. Compare the current file to the Phase 0 hash in `00-preservation-sha256-before.txt`.
2. Restore only the specific changed file from the owner's pre-remediation backup or the preserved archive copy where applicable (`Api_UserController.php`, debug scripts).
3. For source files, reverse the focused edits recorded in:
   - `docs/production/evidence/phaseD/php-changes.diff` (note: repository baseline was already dirty before remediation, so this diff includes pre-existing owner edits; do not blindly overwrite the whole diff).
   - `docs/production/evidence/phaseA/config-changes.diff` and the final versions in the working tree for untracked config files.
4. Re-run the affected checks:
   - `cd backend && php vendor/bin/phpstan analyse --level=max --memory-limit=1G --no-progress --no-ansi`
   - `cd backend && vendor\bin\pint.bat --test`
   - `cd backend && php vendor/phpunit/phpunit/phpunit -c phpunit.postgres.xml --colors=never --no-coverage`
   - frontend gates in `frontend/package.json`
   - `docker compose` configuration checks with explicit placeholder environment values.
5. Re-compare hashes against the Phase 0 manifest and record evidence.

**Never use:** `git reset`, `git checkout -- .`, `git clean`, `git stash`, `migrate:fresh`, `db:wipe`, container/volume pruning, or destructive database restores.

## 3. Future Application Rollback (only after explicit deployment authorization)

A future deployment must use an immutable release artifact (record commit SHA and image digest). The current dirty worktree is not an immutable artifact; creating the release candidate requires owner-controlled staging/commit decisions.

### 3.1 Rollback triggers

Any of the following triggers immediate rollback and incident logging:

- Production health check failures or sustained 5xx increase.
- Authentication/authorization regression that violates policy (unauthenticated must be `401`, concealed resources/out-of-scope objects must be `404`, `403` only for safe capability denials).
- Evidence of cross-church or cross-stage access/data exposure.
- Database TLS verification failure or unexpected `ssl=false`/`sslmode` downgrade.
- Failed or partially applied schema migration, row/FK corruption, or storage mutation failure.
- Backup/restore failure or unavailable rollback database snapshot.

### 3.2 Application/config rollback steps

1. **Declare incident and freeze deployments.** Assign incident commander and record start time.
2. **Stop new writes safely:** enable maintenance mode or drain queue workers per the deployment runbook, preserving in-flight request logs without printing secrets.
3. **Restore previous verified application artifact** using the previous immutable image digest/commit (not a rebuild from the dirty worktree).
4. **Restore previous environment configuration** from the secret manager/versioned platform configuration. Never place real secrets in shell history, logs, evidence files, or chat.
5. **Clear/re-warm caches** using Laravel's supported commands (`config:clear`/config cache rebuild, permission cache clear) inside the approved runtime. Do not assume cached config reflects restored env.
6. **Restart app, queue, scheduler, and proxy services** in dependency order (database reachable first, then app, then proxy). Verify health checks.
7. **Smoke-test** authentication, role boundaries, tenant isolation, QR invites, attendance/points, storage access, and audit logging. Confirm `pg_stat_ssl` shows `ssl=true` with hostname/CA validation.
8. **Preserve evidence:** application/proxy logs, probe outputs, timestamps, exit codes, affected tenant IDs (no PII/secrets), and operator actions.

## 4. Database Rollback / Forward Recovery

The current production target database is Supabase PostgreSQL Direct Connection, but neither connectivity/TLS nor backup/restore has been verified. **No database rollback can be considered reliable until PF-01/PF-02/PF-03 are closed.**

When a verified backup pipeline exists:

1. **Prefer forward-compatible fixes.** Use expand/contract migrations so the previous application can run against the new schema where possible.
2. **Never run destructive migrations** (`migrate:fresh`, `db:wipe`, mass deletes) in production or against non-isolated data.
3. **Before any schema rollout:** take an on-demand encrypted logical backup, verify SHA-256, and confirm a restore drill succeeded into an isolated disposable database.
4. **If data rollback is required:** restore the last verified encrypted backup into an isolated recovery database first, run parity/schema/row/FK checks (`scripts/verify_restore.ps1` pattern), then switch traffic only with owner approval. Never restore directly over the production database without an immutable snapshot and approved incident plan.
5. **Supabase Free Plan has no automatic backup/PITR**, so no rollback assurance exists until the external encrypted backup/DR controls are implemented and evidenced.

## 5. Secrets and Credentials

- Rotate any credential suspected of exposure through the owning platform/secret manager; do not echo it in logs or reports.
- Restore previous values from secret version history, not from plaintext copies.
- Keep `SUPABASE_SERVICE_ROLE_KEY` server-side-only and never use it as a PostgreSQL `DB_PASSWORD`; production runtime should use least-privilege `church_app` PostgreSQL credentials.
- Record only key names/statuses in evidence, never secret values.

## 6. Communication and Post-Rollback Review

1. Notify incident stakeholders that service has been rolled back (status, scope, data integrity impact).
2. Confirm rollback success with health checks and the smoke-test matrix.
3. Preserve all evidence and open a root-cause review with corrective actions, owners, and due dates.
4. Re-run the full production readiness evaluation before attempting another deployment; do not treat rollback success as release authorization.

## 7. Ownership and Escalation

| Role | Responsibility |
|---|---|
| Deployment operator | Execute approved artifact/config rollback, preserve logs |
| Incident commander | Decide rollback trigger, coordinate communication |
| Database owner (Supabase) | Execute/monitor isolated restore, verify TLS/roles |
| Security owner | Validate authorization/tenant isolation impact, rotation if needed |
| Product/release owner | Approve renewing deployment only after blockers close |

**Current status:** All live deployment and rollback prerequisites that depend on Supabase credentials/TLS, remote role provisioning, encrypted offsite backups/restore drill, Docker runtime, and owner authorization are **BLOCKED/OPEN**; deployment is not authorized.
