<?php

namespace App\Http\Controllers\Auth\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\Student\UpdateStudentProfileRequest;
use App\Models\Student;
use App\Services\ApiResponseService;
use App\Services\Auth\Student\UpdateStudentProfileService;

class UpdateStudentProfileController extends Controller
{
    public function __construct(private UpdateStudentProfileService $profiles) {}

    /** PATCH auth/student/profile: the signed-in student changes their own username or phone. */
    public function update(UpdateStudentProfileRequest $request)
    {
        $student = $request->user();
        if (! $student instanceof Student) {
            return ApiResponseService::error("Only students can change their profile here", null, 403);
        }

        $updated = $this->profiles->update($student, $request->validated());
        return ApiResponseService::success("Profile updated", $updated, null, 200);
    }
}
