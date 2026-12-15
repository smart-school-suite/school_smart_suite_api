<?php

namespace App\Services\Auth\Student;

use App\Models\Student;

/**
 * The details a student may change about themselves. Everything else on
 * their record is the school's to change (from the desktop app).
 */
class UpdateStudentProfileService
{
    /** Fields a student can edit. Add to this list as more become editable. */
    public const EDITABLE = ['username', 'phone'];

    public function __construct(private GetAuthStudentService $authStudent) {}

    /** Saves the changes and answers the same shape as GET auth/student/me. */
    public function update(Student $student, array $changes): Student
    {
        $student->fill(array_intersect_key($changes, array_flip(self::EDITABLE)));
        if ($student->isDirty()) {
            $student->save();
        }

        return $this->authStudent->getAuthStudent();
    }
}
