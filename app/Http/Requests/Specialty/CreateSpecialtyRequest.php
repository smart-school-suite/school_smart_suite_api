<?php

namespace App\Http\Requests\Specialty;

use Illuminate\Foundation\Http\FormRequest;
use App\Http\Requests\Concerns\SanitizesRichText;

class CreateSpecialtyRequest extends FormRequest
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
            'specialty_name' => 'required|string',
            'department_id' => 'required|string|exists:departments,id',
            // When left out, they default to the level's fee from the
            // "Registration/Tuition Fees by Academic Level" settings.
            'registration_fee' => 'sometimes|nullable|decimal:0, 2',
            'school_fee' => 'sometimes|nullable|decimal:0, 2',
            'level_id' => 'required|string|exists:levels,id',
            'description' => 'sometimes|nullable|string',
            // A graduation class: its students graduate at the end of the year instead of being promoted.
            'graduation_level' => 'sometimes|boolean',
        ];
    }
}
