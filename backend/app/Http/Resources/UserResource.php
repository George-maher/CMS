<?php

namespace App\Http\Resources;

use App\Contracts\FileUploadServiceInterface;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The single canonical serialisation of a user (audit `A-4`/`CC-1`).
 *
 * There used to be a second copy at `App\Modules\User\Resources\UserResource`
 * that diverged in three observable ways: it omitted `isStageAdmin()` from
 * `$isStaff` (so `member_id` visibility depended on the endpoint), it returned
 * the legacy `member_address` while this one nulled it, and it derived `stage`
 * from the class when the user had no direct stage. Both copies now live here.
 *
 * `UserResourceContractTest` asserts that exactly one class serialises users
 * and that `/auth/me` and `/users/{id}` return the same key set for the same
 * actor/target pair.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $authUser = $request->user();
        $isStaff = $authUser && ($authUser->isAdmin() || $authUser->isStageAdmin() || $authUser->isServant());
        $fileUploadService = app(FileUploadServiceInterface::class);

        // A servant is assigned to a stage through `users.stage_id`, which is a
        // different relationship from class membership. Prefer the explicit
        // stage relation and fall back to the class's stage so class-bound
        // members keep the payload they already had on the management screens.
        $stage = null;
        if ($this->relationLoaded('stage') && $this->stage instanceof Stage) {
            $stage = [
                'id' => $this->stage->id,
                'name' => $this->stage->name,
            ];
        } elseif (
            $this->relationLoaded('classe')
            && $this->classe instanceof Classe
            && $this->classe->relationLoaded('stage')
            && $this->classe->stage instanceof Stage
        ) {
            $stage = [
                'id' => $this->classe->stage->id,
                'name' => $this->classe->stage->name,
            ];
        }

        return [
            'id' => $this->id,
            'member_id' => $this->when($isStaff || $authUser?->id === $this->id, fn () => $this->member_id),
            'church_id' => $this->church_id,
            // Relationship keys are always present (null when unavailable)
            // because the frontend types them as non-optional. They are read
            // only from already-loaded relations: a resource must never issue
            // its own queries, otherwise serializing a page of users becomes
            // an N+1 and an unloaded relation silently becomes null.
            'church' => $this->relationLoaded('church') && $this->church instanceof Church
                ? [
                    'id' => $this->church->id,
                    'name' => $this->church->name,
                    'slug' => $this->church->slug,
                ]
                : null,
            'name' => $this->name,
            'email' => $this->email,
            'birthday' => $this->birthday?->format('Y-m-d'),
            'age' => $this->age,
            'role' => $this->role?->value,
            'role_label' => $this->role?->label(),
            'classe' => $this->relationLoaded('classe') && $this->classe instanceof Classe
                ? new ClasseResource($this->classe)
                : null,
            'class_id' => $this->class_id,
            'stage_id' => $this->stage_id,
            'stage' => $stage,
            'servant' => $this->relationLoaded('servant') && $this->servant instanceof User
                ? [
                    'id' => $this->servant->id,
                    'name' => $this->servant->name,
                    'phone' => $this->servant->phone,
                ]
                : null,
            'assigned_members_count' => $this->when((int) $this->assigned_members_count > 0, (int) $this->assigned_members_count),
            'phone' => $this->phone,
            'address' => $this->address,
            // Legacy column kept because the admin user screens still display
            // and edit it. `address` remains the primary field; dropping this
            // column is tracked separately (`D-3`).
            'member_address' => $this->member_address,
            'avatar' => $this->avatar
                ? (str_starts_with($this->avatar, 'http') ? $this->avatar : $fileUploadService->url($this->avatar))
                : null,
            'is_active' => $this->is_active,
            'application_status' => $this->application_status,
            'email_verified_at' => $this->email_verified_at?->toISOString(),
            'attendance_qr_token' => $this->when($authUser?->id === $this->id, fn () => $this->attendance_qr_token),
            'total_points' => $this->total_points,
            'created_by' => $this->relationLoaded('createdBy') && $this->createdBy instanceof User
                ? [
                    'id' => $this->createdBy->id,
                    'name' => $this->createdBy->name,
                ]
                : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
