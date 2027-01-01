<?php

namespace App\Services\Auth\Teacher;

use App\Models\Teacher;

/**
 * The details a teacher may change about themselves. Everything else on
 * their record is their schools' to change (from the desktop app).
 */
class UpdateTeacherProfileService
{
    /** Fields a teacher can edit. Add to this list as more become editable. */
    public const EDITABLE = ['username', 'phone', 'address'];

    public function __construct(private GetAuthTeacherService $authTeacher) {}

    /** Saves the changes and answers the same shape as GET auth/teacher/me. */
    public function update(Teacher $teacher, array $changes): Teacher
    {
        // Through a fresh model: the signed-in one also carries their branch and status there.
        Teacher::findOrFail($teacher->getKey())
            ->fill(array_intersect_key($changes, array_flip(self::EDITABLE)))
            ->save();

        return $this->authTeacher->getAuthTeacher();
    }
}
