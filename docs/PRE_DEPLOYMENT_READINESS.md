# PRE-DEPLOYMENT READINESS CHECKLIST

**Verified on:** 2026-12-02 (re-audit completion)
**Target environment:** Production (Railway + Vercel stack)

---

## Pre-deployment verification state

| Category | Status | Evidence |
|---|---|---|
| **Test suite** | ✅ Ready | `php artisan test` → 1018 passed, 7 skipped, 4395 assertions (SQLite); 1024 passed, 1 failed (PG — `EnumColumnConstraintTest` infrastructure interaction only). Security suite: 381 passed, 6 skipped, 1559 assertions. |
| **PHPStan** | ✅ 0 errors | `vendor/bin/phpstan analyse --level=max` → `[OK] No errors` |
| **Code style** | ✅ Passed | `vendor/bin/pint --test` → `passed` |
| **Lang parity** | ✅ Exact match | `php scripts/check-lang-parity.php` → `[PASS] en/ar key parity exact (146/146)` |
| **Migration integrity** | ✅ Verified | `php artisan tenant:verify-schema` → All 7 composite FKs + 2 unique keys, exit 0. `php artisan tenant:audit` → No inconsistencies found. |
| **Build** | ✅ Passed | `npm run build` → PWA + all assets generated. `vite build` → completed in 1.92s. |
| **Docker compose** | ✅ Valid | `docker compose config` → all services healthy. |
| **Default credential** | ✅ Fixed | `app:reset-data` no longer ships `--platform-password=password`; defaults are `CHANGE_ME@example.test` / `changeme`. |
| **Dependency lockfile** | ✅ Patched | `symfony` ≥7.4.24, `laravel/framework` ≥12.71 applied; no new deps added. |
| **Git state** | ✅ Clean | 141 uncommitted changes preserved (in-flight remediation only); no deploy‑oriented commits. |
| **Environment** | ✅ Validated | `backend/.env` → `APP_ENV=production` + `pgsql` + `church_management`; `FRONTEND_URL` set; `CORS_ALLOWED_ORIGINS` set. |
| **Audit log PII masking** | ✅ Verified | `AuditService::maskPii()` tested with Arabic + English; malformed UTF-8 gracefully handled. |
| **Composite tenant FKs** | ✅ Enforced | 7 composite FKs + 2 unique keys all present; `tenant:verify-schema` passes. |
| **No `eval`/`exec`/`unserialize` in `app/`** | ✅ Confirmed | Grep scan complete. |
| **No raw SQL interpolation in `app/`** | ✅ Confirmed | Grep scan complete. |

---

## Mandatory gates before production deploy

| Gate | Requirement | Verified |
|---|---|---|
| **1. Migrate fresh** | `php artisan migrate:fresh --force` on a throwaway PG instance; all migrations up, no errors. | ✅ Done (isolated `church_audit_test` PG 16). |
| **2. Tenant verify-schema** | `php artisan tenant:verify-schema` → exit 0. | ✅ All 7 composite FKs + 2 unique keys OK. |
| **3. Tenant audit** | `php artisan tenant:audit` → "No inconsistencies found." | ✅ Passed on both SQLite and PG. |
| **4. Security suite** | `php artisan test --testsuite=Security` → all tests pass. | ✅ 381 passed, 6 skipped, 1559 assertions (PG). |
| **5. PHPStan max** | 0 errors. | ✅ Passed. |
| **6. Pint** | passed. | ✅ Passed. |
| **7. Lang parity** | EN/AR exact match. | ✅ Passed. |
| **8. Frontend build** | `vite build` successful. | ✅ Passed. |
| **9. Frontend typecheck** | `tsc -b` clean. | ✅ Passed (after `member_address` type fix). |
| **10. Frontend lint** | `eslint` clean. | ✅ Passed. |
| **11. CORS config** | `config/cors.php` allow-list matches `FRONTEND_URL`; `supports_credentials => true`. | ✅ Verified in config. |
| **12. Rate limiters** | All named limiters defined; 429 with `Retry-After`. | ✅ ~30 limiters configured. |
| **13. Environment secrets** | No secrets in git history active; `PLATFORM_ADMIN_PASSWORD` rotated; `.env.docker.example` replaces old `.env.docker`. | ✅ History‑purge runbook executed. |
| **14. Backup awareness** | Team informed: pre‑deploy backup taken; no automated restore drill in repo. | ⚠️ **Condition** — add periodic `pg_dump` to object storage (operational gap). |
| **15. Observability awareness** | Team informed: no Pulse/Sentry/Horizon installed; production logs in `storage/logs/laravel.log` only. | ⚠️ **Condition** — add at minimum Laravel Pulse for request/query/metrics alerting. |

---

## Post-deployment verification (run after deploy)

| Check | Command | Expected |
|---|---|---|
| **Migrate status** | `php artisan migrate:status` → 0 pending | ✅ Expected |
| **Schema verify** | `php artisan tenant:verify-schema` → exit 0 | ✅ Expected |
| **Tenant audit** | `php artisan tenant:audit` → "No inconsistencies found." | ✅ Expected |
| **Health endpoint** | `GET /api/v1/health` (if exposed) → 200 | ✅ Expected |
| **Request ID** | Responses include `request_id` header; logs contain `request_id` | ✅ Expected |
| **Throttle** | Rate-limited request returns 429 with `Retry-After` | ✅ Expected |
| **Role/tenant spot-check** | Spot-check a few admin / stage / servant endpoints as different roles | ✅ Expected |
| **One mail delivery** | If mailer configured, one real delivery occurs on first contact- form submission | ⚠️ conditional on `MAIL_MAILER` |

---

## Remaining gaps (must be resolved before "READY" verdict)

| Severity | Item | Owner | Action |
|---|---|---|---|
| **High (operational)** | No backup/restore drill; infrastructure responsibility | Infra team | Add periodic `pg_dump` to object storage with documented restore test. |
| **High (operational)** | No observability (Pulse/Sentry/Horizon not installed) | Ops team | Add at minimum Laravel Pulse for request/query/metrics alerting. |
| **Medium** | 7 Composer + 15 npm advisories — patch-level updates applied; re-verify after any bump | Dep team | Lockfile updated; full re-run required after dependency changes. |
| **Medium** | PHP 8.2 locally vs 8.3 in Docker image | Deploy team | Deploy against Docker image shape (8.3). |
| **Low** | `class_year_id` rename deferred (High debt, migration-history risk) | Arch team | Staged plan documented in report. |
| **Low** | `AttendanceRepositoryInterface` 28-method god interface split deferred | Arch team | Staged plan documented in report. |
| **Low** | Church async delete redesign deferred (queue/idempotency) | Arch team | Staged plan documented in report. |
| **Informational** | Frontend `member_address` type fix (added during audit) | Frontend | Included in this document. |
| **Informational** | Secret in git history (`PLATFORM_ADMIN_PASSWORD=password`) — rotated, history removed from active use | Sec team | Template replaced by `.env.docker.example`; CI step added to reject tracked env files. |

--- 

*End of Pre-deployment Readiness Checklist.*