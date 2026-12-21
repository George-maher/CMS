<?php

namespace App\Support;

/**
 * The single definition of "this value is plain text, not markup".
 *
 * Used by both layers that must agree on the rule:
 *
 *  - `App\Rules\HtmlSanitize`, which rejects a request (HTTP 422), and
 *  - the approval services, which re-check a stored payload before copying it
 *    into `users` (a row may predate the validation rule).
 *
 * The policy is *reject, never silently rewrite*. Stripping tags would store a
 * value the user never typed, and a name that consisted only of a tag would
 * collapse to an empty string.
 *
 * What is rejected: `<` and `>` (the only characters that can open a tag,
 * comment or doctype in an HTML context) and C0/DEL control characters.
 * Everything else is preserved exactly: Arabic, English, combining marks,
 * apostrophes, hyphens, parentheses, periods, emoji.
 *
 * `javascript:alert(1)` is deliberately *accepted* as a name: it contains no
 * markup and React renders it as inert text. Output encoding, not input
 * filtering, is what makes that safe, and both layers stay in place.
 */
final class PlainText
{
    /**
     * C0 controls and DEL. Includes tab, CR and LF: a person's name has no
     * legitimate reason to contain them, and they enable log/header splitting.
     */
    private const CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/u';

    public static function isValid(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        if (str_contains($value, '<') || str_contains($value, '>')) {
            return false;
        }

        // `=== 0` rather than `!== 1`: preg_match returns false for invalid
        // UTF-8, and invalid UTF-8 must be refused, not treated as safe.
        return preg_match(self::CONTROL_CHARACTERS, $value) === 0;
    }
}
