<?php

namespace App\Services\Course;

use App\Models\Course\SemesterJointCourse;
use App\Models\Courses;
use App\Models\Exam\ExamScore;
use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\Studentresit;
use App\Models\TeacherCoursePreference;
use Carbon\Carbon;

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
            ->with('teacher.currentAvatar')
            ->get()
            ->map->teacher
            ->filter()
            ->unique('id')
            ->map(fn ($teacher) => [
                'id' => $teacher->id,
                'name' => $this->name($teacher),
                'first_name' => $teacher->first_name,
                'last_name' => $teacher->last_name,
                'profile_picture' => $teacher->currentAvatar?->object_key,
            ])
            ->sortBy(fn (array $teacher) => mb_strtolower((string) $teacher['name']))
            ->values()
            ->all();
    }

    /** Weekly sessions in the active semester timetables and joint course timetables. */
    private function schedule(string $branch, string $courseId): array
    {
        $load = app(WeeklyLoad::class);
        $jointIds = SemesterJointCourse::where('school_branch_id', $branch)->where('course_id', $courseId)->pluck('id');
        $sessions = $load->sessions($branch, ['course_id' => $courseId], fn ($query) => $query->whereIn('semester_joint_course_id', $jointIds));
        $summary = $load->summary($sessions);
        unset($summary['course_count']);

        return $summary;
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

    private function name($teacher): ?string
    {
        $name = trim(($teacher->first_name ?? '') . ' ' . ($teacher->last_name ?? ''));

        return $name !== '' ? $name : $teacher->name;
    }
}
