<?php

namespace App\Http\Controllers\Auth\AppAdmin;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Http\Requests\Auth\PasswordResetRequest;
use App\Http\Requests\Auth\OtpRequest;
use App\Http\Requests\Auth\ChangePasswordUnAuthenticatedRequest;
use App\Services\Auth\AppAdmin\AppAdminPasswordResetService;

class PasswordResetController extends Controller
{
    protected AppAdminPasswordResetService $appAdminPasswordResetService;
    public function __construct(AppAdminPasswordResetService $appAdminPasswordResetService)
    {
        $this->appAdminPasswordResetService = $appAdminPasswordResetService;
    }
    public function resetAppAdminPassword(PasswordResetRequest $request)
    {
        $resetPassword = $this->appAdminPasswordResetService->resetPassword($request->validated());
        return ApiResponseService::success("OTP token sent successfully", $resetPassword, null, 200);
    }

    public function verifyAppAdminOtp(OtpRequest $request)
    {
        $token_header = $request->header('X-OTP-Token');
        $verifyOtp = $this->appAdminPasswordResetService->verifyOtp($request->otp, $token_header);
        return ApiResponseService::success("OTP token verified Successfully", $verifyOtp, null, 200);
    }
    public function changeAppAdminPasswordUnAuthenticated(ChangePasswordUnAuthenticatedRequest $request)
    {
        $this->appAdminPasswordResetService->changeAppAdminPasswordUnAuthenticated($request->validated(), $request->header('X-PASSWORD-RESET-Token'));
        return ApiResponseService::success("Password Changed Successfully", null, null, 200);
    }
}
