<?php

namespace App\Services\ExamTimetable\Support;

use App\Models\TeacherCoursePreference;

/**
 * Adds the teachers of each course to generated exam (or resit) timetable
 * slots, `[{ date, slots: [{ course_id, ... }] }]`, as
 * `teachers: [{ teacher_id, name, first_name, last_name }]`. Read at request
 * time, so timetables generated earlier show the course's current teachers.
 */
final class CourseTeachers
{
    public static function attach(array $days, string $schoolBranchId): array
    {
        $courseIds = collect($days)
            ->flatMap(fn($day) => collect($day['slots'] ?? [])->pluck('course_id'))
            ->filter()
            ->unique()
            ->values();

        if ($courseIds->isEmpty()) {
            return $days;
        }

        $teachers = TeacherCoursePreference::where('school_branch_id', $schoolBranchId)
            ->whereIn('course_id', $courseIds)
            ->with('teacher:id,name,first_name,last_name')
            ->get(['teacher_id', 'course_id'])
            ->filter(fn($row) => $row->teacher)
            ->groupBy('course_id')
            ->map(fn($rows) => $rows->unique('teacher_id')->map(fn($row) => [
                'teacher_id' => $row->teacher->id,
                'name' => $row->teacher->name,
                'first_name' => $row->teacher->first_name,
                'last_name' => $row->teacher->last_name,
            ])->sortBy('name')->values()->all());

        return array_map(function ($day) use ($teachers) {
            if (!is_array($day) || !isset($day['slots']) || !is_array($day['slots'])) {
                return $day;
            }
            $day['slots'] = array_map(fn($slot) => is_array($slot)
                ? [...$slot, 'teachers' => $teachers->get($slot['course_id'] ?? null, [])]
                : $slot, $day['slots']);
            return $day;
        }, $days);
    }
}
