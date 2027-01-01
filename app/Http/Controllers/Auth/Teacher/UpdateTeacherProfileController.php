<?php

namespace App\Http\Controllers\Auth\Teacher;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\Teacher\UpdateTeacherProfileRequest;
use App\Services\ApiResponseService;
use App\Services\Auth\Teacher\UpdateTeacherProfileService;

class UpdateTeacherProfileController extends Controller
{
    public function __construct(private UpdateTeacherProfileService $profiles) {}

    /** PATCH auth/teacher/profile: the signed-in teacher changes their own username, phone or address. */
    public function update(UpdateTeacherProfileRequest $request)
    {
        // CheckTeacherAccountStatus only lets teachers through.
        $updated = $this->profiles->update($request->user(), $request->validated());

        return ApiResponseService::success("Profile updated", $updated, null, 200);
    }
}
