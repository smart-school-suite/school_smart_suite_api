<?php

namespace App\Services\SemesterTimetable\Support;

use App\Models\InstructorAvailabilitySlot;

/**
 * The times teachers prefer to teach in a semester, in the shape the
 * scheduler reads (teacher_preferred_periods). A slot belongs to a teacher's
 * availability for one semester (teacher_availabilities), which holds the
 * teacher and semester; the slot itself only has the day and times.
 *
 * A teacher with no preferred times can be placed at any time.
 */
class TeacherPreferredPeriods
{
    /** @return array<int, array{teacher_id: string, teacher_name: ?string, day: string, start_time: string, end_time: string}> */
    public function forGeneration(string $branchId, string $schoolSemesterId, array $teacherIds): array
    {
        if (empty($teacherIds)) {
            return [];
        }

        return InstructorAvailabilitySlot::where('school_branch_id', $branchId)
            ->whereHas('teacherAvailability', fn($query) => $query
                ->where('school_branch_id', $branchId)
                ->where('school_semester_id', $schoolSemesterId)
                ->whereIn('teacher_id', $teacherIds))
            ->with('teacherAvailability.teacher')
            ->get()
            ->map(fn(InstructorAvailabilitySlot $slot) => [
                'teacher_id' => $slot->teacherAvailability->teacher_id,
                'teacher_name' => $slot->teacherAvailability->teacher?->name,
                'day' => strtolower($slot->day_of_week),
                'start_time' => substr((string) $slot->start_time, 0, 5),
                'end_time' => substr((string) $slot->end_time, 0, 5),
            ])
            ->values()
            ->all();
    }
}
