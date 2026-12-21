<?php

namespace App\Http\Controllers\Api;

use App\Contracts\EventScheduleServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEventSpeakerRequest;
use App\Http\Resources\EventSessionResource;
use App\Http\Resources\EventSpeakerResource;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class EventScheduleController extends Controller
{
    public function __construct(
        private readonly EventScheduleServiceInterface $scheduleService,
    ) {}

    /*
    | Sessions
    */

    public function sessionsIndex(int $id): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        return $this->success(EventSessionResource::collection($event->sessions));
    }

    public function sessionsStore(Request $request, int $id): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $this->validatedSession($request);

        $session = $this->scheduleService->createSession($event, $data);

        return $this->created(new EventSessionResource($session), 'Session created.');
    }

    public function sessionsUpdate(Request $request, int $id, int $sessionId): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $this->validatedSession($request);

        $session = $this->scheduleService->updateSession($event, $sessionId, $data);

        return $this->success(new EventSessionResource($session), 'Session updated.', 200);
    }

    public function sessionsDestroy(int $id, int $sessionId): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $this->scheduleService->deleteSession($event, $sessionId);

        return $this->success(null, 'Session deleted.');
    }

    /*
    | Speakers
    */

    public function speakersIndex(int $id): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        return $this->success(EventSpeakerResource::collection($event->speakers));
    }

    public function speakersStore(StoreEventSpeakerRequest $request, int $id): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $speaker = $this->scheduleService->createSpeaker($event, $data);

        return $this->created(new EventSpeakerResource($speaker), 'Speaker added.');
    }

    public function speakersUpdate(StoreEventSpeakerRequest $request, int $id, int $speakerId): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $speaker = $this->scheduleService->updateSpeaker($event, $speakerId, $data);

        return $this->success(new EventSpeakerResource($speaker), 'Speaker updated.', 200);
    }

    public function speakersDestroy(int $id, int $speakerId): JsonResponse
    {
        $event = Event::query()->find($id);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $this->scheduleService->deleteSpeaker($event, $speakerId);

        return $this->success(null, 'Speaker removed.');
    }

    /**
     * Validate session data manually (route uses numeric ids, no model binding).
     *
     * @return array<string, mixed>
     */
    private function validatedSession(Request $request): array
    {
        $isUpdate = $request->isMethod('PATCH') || $request->isMethod('PUT');

        $rules = [
            'title' => ($isUpdate ? ['sometimes', 'string', 'max:255'] : ['required', 'string', 'max:255']),
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'speaker_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ];

        /** @var \Illuminate\Validation\Validator $validator */
        $validator = Validator::make($request->all(), $rules);

        /** @var array<string, mixed> $validated */
        $validated = $validator->validate();

        return $validated;
    }
}
