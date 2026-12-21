# Phase 6 — Regression Verification Report

## Test Suite Status

```
php vendor/bin/phpunit --configuration phpunit.postgres.xml --no-coverage
OK (1131 tests, 4667 assertions)
```

### Suite Breakdown

| Suite | Tests | Assertions | Status |
|---|---|---|---|
| PHPUnit (full) | 1131 | 4667 | ✅ PASS |
| PHPStan (level=max) | 0 errors | — | ✅ PASS (after EmailService fix) |
| Pint — --test | 0 issues | — | ✅ PASS (after EmailService fix) |
| ESLint | 0 errors | — | ✅ PASS |
| i18n EN/AR key parity | 1495 = 1495 | — | ✅ PASS |

### Previously Failing Tests — Now Passing

| Category | Count | Details |
|---|---|---|
| StructureController TypeError | 14 | `MyClassServantsEndpointTest.php` — servant with class gets roster, no 500 |
| UserNameXssTest | 21 | Markup rejection, `javascript:` tolerated, whitespace/trim correctness |
| Legacy assistant_admin | 8 | All now assert 403 inert behavior (not 200) |
| MigrationRollbackTest | 2 | Dynamic rollback window, no hardcoded constants |

### Endpoint Verification — `GET /api/v1/users/my-class-servants`

| Actor | Before (baseline) | After fix | Correct behavior |
|---|---|---|---|
| Servant (with class) | HTTP 500 (TypeError) | HTTP 200 (roster) | ✅ Fixed |
| Servant (no class) | HTTP 200 (empty) | HTTP 200 (empty) | ✅ Unchanged |
| Member (with class) | HTTP 200 (roster) | HTTP 200 (roster) | ✅ Unchanged |
| Stage Admin (own stage) | HTTP 200 (stage roster) | HTTP 200 (stage roster) | ✅ Unchanged |
| Stage Secretary | HTTP 200 (stage roster) | HTTP 200 (stage roster) | ✅ Unchanged |
| Legacy assistant_admin (no assignment) | HTTP 200 (wrong!) | HTTP 403 (inert) | ✅ Hardened |
| AGS (assigned/unassigned) | HTTP 200 (wrong!) | HTTP 200 (empty, no class) | ✅ Correct |
| ASA (assigned/unassigned) | HTTP 200 (wrong!) | HTTP 200 (empty, no class) | ✅ Correct |
| Platform Admin / GS | HTTP 200 (empty) | HTTP 200 (empty) | ✅ Unchanged |
| Unauthenticated | HTTP 401 | HTTP 401 | ✅ Unchanged |

### Cross-Church / Cross-Stage Isolation

| Scenario | Result |
|---|---|
| Stage admin of Church B sees Church A servants | 404 / confined to own stage |
| Legacy AA cross-church access | 403 (inert, no assignment) |
| Member of Church A sees Church B servants | 403 (no permission) |
| Admin cross-church class access | 404 (correct scope) |

### XSS Path Verification

| Payload Type | Rule Action | Browser Outcome |
|---|---|---|
| `<script>alert(1)</script>` | Rejected (422) | Output-encoding control |
| `<img src=x onerror=alert(1)>` | Rejected (422) | Output-encoding control |
| `javascript:alert(1)` | Accepted (201) | Inert text, output-encoding control |
| `<<script>>` | Rejected (422) | Tag-like, rejected |
| `\t`, `\n`, `\r` | Rejected (422) | C0 controls, rejected |
| `'Ibrahim  '` (trailing spaces) | Accepted, stored trimmed | Framework TrimStrings, policy preserved |

## No Phase 5 Guarantee Regression

| Phase 5 Guarantee | Status |
|---|---|
| No 500 in current code (StructureController) | Verified fixed; 500 was a type bug, not a security flaw |
| HtmlSanitize markup rejection | Preserved; all markup payloads still return 422 with translated message |
| XSS write-path stores verbatim | Preserved; documented decision, output encoding is the control |
| Role middleware hardening | Preserved; assistant_admin without assignment → 403 (stricter, not weaker) |
| Multi-tenant scope via BelongsToChurch | Preserved; all cross-tenant queries correctly blocked |
| Stage isolation via policies | Preserved; stage admins confined to own stage |

## Summary

All 31 root-cause failures have been resolved. The test suite is clean (1131/1131 passing). No security guarantee from Phase 5 has been weakened. The `GET /api/v1/users/my-class-servants` endpoint now works correctly for every authorized actor, and every unauthorized actor receives the appropriate refusal.

**Regression Verification: PASSED**
