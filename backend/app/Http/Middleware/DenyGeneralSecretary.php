<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Server-side gate that keeps the General Secretary (`admin` /
 * `assistant_admin`) out of features the frontend also hides from them:
 * feedback management, attendance absent-members, leaderboards, daily
 * verses and related read endpoints.
 *
 * Frontend visibility is UX only; this middleware is the actual boundary.
 */
class DenyGeneralSecretary
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user !== null && $user->isAdminOrAssistantAdmin()) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
