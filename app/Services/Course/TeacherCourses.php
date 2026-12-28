<?php

namespace App\Services\Course;

use App\Models\Courses;
use App\Models\Teacher;
use App\Services\Teacher\TeacherLessons;
use App\Support\Teacher\BranchTag;
use Illuminate\Support\Collection;

/** The courses a teacher teaches, for the teacher app's Courses tab. */
class TeacherCourses
{
    public function __construct(private TeacherLessons $lessons) {}

    /**
     * In semester order: [['semesterId', 'semester', 'courses' => [[
     *   'id', 'course_code', 'course_title', 'credit', 'description', 'status',
     *   'types', 'joint_course_status', 'weekly_lessons',
     *   'classes' => [['specialty_id', 'specialty_name', 'level_name', 'level_number', 'department_name']],
     *   'school_branch',
     * ]]]]
     */
    public function forTeacher(Teacher $teacher): array
    {
        $lessons = $this->lessons->forTeacher($teacher);
        $perWeek = $lessons->countBy('course_id');
        $branch = BranchTag::for($teacher->school_branch_id);

        return $this->lessons->courses($teacher, $lessons)
            ->sortBy(fn (Courses $course) => $course->semester?->count ?? PHP_INT_MAX)
            ->groupBy(fn (Courses $course) => (string) $course->semester_id)
            ->map(fn (Collection $courses) => [
                'semesterId' => $courses->first()->semester_id,
                'semester' => $courses->first()->semester?->name,
                'courses' => $courses->sortBy('course_code')->map(fn (Courses $course) => [
                    ...$course->only(['id', 'course_code', 'course_title', 'credit', 'description', 'status']),
                    'types' => $course->types->map(fn ($type) => $type->only(['id', 'name', 'key', 'description']))->values()->all(),
                    'joint_course_status' => $course->specialties->count() > 1,
                    'weekly_lessons' => $perWeek->get($course->id, 0),
                    'classes' => $course->specialties->map(fn ($specialty) => [
                        ...TeacherLessons::classOf($specialty),
                        'department_name' => $specialty->department?->department_name,
                    ])->values()->all(),
                    'school_branch' => $branch,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }
}
