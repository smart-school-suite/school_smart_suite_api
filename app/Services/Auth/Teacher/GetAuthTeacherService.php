<?php

namespace App\Services\Auth\Teacher;

use App\Exceptions\AppException;
use App\Models\Teacher;

class GetAuthTeacherService
{
    /**
     * The signed-in teacher with their gender, specialties, photo and school,
     * like the student's /me. The teacher's fields stay at the top level (the
     * mobile app reads data.id, data.name...), with the school in
     * schoolbranches.
     */
    public function getAuthTeacher()
    {
        $authTeacher = auth()->guard('teacher')->user() ?? request()->user();

        $teacher = $authTeacher instanceof Teacher
            ? Teacher::where('school_branch_id', $authTeacher->school_branch_id)
                ->with([
                    'gender',
                    'specialties.level',
                    'currentAvatar',
                    'schoolbranches.school.country',
                ])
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
}
