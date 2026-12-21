<?php

namespace App\Http\Controllers\Api;

use App\Contracts\AuthServiceInterface;
use App\Contracts\EmailVerificationServiceInterface;
use App\Contracts\FileUploadServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RefreshTokenRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthServiceInterface $authService,
        private readonly EmailVerificationServiceInterface $emailVerificationService,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login($request->validated(), $this->sessionMetadata($request));

        /** @var string|null $applicationStatus */
        $applicationStatus = $result['application_status'] ?? null;

        return $this->success(array_merge([
            'user' => new UserResource($result['user']),
            'application_status' => $applicationStatus,
            'rejection_reason' => $result['rejection_reason'] ?? null,
            'access_state' => in_array($applicationStatus, ['pending', 'rejected'], true) ? 'restricted' : 'full',
        ], $this->tokenPayload($result)), __('auth.login_success'), 200);
    }

    public function platformLogin(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->platformLogin($request->validated(), $this->sessionMetadata($request));

        return $this->success(array_merge([
            'user' => new UserResource($result['user']),
        ], $this->tokenPayload($result)), 'Platform admin login successful.', 200);
    }

    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        $validated = $request->validated();
        /** @var string $refreshToken */
        $refreshToken = $validated['refresh_token'];

        $result = $this->authService->refresh($refreshToken, [
            'ip_address' => $request->ip(),
            'user_agent' => $this->truncateUserAgent($request->userAgent()),
        ]);

        return $this->success(array_merge([
            'user' => new UserResource($result['user']),
        ], $this->tokenPayload($result)), __('auth.refresh_success'), 200);
    }

    public function sessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success([
            'sessions' => $this->authService->listSessions($user),
        ], __('auth.sessions_retrieved'));
    }

    public function revokeSession(Request $request, int $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->authService->revokeSession($user, $sessionId)) {
            return $this->notFound(__('auth.session_not_found'), 'SESSION_NOT_FOUND');
        }

        return $this->success(null, __('auth.session_revoked'));
    }

    public function revokeAllSessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $revoked = $this->authService->revokeAllSessions($user);

        return $this->success(['revoked_count' => $revoked], __('auth.sessions_revoked'));
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authService->logout($user);

        return $this->success(null, 'Logged out successfully.');
    }

    /**
     * Extract the token fields shared by login, platform login and refresh.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function tokenPayload(array $result): array
    {
        return [
            'token' => $result['token'],
            'token_type' => $result['token_type'],
            'expires_in' => $result['expires_in'],
            'expires_at' => $result['expires_at'],
            'refresh_token' => $result['refresh_token'],
            'refresh_expires_at' => $result['refresh_expires_at'],
            'session_id' => $result['session_id'],
        ];
    }

    /** @return array{device_name: string|null, ip_address: string|null, user_agent: string|null} */
    private function sessionMetadata(Request $request): array
    {
        $rawDevice = $request->input('device_name');
        $deviceName = is_string($rawDevice) ? trim($rawDevice) : '';
        if ($deviceName === '') {
            $deviceName = null;
        } else {
            $deviceName = mb_substr($deviceName, 0, 255);
        }

        return [
            'device_name' => $deviceName,
            'ip_address' => $request->ip(),
            'user_agent' => $this->truncateUserAgent($request->userAgent()),
        ];
    }

    private function truncateUserAgent(?string $userAgent): ?string
    {
        return $userAgent === null ? null : mb_substr($userAgent, 0, 1024);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $fileUploadService = app(FileUploadServiceInterface::class);
        $avatarKey = null;

        if ($request->hasFile('avatar')) {
            /** @var UploadedFile $avatar */
            $avatar = $request->file('avatar');

            try {
                // Store first, then let the service bind the resulting key to
                // the account it creates inside its own transaction.
                $avatarKey = $fileUploadService->uploadProfileImage($avatar);
                $data['avatar'] = $avatarKey;
            } catch (Throwable $e) {
                Log::error('Profile image upload failed during registration', [
                    'error' => $e->getMessage(),
                ]);

                throw ValidationException::withMessages([
                    'avatar' => [__('auth.avatar_upload_failed')],
                ]);
            }
        }

        try {
            $result = $this->authService->register($data);
        } catch (Throwable $e) {
            // The account was not created (expired invite, duplicate email,
            // storage/database failure): never leave the uploaded photo
            // orphaned in the profiles bucket.
            if ($avatarKey !== null) {
                $fileUploadService->delete($avatarKey);
            }

            throw $e;
        }

        return $this->created(['user' => new UserResource($result['user'])], $result['message']);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $result = $this->authService->getAuthenticatedUser($user);

        return $this->success(['user' => new UserResource($result['user'])]);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'email' => ['required', 'email'],
        ]);

        /** @var string $email */
        $email = $request->input('email');
        /** @var string $rawToken */
        $rawToken = $request->input('token');

        $outcome = $this->emailVerificationService->verify($email, $rawToken);

        if (! $outcome->isVerified()) {
            return $this->verificationFailed();
        }

        return $this->respondWithPayload([
            'success' => true,
            'message' => __('auth.verification_succeeded'),
            'code' => 'VERIFIED',
        ]);
    }

    /**
     * The single, indistinguishable failure response.
     *
     * Unknown address, wrong token and already-verified account must all be
     * reported identically, otherwise this endpoint becomes an account
     * enumeration oracle.
     */
    private function verificationFailed(): JsonResponse
    {
        return $this->error(__('auth.verification_failed'), 400, null, 'VERIFICATION_FAILED');
    }

    /**
     * Resend a verification link to an arbitrary address.
     *
     * Always answers with the same body and status, whatever happened, so the
     * endpoint cannot be used to discover which addresses have accounts.
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        /** @var string $email */
        $email = $request->input('email');

        // Any dispatch outcome (unknown address, already verified, refused
        // transport, transport failure) is intentionally discarded: the response
        // must not reflect it.
        $this->emailVerificationService->resendForEmail($email);

        return $this->success(null, __('auth.verification_resent'));
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        /** @var array<string, mixed> $data */
        $data = $request->only('email');
        $result = $this->authService->forgotPassword($data);

        return $this->success(null, $result['message']);
    }
}
