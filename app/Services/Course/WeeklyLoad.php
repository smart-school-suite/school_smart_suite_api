<?php

namespace App\Services\Course;

use App\Models\Course\JointCourseSlot;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use Illuminate\Support\Collection;

/**
 * How much of the week a course or a teacher takes in the active timetables:
 * the semester timetable lessons (breaks left out) and the joint course
 * lessons. Timetable slots only exist for activated timetables, so drafts are
 * not counted.
 */
class WeeklyLoad
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * The lessons matching the filters, one row each: day, start, end, course_id, teacher_id.
     *
     * @param array<string, string> $regular filters on timetable_slots, e.g. ['course_id' => $id]
     * @param callable(\Illuminate\Database\Eloquent\Builder): mixed $joint narrows joint_course_slots
     */
    public function sessions(string $branch, array $regular, callable $joint): Collection
    {
        $lessons = SemesterTimetableSlot::where('school_branch_id', $branch)
            ->where($regular)
            ->where('break', false)
            ->get(['day_of_week', 'start_time', 'end_time', 'course_id', 'teacher_id'])
            ->map(fn ($slot) => $this->row($slot->day_of_week, $slot, $slot->course_id, $slot->teacher_id, false));

        $jointQuery = JointCourseSlot::where('school_branch_id', $branch)->with('semesterJointCourse:id,course_id');
        $joint($jointQuery);
        $jointLessons = $jointQuery->get()
            ->map(fn ($slot) => $this->row($slot->day, $slot, $slot->semesterJointCourse?->course_id, $slot->teacher_id, true));

        return $lessons->concat($jointLessons)->values();
    }

    /** Sessions, minutes, joint sessions, the days in week order, and how many courses and teachers. */
    public function summary(Collection $sessions): array
    {
        $days = $sessions->pluck('day')->filter()->unique();

        return [
            'weekly_sessions' => $sessions->count(),
            'weekly_minutes' => (int) $sessions->sum('minutes'),
            'joint_sessions' => $sessions->where('joint', true)->count(),
            'course_count' => $sessions->pluck('course_id')->filter()->unique()->count(),
            'scheduled_teacher_count' => $sessions->pluck('teacher_id')->filter()->unique()->count(),
            'days' => collect(self::DAYS)->filter(fn ($day) => $days->contains($day))->values()->all(),
        ];
    }

    private function row(?string $day, $slot, ?string $courseId, ?string $teacherId, bool $joint): array
    {
        return [
            'day' => $day ? mb_strtolower($day) : null,
            'minutes' => $this->minutes($slot->getRawOriginal('start_time'), $slot->getRawOriginal('end_time')),
            'course_id' => $courseId,
            'teacher_id' => $teacherId,
            'joint' => $joint,
        ];
    }

    private function minutes(?string $start, ?string $end): int
    {
        $toMinutes = fn (?string $time) => preg_match('/(\d{1,2}):(\d{2})/', (string) $time, $m) ? ((int) $m[1]) * 60 + (int) $m[2] : null;
        $from = $toMinutes($start);
        $to = $toMinutes($end);

        return $from !== null && $to !== null && $to > $from ? $to - $from : 0;
    }
}
