<?php

namespace App\Services\Course;

use App\Models\Course\JointCourseSlot;
use App\Models\Course\SemesterJointCourse;
use App\Models\Courses;
use App\Models\Exam\ExamScore;
use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use App\Models\Studentresit;
use App\Models\TeacherCoursePreference;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * What a course's details drawer shows beyond the course itself: who can
 * teach it, how much of the week it takes in the active timetables, its exam
 * papers and grades, and the students resitting it.
 *
 * Timetable slots only exist for activated timetables, so the counts are what
 * students actually follow, not drafts.
 */
class CourseOverview
{
    public function for(Courses $course): array
    {
        $branch = $course->school_branch_id;

        return [
            'teachers' => $this->teachers($branch, $course->id),
            'schedule' => $this->schedule($branch, $course->id),
            'exams' => $this->exams($branch, $course->id),
            'resit_count' => Studentresit::where('school_branch_id', $branch)->where('course_id', $course->id)->count(),
        ];
    }

    /** The teachers who can teach the course (their course preferences), A to Z. */
    private function teachers(string $branch, string $courseId): array
    {
        return TeacherCoursePreference::where('school_branch_id', $branch)
            ->where('course_id', $courseId)
            ->with('teacher')
            ->get()
            ->map->teacher
            ->filter()
            ->unique('id')
            ->map(fn ($teacher) => [
                'id' => $teacher->id,
                'name' => $this->name($teacher),
                'first_name' => $teacher->first_name,
                'last_name' => $teacher->last_name,
                'profile_picture' => $teacher->profile_picture,
            ])
            ->sortBy(fn (array $teacher) => mb_strtolower((string) $teacher['name']))
            ->values()
            ->all();
    }

    /** Weekly sessions in the active semester timetables and joint course timetables. */
    private function schedule(string $branch, string $courseId): array
    {
        $regular = SemesterTimetableSlot::where('school_branch_id', $branch)
            ->where('course_id', $courseId)
            ->where('break', false)
            ->get(['day_of_week', 'start_time', 'end_time', 'teacher_id'])
            ->map(fn ($slot) => ['day' => $slot->day_of_week, 'start' => $slot->getRawOriginal('start_time'), 'end' => $slot->getRawOriginal('end_time'), 'teacher_id' => $slot->teacher_id]);

        $jointIds = SemesterJointCourse::where('school_branch_id', $branch)->where('course_id', $courseId)->pluck('id');
        $joint = $jointIds->isEmpty() ? collect() : JointCourseSlot::where('school_branch_id', $branch)
            ->whereIn('semester_joint_course_id', $jointIds)
            ->get(['day', 'start_time', 'end_time', 'teacher_id'])
            ->map(fn ($slot) => ['day' => $slot->day, 'start' => $slot->getRawOriginal('start_time'), 'end' => $slot->getRawOriginal('end_time'), 'teacher_id' => $slot->teacher_id]);

        $sessions = $regular->concat($joint);

        return [
            'weekly_sessions' => $sessions->count(),
            'weekly_minutes' => (int) $sessions->sum(fn (array $slot) => $this->minutes($slot['start'], $slot['end'])),
            'joint_sessions' => $joint->count(),
            'scheduled_teacher_count' => $sessions->pluck('teacher_id')->filter()->unique()->count(),
            'days' => $this->days($sessions),
        ];
    }

    /** Exam papers in the active exam timetables, the next one, and how many students were graded. */
    private function exams(string $branch, string $courseId): array
    {
        $papers = ExamTimetableSlot::where('school_branch_id', $branch)
            ->where('course_id', $courseId)
            ->get(['date', 'start_time']);
        $today = now()->startOfDay();
        $next = $papers
            ->map(fn ($paper) => $paper->date ? Carbon::parse($paper->date) : null)
            ->filter(fn (?Carbon $date) => $date && $date->gte($today))
            ->sort()
            ->first();

        return [
            'paper_count' => $papers->count(),
            'next_paper_date' => $next?->toDateString(),
            'graded_count' => ExamScore::where('school_branch_id', $branch)->where('course_id', $courseId)->distinct()->count('candidate_id'),
        ];
    }

    /** The days the course is taught, in week order. */
    private function days(Collection $sessions): array
    {
        $order = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $days = $sessions->pluck('day')->filter()->map(fn ($day) => mb_strtolower((string) $day))->unique();

        return collect($order)->filter(fn ($day) => $days->contains($day))->values()->all();
    }

    private function minutes(?string $start, ?string $end): int
    {
        $toMinutes = fn (?string $time) => preg_match('/(\d{1,2}):(\d{2})/', (string) $time, $m) ? ((int) $m[1]) * 60 + (int) $m[2] : null;
        $from = $toMinutes($start);
        $to = $toMinutes($end);

        return $from !== null && $to !== null && $to > $from ? $to - $from : 0;
    }

    private function name($teacher): ?string
    {
        $name = trim(($teacher->first_name ?? '') . ' ' . ($teacher->last_name ?? ''));

        return $name !== '' ? $name : $teacher->name;
    }
}
