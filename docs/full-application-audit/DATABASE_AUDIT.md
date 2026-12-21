# Database Audit (PostgreSQL production, SQLite test compatibility)

## 1. Scope & Inventory

- **Production driver:** PostgreSQL (driver-aware migrations; SQLite supported in tests via `DB::connection()->getDriverName()` branches).
- **Test driver used for verification:** PostgreSQL 18.4 local instance, database `church_management_test` at `127.0.0.1:5432`.
- **Migrations:** 120 PHP migration files under `backend/database/migrations`.
- **Tenant model tables reviewed:** `churches`, `stages`, `classes`, `users`, `events`, `event_targets`, `qr_invites`, attendance/points/audit tables.
- **Safety guard:** `tests/Support/DatabaseSafety.php` — fail-closed policy; destructive tests refuse any connected database whose name does not end in `_test`.
- **Key config:** `backend/phpunit.xml` forces `DB_CONNECTION=pgsql`, `DB_DATABASE=church_management_test`, `DB_SSLMODE=prefer`, `DB_URL=""`, `DATABASE_URL=""` and other test-critical env values with `force="true"` (lines 112–181).

## 2. Verification Evidence

| Check | Command | Result | Evidence |
|---|---|---|---|
| Fresh migration | `php artisan migrate:fresh --force` | exit 0 (all 120 migrations applied on PostgreSQL) | `evidence/ci-local-migrate-fresh.log` |
| Tenant data audit | `php artisan tenant:audit` | exit 0; all composite FK child tables: **0 cross-church, 0 no-church, 0 orphaned** | `evidence/ci-local-tenant-audit.log`, `evidence/tenant-audit.log` |
| Schema verification | `php artisan tenant:verify-schema` | exit 0; composite tenant FKs and supporting unique keys OK | `evidence/ci-local-tenant-schema.log`, `evidence/tenant-verify-schema.log` |
| Rollback drill | `php artisan migrate:rollback --step=4 --force` | exit 0 (4 migrations rolled back) | `evidence/ci-local-rollback-4.log` |
| Re-migrate | `php artisan migrate --force` | exit 0 | `evidence/ci-local-remigrate.log` |
| Post-rollback schema verify | `php artisan tenant:verify-schema` | exit 0, all FKs OK | `evidence/ci-local-tenant-schema-after-rollback.log` |
| Rollback static lint | `php scripts/scan-broken-migration-rollbacks.php` | exit 0; scanned 120 migrations (advisory output only) | `evidence/migration-rollback-lint.log` |
| Full suite on PostgreSQL | `php artisan test` | 1169 passed (4787 assertions) | `evidence/backend-phpunit-postgres.log` |

### Composite Tenant Foreign Keys Verified OK
- `classes (church_id, stage_id) → stages` (`classes_church_stage_fk`)
- `users (church_id, stage_id) → stages` (`users_church_stage_fk`)
- `users (church_id, class_id) → classes` (`users_church_class_fk`)
- `events (church_id, class_year_id) → classes` (`events_church_class_fk`)
- `event_targets (church_id, class_id) → classes` (`event_targets_church_class_fk`)
- `qr_invites (church_id, stage_id) → stages` and `(church_id, class_id) → classes`
- Supporting unique keys verified: `stages.church_id+id`, `classes.church_id+id`.

### `tenant:audit` Sample Results (all zero inconsistencies)
| Child | Column | Parent | Cross-church | No church | Orphaned |
|---|---|---|---|---|---|
| classes | stage_id | stages | 0 | 0 | 0 |
| users | stage_id | stages | 0 | 0 | 0 |
| users | class_id | classes | 0 | 0 | 0 |
| events | class_year_id | classes | 0 | 0 | 0 |
| event_targets | class_id | classes | 0 | 0 | 0 |
| qr_invites | stage_id | stages | 0 | 0 | 0 |
| qr_invites | class_id | classes | 0 | 0 | 0 |

## 3. Findings

### D-01 — CI test database name mismatch (HIGH, release-gate) — FIXED
- **Root cause:** `.github/workflows/ci.yml` created `POSTGRES_DB: church_test` and exported `DB_DATABASE: church_test`, while `backend/phpunit.xml` forces `DB_DATABASE=church_management_test`. CI migration/tenant-audit steps and PHPUnit targeted different databases.
- **Fix:** `ci.yml` lines ~93–95 and ~113 now use `church_management_test`, matching `phpunit.xml` forced env.
- **Verification:** local equivalent (`migrate:fresh` → `tenant:audit` → `tenant:verify-schema` → `php artisan test`) passes on `church_management_test`.

### D-02 — Rollback drift on `attendance_qr_token` (LOW / advisory) — DOCUMENTED
- `scripts/scan-broken-migration-rollbacks.php` flags `2025_01_01_000006_add_attendance_qr_token_to_users.php` (drops column `attendance_qr_token` and unique index `users_attendance_qr_token_unique` in `down()` while `up()` creates them), and notes similar index create/drop asymmetry in other legacy migrations.
- The lint tool exits 0 (advisory). Authoritative rollback behavior is validated by `MigrationRollbackTest` and the rollback/re-migrate drill, both passing.
- **Status:** non-blocking advisory; full rollback lint output preserved in `evidence/migration-rollback-lint.log`.

### D-03 — Audit log JSON storage robustness (HIGH) — VERIFIED
- `AuditLogValues` cast and `AuditService` mask PII fields and sanitize strings for valid UTF-8, preventing malformed data from aborting business transactions.
- Verified by passing audit-log test coverage in the 1169-test suite (including Arabic/English content paths exercised by feature tests).

### D-04 — Raw SQL surface review (MEDIUM) — VERIFIED SAFE
- Scanned `backend/app` for `DB::raw`, `whereRaw`, `selectRaw`, `orderByRaw`, `havingRaw`, `DB::statement`, `unprepared`.
- Findings:
  - `AttendanceController.php:316` — `whereRaw('LOWER(name) LIKE ?', ['%'.strtolower($search).'%'])` parameter-bound.
  - `EventRegistrationController.php:93` — `orderByRaw('CASE status WHEN ? ...', [...])` fixed placeholders.
  - `EventRegistration.php` / `QRInvite.php` — `DB::raw('amount_paid + '.number_format(..., 2, '.', ''))` / `use_count` increments with server-side numeric formatting; no user-controlled strings interpolated.
  - `ResetApplicationData.php`, `TenantVerifySchema.php` — constant PostgreSQL statements and internally generated savepoint identifiers.
- **Status:** no SQL injection sink identified from static review.

### D-05 — Production migration / connection configuration (HIGH, external) — BLOCKED (infrastructure)
- Production Supabase PostgreSQL connectivity, least-privilege `church_app` role application, TLS `verify-full` CA path, and encrypted backup/restore verification require production credentials and network access not available in this environment.
- Static checks performed: `docker-compose.production.yml` renders (`docker compose -f docker-compose.production.yml config`) with dummy `P11_*` secrets: `/var/www/pg-tls/server.crt`, `DB_SSLMODE=verify-full`, `APP_DEBUG=false`, `DB_USERNAME=church_app`, no `env_file` directive, P11 values are Docker secrets (`evidence/production-compose-config.log`).
- `backend/docker-entrypoint.sh` fails closed when `DB_SSLMODE` is not `verify-full`, `APP_DEBUG` is true, or `APP_KEY`/CA is invalid (static review).
- **Status:** BLOCKED — cannot verify without Supabase access. Historical Phase 12.5 release decision remains NO-GO for production deployment until completed (see `REMAINING_FINDINGS.md`).

### D-06 — Local `.env` database port mismatch (LOW, environment) — DOCUMENTED
- `backend/.env` configures port 5433; local PostgreSQL listens on 5432. Not modified (local secret-bearing file, ignored by git). All local test invocations explicitly overrode DB env vars. Not a repository defect.

## Database Verdict
Schema integrity, composite tenant foreign keys, rollback/re-migrate behavior, and the full test suite were verified on PostgreSQL 18.4 with zero inconsistencies. Production Supabase connectivity/role/backup verification remains externally blocked.
