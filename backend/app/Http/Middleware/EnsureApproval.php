<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Traits\ApiResponseTrait;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApproval
{
    use ApiResponseTrait;

    /**
     * Endpoints a pending/rejected applicant may reach with their authenticated
     * token. Everything else is strictly forbidden until the application is
     * approved — enforced here server-side, never only in the frontend.
     *
     * @var array<int, string>
     */
    private const RESTRICTED_ACCESS_WHITELIST = [
        'api/v1/auth/me',
        'api/v1/auth/logout',
        'api/v1/auth/sessions',
        'api/v1/auth/sessions/*',
        'api/v1/application/status',
        'api/v1/pending/status',
        'api/v1/profile-update-requests',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->unauthorized();
        }

        /** @var User $user */
        if ($user->isApproved()) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        foreach (self::RESTRICTED_ACCESS_WHITELIST as $path) {
            if ($request->is($path)) {
                /** @var Response $response */
                $response = $next($request);

                return $response;
            }
        }

        return $this->forbidden(
            'Your account is pending approval. You cannot access this resource until your application is approved.',
            'APPLICATION_PENDING',
        );
    }
}
