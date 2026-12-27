<?php

namespace App\Services\Auth\AppAdmin;

use App\Exceptions\AuthException;
use Illuminate\Support\Facades\Hash;

class ChangeAppAdminPasswordService
{
    public function changeAppAdminPassword(array $passwordData)
    {
        $appAdmin = auth()->guard('appAdmin')->user();

        if (!Hash::check($passwordData['current_password'], $appAdmin->password)) {
            // 422, not 401: the admin is signed in, and clients treat a 401 as
            // an expired session.
            throw new AuthException("Current password is incorrect.", 422, "Incorrect Password", "The current password you entered does not match our records.");
        }

        if (Hash::check($passwordData['new_password'], $appAdmin->password)) {
            throw new AuthException("You cannot reuse your current password.", 409, "Password Conflict", "Your new password cannot be the same as your old password. Please choose a different one.");
        }

        $appAdmin->password = Hash::make($passwordData['new_password']);
        $appAdmin->save();

        // Sign out every other device; the token making this request keeps working.
        $appAdmin->tokens()
            ->whereKeyNot($appAdmin->currentAccessToken()->getKey())
            ->delete();
    }
}
