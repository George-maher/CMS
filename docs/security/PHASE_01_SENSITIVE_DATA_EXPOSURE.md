# Phase 1 — Sensitive Data Exposure and API Response Security

**Project:** Church Management System
**Date:** 2026-12-12
**Phase status:** **VERIFIED COMPLETE**
**Finding:** RV-2 / A-4 — stage-tier users received raw Eloquent user models.

---

## 1. Vulnerability

`GET /api/v1/users/servants` had two response contracts:

| Actor | Branch | Serializer | Payload |
|---|---|---|---|
| Church admin (`admin`) | `UserService::servants()` | `UserResource::collection()` | allowlisted fields |
| Stage admin (`stage_admin`), Assistant Admin (`assistant_admin`), Stage Secretary | inline query in `UserController::servants()` | **raw `User` models** | every column not in `$hidden` |

`User::$hidden` contains only `password` and `remember_token`. A raw model
therefore serialised, among others:

`attendance_qr_token`, `email_verification_token`, `email_verification_token_expires_at`,
`invite_id`, `church_application_id`, `scope`, `servant_id`, `member_address`.

The attendance QR token is a bearer secret: it is the value scanned to record
attendance. Leaking it to every stage admin (and, under the current
`isStageAdmin()` definition, to Assistant Admins and Stage Secretaries) is a
credential disclosure, not merely extra data.

**Root cause:** the branch was written against the model instead of the
resource. The two branches drifted because nothing asserted a shared contract.

---

## 2. Exploitation scenario

1. A Stage Admin authenticates normally.
2. `GET /api/v1/users/servants` returns the stage's servants, each including
   `attendance_qr_token` and `email_verification_token`.
3. The token can be replayed by anyone who obtains the response (logs, browser
   cache, a compromised low-privilege account) to mark attendance as that
   member, bypassing the physical QR hand-off.

The exposure is also a cross-context data leak: the same endpoint is documented
as the "eligible Responsible Servants" picker for events, which needs `id`,
`name` and little else.

---

## 3. Full response-path audit

Every path that serialises a `User` was traced. There is exactly one canonical
serializer, `App\Http\Resources\UserResource`, which is an explicit allowlist
(`attendance_qr_token` is emitted only when the authenticated user is the
subject, via `when($authUser?->id === $this->id, …)`).

| Endpoint | Serializer | Verdict |
|---|---|---|
| `GET /users` | `UserService::listUsers()` → `UserResource::collection` | safe |
| `GET /users/{id}` | `UserService::findById()` → `UserResource` | safe |
| `POST /users`, `PUT/PATCH /users/{id}` | `UserService::create/update` → `UserResource` | safe |
| `GET /users/servants` (church branch) | `UserResource::collection` | safe |
| **`GET /users/servants` (stage branch)** | **raw `User` models** | **fixed in this phase** |
| `GET /users/members`, `/users/members/{servantId}`, `/users/member-detail/{id}` | `UserService::getMembers` → `UserResource` | safe |
| `GET /auth/me`, login, register, invite acceptance | `UserResource` | safe |
| Attendance scan / search / context endpoints | `UserResource` | safe |
| Class members/servants and class assignment endpoints | `ClasseService` → `UserResource` | safe |
| `GET /structure/my-class-servants` | explicit `get(['id','name','email','phone'])` | safe (no secret columns); its HTTP 500 is Phase 5 |
| Event analytics viewers | explicit `map()` of `id, name, member_id, classe` | safe |
| Profile update requests | `ProfileUpdateRequestResource` | safe |
| `app/Http/Controllers/Api/UserController.php` | raw models | **unrouted dead code** — see §7 |

No `toArray()`-on-model responses, no `User::all()` serialisation and no
unfiltered nested user relation were found in the routed application.

---

## 4. Fix

`backend/app/Modules/User/Controllers/UserController.php`

```php
-            return $this->success($servants);
+            return $this->success(UserResource::collection($servants));
```

plus the corresponding `use App\Http\Resources\UserResource;` import.

That is the entire production change. The choreography is unchanged: the same
query, the same ordering, the same `data` envelope, the same authorization
branch. Only the serialisation contract is unified, so the stage branch now
returns exactly the field set the church branch already returned.

No new permission, no change to `$hidden` (which would have been a false fix —
`$hidden` is a denylist, and a future column would leak by default), and no
change to the roles that may call the endpoint (that is Phase 2's subject).

---

## 5. Tests

### 5.1 New regression test (written first, failed, then passed)

`backend/tests/Feature/UserServantsResponseContractTest.php`

- `test_stage_scoped_servants_payload_contains_no_secret_user_columns`
  - fixture: church, stage, stage admin bound to that stage, servant in the
    stage with a real `attendance_qr_token` and `email_verification_token`.
  - asserts the response is `200`, contains the servant, and that **none** of
    `password`, `remember_token`, `attendance_qr_token`,
    `email_verification_token`, `email_verification_token_expires_at`,
    `invite_id`, `church_application_id` is present — by **key name**, so a
    null column still counts as a leak — and that the token value does not
    appear anywhere in the body.
- `test_church_and_stage_scoped_payloads_share_the_same_contract`
  - asserts `array_keys()` of the church-branch row and the stage-branch row are
    identical for the same target, so the drift cannot silently return.

**Red (before the fix):**

```
Tests: 2 failed (11 assertions)
```

The failure diff enumerated the raw columns, including
`attendance_qr_token`, `email_verification_token`, `invite_id` and
`church_application_id`.

**Green (after the fix):** included in §5.2.

### 5.2 Targeted suite

```
docker exec -e DB_DATABASE=church_management_test -e CACHE_STORE=array \
  church_app php artisan test \
  tests/Feature/UserServantsResponseContractTest.php \
  tests/Feature/ServantListTest.php \
  tests/Feature/UserResourceContractTest.php
```

```
PASS  UserServantsResponseContractTest   (2 tests)
PASS  ServantListTest                    (5 tests — admin/tenant/active/role gates unchanged)
PASS  UserResourceContractTest           (5 tests — single serializer, /auth/me ≡ /users/{id})
Tests: 12 passed (39 assertions)
Duration: 24.17s
EXIT=0
```

`ServantListTest` passing is the regression evidence that the stage→resource
swap did not change who may call the endpoint or which servants are returned.

**Reading the number (clarified 2026-12-13):** `12 passed (39 assertions)` means
**12 tests / 39 assertions, all passing** — not "12 of 39 assertions". The 39
assertions break down as 17 (`UserServantsResponseContractTest`), 11
(`ServantListTest`) and 11 (`UserResourceContractTest`).

**Coverage scope:** automated secret-column absence is asserted only for
`GET /users/servants`, together with the church-vs-stage contract comparison.
`GET /users/{id}` and `GET /auth/me` are asserted for contract identity, not for
secret absence across roles. Every other row of the §3 audit table is **source
inspection**, not an executed test.

---

## 6. Rollback and compatibility

- Response **shape** for the stage branch changes: keys that were leaked are
  gone. That is the intended breaking change; no legitimate client field was
  removed from the church branch, and the frontend consumes the same shape from
  both (the GS branch already returned it).
- The endpoint's authorization and filtering are untouched: `stage_id` match
  plus `class_servant` pivot match.
- Reverting the single `return` line restores the previous behaviour if needed.

---

## 7. Residual risk and out-of-scope items

| Item | Assessment |
|---|---|
| `app/Http/Controllers/Api/UserController.php` still returns raw `User` models | **Unrouted dead code**: no `use` import in `routes/`, no class reference anywhere in `app/`, `routes/` or `tests/` (verified). It cannot expose data today, but it is a landmine for the next developer. It was **not deleted** in this phase because removing tracked user code is outside the phase scope and needs an explicit decision. Recommended: delete in a cleanup change. |
| `GET /structure/my-class-servants` returns `email` and `phone` | Explicit allowlist, and the endpoint's purpose is exactly "show my class servants' contact details". PII is appropriate here; its 500 is Phase 5. |
| `attendance_qr_token` visible to self | Intended: the member's own QR must be renderable. `UserResource` restricts it to the subject. |
| `$hidden` remains a denylist | Not relied on; the allowlist resource is the control. |

---

## 8. Phase gate

Phase 1 is **VERIFIED COMPLETE**:

- [x] All User response paths traced
- [x] Root cause identified (raw model on one branch)
- [x] Regression test reproduced the exposure before the fix
- [x] Minimal fix applied (allowlisted resource on both branches)
- [x] Secret columns absent by key name and by value
- [x] Both branches return an identical contract
- [x] No authorization or filtering regression
- [x] Debt (dead legacy controller) documented rather than silently changed

**Next:** Phase 3 — Stored XSS write-path and render-path protection
(Phase 2 is sequenced after the behavior-only phases, per the approved plan).
