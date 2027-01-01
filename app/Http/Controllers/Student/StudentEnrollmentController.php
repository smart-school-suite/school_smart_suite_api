<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\StudentEnrollmentResource;
use App\Services\ApiResponseService;
use App\Services\Student\StudentEnrollmentService;
use Illuminate\Http\Request;

/** A student's enrolment history. Transfers go through StudentTransferRequestController. */
class StudentEnrollmentController extends Controller
{
    public function __construct(private StudentEnrollmentService $enrollments) {}

    public function index(Request $request, string $studentId)
    {
        $history = $this->enrollments->historyFor($request->attributes->get('currentSchool'), $studentId, $request->user());

        return ApiResponseService::success('Student Enrolments Fetched Successfully', StudentEnrollmentResource::collection($history), null, 200);
    }
}
