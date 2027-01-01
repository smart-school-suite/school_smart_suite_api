<?php

namespace App\Services\SchoolEvent;

use App\Services\Notification\TeacherNotifier;
use App\Exceptions\AppException;
use App\Models\SchoolEvent\SchoolEventCategory;
use App\Models\SchoolEvent\SchoolEventInvitee;
use App\Models\SchoolEvent\SchoolEventLike;
use App\Models\SchoolEvent\SchoolEvent;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Asset\SchoolEventImageService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class EventService
{
    private const CONTENT_FIELDS = ['title', 'description', 'organizer', 'location', 'start_date', 'end_date', 'event_category_id'];
    private const STATUSES = ['all', 'active', 'scheduled', 'draft', 'expired'];

    public function __construct(
        private EventPublishingService $publishing,
        private SchoolEventImageService $imageService
    ) {}

    public function likeSchoolEvent(object $currentSchool, array $authUser, string $schoolEventId)
    {
        $schoolEvent = SchoolEvent::where('school_branch_id', $currentSchool->id)
            ->where('status', '!=', 'draft')
            ->where('published_at', '<=', Carbon::now())
            ->find($schoolEventId);

        if (!$schoolEvent) {
            throw new AppException(
                "School Event with ID '{$schoolEventId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Event Not Found ❌",
                "The event you are trying to like either does not exist, is not published yet, or does not belong to this school branch. Please verify the event ID.",
                null
            );
        }

        $isInvitee = SchoolEventInvitee::where('school_branch_id', $currentSchool->id)
            ->where('event_id', $schoolEvent->id)
            ->where('actorable_id', $authUser['userId'])
            ->where('actorable_type', $authUser['userType'])
            ->exists();

        if (!$isInvitee) {
            throw new AppException(
                "User {$authUser['userId']} is not an invitee of school event {$schoolEvent->id}.",
                403,
                "Not Invited",
                "Only people invited to this event can like it.",
                null
            );
        }

        $isLiked = DB::transaction(function () use ($currentSchool, $authUser, $schoolEvent) {
            $deleted = SchoolEventLike::where('school_branch_id', $currentSchool->id)
                ->where('event_id', $schoolEvent->id)
                ->where('likeable_id', $authUser['userId'])
                ->where('likeable_type', $authUser['userType'])
                ->delete();

            if ($deleted > 0) {
                return false;
            }

            SchoolEventLike::create([
                'school_branch_id' => $currentSchool->id,
                'event_id' => $schoolEvent->id,
                'likeable_id' => $authUser['userId'],
                'likeable_type' => $authUser['userType'],
            ]);

            return true;
        });

        return [
            'event_id' => $schoolEvent->id,
            'likes_count' => SchoolEventLike::where('event_id', $schoolEvent->id)->count(),
            'is_liked' => $isLiked,
        ];
    }

    public function getSchoolEventsByCategory(object $currentSchool, array $authUser, string $eventCategoryId)
    {
        $eventCategory = $this->findCategory($currentSchool, $eventCategoryId);

        $schoolEvents = $this->eventQuery($currentSchool, $authUser)
            ->where("event_category_id", $eventCategoryId)
            ->whereIn("status", ['active', 'scheduled'])
            ->orderBy('start_date')
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No current or upcoming '{$eventCategory->name}' events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Active School Events Found 📅 For this category",
                "We couldn't find any current or upcoming events scheduled under the '{$eventCategory->name}' category. Please ensure events have been created and their status is not set to 'expired'.",
                null
            );
        }

        return $schoolEvents->values()->all();
    }

    public function getSchoolEvents(object $currentSchool, array $authUser)
    {
        $schoolEvents = $this->eventQuery($currentSchool, $authUser)
            ->whereIn("status", ['active', 'scheduled'])
            ->orderBy('start_date')
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No current or upcoming school events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Active School Events Found 📅",
                "We couldn't find any current or upcoming events scheduled for your school branch. Please ensure that events have been created and their status is not set to 'expired'.",
                null
            );
        }

        return $this->groupByCategory($schoolEvents);
    }

    public function getExpiredSchoolEvents(object $currentSchool, array $authUser)
    {
        $schoolEvents = $this->eventQuery($currentSchool, $authUser)
            ->where("status", "expired")
            ->orderByDesc('end_date')
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No expired school events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Expired School Events Found 📅",
                "We couldn't find any Expired School Events for your school branch.",
                null
            );
        }

        return $this->groupByCategory($schoolEvents);
    }

    public function getExpiredSchoolEventsByCategory(object $currentSchool, array $authUser, string $eventCategoryId)
    {
        $eventCategory = $this->findCategory($currentSchool, $eventCategoryId);

        $schoolEvents = $this->eventQuery($currentSchool, $authUser)
            ->where("event_category_id", $eventCategoryId)
            ->where("status", "expired")
            ->orderByDesc('end_date')
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No Expired '{$eventCategory->name}' events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Expired School Events Found 📅 For this category",
                "We couldn't find any expired school events  under the '{$eventCategory->name}' category.",
                null
            );
        }

        return $schoolEvents->values()->all();
    }

    public function getScheduledSchoolEventsByCategory(object $currentSchool, string $eventCategoryId)
    {
        $eventCategory = $this->findCategory($currentSchool, $eventCategoryId);

        $schoolEvents = $this->eventQuery($currentSchool)
            ->where("event_category_id", $eventCategoryId)
            ->where("status", "scheduled")
            ->orderBy('published_at')
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No scheduled '{$eventCategory->name}' events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Scheduled School Events Found 📅 For this category",
                "We couldn't find any events scheduled under the '{$eventCategory->name}' category. Please ensure events have been created and their status set to scheduled.",
                null
            );
        }

        return $schoolEvents->values()->all();
    }

    public function getScheduledSchoolEvents(object $currentSchool)
    {
        $schoolEvents = $this->eventQuery($currentSchool)
            ->where("status", "scheduled")
            ->orderBy('published_at')
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No Scheduled School Events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Scheduled School Events Found 📅",
                "We couldn't find any events scheduled for your school branch. Please ensure that events have been created and their status set to scheduled.",
                null
            );
        }

        return $this->groupByCategory($schoolEvents);
    }

    public function getDraftSchoolEvents(object $currentSchool)
    {
        $schoolEvents = $this->eventQuery($currentSchool)
            ->where("status", "draft")
            ->latest()
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No draft school events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Draft School Events Found 📅",
                "We couldn't find any draft events for your school branch. Please ensure that events have been created and their status is set to 'draft'.",
                null
            );
        }

        return $this->groupByCategory($schoolEvents);
    }

    public function getDraftSchoolEventsByCategory(object $currentSchool, string $eventCategoryId)
    {
        $eventCategory = $this->findCategory($currentSchool, $eventCategoryId);

        $schoolEvents = $this->eventQuery($currentSchool)
            ->where("event_category_id", $eventCategoryId)
            ->where("status", "draft")
            ->latest()
            ->get();

        if ($schoolEvents->isEmpty()) {
            throw new AppException(
                "No draft '{$eventCategory->name}' events found for school branch ID '{$currentSchool->id}'.",
                404,
                "No Draft School Events Found For this category",
                "We couldn't find any draft events under the '{$eventCategory->name}' category. Please ensure events have been created and their status is set to 'draft'.",
                null
            );
        }

        return $schoolEvents->values()->all();
    }

    public function getSchoolEventsByStatus(object $currentSchool, string $status)
    {
        $status = strtolower($status);

        if (!in_array($status, self::STATUSES, true)) {
            throw new AppException(
                "Invalid school event status provided",
                400,
                "Invalid Status",
                "The provided status '{$status}' is not a valid school event state. Valid states are: " . implode(', ', self::STATUSES) . ".",
                null
            );
        }

        $schoolEvents = $this->eventQuery($currentSchool)
            ->when($status !== 'all', fn(Builder $query) => $query->where('status', $status))
            ->with(['eventAuthor.autorable'])
            ->withCount('invitees as invitee_count')
            ->latest()
            ->get();

        if ($schoolEvents->isEmpty()) {
            $label = $status === 'all' ? '' : "{$status} ";
            throw new AppException(
                "No {$label}school events found for school branch ID '{$currentSchool->id}'.",
                404,
                ucwords("{$label}School Events Missing"),
                "There are no {$label}school events available for this school branch.",
                null
            );
        }

        return $schoolEvents->map(fn(SchoolEvent $event) => $this->formatEventRow($event))->values();
    }

    public function schoolEventSummary(object $currentSchool): array
    {
        $counts = SchoolEvent::where('school_branch_id', $currentSchool->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'draft' => (int) ($counts['draft'] ?? 0),
            'scheduled' => (int) ($counts['scheduled'] ?? 0),
            'active' => (int) ($counts['active'] ?? 0),
            'expired' => (int) ($counts['expired'] ?? 0),
        ];
    }

    public function deleteSchoolEvent(object $currentSchool, string $eventId, $authAdmin)
    {
        $schoolEvent = SchoolEvent::where("school_branch_id", $currentSchool->id)
            ->find($eventId);

        if (!$schoolEvent) {
            throw new AppException(
                "School event ID '{$eventId}' not found or does not belong to school branch ID '{$currentSchool->id}'.",
                404,
                "Event Not Found for Deletion 🗑️",
                "We couldn't find the specific event you're trying to delete. Please verify the Event ID and confirm it belongs to your current school branch.",
                null
            );
        }

        DB::transaction(function () use ($currentSchool, $schoolEvent) {
            app(TeacherNotifier::class)->schoolEventCancelled($schoolEvent);
            $this->imageService->removeAllImages($schoolEvent, $currentSchool->id);
            $schoolEvent->delete();
        });

        return $schoolEvent;
    }

    public function getSchoolEventDetails(object $currentSchool, string $eventId, ?array $authUser = null)
    {
        $schoolEvent = $this->eventQuery($currentSchool, $authUser)
            ->with(['eventAuthor.autorable'])
            ->withCount('invitees as invitee_count')
            ->find($eventId);

        if (!$schoolEvent) {
            throw new AppException(
                "School event ID '{$eventId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Event Details Not Found 🔍",
                "We couldn't find the specific details for the event you requested. Please verify the Event ID is correct and belongs to your school branch.",
                null
            );
        }

        // Who was invited, per group, for the details drawer.
        $schoolEvent->setAttribute('school_wide', (bool) ($schoolEvent->audience['school_wide'] ?? false));
        $schoolEvent->setAttribute('invitee_breakdown', $this->inviteeBreakdown($schoolEvent->id));

        return $schoolEvent;
    }

    public function updateSchoolEventContent(array $eventData, object $currentSchool, string $eventId, $authAdmin)
    {
        $uploadedImages = collect();

        try {
            return DB::transaction(function () use ($eventData, $currentSchool, $eventId, &$uploadedImages) {
                $schoolEvent = SchoolEvent::where("school_branch_id", $currentSchool->id)
                    ->lockForUpdate()
                    ->find($eventId);

                if (!$schoolEvent) {
                    throw new AppException(
                        "School Event Not Found",
                        404,
                        "Event Not Found",
                        "The specified school event does not exist or does not belong to the current school.",
                        null
                    );
                }

                $updates = array_filter(
                    array_intersect_key($eventData, array_flip(self::CONTENT_FIELDS)),
                    fn($value) => !is_null($value) && $value !== ''
                );

                if (array_key_exists('tag_ids', $eventData)) {
                    $updates['tags'] = $this->publishing->getTags($eventData)->toArray();
                }

                $schoolEvent->fill($updates);

                if (Carbon::parse($schoolEvent->end_date)->lessThan(Carbon::parse($schoolEvent->start_date))) {
                    throw new AppException(
                        "Event end date is before its start date.",
                        422,
                        "Invalid Event Dates",
                        "The event end date must be on or after its start date.",
                        null
                    );
                }

                if ($schoolEvent->isDirty('end_date')) {
                    $schoolEvent->expires_at = $schoolEvent->end_date;
                }

                $schoolEvent->save();

                $this->imageService->removeImages($schoolEvent, $currentSchool->id, $eventData['remove_image_ids'] ?? []);
                $uploadedImages = $this->imageService->uploadImages($schoolEvent, $eventData['images'] ?? [], $currentSchool->id);
                $this->imageService->applyOrder($schoolEvent, $currentSchool->id, $eventData['image_order'] ?? [], $uploadedImages);

                return $schoolEvent->load(['currentImages', 'eventCategory']);
            });
        } catch (Throwable $exception) {
            $this->imageService->deleteObjects($uploadedImages->pluck('object_key')->all());
            throw $exception;
        }
    }

    public function uploadSchoolEventImages(object $currentSchool, string $eventId, array $images)
    {
        $schoolEvent = $this->findEvent($currentSchool, $eventId);

        $this->imageService->uploadImages($schoolEvent, $images, $currentSchool->id);

        return $schoolEvent->load(['currentImages']);
    }

    public function removeSchoolEventImages(object $currentSchool, string $eventId, array $imageIds)
    {
        $schoolEvent = $this->findEvent($currentSchool, $eventId);

        $this->imageService->removeImages($schoolEvent, $currentSchool->id, $imageIds);

        return $schoolEvent->load(['currentImages']);
    }

    public function getStudentUpcomingEvents(object $currentSchool, object $student)
    {
        $authUser = ['userId' => $student->id, 'userType' => get_class($student)];

        return $this->eventQuery($currentSchool, $authUser)
            ->whereIn('status', ['active', 'scheduled'])
            ->where('published_at', '<=', Carbon::now())
            ->where('end_date', '>=', Carbon::now())
            ->whereHas('invitees', function (Builder $query) use ($student) {
                $query->where('actorable_id', $student->id)
                    ->where('actorable_type', $student->getMorphClass());
            })
            ->orderBy('start_date')
            ->get()
            ->map(fn($event) => $this->presentForStudent($event))
            ->values();
    }

    /**
     * One event as the student app shows it (the same shape as
     * getStudentUpcomingEvents), for an event the student is invited to that
     * has been published. Past events are included so an old invitation still
     * opens; drafts and other students' events are not found.
     */
    public function getStudentEventDetails(object $currentSchool, object $student, string $eventId): array
    {
        $authUser = ['userId' => $student->id, 'userType' => get_class($student)];

        $event = $this->eventQuery($currentSchool, $authUser)
            ->whereIn('status', ['active', 'scheduled', 'expired'])
            ->whereNotNull('published_at')
            ->where('published_at', '<=', Carbon::now())
            ->whereHas('invitees', function (Builder $query) use ($student) {
                $query->where('actorable_id', $student->id)
                    ->where('actorable_type', $student->getMorphClass());
            })
            ->find($eventId);

        if (!$event) {
            throw new AppException(
                "School event '{$eventId}' is not available to this student.",
                404,
                "Event Not Found",
                "This event isn't available. It may have been removed, or you weren't invited to it.",
                null
            );
        }

        return $this->presentForStudent($event);
    }

    private function presentForStudent(SchoolEvent $event): array
    {
        return [
            "event_id" => $event->id,
            "title" => $event->title,
            "description" => $event->description ?? "No description available",
            "images" => $event->currentImages->map(fn($image) => [
                "id" => $image->id,
                "object_key" => $image->object_key,
                "width" => $image->width,
                "height" => $image->height,
            ])->values(),
            "location" => $event->location,
            "organizer" => $event->organizer,
            "start_date" => $event->start_date,
            "end_date" => $event->end_date,
            "category" => $event->eventCategory?->name,
            "tags" => $event->tags ?? [],
            "likes_count" => $event->likes_count ?? 0,
            "is_liked" => (bool) ($event->is_liked ?? false),
        ];
    }

    /** Invitee counts per group: ['admins' => n, 'teachers' => n, 'students' => n]. */
    private function inviteeBreakdown(string $eventId): array
    {
        $groups = [Schooladmin::class => 'admins', Teacher::class => 'teachers', Student::class => 'students'];
        $counts = array_fill_keys(array_values($groups), 0);

        SchoolEventInvitee::where('event_id', $eventId)
            ->selectRaw('actorable_type, count(*) as total')
            ->groupBy('actorable_type')
            ->pluck('total', 'actorable_type')
            ->each(function ($total, $type) use (&$counts, $groups) {
                $model = Relation::getMorphedModel($type) ?? $type;
                if (isset($groups[$model])) {
                    $counts[$groups[$model]] += (int) $total;
                }
            });

        return $counts;
    }

    private function eventQuery(object $currentSchool, ?array $authUser = null): Builder
    {
        $query = SchoolEvent::query()
            ->where("school_branch_id", $currentSchool->id)
            ->with(['eventCategory', 'currentImages'])
            ->withCount('schoolEventLikes as likes_count');

        if (!empty($authUser['userId'])) {
            $query->withExists(['schoolEventLikes as is_liked' => function (Builder $likes) use ($authUser) {
                $likes->where('likeable_id', $authUser['userId'])
                    ->where('likeable_type', $authUser['userType']);
            }]);
        }

        return $query;
    }

    private function findEvent(object $currentSchool, string $eventId): SchoolEvent
    {
        $schoolEvent = SchoolEvent::where("school_branch_id", $currentSchool->id)->find($eventId);

        if (!$schoolEvent) {
            throw new AppException(
                "School Event Not Found",
                404,
                "Event Not Found",
                "The specified school event does not exist or does not belong to the current school.",
                null
            );
        }

        return $schoolEvent;
    }

    private function findCategory(object $currentSchool, string $eventCategoryId): SchoolEventCategory
    {
        $eventCategory = SchoolEventCategory::where("school_branch_id", $currentSchool->id)->find($eventCategoryId);

        if (!$eventCategory) {
            throw new AppException(
                "Event category with ID '{$eventCategoryId}' not found.",
                404,
                "Category Not Found 🏷️",
                "The event category you requested does not exist. Please check the category ID.",
                null
            );
        }

        return $eventCategory;
    }

    private function formatEventRow(SchoolEvent $event): array
    {
        $author = $event->eventAuthor?->autorable;

        return [
            'id' => $event->id,
            'title' => $event->title,
            'description' => $event->description,
            'organizer' => $event->organizer,
            'location' => $event->location,
            'status' => $event->status,
            'event_category_id' => $event->event_category_id,
            'category_name' => $event->eventCategory?->name,
            'tags' => $event->tags ?? [],
            'invitee_count' => $event->invitee_count ?? 0,
            'likes_count' => $event->likes_count ?? 0,
            'image_count' => $event->currentImages->count(),
            'cover_image' => $event->currentImages->first()?->object_key,
            'start_date' => $event->start_date?->toDateTimeString(),
            'end_date' => $event->end_date?->toDateTimeString(),
            'published_at' => $event->published_at?->toDateTimeString(),
            'expires_at' => $event->expires_at?->toDateTimeString(),
            'created_at' => $event->created_at?->toDateTimeString(),
            'updated_at' => $event->updated_at?->toDateTimeString(),
            'author_name' => $author?->name,
            'author_username' => $author?->username,
            'author_first_name' => $author?->first_name,
            'author_last_name' => $author?->last_name,
            'author_profile' => $author?->profile_picture,
        ];
    }

    private function groupByCategory(Collection $schoolEvents): Collection
    {
        return $schoolEvents
            ->groupBy(fn($event) => $event->eventCategory?->name ?? 'Uncategorized')
            ->map(fn($events, $categoryName) => [
                "category_name" => $categoryName,
                "events" => $events->values()->all(),
            ])
            ->values();
    }
}
