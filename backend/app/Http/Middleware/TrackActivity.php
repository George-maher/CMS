<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuthTokenService;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TrackActivity
{
    use ApiResponseTrait;

    public function __construct(
        private readonly AuthTokenService $authTokenService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user) {
            $cacheKey = 'user-last-active-'.$user->id;
            $lastActivity = Cache::get($cacheKey);

            /** @var int $inactivityLimit */
            $inactivityLimit = config('session.inactivity_timeout', 60);

            if ($lastActivity instanceof Carbon && now()->diffInMinutes($lastActivity) > $inactivityLimit) {
                $this->authTokenService->revokeCurrentAccessToken($user->currentAccessToken(), 'inactivity_timeout');

                return $this->unauthorized('Session expired due to inactivity. Please log in again.');
            }

            Cache::put($cacheKey, now(), now()->addMinutes($inactivityLimit * 2));
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
