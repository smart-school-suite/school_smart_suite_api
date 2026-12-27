<?php

namespace App\Services\Auth\Student\Concerns;

use App\Exceptions\AuthException;
use App\Models\Student;
use App\Support\Student\StudentSubscription;

trait EnsuresStudentCanAuthenticate
{
    /**
     * Reject students whose account is deactivated or who have been marked as dropped out.
     */
    protected function ensureStudentCanAuthenticate(Student $student): void
    {
        if ($student->status === 'inactive' || (bool) $student->deactivate) {
            throw new AuthException(
                "ACCOUNT_DEACTIVATED",
                403,
                "Account Deactivated",
                "Your student account has been deactivated. Please contact your school administration to resolve this issue."
            );
        }

        if ((bool) $student->dropout_status) {
            throw new AuthException(
                "STUDENT_DROPPED_OUT",
                403,
                "Dropped Out",
                "You have been marked as a dropout. Access to the system is restricted. Please contact administration for clarification."
            );
        }
    }

    /**
     * Reject students without an active account activation, before a sign-in
     * code is sent or a session is opened.
     */
    protected function ensureStudentIsActivated(Student $student): void
    {
        if (StudentSubscription::isActive($student)) {
            return;
        }
        $expired = StudentSubscription::latestUsage($student) !== null;
        throw new AuthException(
            StudentSubscription::INACTIVE,
            403,
            "Account Not Activated",
            $expired
                ? "Your student account activation has expired. Please contact your school administration to activate your account again."
                : "Your student account has not been activated yet. Please contact your school administration to activate your account."
        );
    }
}
