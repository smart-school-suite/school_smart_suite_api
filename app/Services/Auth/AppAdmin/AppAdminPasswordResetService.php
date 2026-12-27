<?php

namespace App\Services\Auth\AppAdmin;

use App\Exceptions\AuthException;
use App\Models\Edumanageadmin;
use App\Models\OTP;
use App\Models\PasswordResetToken;
use App\Services\Auth\AppAdmin\Concerns\SendsAppAdminOtp;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Hash;

class AppAdminPasswordResetService
{
    use SendsAppAdminOtp;

    public function resetPassword(array $passwordResetData)
    {
        try {
            $appAdmin = Edumanageadmin::where('email', $passwordResetData['email'])->first();

            if (!$appAdmin) {
                throw new AuthException(
                    "The email you entered is not registered.",
                    401,
                    "Authentication Failed",
                    "This email address is not in our records. Please check for typos."
                );
            }

            return ['otp_token_header' => $this->issueOtp($appAdmin)];
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred during password reset. Please try again.", 500, "Server Error", "An unexpected system error occurred. We are investigating the issue.", $e);
        }
    }

    public function verifyOtp(?string $otp, ?string $tokenHeader)
    {
        try {
            if (empty($otp) || empty($tokenHeader)) {
                throw new AuthException(
                    "OTP and token header are required.",
                    400,
                    "Validation Error",
                    "Both the OTP and a valid token header must be provided to proceed."
                );
            }

            $otpRecord = OTP::where('actorable_type', Edumanageadmin::class)
                ->get()
                ->first(fn (OTP $record) => Hash::check($tokenHeader, $record->token_header)
                    && Hash::check($otp, $record->otp));

            if (!$otpRecord) {
                throw new AuthException(
                    "The OTP or token header provided is invalid.",
                    401,
                    "Verification Failed",
                    "The code you entered is incorrect or has already been used. Please check your inputs or request a new code."
                );
            }

            if ($otpRecord->isExpired()) {
                $otpRecord->delete();
                throw new AuthException(
                    "OTP_EXPIRED",
                    401,
                    "Expired OTP",
                    "The verification code has expired. Please request a new code to continue."
                );
            }

            PasswordResetToken::where('actorable_id', $otpRecord->actorable_id)
                ->where('actorable_type', Edumanageadmin::class)
                ->delete();

            $passwordResetToken = bin2hex(random_bytes(32));

            PasswordResetToken::create([
                'token'          => Hash::make($passwordResetToken),
                'actorable_id'   => $otpRecord->actorable_id,
                'actorable_type' => Edumanageadmin::class,
                'expires_at'     => Carbon::now()->addHour(),
            ]);

            $otpRecord->delete();

            return ['reset_token' => $passwordResetToken];
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred during OTP verification. Please try again.", 500, "Server Error", "An unexpected system error occurred. We are investigating the issue.", $e);
        }
    }

    public function changeAppAdminPasswordUnAuthenticated(array $passwordData, ?string $passwordResetToken)
    {
        try {
            if (empty($passwordResetToken)) {
                throw new AuthException(
                    "A password reset token is required.",
                    400,
                    "Validation Error",
                    "Please restart the password reset process to obtain a valid reset token."
                );
            }

            $tokenRecord = PasswordResetToken::where('actorable_type', Edumanageadmin::class)
                ->get()
                ->first(fn (PasswordResetToken $record) => Hash::check($passwordResetToken, $record->token));

            if (!$tokenRecord) {
                throw new AuthException(
                    "The password reset token provided is invalid.",
                    401,
                    "Authentication Failed",
                    "The reset token is invalid or has already been used. Please restart the password reset process."
                );
            }

            if ($tokenRecord->isExpired()) {
                $tokenRecord->delete();
                throw new AuthException(
                    "RESET_TOKEN_EXPIRED",
                    401,
                    "Expired Token",
                    "This password reset token has expired. Please restart the password reset process to receive a new one."
                );
            }

            $appAdmin = Edumanageadmin::find($tokenRecord->actorable_id);

            if (!$appAdmin) {
                $tokenRecord->delete();
                throw new AuthException(
                    "Could not find the associated user.",
                    404,
                    "User Not Found",
                    "The app admin associated with this password reset token could not be found."
                );
            }

            $appAdmin->password = Hash::make($passwordData['new_password']);
            $appAdmin->save();

            $tokenRecord->delete();

            // Whoever was signed in with the old password is signed out.
            $appAdmin->tokens()->delete();
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred while resetting password. Please try again.", 500, "Server Error", "An unexpected system error occurred. We are investigating the issue.", $e);
        }
    }
}
