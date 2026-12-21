<?php

namespace App\Http\Controllers\Api;

use App\Contracts\AttendanceContextServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAttendanceContextRequest;
use App\Models\AttendanceContext;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceContextController extends Controller
{
    public function __construct(
        private readonly AttendanceContextServiceInterface $contextService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AttendanceContext::class);

        $result = $this->contextService->list(
            perPage: $request->integer('per_page', 15),
        );

        return $this->success($result['data'], 'Success.', 200, $result['meta']);
    }

    public function active(): JsonResponse
    {
        return $this->respondWithPayload($this->contextService->listActive());
    }

    public function store(StoreAttendanceContextRequest $request): JsonResponse
    {
        $this->authorize('create', AttendanceContext::class);

        /** @var User $user */
        $user = $request->user();
        /** @var int $creatorId */
        $creatorId = $user->id;

        $result = $this->contextService->create(
            data: $request->validated(),
            creatorId: $creatorId,
        );

        return $this->created($result['data'], 'Attendance context created successfully.');
    }

    public function show(int $id): JsonResponse
    {
        $context = AttendanceContext::findOrFail($id);
        $this->authorize('view', $context);

        $result = $this->contextService->findById($id);

        if (! $result) {
            return $this->notFound('Attendance context not found.');
        }

        return $this->respondWithPayload($result);
    }

    public function update(StoreAttendanceContextRequest $request, int $id): JsonResponse
    {
        $context = AttendanceContext::findOrFail($id);
        $this->authorize('update', $context);

        /** @var User $user */
        $user = $request->user();
        $result = $this->contextService->update(
            id: $id,
            data: $request->validated(),
            updaterId: $user->id,
        );

        return $this->success($result['data'], 'Attendance context updated successfully.', 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $context = AttendanceContext::findOrFail($id);
        $this->authorize('delete', $context);

        $this->contextService->delete($id);

        return $this->success(null, 'Attendance context deleted successfully.');
    }

    public function toggleActive(int $id): JsonResponse
    {
        $context = AttendanceContext::findOrFail($id);
        $this->authorize('toggleActive', $context);

        /** @var User $user */
        $user = request()->user();
        $result = $this->contextService->update(
            id: $id,
            data: ['is_active' => ! $context->is_active],
            updaterId: $user->id,
        );

        $fresh = $context->fresh();
        $status = $fresh !== null && $fresh->is_active ? 'activated' : 'archived';

        return $this->success($result['data'], "Attendance context {$status} successfully.", 200);
    }
}
