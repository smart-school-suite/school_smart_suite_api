<?php

namespace App\Http\Controllers\Auth\Teacher;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Support\Teacher\TeacherSubscription;
use Illuminate\Http\Request;

class TeacherSubscriptionController extends Controller
{
    /**
     * GET auth/teacher/subscription: the signed-in teacher's account
     * activation (status, dates and days left), for the app's settings.
     */
    public function show(Request $request)
    {
        return ApiResponseService::success(
            'Account Activation Fetched Successfully',
            TeacherSubscription::summary($request->user()),
            null,
            200
        );
    }
}
