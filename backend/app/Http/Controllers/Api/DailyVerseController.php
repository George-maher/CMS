<?php

namespace App\Http\Controllers\Api;

use App\Contracts\VerseServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreVerseRequest;
use App\Http\Requests\UpdateVerseRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DailyVerseController extends Controller
{
    public function __construct(
        private readonly VerseServiceInterface $verseService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var int $perPage */
        $perPage = $request->input('per_page', 15);
        $result = $this->verseService->list(
            perPage: $perPage,
        );

        return $this->success($result['data'], 'Success.', 200, $result['meta']);
    }

    public function store(StoreVerseRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $creatorId */
        $creatorId = $user->id;
        $result = $this->verseService->create(
            data: $request->validated(),
            creatorId: $creatorId,
        );

        return $this->created($result['data'], 'Verse created successfully.');
    }

    public function show(int $id): JsonResponse
    {
        $result = $this->verseService->findById($id);

        if (! $result) {
            return $this->notFound('Verse not found.');
        }

        return $this->respondWithPayload($result);
    }

    public function update(UpdateVerseRequest $request, int $id): JsonResponse
    {
        $result = $this->verseService->update($id, $request->validated());

        return $this->success($result['data'], 'Verse updated successfully.', 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->verseService->delete($id);

        return $this->success(null, 'Verse deleted successfully.');
    }

    public function activate(int $id): JsonResponse
    {
        $result = $this->verseService->activate($id);

        return $this->success($result['data'], 'Verse activated successfully.', 200);
    }

    public function getActive(): JsonResponse
    {
        $result = $this->verseService->getActive();

        if (! $result) {
            return $this->success(null);
        }

        return $this->respondWithPayload($result);
    }
}
