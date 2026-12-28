<?php

namespace App\Jobs\SemesterTimetable\Concerns;

use App\Models\Course\CourseSpecialty;
use App\Models\Courses;
use App\Models\Hall;
use App\Models\SchoolSemester;
use App\Models\SpecialtyHall;
use App\Models\Teacher;
use App\Models\Teacher\TeacherSpecialty;
use App\Models\TeacherCoursePreference;
use App\Services\JointCourse\JointCoursePeriods;
use Illuminate\Support\Collection;

/**
 * Gathers the teachers, courses, halls and joint courses a semester timetable
 * is generated from, for both generation modes. Every setup problem found
 * (no teachers, no halls, a course without a teacher...) is collected as a
 * user error instead of thrown, so they are all reported together and shown
 * in the errors drawer.
 *
 * Returns: teachers as TeacherSpecialty rows, teacher courses as
 * TeacherCoursePreference rows, halls as Hall models.
 *
 * Needs CollectsUserErrors and $currentSchool.
 */
trait GathersGenerationData
{
    protected function getTeachers(string $branchId, object $specialty): Collection
    {
        $teacherPreferences = TeacherSpecialty::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialty->id)
            ->with(['teacher' => fn($q) => $q->inBranch($branchId, 'active')])
            ->get();

        if ($teacherPreferences->isEmpty()) {
            $this->addUserError(
                'No Teachers Assigned',
                "No teachers have been assigned to {$specialty->specialty_name} {$specialty->level->name}. Please assign teachers to this specialty before generating a timetable.",
                [
                    'specialty_name' => $specialty->specialty_name,
                    'level_name' => $specialty->level->name,
                    'specialty_id' => $specialty->id,
                    'reason' => 'no_assignments',
                    "path" => "/teacher-specialty"
                ]
            );
            return collect();
        }

        $activeTeachers = $teacherPreferences->filter(function ($preference) {
            return $preference->teacher && $preference->teacher->status === 'active';
        });

        $inactiveTeachers = $teacherPreferences->filter(function ($preference) {
            return !$preference->teacher || $preference->teacher->status !== 'active';
        });

        if ($activeTeachers->isEmpty()) {
            $inactiveCount = $inactiveTeachers->count();
            $inactiveTeacherNames = $inactiveTeachers->pluck('teacher.name')->filter()->values()->toArray();

            $this->addUserError(
                'No Active Teachers Available',
                "{$specialty->specialty_name} {$specialty->level->name} has {$inactiveCount} teacher(s) assigned, but none are active. Please activate at least one teacher before generating a timetable. Inactive teachers: " . implode(', ', $inactiveTeacherNames),
                [
                    'specialty_name' => $specialty->specialty_name,
                    'level_name' => $specialty->level->name,
                    'specialty_id' => $specialty->id,
                    'total_assigned_teachers' => $teacherPreferences->count(),
                    'inactive_teacher_count' => $inactiveCount,
                    'inactive_teacher_names' => $inactiveTeacherNames,
                    'reason' => 'no_active_teachers',
                    "path" => "/teacher"
                ]
            );
            return collect();
        }

        return $activeTeachers;
    }
    protected function getTeacherCourses(string $branchId, array $teacherIds, SchoolSemester $schoolSemester): Collection
    {
        $specialty = $schoolSemester->schoolYear->specialty;
        $level = $schoolSemester->schoolYear->specialty->level;
        $specialtyId = $schoolSemester->schoolYear->specialty->id;
        $semesterId = $schoolSemester->semester_id;
        $semester = $schoolSemester->semester;
        $allCoursesForSpecialty = CourseSpecialty::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialtyId)
            ->whereHas('course', fn($q) => $q->where('school_branch_id', $branchId)->where('semester_id', $semesterId))
            ->with(['course'])
            ->get();

        if ($allCoursesForSpecialty->isEmpty()) {
            $this->addUserError(
                'No Courses Created',
                "No courses have been created for {$specialty->specialty_name} {$level->name} in {$semester->name}. Please create and assign courses to this specialty before generating a timetable.",
                [
                    'specialty_name' => $specialty->specialty_name ?? null,
                    'level_name' => $level->name ?? null,
                    'semester_name' => $semester->name ?? null,
                    'specialty_id' => $specialtyId ?? null,
                    'semester_id' => $semesterId ?? null,
                    'branch_id' => $branchId,
                    'reason' => 'no_courses_created',
                    'path' => "/courses"
                ]
            );
            return collect();
        }

        // FIXED: Get active course IDs using a more reliable approach
        // First, get all course IDs for this specialty that have active status
        $activeCourseIds = CourseSpecialty::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialtyId)
            ->whereHas(
                'course',
                fn($q) => $q
                    ->where('school_branch_id', $branchId)
                    ->where('semester_id', $semesterId)
                    ->where('status', 'active')
            )
            ->pluck('course_id')
            ->toArray();

        // Then, filter out courses that are also assigned to other specialties
        $courseIdsWithOtherSpecialties = CourseSpecialty::where('school_branch_id', $branchId)
            ->whereIn('course_id', $activeCourseIds)
            ->where('specialty_id', '!=', $specialtyId)
            ->pluck('course_id')
            ->unique()
            ->toArray();

        // Remove courses that belong to other specialties
        $activeCourseIds = array_values(array_diff($activeCourseIds, $courseIdsWithOtherSpecialties));

        $deactivatedCourses = $allCoursesForSpecialty->filter(function ($courseSpecialty) use ($activeCourseIds) {
            return !in_array($courseSpecialty->course_id, $activeCourseIds);
        });

        if (empty($activeCourseIds) && $deactivatedCourses->isNotEmpty()) {
            $deactivatedCourseNames = $deactivatedCourses->pluck('course.course_title')->filter()->values()->toArray();

            $this->addUserError(
                'All Courses Are Deactivated',
                "There are " . $deactivatedCourses->count() . " course(s) assigned to {$specialty->specialty_name} {$level->name}, but all are deactivated. Please activate at least one course before generating a timetable. Deactivated courses: " . implode(', ', array_slice($deactivatedCourseNames, 0, 3)) . ($deactivatedCourses->count() > 3 ? " and " . ($deactivatedCourses->count() - 3) . " more" : ""),
                [
                    'specialty_name' => $specialty->specialty_name ?? null,
                    'level_name' => $level->name ?? null,
                    'semester_name' => $semester->name ?? null,
                    'total_courses' => $allCoursesForSpecialty->count(),
                    'deactivated_course_count' => $deactivatedCourses->count(),
                    'deactivated_course_names' => $deactivatedCourseNames,
                    'specialty_id' => $specialtyId,
                    'semester_id' => $semesterId,
                    'branch_id' => $branchId,
                    'reason' => 'all_courses_deactivated',
                    'path' => '/courses?status=inactive'
                ]
            );
            return collect();
        }

        if (empty($activeCourseIds)) {
            $this->addUserError(
                'No Active Courses Available',
                "No active courses found for {$specialty->specialty_name} {$level->name} in {$semester->name}. Please ensure courses are assigned to this specialty and are active.",
                [
                    'specialty_name' => $specialty->specialty_name ?? null,
                    'level_name' => $level->name ?? null,
                    'semester_name' => $semester->name ?? null,
                    'specialty_id' => $specialtyId ?? null,
                    'semester_id' => $semesterId ?? null,
                    'branch_id' => $branchId,
                    'reason' => 'no_active_courses',
                    'path' => '/courses?status=active'
                ]
            );
            return collect();
        }

        $teacherCourses = TeacherCoursePreference::where('school_branch_id', $branchId)
            ->whereIn('teacher_id', $teacherIds)
            ->whereIn('course_id', $activeCourseIds)
            ->with(['course.courseSpecialties', 'teacher'])
            ->get();

        $assignedCourseIds = $teacherCourses->pluck('course_id')->unique()->toArray();
        $unassignedCourses = collect($activeCourseIds)->filter(function ($courseId) use ($assignedCourseIds) {
            return !in_array($courseId, $assignedCourseIds);
        });

        // With no usable teacher for the specialty that problem is already
        // reported, and every course would repeat it.
        if ($unassignedCourses->isNotEmpty() && !empty($teacherIds)) {
            $this->reportCoursesWithoutTeachers($branchId, $unassignedCourses->values()->all(), $allCoursesForSpecialty);
        }

        return $teacherCourses;
    }
    /**
     * One problem per course no active teacher can teach, so the drawer lists
     * each course with a link to where it is fixed: assign a teacher to it,
     * or activate the teacher who is assigned.
     */
    private function reportCoursesWithoutTeachers(string $branchId, array $courseIds, Collection $courseSpecialties): void
    {
        $assignments = TeacherCoursePreference::where('school_branch_id', $branchId)
            ->whereIn('course_id', $courseIds)
            ->with(['teacher' => fn($q) => $q->inBranch($branchId)])
            ->get()
            ->groupBy('course_id');

        foreach ($courseIds as $courseId) {
            $course = $courseSpecialties->firstWhere('course_id', $courseId)?->course;
            $title = $course?->course_title ?? 'A course';
            $label = $course?->course_code ? "{$title} ({$course->course_code})" : $title;
            $assigned = ($assignments[$courseId] ?? collect())->pluck('teacher')->filter();
            $inactiveTeachers = $assigned->reject(fn($teacher) => $teacher->status === 'active')->pluck('name')->filter()->values()->all();
            // Active and assigned to the course, but not to this specialty.
            $outsideSpecialty = $assigned->filter(fn($teacher) => $teacher->status === 'active')->pluck('name')->filter()->values()->all();

            if (!empty($outsideSpecialty)) {
                $names = implode(', ', $outsideSpecialty);
                $this->addUserError(
                    "{$title} Has No Teacher In This Specialty",
                    "{$label} is taught by {$names}, who " . (count($outsideSpecialty) === 1 ? 'is' : 'are') . " not assigned to this specialty. Assign the teacher to the specialty, or assign another teacher to the course, then generate again.",
                    [
                        'course_id' => $courseId,
                        'course_title' => $title,
                        'teacher_names' => $outsideSpecialty,
                        'reason' => 'course_teacher_outside_specialty',
                        'path' => '/teacher-specialty',
                    ]
                );
                continue;
            }

            if (!empty($inactiveTeachers)) {
                $names = implode(', ', $inactiveTeachers);
                $this->addUserError(
                    "{$title} Has No Active Teacher",
                    "{$label} is assigned to {$names}, but " . (count($inactiveTeachers) === 1 ? 'this teacher is' : 'these teachers are') . " inactive. Activate a teacher or assign another one to the course, then generate again.",
                    [
                        'course_id' => $courseId,
                        'course_title' => $title,
                        'inactive_teacher_names' => $inactiveTeachers,
                        'reason' => 'course_has_inactive_teachers',
                        'path' => '/teacher',
                    ]
                );
                continue;
            }

            $this->addUserError(
                "{$title} Has No Teacher",
                "No teacher is assigned to teach {$label}. Assign a teacher to the course, then generate again.",
                [
                    'course_id' => $courseId,
                    'course_title' => $title,
                    'reason' => 'course_without_teacher',
                    'path' => '/teacher-course',
                ]
            );
        }
    }
    protected function getHalls(string $branchId, object $specialty): Collection
    {
        $specialtyName = trim(($specialty->specialty_name ?? '') . ' ' . ($specialty->level->name ?? ''));
        $specialtyHalls = SpecialtyHall::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialty->id)
            ->with(['hall.types'])
            ->get();

        if ($specialtyHalls->isEmpty()) {
            $hallCount = Hall::where('school_branch_id', $branchId)->count();

            if ($hallCount === 0) {
                $this->addUserError(
                    'No Halls Created',
                    "No halls have been created for this school branch. Please create halls, assign them to {$specialtyName}, then generate again.",
                    [
                        'branch_id' => $branchId,
                        'specialty_name' => $specialty->specialty_name ?? null,
                        'level_name' => $specialty->level->name ?? null,
                        'reason' => 'no_halls_created',
                        'path' => "/hall"
                    ]
                );
            } else {
                $this->addUserError(
                    'No Halls Assigned to Specialty',
                    "The school has {$hallCount} hall(s), but none are assigned to {$specialtyName}. Please assign halls to this specialty before generating a timetable.",
                    [
                        'specialty_name' => $specialty->specialty_name ?? null,
                        'level_name' => $specialty->level->name ?? null,
                        'specialty_id' => $specialty->id,
                        'total_halls_available' => $hallCount,
                        'branch_id' => $branchId,
                        'reason' => 'no_halls_assigned_to_specialty',
                        'path' => "/specialty-hall"
                    ]
                );
            }

            return collect();
        }

        $halls = $specialtyHalls->pluck('hall')->filter()->values();
        $availableHalls = $halls->filter(fn($hall) => $hall->status === 'available');

        if ($availableHalls->isEmpty()) {
            $this->addUserError(
                'No Available Halls',
                "All {$specialtyHalls->count()} hall(s) assigned to {$specialtyName} are unavailable. Please make at least one of them available, or assign another hall, before generating a timetable.",
                [
                    'specialty_name' => $specialty->specialty_name ?? null,
                    'level_name' => $specialty->level->name ?? null,
                    'total_halls_assigned' => $specialtyHalls->count(),
                    'unavailable_hall_names' => $halls->pluck('name')->filter()->values()->all(),
                    'specialty_id' => $specialty->id,
                    'branch_id' => $branchId,
                    'reason' => 'no_available_halls',
                    'path' => "/hall"
                ]
            );
            return collect();
        }

        $typedHalls = $availableHalls->filter(fn($hall) => $hall->types->isNotEmpty())->values();

        if ($typedHalls->isEmpty()) {
            $this->addUserError(
                'Halls Have No Type',
                "None of the {$availableHalls->count()} available hall(s) assigned to {$specialtyName} has a hall type. Please give at least one hall a type (for example lecture hall or laboratory) before generating a timetable.",
                [
                    'specialty_name' => $specialty->specialty_name ?? null,
                    'level_name' => $specialty->level->name ?? null,
                    'total_halls_assigned' => $availableHalls->count(),
                    'hall_names' => $availableHalls->pluck('name')->filter()->values()->all(),
                    'specialty_id' => $specialty->id,
                    'branch_id' => $branchId,
                    'reason' => 'halls_without_type',
                    'path' => "/hall"
                ]
            );
            return collect();
        }

        return $typedHalls;
    }
    /**
     * A requested assignment generation could not place as asked: its
     * teacher no longer teaches the course for this class (unassigned,
     * inactive or not in the specialty), or its hall is not one the class
     * can use. Each one is listed so it can be changed in the requested
     * assignments settings. Skipped when the teachers or halls themselves
     * are missing, which is already reported.
     */
    protected function checkRequestedAssignments(array $assignments, Collection $teacherCourses, Collection $halls): void
    {
        if (empty($assignments) || $teacherCourses->isEmpty() || $halls->isEmpty()) {
            return;
        }

        $teaches = $teacherCourses->map(fn($row) => "{$row->teacher_id}:{$row->course_id}")->flip();
        $hallIds = $halls->pluck('id')->flip();
        $courses = Courses::whereIn('id', array_column($assignments, 'course_id'))->pluck('course_title', 'id');
        $teachers = Teacher::whereIn('id', array_column($assignments, 'teacher_id'))->pluck('name', 'id');
        $hallNames = Hall::whereIn('id', array_column($assignments, 'hall_id'))->pluck('name', 'id');

        foreach ($assignments as $assignment) {
            $course = $courses[$assignment['course_id'] ?? ''] ?? 'A course';
            $teacher = $teachers[$assignment['teacher_id'] ?? ''] ?? 'the teacher';
            $hall = $hallNames[$assignment['hall_id'] ?? ''] ?? 'the hall';
            $when = ucfirst($assignment['day'] ?? '') . ' ' . ($assignment['start_time'] ?? '') . '–' . ($assignment['end_time'] ?? '');
            $reasons = [];

            if (!isset($teaches[($assignment['teacher_id'] ?? '') . ':' . ($assignment['course_id'] ?? '')])) {
                $reasons[] = "{$teacher} can't teach {$course} for this class: they are not assigned to the course, are inactive or don't teach this specialty";
            }
            if (!isset($hallIds[$assignment['hall_id'] ?? ''])) {
                $reasons[] = "{$hall} can't be used by this class: it is not assigned to the specialty, is unavailable or has no hall type";
            }

            if ($reasons) {
                $this->addUserError(
                    "Requested Assignment For {$course} Can't Be Placed",
                    "{$course} with {$teacher} in {$hall} on {$when}: " . implode('; ', $reasons) . '. Change or remove it in the requested assignments, then generate again.',
                    [
                        'course_id' => $assignment['course_id'] ?? null,
                        'teacher_id' => $assignment['teacher_id'] ?? null,
                        'hall_id' => $assignment['hall_id'] ?? null,
                        'day' => $assignment['day'] ?? null,
                        'start_time' => $assignment['start_time'] ?? null,
                        'end_time' => $assignment['end_time'] ?? null,
                        'reason' => 'requested_assignment_not_placeable',
                    ]
                );
            }
        }
    }
    protected function getJointCourses(SchoolSemester $schoolSemester): ?array
    {
        $jointCourses = app(JointCoursePeriods::class)->forSchoolSemester($this->currentSchool->id, $schoolSemester->id);

        foreach ($jointCourses['missing'] as $course) {
            $this->addUserError(
                'Joint Course Has No Time',
                "{$course['course_title']} is shared with other specialties but has no time set yet. Set its time on the joint course timetable page, then generate again.",
                [
                    'course_id' => $course['course_id'],
                    'semester_joint_course_id' => $course['semester_joint_course_id'],
                    'reason' => 'joint_course_without_slots',
                    'path' => '/joint-course-timetable',
                ]
            );
        }

        return $jointCourses['periods'] ?: null;
    }
}
