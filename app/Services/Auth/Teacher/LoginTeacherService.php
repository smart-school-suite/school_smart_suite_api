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

class LoginTeacherService
{
    use EnsuresTeacherCanAuthenticate;

    public function loginTeacher(array $payload): array
    {
        try {
            if (empty($payload['email']) || empty($payload['password'])) {
                throw new AuthException(
                    "Email and password are required.",
                    400,
                    "Validation Error",
                    "Please ensure both email and password are provided."
                );
            }

            $teacher = Teacher::where('email', $payload['email'])->first();

            if (!$teacher) {
                throw new AuthException(
                    "The email you entered is not registered.",
                    401,
                    "Authentication Failed",
                    "This email address is not in our records. Please check for typos or contact your school administration."
                );
            }

            if (!Hash::check($payload['password'], $teacher->password)) {
                throw new AuthException(
                    "The password you entered is incorrect.",
                    401,
                    "Authentication Failed",
                    "The password you provided does not match our records."
                );
            }

            $this->ensureTeacherCanAuthenticate($teacher);
            $this->ensureTeacherIsActivated($teacher);

            $otp = (string) random_int(100000, 999999);
            $otpHeader = bin2hex(random_bytes(32));
            $expiresInMinutes = (int) config('auth.otp_expiry_minutes', 5);
            $expiresAt = Carbon::now()->addMinutes($expiresInMinutes);

            // Invalidate any pending codes for this teacher so only the latest one works.
            OTP::where('actorable_id', $teacher->id)
                ->where('actorable_type', Teacher::class)
                ->delete();

            OTP::create([
                'token_header'   => Hash::make($otpHeader),
                'actorable_id'   => $teacher->id,
                'actorable_type' => Teacher::class,
                'otp'            => Hash::make($otp),
                'expires_at'     => $expiresAt,
            ]);

            Mail::to($teacher->email)->queue(
                new SendOtpMail(
                    otp: $otp,
                    expiresInMinutes: $expiresInMinutes,
                    recipientName: $teacher->name ?? $teacher->first_name ?? 'Teacher'
                )
            );

            return ['otp_token_header' => $otpHeader];
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException("An unexpected error occurred during login. Please try again.", 500, "Server Error", "An unexpected system error occurred. We are investigating the issue.");
        }
    }
}
