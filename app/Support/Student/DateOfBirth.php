<?php

namespace App\Support\Student;

/**
 * A student's date of birth (students.DOB): required when a student is
 * created (form or import) and only a school admin may change it. The
 * student app cannot (see UpdateStudentProfileService::EDITABLE).
 */
final class DateOfBirth
{
    /** The oldest date of birth accepted, to catch mistyped years. */
    public const EARLIEST = '1900-01-01';

    /** Validation rules for a date of birth that must be given. */
    public static function rules(): array
    {
        return ['required', 'date', 'before:today', 'after_or_equal:' . self::EARLIEST];
    }

    /** Readable messages for the rules above, keyed by the field name. */
    public static function messages(string $field = 'DOB'): array
    {
        return [
            "{$field}.required" => 'Date of birth is required.',
            "{$field}.date" => 'Date of birth must be a date.',
            "{$field}.before" => 'Date of birth must be in the past.',
            "{$field}.after_or_equal" => 'Date of birth must be on or after 1 Jan 1900.',
        ];
    }
}
