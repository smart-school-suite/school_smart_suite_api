<?php

namespace App\Http\Controllers\Auth\Teacher;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Services\ApiResponseService;
use App\Services\Auth\Teacher\ChangeTeacherPasswordService;

class ChangePasswordController extends Controller
{
    protected ChangeTeacherPasswordService $changeTeacherPasswordService;

    public function __construct(ChangeTeacherPasswordService $changeTeacherPasswordService)
    {
        $this->changeTeacherPasswordService = $changeTeacherPasswordService;
    }

    public function changeTeacherPassword(ChangePasswordRequest $request)
    {
        $this->changeTeacherPasswordService->changeTeacherPassword($request->validated());
        return ApiResponseService::success("Password changed successfully", null, null, 200);
    }
}
