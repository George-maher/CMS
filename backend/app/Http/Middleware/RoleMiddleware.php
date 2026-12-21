<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Traits\ApiResponseTrait;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    use ApiResponseTrait;

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->unauthorized();
        }

        /** @var User $user */
        $allowedRoles = [];
        foreach ($roles as $role) {
            // Support comma-separated roles passed as single string: "admin,servant"
            foreach (explode(',', $role) as $r) {
                $allowedRoles[] = trim($r);
            }
        }

        if (! in_array($user->role->value, $allowedRoles, true)) {
            return $this->forbidden('Forbidden. You do not have the required role.');
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
