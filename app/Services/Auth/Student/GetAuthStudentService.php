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

        $student = Student::inBranch($authStudent->school_branch_id)
            ->with([
                // This branch's tuition only: fees of a branch the student left stay there.
                'tuitionFees' => fn ($query) => $query->where('school_branch_id', $authStudent->school_branch_id)->withAmountPaid(),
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

        return self::withTuitionSummary(self::withAcademicShortcuts($student));
    }

    /**
     * What the student owes in tuition across their records, so the app can
     * show the balance without its own maths. Each record also carries its
     * amount_paid, amount_left and payment_status (derived from transactions).
     */
    public static function withTuitionSummary(Student $student): Student
    {
        $fees = $student->tuitionFees->each->append(['amount_left', 'payment_status']);
        $total = round((float) $fees->sum('tution_fee_total'), 2);
        $paid = round((float) $fees->sum('amount_paid'), 2);
        $owed = round((float) $fees->sum('amount_left'), 2);

        $student->setAttribute('tuition_summary', [
            'total' => $total,
            'paid' => $paid,
            'owed' => $owed,
            'status' => $owed > 0 ? 'owing' : 'completed',
        ]);

        return $student;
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
