<?php

namespace App\Http\Controllers\Api;

use App\Contracts\AuditServiceInterface;
use App\Contracts\ProfileUpdateRequestServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveProfileUpdateRequest;
use App\Http\Requests\RejectProfileUpdateRequest;
use App\Http\Requests\StoreProfileUpdateRequest;
use App\Http\Requests\UpdateOwnProfileRequest;
use App\Http\Resources\ProfileUpdateRequestResource;
use App\Models\ProfileUpdateRequest;
use App\Models\Scopes\UserTenantScope;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ProfileUpdateRequestController extends Controller
{
    public function __construct(
        private readonly ProfileUpdateRequestServiceInterface $profileUpdateRequestService,
        private readonly AuditServiceInterface $auditService,
    ) {}

    /**
     * Admin/Servant: Update own profile directly.
     */
    public function updateOwnProfile(UpdateOwnProfileRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $oldValues = [];
        $newValues = [];

        // Capture changes
        foreach ($validated as $field => $value) {
            $oldValues[$field] = $user->{$field};
            $newValues[$field] = $value;
        }

        // Validate email uniqueness. Email is globally unique, so the check
        // must see users in every church — the tenant scope would otherwise
        // let a duplicate through validation and fail on the unique index.
        if (isset($validated['email']) && $validated['email'] !== $user->email) {
            $emailExists = User::withoutGlobalScope(UserTenantScope::class)
                ->where('email', $validated['email'])
                ->where('id', '!=', $user->id)
                ->exists();
            if ($emailExists) {
                throw ValidationException::withMessages([
                    'email' => [__('profile_update_requests.email_taken')],
                ]);
            }
        }

        // Validate phone uniqueness. Phone is globally unique for the same
        // reason email is, so the tenant scope must be dropped here.
        if (isset($validated['phone']) && $validated['phone'] !== ($user->phone ?? '')) {
            $phoneExists = User::withoutGlobalScope(UserTenantScope::class)
                ->where('phone', $validated['phone'])
                ->where('id', '!=', $user->id)
                ->exists();
            if ($phoneExists) {
                throw ValidationException::withMessages([
                    'phone' => [__('profile_update_requests.phone_taken')],
                ]);
            }
        }

        $user->forceFill($validated)->save();

        $this->auditService->log(
            action: 'profile_updated',
            resourceType: User::class,
            resourceId: $user->id,
            oldValues: $oldValues,
            newValues: $newValues,
            userId: $user->id,
            churchId: $user->church_id,
        );

        Log::info('Profile updated directly', [
            'user_id' => $user->id,
            'fields' => array_keys($newValues),
        ]);

        return $this->success(null, __('profile_update_requests.updated'));
    }

    /**
     * Member: Submit a profile update request.
     */
    public function store(StoreProfileUpdateRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var int $userId */
        $userId = $user->id;
        $result = $this->profileUpdateRequestService->submitRequest($userId, $validated);

        return $this->success(new ProfileUpdateRequestResource($result['request']), $result['message'], 200);
    }

    /**
     * Member: List their own requests.
     */
    public function myRequests(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = min($request->integer('per_page', 15), 100);
        /** @var array<string, mixed> $filters */
        $filters = array_filter($request->only('status'));

        /** @var int $userId */
        $userId = $user->id;
        $result = $this->profileUpdateRequestService->listRequestsForMember(
            $userId,
            $perPage,
            $filters,
        );

        return $this->success(ProfileUpdateRequestResource::collection($result['data']), 'Success.', 200, $result['meta']);
    }

    /**
     * Admin/Servant: List pending profile update requests.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $churchId */
        $churchId = $user->church_id;
        $perPage = min($request->integer('per_page', 15), 100);
        /** @var array<string, mixed> $filters */
        $filters = array_filter($request->only('status'));

        if ($user->isServant()) {
            /** @var int $servantId */
            $servantId = $user->id;
            $result = $this->profileUpdateRequestService->listRequestsForServant(
                $servantId,
                $perPage,
                $filters,
            );
        } elseif ($user->isStageAdmin()) {
            $result = $this->profileUpdateRequestService->listRequestsForStageAdmin(
                $user,
                $perPage,
                $filters,
            );
        } else {
            $result = $this->profileUpdateRequestService->listRequestsForAdmin(
                $churchId,
                $perPage,
                $filters,
            );
        }

        return $this->success(ProfileUpdateRequestResource::collection($result['data']), 'Success.', 200, $result['meta']);
    }

    /**
     * Admin/Servant: View a single request.
     */
    public function show(int $id): JsonResponse
    {
        /** @var User $user */
        $user = request()->user();
        /** @var int $churchId */
        $churchId = $user->church_id;

        $requestModel = $this->profileUpdateRequestService->findById($id, $churchId);

        if (! $requestModel) {
            return $this->notFound('Not found.');
        }

        if (! $user->can('view', $requestModel)) {
            return $this->forbidden('Unauthorized.');
        }

        return $this->success(new ProfileUpdateRequestResource($requestModel));
    }

    /**
     * Admin/Servant: Approve a profile update request.
     */
    public function approve(int $id, ApproveProfileUpdateRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requestModel = ProfileUpdateRequest::find($id);

        if (! $requestModel) {
            return $this->notFound('Not found.');
        }

        if (! $user->can('approve', $requestModel)) {
            return $this->forbidden('Unauthorized.');
        }

        /** @var int $reviewerId */
        $reviewerId = $user->id;
        $result = $this->profileUpdateRequestService->approve($id, $reviewerId);

        return $this->success(new ProfileUpdateRequestResource($result['request']), $result['message'], 200);
    }

    /**
     * Admin/Servant: Reject a profile update request.
     */
    public function reject(int $id, RejectProfileUpdateRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $requestModel = ProfileUpdateRequest::find($id);

        if (! $requestModel) {
            return $this->notFound('Not found.');
        }

        if (! $user->can('reject', $requestModel)) {
            return $this->forbidden('Unauthorized.');
        }

        /** @var string $reason */
        $reason = $request->input('reason');
        /** @var int $reviewerId */
        $reviewerId = $user->id;
        $result = $this->profileUpdateRequestService->reject($id, $reviewerId, $reason);

        return $this->success(new ProfileUpdateRequestResource($result['request']), $result['message'], 200);
    }
}
