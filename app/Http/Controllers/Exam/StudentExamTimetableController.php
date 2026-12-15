<?php

namespace App\Http\Controllers\Exam;

use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use App\Services\Exam\StudentExamTimetable;
use Illuminate\Http\Request;

/** A student's exam timetables and Form B (see StudentExamTimetable). */
class StudentExamTimetableController extends Controller
{
    public function __construct(private StudentExamTimetable $timetables) {}

    public function show(Request $request, string $studentId, string $examId)
    {
        $timetable = $this->timetables->forExam($request->attributes->get('currentSchool'), $studentId, $examId);

        return ApiResponseService::success('Exam Timetable Fetched Successfully', $timetable, null, 200);
    }

    public function resit(Request $request, string $studentId, string $resitExamId)
    {
        $timetable = $this->timetables->forResit($request->attributes->get('currentSchool'), $studentId, $resitExamId);

        return ApiResponseService::success('Resit Timetable Fetched Successfully', $timetable, null, 200);
    }

    public function current(Request $request, string $studentId)
    {
        $timetable = $this->timetables->current($request->attributes->get('currentSchool'), $studentId);

        return ApiResponseService::success('Current Exam Timetable Fetched Successfully', $timetable, null, 200);
    }

    public function formB(Request $request, string $studentId, string $examId)
    {
        $formB = $this->timetables->formB($request->attributes->get('currentSchool'), $studentId, $examId);

        return ApiResponseService::success('Form B Fetched Successfully', $formB, null, 200);
    }
}
