# Complete Security Audit and Remediation — Final Report

**Project:** Church Management System (`D:\xampp\htdocs\CHproject`)
**Report date:** 2026-12-15
**Report type:** program-level final report (rebuilt — the previous file was a
71-byte placeholder: `# FINAL – All phases complete. Report generation finished
2026-12-14.`, with no evidence)
**Independent verification report:** `FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md`
**Roadmap:** `MASTER_SECURITY_REMEDIATION_ROADMAP.md`

---

## A. Executive summary

The security remediation program is **COMPLETE_WITH_DOCUMENTED_LIMITATIONS**.

- Eight of the nine campaign items have verified evidence; **Phase 3
  (stored-XSS)** is **PARTIALLY_VERIFIED** because its dedicated regression test
  is red 21/21 and two `users.name` write paths still lack a plain-text gate.
- One real authorization defect was found by the independent verification and
  fixed in this pass: an unassigned legacy `assistant_admin` could read the
  church-wide event list (`GET /events` → 200). It is now denied (403) and
  covered by new regression tests.
- A second, related stage-isolation defect was confirmed during the same trace:
  an **assigned Assistant Stage Admin** received sibling-stage events. Reads are
  now confined to the delegated stage; no write authority was added.
- The previously claimed "~34 × HTTP 429 infrastructure failures" **did not
  reproduce**. The 429 warnings in the run come from intentional rate-limit
  tests; there are zero 429-caused failures.
- The previously claimed "approval re-check is absent" in Phase 3 is **false**:
  `ProfileUpdateRequestService::approve()` does re-validate `name` with
  `PlainText::isValid()`.

No new security phase was started. Exactly two narrowly scoped application-code
corrections were made (both in the event authorization path, verified above),
plus one new regression test file. No other behaviour was changed, no test was
skipped, and no control was weakened.

---

## B. Scope, environment and method

| Item | Value |
|---|---|
| Backend | Laravel 12, PHP 8.2.12 (`D:\xampp\php\php.exe`) |
| Database | PostgreSQL 18, `127.0.0.1:5432` |
| Test database | `church_management_test` (dedicated, disposable) |
| Development database | `church_management` — **never written to**; read-only counts: `users=8`, `churches=2`, `migrations=118` |
| Driver | PostgreSQL only. No SQLite run in this verification. |
| Test config | `backend/phpunit.xml`: `DB_CONNECTION=pgsql`, `DB_DATABASE=church_management_test`, `CACHE_STORE=array force="true"`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, `DB_URL`/`DATABASE_URL` forced empty |
| Commands | `vendor/bin/phpunit [files] --colors=never --log-junit <file>` from `backend/` |
| Static analysis | `vendor/bin/phpstan analyse --no-progress --memory-limit=2G` (scoped to changed files: 0 errors) |
| Style | `vendor/bin/pint --test <changed files>` → `{"tool":"pint","result":"passed"}` |
| Git | No commits, no `git reset`, no file deletion; all pre-existing uncommitted work preserved |

Method: source inspection of the full request path (route → middleware → policy →
service → query → resource), and executed PHPUnit runs whose JUnit XML is the
authoritative evidence. Every number in this report comes from those runs.

---

## C. Executed test evidence

### C.1 Baseline before the authorization correction (2026-12-15)

| Suite | Tests | Failures | Errors | Skipped | Assertions |
|---|---|---|---|---|---|
| Unit | 17 | 0 | 0 | 0 | 176 |
| Feature | 682 | 31 | 0 | 0 | 2756 |
| Security | 381 | 4 | 0 | 0 | 1523 |
| **Total** | **1080** | **35** | **0** | **0** | **4455** |

Exit code **1**, wall time **451.62 s**.
JUnit: `%TEMP%\opencode\full-suite.xml`.

### C.2 After the correction (2026-12-15)

| Suite | Tests | Failures | Errors | Skipped | Assertions |
|---|---|---|---|---|---|
| Unit | 17 | 0 | 0 | 0 | 176 |
| Feature | 687 | 29 | 0 | 0 | 2775 |
| Security | 381 | 4 | 0 | 0 | 1523 |
| **Total** | **1085** | **33** | **0** | **0** | **4474** |

Exit code **1**, wall time **206.05 s**.
JUnit: `%TEMP%\opencode\full-suite-after-fix.xml`.

Difference explained exactly: `1080 + 5 new regression tests = 1085`;
`35 − 2 corrected EventGeneralSecretaryAccessTest failures = 33`. Feature moves
`682 → 687` tests and `31 → 29` failures; the Security suite is unchanged
(it contains no event coverage).

### C.3 Focused runs

| Run | Result |
|---|---|
| Event file set (8 files incl. the new one) | **109 tests, 370 assertions, 0 failures**, exit 0 |
| `EventGeneralSecretaryAccessTest` (after) | 20 tests, 0 failures (before: 2 failures: 200 and 404 where 403 was expected) |
| `EventLegacyAssistantAdminAccessTest` (new) | 5 tests, 19 assertions, 0 failures |
| Phase 2 targeted 10-file set (before) | **155 tests, 4 failures** |
| Phase 2 targeted 10-file set (after) | **155 tests, 2 failures, 718 assertions** |
| Security suite (after) | **381 tests, 4 failures, 1523 assertions** |

---

## D. Corrected failure breakdown

### D.1 The 33 remaining failures (post-correction)

| Category | Count | Files |
|---|---|---|
| `UserNameXssTest` (test-design defects) | 21 | `UserNameXssTest` |
| Legacy `assistant_admin` / `stage_secretary` model expectations | 10 | `AttendanceContextTest` 2, `ClassSecretaryScopeTest` 2, `InviteRoleEscalationTest` 1, `StageAdminInviteRegistrationTest` 2, `StageAdminScopeTest` 1, `StageClassManagementTest` 1, `TenantArchitectureTest` 1 |
| Migration rollback hard-coded step counts | 2 | `MigrationRollbackTest` |
| **Total** | **33** | |

Executed messages for the ten legacy failures are all of the form
`Expected 200/201/409, received 403` (or, for `TenantArchitectureTest`,
`AssistantAdmin → UserScope::Church` expected where the model now returns
`Self`). They assert behaviour that the role refactor intentionally removed.

`MigrationRollbackTest` is not security-related: it hard-codes
`ROLLBACK_STEPS = 12` and `--step 9`; three migrations were added afterwards.

### D.2 The arithmetic error in the previous documentation

The old roadmap claimed **"31 = 21 + 10 + 4"**. That is wrong twice:

1. `21 + 10 + 4 = 35`, not 31.
2. The "4" are the **Security suite's** failures, which are already inside the
   run total; adding them to the Feature-suite failures double counts.

The verified pre-correction breakdown is `21 + 12 + 2 = 35`, split as
Feature 31 (21 + 10) and Security 4. After the correction it is `21 + 10 + 2 = 33`
(Feature 29, Security 4).

---

## E. V-01 … V-09 verification matrix

| ID | Original finding | Verified state (2026-12-15) | Verdict |
|---|---|---|---|
| V-01 | `/users/store` `role` had no enumeration constraint | Routed controller is `App\Modules\User\Controllers\UserController`; `CreateUserRequest` allows every role except `platform_admin` (`Rule::in`, lines 25/31). The **effective** restriction is in `UserService::create()`: `admin` → `servant` only, no `class_id` (lines 143–161); stage admin → `member`/`servant` inside a class it owns (lines 80–104). `RoleAssignmentService::assertProvisioningRole()` refuses `platform_admin` and all assistant roles. The previous report cited the **unrouted** `app/Http/Controllers/Api/UserController.php`. | Present; documentation corrected |
| V-02 | Client-supplied `church_id`/`stage_id`/`class_id` | `UserService::create()` re-resolves class and stage through scoped queries (`Classe::query()`, `Stage::query()`, `ScopeResolver::canAccessClass/Stage`) and throws on foreign ids (lines 106–137); church comes from the actor via `ChurchScope`, never from the payload. | Present |
| V-03 | `isGeneralSecretary()` used `isAdminOrAssistantAdmin()` | `EventAuthorizationService::isGeneralSecretary()` returns `$user->isAdmin()` (line 42–45). `User::isAdminOrAssistantAdmin()` now returns `isAdmin() \|\| isActiveAssistantGeneralSecretary()`. The stale class docblock was corrected in this pass. | Present; docblock fixed |
| V-04 | `AttendanceContextPolicy::update()` missing AGS | `if (! ($user->isAdmin() \|\| $user->isServant() \|\| $user->isActiveAssistantGeneralSecretary()))` (line 37). | Present |
| V-05 | `UserPolicy::update()` missing AGS | Line 37 includes `isActiveAssistantGeneralSecretary()`. | Present |
| V-06 | `UserPolicy::regenerateQrToken()` missing AGS | Line 119 includes `isActiveAssistantGeneralSecretary()`. | Present |
| V-07 | `UserPolicy::create()` missing AGS | Line 27: `isAdmin() \|\| isStageAdmin() \|\| isActiveAssistantGeneralSecretary()`. | Present |
| V-08 | `AttendanceContextPolicy::create()` | Line 32: `isAdmin() \|\| isActiveAssistantGeneralSecretary() \|\| isServant()`. AGS is also present in `delete` (46), `toggleActive` (55) and `restore` (64). | Present |
| V-09 | Policy-gate consistency across assistant types | `DenyGeneralSecretary` denies only `isAdmin()`; AGS/ASA pass through and are then bounded by their delegated scope. Legacy `assistant_admin` is inert (`defaultScope() = Self`, empty permissions, provisioning refused). `ScopeResolver::getScope()` fails closed to `Self` when no active assignment exists. | Present |

Regression evidence for the matrix: the Phase 2 targeted set (155 tests, 2
failures — both legacy `assistant_admin` parity, see D.1) and the full run
(1085/33/0/0/4474).

---

## F. Phase status

| Phase | Status | Basis |
|---|---|---|
| 0 — Test safety and baseline | VERIFIED_COMPLETE | Guard active; dev DB unchanged; full suite runs only against `church_management_test` |
| 1 — Sensitive data exposure | VERIFIED_COMPLETE | `UserResource` contract suites green; raw-model branch removed |
| 2 — AA/GS authorization | COMPLETE_WITH_DOCUMENTED_LIMITATIONS | 9 fixes verified; event-list fail-open found and fixed; 155/2 (legacy parity) |
| 3 — Stored XSS | **PARTIALLY_VERIFIED** | Predicate + 5 request rules + approval re-check present; `UserNameXssTest` 21/21 red; 2 unguarded `users.name` paths |
| 4 — Profile update 500 | VERIFIED_COMPLETE | `ProfileUpdateRequestTest` 29/29, reviewer 6/6 |
| 5 — my-class-servants 500 | VERIFIED_COMPLETE | No 500; related suites green |
| 6 — QR invite verification | VERIFIED_COMPLETE | `InviteRegistrationFlowTest` 13/13, `ServantLoginLifecycleTest` 19/19, `PasswordResetRequestTest` 19/19 |
| 7 — Regression revalidation | COMPLETE_WITH_DOCUMENTED_LIMITATIONS | Two full runs; 0 rate-limit failures; every failure classified |
| 8 — Final documentation | COMPLETE_WITH_DOCUMENTED_LIMITATIONS | Document set corrected; untracked artifacts preserved by instruction |

---

## G. Phase 3 — residual XSS risk and deferred work

**Controls present**

- `App\Support\PlainText::isValid()` rejects `<`, `>` and C0/DEL control
  characters; accepts Arabic, apostrophes, hyphens; accepts `javascript:` (no
  markup delimiters).
- `App\Rules\HtmlSanitize` implements `ValidationRule` and emits
  `validation.plain_text`.
- Rule applied in `CreateUserRequest`, `UpdateUserRequest`, `RegisterRequest`,
  `StoreProfileUpdateRequest`, `UpdateOwnProfileRequest`.
- Approval re-check **present**: `ProfileUpdateRequestService::approve()` imports
  `App\Support\PlainText` (line 13) and rejects invalid stored names at lines
  218–223 before `forceFill(...)->save()` (line 226).

**Why the phase is not verified complete**

1. `UserNameXssTest` is red 21/21. The causes are test-design, not a rule
   regression, and are documented per data set in
   `PHASE_03_XSS_REMEDIATION.md` §3.1 (permission seeding, message assertion,
   `javascript:` policy, control-character categorisation).
2. Two write paths store a user-supplied name into `users.name` without a
   plain-text gate:
   - `ChurchApplicationService` — `main_servant_name` (creation ~lines 126–128,
     approval update ~line 207) from the **public, unauthenticated**
     `POST /church-applications`; the request validates with `NotPlaceholder`
     only.
   - `MembershipRequestService::approve()` — writes the submitted `name`
     (~lines 150–152); `MembershipRequestSubmitRequest` uses `NotPlaceholder`
     only.

**Current exploitability:** none confirmed. The React frontend escapes text
(no `dangerouslySetInnerHTML`, `innerHTML` or `eval` anywhere), and Blade output
uses `{{ }}` except `{!! nl2br(e($content)) !!}` in
`emails/notification.blade.php`, which is escaped first. The residual is a
defense-in-depth gap that becomes live if a future renderer, export or email
embeds the stored value unescaped.

**Deferred work:** rewrite the test against the current model; add a plain-text
gate to the two request classes; optionally add a data scan for existing
`users.name` values.

---

## H. Phase 7 — rate-limiter investigation

| Question | Answer (executed) |
|---|---|
| Do the historical 429 failures reproduce? | **No.** `InviteRegistrationFlowTest` 13/13, `ServantLoginLifecycleTest` 19/19, `PasswordResetRequestTest` 19/19, `ChurchApplicationAccessTest` 9/9, `RateLimitResponseTest` 8/8, `ExceptionHandlingTest` 10/10. |
| Are there any 429-caused failures? | **No.** Zero in both full runs. |
| Why do the logs contain 260 `Rate limit exceeded` warnings? | ~250 come from one **passing** test, `ExceptionHandlingTest::test_rate_limit_returns_429_not_500`, which fires 310 requests at `GET /api/v1/verses/active` against the `verse-read` limiter (60/min → ~250 legitimate 429s). The rest belong to intentional rate-limit tests. |
| Why did the historical runs fail? | Configuration, not code: `.env` sets `CACHE_STORE=file`, so limiter counters persisted between runs; `phpunit.xml` now forces `CACHE_STORE=array force="true"`, giving every test a fresh store. There is no `config.php` cache and no `.env.testing`. |
| Are limiter definitions intact? | Yes — `AppServiceProvider` registers `api`, `login` (per IP+email and per IP), `register`, `verse-read`, `user-update`, `sensitive`, `invite-public`, `invite-accept`, `event-read`, `event-crud` and others. |

---

## I. Confirmed findings and current status

| ID | Finding | Severity | Status | Evidence |
|---|---|---|---|---|
| F-01 | Unassigned legacy `assistant_admin` could read the church-wide event list and same-church event detail (`GET /events`, `GET /events/{id}`) | Medium | **FIXED** | Before: 403 expected, 200/404 received. After: 403; `EventGeneralSecretaryAccessTest` 20/20, new regression suite 5/5 |
| F-02 | Assigned `assistant_stage_admin` received sibling-stage events (stage-isolation breach on reads) | Medium | **FIXED** | Before: sibling-stage event id present in `GET /events`; after: excluded; detail → 403; regression test asserts both |
| F-03 | `UserNameXssTest` red 21/21 — no green endpoint regression evidence for the XSS rule | High (verification gap) | **OPEN (deferred)** | Executed per-data-set results; six markup rows do return 422 |
| F-04 | Public `POST /church-applications` writes `main_servant_name` into `users.name` without a plain-text gate | Medium | **OPEN (deferred)** | Source inspection; `NotPlaceholder` only |
| F-05 | `MembershipRequestService::approve()` writes the submitted `name` without a plain-text gate | Medium | **OPEN (deferred)** | Source inspection; `NotPlaceholder` only |
| F-06 | Legacy `assistant_admin` rows are not migrated to the split assistant roles | Low | **DEFERRED** | Role model: inert role retained for data compatibility |
| F-07 | `backend/app/Services/EmailService.php` contains a raw `@phpstan-ignore` (line 149) without a comment marker → `php -l` parse error | Medium (build integrity, not security) | **OPEN — pre-existing uncommitted work, not modified** | `php -l` fails; blocks whole-`app/` PHPStan. Scoped PHPStan on changed files: 0 errors |
| F-08 | Two `ClassSecretaryScopeTest` cases still assert retired `assistant_admin` church-wide behaviour | Low (test debt) | **OPEN (documented)** | 403 vs 200 in every run |
| F-09 | `MigrationRollbackTest` hard-codes rollback step counts | Low (test debt) | **OPEN (documented)** | 2 failures, unrelated to security |

No finding was marked resolved without executed regression evidence.

---

## J. Limitations and production-readiness assessment

**Limitations of this verification**

- Runs were local (PHP 8.2.12 + PostgreSQL 18), not in the Docker stack. The
  Docker daemon was not required for the database isolation evidence because the
  test-database guard and the live `current_database()` check were exercised.
- Docker/Nginx/frontend runtime behaviour was not re-tested in this pass.
- The whole-`app/` PHPStan run cannot complete because of the pre-existing
  `EmailService.php` parse error (F-07). The files changed in this pass are
  PHPStan-clean at `--level=max`.
- No penetration testing against a live deployment was performed; findings are
  code- and test-based.

**Production readiness**

| Area | Assessment |
|---|---|
| Tenant isolation | Strong: `ChurchScope` fails closed for users without a church and for unauthenticated public requests; server re-resolves class/stage ownership; verified by the Security suite (381 tests) |
| Authorization | Strong for the implemented model; the legacy `assistant_admin` is inert and now denied event access; two legacy-parity tests remain red |
| Authentication | Login/token/logout flows green (`LoginTimingParityTest` 9/9, `ServantLoginLifecycleTest` 19/19); rate limiters registered and effective |
| Sensitive data exposure | Addressed for the serviced user endpoints (`UserResource`); `$hidden` remains a denylist |
| Input safety (XSS) | Rules present and effective, but **no green regression coverage** and two unguarded name paths — the main open risk |
| Audit logging | `AuditService` + `AuditLogValues` cast mask PII and tolerate malformed UTF-8; not changed in this pass |
| Build integrity | **One blocking defect**: `EmailService.php` does not parse (F-07). It must be fixed before a release build/CI static-analysis gate |

**Verdict:** **COMPLETE_WITH_DOCUMENTED_LIMITATIONS**. The security controls that
were remediated are present and verified; the program is not
`VERIFIED_COMPLETE` while Phase 3's automated verification is red and two
`users.name` write paths remain open.

---

## Evidence base

- `%TEMP%\opencode\full-suite.xml` / `%TEMP%\opencode\full-suite.log` — 1080 tests, 35 failures, 0 errors, 0 skipped, 4455 assertions.
- `%TEMP%\opencode\full-suite-after-fix.xml` / `full-suite-after-fix.log` — 1085 tests, 33 failures, 0 errors, 0 skipped, 4474 assertions.
- `%TEMP%\opencode\security-after-fix.xml` — 381 tests, 4 failures, 1523 assertions.
- `%TEMP%\opencode\phase2-after-fix.xml` — 155 tests, 2 failures, 718 assertions.
- `%TEMP%\opencode\phpstan-scoped.log` — `[OK] No errors` on the changed services.
- Pint: `{"tool":"pint","result":"passed"}` on the three changed files.
- Read-only PostgreSQL checks: dev `church_management` → `users=8, churches=2,
  migrations=118`; test `church_management_test` → 0 users, 0 churches after the
  run.

No secrets, tokens or PII are included in this report.
