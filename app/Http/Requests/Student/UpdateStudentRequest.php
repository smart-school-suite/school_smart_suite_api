<?php

namespace App\Http\Requests\Student;

use App\Support\Student\DateOfBirth;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStudentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */


    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'name' => 'sometimes|nullable|string',
            'first_name' => 'sometimes|nullable|string',
            'last_name' => 'sometimes|nullable|string',
            'phone_one' => 'sometimes|nullable|string',
            'level_id' => 'sometimes|nullable|string|exists:levels,id',
            'specialty_id' => 'sometimes|nullable|string|exists:specialties,id',
            'department_id' => 'sometimes|nullable|string|exists:departments,id',
            'email' => 'sometimes|nullable|email',
            'guadian_id' => 'sometimes|nullable|string|exists:parents,id',
            'student_batch_id' => 'sometimes|nullable|string|exists:student_batches,id',
            'relationship_id' => 'sometimes|nullable|string|exists:stu_par_relationships,id',
            'student_source_id' => 'sometimes|nullable|string|exists:student_sources,id',
            'gender_id' => 'sometimes|nullable|string|exists:genders,id',
            'matricule' => 'sometimes|nullable|string|max:50',
            // Required once a student has one: it can be corrected, not cleared.
            'DOB' => ['sometimes', ...DateOfBirth::rules()],
        ];
    }

    public function messages(): array
    {
        return DateOfBirth::messages();
    }
}
