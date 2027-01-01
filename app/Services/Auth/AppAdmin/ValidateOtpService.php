<?php

namespace App\Services\Auth\AppAdmin;

use App\Jobs\AuthenticationJobs\SendOTPViaEmailJob;
use App\Models\OTP;
use App\Services\ApiResponseService;
use Carbon\Carbon;
use Illuminate\Support\Str;
use App\Models\Edumanageadmin;

class ValidateOtpService
{
    // Implement your logic here

    public function validateOtp($tokenHeader, $otp)
    {

        $otpRecord = OTP::where('otp', $otp)
            ->where('token_header', $tokenHeader)
            ->where('actorable_type', Edumanageadmin::class)
            ->first();

        if (!$otpRecord) {
            return ApiResponseService::error("Invald OTP token", null, 400);
        }

        if ($otpRecord->isExpired()) {
            return ApiResponseService::error("Expired Otp token", null, 400);
        }

        $user = Edumanageadmin::where('id', $otpRecord->actorable_id)->first();

        $token = $user->createToken('appAdminToken')->plainTextToken;

        $otpRecord->update(['used' => true]);

        $otpRecord->delete();

        return $token;
    }

    /** The new code only goes to the admin's e-mail address, never into the response. */
    public function requestOtp($otpTokenHeader) {

        $otpRecord = OTP::where('token_header', $otpTokenHeader)
            ->where('actorable_type', Edumanageadmin::class)
            ->first();
        $appAdmin = $otpRecord ? Edumanageadmin::find($otpRecord->actorable_id) : null;

        if (!$appAdmin) {
            return ApiResponseService::error("Invald OTP token", null, 400);
        }

        $newOtp = Str::random(6);

        $expiresAt = Carbon::now()->addMinutes(5);

        $otpRecord->update([
            'otp' => $newOtp,
            'expires_at' => $expiresAt,
        ]);

        SendOTPViaEmailJob::dispatch($appAdmin->email, $newOtp, 5);

        return null;
    }
}
