<?php

namespace App\Services\Auth\Teacher;

use App\Exceptions\AuthException;
use App\Mail\SendOtpMail;
use App\Models\OTP;
use App\Models\Teacher;
use App\Services\Auth\Teacher\Concerns\EnsuresTeacherCanAuthenticate;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class ValidateOtpService
{
    use EnsuresTeacherCanAuthenticate;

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

            $candidates = OTP::where('actorable_type', Teacher::class)
                ->where('expires_at', '>', Carbon::now())
                ->get();

            $otpRecord = $candidates->first(function ($record) use ($tokenHeader, $otp) {
                return Hash::check($tokenHeader, $record->token_header) && Hash::check($otp, $record->otp);
            });

            if (!$otpRecord) {
                throw new AuthException(
                    "Invalid or expired OTP token.",
                    401,
                    "Verification Failed",
                    "The provided OTP or token header is incorrect or has expired."
                );
            }

            $teacher = Teacher::find($otpRecord->actorable_id);

            if (!$teacher) {
                $otpRecord->delete();
                throw new AuthException(
                    "User associated with OTP not found. Please try logging in again.",
                    500,
                    "User Not Found",
                    "The teacher account linked to this OTP could not be located."
                );
            }

            // The account may have been deactivated, or its activation may
            // have run out, between login and OTP verification.
            $this->ensureTeacherCanAuthenticate($teacher);
            $this->ensureTeacherIsActivated($teacher);

            $token = $teacher->createToken('teacherToken')->plainTextToken;

            $otpRecord->delete();

            // Same as the school admin: the token is all the client needs. The
            // school is resolved from the token by IdentifyTenant (the old
            // school_branch_api_keys table no longer exists).
            return [
                'authToken' => $token,
            ];
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "An unexpected system error occurred during OTP verification."
            );
        }
    }

    public function requestOtp(?string $otpTokenHeader)
    {
        try {
            if (empty($otpTokenHeader)) {
                throw new AuthException(
                    "OTP token header is required.",
                    400,
                    "Validation Error",
                    "Please provide the OTP token header."
                );
            }

            $candidates = OTP::where('actorable_type', Teacher::class)
                ->where('expires_at', '>', Carbon::now())
                ->with(['actorable'])
                ->get();

            $otpRecord = $candidates->first(function ($record) use ($otpTokenHeader) {
                return Hash::check($otpTokenHeader, $record->token_header);
            });

            if (!$otpRecord) {
                throw new AuthException(
                    "Expired or invalid OTP token.",
                    400,
                    "Request Failed",
                    "The provided OTP token header is invalid or has expired. Please sign in again."
                );
            }

            $teacher = $otpRecord->actorable;

            if (!$teacher) {
                throw new AuthException(
                    "User associated with this OTP token was not found.",
                    404,
                    "User Not Found",
                    "The account linked to this OTP request could not be located."
                );
            }

            $this->ensureTeacherCanAuthenticate($teacher);

            $newOtp = (string) random_int(100000, 999999);
            $expiresInMinutes = (int) config('auth.otp_expiry_minutes', 5);
            $expiresAt = Carbon::now()->addMinutes($expiresInMinutes);

            $otpRecord->update([
                'otp'        => Hash::make($newOtp),
                'expires_at' => $expiresAt,
            ]);

            Mail::to($teacher->email)->queue(
                new SendOtpMail(
                    otp: $newOtp,
                    expiresInMinutes: $expiresInMinutes,
                    recipientName: $teacher->name ?? $teacher->first_name ?? 'Teacher'
                )
            );

            return true;
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException(
                "An unexpected error occurred while requesting a new OTP.",
                500,
                "Server Error",
                "An unexpected system error occurred while generating a new OTP."
            );
        }
    }
}
