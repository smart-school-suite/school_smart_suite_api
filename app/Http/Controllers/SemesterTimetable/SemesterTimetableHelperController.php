<?php

namespace App\Http\Controllers\SemesterTimetable;

use App\Http\Controllers\Controller;
use App\Http\Requests\SemesterTimetable\AvailableTeacherRequest;
use App\Http\Requests\SemesterTimetable\GenerateSlotRequest;
use App\Http\Requests\SemesterTimetable\GetAvailableHallRequest;
use App\Http\Requests\SemesterTimetable\GetCourseRequest;
use App\Services\ApiResponseService;
use App\Services\SemesterTimetable\SemesterTimetableHelperService;
use App\Services\SemesterTimetable\AssignmentOptionService;
use App\Services\SemesterTimetable\SlotRecommendationService;
use App\Http\Requests\SemesterTimetable\AssignmentOptionsRequest;
use App\Http\Requests\SemesterTimetable\RecommendSlotRequest;
use Illuminate\Http\Request;

class SemesterTimetableHelperController extends Controller
{
    protected SemesterTimetableHelperService $semesterTimetableHelperService;
    public function __construct(
        SemesterTimetableHelperService $semesterTimetableHelperService
    ) {
        $this->semesterTimetableHelperService = $semesterTimetableHelperService;
    }

    public function getAvialableFixedTeachers(AvailableTeacherRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $teachers = $this->semesterTimetableHelperService->getAvailableTeachersFixed($currentSchool, $request->validated());
        return ApiResponseService::success("Available Fixed Teachers Fetched Successfully", $teachers, null, 200);
    }
    public function getAvailableTeachersPref(AvailableTeacherRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $teachers = $this->semesterTimetableHelperService->getAvailableTeachersPref($currentSchool, $request->validated());
        return ApiResponseService::success("Available Teachers Fetched Successfully", $teachers, null, 200);
    }
    public function getHallsSchoolSemesterId(Request $request, string $schoolSemesterId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $halls = $this->semesterTimetableHelperService->getHalls($currentSchool, $schoolSemesterId);
        return ApiResponseService::success("Halls Fetched Successfully", $halls, null, 200);
    }
    public function getTeachersSchooolSemesterId(Request $request, string $teacherId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $teachers = $this->semesterTimetableHelperService->getTeachers($currentSchool, $teacherId);
        return ApiResponseService::success("Teachers Fetched Successfully", $teachers, null, 200);
    }

    public function generateSlots(GenerateSlotRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $slots = $this->semesterTimetableHelperService->generateSlots($request->validated());
        return ApiResponseService::success("Slots Generated Successfully", $slots, null, 200);
    }

    public function getAvailableHalls(GetAvailableHallRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $slots = $this->semesterTimetableHelperService->getAvailableHalls($currentSchool, $request->validated());
        return ApiResponseService::success("Available Halls Fetched Successfully", $slots, null, 200);
    }

    public function getCourses(GetCourseRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $courses = $this->semesterTimetableHelperService->getCourses($currentSchool, $request->validated());
        return ApiResponseService::success("Courses Fetched Successfully", $courses, null, 200);
    }

    public function getRecommendedSlots(RecommendSlotRequest $request, SlotRecommendationService $recommendations)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $slots = $recommendations->recommend($currentSchool, $request->validated());
        return ApiResponseService::success("Recommended Slots Fetched Successfully", $slots, null, 200);
    }

    public function getAssignmentOptions(AssignmentOptionsRequest $request, AssignmentOptionService $options)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $result = $options->options($currentSchool, $request->validated());
        return ApiResponseService::success("Assignment Options Fetched Successfully", $result, null, 200);
    }
}
