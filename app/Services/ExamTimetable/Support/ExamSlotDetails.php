<?php

namespace App\Services\ExamTimetable\Support;

use App\Models\Courses;
use App\Models\Hall;

/**
 * What the exam (or resit) timetable's details show beyond what generation
 * stored: each course's teachers (see CourseTeachers) and credit, and each
 * hall's location. Read at request time, so earlier timetables get them too.
 */
final class ExamSlotDetails
{
    public static function attach(array $days, string $schoolBranchId): array
    {
        $days = CourseTeachers::attach($days, $schoolBranchId);
        $slots = collect($days)->flatMap(fn($day) => is_array($day) ? ($day['slots'] ?? []) : []);

        $courseIds = $slots->pluck('course_id')->filter()->unique()->values();
        $hallIds = $slots->flatMap(fn($slot) => collect($slot['halls'] ?? [])->pluck('hall_id'))->filter()->unique()->values();
        if ($courseIds->isEmpty()) {
            return $days;
        }

        $credits = Courses::where('school_branch_id', $schoolBranchId)->whereIn('id', $courseIds)->pluck('credit', 'id');
        $locations = $hallIds->isEmpty()
            ? collect()
            : Hall::where('school_branch_id', $schoolBranchId)->whereIn('id', $hallIds)->pluck('location', 'id');

        return array_map(function ($day) use ($credits, $locations) {
            if (!is_array($day) || !is_array($day['slots'] ?? null)) {
                return $day;
            }
            $day['slots'] = array_map(function ($slot) use ($credits, $locations) {
                if (!is_array($slot)) {
                    return $slot;
                }
                $credit = $credits->get($slot['course_id'] ?? null);
                $slot['credit'] = $credit !== null ? (float) $credit : null;
                if (is_array($slot['halls'] ?? null)) {
                    $slot['halls'] = array_map(fn($hall) => is_array($hall)
                        ? [...$hall, 'location' => $locations->get($hall['hall_id'] ?? null)]
                        : $hall, $slot['halls']);
                }
                return $slot;
            }, $day['slots']);
            return $day;
        }, $days);
    }
}
