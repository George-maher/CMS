# Phase 12.5 — Findings Register

**Audit date:** 2026-12-20
**Scope:** independent re-verification of Phase 12.4 (environment isolation,
`DB_SSLMODE`, Supabase credential terminology, production connection
architecture, Laravel PDO TLS, backup/restore readiness).
**Classification key:** PASS (actual evidence) · FAIL (verified failure) ·
BLOCKED (missing credential / external dependency) · NOT TESTED (no execution
evidence).

Evidence files referenced below live in `docs/security/evidence/phase12_5/`
unless a different path is given. No secret values appear in this register.

---

## A. DB_SSLMODE and environment isolation

### F-01 — Duplicate `DB_SSLMODE` in `backend/.env`: last declaration won (`verify-full`) — **FAIL (before) → PASS (after correction)**

* **Evidence (before):** `backend/.env` line 14 `DB_SSLMODE=prefer` and line 36
  `DB_SSLMODE=verify-full`. `php artisan tinker` showed
  `config('database.connections.pgsql.sslmode') = verify-full`.
* **Why last wins:** an isolated probe against the bundled
  `vlucas/phpdotenv` 5.7.0 with the same immutable repository returned the
  **second** value for a duplicated key. Immutability protects variables that
  already exist in the process environment (`$_SERVER`/`$_ENV`); it does not
  stop a later line in the same `.env` file from overwriting an earlier one.
* **Consequence:** the "development" block and the "Supabase production" block
  shared one file, and the production value silently became the effective value
  for host-run development and for the default `phpunit.xml` suite. Against the
  plaintext local PostgreSQL instance this produced
  `SQLSTATE[08006] [7] server does not support SSL, but SSL was required`.
  Two declarations in one `.env` are **not** environment separation.
* **Correction:** `DB_SSLMODE` is now declared once (line 14, `prefer`); the
  Supabase section carries a comment only. Effective value is now `prefer`
  (evidence `01-sslmode-effective-config.txt`).

### F-02 — `backend/phpunit.xml` did not pin `DB_SSLMODE`; the test environment inherited `.env` — **FAIL (before) → PASS (after correction)**

* **Evidence (before):** only `phpunit.postgres.xml` forced `DB_SSLMODE=prefer`.
  `phpunit.xml` had no `DB_SSLMODE` entry. Running
  `php -c phpunit.xml tests/Feature/RequestIdTest.php` (with `DB_HOST=127.0.0.1`,
  `DB_PORT=5432`) exited `2` with all 7 tests erroring on
  `server does not support SSL, but SSL was required` — the value came from
  `backend/.env` (F-01). See `03-phpunit-xml-sslmode-inheritance.txt`.
* **Correction:** `backend/phpunit.xml` now forces `DB_SSLMODE=prefer` via both
  `<env … force="true"/>` and a mirrored `<server …/>` entry (PHPUnit 11 only
  writes `putenv`/`$_ENV` for `<env>`; Laravel's immutable repository reads
  `$_SERVER` first). Re-running the same test after the fix: exit `0`,
  `OK (7 tests, 26 assertions)`, including with `DB_SSLMODE=verify-full`
  adversarially exported in the shell.

### F-03 — `backend/phpunit.postgres.xml` forced `DB_SSLMODE` only through `<env>`, which an exported `$_SERVER` value can override — **FAIL (before) → PASS (after correction)**

* **Evidence:** the file had `<env name="DB_SSLMODE" value="prefer" force="true"/>`
  with no `<server>` mirror, while its own repository comments (and PHPUnit
  11 `PhpHandler`, verified in vendor source) note that `<env>` does not touch
  `$_SERVER` and Laravel reads the server adapter first. A shell/container
  exporting `DB_SSLMODE=verify-full` would therefore break the suite despite
  `force="true"`.
* **Correction:** added `<server name="DB_SSLMODE" value="prefer"/>`. Verified
  by exporting `DB_SSLMODE=verify-full` in the shell and running
  `RequestIdTest` with `-c phpunit.postgres.xml`: exit `0`, 7/7 pass.

### F-04 — `config/database.php` never wired `PGSSLROOTCERT` into the connection — **FAIL (before) → PASS (after correction)**

* **Evidence:** the `pgsql` connection had `'sslmode' => env('DB_SSLMODE', 'require')`
  but no `sslrootcert` key. Laravel 12's `PostgresConnector::addSslOptions()`
  (verified in vendor source) only adds `sslmode`, `sslcert`, `sslkey`,
  `sslrootcert` when present in config. `PGSSLROOTCERT` reached libpq only
  implicitly as an environment variable, so Laravel configuration alone could
  not express CA pinning, and tests could not observe it
  (`config(...sslrootcert)` was `NULL`).
* **Correction:** added `'sslrootcert' => env('PGSSLROOTCERT') ?: null`.
  Verified by DSN reflection: dev DSN omits `sslrootcert`, production-shaped
  config produces
  `pgsql:host=db.example.supabase.co;dbname='postgres';port=5432;sslmode=verify-full;sslrootcert=/run/pg-tls/ca.crt`
  (`05-laravel-pdo-tls-probe.txt`).

### F-05 — Production entrypoint did not fail closed on `DB_SSLMODE` — **FAIL (before) → PASS (logic verified in isolation); container boot NOT TESTED**

* **Evidence (before):** `backend/docker-entrypoint.sh` production validation
  required `APP_ENV`, `APP_DEBUG=false`, `APP_KEY`, `DB_CONNECTION=pgsql` and
  DB host/database/user/password, but nothing about `DB_SSLMODE`. The
  `config/database.php` fallback is `require` (encrypted, **no CA or hostname
  validation**). A production deployment that forgot `DB_SSLMODE` would silently
  downgrade from `verify-full` to `require` — the Phase 11 posture, not the
  Supabase posture.
* **Correction:** production mode now adds blockers when `DB_SSLMODE` is not
  exactly `verify-full`, and when `PGSSLROOTCERT` is set but not a readable
  file. `bash -n` exits 0; the extracted guard block was exercised with `sh`
  for unset / `require` / `prefer` / `verify-full` / readable cert /
  unreadable cert (`06-production-sslmode-guard.txt`).
* **Not tested:** actual container boot cannot be exercised — Docker daemon is
  not running (see F-20).

### F-06 — Effective production configuration could inherit the local `backend/.env` through `env_file` — **FAIL (design risk, open)**

* **Evidence:** `docker-compose.production.yml` (the Phase 11 isolated
  verification stack) sets `env_file: ./backend/.env` and relies on
  `environment:` keys to override the DB values. Effective merged config is
  correct today (`DB_SSLMODE=verify-full`, `DB_HOST=postgres`,
  `DB_USERNAME=church_app`, `PGSSLROOTCERT=/var/www/pg-tls/server.crt`,
  `04-compose-validation.txt`), but every other variable added to the local
  `.env` in future silently enters the production-mode container (e.g.
  `SUPABASE_*`, `MAIL_*`, `APP_DEBUG`, `SESSION_*`). This is fragile
  environment separation.
* **Recommendation:** remove `env_file: ./backend/.env` from the production
  Compose stack and pass only the required production variables explicitly
  (or a dedicated, non-committed production env file). Not changed here to
  avoid altering the Phase 11 stack without a runtime test.

### F-07 — Dev example env templates disagreed on `DB_SSLMODE` — **FAIL (before) → PASS (after correction)**

* `.env.docker.example` (root) and `backend/.env.docker.example` both set
  `DB_SSLMODE=verify-full` / `disable` for a development template; the audit
  requirement is `prefer` for development. Both templates now say `prefer`.
* `.env.docker` / `backend/.env.docker` are staged-deleted files (never to be
  restored); their leftover values (`verify-full` / `require`) were not edited.
* `backend/.env.example` (APP_ENV=production) still shows `DB_HOST=127.0.0.1`,
  `DB_USERNAME=postgres`, `DB_SSLMODE=require` — **open low-severity finding**:
  it contradicts the documented Supabase/verify-full production shape. The
  new entrypoint guard prevents a silent downgrade, but the template should be
  corrected when the production env is finalized.

---

## B. Supabase credential terminology

### F-08 — Documentation called `DB_PASSWORD` the "Supabase service role password" — **FAIL (documentation) → corrected**

* **Evidence:** `docs/deployment/SUPABASE_DIRECT_CONNECTION_ARCHITECTURE.md`
  described `DB_PASSWORD` and `DB_SUPABASE_PASSWORD` as "Supabase-provided
  service role password" / "Service role password". That is category **D**
  (`service_role` API key, a PostgREST/Storage JWT) used for category **A/B**
  (PostgreSQL role password). An operator following the table could paste the
  `service_role` JWT into `DB_PASSWORD`.
* **Correction:** added an explicit A/B/C/D credential terminology table; the
  password row now says PostgreSQL password of `church_app`, not an API key.
* **Code check — PASS:** `config/database.php` reads only `DB_*`;
  `SUPABASE_SERVICE_ROLE_KEY` is read only server-side
  (`config/supabase-storage.php`, `AppServiceProvider`, `SupabaseStorageService`,
  `CreateStorageBuckets`); frontend `.env`/`.env.example` contain no Supabase
  keys; no `service_role` string in `frontend/src` (also guarded by
  `frontend/src/test/pwaIsolation.test.ts`). No credential mixing found in
  current code or config.
* **Least-privilege role:** `church_app` (CRUD on application tables, no DDL,
  no ownership, no test-DB access) was verified on the local Docker stack in
  Phase 11 (`docs/security/PHASE_11_POSTGRESQL_APPLICATION_USER.md`).
  A read-only `church_backup` role is additionally recommended for backups.
  **Applying roles to the remote Supabase project is BLOCKED** — no
  credentials and no owner authorization; this audit executed no remote
  changes.

### F-09 — `DB_SUPABASE_*` and `SUPABASE_*` variables are declared but not consumed — **FAIL (documentation/implementation divergence) → corrected in docs; code untouched**

* **Evidence:** `DB_SUPABASE_HOST/PORT/DATABASE/USERNAME/PASSWORD` appear in
  `backend/.env` and all three Compose app/worker/scheduler blocks, but
  `config/database.php` never reads them (grep across `backend/app`,
  `backend/config`, `backend/routes`: zero references). The architecture
  document's "Effective Laravel Configuration" also claimed a config block that
  does not exist (`env('DB_SUPABASE_USERNAME')`, `'sslrootcert' => env('PGSSLROOTCERT')`,
  `PDO::ATTR_SSLMODE => 3`). `PDO::ATTR_SSLMODE` is **not defined** in PHP
  8.2's pdo_pgsql (probed: `UNDEFINED`); implementing that snippet would be a
  fatal error.
* **Correction:** the architecture document now reproduces the real
  `config/database.php` and marks `DB_SUPABASE_*` as unused placeholders. The
  application code was not rewired — production must set the real `DB_*`
  variables.
* **Remaining risk:** the dead `DB_SUPABASE_*` keys invite an operator to fill
  them in and believe production is configured. Wiring or removing them is
  recommended before release.

---

## C. Production connection architecture and Laravel PDO TLS

### F-10 — Supabase production connectivity is unverified — **BLOCKED**

* **Evidence:** `backend/.env` has empty `SUPABASE_URL`, `SUPABASE_ANON_KEY`,
  `SUPABASE_SERVICE_ROLE_KEY`, `DB_SUPABASE_HOST`, `DB_SUPABASE_USERNAME`,
  `DB_SUPABASE_PASSWORD` (length 0, values not printed). No `*.supabase.co`
  hostname exists anywhere in configuration; no CA certificate file (`*.crt`,
  `*.pem`, `*.cer`, `*.key`) exists outside vendor/node_modules.
* **Consequently NOT verifiable here:** Supabase Direct hostname, port 5432
  reachability, DNS resolution, IPv6 egress, CA mounting, `sslmode=verify-full`
  against Supabase, hostname validation, `ssl=true` from `pg_stat_ssl`.
* **Do not claim Supabase integration is verified.** The Phase 12.4
  `CONDITIONAL GO` was based on prepared configuration, not a successful
  connection; nothing in this audit changes that status to verified.

### F-11 — Laravel PDO TLS verification status — **PARTIAL (local plaintext probe) / BLOCKED (Supabase) / NOT TESTED (valid CA, wrong CA, hostname mismatch)**

* **What was actually executed via the real Laravel connection**
  (`DB::connection('pgsql')`, same DSN path as production) against the local
  PostgreSQL 18.4 at `127.0.0.1:5432/church_management_test`:
  * `sslmode=prefer` → connected; `SELECT pg_backend_pid()` +
    `SELECT ssl, version, cipher, bits FROM pg_stat_ssl WHERE pid = pg_backend_pid()`
    returned `{"ssl":false,"version":null,"cipher":null,"bits":null}`
    (server has `ssl=off`, so no TLS was negotiated).
  * `sslmode=require` → `SQLSTATE[08006] [7] server does not support SSL, but SSL was required`.
  * `sslmode=verify-full` (with and without `PGSSLROOTCERT`) → same failure.
* **What could not be tested:** a TLS-enabled PostgreSQL endpoint. The host
  instance reports `ssl = off`; Docker (which had a TLS-enabled `church_postgres`
  container in Phase 11, evidence
  `docs/security/evidence/phase11/04-laravel-church-app-ssl-clean.txt`) is not
  running. There is no Supabase project to connect to. Therefore
  `ssl=true`, invalid-CA failure, hostname-mismatch failure, and valid-CA
  success are **not** claimed as PASS. Phase 11's local Docker evidence remains
  valid history but was not re-executed and is not Supabase.
* **TLS wiring verified at unit level:** `PostgresConnector::getDsn()` emits
  `sslmode` and (after F-04) `sslrootcert` in the DSN (`05-laravel-pdo-tls-probe.txt`).

---

## D. Backup and restore readiness

### F-12 — Backups are unencrypted, local-only and unscheduled; Supabase restore untested — **FAIL (encryption / external storage / schedule) · BLOCKED (Supabase execution)**

* **Evidence:** `scripts/backup_postgres.ps1` dumps the local Docker
  `church_postgres` container and writes metadata with `encrypted = $false`.
  No `gpg`/`age`/`openssl` step exists; no external object storage target; no
  scheduled workflow (`.github/workflows/ci.yml` has no schedule trigger).
* **What is genuinely verified (Phase 11, local Docker):** logical backup
  produced (`02-backup-run.txt`, 238,740 bytes, SHA-256 recorded) and a restore
  into an isolated disposable container compared cleanly
  (`02-restore-verify.txt`, 45 tables, 0 mismatches, 0 orphan rows).
* **Documentation defect fixed:** `docs/deployment/SUPABASE_FREE_PLAN_LIMITATIONS.md`
  linked to a non-existent `docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md`
  and mentioned "daily incremental backups". A concrete plan now exists in
  `docs/deployment/SUPABASE_BACKUP_RESTORE_PLAN.md` covering: encrypted
  external backups (age/gpg), integrity verification, isolated disposable
  restore procedure, retention, recovery, and an explicit statement that the
  Supabase Free Plan provides **no** automatic daily backups.
* **Supabase backup/restore:** BLOCKED (no credentials; no isolated restore
  target).

---

## E. Regression and hygiene

### F-13 — PHPStan level-max fails in the current working tree — **FAIL**

* **Evidence:** `php vendor/phpstan/phpstan/phpstan analyse --level=max --memory-limit=1G --no-progress`
  exits `1`: **118 file errors in 7 files**:
  `app/Http/Controllers/Api/UserController.php` (94), `app/Models/User.php` (7),
  `app/Models/Permission.php` (6), `app/Models/AssistantAssignment.php` (4),
  `app/Modules/User/Services/UserService.php` (4),
  `app/Services/RoleAssignmentService.php` (2), `app/Casts/AuditLogValues.php` (1).
* **Analyzed file count verified:** `--debug` lists **345 unique files**, equal
  to the 345 `*.php` files under `backend/app` (PHPStan paths = `app/`).
* **Attribution:** all seven files pre-date Phase 12.5 (none was touched by
  this audit; `config/database.php` is outside the analysed paths). This
  contradicts Phase 12.4's GO checklist ("PHPStan level-max: 0 errors") and the
  repository's CI gate.

### F-14 — Pint fails in the current working tree — **FAIL (pre-existing untracked files)**

* **Evidence:** `vendor\bin\pint.bat --test` exits `1` reporting only
  `backend/test_conn.php` and `backend/test_pdo.php` — pre-existing untracked
  debug scripts (preserved per the preservation rule, not deleted).
  `vendor\bin\pint.bat --test config/database.php` passes (exit 0), so the file
  changed by this audit is clean. CI checks the committed tree, from which
  these stray scripts are absent.

### F-15 — Documentation from Phases 12 / 12.4 does not match reality — **FAIL (accuracy)**

* `docs/security/PHASE_12_FINAL_RELEASE_READINESS.md` states `backend/.env`
  contains `APP_ENV=production`, `DB_DATABASE=church_management_test`,
  `DB_SSLMODE=require` and that PostgreSQL has `ssl = on`. The current
  `backend/.env` had `APP_ENV=local`, `DB_DATABASE=church_management`,
  duplicate `DB_SSLMODE` (F-01); the local server reports `ssl = off`.
* `docs/security/PHASE_12_4_RELEASE_DECISION.md` requires
  "`DB_SSLMODE=verify-full` configured in `backend/.env` for production
  environment" — a single `.env` cannot separate environments (F-01 proved it
  silently overrode development), and production runs from platform env vars,
  not from this file.
* `docs/deployment/SUPABASE_DIRECT_CONNECTION_ARCHITECTURE.md` pointed to a
  missing `docs/security/PHASE_12_4_DATABASE_ROLE_MODEL.md`; corrected to the
  existing Phase 11 role document.
* `backend/phpunit.xml` comment says `DB_DATABASE` is "deliberately NOT forced"
  while the entry is `force="true"` — comment drift, not corrected (changing
  test-database precedence is out of scope).

### F-16 — Container runtime, Phase 11 stack and live PostgreSQL TLS could not be re-executed — **NOT TESTED / BLOCKED (environment)**

* Docker CLI v5.7.0 is present and `docker compose config` works offline
  (dev, merged dev, production: all exit 0 — **PASS**), but the Docker daemon
  is not running (`docker ps` fails: cannot connect to
  `dockerDesktopLinuxEngine`). Therefore container boot, entrypoint guard at
  runtime, live `pg_stat_ssl ssl=true` on the TLS container, and Compose
  `up` were **not tested**. The reachable local PostgreSQL is the host's
  PostgreSQL 18.4 at `127.0.0.1:5432` with `ssl = off`; `backend/.env` targets
  `127.0.0.1:5433` (Docker port), which is not listening.

### F-17 — Local regression after corrections — **PASS**

* Full PHPUnit on PostgreSQL (`phpunit.postgres.xml`, test DB
  `church_management_test`): exit 0, **1131 tests, 4669 assertions, 0
  failures, 0 errors, 0 skipped** (baseline before corrections reproduced the
  reported **1131 tests, 4667 assertions**, exit 0 — the two-assertion
  difference with an identical test count is explained by the two env-iteration
  assertions in `PhpunitSuiteConfigurationTest` reacting to the new
  `DB_SSLMODE` entry in `phpunit.xml`; final post-all-edits confirmation run:
  exit 0, 1131 tests, 4669 assertions, evidence
  `13-phpunit-postgres-final.txt`).
* Security suite (`phpunit.xml --testsuite=Security`, PostgreSQL): exit 0,
  **381 tests, 1538 assertions**.
* Frontend (unchanged by this audit): i18n PASS, typecheck PASS, ESLint PASS,
  Vitest 26 files / 219 tests PASS, production build PASS.
* Compose validation: PASS for `docker-compose.yml`,
  `docker-compose.yml` + override, `docker-compose.production.yml`.
* Not attributable to Phase 12.5: PHPStan (F-13) and Pint (F-14) failures.

### F-18 — Phase 12.4 release decision was CONDITIONAL GO — **superseded**

* See `docs/security/PHASE_12_5_RELEASE_DECISION.md`: **NO-GO** for production
  deployment at this time. Local regression passing does not establish
  production readiness.
