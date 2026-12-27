<?php

namespace App\Http\Controllers\Auth\AppAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\OtpRequest;
use App\Services\ApiResponseService;
use App\Services\Auth\AppAdmin\ValidateOtpService;
use Illuminate\Http\Request;

class ValidateOtpController extends Controller
{
    protected ValidateOtpService $validateOtpService;
    public function __construct(ValidateOtpService $validateOtpService){
        $this->validateOtpService = $validateOtpService;
    }
    public function verifyAppAdminOtp(OtpRequest $request)
    {
        $token_header = $request->header('X-OTP-Token');
        $verifyOtp = $this->validateOtpService->verifyOtp($token_header, $request->otp);
        return ApiResponseService::success("OTP token verified Succesfully", $verifyOtp, null, 200);
    }
    public function requestNewCode(Request $request)
    {
        $token_header = $request->header('X-OTP-Token');
        $requestNewCode = $this->validateOtpService->requestOtp($token_header);
        return ApiResponseService::success("OTP token sent succesfully to email", $requestNewCode, null, 200);
    }
}
