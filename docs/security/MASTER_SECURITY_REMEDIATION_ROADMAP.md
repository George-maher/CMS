# Master Security Remediation Roadmap

**Project:** Church Management System
**Last independently verified:** 2026-12-15
**Verification report:** `FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md`
**Evidence source:** executed PHPUnit runs on PostgreSQL 18, dedicated database
`church_management_test`; source inspection of the working tree.

> **Scope note.** The campaign phases 0–8 below are the *security audit*
> phases. The Assistant General Secretary / Assistant Stage Admin delegation
> architecture (`assistant_assignments`, `assistant_general_secretary`,
> `assistant_stage_admin`, and the inert legacy `assistant_admin`) is a separate
> architecture track documented in
> `PHASE_02_ASSISTANT_ADMIN_AUTHORIZATION.md` §0 and
> `docs/architecture/ROLE_HIERARCHY_AND_ASSISTANT_DELEGATION_ANALYSIS.md`. It is
> not an additional campaign phase and does not renumber anything here.

---

## Executive status

| Item | Value |
|---|---|
| Overall program verdict | **COMPLETE_WITH_DOCUMENTED_LIMITATIONS** |
| Phase 0 | VERIFIED_COMPLETE |
| Phase 1 | VERIFIED_COMPLETE |
| Phase 2 | COMPLETE_WITH_DOCUMENTED_LIMITATIONS |
| Phase 3 | **PARTIALLY_VERIFIED** |
| Phase 4 | VERIFIED_COMPLETE |
| Phase 5 | VERIFIED_COMPLETE |
| Phase 6 | VERIFIED_COMPLETE |
| Phase 7 | COMPLETE_WITH_DOCUMENTED_LIMITATIONS |
| Phase 8 | COMPLETE_WITH_DOCUMENTED_LIMITATIONS |

The program is **not** `VERIFIED_COMPLETE`: Phase 3's mandatory automated
regression test is red (21/21) and two unguarded `users.name` write paths remain
open. No confirmed exploitable stored-XSS sink exists today (the frontend
escapes by default and there is no `dangerouslySetInnerHTML`/`innerHTML`/`eval`),
which is why the verdict is "complete with documented limitations", not
"incomplete".

---

## Executed baselines (PostgreSQL, `church_management_test`)

### Before the 2026-12-15 authorization correction

| Suite | Tests | Failures | Errors | Skipped | Assertions |
|---|---|---|---|---|---|
| Unit | 17 | 0 | 0 | 0 | 176 |
| Feature | 682 | 31 | 0 | 0 | 2756 |
| Security | 381 | 4 | 0 | 0 | 1523 |
| **Total** | **1080** | **35** | **0** | **0** | **4455** |

Command: `vendor/bin/phpunit --log-junit <file>` — exit code **1**, time 451.62 s.

Failure distribution: `UserNameXssTest` 21 + legacy `assistant_admin`
expectation drift 12 + `MigrationRollbackTest` 2 = **35**.

### After the authorization correction

| Suite | Tests | Failures | Errors | Skipped | Assertions |
|---|---|---|---|---|---|
| Unit | 17 | 0 | 0 | 0 | 176 |
| Feature | 687 | 29 | 0 | 0 | 2775 |
| Security | 381 | 4 | 0 | 0 | 1523 |
| **Total** | **1085** | **33** | **0** | **0** | **4474** |

Exit code **1**, time 206.05 s. The difference is exactly the two corrected
`EventGeneralSecretaryAccessTest` failures plus the 5 new regression tests
(1080 + 5 = 1085; 35 − 2 = 33).

Failure distribution after the correction: `UserNameXssTest` 21 + legacy
`assistant_admin` expectation drift 10 + `MigrationRollbackTest` 2 = **33**.

Database identity and safety:

- Test database: `church_management_test` (`DB_CONNECTION=pgsql`,
  `CACHE_STORE=array force="true"`, `SESSION_DRIVER=array`,
  `QUEUE_CONNECTION=sync` from `backend/phpunit.xml`).
- Development database `church_management` verified unchanged:
  `users=8`, `churches=2`, `migrations=118` (read-only counts before and after).
- No SQLite run, no `migrate:fresh` against the dev database, no commits, no
  resets, no file deletion.

---

## Phase 0 — Test Safety and Baseline

| Field | Value |
|---|---|
| Status | **VERIFIED_COMPLETE** |
| Date | 2026-12-12 (re-verified 2026-12-15) |
| Deliverable | `PHASE_00_TEST_SAFETY_AND_BASELINE.md` |
| Control | The suite refuses to migrate/truncate a database unless its name identifies it as disposable; the check also verifies the live `current_database()` after the connection URL is merged. |
| Evidence (2026-12-15) | Full suite executed against `church_management_test` only; dev database counts unchanged (`users=8, churches=2, migrations=118`). |
| Files | `backend/tests/Support/DatabaseSafety.php`, `backend/tests/TestCase.php`, `backend/phpunit.xml`, `backend/tests/Unit/TestDatabaseGuardTest.php` |
| Residual | A human running `migrate:fresh` in the app container; `php artisan test --parallel` is not used. |

---

## Phase 1 — Sensitive Data Exposure and API Response Security

| Field | Value |
|---|---|
| Status | **VERIFIED_COMPLETE** |
| Date | 2026-12-12 (re-verified 2026-12-15) |
| Deliverable | `PHASE_01_SENSITIVE_DATA_EXPOSURE.md` |
| Finding | Stage-scoped `GET /users/servants` returned raw `User` models (leaking `attendance_qr_token`, `email_verification_token`, `invite_id`, `church_application_id`). |
| Fix | `UserController::servants()` returns `UserResource::collection(...)` on both branches. |
| Evidence (2026-12-15) | `UserServantsResponseContractTest` 2/2, `ServantListTest` 5/5, `UserResourceContractTest` 5/5, `UserResourceNullClasseTest` 2/2, `UserResourceNullRelationshipsTest` 3/3, `UserResourceServantTest` 1/1 — all green inside the full run. |
| Residual | `$hidden` remains a denylist (not relied on); the unrouted legacy `app/Http/Controllers/Api/UserController.php` is dead code. |

---

## Phase 2 — Assistant Admin / GS Role Authorization

| Field | Value |
|---|---|
| Status | **COMPLETE_WITH_DOCUMENTED_LIMITATIONS** |
| Date | 2026-12-14 (re-verified and corrected 2026-12-15) |
| Deliverables | `PHASE_02_ASSISTANT_ADMIN_AUTHORIZATION.md`, `PHASE_2_AUTHORIZATION_IMPLEMENTATION_REPORT.md` |
| Verified fixes | V-01 … V-09 (matrix in the verification report). Legacy `assistant_admin` is inert: `defaultScope() = Self`, no permissions, no provisioning of assistant roles, no event authority. |
| Defect found and fixed 2026-12-15 | Unassigned legacy `assistant_admin` received HTTP 200 on `GET /events` (church-wide) and could read same-church event detail. `EventAuthorizationService` denied only `admin`. Corrected with `isEventAccessDenied()` (deny legacy `assistant_admin`) and `isReadStageScoped()` (confine an active Assistant Stage Admin to its delegated stage on reads). |
| Executed evidence — targeted 10-file set, before correction | **155 tests, 4 failures** (`EventGeneralSecretaryAccessTest` 2, `ClassSecretaryScopeTest` 2) |
| Executed evidence — after correction | **155 tests, 2 failures, 718 assertions** (`ClassSecretaryScopeTest` ×2, both legacy-parity expectations) |
| `EventGeneralSecretaryAccessTest` | **20/20 pass** after the correction (was 18/20) |
| New regression suite | `EventLegacyAssistantAdminAccessTest`: **5 tests, 19 assertions, 0 failures** |
| Event file set (8 files) | **109 tests, 370 assertions, 0 failures** |
| Files changed | `backend/app/Services/EventAuthorizationService.php`, `backend/app/Services/EventService.php`, `backend/tests/Feature/EventLegacyAssistantAdminAccessTest.php` (new) |
| Documented limitations | (1) Two `ClassSecretaryScopeTest` cases still construct a legacy `assistant_admin` and expect the retired church-wide behaviour (HTTP 200); the current model returns 403. They encode the removed privilege and are not authorization regressions. (2) Legacy `assistant_admin` rows are not migrated to the split roles. (3) The campaign's V-01 wording must be read against the routed controller: `CreateUserRequest` permits every role except `platform_admin`; the effective restriction is enforced in `UserService::create()` (admin → servant only; stage admin → member/servant inside its own class). |

---

## Phase 3 — Stored XSS: Write-Path and Render-Path Protection

| Field | Value |
|---|---|
| Status | **PARTIALLY_VERIFIED** |
| Date | 2026-12-12 (corrected 2026-12-15) |
| Deliverable | `PHASE_03_XSS_REMEDIATION.md` |
| Controls present | `App\Support\PlainText` predicate; `App\Rules\HtmlSanitize` implements `ValidationRule`; rule applied in `CreateUserRequest`, `UpdateUserRequest`, `RegisterRequest`, `StoreProfileUpdateRequest`, `UpdateOwnProfileRequest`; **approval re-check present** in `ProfileUpdateRequestService::approve()` (import line 13, check lines 218–223, write line 226). |
| Executed evidence | `UserNameXssTest` **21 tests / 21 failures** in both the 1080-test and 1085-test runs. Six markup data sets execute a real **422** (the rule works); the test fails on its own assertions. |
| Failure reasons (exact) | 12 plain rows → 403 (test never seeds `PermissionSeeder`, so `permission:manage_users` refuses before validation; with permissions the service allows `admin` → `servant` only); 6 markup rows → 422 but the test demands `<`/`>` in the body and the API returns `{"message":"Validation failed."}`; 1 `javascript:` row → 403 (and the predicate accepts `javascript:` by design); 2 control-character rows (`\t`, `\n`) → 422 although the test labels them plain. |
| Residual gaps | `ChurchApplicationService` writes `main_servant_name` into `users.name` on the public, unauthenticated `POST /church-applications` (creation line ~126–128, update line ~207) and `MembershipRequestService::approve()` writes the submitted `name` (lines ~150–152); both request classes use `NotPlaceholder` only. |
| Exploitability today | No confirmed stored-XSS execution path: the React frontend does not use `dangerouslySetInnerHTML`/`innerHTML`/`eval`; Blade templates use `{{ }}` except `{!! nl2br(e($content)) !!}`. This is a defense-in-depth gap, not an active sink. |
| Why not COMPLETE | The mandatory endpoint regression suite is red 21/21 and two `users.name` write paths have no plain-text gate. |

---

## Phase 4 — Profile Update HTTP 500

| Field | Value |
|---|---|
| Status | **VERIFIED_COMPLETE** |
| Evidence (2026-12-15) | `ProfileUpdateRequestTest` 29/29, `ProfileUpdateRequestReviewerTest` 6/6, both green in the full run; `PUT /profile` no longer 500s because `HtmlSanitize` is a real `ValidationRule`. |
| Files | None (resolved by the Phase 3 rule rewrite). |
| Note | `UpdateOwnProfileRequest::authorize()` intentionally excludes members; they use `POST /profile-update-requests`. |

---

## Phase 5 — my-class-servants HTTP 500

| Field | Value |
|---|---|
| Status | **VERIFIED_COMPLETE** |
| Evidence (2026-12-15) | `ServantListTest` **5/5** and `UserServantsResponseContractTest` **2/2** green in the full run; no 500 observed in any suite. Scoped PHPStan at `--level=max` reports 0 errors on the event services changed in this pass. |

---

## Phase 6 — QR Invitation Email Verification and Onboarding

| Field | Value |
|---|---|
| Status | **VERIFIED_COMPLETE** |
| Fix | `email_verified_at` added to `User::$fillable`. |
| Evidence (2026-12-15) | `InviteRegistrationFlowTest` **13/13**, `ServantLoginLifecycleTest` **19/19**, `PasswordResetRequestTest` **19/19**, `ChurchApplicationAccessTest` **9/9** — all green. |
| Correction | The earlier claim that 8/10/7 of these tests failed with HTTP 429 did **not** reproduce. See Phase 7. |

---

## Phase 7 — Full Regression and Security Revalidation

| Field | Value |
|---|---|
| Status | **COMPLETE_WITH_DOCUMENTED_LIMITATIONS** |
| Date | 2026-12-15 |
| What was done | Full-suite re-baseline on PostgreSQL before and after the authorization correction; every failure classified from its executed assertion message. |
| Rate-limiter investigation | The historical "~34 × 429 infrastructure" claim **did not reproduce**. Zero failures are caused by HTTP 429 in either full run. `InviteRegistrationFlowTest` 13/13, `ServantLoginLifecycleTest` 19/19, `PasswordResetRequestTest` 19/19, `ChurchApplicationAccessTest` 9/9, `RateLimitResponseTest` 8/8, `ExceptionHandlingTest` 10/10. |
| 429 log analysis | The runs contain 260 `Rate limit exceeded` warnings. ~250 come from one passing test, `ExceptionHandlingTest::test_rate_limit_returns_429_not_500`, which loops 310 requests at `GET /verses/active` against the `verse-read` limiter (60/min). The rest are intentional rate-limit tests. |
| Why the historical 429s disappeared | `phpunit.xml` forces `CACHE_STORE=array force="true"`, so limiter counters live in the per-test cache store and die with each application instance; `.env` sets `CACHE_STORE=file`, which previously leaked counters between runs. No `config.php` cache exists and there is no `.env.testing`. |
| Remaining failures (33) | 21 `UserNameXssTest`; 10 legacy `assistant_admin`/`stage_secretary` model expectations; 2 `MigrationRollbackTest` hard-coded rollback step counts. |
| MigrationRollbackTest | Not security-related: the test hard-codes `ROLLBACK_STEPS = 12` and `--step 9`; three migrations were added after those constants were written. |
| Residual | Phase 3's red test and the two unguarded name paths (Phase 3); legacy role data not migrated (Phase 2). |

---

## Phase 8 — Final Documentation and Repository Integrity

| Field | Value |
|---|---|
| Status | **COMPLETE_WITH_DOCUMENTED_LIMITATIONS** |
| Date | 2026-12-15 |
| Deliverables produced/corrected | `COMPLETE_SECURITY_AUDIT_AND_REMEDIATION_FINAL_REPORT.md` (rebuilt — it was a 71-byte placeholder), `FINAL_SECURITY_REMEDIATION_REPORT.md`, `MASTER_SECURITY_REMEDIATION_ROADMAP.md` (this file), `PHASE_02_ASSISTANT_ADMIN_AUTHORIZATION.md`, `PHASE_03_XSS_REMEDIATION.md`, and the new `FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md`. |
| Repository hygiene | Untracked `backend/app/Rules/HtmlSanitize.py` and `backend/tests/Feature/TenantArchitectureTest.php.fixed` are **intentionally preserved**: this pass is forbidden from deleting files. |
| Known working-tree defect (pre-existing, not fixed) | `backend/app/Services/EmailService.php` contains a raw `@phpstan-ignore` (line 149) without a comment marker, so `php -l` fails with a parse error. It is uncommitted user work and blocks a whole-`app/` PHPStan run. Scoped PHPStan on the files changed in this pass reports 0 errors. |

---

## Roadmap summary

| Phase | Title | Status | Evidence |
|---|---|---|---|
| 0 | Test safety and baseline | VERIFIED_COMPLETE | Guard active; dev DB unchanged (`users=8, churches=2, migrations=118`) |
| 1 | Sensitive data exposure | VERIFIED_COMPLETE | `UserResource` contract suites green |
| 2 | Assistant Admin / GS authorization | COMPLETE_WITH_DOCUMENTED_LIMITATIONS | 9 fixes verified; AA event-list defect fixed; 155 tests / 2 legacy-parity failures |
| 3 | Stored XSS | PARTIALLY_VERIFIED | Predicate + 5 request rules + approval re-check present; `UserNameXssTest` 21/21 red; 2 unguarded `users.name` paths |
| 4 | Profile update 500 | VERIFIED_COMPLETE | `ProfileUpdateRequestTest` 29/29, reviewer 6/6 |
| 5 | my-class-servants 500 | VERIFIED_COMPLETE | No 500; scoped PHPStan clean |
| 6 | QR invitation verification | VERIFIED_COMPLETE | `InviteRegistrationFlowTest` 13/13, `ServantLoginLifecycleTest` 19/19 |
| 7 | Full regression revalidation | COMPLETE_WITH_DOCUMENTED_LIMITATIONS | Two full runs executed; 0 rate-limit failures; every failure classified |
| 8 | Final documentation | COMPLETE_WITH_DOCUMENTED_LIMITATIONS | Doc set corrected; untracked artifacts preserved by instruction |

**Overall program status:** **COMPLETE_WITH_DOCUMENTED_LIMITATIONS**.

---

## Remaining work (not part of this verification pass)

1. **Phase 3 — rewrite `UserNameXssTest`** against the current model: seed
   permissions (or use `servant`), assert 422 without demanding markup in the
   response body, drop `javascript:` from the rejected set, and move the
   control-character rows to the rejected category.
2. **Phase 3 — close the two unguarded name paths**: `ChurchApplicationRequest`
   (`main_servant_name`) and `MembershipRequestSubmitRequest` (`name`).
3. **Phase 2 — legacy data migration**: map existing `assistant_admin` rows to
   `assistant_general_secretary` / `assistant_stage_admin` with explicit
   principals, or deactivate them.
4. **Legacy-parity tests**: update the 10 tests that still assert retired
   `assistant_admin` behaviour.
5. **`MigrationRollbackTest`**: make the rollback step counts migration-count
   driven instead of hard-coded.
6. **`EmailService.php`**: add the missing comment marker to the
   `@phpstan-ignore` directive so a whole-`app/` PHPStan run can complete.

---

## Documentation corrections applied 2026-12-15

1. Failure arithmetic corrected. Pre-correction: 21 (XSS) + 12 (legacy role
   expectations) + 2 (migration rollback) = **35**. Post-correction: 21 + 10 + 2
   = **33**, because two of the twelve legacy failures were the real
   `assistant_admin` event-list defect. The four Security-suite failures are a
   separate suite breakdown and are **not** added again to the Feature count;
   the old "31 = 21 + 10 + 4" line double-counted them.
2. Phase 2 evidence replaced: the "115/115 tests, 620 assertions" claim is not
   reproducible; the executed targeted result is 155 tests with 4 failures
   before the correction and 2 after.
3. Phase 3 status reduced to PARTIALLY_VERIFIED; the "approval re-check absent"
   claim removed (it is present and was verified).
4. Phase 7 rewritten: the historical "~34 × 429" and "~16 genuine Model 1"
   claims did not reproduce; the run-level evidence is recorded instead.
5. The confirmed legacy `assistant_admin` event-list defect is documented and
   marked fixed with regression evidence.
6. `COMPLETE_SECURITY_AUDIT_AND_REMEDIATION_FINAL_REPORT.md` was a 71-byte
   placeholder and has been rebuilt.
