# Authorization in this API

**Scope:** this document is the single answer to *"what stops this request?"*
for every route under `/api/v1`. It exists because the audit found four
coexisting authorization mechanisms (`SEC-4`) and no documented precedence.

The map is enforced, not aspirational: `tests/Feature/RouteAuthorizationCoverageTest.php`
fails the build when an authenticated route is guarded by no layer, when
`config/authorization.php` drifts from the route table, or when a permission
string is not a `PermissionKey` case.

---

## The three layers

| Order | Layer | Where | What it decides |
|---|---|---|---|
| 1 | **Route middleware** | `routes/api.php` | Coarse gate: is this role/permission/scope allowed to reach the controller at all? |
| 2 | **Policy / gate** | controller action | Object-level: may *this actor* act on *this specific row*? |
| 3 | **Service scoping** | service / repository | Tenant and ownership filter on the query itself. Never trusts an id from the client. |

**Precedence is top-down.** Middleware runs before the controller; a policy
runs before the service; the service filter runs before the row is returned.

### 1. Route middleware

| Alias | Class | Meaning |
|---|---|---|
| `role:` | `RoleMiddleware` | Exact role match. |
| `permission:` | `PermissionMiddleware` | At least one of the listed permission keys (comma = OR). |
| `event.scope` | `EnsureEventScope` | Event belongs to the caller's church/stage/class; foreign ids fall through to 404. |
| `deny.gs` | `DenyGeneralSecretary` | Blocks the general-secretary role from a route. |

Applied per route or per `Route::middleware([...])->group(...)`. Group-level
application is why the audit's source-text count (17) was far below the
runtime count: **177 of 214 authenticated routes** carry at least one of these
after group middleware is resolved.

### 2. Policies and gates

Used where the decision depends on the *object*, not just the role:
`AttendanceContextController`, `ClasseController`, `PasswordResetRequestController`,
`ProfileUpdateRequestController`, `StageController`.

### 3. Service scoping

The last line of defence, and the only one that protects a list endpoint from
an id that was never sent. Examples: `ChurchScope` on tenant models,
`ScopeResolver::canAccessUser()/canAccessStage()/allowedClassIds()`, and
own-row lookups such as `NotificationService::listForUser($userId)`.

**Never** trust `church_id`, `stage_id`, `class_id` or `user_id` from the
client. Resolve the actor from the token and pass that id down.

---

## Authenticated routes without route middleware

37 routes are intentionally not gated at the route layer because they operate
only on the caller's own data or on an object whose access is checked inside.
They are listed with their mechanism in `backend/config/authorization.php`
under `controller_scoped`.

Mechanism values:

| Value | Meaning |
|---|---|
| `self` | Uses an id from the token; accepts no other user id. |
| `tenant-scope` | Church-scoped query. |
| `object-scope` | `ScopeResolver` / policy check on the addressed object. |
| `policy` | Controller-level policy with a deliberate response shape (e.g. uniform 404). |
| `authenticated` | No target selector; a valid session is the only requirement. |

Adding a route without route middleware **requires** an entry here, otherwise
CI fails.

---

## Permission keys

`App\Enums\PermissionKey` is the only place a permission string is written as a
literal. It feeds:

- `Permission::defaultPermissions()` (label + group),
- `Permission::defaultRolePermissions()`,
- the `permission:` middleware in `routes/api.php`.

Adding a permission is a three-step change, all checked by the test:

1. add a case to `PermissionKey` (with `label()` and `group()`),
2. add it to the role defaults if any role should hold it by default,
3. use `PermissionKey::YourCase->value` in the route.

A route that references a string which is not a case fails
`test_every_route_permission_argument_is_a_permission_key`.

---

## Checklist for a new authenticated route

1. Prefer a `permission:`/`role:` middleware unless the route only reads the
   caller's own data.
2. If it takes an object id, constrain it in the service (`byChurch()`,
   `ScopeResolver`) and return 404 — not 403 — for a foreign id.
3. If it has no route middleware, add it to `config/authorization.php` with the
   real mechanism and a one-line note.
4. Run `php artisan test --filter=RouteAuthorizationCoverageTest`.
