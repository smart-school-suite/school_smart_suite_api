<?php

namespace App\Services\Auth\AppAdmin;

use App\Exceptions\AuthException;
use App\Models\Edumanageadmin;
use App\Services\Auth\AppAdmin\Concerns\SendsAppAdminOtp;
use Exception;
use Illuminate\Support\Facades\Hash;

class LoginAppAdminService
{
    use SendsAppAdminOtp;

    public function loginAppAdmin(array $payload)
    {
        try {
            $appAdmin = Edumanageadmin::where('email', $payload['email'])->first();

            if (!$appAdmin) {
                throw new AuthException(
                    "The email you entered is not registered.",
                    401,
                    "Authentication Failed",
                    "This email address is not in our records. Please check for typos."
                );
            }

            if (!Hash::check($payload['password'], $appAdmin->password)) {
                throw new AuthException(
                    "The password you entered is incorrect.",
                    401,
                    "Authentication Failed",
                    "The password you provided does not match our records."
                );
            }

            return ['otp_token_header' => $this->issueOtp($appAdmin)];
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred during login. Please try again.", 500, "Server Error", "An unexpected system error occurred. We are investigating the issue.", $e);
        }
    }
}
