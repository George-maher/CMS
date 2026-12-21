# Initial System Assessment

**Audit date:** 2026-12-21
**Workspace:** `D:\xampp\htdocs\CHproject`
**Repository state:** Existing dirty working tree from prior missions; no commit, push, reset, clean, stash, or production-data operation was performed during this audit.
**Evidence directory:** `docs/full-application-audit/evidence/`

## 1. System Under Audit

The project is a multi-tenant Church Management System (CMS) composed of:

| Component | Technology | Location |
|---|---|---|
| Backend API | Laravel 12 / PHP 8.2+ | `backend/` |
| Database | PostgreSQL (SQLite supported for tests) | `backend/database/migrations/` |
| Frontend SPA | React 19 + TypeScript + Vite + TailwindCSS | `frontend/` |
| PWA | vite-plugin-pwa service worker | `frontend/` |
| Reverse proxy | Nginx (dev and production configs) | `docker/nginx/`, `frontend/nginx.conf` |
| Containerisation | Docker / Docker Compose | `docker-compose.yml`, `docker-compose.production.yml`, `backend/Dockerfile` |
| CI/CD | GitHub Actions | `.github/workflows/ci.yml` |
| E2E | Playwright | `frontend/playwright-tests/` |

## 2. Baseline Codebase Inventory (verified on disk)

| Metric | Count |
|---|---|
| PHP application files under `backend/app` | 345 |
| Migrations | 120 |
| Models | 33 |
| API controllers | 33 |
| Services | 43 |
| Authorization policies | 12 |
| API route declarations in `backend/routes/api.php` | 227 |
| PHPUnit test files (`*Test.php` under `backend/tests`) | 101 |
| Frontend source files (`*.ts`, `*.tsx` under `frontend/src`) | 192 |
| Composer locked packages | 80 runtime + 38 dev (HEAD: 79 + 38) |
| npm lockfile entries | 634 (HEAD: 630) |

## 3. Baseline Risk Areas Identified

1. **CORS preflight handling** — `CorsPreflightMiddleware` and origin allow-list logic had to be verified for prefix/lookalike matching, port/scheme confusion, and preflight auth bypass.
2. **Environment files / secret exposure** — ignored local `.env`, `.env.docker`, `backend/.env`, `backend/.env.docker` files exist in the workspace. Tracked-file check showed **0 tracked env files** (`git ls-files -- '.env' '.env.docker' 'backend/.env' 'backend/.env.docker'` is empty). A secret pattern scan over tracked files returned **0 hits**.
3. **Dependency vulnerabilities** — Composer and npm lockfiles were remediated (see `DEPENDENCY_REMEDIATION.md`); both ecosystems now report **0 advisories**.
4. **Backend static analysis & tests** — PHPStan level max and Pint were failing in historical records (`docs/security/PHASE_12_5_FINDINGS.md`); both now pass. Full PHPUnit suite had 10 failures in 3 test files at the start of this session; all repaired and the full suite now passes (1169 tests).
5. **CI consistency** — `ci.yml` provisioned PostgreSQL database `church_test` while `phpunit.xml` forced `church_management_test`; corrected. Workflow token permissions were missing; corrected to `contents: read`.
6. **Production readiness (historical)** — `docs/security/PHASE_12_5_RELEASE_DECISION.md` recorded NO-GO for Supabase production deployment due to blocked remote connectivity, backup/restore and least-privilege role verification. Those external checks remain **BLOCKED** in this environment (no credentials/access), and are carried forward as documented limitations.
7. **Runtime infrastructure** — Docker daemon is not running in this session (`npipe:////./pipe/dockerDesktopLinuxEngine` unavailable). Container builds, Compose runtime and TLS entrypoint validation are **NOT VERIFIED** here; static Compose configuration validation was completed instead.

## 4. Verification Environment

| Tool | Version / State |
|---|---|
| PHP | 8.2.12 (CI targets 8.3) |
| Node.js | 24.14.1 (CI targets 22) |
| PostgreSQL | 18.4 local, `church_management_test` test DB at `127.0.0.1:5432` |
| Docker daemon | Unavailable (named pipe connection failed) |
| Playwright browsers | Installed (`%LOCALAPPDATA%\ms-playwright`, chromium/firefox/webkit) |
| Nginx binary | Not on PATH (configs reviewed statically) |
| Supabase production access | Not available (BLOCKED) |

## 5. Remediation Summary (this session)

- Upgraded Composer dependencies (`composer update --with-dependencies`): 61 updates + 1 install; audit clean for full and `--no-dev`.
- Remediated npm dependencies: `npm audit fix`, added `i18next@^26.3.4`, pinned `glob@^14.0.9` via overrides; audit clean for all and production-only; `@playwright/test` moved to `devDependencies`.
- Fixed CORS origin validation to exact matching (`in_array(..., true)`) with 26 new regression tests.
- Fixed PHPStan level-max errors in `AuthService`, `SystemMail`, `ApprovalRequestMail`, `SupabaseStorageService`.
- Repaired broken tests (`LoginTimingParityTest`, `AdminUserSeederTest`, `CorsOriginValidationTest`) and aligned `phpunit.xml` / `ci.yml` database naming.
- Hardened `ci.yml`: least-privilege `permissions: contents: read`, tracked-env-file guard, matching PostgreSQL test DB name.
- Verified full backend suite against PostgreSQL: **1169 passed / 4787 assertions**; Security suite: **407 passed / 1606 assertions**.
- Verified frontend: `npm ci` clean, typecheck, lint, i18n parity (1495/1495 keys), Vitest **219 passed / 26 files**, production build.
- Executed local Playwright smoke E2E against `php artisan serve` + Vite: **7 passed**.

## 6. Assessment Conclusion

All remediation that can be performed and verified inside this environment is complete. Remaining items are external/runtime limitations (Docker daemon, remote Supabase production verification, backup/restore drills) rather than unresolved local code defects. See `FINAL_APPLICATION_READINESS_REPORT.md` for the final classification.
