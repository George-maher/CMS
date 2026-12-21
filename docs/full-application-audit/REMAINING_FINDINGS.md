# Remaining Findings

Items that are unfixed, blocked, not reproducible, or require owner/infrastructure action. Items that were fixed and verified are tracked in the domain reports (`BACKEND_AUDIT.md`, `FRONTEND_AUDIT.md`, `DATABASE_AUDIT.md`, `SECURITY_AUDIT.md`, `DEPENDENCY_REMEDIATION.md`, `CI_CD_AND_DOCKER_AUDIT.md`) and are not repeated as open defects here.

## Classification Legend
- **BLOCKED** — requires external infrastructure/credentials/daemon unavailable in this environment.
- **OWNER DECISION** — architectural/change decision outside autonomous remediation scope.
- **DOCUMENTED** — accepted low-risk observation or advisory with evidence.

## Open Items

### NF-01 — Docker daemon unavailable; container runtime unverified (HIGH verification gap) — BLOCKED
- **Component:** Docker / Compose / Nginx / Playwright Docker stack.
- **Evidence:** Docker CLI failed to connect to `npipe:////./pipe/dockerDesktopLinuxEngine`.
- **Impact:** No image build, no `docker compose up`, no container healthcheck/entrypoint execution, no Nginx TLS/runtime test, no Docker-native E2E re-run, no `nginx -t`.
- **Mitigation completed:** Static `docker compose config` for dev + production succeeded; production render verified `DB_SSLMODE=verify-full`, `APP_DEBUG=false`, `DB_USERNAME=church_app`, CA path `/var/www/pg-tls/server.crt`, Docker secrets, resource limits. Local non-Docker Playwright smoke passed 7/7.
- **Owner action:** Start Docker Desktop/daemon and run `docker compose build && docker compose up -d`, `docker compose -f docker-compose.production.yml config` runtime checks, `nginx -t`, and full Playwright E2E against the stack.

### NF-02 — Production Supabase connectivity, least-privilege role, TLS CA, encrypted backup/restore unverified (CRITICAL for production) — BLOCKED
- **Component:** Production deployment environment (Supabase PostgreSQL, production secrets, offsite backup).
- **Evidence:** Historical `docs/security/PHASE_12_5_FINDINGS.md` and `docs/security/PHASE_12_5_RELEASE_DECISION.md` recorded NO-GO for production deployment pending these checks; they remain unexecuted this session (no credentials/authorized network access).
- **Impact:** Production readiness cannot be declared for live Supabase deployment; historical NO-GO remains effective until verified.
- **Owner action:** With authorized production access, verify: (1) Supabase reachability/TLS with `DB_SSLMODE=verify-full` and CA at `/var/www/pg-tls/server.crt`; (2) application of least-privilege `church_app` role and revocation of default privileges; (3) encrypted offsite backup creation and full restore drill; (4) secret provisioning (`APP_KEY`, P11_* Docker secrets) and container start-up.

### NF-03 — Auth token persisted in `localStorage` (MEDIUM residual risk) — OWNER DECISION
- **Component:** `frontend/src/api/client.ts:212,233,247`; `frontend/src/contexts/AuthContext.tsx:30,58,63,85,114–137`.
- **Risk:** Readable by JavaScript; XSS could exfiltrate bearer tokens. Mitigations: no HTML injection sinks found, strict CORS, `SecurityHeaders` middleware, HSTS in production Nginx.
- **Options:** Keep as-is (Sanctum bearer SPA pattern) or migrate to HttpOnly secure cookies + CSRF with cross-origin cookie configuration (requires backend + frontend auth flow changes and CORS credentials/cookie policy changes).
- **Status:** documented architecture decision; not changed autonomously.

### NF-04 — `glob` override forces newer major for transitive dependents (LOW monitoring) — DOCUMENTED
- **Component:** `frontend/package.json` `overrides.glob: ^14.0.9` (remediation for GHSA-qxr8-q827-836c).
- **Risk:** Major-version override could alter behavior in dev/build tooling that called glob v13 APIs.
- **Verification:** `npm ci`, typecheck, lint, i18n, build, Vitest (219), Playwright smoke (7) all pass.
- **Status:** monitor on future tooling upgrades; remove override when upstream transitive dependencies natively resolve to a fixed range.

### NF-05 — Vite/Vitest `__dirname` warnings under `configLoader: 'native'` (LOW) — DOCUMENTED
- **Component:** `frontend/vite.config.ts:127`, `frontend/vitest.config.ts:14`.
- **Risk:** Non-blocking warning today; may become an error in a future Vite major.
- **Owner action:** Migrate to `import.meta.dirname` when ready to test native config loader migration.
- **Status:** build/tests pass; deferred.

### NF-06 — Stale Playwright spec and baseURL inconsistency (LOW test maintenance) — DOCUMENTED
- **Component:** `frontend/playwright-tests/04-ags-test.spec.ts`, `frontend/playwright.config.ts`, specs with hardcoded `http://localhost:3000`.
- **Details:**
  - `04-ags-test.spec.ts` uses `input[name="email"]` / `input[name="password"]` selectors; current login markup has no `name` attributes (as `02-login-test.spec.ts` documents) and uses hardcoded test credentials/fixtures.
  - `playwright.config.ts` default `baseURL` is `http://127.0.0.1:5173` while some specs hardcode `http://localhost:3000`; local run required `E2E_BASE_URL=http://localhost:3000` and explicit navigations.
  - `cms_lifecycle.spec.ts` targets the full Docker stack and was not executed.
- **Owner action:** Update selectors to semantic/role-based locators and env-driven fixture credentials; align `baseURL`; run full suite against Docker stack when daemon available.

### NF-07 — Local toolchain / environment drift (LOW) — DOCUMENTED
- Local PHP 8.2.12 vs CI 8.3; local Node 24.14.1 vs CI Node 22; local PostgreSQL 18.4 vs CI service image; local `backend/.env` DB port 5433 vs local PG 5432; `psql`/`nginx` CLI not on PATH.
- **Impact:** None observed; all local checks passed with explicit env overrides. CI remains authoritative for its matrix. Not repository defects.

### NF-08 — Advisory migration rollback lint output (LOW) — DOCUMENTED
- **Component:** `scripts/scan-broken-migration-rollbacks.php` output listing `2025_01_01_000006_add_attendance_qr_token_to_users.php` removing `attendance_qr_token` + unique index in `down()` and similar index asymmetry in legacy migrations.
- **Evidence:** `evidence/migration-rollback-lint.log`. Script exits 0; rollback/re-migrate drill and `MigrationRollbackTest` pass.
- **Owner action:** Optional historical migration `down()` symmetry cleanup (avoid altering already-applied migrations unless required by policy).

### NF-09 — Historical audit/security documents contain superseded statuses (DOCUMENTATION) — DOCUMENTED
- **Details:** Earlier documents (`docs/code-finalization/UNRESOLVED_FINDINGS.md`, `docs/security/PHASE_12_5_FINDINGS.md`, `docs/security/PHASE_12_5_RELEASE_DECISION.md`) record PHPStan/Pint failures (now fixed and verified clean), failing test files (now fixed), and pre-fix CORS state. Their production NO-GO remains valid solely for NF-02 external checks.
- **Status:** left unchanged (historical records); this directory (`docs/full-application-audit/`) provides current evidence and status.

### NF-10 — No load/stress/soak profiling (LOW not executed) — DOCUMENTED
- **Details:** No sustained load, queue throughput, or profiling run was performed; performance review was static plus build/test timings. Not a failure, an unperformed validation.
- **Owner action:** Run staging load test against Docker/Nginx production-like stack when available.

### NF-11 — SQLite test pass not re-executed this session (LOW) — DOCUMENTED
- **Details:** `phpunit.xml` is configured for PostgreSQL (`DB_CONNECTION=pgsql`, `DB_DATABASE=church_management_test`); full suite (1169 tests) was verified against PostgreSQL 18.4. The project rule that tests use SQLite was not additionally re-verified in this session.
- **Owner action:** If CI/SQLite compatibility must be confirmed, run suite with SQLite env override, noting the destructive-test guard requires `:memory:` or a `_test` DB name.

### NF-12 — Local untracked/ignored secret files left untouched (policy compliance) — DOCUMENTED
- **Details:** Root `.env`, `.env.docker`, `backend/.env`, `backend/.env.docker` exist locally and are ignored; not modified, not printed, not committed. No git clean/reset/stash/commit/push was performed. Working tree remains dirty with all pre-existing changes preserved.

## Summary
| Classification | Count |
|---|---|
| BLOCKED | 2 (NF-01 Docker runtime, NF-02 production Supabase/backups) |
| OWNER DECISION | 1 (NF-03 localStorage token; also options in NF-05/NF-06/NF-08) |
| DOCUMENTED / LOW / NOT EXECUTED | 9 |

No open locally reproducible HIGH/CRITICAL code defect remains from this audit's scope.
