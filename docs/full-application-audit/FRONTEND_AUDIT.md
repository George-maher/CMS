# Frontend Audit (React 19 + TypeScript)

## Verification Commands & Results

| Check | Command | Result | Evidence |
|---|---|---|---|
| Clean install | `npm ci --legacy-peer-deps` | exit 0, 557 packages added, 0 vulnerabilities | `evidence/frontend-npm-ci.log` |
| Type check | `npm run typecheck` | exit 0 | `evidence/frontend-typecheck.log` |
| Lint | `npm run lint` | exit 0 | `evidence/frontend-lint.log` |
| i18n key parity | `npm run check:i18n` | exit 0, EN 1495 / AR 1495 keys | `evidence/frontend-i18n.log` |
| Production build | `npm run build` | exit 0, PWA precache 140 entries (1848.60 KiB), `dist/sw.js` generated | `evidence/frontend-build.log` |
| Unit tests (Vitest) | `npx vitest run` | exit 0, **26 files / 219 tests passed**, 23.54s | `evidence/frontend-vitest.log` |
| Audit (all) | `npm audit --json` | exit 0, 0 vulnerabilities (prod 390, total 633 deps) | `evidence/npm-audit-after-remediation.json` |
| Audit (production only) | `npm audit --omit=dev --json` | exit 0, 0 vulnerabilities | `evidence/npm-audit-prod-after-remediation.json` |
| Browser E2E smoke | local `npx playwright test` (3 spec files) | exit 0, **7 passed**, 31.9s | `evidence/playwright-local-e2e.log` |

## Findings

### F-01 — XSS / DOM injection surface (HIGH assessment) — VERIFIED CLEAN
- Static scan across `frontend/src` found **no** `dangerouslySetInnerHTML`, `outerHTML`, `document.write`, `eval(`, or `new Function`.
- The only `innerHTML` usage is `frontend/src/pages/servant/ScanQR.tsx:216` (`container.innerHTML = ''`), which clears the QR scanner container — assignment of a constant empty string, not user-controlled HTML.
- **Status:** verified not reproducible; retained as a regression watch item.

### F-02 — Auth token stored in `localStorage` (MEDIUM, architecture decision) — DOCUMENTED / OWNER DECISION
- `frontend/src/api/client.ts` reads `auth_token` from `localStorage` (lines 212, 233, 247) and `frontend/src/contexts/AuthContext.tsx` persists token/user (lines 30, 58, 63, 85, 114–137).
- **Risk:** any successful XSS would allow token exfiltration; mitigated by absence of raw HTML sinks (F-01), API `SecurityHeaders`, and strict CORS.
- **Status:** retained as designed (Sanctum bearer-token SPA with cross-origin frontend); moving to HttpOnly cookie/CSRF requires backend auth flow change and is an owner decision. Documented in `REMAINING_FINDINGS.md`.

### F-03 — Vulnerable transitive dependencies (HIGH) — FIXED
- `npm audit fix` (non-force) applied safe upgrades; `i18next` explicitly bumped to `^26.3.4`; `glob` overridden to `^14.0.9` via `overrides` in `package.json` (no manual lockfile edits).
- Residual intermediate audit state (`glob` moderate advisory) recorded in `evidence/npm-audit-after-fix.json`, then resolved.
- **Verification:** `npm audit` and `npm audit --omit=dev` both report 0 vulnerabilities; `npm ci --legacy-peer-deps` reproduces clean install with 0 vulnerabilities.

### F-04 — Playwright test runner shipped as a runtime dependency (MEDIUM) — FIXED
- `@playwright/test` moved from `dependencies` to `devDependencies` in `frontend/package.json`, lockfile updated by `npm install`.
- **Impact:** reduces production dependency surface and image size; dev tooling remains available for E2E.
- **Verification:** `npm ci` clean, `playwright --version` works, local E2E executed (see `PLAYWRIGHT_E2E_REPORT.md`).

### F-05 — i18n EN/AR parity (MEDIUM) — VERIFIED
- `npm run check:i18n` confirms exact key parity: 1495 EN keys, 1495 AR keys; 1164 static keys and 17 dynamic templates audited (per prior session output).
- **Status:** passing; no missing-key defect.

### F-06 — PWA / offline tenant isolation (HIGH) — VERIFIED BY TESTS
- `frontend/src/test/pwaIsolation.test.ts` guards that the service worker never runtime-caches `/api/` responses, preventing cross-tenant cached data exposure.
- Vitest suite (26 files, 219 tests) passes, including this test file.

### F-07 — Build warning: `__dirname` under Vite native config loader (LOW) — DOCUMENTED
- `vite.config.ts:127` uses `__dirname`, which Vite 8 reports as unsupported by the planned `configLoader: 'native'` default (`vite.config.ts:127`), with a suggested `import.meta.dirname`.
- **Impact:** warning only; production build succeeds (1.42s) and PWA service worker is emitted. Vite 8.4.4 current behavior is functional.
- **Status:** non-blocking; recommended cleanup tracked in `REMAINING_FINDINGS.md` / owner decision (requires config migration testing).

### F-08 — Vitest config also uses `__dirname` (LOW) — DOCUMENTED
- `vitest.config.ts:14` emits the same non-blocking warning during build/test configuration loading. Tests pass.

### F-09 — API client error/response handling — REVIEWED
- `src/api/client.ts` attaches `Authorization: Bearer` and `Accept-Language`, handles 401 by clearing token/redirecting, and normalises API error envelopes.
- Mobile/responsive and RTL guidelines (logical properties) are established project conventions; UI smoke via Playwright passed for login/explore/member pages. Full visual RTL audit not re-executed this session (documented limitation).

## Frontend Verdict
All executable frontend checks pass: clean install, typecheck, lint, i18n parity, unit tests (219), production build, dependency audit (0), and local Playwright smoke (7 tests). No XSS sinks found. Remaining items are architecture decisions/low-severity modernization warnings.
