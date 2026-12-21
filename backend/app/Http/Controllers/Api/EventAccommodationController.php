<?php

namespace App\Http\Controllers\Api;

use App\Contracts\EventAccommodationServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventRoomResource;
use App\Models\Event;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EventAccommodationController extends Controller
{
    public function __construct(
        private readonly EventAccommodationServiceInterface $accommodationService,
    ) {}

    public function dashboard(int $id): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        return $this->success($this->accommodationService->dashboard($event));
    }

    public function roomsIndex(Request $request, int $id): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var int $perPage */
        $perPage = $request->integer('per_page', 20);

        $paginator = $this->accommodationService->listRooms($event, $perPage);

        return $this->success(EventRoomResource::collection($paginator->items()), 'Success.', 200, ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function roomsStore(Request $request, int $id): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'room_groups' => ['required', 'array', 'min:1'],
            'room_groups.*.count' => ['required', 'integer', 'min:1', 'max:1000'],
            'room_groups.*.capacity' => ['required', 'integer', 'min:2', 'max:100'],
        ]);

        /** @var array<int, array{count: int, capacity: int}> $roomGroups */
        $roomGroups = (array) $validated['room_groups'];

        $result = $this->accommodationService->bulkCreateRooms($event, $roomGroups);

        return $this->created($result, "Created {$result['rooms_created']} rooms with {$result['cells_created']} cells.");
    }

    public function roomsShow(int $id, int $roomId): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        try {
            $room = $this->accommodationService->getRoom($event, $roomId);

            return $this->success(new EventRoomResource($room));
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }

    public function roomsUpdate(Request $request, int $id, int $roomId): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'capacity' => ['sometimes', 'integer', 'min:2', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $room = $this->accommodationService->updateRoom($event, $roomId, $data);

            return $this->success(new EventRoomResource($room), 'Room updated.', 200);
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }

    public function roomsDestroy(int $id, int $roomId): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        try {
            $this->accommodationService->deleteRoom($event, $roomId);

            return $this->success(null, 'Room deleted.');
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var int $registrationId */
        $registrationId = $request->integer('registration_id');
        /** @var int $cellId */
        $cellId = $request->integer('cell_id');

        $request->validate([
            'registration_id' => ['required', 'integer', 'exists:event_registrations,id'],
            'cell_id' => ['required', 'integer', 'exists:event_room_cells,id'],
        ]);

        try {
            $accommodation = $this->accommodationService->assignAccommodation(
                $event,
                $registrationId,
                $cellId,
            );

            return $this->created($accommodation->load(['cell.room', 'registration.user']), 'Accommodation assigned.');
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }

    public function removeAccommodation(int $id, int $registrationId): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        try {
            $this->accommodationService->removeAccommodation($event, $registrationId);

            return $this->success(null, 'Accommodation removed.');
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }

    public function unaccommodated(Request $request, int $id): JsonResponse
    {
        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var int $perPage */
        $perPage = $request->integer('per_page', 20);

        $result = $this->accommodationService->unaccommodated($event, $perPage);

        return $this->respondWithPayload($result);
    }

    /**
     * Member-facing accommodation view: own status + (approval-gated) rooms.
     */
    public function memberView(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        return $this->success($this->accommodationService->viewFor($event, (int) $user->id));
    }

    /**
     * An approved member selects an available member cell for themselves.
     * Identity is derived from the authenticated user — never from payload.
     */
    public function selectCell(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $event = $this->findEvent($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $validated = $request->validate([
            'cell_id' => ['required', 'integer', 'exists:event_room_cells,id'],
        ]);

        /** @var array{cell_id: int} $validated */
        $cellId = (int) $validated['cell_id'];

        try {
            $accommodation = $this->accommodationService->selectCell($event, (int) $user->id, $cellId);

            return $this->created(['cell_id' => $accommodation->cell_id, 'room_number' => $accommodation->cell?->room?->room_number, 'cell_number' => $accommodation->cell?->cell_number], 'Cell assigned.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $first = reset($errors);

            /** @var array<int, string> $first */
            return $this->validationError(is_array($first) && $first !== [] ? strval($first[0]) : __('eventMgmt.actionFailed'));
        }
    }

    private function findEvent(int $id): ?Event
    {
        return Event::byChurch()->find($id);
    }
}
