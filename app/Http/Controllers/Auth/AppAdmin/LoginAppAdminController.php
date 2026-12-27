<?php

namespace App\Http\Controllers\Auth\AppAdmin;

use App\Http\Controllers\Controller;
use App\Services\Auth\AppAdmin\LoginAppAdminService;
use App\Http\Requests\Auth\LoginAppAdminRequest;
use App\Services\ApiResponseService;

class LoginAppAdminController extends Controller
{
    protected LoginAppAdminService $loginAppAdminService;
    public function __construct(LoginAppAdminService $loginAppAdminService){
         $this->loginAppAdminService = $loginAppAdminService;
    }
    public function loginAppAdmin(LoginAppAdminRequest $request)
    {
       $loginAppAdmin = $this->loginAppAdminService->loginAppAdmin($request->validated());
       return ApiResponseService::success("OTP sent successfully to your email", $loginAppAdmin, null, 200);
    }
}
