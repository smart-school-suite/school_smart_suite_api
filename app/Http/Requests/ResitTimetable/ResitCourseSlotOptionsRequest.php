<?php

namespace App\Http\Requests\ResitTimetable;

/**
 * The times a resit could be requested at: the constraints as the drawer has
 * them (as resit generation takes them, without the resit exam id, which is in
 * the path), the courses to check and the dates to check them on.
 */
class ResitCourseSlotOptionsRequest extends GenerateResitTimetableRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['resit_exam_id'], $rules['version_id']);

        return [
            ...$rules,
            'course_ids' => ['required', 'array', 'min:1', 'max:50'],
            'course_ids.*' => ['required', 'string'],
            'dates' => ['required', 'array', 'min:1', 'max:62'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
