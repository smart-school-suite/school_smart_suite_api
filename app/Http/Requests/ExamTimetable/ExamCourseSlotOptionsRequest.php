<?php

namespace App\Http\Requests\ExamTimetable;

/**
 * The times a course's exam could be requested at: the constraints as the
 * drawer has them (as generation takes them, without the exam id, which is in
 * the path), the courses to check and the dates to check them on.
 */
class ExamCourseSlotOptionsRequest extends GenerateExamTimetableRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['exam_id'], $rules['version_id']);

        return [
            ...$rules,
            'course_ids' => ['required', 'array', 'min:1', 'max:50'],
            'course_ids.*' => ['required', 'string'],
            'dates' => ['required', 'array', 'min:1', 'max:62'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
