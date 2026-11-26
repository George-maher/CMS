<?php

namespace App\Http\Controllers\Api;

use App\Contracts\FeedbackServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\FeedbackRequest;
use App\Models\Feedback;
use App\Models\User;
use App\Services\FeedbackScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class FeedbackController extends Controller
{
    public function __construct(
        private readonly FeedbackServiceInterface $feedbackService,
        private readonly FeedbackScopeService $feedbackScope,
    ) {}

    public function submit(FeedbackRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int|null $userId */
        $userId = $user->id;

        $result = $this->feedbackService->submit(
            data: $request->validated(),
            userId: $userId,
            classYearId: $user->class_id
        );

        $msg = $request->boolean('is_anonymous')
            ? 'Feedback submitted anonymously.'
            : 'Feedback submitted successfully.';

        return response()->json([
            'message' => $msg,
            'data' => $result['data'],
        ], 201);
    }

    public function myFeedback(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $perPage */
        $perPage = $request->integer('per_page', 15);
        $result = $this->feedbackService->list(
            perPage: $perPage,
            filters: ['user_id' => $user->id],
        );

        return response()->json([
            'data' => $result['data'],
            'meta' => $result['meta'],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $filters */
        $filters = $request->only(['category', 'is_resolved', 'unresolved']);
        /** @var User $user */
        $user = $request->user();

        $scope = $this->feedbackScope->resolve($user);
        if ($scope['deny']) {
            return $this->emptyPage();
        }

        if ($scope['class_ids'] !== null) {
            $filters['class_year_ids'] = $scope['class_ids'];
        }
        if ($scope['stage_id'] !== null) {
            $filters['scope_stage_id'] = $scope['stage_id'];
        }

        $result = $this->feedbackService->list(
            perPage: $request->integer('per_page', 15),
            filters: $filters,
        );

        return response()->json([
            'data' => $result['data'],
            'meta' => $result['meta'],
            'unresolved_count' => $result['unresolved_count'],
        ]);
    }

    public function resolve(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->assertWithinScope($user, $id);

        $result = $this->feedbackService->markAsResolved($id);

        return response()->json($result);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $this->assertWithinScope($user, $id);

        /** @var int $userId */
        $userId = $user->id;
        $message = (string) $request->str('message');
        $result = $this->feedbackService->reply(
            feedbackId: $id,
            userId: $userId,
            message: $message,
        );

        return response()->json([
            'message' => 'Reply added successfully.',
            'data' => $result['data'],
        ]);
    }

    public function markSeen(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var int $userId */
        $userId = $user->id;
        $result = $this->feedbackService->markAsSeen($id, $userId);

        return response()->json($result);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $filters = ['id' => $id];

        $scope = $this->feedbackScope->resolve($user);
        if ($scope['deny']) {
            $this->throwNotFound();
        }

        if ($scope['class_ids'] !== null) {
            $filters['class_year_ids'] = $scope['class_ids'];
        }
        if ($scope['stage_id'] !== null) {
            $filters['scope_stage_id'] = $scope['stage_id'];
        }

        $result = $this->feedbackService->list(
            perPage: 1,
            filters: $filters,
        );

        /** @var Collection<int, mixed> $feedbackCollection */
        $feedbackCollection = $result['data'];
        $feedback = $feedbackCollection->first();
        if (! $feedback) {
            $this->throwNotFound();
        }

        return response()->json([
            'data' => $feedback,
        ]);
    }

    /**
     * Refuse a write (resolve/reply) on a record outside the actor's scope.
     *
     * The 422 validation shape is kept for backward compatibility with the
     * existing contract: a forbidden record and a missing one are
     * indistinguishable, so this cannot be used to enumerate feedback ids.
     */
    private function assertWithinScope(User $user, int $id): void
    {
        $feedback = Feedback::byChurch()->find($id);

        if (! $feedback || ! $this->feedbackScope->allows($user, $feedback)) {
            $this->throwNotFound();
        }
    }

    private function throwNotFound(): never
    {
        throw ValidationException::withMessages([
            'feedback' => ['Feedback not found.'],
        ]);
    }

    private function emptyPage(): JsonResponse
    {
        return response()->json([
            'data' => [],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0],
            'unresolved_count' => 0,
        ]);
    }
}
