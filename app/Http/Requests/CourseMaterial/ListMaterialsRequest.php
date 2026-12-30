<?php

namespace App\Http\Requests\CourseMaterial;

use App\Models\CourseMaterial\CourseMaterial;
use App\Services\CourseMaterial\MaterialFileTypes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of both lists. 'status' and 'mine' only do something for teachers. */
class ListMaterialsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'course_id' => ['sometimes', 'string', 'max:36'],
            'semester_id' => ['sometimes', 'string', 'max:36'],
            'academic_year_id' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in([CourseMaterial::DRAFT, CourseMaterial::PUBLISHED])],
            'mine' => ['sometimes', 'boolean'],
            'type' => ['sometimes', Rule::in(array_keys(MaterialFileTypes::MIME_TYPES))],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
