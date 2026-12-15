<?php

namespace App\Http\Controllers\SchoolEvent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Event\CreateEventRequest;
use App\Http\Requests\Event\UpdateEventContentRequest;
use App\Http\Requests\Event\UpdateEventDraftRequest;
use App\Http\Requests\Event\UploadEventImagesRequest;
use App\Http\Requests\Event\RemoveEventImagesRequest;
use App\Services\ApiResponseService;
use Illuminate\Http\Request;
use App\Services\SchoolEvent\CreateEventService;
use App\Services\SchoolEvent\EventService;
use App\Services\SchoolEvent\UpdateDraftEventStatusService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;

class SchoolEventController extends Controller
{
    protected CreateEventService $createEventService;
    protected EventService $eventService;

    protected UpdateDraftEventStatusService $updateDraftEventStatusService;

    public function __construct(
        CreateEventService $createEventService,
        EventService $eventService,
        UpdateDraftEventStatusService $updateDraftEventStatusService
    ) {
        $this->createEventService = $createEventService;
        $this->eventService = $eventService;
        $this->updateDraftEventStatusService = $updateDraftEventStatusService;
    }

    public function likeSchoolEvent(Request $request, string $schoolEventId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        // { event_id, likes_count, is_liked }: liking again takes the like back.
        $like = $this->eventService->likeSchoolEvent($currentSchool, $this->getAuthenticatedUser(), $schoolEventId);
        return ApiResponseService::success($like['is_liked'] ? "Event Liked Successfully" : "Event Like Removed", $like, null, 200);
    }
    public function getSchoolEventByCategory(Request $request, string $eventCategoryId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvents = $this->eventService->getSchoolEventsByCategory($currentSchool, $this->getAuthenticatedUser(), $eventCategoryId,);
        return ApiResponseService::success("Events Fetched Successfully", $schoolEvents, null, 200);
    }
    public function createSchoolEvent(CreateEventRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $createSchoolEvent = $this->createEventService->createSchoolEvent($currentSchool, $this->getAuthenticatedUser(), $request->validated());
        return ApiResponseService::success("School Event Created Successfully", $createSchoolEvent, null, 201);
    }
    public function updateDraftSchoolEvent(UpdateEventDraftRequest $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $updateDraftSchoolEvent = $this->updateDraftEventStatusService->updateDraftSchoolEvent($currentSchool, $this->getAuthenticatedUser(), $request->validated());
        return ApiResponseService::success("Draft School Event Updated Successfully", $updateDraftSchoolEvent, null, 200);
    }
    public function updateSchoolEventContent(UpdateEventContentRequest $request, string $schoolEventId)
    {
        $authAdmin = $this->getAuthenticatedUser();
        $currentSchool = $request->attributes->get('currentSchool');
        $updateEventContent = $this->eventService->updateSchoolEventContent($request->validated(), $currentSchool, $schoolEventId, $authAdmin['authUser']);
        return ApiResponseService::success("School Event Content Updated Successfully", $updateEventContent, null, 200);
    }
    public function uploadSchoolEventImages(UploadEventImagesRequest $request, string $schoolEventId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvent = $this->eventService->uploadSchoolEventImages($currentSchool, $schoolEventId, $request->validated()['images']);
        return ApiResponseService::success("School Event Images Uploaded Successfully", $schoolEvent, null, 201);
    }
    public function removeSchoolEventImages(RemoveEventImagesRequest $request, string $schoolEventId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvent = $this->eventService->removeSchoolEventImages($currentSchool, $schoolEventId, $request->validated()['image_ids']);
        return ApiResponseService::success("School Event Images Removed Successfully", $schoolEvent, null, 200);
    }
    public function deleteSchoolEventContent(Request $request, string $schoolEventId)
    {
        $authAdmin = $this->getAuthenticatedUser();
        $currentSchool = $request->attributes->get('currentSchool');
        $this->eventService->deleteSchoolEvent($currentSchool, $schoolEventId, $authAdmin['authUser']);
        return ApiResponseService::success("School Event Deleted Successfully", null, null, 200);
    }
    public function getSchoolEventDetails(Request $request, string $schoolEventId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEventDetails = $this->eventService->getSchoolEventDetails($currentSchool, $schoolEventId, $this->getAuthenticatedUser());
        return ApiResponseService::success("School Event Details Fetched Successfully", $schoolEventDetails, null, 200);
    }
    public function getExpiredSchoolEvents(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvents = $this->eventService->getExpiredSchoolEvents($currentSchool, $this->getAuthenticatedUser());
        return ApiResponseService::success("Expired School Events Fetched Successfully", $schoolEvents, null, 200);
    }
    public function getExpiredSchoolEventsByCategory(Request $request, string $eventCategoryId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvents = $this->eventService->getExpiredSchoolEventsByCategory($currentSchool, $this->getAuthenticatedUser(), $eventCategoryId);
        return ApiResponseService::success("Expired Events Fetched Successfully", $schoolEvents, null, 200);
    }
    public function getSchoolEvents(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvents = $this->eventService->getSchoolEvents($currentSchool, $this->getAuthenticatedUser());
        return ApiResponseService::success("School Events Fetched Successfully", $schoolEvents, null, 200);
    }
    public function getSchoolEventsByStatus(Request $request, string $status)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $schoolEvents = $this->eventService->getSchoolEventsByStatus($currentSchool, $status);
        return ApiResponseService::success("School Events Fetched Successfully", $schoolEvents, null, 200);
    }
    public function getSchoolEventSummary(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $summary = $this->eventService->schoolEventSummary($currentSchool);
        return ApiResponseService::success("School Event Summary Fetched Successfully", $summary, null, 200);
    }
    public function getScheduledSchoolEventsByCategory(Request $request, string $eventCategoryId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $scheduledSchoolEvents = $this->eventService->getScheduledSchoolEventsByCategory($currentSchool,  $eventCategoryId);
        return ApiResponseService::success("Scheduled School Events Fetched Successfully", $scheduledSchoolEvents, null, 200);
    }
    public function getScheduledSchoolEvents(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $scheduledSchoolEvents = $this->eventService->getScheduledSchoolEvents($currentSchool);
        return ApiResponseService::success("Scheduled School Events Fetched Successfully", $scheduledSchoolEvents, null, 200);
    }
    public function getDraftSchoolEvents(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $draftSchoolEvents = $this->eventService->getDraftSchoolEvents($currentSchool);
        return ApiResponseService::success("Draft School Events Fetched Successfully", $draftSchoolEvents, null, 200);
    }
    public function getDraftSchoolEventsByCategory(Request $request, string $eventCategoryId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $draftSchoolEvents = $this->eventService->getDraftSchoolEventsByCategory($currentSchool,  $eventCategoryId);
        return ApiResponseService::success("Draft School Events Fetched Successfully", $draftSchoolEvents, null, 200);
    }
    public function getStudentUpcomingSchoolEvents(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $authStudent = $this->getAuthenticatedUser();
        $schoolEvents = $this->eventService->getStudentUpcomingEvents($currentSchool, $authStudent['authUser']);
        return ApiResponseService::success("Upcoming School Events Fetched Successfully", $schoolEvents, null, 200);
    }
    public function getStudentSchoolEventDetails(Request $request, string $schoolEventId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $authStudent = $this->getAuthenticatedUser();
        $schoolEvent = $this->eventService->getStudentEventDetails($currentSchool, $authStudent['authUser'], $schoolEventId);
        return ApiResponseService::success("School Event Details Fetched Successfully", $schoolEvent, null, 200);
    }

    private function getAuthenticatedUser()
    {
        $user = Auth::user();

        if ($user instanceof Model) {
            return [
                'userId' => $user->id,
                'userType' => get_class($user),
                'authUser' => $user
            ];
        }

        return [
            'userId' => null,
            'userType' => null,
            'authUser' => $user
        ];
    }
}
