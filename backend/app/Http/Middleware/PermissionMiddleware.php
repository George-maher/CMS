<?php

namespace App\Http\Middleware;

use App\Models\Permission;
use App\Models\User;
use App\Traits\ApiResponseTrait;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PermissionMiddleware
{
    use ApiResponseTrait;

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->unauthorized();
        }

        /** @var User $user */
        $requiredPermissions = [];
        foreach ($permissions as $perm) {
            foreach (explode(',', $perm) as $p) {
                $requiredPermissions[] = trim($p);
            }
        }

        if (empty($requiredPermissions)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        foreach ($requiredPermissions as $permission) {
            if (Permission::userHasPermission($user, $permission)) {

                /** @var Response $response */
                $response = $next($request);

                return $response;
            }
        }

        return $this->forbidden('Forbidden. You do not have the required permission.');
    }
}
