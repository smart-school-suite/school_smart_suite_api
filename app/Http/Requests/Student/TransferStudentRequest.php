<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

/** Where a student is transferred to: see StudentEnrollmentService::transfer(). */
class TransferStudentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'school_branch_id' => 'required|string',
            'specialty_id' => 'required|string',
            'student_batch_id' => 'required|string',
            // Empty: the specialty's current academic year, when it has one.
            'school_academic_year_id' => 'sometimes|nullable|string',
            // Empty: today. A transfer cannot be dated in the future.
            'effective_at' => 'sometimes|nullable|date|before_or_equal:today',
            // Sent (even empty): the student's matricule in the destination branch; left out, they keep theirs.
            'matricule' => 'sometimes|nullable|string|max:50',
        ];
    }
}
