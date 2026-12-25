<?php

namespace App\Http\Controllers\ResitTimetable;

use App\Exceptions\ExamTimetable\ExamTimetableActivationConflict;
use App\Exceptions\ResitTimetable\ResitJointCoursesWithoutTime;
use App\Http\Controllers\Controller;
use App\Http\Requests\ResitTimetable\GenerateResitTimetableRequest;
use App\Http\Requests\ResitTimetable\ResitCourseSlotOptionsRequest;
use App\Services\ApiResponseService;
use App\Services\ResitTimetable\ActivateResitTimetableService;
use App\Services\ResitTimetable\ResitCourseSlotOptionService;
use App\Services\ResitTimetable\ResitApplySolutionService;
use App\Services\ResitTimetable\ResitInvigilatorService;
use App\Services\ResitTimetable\ResitTimetableGenerationDispatcher;
use App\Services\ResitTimetable\ResitTimetableInsightService;
use App\Services\ResitTimetable\ResitTimetableResultService;
use App\Services\ResitTimetable\ResitTimetableSetupService;
use App\Services\ResitTimetable\ResitTimetableVersionService;
use App\Services\ExamTimetable\Support\VersionSettings;
use Illuminate\Http\Request;

/** Resit timetable generation, versions, solutions, activation and invigilators. */
class ResitTimetableGenerationController extends Controller
{
    public function __construct(protected ResitTimetableResultService $results) {}

    // ── Setup ────────────────────────────────────────────────────────────

    public function getConstraints(ResitTimetableSetupService $setup)
    {
        return ApiResponseService::success('Resit Timetable Constraints Fetched Successfully', $setup->constraints(), null, 200);
    }

    public function getSchedulingData(Request $request, ResitTimetableSetupService $setup, string $resitExamId)
    {
        $data = $setup->schedulingData($this->school($request), $resitExamId);
        return ApiResponseService::success('Resit Scheduling Data Fetched Successfully', $data, null, 200);
    }

    /** The times each course's resit can be requested at, checked as generation would place them. */
    public function getCourseSlotOptions(ResitCourseSlotOptionsRequest $request, ResitCourseSlotOptionService $options, string $resitExamId)
    {
        $data = $options->options($this->school($request), $resitExamId, $request->validated());
        return ApiResponseService::success('Resit Course Slot Options Fetched Successfully', $data, null, 200);
    }

    // ── Generation and results ───────────────────────────────────────────

    public function generateTimetable(GenerateResitTimetableRequest $request, ResitTimetableGenerationDispatcher $dispatcher)
    {
        try {
            $version = $dispatcher->dispatch($this->school($request), $request->validated(), $this->resolveUser());
        } catch (ResitJointCoursesWithoutTime $missing) {
            return ApiResponseService::error($missing->getMessage(), null, 422, [
                'title' => $missing->getTitle(),
                'description' => $missing->getDescription(),
                'path' => $missing->getPath(),
                'joint_courses' => $missing->courses(),
            ]);
        }

        return ApiResponseService::success(
            'Resit timetable generation initiated successfully',
            ['version' => $version->only(['id', 'version_number', 'label', 'scheduler_status', 'resit_exam_id'])],
            null,
            200
        );
    }

    public function getTimetableStatus(Request $request, string $versionId)
    {
        $status = $this->results->getTimetableStatus($versionId, $this->school($request));
        return ApiResponseService::success('Resit Timetable Status Fetched Successfully', ['scheduler_status' => $status], null, 200);
    }

    public function getTimetableSlots(Request $request, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Slots Fetched Successfully', $this->results->getTimetableSlots($versionId, $this->school($request)), null, 200);
    }

    public function getTimetableRequestPayload(Request $request, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Request Payload Fetched Successfully', $this->results->getRequestPayload($versionId, $this->school($request)), null, 200);
    }

    public function getRawDiagnostics(Request $request, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Diagnostics Fetched Successfully', $this->results->getRawDiagnostics($versionId, $this->school($request)), null, 200);
    }

    public function getErrors(Request $request, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Errors Fetched Successfully', $this->results->getErrors($versionId, $this->school($request)), null, 200);
    }

    // ── Solutions ────────────────────────────────────────────────────────

    public function getTimetableSolutions(Request $request, ResitTimetableInsightService $insights, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Solutions Fetched Successfully', $insights->solutions($this->school($request), $versionId), null, 200);
    }

    public function applySolutions(Request $request, ResitApplySolutionService $solutions, string $versionId)
    {
        $data = $request->validate([
            'solution_ids' => 'required|array|min:1',
            'solution_ids.*' => 'required|string',
        ]);

        $result = $solutions->apply($this->school($request), $versionId, $data['solution_ids'], $this->resolveUser());
        return ApiResponseService::success('Resit Timetable Solutions Applied Successfully', $result, null, 200);
    }

    // ── Activation ───────────────────────────────────────────────────────

    public function activateTimetableVersion(Request $request, ActivateResitTimetableService $activation, string $versionId)
    {
        try {
            $result = $activation->activate($this->school($request), $versionId);
        } catch (ExamTimetableActivationConflict $conflict) {
            return ApiResponseService::error($conflict->getMessage(), null, 422, [
                'title' => $conflict->getTitle(),
                'description' => $conflict->getDescription(),
                'path' => null,
                'conflicts' => $conflict->conflicts(),
            ]);
        }

        return ApiResponseService::success('Resit Timetable Activated Successfully', $result, null, 200);
    }

    public function checkTimetableActivation(Request $request, ActivateResitTimetableService $activation, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Activation Checked Successfully', $activation->check($this->school($request), $versionId), null, 200);
    }

    public function getActiveTimetable(Request $request, ActivateResitTimetableService $activation, string $resitExamId)
    {
        return ApiResponseService::success('Active Resit Timetable Fetched Successfully', $activation->activeFor($this->school($request), $resitExamId), null, 200);
    }

    // ── Versions ─────────────────────────────────────────────────────────

    public function getVersions(Request $request, ResitTimetableVersionService $versions, string $resitExamId)
    {
        return ApiResponseService::success('Resit Timetable Versions Fetched Successfully', $versions->versionsFor($this->school($request), $resitExamId), null, 200);
    }

    public function createVersion(Request $request, ResitTimetableVersionService $versions)
    {
        $data = $request->validate([
            'resit_exam_id' => 'required|string|exists:resit_exams,id',
            'copy_from_version_id' => 'sometimes|nullable|string|exists:resit_timetable_versions,id',
            ...VersionSettings::rules(),
        ]);
        return ApiResponseService::success('Resit Timetable Version Created Successfully', $versions->createVersion($this->school($request), $data), null, 201);
    }

    public function getVersionSettings(Request $request, ResitTimetableVersionService $versions, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Version Settings Fetched Successfully', $versions->getSettings($this->school($request), $versionId), null, 200);
    }

    public function saveVersionSettings(Request $request, ResitTimetableVersionService $versions, string $versionId)
    {
        $request->validate(['settings' => 'present|nullable|array', ...VersionSettings::rules()]);
        return ApiResponseService::success('Resit Timetable Version Settings Saved Successfully', $versions->saveSettings($this->school($request), $versionId, $request->input('settings')), null, 200);
    }

    public function deleteVersion(Request $request, ResitTimetableVersionService $versions, string $versionId)
    {
        return ApiResponseService::success('Resit Timetable Version Deleted Successfully', $versions->deleteVersion($this->school($request), $versionId), null, 200);
    }

    // ── Invigilators ─────────────────────────────────────────────────────

    public function assignInvigilators(Request $request, ResitInvigilatorService $invigilators)
    {
        $data = $request->validate([
            'resit_exam_id' => 'required|string|exists:resit_exams,id',
            'invigilators' => 'required|array|min:1',
            'invigilators.*.actorable_id' => 'required|string',
            'invigilators.*.actorable_type' => 'required|string|max:150',
        ]);
        return ApiResponseService::success('Invigilators Assigned Successfully', $invigilators->assign($this->school($request), $data), null, 201);
    }

    public function removeInvigilators(Request $request, ResitInvigilatorService $invigilators)
    {
        $data = $request->validate([
            'resit_exam_id' => 'required|string|exists:resit_exams,id',
            'invigilator_ids' => 'required|array|min:1',
            'invigilator_ids.*' => 'required|string',
        ]);
        return ApiResponseService::success('Assigned Invigilators Removed Successfully', $invigilators->remove($this->school($request), $data), null, 200);
    }

    public function getInvigilators(Request $request, ResitInvigilatorService $invigilators, string $resitExamId)
    {
        return ApiResponseService::success('Assigned invigilators fetched Successfully', $invigilators->assigned($this->school($request), $resitExamId), null, 200);
    }

    public function getPotentialInvigilators(Request $request, ResitInvigilatorService $invigilators, string $resitExamId)
    {
        return ApiResponseService::success('Potential Invigilators Fetched Successfully', $invigilators->potential($this->school($request), $resitExamId), null, 200);
    }

    private function school(Request $request): object
    {
        return $request->attributes->get('currentSchool');
    }

    protected function resolveUser()
    {
        foreach (['student', 'teacher', 'schooladmin'] as $guard) {
            $user = request()->user($guard);
            if ($user !== null) {
                return $user;
            }
        }
        return null;
    }
}
