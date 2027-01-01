<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\TransferStudentRequest;
use App\Http\Resources\Student\StudentEnrollmentResource;
use App\Models\Student;
use App\Services\ApiResponseService;
use App\Services\Student\StudentEnrollmentService;
use Illuminate\Http\Request;

/** A student's enrolments: their history, and transfers to another branch of the school. */
class StudentEnrollmentController extends Controller
{
    public function __construct(private StudentEnrollmentService $enrollments) {}

    public function index(Request $request, string $studentId)
    {
        $history = $this->enrollments->historyFor($request->attributes->get('currentSchool'), $studentId, $request->user());

        return ApiResponseService::success('Student Enrolments Fetched Successfully', StudentEnrollmentResource::collection($history), null, 200);
    }

    public function transferOptions(Request $request, string $studentId)
    {
        $options = $this->enrollments->transferOptions($request->attributes->get('currentSchool'), $studentId);

        return ApiResponseService::success('Transfer Options Fetched Successfully', $options, null, 200);
    }

    public function transfer(TransferStudentRequest $request, string $studentId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $student = Student::inBranch($currentSchool->id)->find($studentId);
        if (!$student) {
            return ApiResponseService::error('This student is not currently enrolled in your school branch.', null, 404);
        }

        $result = $this->enrollments->transfer($student, $currentSchool->id, $request->validated());
        $history = $this->enrollments->history($student);

        return ApiResponseService::success('Student Transferred Successfully', [
            'from' => new StudentEnrollmentResource($history->firstWhere('id', $result['from']->id)),
            'to' => new StudentEnrollmentResource($history->firstWhere('id', $result['to']->id)),
        ], null, 200);
    }
}
