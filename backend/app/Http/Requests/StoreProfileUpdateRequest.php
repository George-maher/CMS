<?php

namespace App\Http\Requests;

use App\Rules\HtmlSanitize;
use App\Rules\NotPlaceholder;
use App\Rules\PhoneRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreProfileUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->isMember();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', new NotPlaceholder, new HtmlSanitize],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', new NotPlaceholder, new PhoneRule],
            'email' => ['sometimes', 'required', 'email', new NotPlaceholder],
            'address' => ['sometimes', 'nullable', 'string', 'max:500', new NotPlaceholder],
        ];
    }
}
