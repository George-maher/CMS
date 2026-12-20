<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Server-side gate that keeps the General Secretary (`admin`)
 * out of features the frontend also hides from them:
 * feedback management, attendance absent-members, leaderboards, daily
 * verses and related read endpoints.
 *
 * Note: This middleware denies access to users with the `admin` role.
 * Assistant General Secretaries and Assistant Stage Admins are NOT
 * denied by this middleware, as they have explicitly delegated permissions
 * and restricted scope rather than General Secretary authority.
 *
 * Frontend visibility is UX only; this middleware is the actual boundary.
 */
class DenyGeneralSecretary
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        // Only deny users with the admin role (General Secretary)
        // Assistant types have restricted scope and explicit delegation,
        // not principal-level authority
        if ($user !== null && $user->isAdmin()) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
