<?php

namespace App\Http\Requests\SemesterTimetable;

use Illuminate\Foundation\Http\FormRequest;

class RecommendSlotRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'day' => ['required', 'string', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
            'period_duration_id' => ['required', 'string', 'exists:period_durations,id'],
            // Breaks of the day: periods are laid out around them, as in the timetable grid.
            'breaks' => ['sometimes', 'nullable', 'array', 'max:10'],
            'breaks.*.start_time' => ['required', 'date_format:H:i'],
            'breaks.*.end_time' => ['required', 'date_format:H:i', 'after:breaks.*.start_time'],
            'teacher_id' => ['nullable', 'string', 'required_without_all:course_id,hall_id', 'exists:teachers,id'],
            'course_id' => ['nullable', 'string', 'required_without_all:teacher_id,hall_id', 'exists:courses,id'],
            'hall_id' => ['nullable', 'string', 'exists:halls,id'],
            'school_semester_id' => ['nullable', 'string', 'exists:school_semesters,id'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i', 'after:start_time'],
        ];
    }

    public function messages(): array
    {
        return [
            'teacher_id.required_without_all' => 'Choose a teacher, a course or a hall to find free slots for.',
            'course_id.required_without_all' => 'Choose a teacher, a course or a hall to find free slots for.',
        ];
    }
}
