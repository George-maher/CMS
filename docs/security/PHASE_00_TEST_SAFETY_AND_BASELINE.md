# Phase 0 — Test Safety and Baseline

**Project:** Church Management System (`D:\xampp\htdocs\CHproject`)
**Date:** 2026-12-12
**Phase status:** **VERIFIED COMPLETE**
**Gate:** The test suite can no longer migrate, truncate or wipe a database whose
name does not identify it as disposable. Proven at runtime against the
preserved 8-user baseline before any further phase was started.

---

## 1. Why this phase existed

The previous runtime verification recorded a real data-loss incident: a test run
executed `RefreshDatabase` → `migrate:fresh` against the **development**
database (`church_management`), destroying a 24-account fixture. The surviving
8-user baseline is what is left.

Phase 0 had one objective: make that outcome structurally impossible *before*
touching any vulnerability, so every later phase could run tests without risking
the remaining data.

Two independent defects caused the incident, and both still existed at the start
of this phase:

1. **The guard ran too late.** `Tests\TestCase::setUp()` called
   `parent::setUp()` first and only then checked the database name. By that
   point Laravel had already booted the test traits — including
   `RefreshDatabase`, whose migration is the destructive step.
2. **`phpunit.xml` could not win.** PHPUnit only writes an `<env>` value when
   the entry is marked `force="true"` **or** the variable is not already set in
   the process. The application container exports
   `DB_DATABASE=church_management`, so every `<env name="DB_DATABASE"
   value="church_management_test"/>` in `phpunit.xml` was silently ignored
   unless the operator remembered `-e DB_DATABASE=church_management_test`.

The previous safety depended entirely on the operator remembering a flag. That
is not a control; it is a habit.

---

## 2. Skills and tools actually used

| Skill / tool | Status | How it was used |
|---|---|---|
| `tdd-best-practices` | **Used** | Applied "test behaviour, not implementation" to the guard's decision table, and the skill's guidance to use real disposable infrastructure where the framework lifecycle itself is the subject, which is why the guard was proven with real PHPUnit + real PostgreSQL rather than a mock. |
| Laravel framework source (`vendor/`) | **Used** | Lifecycle ordering and config/URL merge behaviour were read from the installed 12.x source, not recalled. |
| PHPUnit source (`vendor/phpunit`) | **Used** | `PhpHandler::handleEnvVariables()` read to establish `force` semantics. |
| Docker / `docker compose` | **Used** | Stack start, health, volume identity. |
| PostgreSQL (`psql` via `docker exec`) | **Used** | Read-only baseline counts and test/dev separation. |
| PHPUnit via `php artisan test` | **Used** | All verification runs below. |
| Pint | **Used** | Style gate on the changed files. |
| OWASP ZAP MCP / Semgrep / Strix | **Not available** | Not installed in this environment; not required for Phase 0 and no installation was attempted. |
| Playwright MCP | Available, **not used this phase** | No browser surface in Phase 0. |

---

## 3. Environment inventory (verified, read-only)

Docker Desktop was stopped at the start of the phase and was started; containers
were absent but **both named volumes survived**, so nothing was recreated.

| Item | Observed value |
|---|---|
| Containers | `church_postgres`, `church_app`, `church_nginx`, `church_frontend`, `church_worker`, `church_scheduler` — all `Up (healthy)` |
| PostgreSQL volume | `chproject_postgres_data` → `/var/lib/postgresql/data` (pre-existing, reattached, not created) |
| Compose project | `chproject` |
| Databases | `church_management`, `church_management_test`, `postgres` |
| Container `DB_DATABASE` at runtime | `church_management` (**this is the value that overrode `phpunit.xml`**) |
| `bootstrap/cache/config.php` | **Absent** — configuration is not cached, so runtime env is authoritative |

### Baseline record counts — development database (`church_management`)

Captured before Phase 0 work, and again after every destructive-risk
verification:

| Table | Count |
|---|---|
| `users` | 8 |
| `churches` | 2 |
| `stages` | 3 |
| `classes` | 2 |
| `attendances` | 1 |
| `attendance_contexts` | 21 |
| `qr_invites` | 4 |
| `permissions` | 28 |
| `role_permission` | 123 |
| `migrations` | 117 (0 pending) |

The stop conditions in the brief ("baseline records disappear or counts change
unexpectedly") were checked against this table at every step. **No count
changed at any point in this phase.**

### Test database separation — `church_management_test`

| Check | Value |
|---|---|
| Base tables | 44 |
| `users` rows | 0 |
| `migrations` rows | 117 |

The two databases share a PostgreSQL server but are separate logical databases,
so `migrate:fresh` on the test database cannot reach a single row of the
development database.

---

## 4. Test-infrastructure inventory

| Mechanism | Files | Notes |
|---|---|---|
| `RefreshDatabase` | **87** | The destructive path: `migrate:fresh` on first use per process. |
| `DatabaseMigrations` | **0** | The word appears only in comments. `MigrationRollbackTest` deliberately uses `RefreshDatabase` instead. |
| `DatabaseTransactions` | **0** | — |
| Test classes extending `Tests\TestCase` | **91** | All covered by one guard hook. |
| Test classes extending raw `PHPUnit\Framework\TestCase` | **3** | `ExampleTest`, `PhpunitSuiteConfigurationTest`, and the new `TestDatabaseGuardTest`. None of them touch a database. |

Destructive commands that exist outside the suite (inventory only, **not run**):

| Location | Command | Assessment |
|---|---|---|
| `.github/workflows/ci.yml:136` | `php artisan migrate:fresh --force` | Runs against the CI service database `church_test`, a disposable per-job container. Acceptable. |
| `backend/scripts/rehearse-production-migration.sh:20` | `php artisan migrate:fresh --force` | Operator-run rehearsal. Header documents that the target must be a throwaway database (`chrehearsal`). Out of scope for the automated guard; noted as a manual residual risk in §9. |
| `php artisan migrate:fresh` / `db:wipe` | — | Not present in `backend/app`, `backend/tests`, or `backend/database`. |

---

## 5. Root cause, established from source

### 5.1 The hook ordering

`Illuminate\Foundation\Testing\TestCase::setUp()` →

`Illuminate\Foundation\Testing\Concerns\InteractsWithTestCaseLifecycle::setUpTheTestEnvironment()`:

```php
if (! $this->app) {
    $this->refreshApplication();                 // line 96
    ParallelTesting::callSetUpTestCaseCallbacks($this);
}

$this->setUpTraits();                            // line 101  <-- RefreshDatabase runs here
```

`setUpTraits()` is what calls `refreshDatabase()` / `runDatabaseMigrations()`.
Therefore:

- a check in `setUp()` **after** `parent::setUp()` is **too late** (this was the old defect);
- a check in `refreshApplication()` is **the first point that is both after application boot and before any migration**.

### 5.2 The environment precedence

`PHPUnit\TextUI\Configuration\PhpHandler::handleEnvVariables()`:

```php
if ($force || getenv($name) === false) {
    putenv("{$name}={$value}");
}
$value = getenv($name);
if ($force || ! isset($_ENV[$name])) {
    $_ENV[$name] = $value;
}
```

Without `force="true"`, an already-exported variable wins. Reproduced directly:

| Command | `config('database.connections.pgsql.database')` |
|---|---|
| `docker exec church_app php …` | `church_management` |
| `docker exec -e DB_DATABASE=church_management_test church_app php …` | `church_management_test` |

### 5.3 The third bypass, which a config-only guard would miss

`DatabaseManager::configuration()` merges a connection URL into the connection
config **after** `config()` has been read:

```php
return (new ConfigurationUrlParser)->parseConfiguration($config);
```

For the `pgsql` connection the URL comes from `DATABASE_URL`
(`config/database.php:76`), not `DB_URL`. So a run can present
`DB_DATABASE=church_management_test` while the connection actually opens
`church_management`. Verified:

| Signal | With `DB_DATABASE=church_management_test` **and** `DATABASE_URL=…/church_management` |
|---|---|
| `config('…pgsql.database')` | `church_management_test` |
| `DB::connection()->getDatabaseName()` | `church_management` |
| `select current_database()` | `church_management` |

A guard that only reads configuration would have passed this run. The
implemented guard asks the server.

---

## 6. Implementation

| File | Change | Purpose |
|---|---|---|
| `backend/tests/Support/DatabaseSafety.php` | **New** | Single, pure decision point for "may this database be destroyed?". `permits()` accepts `:memory:` or a name ending in `_test`; `refusal()` builds the actionable, credential-free error. |
| `backend/tests/TestCase.php` | **Modified** | Replaced the post-`parent::setUp()` assertion with an override of `refreshApplication()` that validates the connection before `setUpTraits()` can migrate. Validates the configured name **and** the database the server actually opened (`current_database()` on pgsql). |
| `backend/phpunit.xml` | **Modified** | `CACHE_STORE` and `DB_URL` now carry `force="true"`; added `<env name="DATABASE_URL" value="" force="true"/>`. |
| `backend/tests/Unit/TestDatabaseGuardTest.php` | **New** | Locks the decision table (permitted / refused names, and that the message stays actionable and credential-free). |

### Design decisions and their reasons

- **Why `refreshApplication()` and not literally "before `parent::setUp()`".**
  The brief asks for a guard "before `parent::setUp()`" whose real requirement is
  "before any `parent` setup or migration can execute". Before `parent::setUp()`
  there is no application, so `config()` does not exist and the resolved
  connection cannot be inspected — a check there would have to trust `.env` or
  the XML, which §5.2 and §5.3 prove is exactly how the incident happened.
  `refreshApplication()` satisfies the requirement's intent with a stronger
  check. The ordering is visible in the stack trace of the runtime proof below
  (`tests/TestCase.php:55` called from `:41`).
- **`DB_DATABASE` is deliberately not forced.**
  CI exports `DB_DATABASE=church_test` (a valid disposable name) and must be
  able to target its own service container. Forcing the XML value would break
  CI. The runtime guard, not the XML, is the control.
- **`CACHE_STORE` is forced to `array`.**
  The rate limiter previously leaked between tests through the shared cache
  store, producing 429 noise (14 failures instead of 6 in one targeted run).
  Forcing `array` makes every test process start with an empty cache.
- **`DATABASE_URL` is forced empty.**
  It is the documented bypass in §5.3. The guard still refuses the run if a URL
  appears by another route, so this is defence in depth, not the only defence.
- **The guard applies to every `Tests\TestCase` subclass, not only DB tests.**
  All 87 `RefreshDatabase` files extend it, so there is no test that can reach a
  migration without being checked.

---

## 7. Verification evidence

All commands were run inside the existing `church_app` container. The
development database counts were captured before and after each run.

### V1 — Guard refuses the development database (no `-e` flag)

```
docker exec church_app php artisan test tests/Feature/RequestIdTest.php
```

```
FAILED  Tests\Feature\RequestIdTest > a request id is generated when absent
RuntimeException

Refusing to run tests against 'church_management' (driver: pgsql). RefreshDatabase
and DatabaseMigrations destroy the database they run on, so the test database name
must end with `_test` (or be `:memory:` for SQLite). Target the dedicated test
database explicitly, for example:
`docker exec -e DB_DATABASE=church_management_test church_app php artisan test`.

at tests/TestCase.php:55
  1  tests/TestCase.php:55
  2  tests/TestCase.php:41
```

| Check | Before | After |
|---|---|---|
| `users` | 8 | **8** |
| `migrations` | 117 | **117** |
| `churches` | 2 | **2** |

**Result: refused, and no migration ran.** The two-line trace (`:41` →
`:55`) shows the refusal originates in the pre-trait hook.

### V2 — Guard permits the dedicated test database

```
docker exec -e DB_DATABASE=church_management_test -e CACHE_STORE=array \
  church_app php artisan test tests/Feature/RequestIdTest.php
```

```
Tests:    7 passed (26 assertions)
EXIT=0
```

### V3 — Guard catches a `DATABASE_URL` redirect (the bypass a config-only check misses)

Probe script expanded the container's own credentials and never printed them.
It set `DB_DATABASE=church_management_test` and
`DATABASE_URL=…/church_management`.

```
config_database=church_management_test
connection_getDatabaseName=church_management
current_database=church_management
```

then the suite:

```
Refusing to run tests against 'church_management' (driver: pgsql). …
at tests/TestCase.php:85
```

**Result: refused at the live-connection check (`:85`), i.e. the guard detected
that the database the server opened was not the one the configuration named.**

### V4 — Final-state refusal (after the `phpunit.xml` hardening)

```
docker exec church_app php artisan test tests/Feature/RequestIdTest.php --filter=unsafe
→ Refusing to run tests against 'church_management' (driver: pgsql). …
→ Tests: 1 failed (0 assertions)   EXIT=2
```

The XML hardening did not weaken the guard: `DB_DATABASE` is still supplied by
the container, and the guard still refuses it.

### V5 — The policy's own tests

```
docker exec -e DB_DATABASE=church_management_test -e CACHE_STORE=array \
  church_app php artisan test tests/Unit/TestDatabaseGuardTest.php \
  tests/Unit/PhpunitSuiteConfigurationTest.php
```

```
Tests:    15 passed (173 assertions)
EXIT=0
```

`PhpunitSuiteConfigurationTest` still passes, so the `phpunit.xml` edit did not
break the existing suite-parity or env-shape contracts.

### V6 — Style gate

```
docker exec church_app vendor/bin/pint --test \
  tests/TestCase.php tests/Support/DatabaseSafety.php tests/Unit/TestDatabaseGuardTest.php
→ PASS … 3 files      PINT_EXIT=0
```

### V7 — Regression gate: Security suite

```
docker exec -e DB_DATABASE=church_management_test -e CACHE_STORE=array \
  -e APP_ENV=testing church_app php artisan test --testsuite=Security
```

```
Tests:    10 failed, 369 passed (1472 assertions)
Duration: 302.05s
EXIT=1
```

| | Before Phase 0 | After Phase 0 |
|---|---|---|
| Security suite | 10 failed / 369 passed / 1472 assertions | **10 failed / 369 passed / 1472 assertions** |

Identical. The guard changed the safety of the run, not its results. The 10
failures are the pre-existing findings already documented in
`FINAL_RUNTIME_SECURITY_VERIFICATION_REPORT.md` and scheduled for Phases 2 and 6:

- 4 × Assistant-Admin scope (`TenantArchitectureTest`, `ClassSecretaryScopeTest` ×2, `StageAdminAuthorizationMatrixTest`)
- 6 × invite acceptance / verified-email state (`InviteRegistrationFlowTest` ×5, `ServantLoginLifecycleTest` ×1)

Full console output: `…\Temp\opencode\phase0\security-suite-post-phase0.txt`.

### V8 — Repository state

```
git status --short
entries=206   modified=148   deleted=4   untracked=54
```

Phase 0 added exactly two new files and modified exactly two files:

```
 M backend/phpunit.xml
 M backend/tests/TestCase.php
?? backend/tests/Support/DatabaseSafety.php
?? backend/tests/Unit/TestDatabaseGuardTest.php
```

No existing change was stashed, reset, committed or discarded.

---

## 8. What this phase does and does not prove

**Proven:**

- A `Tests\TestCase` run cannot reach `migrate:fresh`/`migrate` on a database
  whose resolved name does not end in `_test`.
- The check happens before `setUpTraits()`, i.e. before the destructive call.
- The check inspects the connection the server actually opened, so a
  `DATABASE_URL` redirect cannot slip past it.
- The dedicated test database is still usable and the whole Security suite
  behaves exactly as before.

**Not proven / not attempted:**

- The 10 pre-existing suite failures were **not** fixed in this phase (Phases 2
  and 6).
- The full Feature/Unit suite was not run in this phase, per the brief's gate
  ("do not run the full test suite until this phase is VERIFIED"). The Security
  suite plus the targeted files were the Phase 0 regression gate; the full run
  belongs to Phase 7.
- No vulnerability was remediated in this phase.

---

## 9. Residual risks

| Risk | Severity | Mitigation / note |
|---|---|---|
| A human runs `php artisan migrate:fresh` in the app container directly | High | Outside test code; cannot be guarded by PHPUnit. Baseline counts are recorded here so any future change is detectable. |
| A developer database deliberately named `*_test` would pass the policy | Low | The convention is the control. Renaming the development database is a human decision, not an accident. |
| A test that reconfigures `database.default` **after** setUp could point at another database | Low | No such test exists (the only `database.default` reassignment is in a pure unit test with no connection). |
| `php artisan test --parallel` | None observed | Laravel appends `_test_{token}` to the base name **after** `refreshApplication()`, so the guard validates the base name `…_test` and the token-suffixed derivative is safe by construction. Parallel mode is not used by this project. |
| Every `Tests\TestCase` run now needs a reachable database | Low | Intentional fail-closed behaviour: if the connection cannot be verified, the run is refused with the reason. The two pure unit tests that avoid the guard extend PHPUnit's `TestCase` directly and touch no database. |
| `scripts/rehearse-production-migration.sh` truncates its target | Medium | Operator tool; header states the disposable-database precondition. Not executed in this project. |

---

## 10. Phase gate

Phase 0 is **VERIFIED COMPLETE**:

- [x] Git changes preserved
- [x] Docker health verified (6/6 healthy)
- [x] Volume identity verified (`chproject_postgres_data`, reattached)
- [x] Baseline counts recorded and unchanged
- [x] PHPUnit configuration, TestCase and all test traits inspected
- [x] Dedicated test database verified separate (44 tables, 0 users)
- [x] Fail-closed guard implemented **before** any migration can run
- [x] Guard rejects the development database (by env, and by URL redirect)
- [x] Guard permits the dedicated test database
- [x] No regression versus the pre-phase baseline

**Next:** Phase 1 — Sensitive Data Exposure and API Response Security.
