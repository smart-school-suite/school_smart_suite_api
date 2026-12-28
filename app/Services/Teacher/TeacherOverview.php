<?php

namespace App\Services\Teacher;

use App\Models\Courses;
use App\Models\ExamTimetable\ExamInvigilator;
use App\Models\ExamTimetable\ExamSessionInvigilator;
use App\Models\InstructorAvailability;
use App\Models\Teacher;
use App\Models\TeacherCoursePreference;
use App\Services\Course\WeeklyLoad;
use Carbon\Carbon;

/**
 * What a teacher's details drawer shows beyond their profile: the courses and
 * specialties they teach, how much of the week they teach in the active
 * timetables, the semesters they gave their availability for, and the exam
 * sessions they invigilate.
 */
class TeacherOverview
{
    public function for(Teacher $teacher): array
    {
        $branch = $teacher->school_branch_id;

        return [
            'avatar' => $teacher->currentAvatar?->object_key,
            'specialties' => $teacher->specialties()
                ->wherePivot('school_branch_id', $branch)
                ->with('level')
                ->get()
                ->map(fn ($specialty) => [
                    'id' => $specialty->id,
                    'specialty_name' => $specialty->specialty_name,
                    'level_name' => $specialty->level?->name,
                ])
                ->sortBy(fn (array $specialty) => mb_strtolower((string) $specialty['specialty_name']))
                ->values()
                ->all(),
            'courses' => $this->courses($branch, $teacher->id),
            'schedule' => $this->schedule($branch, $teacher->id),
            'availability' => $this->availability($branch, $teacher->id),
            'invigilation' => $this->invigilation($branch, $teacher),
        ];
    }

    /** The courses the teacher chose as ones they can teach, by code. */
    private function courses(string $branch, string $teacherId): array
    {
        $courseIds = TeacherCoursePreference::where('school_branch_id', $branch)->where('teacher_id', $teacherId)->pluck('course_id');

        return Courses::where('school_branch_id', $branch)
            ->whereIn('id', $courseIds)
            ->with('semester:id,name')
            ->orderBy('course_code')
            ->get(['id', 'course_code', 'course_title', 'credit', 'semester_id'])
            ->map(fn (Courses $course) => [
                'id' => $course->id,
                'course_code' => $course->course_code,
                'course_title' => $course->course_title,
                'credit' => $course->credit,
                'semester' => $course->semester?->name,
            ])
            ->all();
    }

    private function schedule(string $branch, string $teacherId): array
    {
        $load = app(WeeklyLoad::class);
        $summary = $load->summary($load->sessions($branch, ['teacher_id' => $teacherId], fn ($query) => $query->where('teacher_id', $teacherId)));
        unset($summary['scheduled_teacher_count']);

        return $summary;
    }

    /** The semesters the teacher was asked for their availability, and how many they answered. */
    private function availability(string $branch, string $teacherId): array
    {
        $availabilities = InstructorAvailability::where('school_branch_id', $branch)
            ->where('teacher_id', $teacherId)
            ->withCount('instructorAvailabilitySlot as slot_count')
            ->get(['id']);

        return [
            'semester_count' => $availabilities->count(),
            'given_count' => $availabilities->where('slot_count', '>', 0)->count(),
        ];
    }

    /** The exam sessions the teacher invigilates in the active exam timetables, and the next one. */
    private function invigilation(string $branch, Teacher $teacher): array
    {
        $invigilatorIds = ExamInvigilator::where('school_branch_id', $branch)
            ->where('actorable_type', $teacher->getMorphClass())
            ->where('actorable_id', $teacher->id)
            ->pluck('id');
        if ($invigilatorIds->isEmpty()) {
            return ['session_count' => 0, 'next_session_date' => null];
        }

        $dates = ExamSessionInvigilator::where('school_branch_id', $branch)
            ->whereIn('invigilator_id', $invigilatorIds)
            ->with('slot:id,date')
            ->get(['id', 'exam_slot_id'])
            ->map(fn ($session) => $session->slot?->date ? Carbon::parse($session->slot->date) : null);
        $today = now()->startOfDay();
        $next = $dates->filter(fn (?Carbon $date) => $date && $date->gte($today))->sort()->first();

        return ['session_count' => $dates->count(), 'next_session_date' => $next?->toDateString()];
    }
}
