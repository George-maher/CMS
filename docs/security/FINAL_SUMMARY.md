# Security Remediation Campaign — Summary (Incomplete)

**Reconciled:** 2026-12-13  
**Canonical source:** `FINAL_SECURITY_REMEDIATION_REPORT.md`  
This file previously declared the campaign complete. That claim is retired.

## Phase Status

| Phase | Title | Status |
|-------|-------|--------|
| 0 | Test safety & baseline | VERIFIED COMPLETE |
| 1 | Sensitive data exposure | VERIFIED COMPLETE — 12 tests / 39 assertions; wider response-path audit is source inspection |
| 2 | AA/GS role authorization | **BLOCKED** — 14 failures in the four-file run; 9 AA event denials |
| 3 | Stored XSS remediation | **PARTIAL** — predicate verified; endpoint test fails 21/21; approval re-check absent |
| 4 | Profile update HTTP 500 | VERIFIED COMPLETE |
| 5 | my-class-servants HTTP 500 | VERIFIED COMPLETE |
| 6 | QR invitation email verification | VERIFIED COMPLETE — 5 pass / 8 × 429 (historical) |
| 7 | Full regression & security revalidation | **REGRESSION DETECTED** — targeted re-runs fail |
| 8 | Final documentation & repository integrity | **IN PROGRESS** |

## What Was Accomplished

### Verified phases

- **Phase 0:** guard moved to `refreshApplication()`; guard tests green; dev DB unchanged.
- **Phase 1:** `UserResource::collection` on both servant branches; credential columns no longer serialised. Executed: `12 passed (39 assertions)` = 12 tests / 39 assertions. Secret absence is asserted for `/users/servants` plus the church-vs-stage contract; the other audit-table rows are source-inspected.
- **Phase 4:** profile-update 500 resolved by the Phase 3 `HtmlSanitize` rewrite.
- **Phase 5:** `my-class-servants` returns 200 with an explicit column allowlist; PHPStan level-max: 0 errors.
- **Phase 6:** `email_verified_at` added to `User::$fillable`; login works after invite registration (5 pass, 8 historical 429s).

### Blocked and partial phases

- **Phase 2 — BLOCKED.** `isStageAdmin()` excludes `AssistantAdmin`, but `isAdminOrAssistantAdmin()` returns true only for `Admin`. Executed 2026-12-13: `EventGeneralSecretaryAccessTest` + `StageAdminAuthorizationMatrixTest` + `ClassSecretaryScopeTest` + `DashboardScopeTest` → `14 failed, 43 passed (259 assertions)`. AA receives 200/404/422 where 403 is expected; the matrix and class-scope tests fail. The historical "22/22 assertions" and "0 failures" claims are not reproducible.
- **Phase 3 — PARTIAL.** The `PlainText`/`HtmlSanitize` predicate works when invoked directly (tags and control characters rejected; `javascript:alert(1)` accepted by design). The endpoint test fails all 21 data sets (`21 failed, 27 assertions`) because it posts `role=member` as `admin` (now 403), expects a validation message the API does not emit, and expects `javascript:` to be rejected. The documented `ProfileUpdateRequestService::approve()` re-check is absent from the code. Church-application, membership-approval, stage/class/event/speaker/session/bus and attendance-context name paths remain unfiltered.
- **Phase 7 — REGRESSION DETECTED.** `14 failed, 43 passed` (four files) and `5 failed, 54 passed` (three files). The historical `75 failed / 304 passed` and `142 failed / 934 passed` figures were not reproduced; the 429 state was not re-tested.
- **Phase 8 — IN PROGRESS.** Reports reconciled. Stale documents are listed in the master report addendum.

### Retired claims — do not reuse

- "22/22 `EventGeneralSecretaryAccessTest` assertions deny AA" — executed: 9 failures.
- "Phase 3 targeted suite: All pass" — executed: 21 failed / 39 passed.
- "`ProfileUpdateRequestService` re-checks stored names with `PlainText::isValid()`" — absent from the code.
- "All 8 phases complete; zero new regressions" — not supported by the latest evidence.
- "10 pre-existing failures unchanged" — not re-verified.

### Preserved baseline and environment

- Dev DB unchanged at reconciliation: `users=8, churches=2, migrations=117`. The longer historical snapshot is recorded in the master report.
- Test DB `church_management_test`: `0 users, 0 churches, 117 migrations`.
- Git: dirty worktree (214 status entries); no stashes, resets, or commits.
- Docker: daemon unavailable during reconciliation; local PHP + PostgreSQL used. "6/6 containers healthy" is historical.

### Deliverables

- `PHASE_00_TEST_SAFETY_AND_BASELINE.md`
- `PHASE_01_SENSITIVE_DATA_EXPOSURE.md`
- `PHASE_02_ASSISTANT_ADMIN_AUTHORIZATION.md`
- `ASSISTANT_ADMIN_AUTHORIZATION_AUDIT.md`
- `PHASE_03_XSS_REMEDIATION.md`
- `PHASE_05_MY_CLASS_SERVANTS.md`
- `PHASE_06_QR_INVITATION_VERIFICATION.md`
- `ATTACK_SURFACE_INVENTORY.md`
- `FINAL_SECURITY_REMEDIATION_REPORT.md` (canonical)
- `CAMPAIGN_SUMMARY.md`
- `SECURITY_REMEDIATION_PROGRESS.md`

### Code changes (historical description)

- `isStageAdmin()` excludes `AssistantAdmin`; `isAdminOrAssistantAdmin()` remains `Admin`-only.
- `HtmlSanitize` rewritten to reject markup; `PlainText::isValid()` predicate added.
- `email_verified_at` added to `User::$fillable`.
- `UserController::store()` validates AA `stage_id` explicitly.
- Five request classes carry `HtmlSanitize` on `name`; the remaining name-write paths do not.
- `ProfileUpdateRequestService` does **not** contain the documented re-check.

## Final Status

**Campaign status: INCOMPLETE.** Five phases are verified; Phase 2 is blocked,
Phase 3 is partial, Phase 7 is regression-detected, and Phase 8 remains in
progress. No completion claim is made.
