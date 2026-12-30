<?php

namespace App\Services\CourseMaterial;

use App\Exceptions\AppException;
use App\Models\CourseMaterial\CourseMaterial;
use App\Models\Courses;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Course\CourseService;
use App\Services\Semester\TeacherSemesters;
use App\Services\Teacher\TeacherLessons;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who can use which course materials.
 *
 * - A teacher: the materials of the courses they teach now, in the school
 *   branches they can use now. They see their own and what colleagues have
 *   published, and change only their own.
 * - A student: published materials of the courses of their class.
 *
 * What someone may not use is "not found", so nobody learns what exists
 * elsewhere. The school branch always comes from the account, never from the
 * request.
 */
class MaterialAccess
{
    public function __construct(
        private TeacherSemesters $semesters,
        private TeacherLessons $lessons,
        private CourseService $courses,
    ) {}

    /** The course, when the teacher teaches it. */
    public function taughtCourse(Teacher $teacher, string $courseId): Courses
    {
        $branchId = Courses::whereKey($courseId)->value('school_branch_id');
        $course = $branchId ? $this->taughtCourses($teacher, $branchId)->firstWhere('id', $courseId) : null;

        return $course ?? throw new AppException(
            'COURSE_NOT_FOUND',
            404,
            'Course Not Found',
            'This course is not one of yours. If you were just given it, refresh your courses and try again.'
        );
    }

    /** The courses the teacher teaches, in one of their branches or in all of them. */
    public function taughtCourses(Teacher $teacher, ?string $schoolBranchId = null): Collection
    {
        return $this->semesters->branches($teacher)
            ->when($schoolBranchId, fn (Collection $all) => $all->where('school_branch_id', $schoolBranchId))
            ->flatMap(fn (Teacher $inBranch) => $this->lessons->courses($inBranch, $this->lessons->forTeacher($inBranch)))
            ->values();
    }

    /** What the teacher sees, in all their courses or in one. */
    public function forTeacher(Teacher $teacher, ?string $courseId = null): Builder
    {
        $courseIds = $courseId ? [$this->taughtCourse($teacher, $courseId)->id] : $this->taughtCourses($teacher)->pluck('id');

        return self::seenByTeacher($teacher, $courseIds);
    }

    /** Of courses already known to be theirs: their own materials, and what colleagues have published. */
    public static function seenByTeacher(Teacher $teacher, iterable $courseIds): Builder
    {
        return CourseMaterial::whereIn('course_id', $courseIds)
            ->where(fn (Builder $query) => $query->where('teacher_id', $teacher->id)->orWhere('status', CourseMaterial::PUBLISHED));
    }

    public function forStudent(Student $student): Builder
    {
        return CourseMaterial::where('school_branch_id', $student->school_branch_id)
            ->where('status', CourseMaterial::PUBLISHED)
            ->whereIn('course_id', $this->courses->coursesOfStudent($student)->select('courses.id'));
    }

    public function teacherMaterial(Teacher $teacher, string $materialId): CourseMaterial
    {
        $material = CourseMaterial::find($materialId);
        $visible = $material
            && ($material->teacher_id === $teacher->id || $material->status === CourseMaterial::PUBLISHED)
            // A course they don't teach (any more) takes its materials with it.
            && $this->taughtCourses($teacher, $material->school_branch_id)->contains('id', $material->course_id);

        return $visible ? $material : $this->notFound();
    }

    /** A material the teacher may change: one they uploaded. */
    public function ownMaterial(Teacher $teacher, string $materialId): CourseMaterial
    {
        $material = $this->teacherMaterial($teacher, $materialId);
        if ($material->teacher_id !== $teacher->id) {
            throw new AppException('NOT_YOUR_MATERIAL', 403, 'Not Your Material', 'Only the teacher who uploaded this material can change it.');
        }

        return $material;
    }

    public function studentMaterial(Student $student, string $materialId): CourseMaterial
    {
        return $this->forStudent($student)->find($materialId) ?? $this->notFound();
    }

    private function notFound(): never
    {
        throw new AppException('MATERIAL_NOT_FOUND', 404, 'Material Not Found', 'This material was removed or is not available to you.');
    }
}
