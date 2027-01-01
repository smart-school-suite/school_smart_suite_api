<?php

namespace App\Http\Controllers\Auth\Student;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Support\Student\StudentSubscription;
use Illuminate\Http\Request;

class StudentSubscriptionController extends Controller
{
    /**
     * GET auth/student/subscription: the signed-in student's account
     * activation (status, dates, days left and academic year), for the
     * app's settings.
     */
    public function show(Request $request)
    {
        return ApiResponseService::success(
            'Account Activation Fetched Successfully',
            StudentSubscription::summary($request->user()),
            null,
            200
        );
    }
}
