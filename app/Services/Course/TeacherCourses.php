<?php

namespace App\Services\Course;

use App\Models\CourseMaterial\CourseMaterial;
use App\Models\Courses;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\CourseMaterial\MaterialAccess;
use App\Services\Semester\TeacherSemesters;
use App\Services\Teacher\TeacherLessons;
use App\Support\Teacher\BranchTag;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The courses a teacher teaches, for the teacher app's Courses tab: in every
 * school branch they can use now, the one they are in first.
 */
class TeacherCourses
{
    public function __construct(
        private TeacherLessons $lessons,
        private TeacherSemesters $semesters,
    ) {}

    /**
     * In semester order: [['semesterId', 'semester', 'courses' => [[
     *   'id', 'course_code', 'course_title', 'credit', 'description', 'status',
     *   'types', 'joint_course_status', 'weekly_lessons',
     *   'students_count' => the current students of its classes,
     *   'classes' => [['specialty_id', 'specialty_name', 'level_name', 'level_number', 'department_name', 'students_count']],
     *   'materials' => ['count', 'hidden_count' => not published, 'last_added_at'], as the teacher sees them,
     *   'school_branch',
     * ]]]]
     */
    public function forTeacher(Teacher $teacher): array
    {
        return $this->semesters->branches($teacher)
            ->flatMap(fn (Teacher $inBranch) => $this->inBranch($inBranch))
            ->sortBy('semester_count')
            ->groupBy('semester_id')
            ->map(fn (Collection $rows) => [
                'semesterId' => $rows->first()['semester_id'] ?: null,
                'semester' => $rows->first()['semester'],
                'courses' => $rows->pluck('course')->all(),
            ])
            ->values()
            ->all();
    }

    /** The courses of the branch the teacher is in, by code, each with its semester. */
    private function inBranch(Teacher $teacher): Collection
    {
        $lessons = $this->lessons->forTeacher($teacher);
        $perWeek = $lessons->countBy('course_id');
        $branch = BranchTag::for($teacher->school_branch_id);
        $courses = $this->lessons->courses($teacher, $lessons);
        $students = $this->students($teacher->school_branch_id, $courses);
        $materials = $this->materials($teacher, $courses);

        return $courses->sortBy('course_code')->map(fn (Courses $course) => [
            'semester_id' => (string) $course->semester_id,
            'semester' => $course->semester?->name,
            'semester_count' => $course->semester?->count ?? PHP_INT_MAX,
            'course' => [
                ...$course->only(['id', 'course_code', 'course_title', 'credit', 'description', 'status']),
                'types' => $course->types->map(fn ($type) => $type->only(['id', 'name', 'key', 'description']))->values()->all(),
                'joint_course_status' => $course->specialties->count() > 1,
                'weekly_lessons' => $perWeek->get($course->id, 0),
                'students_count' => $course->specialties->unique('id')->sum(fn ($specialty) => $students[$specialty->id] ?? 0),
                'classes' => $course->specialties->map(fn ($specialty) => [
                    ...TeacherLessons::classOf($specialty),
                    'department_name' => $specialty->department?->department_name,
                    'students_count' => (int) ($students[$specialty->id] ?? 0),
                ])->values()->all(),
                'materials' => [
                    'count' => (int) ($materials->get($course->id)?->total ?? 0),
                    'hidden_count' => (int) ($materials->get($course->id)?->hidden ?? 0),
                    'last_added_at' => ($added = $materials->get($course->id)?->last_added) ? Carbon::parse($added)->toIso8601String() : null,
                ],
                'school_branch' => $branch,
            ],
        ])->values();
    }

    /** The learning materials of each course, counted: [course id => total, hidden, last_added]. */
    private function materials(Teacher $teacher, Collection $courses): Collection
    {
        return MaterialAccess::seenByTeacher($teacher, $courses->pluck('id'))
            ->selectRaw('course_id, COUNT(*) as total, SUM(CASE WHEN status = ? THEN 0 ELSE 1 END) as hidden, MAX(created_at) as last_added', [CourseMaterial::PUBLISHED])
            ->groupBy('course_id')
            ->toBase()
            ->get()
            ->keyBy('course_id');
    }

    /** How many students each of the courses' classes has, without those who dropped out: [specialty id => count]. */
    private function students(string $schoolBranchId, Collection $courses): Collection
    {
        return Student::where('school_branch_id', $schoolBranchId)
            ->whereIn('specialty_id', $courses->flatMap(fn (Courses $course) => $course->specialties->pluck('id'))->unique())
            ->where('dropout_status', false)
            ->selectRaw('specialty_id, COUNT(*) as total')
            ->groupBy('specialty_id')
            ->pluck('total', 'specialty_id')
            ->map(fn ($total) => (int) $total);
    }
}
