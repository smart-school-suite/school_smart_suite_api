<?php

namespace App\Services\Course;

use App\Services\Notification\TeacherNotifier;
use App\Support\Deletion\DeletionChecks;
use App\Notifications\AdminActivity\Messages\CourseActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Exceptions\AppException;
use App\Models\Courses;
use App\Models\SchoolSemester;
use App\Models\Specialty;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
// use App\Events\Analytics\OperationalAnalyticsEvent;
// use App\Constant\Analytics\Operational\OperationalAnalyticsEvent as OperationalEvent;
use App\Models\Course\CourseSpecialty;

class CourseService
{
    public function createCourse(array $data, object $currentSchool, object $authAdmin): Courses
    {
        $courses = Courses::where("school_branch_id", $currentSchool->id)
            ->where("course_code", $data['course_code'])
            ->where("course_title", $data['course_title'])
            ->first();
        if ($courses) {
            throw new AppException(
                "It looks like you already have a course with this title and code",
                400,
                "Duplicate Course",
                "Please choose a different title or code for this course.",
                '/courses'
            );
        }
        $course = new Courses();
        $course->course_code = $data['course_code'];
        $course->course_title = $data['course_title'];
        $course->credit = $data['credit'];
        $course->school_branch_id = $currentSchool->id;
        $course->semester_id = $data['semester_id'];
        $course->description = $data['description'] ?? null;
        $course->save();

        if (!empty($data['typeIds'])) {
            $syncData = collect($data['typeIds'])
                ->pluck('type_id')
                ->mapWithKeys(fn($typeId) => [
                    $typeId => ['school_branch_id' => $currentSchool->id],
                ])
                ->toArray();

            $course->types()->sync($syncData);
        }


        if (!empty($data['specialty_id'])) {
            $course->specialties()->sync([
                $data['specialty_id'] => [
                    'school_branch_id' => $currentSchool->id
                ]
            ]);
        }
        AdminActivityNotifier::notify(CourseActivity::created($course->id, CourseActivity::label($course)), $currentSchool, $authAdmin);
        return $course;
    }
    public function deleteCourse(string $courseId, object $currentSchool, object $authAdmin)
    {
        $course = Courses::where("school_branch_id", $currentSchool->id)->find($courseId);
        if (!$course) {
            throw new AppException(
                "Course not found",
                404,
                "Course Not Found",
                "The course you are trying to delete does not exist or has already been deleted.",
                null
            );
        }
        DeletionChecks::course($course);
        $course->delete();
        AdminActivityNotifier::notify(CourseActivity::deleted($course->id, CourseActivity::label($course)), $currentSchool, $authAdmin);
        return $course;
    }
    public function bulkDeleteCourse(array $coursesIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        $specialtyIds = [];
        try {
            DB::beginTransaction();
            foreach ($coursesIds as $courseId) {
                $course = Courses::where("school_branch_id", $currentSchool->id)->findOrFail($courseId['course_id']);
                DeletionChecks::course($course);
                $course->delete();
                $result[] = $course;
                $specialtyIds[] = $course->specialty_id;
            }
            DB::commit();
            if ($activity = CourseActivity::bulk('deleted', array_map(fn($item) => CourseActivity::label($item), $result))) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            throw new AppException(
                "One or more courses not found",
                404,
                "One or more courses not found",
                "One or more courses you are trying to delete do not exist or have already been deleted.",
                null
            );
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function updateCourse(string $courseId, array $data, object $currentSchool, object $authAdmin)
    {
        $course = Courses::where("school_branch_id", $currentSchool->id)
            ->find($courseId);
        if (!$course) {
            throw new AppException(
                "Course not found please try again",
                404,
                "Course Not Found",
                "The course you are trying to update does not exist or has already been deleted.",
                null
            );
        }

        $filteredData = array_filter($data);
        if ($filteredData['course_code'] || $filteredData['course_title']) {
            $existingCourse = Courses::where("school_branch_id", $currentSchool->id)
                ->where(function ($query) use ($filteredData) {
                    if (isset($filteredData['course_code'])) {
                        $query->where('course_code', $filteredData['course_code']);
                    }
                    if (isset($filteredData['course_title'])) {
                        $query->where('course_title', $filteredData['course_title']);
                    }
                })
                ->where('id', '!=', $courseId)
                ->first();
            if ($existingCourse) {
                throw new AppException(
                    "It looks like you already have a course with this title and code",
                    400,
                    "Duplicate Course Details",
                    "Please choose a different title or code for this course.",
                    '/courses'
                );
            }
        }

        if (!empty($updateData['typeIds'])) {
            $syncData = collect($data['typeIds'])
                ->pluck('type_id')
                ->mapWithKeys(fn($typeId) => [
                    $typeId => ['school_branch_id' => $currentSchool->id],
                ])
                ->toArray();

            $course->types()->sync($syncData);
        }

        $oldLabel = CourseActivity::label($course);
        $course->update($filteredData);
        AdminActivityNotifier::notify(CourseActivity::updated($course->id, CourseActivity::label($course), array_keys($filteredData), $oldLabel), $currentSchool, $authAdmin);
        return $course;
    }
    public function bulkUpdateCourse(array $updateCourseList, object $currentSchool, object $authAdmin)
    {
        $result = [];
        $specialtyIds = [];
        try {
            DB::beginTransaction();
            foreach ($updateCourseList as $updateCourse) {
                $course = Courses::where("school_branch_id", $currentSchool->id)->findOrFail($updateCourse['course_id']);
                $filteredData = array_filter($updateCourse);
                $course->update($filteredData);
                $result[] = $course;
                $specialtyIds[] = $course->specialty_id;
            }
            DB::commit();
            if ($activity = CourseActivity::bulk('updated', array_map(fn($item) => CourseActivity::label($item), $result))) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            throw new AppException(
                "One or more courses not found",
                404,
                "One or more courses not found",
                "One or more courses you are trying to update do not exist or have already been deleted.",
                "/courses"
            );
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We were unable to complete the Update due to a server error.",
                "/courses"
            );
        }
    }
    public function getCourses(object $currentSchool)
    {
        $courses = Courses::where("school_branch_id", $currentSchool->id)
            ->with(['specialties.level', 'semester', 'types'])
            ->withCount('specialties')
            ->having('specialties_count', '=', 1)
            ->get();


        return $courses->map(fn($course) => [
            "id" => $course->id ?? null,
            "course_code" => $course->course_code ?? null,
            "course_title" => $course->course_title ?? null,
            "course_credit" => $course->credit ?? null,
            'course_description' => $course->description ?? null,
            "semester_title" => $course->semester->name ?? null,
            "semester_count" => $course->semester->count ?? null,
            "specialty_name" => $course->specialties->first()->specialty_name ?? null,
            "level_name" => $course->specialties->first()->level->name ?? null,
            "level_number" => $course->specialties->first()->level->level ?? null,
            "status" => $course->status ?? null,
            "created_at" => $course->created_at ?? null,
            "updated_at" => $course->updated_at ?? null
        ]);
    }
    public function courseDetails(string $courseId, object $currentSchool)
    {
        try {
            $course = Courses::where('school_branch_id', $currentSchool->id)
                ->with(['courseSpecialty.specialty.level', 'courseSpecialty.specialty.department', 'semester', 'types'])
                ->findorFail($courseId);
            // Teachers, weekly load, exams and resits: the details drawer reads these.
            $course->setAttribute('overview', app(CourseOverview::class)->for($course));
            return $course;
        } catch (AppException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            throw new AppException(
                "Course not found",
                404,
                "Course Not Found",
                "The course you are trying to view does not exist or has already been deleted.",
                null
            );
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We encountered an unexpected issue while retrieving the course details.",
                null
            );
        }
    }
    public function getCoursesBySpecialtySemesterAndLevel(object $currentSchool, string $specialtyId,  string $semesterId)
    {
        try {

            $coursesData = CourseSpecialty::where("school_branch_id", $currentSchool->id)
                ->where("semester_id", $semesterId)
                ->where("specialty_id", $specialtyId)
                ->with(['types', 'course.semester'])
                ->whereHas('course', function ($query) {
                    $query->where('status', 'active');
                })
                ->pluck('course');

            if ($coursesData->isEmpty()) {
                throw new AppException(
                    "No courses found for the specified specialty, semester, and level.",
                    404,
                    "No Courses Found",
                    "There are no courses available for the selected specialty, semester, and level combination.",
                    "/courses"
                );
            }
            return $coursesData;
        } catch (AppException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            throw new AppException(
                "Specialty Not Found",
                404,
                "Specialty Not Found",
                "The Selected Specialty Was Not Found, It must have been deleted or removed",
                "/specialty"
            );
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We encountered an unexpected issue while retrieving the course details.",
                "/details"
            );
        }
    }
    public function deactivateCourse(object $currentSchool, string $courseId, object $authAdmin)
    {
        $course = Courses::where("school_branch_id", $currentSchool->id)->find($courseId);
        if (!$course) {
            throw new AppException("Course not found", 404, "Course Not Found", "The course you are trying to deactivate does not exist or has already been deleted.", null);
        }
        if ($course->status === "inactive") {
            throw new AppException("Course is already inactive", 400, "Course Already Inactive", "The course you are trying to deactivate is already inactive.", null);
        }
        $course->status = "inactive";
        $course->save();
        app(TeacherNotifier::class)->courseStatusChanged($course);
        AdminActivityNotifier::notify(CourseActivity::deactivated($course->id, CourseActivity::label($course)), $currentSchool, $authAdmin);

        return $course;
    }
    public function bulkDeactivateCourse(array $coursesIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        $specialtyIds = [];
        try {
            DB::beginTransaction();
            foreach ($coursesIds as $courseId) {
                $course = Courses::where("school_branch_id", $currentSchool->id)->findOrFail($courseId['course_id']);
                $course->status = 'inactive';
                $course->save();
                if ($course->wasChanged('status')) {
                    app(TeacherNotifier::class)->courseStatusChanged($course);
                }
                $result[] = [
                    $course
                ];
                $labels[] = CourseActivity::label($course);
                $specialtyIds[] = $course->specialty_id;
            }
            DB::commit();
            if ($activity = CourseActivity::bulk('deactivated', $labels ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            throw new AppException(
                "One or more courses not found",
                404,
                "One or more courses not found",
                "One or more courses you are trying to update do not exist or have already been deleted.",
                "/courses"
            );
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We encountered an unexpected issue while trying to deactivate courses.",
                "/courses"
            );
        }
    }
    public function activateCourse(object $currentSchool, string $courseId, object $authAdmin)
    {
        $course = Courses::where("school_branch_id", $currentSchool->id)->find($courseId);
        if (!$course) {
            throw new AppException("Course not found", 404, "Course Not Found", "The course you are trying to activate does not exist or has already been deleted.", null);
        }
        if ($course->status === "active") {
            throw new AppException("Course is already active", 400, "Course Already Active", "The course you are trying to activate is already active.", null);
        }
        $course->status = "active";
        $course->save();
        app(TeacherNotifier::class)->courseStatusChanged($course);
        AdminActivityNotifier::notify(CourseActivity::activated($course->id, CourseActivity::label($course)), $currentSchool, $authAdmin);
        return $course;
    }
    public function bulkActivateCourse(array $courseIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($courseIds as $courseId) {
                $course = Courses::where("school_branch_id", $currentSchool->id)
                    ->findOrFail($courseId['course_id']);
                $course->status = 'active';
                $course->save();
                if ($course->wasChanged('status')) {
                    app(TeacherNotifier::class)->courseStatusChanged($course);
                }
                $result[] = [
                    $course
                ];
                $labels[] = CourseActivity::label($course);

            }
            DB::commit();
            if ($activity = CourseActivity::bulk('activated', $labels ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            throw new AppException(
                "One or more courses not found",
                404,
                "One or more courses not found",
                "One or more courses you are trying to activate do not exist or have already been deleted.",
                "/courses"
            );
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We encountered an unexpected issue while trying to activate courses.",
                "/courses"
            );
        }
    }
    public function getActiveCourses(object $currentSchool)
    {
        $courses = Courses::where("school_branch_id", $currentSchool->id)
            ->where("status", "active")
            ->with(['courseSpecialty.specialty.level', 'courseSpecialty.specialty.department', 'semester', 'types'])
            ->withCount('courseSpecialties')
            ->get();
        if ($courses->isEmpty()) {
            throw new AppException(
                "No Active Courses Found for this school Branch",
                404,
                "Courses Found",
                "No Courses Found it looks like some courses have been deleted or deactivated",
                "/courses"
            );
        }

        return $courses->map(fn($course) => [
            'id' => $course->id,
            'course_code' => $course->course_code,
            'course_title' => $course->course_title,
            'credit' => $course->credit,
            'specialty_name' => $course->courseSpecialty?->specialty->specialty_name ?? null,
            'specialty_id' => $course->courseSpecialty?->specialty->id ?? null,
            'department_name' => $course->courseSpecialty?->specialty->department->department_name ?? null,
            'semester_title' => $course->semester->name ?? null,
            'semester_id' => $course->semester->id ?? null,
            'level_name' => $course->courseSpecialty?->specialty->level->name ?? null,
            'level_number' => $course->courseSpecialty?->specialty->level->level ?? null,
            'status' => $course->status,
            "joint_course_status" => $course->course_specialties_count > 1
        ]);
    }
    public function getCoursesBySchoolSemester(object $currentSchool, string $semesterId, string $specialtyId)
    {
        try {
            $schoolSemester = SchoolSemester::findOrFail($semesterId);
            $specialty = Specialty::findOrFail($specialtyId);
            $courses = Courses::where("school_branch_id", $currentSchool->id)
                ->where("semester_id", $schoolSemester->semester_id)
                ->whereHas("courseSpecialties", function ($query) use ($specialty) {
                    $query->where("specialty_id", $specialty->id);
                })
                ->where("status", "active")
                ->with(['types', 'semester'])
                ->get();
            if ($courses->isEmpty()) {
                throw new AppException(
                    "No Active Courses Found for this school Branch",
                    404,
                    "Courses Found",
                    "No Courses Found it looks like some courses have been deleted or deactivated",
                    "/courses"
                );
            }
            return $courses;
        } catch (AppException $e) {
            throw $e;
        } catch (ModelNotFoundException $e) {
            throw new AppException(
                "Semester or Specialty Not Found",
                404,
                "Semester or Specialty Not Found",
                "The Selected Semester or Specialty Was Not Found, It must have been deleted or removed",
                "/details"
            );
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We encountered an unexpected issue while retrieving the course details.",
                "/details"
            );
        }
    }
    public function getAllCoursesByStudentId(object $currentSchool, string $studentId): array
    {
        $student = Student::where('school_branch_id', $currentSchool->id)
            ->find($studentId);

        if (!$student) {
            throw new AppException(
                "Student Not Found",
                404,
                "Student Retrieval Error",
                "The student ID {$studentId} could not be found in this school branch. Please verify the ID.",
                "/students"
            );
        }

        // A student has no level of their own: it comes from their specialty,
        // and courses are linked to the specialty, so that is all we need.
        if (empty($student->specialty_id)) {
            throw new AppException(
                "Student Profile Incomplete",
                400,
                "Course Matching Failed",
                "The student's specialty is missing, preventing course assignment lookup.",
                "/students/profile"
            );
        }

        $courses = $this->markJointCourses(
            $this->activeCoursesForSpecialty($currentSchool, $student->specialty_id)
                ->with($this->studentCourseRelations($currentSchool))
                ->get(),
            $student->specialty_id
        );

        if ($courses->isEmpty()) {
            throw new AppException(
                "No Active Courses Found",
                404,
                "Courses Not Configured",
                "No courses are currently configured for the student's specialty in this school branch.",
                "/courses/configuration"
            );
        }

        $groupedCourses = $this->groupAndFormatCourses($courses);

        if (empty($groupedCourses)) {
            throw new AppException(
                "Course Grouping Failed",
                500,
                "Internal Processing Error",
                "Courses were found, but the system failed to organize them by semester. Check the 'semester' relationship.",
                "/system/logs"
            );
        }

        return $groupedCourses;
    }
    public function getCoursesByStudentIdSemesterId(object $currentSchool, string $studentId, string $semesterId)
    {
        $student = Student::where('school_branch_id', $currentSchool->id)
            ->find($studentId);

        if (!$student) {
            throw new AppException(
                "Student Not Found",
                404,
                "Student Retrieval Error",
                "The student ID {$studentId} could not be found in this school branch. Please verify the ID.",
                "/students"
            );
        }

        // A student has no level of their own: it comes from their specialty,
        // and courses are linked to the specialty, so that is all we need.
        if (empty($student->specialty_id)) {
            throw new AppException(
                "Student Profile Incomplete",
                400,
                "Course Matching Failed",
                "The student's specialty is missing, preventing course assignment lookup.",
                "/students/profile"
            );
        }

        $courses = $this->markJointCourses(
            $this->activeCoursesForSpecialty($currentSchool, $student->specialty_id)
                ->where('semester_id', $semesterId)
                ->with($this->studentCourseRelations($currentSchool))
                ->get(),
            $student->specialty_id
        );

        if ($courses->isEmpty()) {
            throw new AppException(
                "No Active Courses Found",
                404,
                "Courses Not Configured",
                "No courses are currently configured for the student's specialty in this school branch.",
                "/courses/configuration"
            );
        }

        return $courses;
    }
    /**
     * Marks joint courses for a student. A course is joint when it is linked
     * to more than one specialty (the stored joint_course_status column is
     * never kept up to date, so it is overwritten here). Each course also
     * gets `shared_specialties`: the other specialties that take it, with
     * their level, so the student knows who they share it with, and
     * `lecturers`: who teaches it.
     */
    private function markJointCourses(Collection $courses, string $studentSpecialtyId): Collection
    {
        return $courses->each(function ($course) use ($studentSpecialtyId) {
            $specialties = $course->specialties ?? collect();
            $course->setAttribute('joint_course_status', $specialties->count() > 1);
            $course->setAttribute(
                'shared_specialties',
                $specialties
                    ->reject(fn($specialty) => $specialty->id === $studentSpecialtyId)
                    ->map(fn($specialty) => [
                        'id' => $specialty->id,
                        'specialty_name' => $specialty->specialty_name,
                        'level_name' => $specialty->level?->name,
                        'level_number' => $specialty->level?->level,
                    ])
                    ->values()
                    ->all()
            );
            $course->unsetRelation('specialties');
            $course->setAttribute('lecturers', $this->lecturersFor($course));
            $course->unsetRelation('teacherCoursePreference');
        });
    }

    /**
     * What a student's course list loads with each course: its types, its
     * semester, the specialties it is taught in (to mark joint courses) and
     * its lecturer with their current photo.
     */
    private function studentCourseRelations(object $currentSchool): array
    {
        return [
            'types',
            'semester',
            'specialties.level',
            'teacherCoursePreference' => fn($query) => $query->where('school_branch_id', $currentSchool->id),
            // Only what the student app shows: no email, phone or other details.
            'teacherCoursePreference.teacher:id,name,first_name,last_name',
            'teacherCoursePreference.teacher.currentAvatar' => fn($query) => $query->where('is_current', true),
        ];
    }

    /**
     * The course's lecturers as the student app shows them:
     * [{ id, name, first_name, last_name, avatar_object_key }]. A course has
     * one teacher for now, but this is a list so a second needs no change.
     */
    private function lecturersFor($course): array
    {
        return ($course->teacherCoursePreference ?? collect())
            ->map(fn($preference) => $preference->teacher)
            ->filter()
            ->unique('id')
            ->map(fn($teacher) => [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'first_name' => $teacher->first_name,
                'last_name' => $teacher->last_name,
                'avatar_object_key' => $teacher->currentAvatar?->object_key,
            ])
            ->values()
            ->all();
    }

    /**
     * The active courses of a branch that are taught in a specialty.
     */
    /** The courses the student takes: the active ones of their class (a specialty is already per level). */
    public function coursesOfStudent(Student $student): Builder
    {
        return $this->activeCoursesForSpecialty((object) ['id' => $student->school_branch_id], (string) $student->specialty_id);
    }

    private function activeCoursesForSpecialty(object $currentSchool, string $specialtyId)
    {
        return Courses::where('school_branch_id', $currentSchool->id)
            ->where('status', 'active')
            ->whereHas('specialties', function ($query) use ($specialtyId) {
                $query->where('specialties.id', $specialtyId);
            });
    }

    protected function groupAndFormatCourses(Collection $courses): array
    {
        $grouped = $courses->groupBy(function ($course) {
            return optional($course->semester)->name ?? 'Unassigned Semester';
        });

        $formatted = $grouped->map(function (Collection $coursesInSemester, string $semesterName) {
            $firstCourse = $coursesInSemester->first();
            $semesterId = optional($firstCourse)->semester_id;

            return [
                'semesterId' => $semesterId,
                'semester' => $semesterName,
                'courses' => $coursesInSemester->map(function ($course) {
                    return $course->only([
                        'id',
                        'course_code',
                        'course_title',
                        'credit',
                        'description',
                        'status',
                        'joint_course_status',
                        'shared_specialties',
                        'lecturers'
                    ]);
                })->toArray(),
            ];
        })->values();

        return $formatted->toArray();
    }
    public function getCoursesGSemesterBspecialtyId(object $currentSchool, string $specialtyId)
    {
        $courses = Courses::where("school_branch_id", $currentSchool->id)
            ->whereHas('specialties', function ($query) use ($specialtyId) {
                $query->where('specialty_id', $specialtyId);
            })
            ->withCount('specialties') // Add count of specialties
            ->having('specialties_count', '=', 1) // Only courses with exactly one specialty
            ->with([
                'semester',
                'types',
                'teacherCoursePreference.teacher'
            ])
            ->get();

        $groupedBySemester = $courses->groupBy('semester_id')->map(function ($semesterCourses) {
            $semester = $semesterCourses->first()->semester;

            $formattedCourses = $semesterCourses->map(function ($course) {
                $teacherPreferences = $course->teacherCoursePreference;
                $isAssigned = $teacherPreferences->isNotEmpty();

                $formattedCourse = [
                    'course_id' => $course->id,
                    'course_code' => $course->course_code,
                    'course_title' => $course->course_title,
                    'course_credit' => $course->credit,
                    'description' => $course->description,
                    'types' => $course->types,
                    'assignment_status' => $isAssigned ? 'assigned' : 'unassigned'
                ];

                // Add all assigned teachers if any
                if ($isAssigned) {
                    $formattedCourse['teachers'] = $teacherPreferences->map(function ($preference) {
                        return [
                            'id' => $preference->teacher->id,
                            'name' => $preference->teacher->name,
                            'first_name' => $preference->teacher->first_name,
                            'profile_picture' => $preference->teacher->profile_picture,
                            'email' => $preference->teacher->email,
                            'username' => $preference->teacher->username ?? null
                        ];
                    })->values()->all();
                }

                return $formattedCourse;
            });

            return [
                'semester_id' => $semester->id,
                'semester_name' => $semester->name,
                'courses' => $formattedCourses->values()->all()
            ];
        })->values()->all();

        return $groupedBySemester;
    }
}
