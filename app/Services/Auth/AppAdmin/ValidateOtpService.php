<?php

namespace App\Services\Auth\AppAdmin;

use App\Exceptions\AuthException;
use App\Models\Edumanageadmin;
use App\Models\OTP;
use App\Services\Auth\AppAdmin\Concerns\SendsAppAdminOtp;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Hash;

class ValidateOtpService
{
    use SendsAppAdminOtp;

    public function verifyOtp(?string $tokenHeader, ?string $otp)
    {
        try {
            if (empty($tokenHeader) || empty($otp)) {
                throw new AuthException(
                    "Token header and OTP are required.",
                    400,
                    "Validation Error",
                    "Please provide both the token header and OTP."
                );
            }

            $otpRecord = $this->findActiveOtp($tokenHeader);

            if (!$otpRecord || !Hash::check($otp, $otpRecord->otp)) {
                throw new AuthException(
                    "Invalid or expired OTP token.",
                    401,
                    "Verification Failed",
                    "The provided OTP or token header is incorrect or has expired."
                );
            }

            $appAdmin = $this->findOwner($otpRecord);

            $token = $appAdmin->createToken('appAdminToken')->plainTextToken;

            $otpRecord->delete();

            return ['authToken' => $token];
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred. Please try again later.", 500, "Server Error", "An unexpected system error occurred during OTP verification.", $e);
        }
    }

    public function requestOtp(?string $tokenHeader)
    {
        try {
            if (empty($tokenHeader)) {
                throw new AuthException(
                    "OTP token header is required.",
                    400,
                    "Validation Error",
                    "Please provide the OTP token header."
                );
            }

            $otpRecord = $this->findActiveOtp($tokenHeader);

            if (!$otpRecord) {
                throw new AuthException(
                    "Expired or invalid OTP token.",
                    400,
                    "Request Failed",
                    "The provided OTP token header is invalid or has expired."
                );
            }

            $this->sendNewCode($otpRecord, $this->findOwner($otpRecord));

            return true;
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred while requesting a new OTP.", 500, "Server Error", "An unexpected system error occurred while generating a new OTP.", $e);
        }
    }

    private function findActiveOtp(string $tokenHeader): ?OTP
    {
        return OTP::where('actorable_type', Edumanageadmin::class)
            ->where('expires_at', '>', Carbon::now())
            ->get()
            ->first(fn (OTP $record) => Hash::check($tokenHeader, $record->token_header));
    }

    private function findOwner(OTP $otpRecord): Edumanageadmin
    {
        $appAdmin = Edumanageadmin::find($otpRecord->actorable_id);

        if (!$appAdmin) {
            $otpRecord->delete();
            throw new AuthException(
                "User associated with this OTP was not found. Please try logging in again.",
                404,
                "User Not Found",
                "The app admin account linked to this OTP could not be located."
            );
        }

        return $appAdmin;
    }
}
