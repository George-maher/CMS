<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\HtmlSanitize;
use App\Rules\PhoneRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOwnProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user && ($user->isAdminOrAssistantAdmin() || $user->isServant());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', new HtmlSanitize],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', new PhoneRule],
            'email' => ['sometimes', 'required', 'email'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
