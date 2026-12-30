<?php

namespace App\Http\Requests\CourseMaterial;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMaterialRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'published' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
