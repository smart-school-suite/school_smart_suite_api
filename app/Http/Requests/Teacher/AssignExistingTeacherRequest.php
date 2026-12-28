<?php

namespace App\Http\Requests\Teacher;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Adds someone who already has a teacher account to the branch: a teacher of
 * the school's other branches by teacher_id, or anyone by the email and phone
 * number of their account. Levels and qualifications are the branch's own.
 */
class AssignExistingTeacherRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'teacher_id' => 'required_without:email|string',
            'email' => 'required_without:teacher_id|email|max:100',
            'phone' => 'required_without:teacher_id|string|max:20',
            'allowed_level_ids' => 'required|array|min:1',
            'allowed_level_ids.*' => 'required|uuid|exists:levels,id',
            // Without them, those the school's other branches recorded are used.
            'qualifications' => 'sometimes|array|min:1',
            'qualifications.*.qualification_id' => 'required|uuid|exists:qualifications,id',
            'qualifications.*.field_of_study' => 'required|string|max:200',
            'qualifications.*.institution' => 'required|string|max:150',
            'qualifications.*.year' => 'required|string|max:50',
        ];
    }
}
