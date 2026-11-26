<?php

namespace App\Http\Requests;

use App\Enums\QRInviteType;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateQRInviteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->user();
        $churchId = $user?->church_id;
        $isGeneralSecretary = $user?->isAdminOrAssistantAdmin() === true;

        return [
            'type' => ['required', Rule::in(QRInviteType::values())],
            // A servant invitation places the invitee in one exact class, so
            // the class is mandatory for that purpose — except for the General
            // Secretary, whose servant invitations are stage-only and must
            // never carry a class. Member invitations keep their existing
            // optional-class behaviour for backward compatibility with
            // servant-created invites.
            'class_id' => [
                Rule::prohibitedIf($isGeneralSecretary),
                Rule::requiredIf(fn (): bool => ! $isGeneralSecretary
                    && $this->input('type') === QRInviteType::AdminToServantInvite->value),
                'nullable',
                'integer',
                Rule::exists('classes', 'id')->where('church_id', $churchId),
            ],
            'stage_id' => ['nullable', 'integer', Rule::exists('stages', 'id')->where('church_id', $churchId)],
            // Optional selector for General Secretary invites: which stage-scoped
            // role the invitee receives. Validated here; the service derives the
            // actual purpose from it. Never trusts a client-supplied purpose.
            'stage_role' => ['nullable', 'string', Rule::in(['stage_admin', 'stage_secretary'])],
            'attendance_context_id' => ['nullable', 'integer', Rule::exists('attendance_contexts', 'id')->where('church_id', $churchId)],
            // These are always server-derived. Rejecting them explicitly keeps
            // a client from ever believing it can choose its tenant, role, or
            // assignment mode.
            'role' => ['prohibited'],
            'church_id' => ['prohibited'],
            'servant_assignment' => ['prohibited'],
            // Registration purpose (e.g. Stage Admin vs servant) is derived
            // from the creator and the selected stage; a client must never be
            // able to request an escalated invite directly.
            'purpose' => ['prohibited'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'expires_in_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'client_request_id' => ['nullable', 'string', 'min:8', 'max:64'],
        ];
    }

    public function prepareForValidation(): void
    {
        if ($this->has('max_uses') && $this->input('max_uses') === '') {
            $this->merge(['max_uses' => null]);
        }
        if ($this->has('expires_in_hours') && $this->input('expires_in_hours') === '') {
            $this->merge(['expires_in_hours' => null]);
        }
    }
}
