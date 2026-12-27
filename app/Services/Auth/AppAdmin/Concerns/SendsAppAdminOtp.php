<?php

namespace App\Services\Auth\AppAdmin\Concerns;

use App\Mail\SendOtpMail;
use App\Models\Edumanageadmin;
use App\Models\OTP;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

trait SendsAppAdminOtp
{
    /** Creates a code, emails it, and returns the token the client sends back with it. */
    protected function issueOtp(Edumanageadmin $appAdmin): string
    {
        $otpHeader = bin2hex(random_bytes(32));
        $otpRecord = new OTP([
            'token_header'   => Hash::make($otpHeader),
            'actorable_id'   => $appAdmin->id,
            'actorable_type' => Edumanageadmin::class,
        ]);

        // Only the latest code works.
        OTP::where('actorable_id', $appAdmin->id)
            ->where('actorable_type', Edumanageadmin::class)
            ->delete();

        $this->sendNewCode($otpRecord, $appAdmin);

        return $otpHeader;
    }

    /** Puts a new code on the record, restarts its expiry and emails the code. */
    protected function sendNewCode(OTP $otpRecord, Edumanageadmin $appAdmin): void
    {
        $otp = (string) random_int(100000, 999999);
        $expiresInMinutes = (int) config('auth.otp_expiry_minutes', 5);

        $otpRecord->fill([
            'otp'        => Hash::make($otp),
            'expires_at' => Carbon::now()->addMinutes($expiresInMinutes),
        ])->save();

        Mail::to($appAdmin->email)->queue(
            new SendOtpMail(
                otp: $otp,
                expiresInMinutes: $expiresInMinutes,
                recipientName: $appAdmin->name ?? 'App Admin'
            )
        );
    }
}
