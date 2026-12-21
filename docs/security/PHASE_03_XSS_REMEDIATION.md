# Phase 3 — Stored XSS: Write-Path and Render-Path Protection (Partial)

**Project:** Church Management System
**Date:** 2026-12-12
**Last reconciled:** 2026-12-15 (independent verification — see
`FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md`)
**Phase status:** **PARTIALLY_VERIFIED** — the predicate, the five request rules
and the approval re-check are present in the code and behave as described, but
the dedicated regression test is still red (21/21) and two `users.name` write
paths remain unguarded.
**Finding:** RV-7 / A-4 — Unsafe HTML stored verbatim through `POST /users`, `PUT /users/{id}`, and profile-update-request store + approval.

---

## 1. Vulnerability

Three uncontrolled write paths stored user-controlled name/markup without server-side filtering:

| Endpoint / Path | Previous behaviour | New behaviour |
|---|---|---|
| `POST /users` (name field) | `HtmlSanitize` extended a non-existent parent and always returned `true` → markup stored verbatim | `HtmlSanitize` validates via `PlainText::isValid()`: `<` and `>` rejected, control characters rejected, all other text preserved. Returns **HTTP 422** on markup. |
| `PUT /users/{id}` (name field) | Same broken `HtmlSanitize` | Same 422 on markup |
| `PUT /profile` (name field) | Same broken `HtmlSanitize` via `UpdateOwnProfileRequest` | Same 422 on markup (already fixed in Phase 4; Phase 3 reuses the same rule) |
| Profile-update-request **store** (name field) | `UpdateOwnProfileRequest` had `HtmlSanitize` but the broken parent class meant it never ran | Now uses the **corrected** `HtmlSanitize` implementing `ValidationRule`; 422 on markup |
| Profile-update-request **approval** copy | The approval service applied the stored payload to `users.name` without re-validation | **Fixed — verified 2026-12-15.** `ProfileUpdateRequestService::approve()` imports `App\Support\PlainText` (line 13) and rejects a stored `name` that fails `PlainText::isValid()` (lines 218–223) before `forceFill(...)->save()` (line 226). The earlier "not fixed / absent" statement in this document was stale and has been removed. |
| The five user-facing request classes listed in §2.3 | Varied; some used `NotPlaceholder` only, some had the broken `HtmlSanitize` | All five now include `new HtmlSanitize` in their validation rules. This is **not** "every name field": stage, class, event, church-application, membership-request, speaker/session/bus and attendance-context requests are still unfiltered — see §6. |

The stored markup could later be rendered by the frontend via `innerHTML` or unsafe text binding. While the frontend React rendering escapes text nodes, the stored data itself was unsafe for any future rendering change, email embed, PDF export, or API-forward scenario.

**Root cause:** The `HtmlSanitize` class had two bugs:

1. **Wrong parent class:** `extends Illuminate\Foundation\Rules\Rule` — the `Rule` class does exist in Laravel, but the method `pass()` is not the override the framework calls; the framework calls `passes()`. The old `pass()` was never invoked, so `HtmlSanitize::pass()` always returned `true`, and the rule had **zero enforcement effect**.
2. **No actual policy:** Even if the method had fired, it had **no reject logic** — it always returned `true`, meaning markup was structurally allowed through.

---

## 2. Fix

### 2.1 New shared predicate: `App\Support\PlainText`

```php
final class PlainText
{
    public static function isValid(mixed $value): bool
    {
        if (! is_string($value)) { return false; }
        if (str_contains($value, '<') || str_contains($value, '>')) { return false; }
        return preg_match('/[\x00-\x1F\x7F]/u', $value) === 0; // controls
    }
}
```

- Rejects `<` / `>` (markup delimiters)
- Rejects C0 control characters / DEL (log / header injection)
- Preserves Arabic, English, combining marks, apostrophes, hyphens, emoji
- **Never silently rewrites**: a name the user typed is either accepted or rejected, never transformed

### 2.2 Corrected `HtmlSanitize`

```php
class HtmlSanitize implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) { return; }
        if (PlainText::isValid($value)) { return; }
        $fail(__('validation.plain_text', ['attribute' => $attribute]));
    }
}
```

- Implements the **correct** Laravel interface (`ValidationRule`), not the nonexistent `Foundation\Rules\Rule`.
- Uses `PlainText::isValid()` for the decision.
- On failure, emits a translatable validation message (`validation.plain_text`).

### 2.3 Validation rule added to the five user-facing name request classes

This table is the complete list of write paths that carry `HtmlSanitize` today.
It is **not** a complete inventory of name-accepting requests; see §6.

| Request / Controller | Field | Change |
|---|---|---|
| `CreateUserRequest` | `name` | Added `new HtmlSanitize` |
| `UpdateUserRequest` | `name` (sometimes) | Added `new HtmlSanitize` |
| `RegisterRequest` | `name` | Added `new HtmlSanitize` |
| `StoreProfileUpdateRequest` | `name` (sometimes) | Added `new HtmlSanitize` |
| `UpdateOwnProfileRequest` | `name` (sometimes) | Already had the import; now uses the corrected rule (was broken, now fixed) |

### 2.4 Approval service re-check — present and verified (corrected 2026-12-15)

The re-check **is** present in the current working tree. Verified by source
inspection on 2026-12-15:

```php
// backend/app/Services/ProfileUpdateRequestService.php
use App\Support\PlainText;                                   // line 13
// ...
// Reject name containing markup through the approval path (defense-in-depth)
if (isset($newValues['name']) && ! PlainText::isValid($newValues['name'])) {   // line 219
    throw ValidationException::withMessages([
        'name' => __('validation.plain_text', ['attribute' => 'name']),
    ]);
}

$user->forceFill($newValues)->save();                        // line 226
```

`array_intersect_key()` still limits *which* fields may be changed (a
privilege-escalation defence); the `PlainText::isValid()` gate now validates the
*content* of `name` before it is copied into `users.name`.

Earlier versions of this document stated that the check was absent. That
statement was wrong: it came from a reconciliation pass that searched for the
class name without matching the `use` import. It has been corrected here and in
`MASTER_SECURITY_REMEDIATION_ROADMAP.md`.

Consequence: a profile-update row containing `<` or `>` is refused at approval
time (422 / `validation.plain_text`). Rows already stored in `users.name` before
the rule existed are not repaired by this control; that remains a residual risk
(§6).

---

## 3. Tests

### 3.1 `UserNameXssTest` — executed 2026-12-13 and 2026-12-15, all data sets fail

`backend/tests/Feature/UserNameXssTest.php` (new, untracked in the current
worktree) exercises `POST /api/v1/users` as an `admin` with `role = member`.

Executed against `church_management_test` (local PostgreSQL):

```
php artisan test tests/Feature/UserNameXssTest.php
Tests: 21 failed (27 assertions)   EXIT=1
```

Full Phase 3 command (UserNameXssTest + ProfileUpdateRequestTest +
UserResourceContractTest + ServantListTest):

```
Tests: 21 failed, 39 passed (123 assertions)   EXIT=1
```

**Re-executed 2026-12-15 inside the full suite** (`vendor/bin/phpunit`, PostgreSQL
`church_management_test`): `UserNameXssTest` still contributes **21 tests /
21 failures** to the run's `35 failures`. The per-data-set outcomes extracted
from the JUnit log are:

| Data set | Payload | Expected | Actual | Cause |
|---|---|---|---|---|
| `#0`–`#11` (12 rows) | 12 plain names (English + Arabic + apostrophes + hyphen) | 201 | **403** | `UserNameXssTest` never seeds `PermissionSeeder`, so the `admin` holds no `manage_users` permission and the route middleware refuses the request before any validation. Even with the permission, `UserService::create()` allows an `admin` to provision `servant` only, so `role = member` would be a 422. |
| `#12`, `#13`, `#14`, `#16`, `#17`, `#18` (6 rows) | `<script>…`, `<img onerror…>`, `"><svg onload…>`, `<<div>>`, `<<script>`, `< >` | 422 | **422** | The rule works; the assertion then demands the response *body* contain `<`/`>`, but the API returns the generic `{"message":"Validation failed."}` envelope |
| `#15` | `javascript:alert(1)` (labelled `markup`) | 422 | **403** | Blocked by the same permission gap before validation; the plain-text policy itself accepts `javascript:` by design |
| `#19`, `#20` | `"\t"`, `"\n"` (labelled `plain`) | 201 | **422** | Control characters are rejected by design |

The failure is test design, not a rule regression. Three independent causes,
each confirmed by running a single data set:

1. **403 before validation.** `POST /api/v1/users` sits inside the
   `permission:manage_users` route group, and `UserNameXssTest` does not seed
   `PermissionSeeder`, so the `admin` actor is refused with **403** before its
   name is ever validated. (With permissions seeded, the routed creation path —
   `App\Modules\User\Controllers\UserController` → `CreateUserRequest` →
   `UserService::create()` — lets an `admin` provision `servant` only, so
   `role = member` would still fail, as a 422.)
2. **Wrong message expectation.** Six markup rows correctly receive **422**,
   then fail because the test asserts the response body contains `<`/`>` and the
   API returns the generic `{"message":"Validation failed."}` envelope.
3. **Policy mismatch.** The test expects `javascript:alert(1)` to be rejected;
   `PlainText` deliberately accepts it (no markup delimiters). Tab/newline rows
   are labelled `plain` but are rejected as control characters.

**Net evidence:** the sanitizer demonstrably rejects markup at the endpoint
(6 executed 422s), but the dedicated regression test is red 21/21, so Phase 3
has **no green automated regression coverage**.


### 3.2 Predicate behaviour — executed directly

`PlainText::isValid()` was invoked for each representative value:

| Value | Result |
|---|---|
| `<script>alert(1)</script>` | REJECT |
| `<img src=x onerror=alert(1)>` | REJECT |
| `"><svg onload=alert(1)>` | REJECT |
| `"\t"` | REJECT |
| `javascript:alert(1)` | ACCEPT (by design) |
| `O'Brien` | ACCEPT |
| `محمد` | ACCEPT |
| `John Doe` | ACCEPT |

This verifies the predicate, **not** that any HTTP endpoint rejects markup —
that remains unproven by a passing test.

### 3.3 Endpoint-level evidence

`ProfileUpdateRequestTest` (29 passed, 74 assertions) covers profile updates
with plain names only; no test in the suite sends `<`, `>`, `onerror` or a tag
into a name field and asserts rejection. A repository-wide search for markup
payloads in `tests/` finds only this broken test.

### 3.4 Existing suite regression — not reproduced

The earlier claim "10 failed / 369 passed / 1472 assertions — unchanged" was
not re-run during the 2026-12-13 reconciliation. Targeted re-runs of the
Phase 2/7 files produced different results (see `SECURITY_REMEDIATION_PROGRESS.md`
§Phase 7), so that baseline claim should not be relied on.

### 3.5 Pint

```
backend/vendor/bin/pint --test app/Support/PlainText.php app/Rules/HtmlSanitize.php 2>&1 → PASS
```

---

## 4. Files changed

| File | Change |
|---|---|
| `backend/app/Support/PlainText.php` (new) | Single source-of-truth for "plain text, not markup" |
| `backend/app/Rules/HtmlSanitize.php` | Rewritten: implements `ValidationRule`, uses `PlainText::isValid()`, emits `validation.plain_text` on failure |
| `backend/app/Modules/User/Requests/CreateUserRequest.php` | Added `HtmlSanitize` to `name` rule |
| `backend/app/Modules/User/Requests/UpdateUserRequest.php` | Added `HtmlSanitize` to `name` rule |
| `backend/app/Http/Requests/RegisterRequest.php` | Added `HtmlSanitize` import + `name` rule entry |
| `backend/app/Http/Requests/StoreProfileUpdateRequest.php` | Added `HtmlSanitize` import + `name` rule entry |
| `backend/app/Http/Requests/UpdateOwnProfileRequest.php` | No code change needed — the import was already there but the old rule was broken; the corrected `HtmlSanitize` now works |
| `backend/app/Services/ProfileUpdateRequestService.php` | `PlainText::isValid()` re-check present in `approve()` (import line 13, check lines 218–223, before `forceFill(...)->save()` line 226) — corrected 2026-12-15 (see §2.4) |
| `backend/tests/Feature/UserNameXssTest.php` (new) | Regression test that currently fails 21/21 (see §3.1); it must be rewritten before it can be cited as evidence |
| `backend/docs/phpunit.xml` | `force="true"` on env entries (already set in Phase 0) |

No runtime database migration or schema change. No `$hidden` modification. No client-side change.

---

## 5. What was NOT changed (and why)

| Item | Reason |
|---|---|
| `$hidden` on `User` model | A denylist; a future column would leak. The allowlist resource is the control. |
| Frontend `dangerouslySetInnerHTML` | Already absent; React escapes all text nodes. |
| `User::$hidden` or `$fillable` expansion | Would expose more data, not less. |
| Any business rule that names are plain text by fiat | The rule is a **validation gate**, not a belief statement. Legitimate Arabic/English/punctuation is preserved; markup is rejected with 422. |
| `$_POST` / raw input anywhere else | Only the five explicitly listed request classes were modified; console commands and CLI seeds were not touched because they are operator‑run, not API‑driven. |

---

## 6. Residual risk and out-of-scope items

| Risk | Severity | Note |
|---|---|---|
| Pre-existing rows that already contain `<` / `>` in `users.name` | Medium | The approval path now re-validates (§2.4), so no new markup reaches `users.name` through it. Rows stored before the rule existed are not repaired; a data scan/repair is still required. |
| `javascript:alert(1)` accepted as a name | Low | The policy explicitly permits `javascript:` and similar strings because they contain no markup delimiters and React renders them as inert text. The safety net is output encoding, not input filtering. |
| `POST /church-applications` (public, unauthenticated) | Medium | `church_name`, `priest_name`, `main_servant_name` are validated with `NotPlaceholder` only, and `main_servant_name` is written into `users.name` at application creation (`ChurchApplicationService::createNew()`, and again on approval). **Open — not fixed in this campaign.** |
| Membership-request approval | Medium | `MembershipRequestSubmitRequest` validates `name`/`address` with `NotPlaceholder` only; `MembershipRequestService::approve()` writes `$request->name` into `users.name`. |
| Stage / class create-update | Medium | `StoreStageRequest`, `UpdateStageRequest`, `StoreClasseRequest`, `UpdateClasseRequest` use `NotPlaceholder` only; class `description` is also unguarded. |
| Event, speaker, session, bus | Medium | `EventRequest` (`name`, unbounded `description`), `StoreEventSpeakerRequest` (`name`, `title`, `bio`), `StoreEventSessionRequest` (`title`, `speaker_name`, `description`), `StoreEventBusRequest` (`driver_name`, `coordinator_name`) use `max:`/`nullable` only. |
| Attendance contexts | Medium | `StoreAttendanceContextRequest` validates `name`/`name_ar` with `NotPlaceholder` only. |
| Endpoint regression evidence | High | No test in the suite **passes** while proving 422-on-markup. Six markup data sets do execute a real 422 (§3.1), but the same test then fails its message assertion, so the file is red 21/21. |
| `UpdateOwnProfileRequest::authorize()` excludes members entirely | Outside Phases 0–6; will be raised as a separate question if changed |

---

## 7. Phase gate

Phase 3 is **PARTIALLY_VERIFIED**:

- [x] `HtmlSanitize` rewritten to actually enforce rejection (was previously a no-op)
- [x] `PlainText::isValid()` shared predicate added and verified by direct execution
- [x] Rule present in the five user-facing request classes (`CreateUserRequest`, `UpdateUserRequest`, `RegisterRequest`, `StoreProfileUpdateRequest`, `UpdateOwnProfileRequest`)
- [x] No silent rewriting; Arabic/English/punctuation preserved
- [x] Approval service re-check — **present and verified by source inspection 2026-12-15** (§2.4)
- [ ] Endpoint regression evidence — `UserNameXssTest` still fails 21/21 (see §3.1); six markup rows execute a real 422, so the rule works, but the test must be rewritten before it can be cited as green coverage
- [ ] Complete name-write inventory — church application, membership approval, stage/class/event/speaker/session/bus/attendance-context paths remain unfiltered (§6)
- [x] Existing full-suite baseline — re-executed 2026-12-15 on PostgreSQL (`1080 tests, 35 failures, 0 errors, 0 skipped, 4455 assertions`, exit 1; see `FINAL_INDEPENDENT_SECURITY_VERIFICATION_REPORT.md`)
- [x] Pint passes on new files
- [x] No database schema change, no migration

**Next:** rewrite `UserNameXssTest` against the current authorization model (roles,
message envelope, `javascript:` policy, control-character rows), then add
`HtmlSanitize` (or an equivalent policy) to the remaining write paths before
re-claiming completion.
