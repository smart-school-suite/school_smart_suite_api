<?php

namespace App\Services\JointCourse;

use App\Models\Courses;
use App\Exceptions\AppException;
use App\Models\Specialty;
use Illuminate\Support\Facades\DB;

class JointCourseService
{
    public function createJointCourse(object $currentSchool, array $data,  $authAdmin)
    {
        if (count($data['specialtyIds']) < 2) {
            throw new AppException(
                "A joint course must be associated with at least two specialties",
                400,
                "Invalid Joint Course",
                "Please select at least two specialties to associate with this joint course.",
                null
            );
        }

        $specialties = Specialty::where("school_branch_id", $currentSchool->id)
            ->whereIn("id", $data["specialtyIds"])
            ->get();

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

        if (!empty($data["specialtyIds"])) {
            $syncData = collect($data['specialtyIds'])
                ->mapWithKeys(fn($specialtyId) => [
                    $specialtyId => ['school_branch_id' => $currentSchool->id],
                ])
                ->toArray();

            $course->specialties()->sync($syncData);
        }
        return $course;
    }
    public function updateJointCourse(array $updateData, string $jointCourseId, object $currentSchool): Courses
    {
        $course = Courses::with(['specialties.level', 'types'])
            ->where("school_branch_id", $currentSchool->id)
            ->find($jointCourseId);

        if (!$course) {
            throw new AppException(
                "Course not found please try again",
                404,
                "Course Not Found",
                "The course you are trying to update does not exist or has already been deleted.",
                null
            );
        }

        $filteredData = array_filter($updateData, fn($v) => !is_null($v) && $v !== '');

        if (isset($filteredData['course_code']) || isset($filteredData['course_title'])) {
            $existingCourse = Courses::where("school_branch_id", $currentSchool->id)
                ->where(function ($query) use ($filteredData) {
                    if (isset($filteredData['course_code'])) {
                        $query->where('course_code', $filteredData['course_code']);
                    }
                    if (isset($filteredData['course_title'])) {
                        $query->where('course_title', $filteredData['course_title']);
                    }
                })
                ->where('id', '!=', $course->id)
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

        return DB::transaction(function () use ($course, $updateData, $currentSchool, $filteredData) {

            if (array_key_exists('typeIds', $updateData)) {
                $syncData = collect($updateData['typeIds'] ?? [])
                    ->pluck('type_id')
                    ->filter()
                    ->mapWithKeys(fn($typeId) => [
                        $typeId => ['school_branch_id' => $currentSchool->id],
                    ])
                    ->toArray();

                $course->types()->sync($syncData);
            }

            if (array_key_exists('specialtyIds', $updateData)) {
                $newSpecialtyIds = collect($updateData['specialtyIds'])
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                if (count($newSpecialtyIds) < 2) {
                    throw new AppException(
                        "A joint course must be associated with at least two specialties",
                        400,
                        "Invalid Joint Course",
                        "Please select at least two specialties to associate with this joint course.",
                        null
                    );
                }

                $validSpecialties = Specialty::where('school_branch_id', $currentSchool->id)
                    ->whereIn('id', $newSpecialtyIds)
                    ->pluck('id')
                    ->toArray();

                if (count($validSpecialties) !== count($newSpecialtyIds)) {
                    throw new AppException(
                        "One or more selected specialties are invalid or do not belong to this school",
                        400,
                        "Invalid Specialty",
                        "Please select valid specialties for this course.",
                        '/specialties'
                    );
                }

                $syncData = collect($validSpecialties)
                    ->mapWithKeys(fn($specialtyId) => [
                        $specialtyId => ['school_branch_id' => $currentSchool->id],
                    ])
                    ->toArray();

                $course->specialties()->sync($syncData);
            }

            $course->update($filteredData);

            $specialtyIds = $course->specialties->pluck('id')->toArray();

            if (empty($specialtyIds) && $course->specialty_id) {
                $specialtyIds = [$course->specialty_id];
            }

            return $course;
        });
    }
    public function deleteJointCourse(string $jointCourseId, object $currentSchool, object $authAdmin)
    {
        $course = Courses::where("school_branch_id", $currentSchool->id)
            ->find($jointCourseId);

        if (!$course) {
            throw new AppException(
                "Course not found please try again",
                404,
                "Course Not Found",
                "The course you are trying to delete does not exist or has already been deleted.",
                null
            );
        }

        $course->delete();

        return true;
    }
    public function getJointCourseDetails(string $jointCourseId, object $currentSchool)
    {
        $course = Courses::where("school_branch_id", $currentSchool->id)
            ->with([
                'types',
                'courseSpecialties.specialty.level',
                'semester',
                'courseSpecialties.specialty.department'
            ])
            ->find($jointCourseId);

        if (!$course) {
            throw new AppException(
                "Course not found please try again",
                404,
                "Course Not Found",
                "The course you are trying to view does not exist or has already been deleted.",
                null
            );
        }

        // Teachers, weekly load, exams and resits: the details drawer reads these.
        $course->setAttribute('overview', app(\App\Services\Course\CourseOverview::class)->for($course));

        return $course;
    }
    public function getJointCourses(object $currentSchool)
    {
        $courses = Courses::where("school_branch_id", $currentSchool->id)
            ->with(['specialties.level', 'semester'])
            ->withCount('specialties')
            ->having('specialties_count', '>', 1)
            ->get();

        if ($courses->isEmpty()) {
            throw new AppException(
                "No joint courses found for this school",
                404,
                "No Joint Courses",
                "There are currently no joint courses available for this school. Please check back later or contact support for more information.",
                null
            );
        }

        return $courses->map(fn($course) => [
            "id" => $course->id ?? null,
            "course_code" => $course->course_code ?? null,
            "course_description" => $course->description ?? null,
            "course_title" => $course->course_title ?? null,
            "course_credit" => $course->credit ?? null,
            "course_status" => $course->status ?? null,
            "semester_title" => $course->semester->name ?? null,
            "semester_count" => $course->semester->count ?? null,
            "specialty_count" => $course->specialties->count() ?? null,
            "status" => $course->status ?? null,
            "created_at" => $course->created_at ?? null,
            "updated_at" => $course->updated_at ?? null,
        ]);
    }
}
