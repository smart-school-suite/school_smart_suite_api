<?php

namespace App\Http\Requests\StudentBatch;

use App\Rules\LetterName;
use Illuminate\Foundation\Http\FormRequest;
use App\Http\Requests\Concerns\SanitizesRichText;

class BulkUpdateStudentBatchRequest extends FormRequest
{
    use SanitizesRichText;

    protected function richTextFields(): array
    {
        return ['student_batches.*.description'];
    }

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
            'student_batches' => 'required|array',
            'student_batches.*.student_batch_id' => 'required|string|exists:student_batches,id',
            'student_batches.*.name' => ['sometimes', 'nullable', 'string', 'min:3', 'max:100', new LetterName()],
            'student_batches.*.description' => 'sometimes|nullable|string'
        ];
    }

    public function attributes(): array
    {
        return ['student_batches.*.name' => 'batch name'];
    }
}
