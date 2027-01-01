<?php

namespace App\Http\Controllers\ExamTimetable;

use App\Http\Controllers\Controller;
use App\Models\ExamCandidateOrder\ExamCandidateOrder;
use App\Services\ApiResponseService;
use App\Services\ExamTimetable\ExamCandidateOrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Which candidates sit in which hall of an exam (see ExamCandidateOrderService). */
class ExamCandidateOrderController extends Controller
{
    public function __construct(private ExamCandidateOrderService $service) {}

    public function exams(Request $request)
    {
        $exams = $this->service->exams($request->attributes->get('currentSchool'));
        return ApiResponseService::success('Exams Fetched Successfully', $exams, null, 200);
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

    public function show(Request $request, string $examId)
    {
        $order = $this->service->show($request->attributes->get('currentSchool'), $examId);
        return ApiResponseService::success('Candidate Order Fetched Successfully', $order, null, 200);
    }

    public function configure(Request $request, string $examId)
    {
        $data = $request->validate([
            'method' => ['required', 'string', Rule::in(ExamCandidateOrder::METHODS)],
        ]);
        $order = $this->service->configure($request->attributes->get('currentSchool'), $examId, $data['method']);
        return ApiResponseService::success('Candidate Order Configured Successfully', $order, null, 200);
    }

    public function reset(Request $request, string $examId)
    {
        $this->service->reset($request->attributes->get('currentSchool'), $examId);
        return ApiResponseService::success('Candidate Order Removed Successfully', null, null, 200);
    }
}
