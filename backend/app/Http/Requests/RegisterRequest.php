<?php

namespace App\Http\Requests;

use App\Rules\HtmlSanitize;
use App\Rules\NotPlaceholder;
use App\Rules\PhoneRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException($validator);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $email = $this->input('email');
            if (is_string($email)) {
                $this->merge([
                    'email' => strtolower(trim($email)),
                ]);
            }
        }

        if (empty($this->all()) && app()->runningInConsole()) {
            $this->initializeFromCurrentRequest();
        }
    }

    private function initializeFromCurrentRequest(): void
    {
        $current = request();
        if ($current && $current !== $this) {
            $this->initialize(
                $current->query->all(),
                $current->request->all(),
                $current->attributes->all(),
                $current->cookies->all(),
                $current->files->all(),
                $current->server->all(),
            );
            $this->headers = $current->headers;
            $this->content = $current->getContent();
            $this->setJson($current->json());
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', new NotPlaceholder, new HtmlSanitize],
            'email' => ['required', 'email', 'unique:users,email', new NotPlaceholder],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'invite_token' => ['required', 'string', 'size:64'],
            'stage_id' => ['sometimes', 'integer', 'exists:stages,id'],
            'class_id' => ['sometimes', 'integer', 'exists:classes,id'],
            'birthday' => ['required', 'date', 'before:today'],
            // stage_id/class_id are optional and only accepted when the
            // invitation does not already determine them. AuthService performs
            // the authoritative tenant/stage/church validation.
            'phone' => ['required', new PhoneRule, new NotPlaceholder],
            // A member has exactly one address. The legacy `member_address`
            // column is kept for existing rows, but registration no longer
            // accepts a second address field.
            'address' => ['required', 'string', 'max:500', new NotPlaceholder],
            'avatar' => ['sometimes', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
        ];
    }
}
