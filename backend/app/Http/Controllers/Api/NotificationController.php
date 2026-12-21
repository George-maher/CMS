<?php

namespace App\Http\Controllers\Api;

use App\Contracts\NotificationServiceInterface;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationServiceInterface $notificationService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userId */
        $userId = $user->id;

        $result = $this->notificationService->listForUser(
            userId: $userId,
            perPage: $request->integer('per_page', 15),
        );

        return $this->respondWithPayload($result);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userId */
        $userId = $user->id;

        $count = $this->notificationService->unreadCount($userId);

        return $this->success(['unread_count' => $count]);
    }

    public function markAsRead(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userId */
        $userId = $user->id;

        $this->notificationService->markAsRead($id, $userId);

        return $this->success(null, 'Notification marked as read.');
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userId */
        $userId = $user->id;

        $this->notificationService->markAllAsRead($userId);

        return $this->success(null, 'All notifications marked as read.');
    }
}
