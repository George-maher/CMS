<?php

namespace App\Http\Resources;

use App\Enums\UserRole;
use App\Models\EventAccommodation;
use App\Models\EventBus;
use App\Models\EventRegistration;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EventRegistration */
class EventRegistrationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $currentUser = $request->user();

        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'user' => $this->when($this->relationLoaded('user'), fn (): array => [
                'id' => $this->user->id,
                'name' => strval($this->user->name),
                'email' => strval($this->user->email),
                'phone' => $this->user->phone ?? null,
                'avatar' => $this->user->avatar ?? null,
                'class_name' => $this->user->classe->name ?? null,
            ]),
            'registrar' => $this->when($this->registrar !== null, function (): array {
                /** @var User $registrar */
                $registrar = $this->registrar;

                return [
                    'id' => $registrar->id,
                    'name' => strval($registrar->name),
                ];
            }),
            'bus' => $this->when($this->bus !== null, function (): array {
                /** @var EventBus $bus */
                $bus = $this->bus;

                return [
                    'id' => $bus->id,
                    'bus_number' => strval($bus->bus_number),
                ];
            }),
            'bus_id' => $this->bus_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'payment_status' => $this->payment_status->value,
            'payment_status_label' => $this->payment_status->label(),
            'amount_paid' => number_format((float) $this->amount_paid, 2, '.', ''),
            'attendance_status' => $this->attendance_status->value,
            'attendance_status_label' => $this->attendance_status->label(),
            'checked_in_at' => $this->checked_in_at?->toISOString(),
            // QR token is only exposed to the participant themselves.
            'qr_token' => $this->when(
                $currentUser !== null && $currentUser->getAuthIdentifier() === $this->user_id,
                fn () => $this->qr_token,
            ),
            'notes' => $this->notes,
            'booking_with' => $this->when(
                $currentUser !== null && in_array($currentUser->role, [UserRole::Admin, UserRole::AssistantAdmin, UserRole::StageAdmin, UserRole::Servant], true),
                fn () => $this->booking_with,
            ),
            // Medical notes are ONLY visible to the participant and authorized management.
            'medical_notes' => $this->when(
                $currentUser !== null && (
                    $currentUser->getAuthIdentifier() === $this->user_id
                    || in_array($currentUser->role, [UserRole::Admin, UserRole::AssistantAdmin, UserRole::StageAdmin], true)
                ),
                fn () => $this->medical_notes,
            ),
            'medication_time' => $this->when(
                $currentUser !== null && (
                    $currentUser->getAuthIdentifier() === $this->user_id
                    || in_array($currentUser->role, [UserRole::Admin, UserRole::AssistantAdmin, UserRole::StageAdmin], true)
                ),
                fn () => $this->medication_time,
            ),
            'medication_name' => $this->when(
                $currentUser !== null && (
                    $currentUser->getAuthIdentifier() === $this->user_id
                    || in_array($currentUser->role, [UserRole::Admin, UserRole::AssistantAdmin, UserRole::StageAdmin], true)
                ),
                fn () => $this->medication_name,
            ),
            'rejection_reason' => $this->when(
                $currentUser !== null && (
                    $currentUser->getAuthIdentifier() === $this->user_id
                    || in_array($currentUser->role, [UserRole::Admin, UserRole::AssistantAdmin, UserRole::StageAdmin, UserRole::Servant], true)
                ),
                fn () => $this->rejection_reason,
            ),
            // Review metadata — who approved/rejected and when.
            'approved_at' => $this->approved_at?->toISOString(),
            'rejected_at' => $this->rejected_at?->toISOString(),
            'approved_by_name' => $this->whenLoaded('approver', function () {
                /** @var User|null $approver */
                $approver = $this->approver;

                return $approver !== null ? strval($approver->name) : null;
            }),
            'rejected_by_name' => $this->whenLoaded('rejecter', function () {
                /** @var User|null $rejecter */
                $rejecter = $this->rejecter;

                return $rejecter !== null ? strval($rejecter->name) : null;
            }),
            'accommodation' => $this->when(
                $this->relationLoaded('accommodation') && $this->accommodation !== null,
                function (): array {
                    /** @var EventAccommodation $acc */
                    $acc = $this->accommodation;

                    return [
                        'id' => $acc->id,
                        'cell' => [
                            'id' => $acc->cell->id,
                            'cell_number' => $acc->cell->cell_number,
                            'type' => $acc->cell->type,
                            'room' => [
                                'id' => $acc->cell->room->id,
                                'room_number' => $acc->cell->room->room_number,
                            ],
                        ],
                    ];
                },
            ),
            'registered_at' => $this->created_at?->toISOString(),
        ];
    }
}
