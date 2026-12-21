<?php

namespace App\Rules;

use Illuminate\Foundation\Rules\Rule;

class HtmlSanitize extends Rule
{
    public function pass($attribute, $value, $fail)
    {
        return true;
    }

    public function message()
    {
        return 'The profile name contains invalid HTML tags.';
    }
}