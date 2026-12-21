# Playwright E2E Report

## 1. Execution Summary

| Run | Environment | Result | Evidence |
|---|---|---|---|
| Local smoke E2E (this session) | `php artisan serve` (127.0.0.1:8000) + Vite dev server (localhost:3000), PostgreSQL `church_management_test`, seeded via `E2eFixtureSeeder` | **7 passed (31.9s)**, exit 0 | `evidence/playwright-local-e2e.log`, `evidence/playwright-local-last-run.json` |
| Docker-native lifecycle E2E (historical) | Docker Compose stack, Dec 17 2026 | Passed in that environment (prior evidence) | `docs/audit/evidence/docker-playwright-lifecycle-20261217-114217/`, `docs/audit/FINAL_LIFECYCLE_GO_NO_GO.md` |
| Docker stack E2E (this session) | Docker daemon unavailable | **NOT RE-EXECUTED** (BLOCKED) | Docker CLI named-pipe connection failure |

## 2. Local Smoke Run Details

### Environment preparation
- PostgreSQL test DB `church_management_test` migrated fresh (`php artisan migrate:fresh --force`, exit 0).
- Seeded deterministic tenant with `php artisan db:seed --class=E2eFixtureSeeder --force` using an ephemeral random `E2E_FIXTURE_PASSWORD` generated in-memory (not committed/persisted). `SEED_EXIT=0`.
- Backend served at `http://127.0.0.1:8000` with `APP_KEY` (test key from `phpunit.xml`), PostgreSQL test DB env, `CORS_ALLOWED_ORIGINS=http://localhost:3000,http://127.0.0.1:3000`, `APP_ENV=testing`.
- Frontend served via Vite dev server with `VITE_API_PROXY` default pointing at local Laravel.
- Readiness probes: `GET /up` 200, `GET http://localhost:3000/login` 200; API probe `GET /api/v1/auth/me` → 401 (auth required), frontend probe 200.

### Specs executed
```
npx playwright test playwright-tests/02-login-test.spec.ts \
  playwright-tests/03-explore-ui.spec.ts \
  playwright-tests/05-my-class-servants.spec.ts --reporter=list
```

### Results (7 passed)
1. `02-login-test.spec.ts:5` — Login page: app loads and shows auth form (2.0s)
2. `02-login-test.spec.ts:17` — Login page: Sign In entry point from landing (2.2s)
3. `03-explore-ui.spec.ts:3` — Explore UI: Church Admin role (4.3s)
4. `03-explore-ui.spec.ts:48` — Explore UI: after Sign In (4.2s)
5. `05-my-class-servants.spec.ts:55` — Member dashboard loads class roster instead of HTTP 500 (9.0s)
6. `05-my-class-servants.spec.ts:104` — Unauthenticated visitor redirected away from member dashboard (2.8s)
7. `05-my-class-servants.spec.ts:123` — Member cannot open church-admin area (4.2s)

Final: `7 passed (31.9s)`. `.last-run.json`: `{"status":"passed","failedTests":[]}`.

### Browser availability
Installed Playwright browsers confirmed in `%LOCALAPPDATA%\ms-playwright`:
`chromium-1259`, `chromium_headless_shell-1259`, `firefox-1586`, `webkit-2405`, `ffmpeg-1013`, `winldd-1007`.

### Notes on first attempt
- First attempt failed before browser launch because the backend process lacked `APP_KEY` (`MissingAppKeyException`); corrected by supplying the test `APP_KEY` and re-running. Captured log overwritten by successful run; failure cause is documented here.

## 3. Other Spec Files Not Executed in Local Run

| Spec | Reason |
|---|---|
| `playwright-tests/04-ags-test.spec.ts` | Contains hardcoded fixtures/URLs (`http://localhost:3000`, fixed test credentials) tied to a legacy seeded dataset; not executed. Note: it uses `input[name="email"]` selectors while current login form inputs have no `name` attributes (as documented in `02-login-test.spec.ts`), so it is stale and likely requires updating before reuse. |
| `playwright-tests/cms_lifecycle.spec.ts` | Full Docker-oriented lifecycle spec requiring the full stack; Docker daemon unavailable. |
| `playwright-tests/05-my-class-servants.spec.ts` third group (church-admin area) | Executed as part of run (test 7). |

**Recommendation:** update `04-ags-test.spec.ts` selectors/credentials to match current form semantics and E2E fixture env vars, or exclude it explicitly; tracked in `REMAINING_FINDINGS.md`.

## 4. Limitations
- No Docker Compose / Nginx / production-build E2E run this session (Docker daemon unavailable).
- Local run used Vite dev server + `php artisan serve`, not the production Nginx reverse proxy/TLS path.
- Playwright config defaults `baseURL` to `http://127.0.0.1:5173` while spec files use `http://localhost:3000`; local run set `E2E_BASE_URL=http://localhost:3000` and specs still use explicit `http://localhost:3000` for some navigations. This baseline inconsistency should be consolidated (tracked in `REMAINING_FINDINGS.md`).

## E2E Verdict
Browser-level smoke verification succeeded locally (7/7) against real Laravel + PostgreSQL + React. Full Docker-stack E2E remains unexecuted in this session due to infrastructure limitation; historical Dec 17 Docker evidence is noted but not treated as a substitute for re-validation.
