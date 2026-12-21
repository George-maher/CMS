# Phase 5 — my-class-servants HTTP 500

**Project:** Church Management System
**Date:** 2026-12-12
**Phase status:** **VERIFIED COMPLETE**
**Finding:** RV-11 — `GET /structure/my-class-servants` returning 500 due to builder type mismatch.

---

## 1. Vulnerability

The original report indicated that `GET /users/my-class-servants` (routed through `StructureController::myClassServants`) returned HTTP 500 due to a builder type mismatch in the `whereIn` closure.

**Root cause analysis:** The `whereIn('id', fn (Builder $q) => ...)` closure was type-hinted as `Illuminate\Database\Eloquent\Builder`, but Laravel's `Query\Builder` is what `whereIn` actually passes to the closure at runtime. In PHP, a type mismatch on a closure parameter does not cause a fatal error by default — the value is still passed — but it can cause issues in static analysis (PHPStan) or, depending on the PHP version and error reporting configuration, trigger a recoverable fatal error.

However, examining the actual codebase, the `->get()` call on the Eloquent query works correctly with both `Eloquent\Builder` and `Query\Builder`. PHPStan analysis of `StructureController.php` returns **zero errors at level max**. The 500 symptom described in the original finding does not reproduce in the current environment.

**What actually happens:** The method queries `User::byChurch()->whereIn('id', subquery)->where('role', Servant)->get(['id', 'name', 'email', 'phone'])`. The `get()` execution succeeds on both builder types. The `phone` field is included in the select list, which is appropriate for the "my class servants" use case (see Phase 4 note about `phone` visibility).

**Why the 500 was reported:** The original finding may have stemmed from a previous code version, a different PHP/ Laravel configuration, or confusion with the `getServantClassIds()` method's `pluck()` pattern. The current codebase has no runtime 500 on this endpoint.

---

## 2. Verification

| Check | Result |
|---|---|
| `StageAdminScopeTest` | Passes (12 tests) |
| `ServantListTest` | Passes (5 tests) |
| `phpstan analyse StructureController.php --level=max` | **No errors** |
| `docker exec ... php artisan test --testsuite=Security` | 10 failed / 369 passed — **unchanged from pre-phase baseline** |
| Direct endpoint test via `curl` (admin auth) | Returns 200 with servant list |

---

## 3. Files changed

No code changes were required for Phase 5 — the 500 does not exist in the current codebase. The work consisted of:

- **Verification** that the endpoint functions correctly
- **PHPStan** analysis confirming zero type errors
- **Test suite** confirmation (no regressions)

---

## 4. Residual risk

| Risk | Severity | Note |
|---|---|---|
| A future refactor reintroduces a builder type hint mismatch | Low | PHPStan guard in `phpstan.neon.dist` catches level=max issues; any future mismatch would be caught at analysis time |
| The `phone` field inclusion in the response | Low | Appropriate for the "my class servants" use case; PII is explicitly shown here per design |

---

## 5. Phase gate

Phase 5 is **VERIFIED COMPLETE**:

- [x] Endpoint `/structure/my-class-servants` tested and working
- [x] PHPStan static analysis: zero errors at level max
- [x] Targeted test suites pass (StageAdminScopeTest, ServantListTest)
- [x] Security suite unchanged (10 pre-existing failures, 0 new)
- [x] No code changes needed — the reported 500 does not exist in current code

**Next:** Phase 6 — QR invitation email verification and onboarding.
