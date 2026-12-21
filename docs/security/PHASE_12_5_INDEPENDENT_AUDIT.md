# Phase 12.5 — Independent Environment Isolation & Supabase Credential Security Audit

**Audit date:** 2026-12-20
**Auditor:** Independent Principal Laravel / PostgreSQL / Supabase / Docker / Security Audit
**Repository:** `D:\xampp\htdocs\CHproject` — branch `main`, HEAD `1100c88`
**Scope:** Independent re-verification of Phase 12.4's Supabase Direct Connection claims:
database TLS mode isolation, PHPUnit execution, Supabase credential boundaries,
production connection architecture, Laravel PDO TLS, backup/restore readiness,
and post-correction regression.

**Companion documents:**
* [`PHASE_12_5_FINDINGS.md`](./PHASE_12_5_FINDINGS.md) — findings register (F-01 … F-18)
* [`PHASE_12_5_RELEASE_DECISION.md`](./PHASE_12_5_RELEASE_DECISION.md) — **NO-GO**
* Raw evidence: `docs/security/evidence/phase12_5/`

> **Important boundary:** This audit separates **local regression evidence** from
> **Supabase integration evidence**. The local suite passes after the safe
> corrections below. **Supabase integration is not verified** — no Supabase
> hostname, credentials, or CA certificate exist in this environment — so the
> production database TLS controls are **BLOCKED**, not PASS. Local green
> tests are not production readiness.

---

## 1. Executive summary

| Area | Verdict | Basis |
|------|---------|-------|
| Duplicate `DB_SSLMODE` / environment isolation | **FAIL before → PASS after correction** (one open design risk F-06) | `.env` duplicate `prefer`+`verify-full` proved last-wins; now single `prefer`; test XMLs pinned via both `<env>` and `<server>`; production entrypoint fails closed. |
| PHPUnit full suite (`phpunit.postgres.xml`, PostgreSQL) | **PASS** | Baseline: exit 0, **1131 tests / 4667 assertions**; after corrections: exit 0, **1131 tests / 4669 assertions** (difference explained in §3.3); final run after all edits: exit 0, 1131 tests / 4669 assertions. |
| Security test suite | **PASS** | `--testsuite=Security` on PostgreSQL: exit 0, **381 tests / 1538 assertions**. |
| Credential separation (A/B/C/D) | **PASS** for current code/config; **BLOCKED** for remote Supabase role application | `service_role` key is read only server-side; no `service_role` reference in frontend; `config/database.php` reads only `DB_*`. |
| Supabase Direct Connection runtime | **BLOCKED** | All `SUPABASE_*` / `DB_SUPABASE_*` values empty; no CA certificate (`.crt`/`.pem`) in the repository; no real Supabase endpoint to connect to. |
| Laravel PDO TLS verification | **PARTIAL** (local plaintext probe PASS for fail-closed); **BLOCKED** for `ssl=true`, invalid CA, hostname mismatch | Local PostgreSQL 18.4 runs `ssl=off`; Docker daemon down; no TLS endpoint or Supabase CA. |
| Backup / restore readiness | **FAIL** (encryption / offsite / schedule not implemented); **BLOCKED** (Supabase execution) | Phase 11 local dump+restore verified historically; `backup_postgres.ps1` records `encrypted = $false`; plan document added; Supabase Free has no automatic backups. |
| Regression — PHPStan level max | **FAIL** | 118 file errors in 7 pre-existing files; 345 files analyzed. |
| Regression — Pint | **FAIL** (2 pre-existing untracked files) | `config/database.php` (changed file) passes. |
| Regression — Frontend | **PASS** | i18n parity, `tsc`, ESLint, Vitest (26 files / 219 tests), production build all exit 0. |
| Docker Compose validation | **PASS** (config only); container runtime **NOT TESTED** | dev / merged dev / production `docker compose config` exit 0. Docker daemon is not running. |
| **Production release decision** | **NO-GO** | See `PHASE_12_5_RELEASE_DECISION.md`. |

---

## 2. Method, environment and preservation controls

### 2.1 Environment observed

| Component | Observed value |
|-----------|----------------|
| OS / shell | Windows, PowerShell; Git Bash for shell syntax checks |
| PHP CLI | 8.2.12 (`pdo_pgsql`, `openssl` loaded) |
| Laravel | 12.69.3 |
| `vlucas/phpdotenv` | 5.7.0 |
| PHPUnit | 11.5.55 |
| PHPStan | 2.2.5 (`phpstan.neon.dist`, paths: `app/`) |
| Laravel Pint | 1.29.1 |
| Node.js | 24.14.1 |
| Docker Compose CLI | v5.7.0 — daemon **not running** (`dockerDesktopLinuxEngine` unreachable) |
| Host PostgreSQL | 18.4 on `127.0.0.1:5432`, `ssl = off` |
| Test database | `church_management_test` (name ends in `_test`, satisfying `tests/TestCase.php` safety guard) |
| App dev target | `127.0.0.1:5433/church_management` (Docker mapping; nothing listening while daemon is down) |

### 2.2 Preservation rules followed

* A pre-audit snapshot was written before any edit:
  `docs/security/evidence/phase12_5/00-git-status-before.txt`,
  `00-head-commit.txt`, `00-working-tree-diff-stat.txt`.
* No `git reset`, `git clean`, `git stash`, `migrate:fresh`, `db:wipe`, deploy,
  commit, or push was executed. No database or Docker volume was deleted.
* Pre-existing modified/untracked files were preserved. The after-snapshot
  `00-git-status-after.txt` differs from the before-snapshot only by:
  * `M backend/config/database.php` (F-04 correction),
  * `M backend/docker-entrypoint.sh` (F-05 correction),
  * plus the pre-existing untracked `docs/` tree (which includes the new
    Phase 12.5 documents) and the edits to `backend/phpunit.xml`,
    `backend/phpunit.postgres.xml`, `backend/.env` (gitignored, not visible in
    git status), `.env.docker.example`, `backend/.env.docker.example`
    (untracked).
* No secret, password, token, APP_KEY or `.env` value is reproduced in this
  report or its evidence files. Variable-presence checks reported lengths only.

---

## 3. `DB_SSLMODE` duplicate declarations and effective values

### 3.1 The defect (F-01, F-02, F-03)

**Requirement:** Development = `prefer`, Testing = `prefer`, Production =
`verify-full`; production must never silently inherit development settings; a
cached config must not pin a wrong mode.

**Observed before correction:**

* `backend/.env` declared `DB_SSLMODE=prefer` at line 14 **and**
  `DB_SSLMODE=verify-full` at line 36.
* An isolated probe of the bundled phpdotenv 5.7.0 (immutable and mutable
  repositories) proved that a duplicated key resolves to the **last**
  occurrence. `php artisan tinker` confirmed the effective value in the host
  process was `verify-full` — the production value silently governed local
  development.
* `phpunit.postgres.xml` forced `DB_SSLMODE=prefer` through `<env force="true">`
  only. PHPUnit 11's `PhpHandler` writes `<env>` via `putenv()`/`$_ENV` and does
  **not** update `$_SERVER`; Laravel's immutable Dotenv repository reads the
  server adapter first, so an exported `DB_SSLMODE` could still win.
* `phpunit.xml` had no `DB_SSLMODE` at all, so the default test suite inherited
  `verify-full` from `backend/.env`. Running
  `php vendor/phpunit/phpunit/phpunit -c phpunit.xml tests/Feature/RequestIdTest.php`
  with `DB_HOST=127.0.0.1 DB_PORT=5432` exited **2** with all 7 tests failing on
  `SQLSTATE[08006] [7] server does not support SSL, but SSL was required`
  (`03-phpunit-xml-sslmode-inheritance.txt`).
* `config/database.php` had no `sslrootcert` key, so `PGSSLROOTCERT` was never
  passed into the Laravel PDO DSN.
* `backend/docker-entrypoint.sh` validated several production variables but not
  `DB_SSLMODE`; a missing value would silently fall back to `require`
  (`config/database.php` default) — encrypted but **neither CA nor hostname
  validated**.

### 3.2 Effective values after correction (verified)

| Environment / source | Effective `DB_SSLMODE` | Required | Verdict |
|---|---|---|---|
| Host development (`backend/.env`, now single declaration line 14) | `prefer` | `prefer` | **PASS** |
| `phpunit.postgres.xml` (test) | `prefer` (forced via `<env force="true">` **and** `<server>`) | `prefer` | **PASS** |
| `phpunit.xml` (test) | `prefer` (forced via `<env force="true">` **and** `<server>`) | `prefer` | **PASS** |
| Docker dev, `docker-compose.yml` + `docker-compose.override.yml` (`app`, `worker`, `scheduler`) | `prefer` | `prefer` | **PASS** |
| Production Phase 11 stack (`docker-compose.production.yml` `app`) | `verify-full`, `PGSSLROOTCERT=/var/www/pg-tls/server.crt` | `verify-full` | **PASS (config only)** |
| CI (`.github/workflows/ci.yml`) | `disable` | test PG is plaintext; intentional CI scope, not production | **PASS (not production)** |
| Laravel cached config (`config:cache`) | cached value `prefer`; file absent before/after test; entrypoint deletes and rebuilds cache in production mode after validation | no stale wrong value | **PASS** |
| Production entrypoint guard | rejects unset / `prefer` / `require`; accepts `verify-full`; rejects unreadable `PGSSLROOTCERT` | fail closed | **PASS (isolated logic); container boot NOT TESTED** |

Evidence: `01-sslmode-effective-config.txt`,
`03-phpunit-xml-sslmode-inheritance.txt`,
`04-compose-validation.txt`, `06-production-sslmode-guard.txt`,
`11-config-cache.txt`.

### 3.3 Test isolation proof

* **Before:** `-c phpunit.xml tests/Feature/RequestIdTest.php` exited 2 with 7
  errors caused by `verify-full` inherited from `.env`.
* **After:** same command exited **0**, `OK (7 tests, 26 assertions)`, including
  when `DB_SSLMODE=verify-full` was adversarially exported in the shell.
* **Before:** `phpunit.postgres.xml` only had `<env>`; after adding
  `<server name="DB_SSLMODE" value="prefer"/>`, running with
  `DB_SSLMODE=verify-full` exported in the shell still passed (7/7, exit 0).

### 3.4 Remaining environment-separation risks (open)

* **F-06 (open design risk):** `docker-compose.production.yml` uses
  `env_file: ./backend/.env` (the developer file) and overrides DB variables
  explicitly. The effective merged config is currently correct, but any new
  variable in the local `.env` leaks into the production-mode container.
  Recommendation: remove that `env_file` from the production stack and pass
  only explicit production variables. Not changed in this audit to avoid
  altering the Phase 11 stack without a runtime test.
* **F-07 (low, open):** `backend/.env.example` still declares
  `APP_ENV=production`, `DB_HOST=127.0.0.1`, `DB_USERNAME=postgres`,
  `DB_SSLMODE=require`. The entrypoint guard now blocks `require` in
  production, but the template contradicts the documented Supabase shape.
* **F-09 (open):** `DB_SUPABASE_*` keys exist in `backend/.env` and the Compose
  files but are read by nothing in `config/database.php` or application code.
  Documentation now says so explicitly; the dead keys should be removed or
  wired before release.

---

## 4. Full PHPUnit suite (exact PostgreSQL test configuration)

**Exact command (cwd `D:\xampp\htdocs\CHproject\backend`):**

```
php vendor/phpunit/phpunit/phpunit -c phpunit.postgres.xml --colors=never --no-coverage
```

**Configuration details:** PHPUnit 11.5.55, PHP 8.2.12, config
`backend/phpunit.postgres.xml`, connection `pgsql` to
`127.0.0.1:5432/church_management_test`, `DB_SSLMODE=prefer` forced.

| Run | Exit code | Result | Counting | Evidence |
|-----|-----------|--------|----------|----------|
| Baseline (before corrections) | **0** | `OK` | **1131 tests, 4667 assertions**, 0 failures, 0 errors, 0 skipped — matches Phase 12's reported baseline exactly | `02-phpunit-postgres-baseline.txt` |
| After corrections (PHPUnit 11.5.55; `.env`, config, entrypoint edits) | **0** | `OK` | **1131 tests, 4669 assertions**, 0 failures, 0 errors, 0 skipped | `12-phpunit-postgres-after.txt` |
| Final confirmation (after `phpunit.postgres.xml` `<server>` mirror added) | **0** | `OK` | **1131 tests, 4669 assertions**, 0 failures, 0 errors, 0 skipped | `13-phpunit-postgres-final.txt` |

**Why +2 assertions after corrections (no test was changed):**
`backend/phpunit.xml` gained one `<env name="DB_SSLMODE" …>` entry. Two
assertions in `tests/Unit/PhpunitSuiteConfigurationTest.php` iterate over every
`<env>` node in `phpunit.xml` (one `assertNotNull` per node in `environment()`,
one `assertStringNotContainsString` per node in
`test_database_environment_is_explicitly_a_test_database`), so adding one
`<env>` node adds exactly **two** assertions. The test count is unchanged
(1131 = 1131). No test was modified to force a pass; the exit code was captured
from `$LASTEXITCODE` immediately after the native PHPUnit process, without a
pipeline.

**Security suite (PostgreSQL, after corrections):**
`DB_HOST=127.0.0.1 DB_PORT=5432 php vendor/phpunit/phpunit/phpunit -c phpunit.xml --testsuite=Security --colors=never --no-coverage`
→ exit **0**, `OK (381 tests, 1538 assertions)` — matches the expected security
baseline (`07-security-suite.txt`).

---

## 5. Credential separation (A/B/C/D)

| # | Credential class | Verified state |
|---|------------------|----------------|
| A | PostgreSQL database password | Only `DB_PASSWORD` is read by `config/database.php`. Local value is the local role password (not printed). No Supabase DB password is present. |
| B | PostgreSQL application role credentials | `church_app` least-privilege role model documented and verified on the local Docker stack in Phase 11 (`docs/security/PHASE_11_POSTGRESQL_APPLICATION_USER.md`); a read-only `church_backup` role is recommended for backups. **Remote Supabase role creation is BLOCKED** — no credentials and no owner authorization; no remote changes were executed. |
| C | Supabase `anon` / publishable key | `SUPABASE_ANON_KEY` is empty in `backend/.env`; no `VITE_*` or frontend Supabase env variables exist. |
| D | Supabase `service_role` / secret key | `SUPABASE_SERVICE_ROLE_KEY` is empty in `backend/.env`. `service_role` is referenced only server-side: `backend/config/supabase-storage.php`, `app/Services/SupabaseStorageService.php`, `app/Providers/AppServiceProvider.php`, `app/Console/Commands/CreateStorageBuckets.php`. A grep of `frontend/src` finds no `service_role` usage (only a negative assertion in `frontend/src/test/pwaIsolation.test.ts`). |

**No credential mixing was found in code or current config**, and the
`service_role` key is never used as `DB_PASSWORD`. The documentation defect
that called `DB_PASSWORD` a "Supabase service role password" was corrected in
`docs/deployment/SUPABASE_DIRECT_CONNECTION_ARCHITECTURE.md` (F-08).

---

## 6. Production connection architecture and Laravel PDO TLS

### 6.1 Architecture review (static)

* **Target shape:** Supabase **Direct Connection** —
  `db.<project-ref>.supabase.co:5432`, PostgreSQL role `church_app`,
  `DB_SSLMODE=verify-full`, CA bundle mounted read-only at `PGSSLROOTCERT`.
* **Effective Laravel config (`backend/config/database.php`, `pgsql`):**
  reads `DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD/DB_SSLMODE`, and
  (new) `PGSSLROOTCERT` mapped to the `sslrootcert` DSN key. Verified via
  reflection on `PostgresConnector::getDsn()`:
  * dev DSN: `pgsql:host=127.0.0.1;dbname='church_management';port=5433;sslmode=prefer` (no `sslrootcert` key when unset);
  * production-shaped DSN: `pgsql:host=db.example.supabase.co;dbname='postgres';port=5432;sslmode=verify-full;sslrootcert=/run/pg-tls/ca.crt`.
* **Architecture document corrected:** the prior snippet used a non-existent
  `PDO::ATTR_SSLMODE` constant (probed: `UNDEFINED` in PHP 8.2 pdo_pgsql; it
  would be a fatal error if implemented) and non-existent `DB_SUPABASE_*`
  reads; it now shows the real configuration and an explicit credential
  taxonomy. Broken doc reference to
  `PHASE_12_4_DATABASE_ROLE_MODEL.md` was replaced with the existing Phase 11
  document.

### 6.2 Laravel PDO TLS probe — what was actually executed

Probe used the real Laravel connection path (`bootstrap/app.php`, Eloquent/DB
connector with `config('database.connections.pgsql')`), executing:

```sql
SELECT pg_backend_pid();
SELECT ssl, version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid();
```

| Case | Requirement | Result | Verdict |
|------|-------------|--------|---------|
| Local PostgreSQL (`127.0.0.1:5432`, `ssl=off`), `sslmode=prefer` | connects | connected; `pg_stat_ssl` → `ssl=false, version=null, cipher=null, bits=null` | **PASS (probe mechanics)**; local server has TLS disabled |
| Local PostgreSQL, `sslmode=require` | TLS required → plaintext must fail | `SQLSTATE[08006] [7] server does not support SSL, but SSL was required` | **PASS (fail-closed)** |
| Local PostgreSQL, `sslmode=verify-full`, no CA | plaintext must fail | same failure | **PASS (fail-closed)** |
| Local PostgreSQL, `verify-full` + `PGSSLROOTCERT=C:\fake\ca.crt` | invalid CA must fail | connection fails (server has no SSL) | **PASS (fails), but not a true CA-validation test** |
| `sslmode=prefer` + `PGSSLROOTCERT=C:\fake\ca.crt` | libpq ignores CA when no TLS negotiated | connected, `ssl=false` | **PASS (DSN wiring)** |
| Supabase Direct, valid CA → `ssl=true` (TLSv1.3) | required production proof | cannot execute | **BLOCKED** |
| TLS endpoint, invalid CA must fail | required proof | no TLS endpoint / no CA | **BLOCKED (NOT TESTED)** |
| TLS endpoint, hostname mismatch must fail | required proof | no TLS endpoint / no CA | **BLOCKED (NOT TESTED)** |
| Supabase IPv6 egress / DNS | required proof | cannot execute | **BLOCKED** |

The host PostgreSQL has `ssl = off`, so `ssl=true` could not be observed in
this audit. Phase 11's local Docker evidence
(`docs/security/evidence/phase11/04-laravel-church-app-ssl-clean.txt`) records
`ssl=true, TLSv1.3` for the local TLS container as `church_app`, but it was
**not re-executed** here (Docker daemon down) and it is **not Supabase**.
**Do not claim Supabase TLS is verified or that `ssl=true` was observed against
Supabase.**

---

## 7. Backup / restore readiness (Supabase Free Plan)

| Item | Status | Evidence / notes |
|------|--------|------------------|
| Supabase Free Plan has **no automatic daily backups** or PITR | **PASS (documented)** | `docs/deployment/SUPABASE_FREE_PLAN_LIMITATIONS.md`; corrected wording that wrongly mentioned "daily incremental backups". |
| Backup/restore plan covering encrypted external backups, integrity verification, isolated disposable restore, retention and recovery | **PASS (design document)** | Created `docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md` (previously referenced but missing): `pg_dump -Fc`, encrypt with age/gpg before upload, SHA-256, offsite object storage, isolated `_restore`/`_test` target, verification checks, 30-day daily retention, RPO ≤ 1 day, RTO, operator scheduling, read-only `church_backup` role. |
| Local logical backup + restore drill (Phase 11, Docker) | **PASS (historical evidence)** | `docs/security/evidence/phase11/02-backup-run.txt` (238,740 bytes, SHA-256 recorded, 573 archive entries) and `02-restore-verify.txt` (isolated `church_management_restore`, 45 tables, migration/FK/row parity, 0 mismatches). Not re-executed in this audit (Docker daemon down). |
| Encryption of backups at rest / in transit | **FAIL — NOT IMPLEMENTED** | `scripts/backup_postgres.ps1` writes `encrypted = $false`; no encryption tool step exists. |
| Offsite storage + schedule + alerting | **FAIL — NOT IMPLEMENTED** | No external storage target, no cron/scheduled workflow in the repository. |
| Supabase backup execution and restore into isolated DB | **BLOCKED** | No Supabase credentials, hostname, CA, or isolated restore target. |

---

## 8. Safe corrections applied

All corrections were local, minimal, and verified; no remote action was taken.
Full detail and rationale are in the Findings register (F-01 … F-09, F-12, F-15).

| # | File | Change | Purpose / architecture reason | Verification |
|---|------|--------|-------------------------------|--------------|
| 1 | `backend/.env` (gitignored) | Removed duplicate line 36 `DB_SSLMODE=verify-full`; added explanatory comment in the Supabase block | One declaration per key; development keeps `prefer`, production gets `verify-full` from the hosting platform env only. Prevents last-wins silent override. | `php artisan tinker`: effective `sslmode=prefer`; full PHPUnit passes. |
| 2 | `backend/phpunit.xml` | Added `<env name="DB_SSLMODE" value="prefer" force="true"/>` and `<server name="DB_SSLMODE" value="prefer"/>` | Test environment must not inherit `.env` or the shell. `<server>` mirror is required because PHPUnit `<env>` does not touch `$_SERVER` and Laravel's immutable repository reads the server adapter first. | `RequestIdTest` before: exit 2 / 7 errors; after: exit 0 / 7 pass, also with adversarial shell export. |
| 3 | `backend/phpunit.postgres.xml` | Added `<server name="DB_SSLMODE" value="prefer"/>` | Same `$_SERVER` precedence gap for the explicit PostgreSQL test config. | Exported `DB_SSLMODE=verify-full` + `RequestIdTest` → exit 0. |
| 4 | `backend/config/database.php` | Added `'sslrootcert' => env('PGSSLROOTCERT') ?: null` to the `pgsql` connection | Makes CA pinning expressible in Laravel config and testable; Laravel's `PostgresConnector` maps it to the libpq DSN `sslrootcert`. Empty value stays `null` so dev/test DSNs are unchanged. | DSN reflection showed `sslrootcert` only when set; `config/database.php` passes Pint; PHPUnit 1131 tests pass. |
| 5 | `backend/docker-entrypoint.sh` | Production validation now blocks unless `DB_SSLMODE` is exactly `verify-full`; also blocks when `PGSSLROOTCERT` is set but unreadable | Fail closed against silent downgrade to `require` (no CA/hostname validation). Production reads the platform env, never the repo's `.env`. | `bash -n` exit 0; extracted guard exercised for 6 cases (unset/require/prefer/verify-full/no cert/unreadable cert) — all expected. Container boot not tested (daemon down). |
| 6 | `.env.docker.example`, `backend/.env.docker.example` | `DB_SSLMODE` aligned to `prefer` (were `verify-full` / `disable`) | Dev templates must match the required development mode (`prefer`), not production or disabled. | Re-read: both `prefer`. |
| 7 | `docs/deployment/SUPABASE_DIRECT_CONNECTION_ARCHITECTURE.md` | Replaced fake config snippet with real `config/database.php` shape; added A/B/C/D credential terminology table; marked `DB_SUPABASE_*` unused; replaced broken role-doc link with Phase 11 doc | Eliminates operator-misleading `PDO::ATTR_SSLMODE` (undefined constant), dead env keys and service-role/DB-password conflation. | Re-read; cross-referenced files exist. |
| 8 | `docs/deployment/SUPABASE_FREE_PLAN_LIMITATIONS.md` | Corrected "daily incremental backups" → full logical dumps with 30-day daily retention + link to new plan | `pg_dump` has no incremental mode; align with Free Plan reality and the new plan. | Re-read. |
| 9 | `docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md` | Created (was referenced but missing) | Documents encrypted external backup design, integrity verification, isolated restore drill, retention, recovery, and that Free Plan has no automatic backups; marks Supabase execution BLOCKED. | File exists; referenced paths exist. |

Files intentionally **not** changed: existing tests, `backend/.env.example`
(open finding F-07), `.env.docker` / `backend/.env.docker` (pre-existing staged
deletions), `scripts/backup_postgres.ps1` (encryption change is a design/
implementation decision flagged for approval), the production Compose stack
(F-06 open risk), and all pre-existing modified/untracked work.

---

## 9. Regression verification after corrections

### 9.1 Local regression (executed in this audit)

| Check | Command | Result |
|-------|---------|--------|
| Full PHPUnit (PostgreSQL) | `php vendor/phpunit/phpunit/phpunit -c phpunit.postgres.xml --colors=never --no-coverage` (cwd `backend/`) | **PASS** — exit 0; 1131 tests, 4669 assertions, 0 failures/errors/skipped (`13-phpunit-postgres-final.txt`) |
| Security suite | `php vendor/phpunit/phpunit/phpunit -c phpunit.xml --testsuite=Security --colors=never --no-coverage` (with `DB_HOST=127.0.0.1 DB_PORT=5432`) | **PASS** — exit 0; 381 tests, 1538 assertions (`07-security-suite.txt`) |
| PHPStan level max | `php vendor/phpstan/phpstan/phpstan analyse --level=max --memory-limit=1G --no-progress` | **FAIL** — exit 1; 118 file errors in 7 files; **345 files analyzed** (verified via `--debug`, equal to `backend/app` 345 PHP files) (`08-phpstan.txt`) |
| Pint | `vendor\bin\pint.bat --test` | **FAIL** — exit 1, only `backend/test_conn.php` and `backend/test_pdo.php` (pre-existing untracked debug scripts, preserved). Targeted `pint --test config/database.php` → **PASS** exit 0 (`09-pint.txt`) |
| Frontend i18n | `npm run check:i18n` | **PASS** — exit 0 (EN 1495 / AR 1495 keys, exact parity) |
| Frontend typecheck | `npm run typecheck` | **PASS** — exit 0 |
| Frontend lint | `npm run lint` | **PASS** — exit 0 |
| Frontend tests | `npm test` | **PASS** — exit 0; 26 files, 219 tests |
| Frontend build | `npm run build` | **PASS** — exit 0; Vite + PWA |
| Compose validation | `docker compose -f docker-compose.yml config --quiet`; `-f docker-compose.yml -f docker-compose.override.yml config`; `-f docker-compose.production.yml config` | **PASS** — all exit 0; effective dev merged `prefer`, production `verify-full` + PG cert path (`04-compose-validation.txt`) |
| Container runtime | compose up / container boot | **NOT TESTED / BLOCKED** — Docker daemon not running |

Frontend files were not modified by this audit; the frontend results above are
local regression evidence only. Their raw logs are stored in the audit
scratch directory and summarized in `10-frontend-checks.txt`.

**PHPStan attribution:** the 7 failing files are
`app/Http/Controllers/Api/UserController.php` (94),
`app/Models/User.php` (7), `app/Models/Permission.php` (6),
`app/Models/AssistantAssignment.php` (4),
`app/Modules/User/Services/UserService.php` (4),
`app/Services/RoleAssignmentService.php` (2),
`app/Casts/AuditLogValues.php` (1). None was modified by Phase 12.5 (the only
backend PHP file changed is `config/database.php`, which is outside PHPStan's
`app/` paths). These failures contradict Phase 12.4's checklist claim
("PHPStan level-max: 0 errors") and the repository CI requirement, so they are
reported as FAIL and block GO.

### 9.2 Local regression vs Supabase integration — kept separate

| Dimension | Local evidence | Supabase integration evidence |
|-----------|----------------|-------------------------------|
| Database connectivity | Local PostgreSQL 18.4 `127.0.0.1:5432/church_management_test` | **BLOCKED** — no host/credentials/CA |
| TLS enforcement | Fail-closed `require`/`verify-full` proved against `ssl=off` server; DSN wiring verified | **BLOCKED** — `ssl=true`, invalid CA, hostname mismatch, IPv6 not executed |
| Full test suite | PASS (1131 / 4669) | Not run against Supabase |
| Backups | Phase 11 local dump/restore historical PASS; encryption/offsite/schedule absent | **BLOCKED** |
| Docker runtime | Compose config validation PASS | **NOT TESTED** — daemon down |

Local green results do **not** substitute for Supabase integration verification.

---

## 10. Evidence index (`docs/security/evidence/phase12_5/`)

| File | Content |
|------|---------|
| `00-git-status-before.txt`, `00-git-status-after.txt`, `00-head-commit.txt`, `00-working-tree-diff-stat.txt` | Preservation snapshot before/after |
| `01-sslmode-effective-config.txt` | Env declarations, effective Laravel config, libpq and Laravel PDO probes |
| `02-phpunit-postgres-baseline.txt` | Full suite before corrections (1131 / 4667, exit 0) |
| `03-phpunit-xml-sslmode-inheritance.txt` | `phpunit.xml` inheritance failure before / pass after |
| `04-compose-validation.txt` | Dev, merged dev, production Compose config validation; daemon status |
| `05-laravel-pdo-tls-probe.txt` | DSN reflection, `PGSSLROOTCERT` mapping, invalid-CA/plaintext probes |
| `06-production-sslmode-guard.txt` | Entrypoint guard syntax + 6 isolated cases |
| `07-security-suite.txt` | Security suite 381 tests / 1538 assertions |
| `08-phpstan.txt` | PHPStan 118 errors / 7 files / 345 analyzed files |
| `09-pint.txt` | Pint failures (2 pre-existing untracked files) and targeted pass |
| `10-frontend-checks.txt` | Frontend i18n / typecheck / lint / tests / build |
| `11-config-cache.txt` | `config:cache` / `config:clear` behaviour and entrypoint rebuild |
| `12-phpunit-postgres-after.txt` | Full suite after first correction batch (1131 / 4669, exit 0) |
| `13-phpunit-postgres-final.txt` | Full suite final confirmation after all corrections (1131 / 4669, exit 0) |

---

## 11. Conclusion

The environment-isolation defects found in the pre-audit state (duplicate
`DB_SSLMODE` resolving last-wins to `verify-full`, unpinned `phpunit.xml`, no
`sslrootcert` wiring, no production entrypoint guard, misleading Supabase
documentation) were real and are now corrected and locally verified. The full
PHPUnit suite and security suite pass on the local PostgreSQL test database,
and frontend/Compose configuration checks pass.

However, the central claims of Phase 12.4 — a working, TLS-verified Supabase
Direct Connection — **remain unverified: BLOCKED** by the absence of any
Supabase hostname, credentials, or CA certificate. Backup encryption, external
storage, and scheduling are not implemented, Supabase backup/restore is
untested, Docker runtime could not be exercised, and PHPStan/Pint quality gates
fail in this working tree. Per the release criteria, the decision for Phase
12.5 is **NO-GO** — see `PHASE_12_5_RELEASE_DECISION.md`.
