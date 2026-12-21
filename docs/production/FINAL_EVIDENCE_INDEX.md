# Final Evidence Index

**Date:** 2026-12-20
**Repository root:** `D:\xampp\htdocs\CHproject`
**Current decision:** **NO-GO** — see [`FINAL_PRODUCTION_READINESS_REPORT.md`](./FINAL_PRODUCTION_READINESS_REPORT.md)
**Integrity manifest:** `docs/production/evidence/final-evidence-sha256.txt`

All paths below are relative to the repository root. Evidence files contain no live secret values. Exit status is recorded in companion `.exit.txt` files for major commands; zero-byte `*.txt` files for `docker compose config --quiet` are expected because quiet mode produces no output on success (see their `.exit.txt`).

## 1. Phase 0 — Preservation and Baseline

| Path | Purpose / result |
|---|---|
| `docs/production/evidence/phase0/00-head-commit.txt` | Baseline HEAD `1100c88c71a27e7872f5c8ffcdceb3fa2b38b482` |
| `docs/production/evidence/phase0/00-git-status-before.txt` | Full baseline porcelain status (673 dirty/untracked entries) |
| `docs/production/evidence/phase0/00-git-branch-status-before.txt` | Branch status before remediation |
| `docs/production/evidence/phase0/00-working-tree-diff-stat.txt` | Baseline diff stat |
| `docs/production/evidence/phase0/00-preservation-sha256-before.txt` | Baseline SHA-256 manifest for all pre-existing dirty/untracked paths |
| `docs/production/evidence/phase0/00-env-key-names-only.txt` | Key names only (no values) from local env files |
| `docs/production/evidence/phase0/00-docker-version.txt` | Docker CLI version `29.9.3` |
| `docs/production/evidence/phase0/00-docker-info.txt` | Initial `docker info` output showing daemon unreachable |
| `docs/production/evidence/phase0/00-docker-info-exit.txt` | Exit `1` |

## 2. Phase A — Environment Isolation / Compose Configuration

| Path | Purpose / result |
|---|---|
| `docs/production/evidence/phaseA/config-changes.diff` | Final diff of tracked config/example files (`docker-compose.yml`, `backend/.env.example`; untracked files tracked via hashes/source) |
| `docs/production/evidence/phaseA/compose-dev.txt` + `compose-dev.exit.txt` | `docker compose -f docker-compose.yml config --quiet`; empty output; **exit 0** |
| `docs/production/evidence/phaseA/compose-dev-merged.txt` + `compose-dev-merged.exit.txt` | Dev + override merged config; empty output; **exit 0** |
| `docs/production/evidence/phaseA/compose-production-quiet.txt` + `compose-production-quiet.exit.txt` | Production Compose config with explicit placeholders; empty output; **exit 0** |
| `docs/production/evidence/phaseA/compose-production-structure.txt` | Redacted rendered production config summary: services, safe non-secret values, secret-presence booleans, `source_has_env_file=False`, `source_has_DB_SUPABASE=False` |

## 3. Phase D — PHPStan / Pint / PHPUnit

| Path | Purpose / result |
|---|---|
| `docs/production/evidence/phaseD/phpstan-final.txt` + `phpstan-final.exit.txt` | PHPStan level max: `[OK] No errors`; **exit 0** |
| `docs/production/evidence/phaseD/pint-final.txt` + `pint-final.exit.txt` | Pint `--test`: passed; **exit 0** |
| `docs/production/evidence/phaseD/phpunit-postgres-full.txt` | Full PHPUnit output against local PostgreSQL test DB |
| `docs/production/evidence/phaseD/phpunit-postgres-full.exit.txt` | **`phpunit_exit=0`** |
| `docs/production/evidence/phaseD/phpunit-postgres-summary.txt` | Tail summary: `OK (1131 tests, 4669 assertions)`, time 08:03.151 |
| `docs/production/evidence/phaseD/php-changes.diff` | Git diff for focused PHP model/service/cast files (includes pre-existing uncommitted owner changes; remediation edits are identified in the report/register) |
| `docs/production/evidence/phaseD/git-status-after-remediation.txt` | Porcelain snapshot at Phase D completion |

## 4. Phase G — Security Suite and Frontend Gates

| Path | Purpose / result |
|---|---|
| `docs/production/evidence/phaseG/phpunit-security.txt` | Dedicated `Security` suite output against local test PostgreSQL on port 5432 |
| `docs/production/evidence/phaseG/phpunit-security.exit.txt` | **`exit=0`** |
| `docs/production/evidence/phaseG/phpunit-security-summary.txt` | Tail summary: `OK (381 tests, 1538 assertions)`, time 01:39.139 |
| `docs/production/evidence/phaseG/phpunit-security-diagnostic.txt` | Diagnostic of initial wrong-port attempt (inherited `5433` from local `.env`; connection refused; exit `2`); preserved for transparency, superseded by successful port-`5432` run |
| `docs/production/evidence/phaseG/frontend/i18n.txt` + `i18n.exit.txt` | i18n check: EN 1495 / AR 1495 exact key parity and used key validation; **exit 0** |
| `docs/production/evidence/phaseG/frontend/typecheck.txt` + `typecheck.exit.txt` | TypeScript checks (`tsc` app/node/test configs); **exit 0** |
| `docs/production/evidence/phaseG/frontend/lint.txt` + `lint.exit.txt` | ESLint; **exit 0** |
| `docs/production/evidence/phaseG/frontend/vitest.txt` + `vitest.exit.txt` + `vitest-summary.txt` | Vitest: **219 passed**; **exit 0** |
| `docs/production/evidence/phaseG/frontend/build.txt` + `build.exit.txt` | Frontend production build + PWA service worker generation; **exit 0** |

## 5. Final Audit / External Prerequisite Evidence

| Path | Purpose / result |
|---|---|
| `docs/production/evidence/final-docker-info.txt` + `final-docker-info.exit.txt` | Final Docker daemon probe; **exit 1** (daemon unavailable) |
| `docs/production/evidence/final-external-prerequisites.txt` | Safe status-only check: Supabase/legacy credential values empty (count 0), candidate CA files count 0, Docker blocked, backup script `encrypted=$false`/no external upload or encryption indicator, topology/authorization open |
| `docs/production/evidence/final-preservation-check.txt` | Final baseline hash comparison: 656 unchanged, 11 intentional changes, 6 missing entries (3 intentional archived/removed + 3 already absent before mission) |
| `docs/production/evidence/final-focused-checks.txt` | Archive hash matches (3/3), legacy controller active reference count 0, entrypoint `bash -n` exit 0, production Compose `env_file` count 0, `DB_SUPABASE_` count 0 |
| `docs/production/evidence/final-focused-checks-entrypoint.txt` | Standalone entrypoint `bash -n` output/exit |
| `docs/production/evidence/final-git-status.txt` | Final porcelain status snapshot |
| `docs/production/evidence/final-evidence-sha256.txt` | SHA-256 integrity manifest for final evidence, production docs, and archives |

## 6. Hash-Verified Archives

| Archived path | Original path | Baseline/final SHA-256 |
|---|---|---|
| `docs/production/archive/legacy/Api_UserController.php` | `backend/app/Http/Controllers/Api/UserController.php` | `9ff53a2f6929d22e662a98da8522e1e6bf224ddebe0816a9dcb039ffedb835c8` |
| `docs/production/archive/debug-scripts/test_conn.php` | `backend/test_conn.php` | `030f1335b151b77daa0b925ffc7ce1a93c68c48b6949cfd63f96c13a25e31f70` |
| `docs/production/archive/debug-scripts/test_pdo.php` | `backend/test_pdo.php` | `0561b208fa12016f65bf95ac2e65dc0d8f3431b094480f5a4ef5fa3e299a1749` |

Archive matches are verified in `docs/production/evidence/final-focused-checks.txt`; the legacy controller has zero active PHP references.

## 7. Final Production Documents and Historical Records

| Path | Purpose |
|---|---|
| `docs/production/PRODUCTION_MISSION_PLAN.md` | Mission plan and phase acceptance criteria |
| `docs/production/PRODUCTION_FINDINGS_BACKLOG.md` | Working findings backlog (updated with final statuses) |
| `docs/production/PRODUCTION_PHASE_DEPENDENCIES.md` | Phase dependency graph and blockers |
| `docs/production/PRODUCTION_EXECUTION_LOG.md` | Chronological execution record |
| `docs/production/FINAL_PRODUCTION_READINESS_REPORT.md` | Final report and **NO-GO** release decision |
| `docs/production/FINAL_FINDINGS_REGISTER.md` | Canonical findings PF-01…PF-10 with statuses/evidence |
| `docs/production/FINAL_DEPLOYMENT_CHECKLIST.md` | Blocking checklist; not deployment authorization |
| `docs/production/FINAL_ROLLBACK_PLAN.md` | Preservation and rollback/DR plan |
| `docs/production/FINAL_EVIDENCE_INDEX.md` | This index |
| `docs/production/archive/legacy/Api_UserController.php` | Hash-preserved legacy controller |
| `docs/production/archive/debug-scripts/test_conn.php` | Hash-preserved debug script |
| `docs/production/archive/debug-scripts/test_pdo.php` | Hash-preserved debug script |
| `docs/security/PHASE_12_5_RELEASE_DECISION.md` | Historical Phase 12.5 NO-GO decision, plus append-only superseding reference to final docs |
| `docs/security/PHASE_12_5_FINDINGS.md` / `PHASE_12_5_INDEPENDENT_AUDIT.md` / `docs/security/evidence/phase12_5/*` | Preserved historical audit evidence; not rewritten |

## 8. Evidence Interpretation Notes

- An exit code of `0` is authoritative only for the scope stated by its table row and command.
- Local regression/config evidence does **not** verify Supabase TLS, remote roles, external backup/restore, Docker runtime, browser production behavior, or deployment authorization.
- The missing external prerequisites and failed/blocked items in `FINAL_FINDINGS_REGISTER.md` keep the release decision at **NO-GO** regardless of green local gates.
