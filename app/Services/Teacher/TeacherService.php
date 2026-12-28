<?php

namespace App\Services\Teacher;

use App\Exceptions\AppException;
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
    public function __construct(private TeacherBranchService $branches) {}

    /** A teacher of the current school, with what they teach and how much (see TeacherOverview). */
    public function getTeacherDetails(string $teacherId, object $currentSchool)
    {
        $teacher = Teacher::inBranch($currentSchool->id)
            ->with(['gender', 'currentAvatar'])
            ->withBranchData($currentSchool->id, ['qualifications', 'levels'])
            ->findOrFail($teacherId);
        $teacher->setAttribute('overview', app(TeacherOverview::class)->for($teacher));
        return $teacher;
    }
    /** Takes the teacher out of this branch; their account and history are kept (see TeacherBranchService). */
    public function deletetTeacher(string $teacherId, object $currentSchool, object $authAdmin)
    {
        $teacher = $this->branches->remove($currentSchool, $teacherId);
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
        $teacher = Teacher::inBranch($currentSchool->id)
            ->findOrFail($teacherId);

        $oldName = AdminActivity::personName($teacher);
        $updated = DB::transaction(function () use ($teacher, $data, $currentSchool) {
            // Required details are only changed to a value; phone and address may be cleared.
            $details = collect($data)
                ->only(['first_name', 'last_name', 'name', 'email', 'gender_id', 'phone', 'address'])
                ->reject(fn($value, $field) => $value === null && !in_array($field, ['phone', 'address'], true))
                ->all();
            $this->updateIdentity($teacher, $details, $currentSchool);

            $this->branches->saveBranchDetails($teacher, $currentSchool->id, $data);

            return Teacher::inBranch($currentSchool->id)
                ->withBranchData($currentSchool->id, ['levels', 'qualifications'])
                ->findOrFail($teacher->id);
        });
        AdminActivityNotifier::notify(TeacherActivity::updated($updated->id, AdminActivity::personName($updated), array_keys($data), $oldName), $currentSchool, $authAdmin);
        return $updated;
    }
    /**
     * Changes who the teacher is: their name, sign-in email and contact
     * details, which every branch they work in shows. An institution can't
     * change them for another one that has the same teacher.
     */
    private function updateIdentity(Teacher $teacher, array $details, object $currentSchool): void
    {
        // Apps send the number back in their own format; that is no change.
        if (TeacherBranchService::samePhone($teacher->phone, $details['phone'] ?? null)) {
            unset($details['phone']);
        }
        $teacher->fill($details);
        if (!$teacher->isDirty()) {
            return;
        }

        if ($this->branches->sharedWithAnotherInstitution($currentSchool, $teacher)) {
            throw new AppException(
                'The teacher also works for another institution.',
                409,
                'Shared Teacher Account',
                "{$teacher->getOriginal('name')} also works for another institution, so their name and contact details can't be changed here. You can still change their levels, qualifications and status in this branch."
            );
        }

        if ($teacher->isDirty('email') && Teacher::where('email', $teacher->email)->whereKeyNot($teacher->id)->exists()) {
            throw new AppException(
                'The email is already used by another teacher.',
                409,
                'Email Already Registered',
                "'{$teacher->email}' is already the email of another teacher account. Please use a different one."
            );
        }

        $teacher->save();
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
        $getInstructors = Teacher::inBranch($currentSchool->id)
            ->with(['gender', 'currentAvatar'])
            ->withCount(['teacherSpecialty as num_assigned_specialties' => fn($query) => $query->where('school_branch_id', $currentSchool->id)])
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
                $teacherDetails = Teacher::inBranch($currentSchool->id)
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
        $teacher = $this->branches->setStatus($currentSchool, $teacherId, 'inactive');
        AdminActivityNotifier::notify(TeacherActivity::deactivated($teacher->id, AdminActivity::personName($teacher)), $currentSchool, $authAdmin);
        return $teacher;
    }
    public function activateTeacher(string $teacherId, object $currentSchool, object $authAdmin)
    {
        $teacher = $this->branches->setStatus($currentSchool, $teacherId, 'active');
        AdminActivityNotifier::notify(TeacherActivity::activated($teacher->id, AdminActivity::personName($teacher)), $currentSchool, $authAdmin);
        return $teacher;
    }
    public function bulkDeactivateTeacher(array $teacherIds, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($teacherIds as $teacherId) {
                $teacher = $this->branches->setStatus($currentSchool, $teacherId['teacher_id'], 'inactive');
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
                $teacher = $this->branches->setStatus($currentSchool, $teacherId['teacher_id'], 'active');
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
                $teacher = $this->branches->remove($currentSchool, $teacherId['teacher_id']);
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
                $teacher = Teacher::inBranch($currentSchool->id)
                    ->findOrFail($updateData['id']);
                if ($teacher) {
                    $cleanedData = array_filter($updateData, function ($value) {
                        return $value !== null && $value !== '';
                    });

                    if (!empty($cleanedData)) {
                        $this->updateIdentity($teacher, $cleanedData, $currentSchool);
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
            ->with(['teacher' => fn($query) => $query->with([
                'currentAvatar',
                ...Teacher::branchData($currentSchool->id, ['specialties', 'teacherCoursePreference', 'qualifications', 'levels']),
            ])])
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
