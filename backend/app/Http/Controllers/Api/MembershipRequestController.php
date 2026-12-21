<?php

namespace App\Http\Controllers\Api;

use App\Contracts\MembershipRequestServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\MembershipRequestReviewRequest;
use App\Http\Requests\MembershipRequestSubmitRequest;
use App\Http\Resources\MembershipRequestResource;
use App\Models\Church;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class MembershipRequestController extends Controller
{
    public function __construct(
        private readonly MembershipRequestServiceInterface $membershipRequestService,
    ) {}

    public function store(MembershipRequestSubmitRequest $request): JsonResponse
    {
        /** @var int $churchId */
        $churchId = $request->input('church_id');
        $church = Church::find($churchId);

        if (! $church) {
            return $this->notFound('Church not found.');
        }

        $data = $request->validated();

        if ($request->hasFile('file')) {
            /** @var UploadedFile $uploadedFile */
            $uploadedFile = $request->file('file');
            $data['file'] = $uploadedFile;
        }

        $result = $this->membershipRequestService->submit(
            $data,
            $churchId,
        );

        return $this->created(new MembershipRequestResource($result['request']), $result['message']);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $churchId */
        $churchId = $user->church_id;

        /** @var array<string, mixed> $filters */
        $filters = $request->only(['status']);

        $result = $this->membershipRequestService->listRequests(
            churchId: $churchId,
            perPage: $request->integer('per_page', 15),
            filters: $filters,
        );

        return $this->success(MembershipRequestResource::collection($result['data']), 'Success.', 200, $result['meta']);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var int $churchId */
        $churchId = $user->church_id;
        $membershipRequest = $this->membershipRequestService->findById(
            id: $id,
            churchId: $churchId,
        );

        if (! $membershipRequest) {
            return $this->notFound('Request not found.');
        }

        return $this->success(new MembershipRequestResource($membershipRequest));
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        /** @var int $adminId */
        $adminId = $admin->id;
        $result = $this->membershipRequestService->approve(
            id: $id,
            adminId: $adminId,
        );

        return $this->success(null, $result['message']);
    }

    public function reject(MembershipRequestReviewRequest $request, int $id): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        /** @var int $adminId */
        $adminId = $admin->id;
        /** @var string $reason */
        $reason = $request->input('rejection_reason');
        $result = $this->membershipRequestService->reject(
            id: $id,
            adminId: $adminId,
            reason: $reason,
        );

        return $this->success(null, $result['message']);
    }
}
