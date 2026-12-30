<?php

namespace App\Http\Requests\Teacher;

use Illuminate\Foundation\Http\FormRequest;

class SaveMarksRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'marks' => 'required|array|list|min:1|max:500',
            'marks.*.candidate_id' => 'required|string|max:64|distinct',
            // Null removes the mark.
            'marks.*.mark' => 'present|nullable|numeric|decimal:0,2|min:0|max:999.99',
        ];
    }
}
