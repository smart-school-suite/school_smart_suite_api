<?php

namespace App\Jobs\SemesterTimetable\Concerns;

use App\Models\Course\CourseSpecialty;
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
            ->with(['teacher' => fn($q) => $q->where('status', 'active')])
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

        if ($teacherCourses->isEmpty() && $unassignedCourses->isNotEmpty()) {
            $activeCourseNames = $allCoursesForSpecialty->filter(function ($courseSpecialty) use ($activeCourseIds) {
                return in_array($courseSpecialty->course_id, $activeCourseIds);
            })->pluck('course.course_title')->filter()->values()->toArray();

            $teachers = Teacher::whereIn('id', $teacherIds)->get();
            $activeTeachers = $teachers->filter(fn($teacher) => $teacher->status === 'active');
            $inactiveTeachers = $teachers->filter(fn($teacher) => $teacher->status !== 'active');

            if ($activeTeachers->isEmpty() && $inactiveTeachers->isNotEmpty()) {
                $this->addUserError(
                    'All Teachers Are Inactive',
                    "There are " . count($teacherIds) . " teacher(s) assigned to {$specialty->specialty_name} {$level->name}, but all are inactive. Please activate at least one teacher before generating a timetable.",
                    [
                        'total_teachers' => count($teacherIds),
                        'inactive_teacher_count' => $inactiveTeachers->count(),
                        'inactive_teacher_names' => $inactiveTeachers->pluck('name')->values()->toArray(),
                        'active_course_count' => count($activeCourseIds),
                        'active_course_names' => $activeCourseNames,
                        'specialty_id' => $specialtyId,
                        'semester_id' => $semesterId,
                        'branch_id' => $branchId,
                        'reason' => 'all_teachers_inactive_for_courses',
                        'path' => "/teacher-course"
                    ]
                );
            } else {
                $this->addUserError(
                    'No Teachers Assigned to Courses',
                    "There are " . count($activeCourseIds) . " active course(s) that need to be taught, but no teachers have been assigned to any of them. Please assign teachers to courses before generating a timetable.",
                    [
                        'active_course_count' => count($activeCourseIds),
                        'active_course_names' => $activeCourseNames,
                        'total_teachers_available' => count($teacherIds),
                        'active_teachers_count' => $activeTeachers->count(),
                        'specialty_id' => $specialtyId,
                        'semester_id' => $semesterId,
                        'branch_id' => $branchId,
                        'reason' => 'no_teacher_course_assignments',
                        'path' => "/teacher-course"
                    ]
                );
            }
            return collect();
        }

        if ($unassignedCourses->isNotEmpty()) {
            $unassignedCourseNames = $allCoursesForSpecialty->filter(function ($courseSpecialty) use ($unassignedCourses) {
                return in_array($courseSpecialty->course_id, $unassignedCourses->toArray());
            })->pluck('course.course_title')->filter()->values()->toArray();

            // Check if specific courses have teachers but they are inactive
            $courseTeacherAssignments = TeacherCoursePreference::where('school_branch_id', $branchId)
                ->whereIn('course_id', $unassignedCourses->toArray())
                ->with(['teacher'])
                ->get();

            $coursesWithInactiveTeachers = [];
            foreach ($unassignedCourses as $courseId) {
                $assignments = $courseTeacherAssignments->where('course_id', $courseId);
                if ($assignments->isNotEmpty()) {
                    $hasActiveTeacher = $assignments->contains(fn($assignment) => $assignment->teacher && $assignment->teacher->status === 'active');
                    if (!$hasActiveTeacher) {
                        $course = $allCoursesForSpecialty->firstWhere('course_id', $courseId);
                        if ($course) {
                            $coursesWithInactiveTeachers[] = $course->course->course_title;
                        }
                    }
                }
            }

            if (!empty($coursesWithInactiveTeachers)) {
                $this->addUserError(
                    'Teachers for Some Courses Are Inactive',
                    count($coursesWithInactiveTeachers) . " course(s) have teachers assigned, but those teachers are inactive. Please activate the teachers or assign different teachers to these courses.",
                    [
                        'unassigned_course_count' => $unassignedCourses->count(),
                        'unassigned_course_names' => $unassignedCourseNames,
                        'courses_with_inactive_teachers' => $coursesWithInactiveTeachers,
                        'specialty_id' => $specialtyId,
                        'semester_id' => $semesterId,
                        'branch_id' => $branchId,
                        'reason' => 'courses_have_inactive_teachers',
                        'is_warning' => true,
                        'path' => "/courses"
                    ]
                );
            } else {
                $this->addUserError(
                    'Some Courses Have No Teachers',
                    count($unassignedCourses) . " active course(s) have no teachers assigned. These courses will be skipped during timetable generation. Please assign teachers to these courses.",
                    [
                        'total_active_courses' => count($activeCourseIds),
                        'assigned_course_count' => count($assignedCourseIds),
                        'unassigned_course_count' => $unassignedCourses->count(),
                        'unassigned_course_names' => $unassignedCourseNames,
                        'specialty_id' => $specialtyId,
                        'semester_id' => $semesterId,
                        'branch_id' => $branchId,
                        'reason' => 'some_courses_unassigned',
                        'is_warning' => true,
                        'path' => '/teacher-course'
                    ]
                );
            }
        }

        return $teacherCourses;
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
