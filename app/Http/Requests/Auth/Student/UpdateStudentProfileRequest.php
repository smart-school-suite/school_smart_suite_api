<?php

namespace App\Http\Requests\Auth\Student;

use App\Models\Student;
use App\Services\Auth\Student\UpdateStudentProfileService;
use App\Support\Student\StudentUsername;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What a student may change about themselves (UpdateStudentProfileService::EDITABLE).
 * Anything else in the body is refused, so a client never thinks it saved a
 * field the school controls.
 */
class UpdateStudentProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $tidy = [];
        if ($this->has('username') && is_string($this->input('username'))) {
            $tidy['username'] = StudentUsername::normalize($this->input('username'));
        }
        if ($this->has('phone') && is_string($this->input('phone'))) {
            // "+237 6 77-12.34 56" -> "+237677123456"
            $tidy['phone'] = preg_replace('/[\s\-().]/', '', trim($this->input('phone')));
        }
        $this->merge($tidy);
    }

    public function rules(): array
    {
        $studentId = $this->user()?->getKey();

        return [
            'username' => [
                'sometimes', 'required', 'string',
                // Letters, numbers, dots, underscores and emoji, 3 to 30 of them.
                function (string $attribute, mixed $value, Closure $fail) use ($studentId) {
                    if (! is_string($value)) {
                        return; // the string rule reports it
                    }
                    if ($problem = StudentUsername::problem($value)) {
                        $fail($problem);
                    } elseif (StudentUsername::isTaken($value, $studentId)) {
                        $fail('That username is taken. Try another.');
                    }
                },
            ],
            'phone' => [
                'sometimes', 'required', 'string',
                // An optional + then 7 to 15 digits (E.164 length).
                'regex:/^\+?[0-9]{7,15}$/',
                Rule::unique((new Student())->getTable(), 'phone')->ignore($studentId),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid phone number, with the country code if you have one.',
            'phone.unique' => 'That phone number is already used by another student.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $other = array_diff(array_keys($this->all()), UpdateStudentProfileService::EDITABLE);
                foreach ($other as $field) {
                    $validator->errors()->add($field, 'Only your username and phone number can be changed here. Ask your school to change anything else.');
                }
                if (! array_intersect(array_keys($this->all()), UpdateStudentProfileService::EDITABLE)) {
                    $validator->errors()->add('profile', 'Send a username or phone number to change.');
                }
            },
        ];
    }
}
