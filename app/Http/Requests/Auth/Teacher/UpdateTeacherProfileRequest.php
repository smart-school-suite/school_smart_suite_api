<?php

namespace App\Http\Requests\Auth\Teacher;

use App\Models\Teacher;
use App\Services\Auth\Teacher\UpdateTeacherProfileService;
use App\Support\Student\StudentUsername;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What a teacher may change about themselves (UpdateTeacherProfileService::EDITABLE),
 * with the same username and phone rules as a student. Anything else in the
 * body is refused, so a client never thinks it saved a field the school controls.
 */
class UpdateTeacherProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $tidy = [];
        if (is_string($this->input('username'))) {
            $tidy['username'] = StudentUsername::normalize($this->input('username'));
        }
        if (is_string($this->input('phone'))) {
            // "+237 6 77-12.34 56" -> "+237677123456"
            $tidy['phone'] = preg_replace('/[\s\-().]/', '', trim($this->input('phone')));
        }
        $this->merge($tidy);
    }

    public function rules(): array
    {
        $teacherId = $this->user()?->getKey();

        return [
            'username' => [
                'sometimes', 'required', 'string',
                function (string $attribute, mixed $value, Closure $fail) use ($teacherId) {
                    if (! is_string($value)) {
                        return; // the string rule reports it
                    }
                    if ($problem = StudentUsername::problem($value)) {
                        $fail($problem);
                    } elseif (StudentUsername::isTaken($value, $teacherId, Teacher::class)) {
                        $fail('That username is taken. Try another.');
                    }
                },
            ],
            'phone' => [
                'sometimes', 'required', 'string',
                // An optional + then 7 to 15 digits (E.164 length).
                'regex:/^\+?[0-9]{7,15}$/',
                Rule::unique((new Teacher())->getTable(), 'phone')->ignore($teacherId),
            ],
            // Can be cleared.
            'address' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid phone number, with the country code if you have one.',
            'phone.unique' => 'That phone number is already used by another teacher.',
            'address.max' => 'Your address can be at most 200 characters.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $sent = array_keys($this->all());
                foreach (array_diff($sent, UpdateTeacherProfileService::EDITABLE) as $field) {
                    $validator->errors()->add($field, 'Only your username, phone number and address can be changed here. Ask your school to change anything else.');
                }
                if (! array_intersect($sent, UpdateTeacherProfileService::EDITABLE)) {
                    $validator->errors()->add('profile', 'Send a username, phone number or address to change.');
                }
            },
        ];
    }
}
