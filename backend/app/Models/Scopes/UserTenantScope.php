<?php

namespace App\Models\Scopes;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Tenant scope for the `users` table (audit `SEC-2`).
 *
 * `ChurchScope` cannot be reused as-is. It fails closed with `1 = 0` for every
 * unauthenticated request that has a route, which would make login,
 * registration, password reset, email verification and public invite
 * acceptance return no rows at all. Those flows legitimately resolve a user by
 * email or token before any principal exists.
 *
 * This scope therefore filters only when a principal has already been resolved:
 *
 *   - no resolved actor  -> no filter (public token/credential flows);
 *   - platform admin     -> no filter (intentional global visibility);
 *   - actor with church  -> filter to that church;
 *   - actor without one  -> `church_id = 0`, i.e. fail closed.
 *
 * `Auth::hasUser()` is used rather than `Auth::user()` on purpose. During
 * Sanctum token resolution the guard is still resolving the principal, and
 * calling `Auth::user()` from inside a query that the guard itself issued would
 * recurse forever. `hasUser()` only reports whether a user is already attached,
 * so the guard's own lookup stays unscoped while every later query is scoped.
 *
 * Cross-tenant reads that are genuinely required (global email/phone
 * uniqueness, invite creator lookup before the tenant is known) must opt out
 * explicitly with `withoutGlobalScope(UserTenantScope::class)`.
 */
class UserTenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Auth::hasUser()) {
            return;
        }

        /** @var User|null $actor */
        $actor = Auth::user();

        if ($actor === null || $actor->role === UserRole::PlatformAdmin) {
            return;
        }

        $churchId = $actor->church_id;

        if ($churchId === null) {
            // `church_id` is a serial starting at 1, so 0 can never match a
            // real tenant and is a safe "no tenant" marker.
            $builder->where($model->getTable().'.church_id', 0);

            return;
        }

        $builder->where($model->getTable().'.church_id', (int) $churchId);
    }
}
