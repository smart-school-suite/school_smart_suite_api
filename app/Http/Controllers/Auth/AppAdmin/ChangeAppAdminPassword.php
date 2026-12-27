<?php

namespace App\Http\Controllers\Auth\AppAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Services\ApiResponseService;
use App\Services\Auth\AppAdmin\ChangeAppAdminPasswordService;

class ChangeAppAdminPassword extends Controller
{
    protected ChangeAppAdminPasswordService $changeAppAdminPasswordService;
    public function __construct(ChangeAppAdminPasswordService $changeAppAdminPasswordService){
        $this->changeAppAdminPasswordService = $changeAppAdminPasswordService;
    }
    public function changeAppAdminPassword(ChangePasswordRequest $request){
       $this->changeAppAdminPasswordService->changeAppAdminPassword($request->validated());
       return ApiResponseService::success("Password changed successfully", null, null, 200);
    }

}
