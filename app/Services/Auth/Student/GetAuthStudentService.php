<?php

namespace App\Services\Auth\Student;

use App\Exceptions\AppException;
use App\Models\Student;

class GetAuthStudentService
{
    /**
     * The signed-in student with their academic details and school, like the
     * school admin's /me. The student's fields stay at the top level (the
     * mobile app reads data.id, data.name...), with the school in
     * schoolbranches.
     */
    public function getAuthStudent()
    {
        $authStudent = auth()->guard('student')->user() ?? request()->user();

        if (!$authStudent instanceof Student) {
            throw new AppException(
                "Student UnAuthenticated",
                401,
                "Student UnAuthenticated",
                "Failed to get authenticated student please try logging again"
            );
        }

        $student = Student::where("school_branch_id", $authStudent->school_branch_id)
            ->with([
                'tuitionFees',
                'specialty.level',
                'specialty.department',
                'currentAvatar',
                'schoolbranches.school.country',
            ])
            ->find($authStudent->id);

        if (!$student) {
            throw new AppException(
                "Student UnAuthenticated",
                401,
                "Student UnAuthenticated",
                "Failed to get authenticated student please try logging again"
            );
        }

        return self::withAcademicShortcuts($student);
    }

    /**
     * Students have no level or department of their own: both come from their
     * specialty. Expose them as `level` and `department` too, which is where
     * the apps look for them.
     */
    public static function withAcademicShortcuts(Student $student): Student
    {
        $specialty = $student->relationLoaded('specialty') ? $student->specialty : null;
        $student->setRelation('level', $specialty?->relationLoaded('level') ? $specialty->level : null);
        $student->setRelation('department', $specialty?->relationLoaded('department') ? $specialty->department : null);
        return $student;
    }
}
