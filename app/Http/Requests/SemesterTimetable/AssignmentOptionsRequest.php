<?php

namespace App\Http\Requests\SemesterTimetable;

use Illuminate\Foundation\Http\FormRequest;

class AssignmentOptionsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'school_semester_id' => ['required', 'string', 'exists:school_semesters,id'],
            'day' => ['required', 'string', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
            'period_duration_id' => ['required', 'string', 'exists:period_durations,id'],
            // Breaks of the day: periods are laid out around them, as in the timetable grid.
            'breaks' => ['sometimes', 'nullable', 'array', 'max:10'],
            'breaks.*.start_time' => ['required', 'date_format:H:i'],
            'breaks.*.end_time' => ['required', 'date_format:H:i', 'after:breaks.*.start_time'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
        ];
    }
}
