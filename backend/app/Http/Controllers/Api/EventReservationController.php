<?php

namespace App\Http\Controllers\Api;

use App\Contracts\EventReservationServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventRegistrationResource;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EventReservationController extends Controller
{
    public function __construct(
        private readonly EventReservationServiceInterface $reservationService,
    ) {}

    public function approve(Request $request, int $eventId, int $regId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $event = Event::query()->find($eventId);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $registration = EventRegistration::query()
            ->where('event_id', $event->id)
            ->find($regId);

        if (! $registration) {
            return $this->notFound('Registration not found.');
        }

        try {
            $updated = $this->reservationService->approve($event, $registration, $user);

            return $this->success(new EventRegistrationResource($updated->load(['user.classe', 'bus'])), 'Reservation approved.', 200);
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }

    public function reject(Request $request, int $eventId, int $regId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $event = Event::query()->find($eventId);

        if (! $event) {
            return $this->notFound('Event not found.');
        }

        $registration = EventRegistration::query()
            ->where('event_id', $event->id)
            ->find($regId);

        if (! $registration) {
            return $this->notFound('Registration not found.');
        }

        $reasonRaw = $request->input('reason');
        /** @var string|null $reason */
        $reason = is_string($reasonRaw) ? $reasonRaw : null;

        try {
            $updated = $this->reservationService->reject($event, $registration, $user, $reason);

            return $this->success(new EventRegistrationResource($updated->load(['user.classe', 'bus'])), 'Reservation rejected.', 200);
        } catch (ValidationException $e) {
            return $this->validationError($e->getMessage(), $e->errors());
        }
    }
}
