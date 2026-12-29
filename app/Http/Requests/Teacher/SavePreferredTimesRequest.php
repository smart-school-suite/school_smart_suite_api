<?php

namespace App\Http\Requests\Teacher;

use App\Services\Teacher\TeacherPreferredTimes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A teacher's own preferred times for a semester. An empty list removes them. */
class SavePreferredTimesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'times' => ['present', 'array', 'max:300'],
            'times.*.day' => ['required', 'string', Rule::in(TeacherPreferredTimes::DAYS)],
            'times.*.start_time' => ['required', 'date_format:H:i'],
            'times.*.end_time' => ['required', 'date_format:H:i', 'after:times.*.start_time'],
        ];
    }
}
