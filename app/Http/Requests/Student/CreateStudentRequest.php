<?php

namespace App\Http\Requests\Student;

use App\Support\Student\DateOfBirth;

use Illuminate\Foundation\Http\FormRequest;

class CreateStudentRequest extends FormRequest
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
            'name' => 'sometimes|nullable|string|max:150',
            'first_name' => 'required|string',
            'last_name' => 'required|string',
            'email' => 'required|email',
            'specialty_id' => 'required|string|exists:specialties,id',
            'guardian_id' => 'required|string|exists:parents,id',
            'student_batch_id' => 'required|string|exists:student_batches,id',
            'relationship_id' => 'required|string|exists:stu_par_relationships,id',
            'student_source_id' => 'sometimes|nullable|string|exists:student_sources,id',
            'matricule' => 'sometimes|nullable|string|max:50',
            'gender_id' => 'required|string|exists:genders,id',
            'DOB' => DateOfBirth::rules(),
        ];
    }

    public function messages(): array
    {
        return DateOfBirth::messages();
    }
}
