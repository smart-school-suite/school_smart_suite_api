<?php

namespace App\Services\Auth\Teacher\Concerns;

use App\Exceptions\AuthException;
use App\Models\Teacher;
use App\Support\Teacher\TeacherSubscription;

trait EnsuresTeacherCanAuthenticate
{
    /**
     * Reject teachers whose account is deactivated.
     */
    protected function ensureTeacherCanAuthenticate(Teacher $teacher): void
    {
        if ($teacher->status === 'inactive') {
            throw new AuthException(
                "ACCOUNT_DEACTIVATED",
                403,
                "Account Deactivated",
                "Your teacher account has been deactivated. Please contact your school administration to resolve this issue."
            );
        }
    }

    /**
     * Reject teachers without an active account activation, before a sign-in
     * code is sent or a session is opened.
     */
    protected function ensureTeacherIsActivated(Teacher $teacher): void
    {
        if (TeacherSubscription::isActive($teacher)) {
            return;
        }
        $expired = TeacherSubscription::latestUsage($teacher) !== null;
        throw new AuthException(
            TeacherSubscription::INACTIVE,
            403,
            "Account Not Activated",
            $expired
                ? "Your teacher account activation has expired. Please contact your school administration to activate your account again."
                : "Your teacher account has not been activated yet. Please contact your school administration to activate your account."
        );
    }
}
