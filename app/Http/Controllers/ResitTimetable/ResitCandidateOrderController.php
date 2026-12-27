<?php

namespace App\Http\Controllers\ResitTimetable;

use App\Http\Controllers\Controller;
use App\Models\ExamCandidateOrder\ExamCandidateOrder;
use App\Services\ApiResponseService;
use App\Services\ResitTimetable\ResitCandidateOrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Which resit students sit in which hall of a resit exam (see ResitCandidateOrderService). */
class ResitCandidateOrderController extends Controller
{
    public function __construct(private ResitCandidateOrderService $service) {}

    public function resitExams(Request $request)
    {
        $exams = $this->service->resitExams($request->attributes->get('currentSchool'));
        return ApiResponseService::success('Resit Exams Fetched Successfully', $exams, null, 200);
    }

    public function sheets(Request $request)
    {
        $data = $request->validate([
            'exam_ids' => ['required', 'array', 'min:1', 'max:200'],
            'exam_ids.*' => ['required', 'string'],
        ]);
        $sheets = $this->service->sheets($request->attributes->get('currentSchool'), $data['exam_ids']);
        return ApiResponseService::success('Candidate Lists Fetched Successfully', $sheets, null, 200);
    }

    public function show(Request $request, string $resitExamId)
    {
        $order = $this->service->show($request->attributes->get('currentSchool'), $resitExamId);
        return ApiResponseService::success('Candidate Order Fetched Successfully', $order, null, 200);
    }

    public function configure(Request $request, string $resitExamId)
    {
        $data = $request->validate([
            'method' => ['required', 'string', Rule::in(ExamCandidateOrder::METHODS)],
        ]);
        $order = $this->service->configure($request->attributes->get('currentSchool'), $resitExamId, $data['method']);
        return ApiResponseService::success('Candidate Order Configured Successfully', $order, null, 200);
    }

    public function reset(Request $request, string $resitExamId)
    {
        $this->service->reset($request->attributes->get('currentSchool'), $resitExamId);
        return ApiResponseService::success('Candidate Order Removed Successfully', null, null, 200);
    }
}
