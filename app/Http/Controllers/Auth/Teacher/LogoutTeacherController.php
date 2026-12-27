<?php

namespace App\Http\Controllers\Auth\Teacher;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Services\Auth\Teacher\LogoutTeacherService;
use Illuminate\Http\Request;

class LogoutTeacherController extends Controller
{
    protected LogoutTeacherService $logoutTeacherService;

    public function __construct(LogoutTeacherService $logoutTeacherService)
    {
        $this->logoutTeacherService = $logoutTeacherService;
    }

    public function logoutTeacher(Request $request)
    {
        $this->logoutTeacherService->logoutTeacher($request);
        return ApiResponseService::success("Logout Successfull", null, null, 200);
    }
}
