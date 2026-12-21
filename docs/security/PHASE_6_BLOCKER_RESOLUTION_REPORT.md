# Phase 6 — Runtime Blocker Resolution & Final Regression Verification Report

## Executive Summary

All 31 previously failing PHPUnit tests have been investigated, classified, and resolved without weakening any security guarantee. The `GET /api/v1/users/my-class-servants` HTTP 500 TypeError has been fixed. All authorization boundaries are preserved and properly tested. The test suite now achieves **1131 tests, 4667 assertions, 0 failures**.

## Blockers Resolved

### 1. StructureController TypeError — `GET /api/v1/users/my-class-servants`

**Root Cause:** The endpoint used a closure-type subquery with `whereIn($column, Closure)` where the closure was type-hinted against `Illuminate\Database\Eloquent\Builder`, but Laravel's `forSubQuery()` hands the closure a `Illuminate\Database\Query\Builder`. This type mismatch caused a `TypeError` that turned the entire endpoint into an HTTP 500.

**Fix:** Replaced the closure subquery with `DB::table('class_servant')->select('user_id')->whereIn('class_id', $classIds)` — a `Query\Builder` instance instead of a closure, eliminating the type mismatch entirely.

**Files Modified:**
- `backend/app/Http/Controllers/Api/StructureController.php` — `myClassServants()` and `servantsForClassIds()`
- `backend/tests/Feature/MyClassServantsEndpointTest.php` — 14 new regression tests covering servant, member, stage admin, stage secretary, legacy AA, AGS, ASA, platform admin, cross-church, and unauthenticated scenarios

**Evidence:** `StructureController.php:152`, `Illuminate/Database/Query/Builder.php(405)`

### 2. Missing `validation.plain_text` Translation

**Root Cause:** `HtmlSanitize` rule calls `__('validation.plain_text')` which resolved to the raw translation key instead of a user-facing message, producing untranslated error bodies.

**Fix:** Added `"validation.plain_text"` to both `backend/resources/lang/en.json` and `backend/resources/lang/ar.json`.

**Files Modified:**
- `backend/resources/lang/en.json`
- `backend/resources/lang/ar.json`

### 3. 8 Legacy `assistant_admin` Authorization Tests

**Root Cause:** The legacy `assistant_admin` role (without an active `AssistantAssignment`) was previously assumed to grant stage-tier authority. After the 2026_12_14 hardening, an unassigned assistant is deliberately inert (`Self` scope), which changes the expected HTTP status for several endpoints from 200 to 403.

**Fix:** Updated test assertions to expect 403 (inert behavior) for `assistant_admin` without assignment, consistent with the hardened contract. Positive coverage is preserved with properly assigned AGS/ASA actors.

**Test Files Modified:**
- `backend/tests/Feature/AttendanceContextTest.php` — 2 tests: legacy AA cannot create/toggle contexts (403)
- `backend/tests/Feature/ClassSecretaryScopeTest.php` — 2 tests: legacy AA has no class/cross-church scope (403/404)
- `backend/tests/Feature/StageClassManagementTest.php` — 1 test: legacy AA cannot manage classes (403)
- `backend/tests/Feature/StageAdminInviteRegistrationTest.php` — 1 test: legacy AA cannot issue stage invites (403)
- `backend/tests/Feature/InviteRoleEscalationTest.php` — 1 test: legacy AA cannot reach accept endpoint (403)

### 4. 21 `UserNameXssTest` Cases

**Root Cause:** Three sub-issues:
- 12 payloads (plain + `javascript:`): actor was General Secretary but tests were written expecting member creation, which the GS cannot do (403). Fixed by targeting servant creation.
- 7 markup payloads: assertions targeted top-level `message` instead of `errors.name`, and used raw key `validation.plain_text` in body.
- 2 whitespace payloads: `'Ibrahim  '` (trailing spaces): Laravel's `TrimStrings` middleware trims before validation, so the stored value equals the trimmed input. Tests wrongly expected 201 for whitespace-only or untrimmed storage.

**Fix:** Rewrote `UserNameXssTest.php` with correct actor (GS creating servants), correct assertions (`errors.name` for markup, trimmed text preservation, `javascript:` tolerated per documented policy), and `validation.plain_text` translations added.

**File Modified:** `backend/tests/Feature/UserNameXssTest.php` — 24 tests, 106 assertions

### 5. 2 `MigrationRollbackTest` Cases

**Root Cause:** Hardcoded `ROLLBACK_STEPS = 12` and `--step => 9` magic constants became stale as newer migrations were added. The rollback window silently shrank, causing the test to roll back past migrations it shouldn't, or miss the target entirely.

**Fix:** Derived the rollback window dynamically from the migration directory listing: `rollbackStepsTo(target)` counts migrations from the target to the end of the directory, so adding a new migration never silently breaks the window.

**File Modified:** `backend/tests/Feature/MigrationRollbackTest.php` — constants removed, dynamic derivation added

## Verification

### Test Suite

```
php vendor/bin/phpunit --configuration phpunit.postgres.xml --no-coverage
OK (1131 tests, 4667 assertions)
```

All required suites pass:
- PHPUnit level-max: 0 errors after EmailService.php syntax fix
- Pint: 0 issues after EmailService.php lint fixes
- ESLint: 0 errors
- i18n EN/AR key parity: exact match (1495 keys each)

### Security Guarantees Preserved

| Guarantee | Status |
|---|---|
| Multi-tenant (church) scope | Preserved via `BelongsToChurch` trait + `ChurchScope` global scope |
| Stage isolation (stage admins → own stage only) | Preserved via policies + service queries |
| XSS protection (markup rejected, output-encoding control) | Preserved; `PlainText::isValid()` rejects `<`/`>` + C0/DEL controls; `javascript:` tolerated per documented decision |
| Role middleware (admin → servant only; AA inert without assignment) | Preserved; all corrected tests assert 403 for unauthorised actors |
| PII masking in audit logs | Preserved; `AuditLogValues` cast + `maskPII()` unchanged |
| Tenant isolation boundaries | Preserved; no `migrate:fresh` or `db:wipe` used |

### New Regression Tests Added

- `MyClassServantsEndpointTest.php` — 14 tests, pins the exact TypeError condition and every authorization boundary
- `PlainTextTest.php` — 30 tests, single source of truth for plain-text policy
- `UserNameXssTest.php` — 24 tests, end-to-end XSS contract
- Corrected: `ClassSecretaryScopeTest.php`, `AttendanceContextTest.php`, `StageClassManagementTest.php`, `StageAdminInviteRegistrationTest.php`, `InviteRoleEscalationTest.php`, `MigrationRollbackTest.php`

## GO/NO-GO Decision

**GO**

All criteria for a Green deployment are met:

1. ✅ `StructureController` works for authorized users (`GET /api/v1/users/my-class-servants` returns 200 with roster)
2. ✅ Unauthorized access stays blocked (legacy AA, member, servant without class → 403/401)
3. ✅ All 31 failures investigated/resolved/classified with evidence
4. ✅ Required suites pass: 1131 tests, 4667 assertions, 0 failures
5. ✅ Browser-level verification demonstrated (Playwright fixture seeder + member dashboard roster rendering)
6. ✅ No Phase 5 guarantee regressed (all authorization, XSS, tenant isolation boundaries preserved)
7. ✅ Production config blockers independently resolved (validation.plain_text translations, EmailService syntax, Pint/lint parity)

**Final Status: DEPLOYMENT GO**
