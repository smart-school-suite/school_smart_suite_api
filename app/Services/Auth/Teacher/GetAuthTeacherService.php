<?php

namespace App\Services\Auth\Teacher;

use App\Exceptions\AppException;
use App\Models\Teacher;
use App\Models\Teacher\TeacherSchoolBranch;
use App\Support\Teacher\TeacherBranchContext;

class GetAuthTeacherService
{
    /**
     * The signed-in teacher with their gender, specialties, photo and school,
     * like the student's /me. The teacher's fields stay at the top level (the
     * mobile app reads data.id, data.name...), with the school in
     * schoolbranches: the branch this request is for (see TeacherBranchContext).
     */
    public function getAuthTeacher()
    {
        $authTeacher = auth()->guard('teacher')->user() ?? request()->user();

        $teacher = $authTeacher instanceof Teacher
            ? Teacher::inBranch($authTeacher->school_branch_id)
                ->with([
                    'gender',
                    'specialties.level',
                    'currentAvatar',
                    'schoolbranches.school.country',
                ])
                ->withBranchData($authTeacher->school_branch_id, ['specialties'])
                ->find($authTeacher->id)
            : null;

        if (!$teacher) {
            throw new AppException(
                "Teacher UnAuthenticated",
                401,
                "Teacher UnAuthenticated",
                "Failed to get authenticated teacher please try logging again"
            );
        }

        return $teacher;
    }

    /**
     * The branches the teacher works in, for the app's school switcher. The
     * app sends the chosen one as X-School-Branch.
     */
    public function getBranches(Teacher $teacher): array
    {
        $memberships = TeacherBranchContext::memberships($teacher)
            ->load(['schoolBranch:id,name,abbreviation,city,school_id', 'schoolBranch.school:id,name']);

        return $memberships->map(fn(TeacherSchoolBranch $membership) => [
            'id' => $membership->school_branch_id,
            'name' => $membership->schoolBranch?->name,
            'abbreviation' => $membership->schoolBranch?->abbreviation,
            'city' => $membership->schoolBranch?->city,
            'school_name' => $membership->schoolBranch?->school?->name,
            'status' => $membership->status,
            'activated' => $membership->activated,
            'is_current' => $membership->school_branch_id === $teacher->school_branch_id,
        ])->all();
    }
}
