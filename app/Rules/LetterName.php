<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A name made of letters: letters (accented Latin letters included), spaces,
 * apostrophes and hyphens; no digits or other symbols. "Pioneers" or
 * "Class d'Excellence", not "Batch of 2027" or "2025/2026".
 *
 * Same characters as the desktop app's nameSchema (utils/validation/text.js),
 * so a name the app accepts is accepted here, in forms and in imports alike.
 */
class LetterName implements ValidationRule
{
    public const PATTERN = "/^[A-Za-zÀ-ÖØ-öø-ÿ' -]+$/u";

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || trim($value) === '') {
            return;
        }

        if (preg_match('/[0-9]/', $value)) {
            $fail('The :attribute cannot contain numbers.');
            return;
        }

        if (!preg_match(self::PATTERN, $value)) {
            $fail('The :attribute can only contain letters, spaces, apostrophes and hyphens.');
        }
    }
}
