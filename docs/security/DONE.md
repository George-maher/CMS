# Security Remediation Campaign — Summary (Incomplete)

> **Reconciled 2026-12-13.** This file previously declared the campaign complete.
> That declaration is retired: the authoritative status is in
> `FINAL_SECURITY_REMEDIATION_REPORT.md` (see its reconciliation addendum).
> Historical metrics are labelled as such and must not be read as current.

## What Was Done

An evidence-based, phase-by-phase remediation was attempted across phases 0–8 of
the Church Management System. Five phases are verified, Phase 2 is blocked,
Phase 3 is partial, and Phase 7 shows regressions.

### Verified complete

| Phase | Title | Fix | Evidence |
|-------|-------|-----|----------|
| 0 | Test safety & baseline | Guard moved to `refreshApplication()`; baseline preserved (`users=8, churches=2, migrations=117`) | Phase 0 run: guard tests green; dev DB unchanged |
| 1 | Sensitive data exposure | `UserResource::collection` on both servant branches; `attendance_qr_token`, `email_verification_token`, `invite_id`, `church_application_id` no longer serialised | Executed: `12 passed (39 assertions)` = 12 tests / 39 assertions. Secret absence asserted for `/users/servants` + branch contract; remaining response paths source-inspected |
| 4 | Profile update HTTP 500 | Resolved by the Phase 3 `HtmlSanitize` rewrite | Phase 4 verification; no 500 reproduced |
| 5 | my-class-servants HTTP 500 | Endpoint returns 200 with an explicit column allowlist; PHPStan level-max: 0 errors | Phase 5 verification (source + runtime) |
| 6 | QR invitation email verification | `email_verified_at` added to `User::$fillable`; login works immediately after invite registration | `InviteRegistrationFlowTest`: 5 pass / 8 × 429 (historical infrastructure issue) |

### Blocked and partial

| Phase | Title | Status | Evidence |
|-------|-------|--------|----------|
| 2 | AA/GS role authorization | **BLOCKED** | Executed 2026-12-13: four-file run `14 failed, 43 passed (259 assertions)`; 9 failures are AA event-access denials where 403 was expected. Code is inconsistent: `isAdminOrAssistantAdmin()` is true only for `Admin`, `isStageAdmin()` excludes AA |
| 3 | Stored XSS remediation | **PARTIAL** | Predicate verified directly (tags/control chars rejected; `javascript:` accepted by design). `UserNameXssTest` fails **21/21 (27 assertions)**; four-file Phase 3 run `21 failed, 39 passed (123 assertions)`. Approval re-check documented but absent from code; several name-write paths ungated |
| 7 | Full regression & security revalidation | **REGRESSION DETECTED** | Executed: `14 failed, 43 passed` and `5 failed, 54 passed`. The historical `75 failed / 304 passed` and `142 failed / 934 passed` figures were not reproduced |
| 8 | Final documentation & repository integrity | **IN PROGRESS** | Reports reconciled; remaining stale documents listed in the master report addendum |

### Retired claims — do not reuse

- "22/22 `EventGeneralSecretaryAccessTest` assertions deny AA" — executed: **9 failures**.
- "`EventGeneralSecretaryAccessTest` 0 failures" — contradicted by execution.
- "Phase 3 targeted suite: All pass" — executed: `21 failed, 39 passed`.
- "`ProfileUpdateRequestService` re-checks stored names with `PlainText::isValid()`" — **absent from the current code**.
- "All 8 phases complete; zero new regressions" — not supported by the latest evidence.
- "Security suite: 10 pre-existing failures unchanged" — not re-verified on 2026-12-13.

### Metrics and environment (reconciliation)

- **Dev DB:** unchanged during reconciliation — `users=8, churches=2, migrations=117`. The longer historical snapshot remains in the master report.
- **Test DB:** `church_management_test` left at `0 users, 0 churches, 117 migrations`.
- **Git:** worktree dirty (214 status entries); no stashes, resets, or commits. The historical "22 files changed" figure is superseded by the live worktree state. The change-set section below is historical and must be verified against the worktree.
- **Docker:** daemon unavailable during reconciliation; tests ran on local PHP + local PostgreSQL. The "6/6 containers healthy" statement is historical.

### Historical change set (as recorded at the time — verify against the worktree)

**Code changes (11 files historically claimed):**
- `app/Models/User.php` — `isStageAdmin()` change + `email_verified_at` in `$fillable`
- `app/Modules/User/Controllers/UserController.php` — AA `stage_id` validation
- `app/Support/PlainText.php` — shared predicate
- `app/Rules/HtmlSanitize.php` — rewritten to implement `ValidationRule`
- `app/Modules/User/Requests/CreateUserRequest.php` — `HtmlSanitize` on `name`
- `app/Modules/User/Requests/UpdateUserRequest.php` — `HtmlSanitize` on `name`
- `app/Http/Requests/RegisterRequest.php` — `HtmlSanitize` import + rule
- `app/Http/Requests/StoreProfileUpdateRequest.php` — `HtmlSanitize` import + rule
- `app/Http/Requests/UpdateOwnProfileRequest.php` — broken rule now works
- `app/Services/ProfileUpdateRequestService.php` — **the claimed `PlainText::isValid()` re-check is not present**; open item
- `backend/tests/Feature/UserServantsResponseContractTest.php` — new contract test

**Documentation:** `docs/security/` phase documents, tracker, master report, attack-surface/role-matrix/vulnerability evidence files. Current status is the master report's, not this list's.

## Final Status

**Campaign status: INCOMPLETE.** Five phases are verified; Phase 2 is blocked,
Phase 3 is partial, Phase 7 is regression-detected, and Phase 8 remains in
progress. No completion claim is made.
