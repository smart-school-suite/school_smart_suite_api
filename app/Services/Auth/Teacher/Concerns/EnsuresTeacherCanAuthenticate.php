<?php

namespace App\Services\Auth\Teacher\Concerns;

use App\Exceptions\AuthException;
use App\Models\Teacher;
use App\Support\Teacher\TeacherBranchContext;
use App\Support\Teacher\TeacherSubscription;

trait EnsuresTeacherCanAuthenticate
{
    /**
     * Reject teachers who work nowhere, or are deactivated everywhere they
     * work. Being active in one branch is enough to sign in.
     */
    protected function ensureTeacherCanAuthenticate(Teacher $teacher): void
    {
        if (!TeacherBranchContext::enter($teacher)) {
            throw new AuthException(
                TeacherBranchContext::NOT_A_MEMBER,
                403,
                "No School Assigned",
                "Your account is not assigned to any school branch. Please contact your school administration."
            );
        }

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
     * code is sent or a session is opened. The teacher is in their default
     * branch here (see above), which is an activated one if there is any.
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
