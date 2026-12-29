<?php

namespace App\Http\Requests\StudentBatch;

use App\Rules\LetterName;
use Illuminate\Foundation\Http\FormRequest;
use App\Http\Requests\Concerns\SanitizesRichText;

class UpdateStudentBatchRequest extends FormRequest
{
    use SanitizesRichText;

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
             'name' => ['sometimes', 'nullable', 'string', 'min:3', 'max:100', new LetterName()],
             'description' => 'sometimes|nullable|string'
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'batch name'];
    }
}
