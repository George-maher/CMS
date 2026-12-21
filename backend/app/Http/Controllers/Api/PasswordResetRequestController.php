<?php

namespace App\Http\Controllers\Api;

use App\Contracts\PasswordResetRequestServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApprovePasswordResetRequest;
use App\Http\Requests\RejectPasswordResetRequest;
use App\Http\Requests\ResetPasswordByAdminRequest;
use App\Http\Requests\SubmitPasswordResetRequest;
use App\Http\Resources\PasswordResetRequestResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PasswordResetRequestController extends Controller
{
    public function __construct(
        private readonly PasswordResetRequestServiceInterface $passwordResetRequestService,
    ) {}

    public function submit(SubmitPasswordResetRequest $request): JsonResponse
    {
        $result = $this->passwordResetRequestService->submitRequest($request->validated());

        return $this->success(null, $result['message']);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $churchId */
        $churchId = $user->church_id;

        $perPage = min($request->integer('per_page', 15), 100);
        /** @var array<string, mixed> $filters */
        $filters = array_filter($request->only('status'));

        $result = $this->passwordResetRequestService->listRequests(
            $churchId,
            $perPage,
            $filters,
        );

        return $this->success(PasswordResetRequestResource::collection($result['data']), 'Success.', 200, $result['meta']);
    }

    public function show(int $id): JsonResponse
    {
        /** @var User $user */
        $user = request()->user();
        /** @var int $churchId */
        $churchId = $user->church_id;
        $request = $this->passwordResetRequestService->findById($id, $churchId);

        if (! $request) {
            return $this->notFound('Not found.');
        }

        Gate::authorize('view', $request);

        return $this->success(new PasswordResetRequestResource($request));
    }

    public function approve(int $id, ApprovePasswordResetRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userChurchId */
        $userChurchId = $user->church_id;
        $resetRequest = $this->passwordResetRequestService->findById($id, $userChurchId);

        if (! $resetRequest) {
            return $this->notFound('Not found.');
        }

        Gate::authorize('approve', $resetRequest);

        /** @var int $adminId */
        $adminId = $user->id;
        $result = $this->passwordResetRequestService->approve($id, $adminId);

        return $this->success(null, $result['message']);
    }

    public function reject(int $id, RejectPasswordResetRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userChurchId */
        $userChurchId = $user->church_id;
        $resetRequest = $this->passwordResetRequestService->findById($id, $userChurchId);

        if (! $resetRequest) {
            return $this->notFound('Not found.');
        }

        Gate::authorize('reject', $resetRequest);

        /** @var string $reason */
        $reason = $request->input('reason');
        /** @var int $adminId */
        $adminId = $user->id;
        $result = $this->passwordResetRequestService->reject(
            $id,
            $adminId,
            $reason,
        );

        return $this->success(null, $result['message']);
    }

    /**
     * Church Admin sets a brand-new password for an approved request.
     * The password is hashed server-side and never returned or logged.
     */
    public function resetPassword(int $id, ResetPasswordByAdminRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userChurchId */
        $userChurchId = $user->church_id;
        $resetRequest = $this->passwordResetRequestService->findById($id, $userChurchId);

        if (! $resetRequest) {
            return $this->notFound('Not found.');
        }

        Gate::authorize('resetPassword', $resetRequest);

        /** @var int $adminId */
        $adminId = $user->id;
        /** @var string $password */
        $password = $request->input('password');
        $result = $this->passwordResetRequestService->resetPassword(
            $id,
            $adminId,
            $password,
        );

        return $this->success(null, $result['message']);
    }
}
