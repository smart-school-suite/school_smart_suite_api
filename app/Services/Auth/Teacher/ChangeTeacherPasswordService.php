<?php

namespace App\Services\Auth\Teacher;

use App\Exceptions\AuthException;
use Illuminate\Support\Facades\Hash;

class ChangeTeacherPasswordService
{
    public function changeTeacherPassword(array $passwordData)
    {
        $authTeacher = auth()->guard('teacher')->user();

        if (!$authTeacher) {
            throw new AuthException("Authentication failed. Please log in again.", 401, "Authentication Failed", "You must be logged in as a teacher to change your password.");
        }

        if (!$this->checkCurrentPassword($authTeacher, $passwordData["current_password"])) {
            // 422, not 401: the teacher is signed in, and the app treats a 401
            // as an expired session and signs them out.
            throw new AuthException("Current password is incorrect.", 422, "Incorrect Password", "The current password you entered does not match our records.");
        }

        if ($this->checkCurrentPassword($authTeacher, $passwordData["new_password"])) {
            throw new AuthException("You cannot reuse your current password.", 409, "Password Conflict", "Your new password cannot be the same as your old password. Please choose a different one.");
        }

        if (strlen($passwordData['new_password']) < 8) {
            throw new AuthException("The new password must be at least 8 characters long.", 400, "Validation Error", "Please choose a new password with a minimum of 8 characters.");
        }

        if (!$this->updatePassword($authTeacher, $passwordData["new_password"])) {
            throw new AuthException("An unexpected error occurred while saving the new password.", 500, "Server Error", "We encountered an issue while updating your password. Please try again later.");
        }

        $this->signOutOtherDevices($authTeacher);
    }

    /**
     * Revokes every other token of the teacher, so a device signed in with the
     * old password is signed out. The token making this request keeps working.
     */
    protected function signOutOtherDevices($authTeacher): void
    {
        if (!method_exists($authTeacher, 'tokens')) {
            return;
        }
        $current = $authTeacher->currentAccessToken();
        $authTeacher->tokens()
            ->when($current?->getKey(), fn($query, $id) => $query->whereKeyNot($id))
            ->delete();
    }

    protected function checkCurrentPassword($authTeacher, string $password): bool
    {
        return Hash::check($password, $authTeacher->password);
    }

    protected function updatePassword($authTeacher, string $newPassword): bool
    {
        $authTeacher->password = Hash::make($newPassword);
        return $authTeacher->save();
    }
}
