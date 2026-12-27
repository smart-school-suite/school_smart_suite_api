<?php

namespace App\Services\Teacher;

use App\Support\Deletion\DeletionChecks;
use App\Notifications\AdminActivity\Messages\TeacherActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Notifications\AdminActivity\AdminActivity;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Notifications\SpecialtyAssignedToTeacher;
use Exception;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Services\ApiResponseService;
use App\Models\Teacher\TeacherSpecialty;

class TeacherService
{
    /** A teacher of the current school, with what they teach and how much (see TeacherOverview). */
    public function getTeacherDetails(string $teacherId, object $currentSchool)
    {
        $teacher = Teacher::where('school_branch_id', $currentSchool->id)
            ->with(['qualifications', 'levels', 'gender', 'currentAvatar'])
            ->findOrFail($teacherId);
        $teacher->setAttribute('overview', app(TeacherOverview::class)->for($teacher));
        return $teacher;
    }
    public function deletetTeacher(string $teacherId, object $currentSchool, object $authAdmin)
    {
        $teacher = Teacher::where("school_branch_id", $currentSchool->id)
            ->findOrFail($teacherId);
        DeletionChecks::teacher($teacher);
        $teacher->delete();
        AdminActivityNotifier::notify(TeacherActivity::deleted($teacher->id, AdminActivity::personName($teacher)), $currentSchool, $authAdmin);
        return $teacher;
    }
    /**
     * Updates a teacher's details and, when they are sent, the levels they
     * may teach (allowed_level_ids) and their qualifications. Levels and
     * qualifications are replaced by what is sent.
     */
    public function updateTeacher(array $data, string $teacherId, object $currentSchool, object $authAdmin)
    {
        $teacher = Teacher::where("school_branch_id", $currentSchool->id)
            ->findOrFail($teacherId);

        $oldName = AdminActivity::personName($teacher);
        $updated = DB::transaction(function () use ($teacher, $data, $currentSchool) {
            // Required details are only changed to a value; phone and address may be cleared.
            $details = collect($data)
                ->only(['first_name', 'last_name', 'name', 'email', 'gender_id', 'phone', 'address'])
                ->reject(fn($value, $field) => $value === null && !in_array($field, ['phone', 'address'], true))
                ->all();
            if ($details) {
                $teacher->update($details);
            }

            if (array_key_exists('allowed_level_ids', $data)) {
                $teacher->levels()->sync(
                    collect($data['allowed_level_ids'])->filter()->unique()
                        ->mapWithKeys(fn($levelId) => [$levelId => ['school_branch_id' => $currentSchool->id]])
                        ->all()
                );
            }

            if (array_key_exists('qualifications', $data)) {
                $teacher->qualifications()->sync(
                    collect($data['qualifications'])->filter(fn($item) => !empty($item['qualification_id']))
                        ->mapWithKeys(fn($item) => [$item['qualification_id'] => [
                            'school_branch_id' => $currentSchool->id,
                            'field_of_study' => $item['field_of_study'] ?? null,
                            'year' => $item['year'] ?? null,
                            'institution' => $item['institution'] ?? null,
                        ]])
                        ->all()
                );
            }

            return $teacher->fresh(['levels', 'qualifications']);
        });
        AdminActivityNotifier::notify(TeacherActivity::updated($updated->id, AdminActivity::personName($updated), array_keys($data), $oldName), $currentSchool, $authAdmin);
        return $updated;
    }
    public function getTeacherSchedule(string $teacherId, $currentSchool)
    {
        // $teacher_timetable_data = Timetable::where('school_branch_id', $currentSchool->id)
        //     ->where('teacher_id', $teacherId)
        //     ->with(['specialty', 'course', 'level'])
        //     ->get();

        // if ($teacher_timetable_data->isEmpty()) {
        //     return response()->json([
        //         'status' => 'error',
        //         'message' => 'No records found'
        //     ], 409);
        // }

        $time_table = [
            "monday" => [],
            "tuesday" => [],
            "wednesday" => [],
            "thursday" => [],
            "friday" => []
        ];

        // foreach ($teacher_timetable_data as $entry) {
        //     $day = strtolower($entry->day_of_week);

        //     if (array_key_exists($day, $time_table)) {
        //         $time_table[$day][] = [
        //             'level_name' => $entry->level->name,
        //             'level' => $entry->level->level,
        //             "specialty" => $entry->specialty->specialty_name,
        //             "course" => $entry->course->course_title,
        //             "start_time" => Carbon::parse($entry->start_time)->format('g:i A'),
        //             "end_time" => Carbon::parse($entry->end_time)->format('g:i A'),
        //             "teacher" => $entry->teacher->name
        //         ];
        //     }
        // }

        return $time_table;
    }
    public function getAllTeachers(object $currentSchool)
    {
        $getInstructors = Teacher::where("school_branch_id", $currentSchool->id)
            ->with(['gender', 'specialties', 'currentAvatar']) // Fixed typo: 'specailty' to 'specialty'
            ->withCount(['specialties as num_assigned_specialties']) // Count specialty preferences
            //  ->withCount(['teacherCoursePreferences as num_assigned_courses']) // Count assigned courses if needed
            ->get();

        return $getInstructors->map(fn($teacher) => [
            "id" => $teacher->id,
            "first_name" => $teacher->first_name ?? null,
            "last_name" => $teacher->last_name ?? null,
            'username' => $teacher->username ?? null,
            "name" => $teacher->name ?? null,
            "profile_picture" => $teacher->currentAvatar?->object_key ?? null,
            "gender" => $teacher->gender->name ?? null,
            "email" => $teacher->email ?? null,
            "status" => $teacher->status ?? null,
            "phone" => $teacher->phone ?? null,
            "created_at" => $teacher->created_at ?? null,
            "updated_at" => $teacher->updated_at ?? null,
            'num_assigned_specialties' => $teacher->num_assigned_specialties ?? 0,
            'specialty_assignment_status' => $teacher->specialty_assignment_status ?? $this->getSpecialtyAssignmentStatus($teacher->num_assigned_specialties ?? 0)
        ]);
    }
    private function getSpecialtyAssignmentStatus(int $count): string
    {
        if ($count >= 1) {
            return "assigned";
        }
        return "unassigned";
    }
    public function addSpecailtyPreference(array $preferenceData, object $currentSchool)
    {
        $result = [];
        $teacher = null;
        $specialties = [];
        $specialty = null;
        foreach ($preferenceData as $preference) {
            if ($specialty == null) {
                $specialtyDetails = Specialty::where("school_branch_id", $currentSchool->id)
                    ->with('level')
                    ->find($preference['specialty_id']);
                $specialty = $specialtyDetails;
            }
            if ($teacher == null) {
                $teacherDetails = Teacher::where("school_branch_id", $currentSchool->id)
                    ->find($preference['teacher_id']);
                $teacher = $teacherDetails;
            }
            $createdEntry = TeacherSpecialty::create([
                'specialty_id' => $preference["specialty_id"],
                'teacher_id' =>  $preference['teacher_id'],
                "school_branch_id" => $currentSchool->id
            ]);
            $result[] = $createdEntry;
            $specialties[] = "{$specialty->specialty_name}, {$specialty->level->name}";
        }
        $teacher->notify(new SpecialtyAssignedToTeacher($specialties));
        return $result;
    }
    public function deactivateTeacher(string $teacherId, object $currentSchool, object $authAdmin)
    {
        $teacher = Teacher::where("school_branch_id", $currentSchool->id)
            ->findOrFail($teacherId);
        $teacher->status = "inactive";
        $teacher->save();
        AdminActivityNotifier::notify(TeacherActivity::deactivated($teacher->id, AdminActivity::personName($teacher)), $currentSchool, $authAdmin);
        return $teacher;
    }
    public function activateTeacher(string $teacherId, object $currentSchool, object $authAdmin)
    {
        $teacher = Teacher::where("school_branch_id", $currentSchool->id)
            ->findOrFail($teacherId);
        $teacher->status = "active";
        $teacher->save();
        AdminActivityNotifier::notify(TeacherActivity::activated($teacher->id, AdminActivity::personName($teacher)), $currentSchool, $authAdmin);
        return $teacher;
    }
    public function bulkDeactivateTeacher(array $teacherIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($teacherIds as $teacherId) {
                $teacher = Teacher::where("school_branch_id", $currentSchool->id)
                    ->findOrFail($teacherId['teacher_id']);
                $teacher->status = "inactive";
                $teacher->save();
                $result[] = [
                    $teacher
                ];
                $names[] = AdminActivity::personName($teacher);
            }
            DB::commit();
            if ($activity = TeacherActivity::bulk('deactivated', $names ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function bulkActivateTeacher(array $teacherIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($teacherIds as $teacherId) {
                $teacher = Teacher::where("school_branch_id", $currentSchool->id)
                    ->findOrFail($teacherId['teacher_id']);
                $teacher->status = "active";
                $teacher->save();
                $result[] = [
                    $teacher
                ];
                $names[] = AdminActivity::personName($teacher);
            }
            DB::commit();
            if ($activity = TeacherActivity::bulk('activated', $names ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function bulkDeleteTeacher(array $teacherIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($teacherIds as $teacherId) {
                $teacher = Teacher::where("school_branch_id", $currentSchool->id)
                    ->findOrFail($teacherId['teacher_id']);
                DeletionChecks::teacher($teacher);
                $teacher->delete();
                $result[] = [
                    $teacher
                ];
                $names[] = AdminActivity::personName($teacher);
            }
            DB::commit();
            if ($activity = TeacherActivity::bulk('deleted', $names ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function bulkUpdateTeacher(array $updateDataList, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($updateDataList as $updateData) {
                $teacher = Teacher::where("school_branch_id", $currentSchool->id)
                    ->findOrFail($updateData['id']);
                if ($teacher) {
                    $cleanedData = array_filter($updateData, function ($value) {
                        return $value !== null && $value !== '';
                    });

                    if (!empty($cleanedData)) {
                        $teacher->update($cleanedData);
                    }
                }
                $result[] = [
                    $teacher
                ];
                $names[] = AdminActivity::personName($teacher);
            }
            DB::commit();
            if ($activity = TeacherActivity::bulk('updated', $names ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function getTeachersBySpecialtyPreference(string $specialtyId, object $currentSchool)
    {

        $teachers = TeacherSpecialty::where('specialty_id', $specialtyId)
            ->where('school_branch_id', $currentSchool->id)
            ->with([
                'teacher.specialties',
                'teacher.teacherCoursePreference',
                'teacher.qualifications',
                'teacher.levels',
                'teacher.currentAvatar'
            ])
            ->get();

        if ($teachers->isEmpty()) {
            return ApiResponseService::error('No teachers found for this specialty', null, 404);
        }
        return $teachers->map(function ($teacherPreference) {
            $teacher = $teacherPreference->teacher;
            $numSpecialties = $teacher->specialties->count();
            $numCourses = $teacher->teacherCoursePreference->count();
            return [
                'id' => $teacher->id,
                'school_branch_id' => $teacherPreference->school_branch_id,
                'name' => $teacher->name,
                'first_name' => $teacher->first_name,
                'last_name' => $teacher->last_name,
                'profile_picture' => $teacher->currentAvatar?->object_key ?? null,
                'username' => $teacher->username ?? null,
                'address' => $teacher->address,
                'qualifications' => $teacher->qualifications ?? null,
                'levels' => $teacher->levels ?? null,
                'num_assigned_courses' => $numCourses,
                'course_assignment_status' => $numCourses > 0 ? 'assigned' : 'unassigned',
                'num_assigned_specialties' => $numSpecialties,
                'specialty_assignment_status' => $numSpecialties > 0 ? 'assigned' : 'unassigned',

            ];
        });
    }
}
