<?php

namespace App\Http\Controllers\Api;

use App\Contracts\EventScheduleServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEventBusRequest;
use App\Http\Resources\EventBusResource;
use App\Models\Event;
use Illuminate\Http\JsonResponse;

class EventBusController extends Controller
{
    public function __construct(
        private readonly EventScheduleServiceInterface $scheduleService,
    ) {}

    public function index(int $id): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $buses = $event->buses()->withCount('registrations')->orderBy('id')->get();

        return $this->success(EventBusResource::collection($buses));
    }

    public function store(StoreEventBusRequest $request, int $id): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $bus = $this->scheduleService->createBus($event, $data);

        return $this->created(new EventBusResource($bus->loadCount('registrations')), 'Bus created.');
    }

    public function update(StoreEventBusRequest $request, int $id, int $busId): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $bus = $this->scheduleService->updateBus($event, $busId, $data);

        return $this->success(new EventBusResource($bus->loadCount('registrations')), 'Bus updated.', 200);
    }

    public function destroy(int $id, int $busId): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $this->scheduleService->deleteBus($event, $busId);

        return $this->success(null, 'Bus deleted.');
    }
}
