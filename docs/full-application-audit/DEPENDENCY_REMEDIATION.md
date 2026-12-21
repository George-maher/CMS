# Dependency Remediation

No lockfile was edited manually. No `--force` remediation was run. Advisories were not suppressed/ignored. All changes were made through Composer and npm, and every post-change audit was re-run and saved.

## 1. Backend (Composer)

### Action
```
composer update --with-dependencies
composer validate --strict
composer audit --locked
composer audit --locked --no-dev
```
Evidence: `evidence/composer-update.log`, `evidence/composer-validate.log`, `evidence/composer-audit-locked.log`, `evidence/composer-audit-locked-nodev.log`.

### Result
- Lock operations: **1 install, 61 updates, 0 removals**.
- Key upgrades: `laravel/framework v12.69.3 → v12.77.0`, `symfony/http-foundation v7.4.23 → v7.4.27`, plus `doctrine/inflector`, `doctrine/lexer`, `dragonmantank/cron-expression`, and other transitive updates.
- Lockfile inventory: **80 runtime packages + 38 dev packages** (HEAD baseline: 79 + 38).
- `composer validate --strict`: exit 0 — `./composer.json is valid`.
- `composer audit --locked`: exit 0 — `No security vulnerability advisories found.`
- `composer audit --locked --no-dev`: exit 0 — `No security vulnerability advisories found.`

### Verification Impact
PHPStan level max, Pint, full PostgreSQL PHPUnit (1169 passed), and Security suite (407 passed) all pass after the upgrade.

## 2. Frontend (npm)

### Actions
1. Established pre-remediation audit state; ran `npm audit fix` (non-force). Evidence: `evidence/npm-audit-fix.log`, `evidence/npm-audit-after-fix.json`.
2. Remaining advisories resolved by:
   - bumping direct dependency `i18next` to `^26.3.4` (resolved via package install, not lockfile editing);
   - adding a package override `glob: ^14.0.9` in `frontend/package.json` to replace the vulnerable transitive range;
   - moving `@playwright/test` from `dependencies` to `devDependencies` (lockfile updated by `npm install`).
3. Clean install verification: `npm ci --legacy-peer-deps` (557 packages, 0 vulnerabilities). Evidence: `evidence/frontend-npm-ci.log`.
4. Post-remediation audits:
   - `npm audit --json` → exit 0, metadata `vulnerabilities.total: 0` (prod 390, dev 243, total 633 dependencies). Evidence: `evidence/npm-audit-after-remediation.json`.
   - `npm audit --omit=dev --json` → exit 0, `vulnerabilities.total: 0`, prod dependencies 390. Evidence: `evidence/npm-audit-prod-after-remediation.json`.
5. Lockfile inventory: **634 entries** (HEAD baseline: 630).

> Note: The intermediate audit JSON (`npm-audit-after-fix.json`) is retained as evidence of the residual `glob` moderate advisory (GHSA-qxr8-q827-836c) before the override was applied; the final audits show zero vulnerabilities.

### Frontend Verification After Remediation
- `npm run typecheck` → exit 0 (`evidence/frontend-typecheck.log`)
- `npm run lint` → exit 0 (`evidence/frontend-lint.log`)
- `npm run check:i18n` → exit 0, 1495 EN / 1495 AR keys (`evidence/frontend-i18n.log`)
- `npm run build` → exit 0, PWA precache 140 entries (`evidence/frontend-build.log`)
- `npx vitest run` → exit 0, 26 files / 219 tests (`evidence/frontend-vitest.log`)
- Local Playwright smoke → 7 passed (`evidence/playwright-local-e2e.log`)

## 3. Remediation Summary Table

| Ecosystem | Pre-state | Action | Post-state |
|---|---|---|---|
| Composer | Advisories present in locked tree (prior session); Laravel 12.69.3 | `composer update --with-dependencies` (install 1, update 61) | **0 advisories** (all + `--no-dev`); Laravel 12.77.0 |
| npm | Advisories present; intermediate `glob` moderate after `audit fix` | `npm audit fix`; `i18next ^26.3.4`; `overrides.glob ^14.0.9`; Playwright → devDependencies; `npm install` / `npm ci` | **0 vulnerabilities** (all + `--omit=dev`) |

## 4. Risks / Notes
- `glob` override forces a newer major version (`^14.0.9`) for transitive dependents; all frontend checks (lint, typecheck, i18n, build, Vitest, Playwright) pass, demonstrating compatibility in the exercised paths.
- `@playwright/test` version 1.66.0 now resolves as a dev dependency; runtime bundle unaffected.
- CI runs `npm audit --audit-level=high` (`.github/workflows/ci.yml:210`); current state has zero vulnerabilities, so the gate is satisfied.
- Windows local Node is v24.14.1 while CI targets Node 22; npm lockfile is compatible and `npm ci` passes locally.
