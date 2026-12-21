# Phase 12.5 — Release Decision

**Decision date:** 2026-12-20
**Audit basis:** [`PHASE_12_5_INDEPENDENT_AUDIT.md`](./PHASE_12_5_INDEPENDENT_AUDIT.md)
· [`PHASE_12_5_FINDINGS.md`](./PHASE_12_5_FINDINGS.md)
· `docs/security/evidence/phase12_5/`
**Scope:** Production deployment readiness of the Supabase Direct Connection
architecture after independent re-verification of Phase 12.4.

---

## DECISION: **NO-GO**

**Production release is NOT authorized.** Do not deploy this branch / snapshot to
production, and do not describe the Supabase database connection or backups as
verified or production-ready. The prior Phase 12.4 "CONDITIONAL GO" is
**superseded** and was itself based on prepared checklists rather than executed
Supabase evidence.

Local regression passing (PHPUnit, security suite, frontend, Compose config) is
not a production-readiness finding.

---

## 1. Why NO-GO (blocking criteria)

| # | Blocker | Status | Evidence |
|---|---------|--------|----------|
| B-1 | **Supabase runtime connection is unverified.** No Supabase hostname, `DB_PASSWORD`/`DB_USERNAME` for the Supabase project, or CA certificate exists in this environment (all `SUPABASE_*`/`DB_SUPABASE_*` values empty; no `.crt`/`.pem` in repo). Direct Connection reachability, IPv6 egress, hostname validation and CA mounting cannot be executed. | **BLOCKED** | Audit §6; F-10 |
| B-2 | **Required TLS proofs were not obtained against a TLS endpoint.** Laravel PDO `ssl=true` via `pg_stat_ssl`, invalid-CA failure, and hostname-mismatch failure are all untested. Local PostgreSQL runs `ssl=off`, so only fail-closed plaintext rejection (`require`/`verify-full` refuse to connect) was observed; Phase 11's local Docker TLS evidence is historical and not Supabase. | **BLOCKED / NOT TESTED** | Audit §6.2; F-11 |
| B-3 | **Backup and restore readiness is not production-ready.** Supabase backup execution and restore are untested (BLOCKED). Local backup scripts are unencrypted (`encrypted = $false`), have no offsite storage, no schedule, and no alerting. The Supabase Free Plan has **no automatic daily backups or PITR**; the new plan is a design document only, not an operating control. | **FAIL / BLOCKED** | Audit §7; F-12 |
| B-4 | **Least-privilege `church_app` role is not applied to the Supabase project.** Local role model is documented/verified (Phase 11), but no remote role change was made or could be verified (and none is authorized from this audit). | **BLOCKED** | Audit §5; F-08 |
| B-5 | **Repository quality gates fail in the current working tree.** PHPStan level max: exit 1, 118 file errors in 7 files (345 files analyzed) — contradicting Phase 12.4's "0 errors" checklist. Pint: exit 1 on two pre-existing untracked debug scripts (the file changed by this audit passes). | **FAIL** | Audit §9.1; F-13, F-14 |
| B-6 | **Environment separation still has open structural risks.** `docker-compose.production.yml` loads `env_file: ./backend/.env` (developer file) and relies on overrides; dead `DB_SUPABASE_*` variables are not read by config; `backend/.env.example` still describes a local `postgres`/`require` production shape. Effective values are currently correct but the boundary is fragile. | **FAIL (open design risk)** | F-06, F-07, F-09 |
| B-7 | **Prior security documentation is inaccurate/stale.** `PHASE_12_FINAL_RELEASE_READINESS.md` describes a `.env` state and PostgreSQL `ssl=on` that do not exist; Phase 12.4's TLS report contains expected outputs only. Release sign-off must not rely on those claims. | **FAIL (accuracy)** | F-15 |

### Why not CONDITIONAL GO

Phase 12.4's own definition of CONDITIONAL GO requires *"the Supabase database
connection itself is verified and working."* That condition is not met: no
connection to Supabase has ever been executed in this environment. Its NO-GO
list explicitly includes *"Supabase credentials are unavailable — runtime
verification BLOCKED"*, *"TLS verification cannot produce `ssl=true`"*, and
*"Backup and restore plan is not documented"* (Free Plan has no automatic
backups — now documented, but not tested or implemented). Therefore the
decision cannot be CONDITIONAL GO; it is **NO-GO**.

---

## 2. What IS verified and passing (local scope only)

| Item | Result |
|------|--------|
| `DB_SSLMODE` duplicate removed from `backend/.env`; effective development value is `prefer` | PASS |
| `phpunit.xml` and `phpunit.postgres.xml` pin testing `DB_SSLMODE=prefer` via `<env force="true">` + `<server>` (immune to `.env` and exported shell values) | PASS |
| Production entrypoint fails closed unless `DB_SSLMODE=verify-full` (and readable `PGSSLROOTCERT` when set) | PASS (isolated shell logic); container boot NOT TESTED |
| `config/database.php` passes `PGSSLROOTCERT` to the pgsql DSN as `sslrootcert` | PASS (DSN reflection) |
| Laravel cached config (`config:cache`) does not pin a wrong mode; production entrypoint deletes and rebuilds cache after validation | PASS |
| Plaintext connections rejected when `require`/`verify-full` is set | PASS (local `ssl=off` PostgreSQL) |
| Credential boundaries: `service_role` only server-side; never used as `DB_PASSWORD`; no frontend exposure | PASS |
| Full PHPUnit suite, PostgreSQL test config: exit 0, **1131 tests / 4669 assertions** (baseline reproduced **1131 / 4667**; +2 explained by env-iteration assertions) | PASS |
| Security suite: exit 0, **381 tests / 1538 assertions** | PASS |
| Frontend: i18n parity, TypeScript, ESLint, Vitest 26 files / 219 tests, production build | PASS |
| Docker Compose configuration validation (dev, merged dev, production) | PASS (config only; runtime NOT TESTED, daemon down) |
| Corrected Supabase architecture documentation and backup/restore plan | PASS (documentation) |

---

## 3. Conditions required to move to CONDITIONAL GO

All of the following must be independently evidenced before a release decision
can improve:

1. **Real Supabase project access** (owner-authorized):
   * create/verify the least-privilege `church_app` role and a read-only
     `church_backup` role (no `postgres` runtime user, no `BYPASSRLS`);
   * configure the production platform env vars (`DB_HOST` = Supabase Direct
     host, `DB_PORT=5432`, `DB_DATABASE`, `DB_USERNAME=church_app`,
     `DB_PASSWORD` = PostgreSQL role password, `DB_SSLMODE=verify-full`,
     `PGSSLROOTCERT` = mounted CA path) — never the `service_role` key;
   * remove the production Compose `env_file: ./backend/.env` inheritance and
     the dead `DB_SUPABASE_*` keys (or wire them properly);
   * correct `backend/.env.example` to the Supabase/verify-full production
     shape.
2. **Executed Laravel PDO TLS evidence against Supabase:**
   * `SELECT ssl, version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid()`
     returns `ssl=true` through the real Laravel connection;
   * plaintext connection fails with `verify-full`;
   * invalid CA causes connection failure;
   * hostname mismatch causes connection failure;
   * IPv6 egress from the production hosting environment verified (or an
     approved alternative architecture documented).
3. **Backup/restore operating control:**
   * encryption implemented in the backup job (age/gpg), encrypted artefact
     uploaded offsite with versioning/lifecycle, SHA-256 recorded;
   * schedule + failure alerting active (Free Plan has no automatic backups);
   * successful restore into an isolated disposable database with parity checks
     (`verify_restore`) recorded.
4. **Quality gates fixed or formally waived:**
   * PHPStan level max 0 errors (resolve the 118 errors in the 7 listed files);
   * Pint 0 issues (remove/relocate the two stray debug scripts or exclude them
     deliberately);
   * container runtime verification (image build, entrypoint guard boot test,
     Phase 11 TLS stack) executed with Docker daemon available;
   * stale Phase 12 / 12.4 claims corrected or clearly superseded.

When items 1–3 are executed against Supabase *and* the core connection is
verified working, the next decision can be **CONDITIONAL GO** with the
remaining non-critical items tracked. **GO** requires all conditions above plus
no open blockers.

---

## 4. Sign-off

| Role | Outcome |
|------|---------|
| Independent audit (Phase 12.5) | Completed — evidence in `docs/security/evidence/phase12_5/` |
| Production release decision | **NO-GO** |
| Local regression | Passing except pre-existing PHPStan/Pint failures |
| Supabase integration | **BLOCKED — not verified** |
| Backup/restore production readiness | **FAIL / BLOCKED** |
| Date | 2026-12-20 |
