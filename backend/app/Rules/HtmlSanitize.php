<?php

namespace App\Rules;

use App\Support\PlainText;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects HTML markup in a plain-text field (user names).
 *
 * The class keeps its historical name because it is the class the audit
 * referred to as "`Class \"Illuminate\Foundation\Rules\Rule\" not found`", but
 * it does not sanitise: it fails validation. See `App\Support\PlainText` for
 * the exact policy and the reason the value is rejected instead of rewritten.
 *
 * Text is not HTML-escaped here. Output encoding belongs to the client (React
 * escapes every text node); this rule closes the write path only.
 */
class HtmlSanitize implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Non-strings are the `string` rule's responsibility; reporting them
        // twice would produce two messages for one mistake.
        if (! is_string($value)) {
            return;
        }

        if (PlainText::isValid($value)) {
            return;
        }

        $fail(__('validation.plain_text', ['attribute' => $attribute]));
    }
}
