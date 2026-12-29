<?php

namespace App\Services\SchoolEvent;

use App\Exceptions\AppException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Models\SchoolEvent\SchoolEvent;
use App\Models\SchoolEvent\SchoolEventCategory;
use Illuminate\Support\Carbon;
class EventCategoryService
{
    public function createEventCategory($currentSchool, $data, $authAdmin)
    {
        $categoryExist = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
            ->where("name", $data['name'])
            ->exists();
        if ($categoryExist) {
            throw new AppException(
                "Category already exists",
                409,
                "Duplicate Category",
                "An event category with the name '{$data['name']}' already exists in this school branch.",
                "/event-categories"
            );
        }

        $category = SchoolEventCategory::create([
            'school_branch_id' => $currentSchool->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'status' => true
        ]);

        return $category;
    }

    public function updateEventCategory($currentSchool, $updateData, $eventCategoryId, $authAdmin)
    {
        try {
            $category = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
                ->findOrFail($eventCategoryId);
        } catch (ModelNotFoundException $e) {
            throw new AppException(
                "Event Category not found",
                404,
                "Category Missing",
                "The event category with ID $eventCategoryId could not be found in this school branch for updating.",
                "/event-categories"
            );
        }

        $cleanData = array_filter($updateData);

        if (isset($cleanData['name'])) {
            $categoryExist = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
                ->where("name", $cleanData['name'])
                ->where("id", "!=", $eventCategoryId)
                ->exists();

            if ($categoryExist) {
                throw new AppException(
                    "Category name already exists",
                    409,
                    "Duplicate Category Name",
                    "An event category with the name '{$cleanData['name']}' already exists in this school branch.",
                    "/event-categories/" . $eventCategoryId . "/edit"
                );
            }
        }

        $category->update($cleanData);

        return $category;
    }

    public function deleteEventCategory($currentSchool, $eventCategoryId, $authAdmin)
    {
        try {
            $eventCategory = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
                ->findOrFail($eventCategoryId);
        } catch (ModelNotFoundException $e) {
            throw new AppException(
                "Event Category not found",
                404,
                "Category Missing",
                "The event category with ID $eventCategoryId could not be found in this school branch for deletion.",
                "/event-categories"
            );
        }

        if ($eventCategory->events()->exists()) {
            throw new AppException(
                "Category is in use",
                409,
                "Category In Use",
                "The event category '{$eventCategory->name}' cannot be deleted because there are events currently assigned to it.",
                "/event-categories"
            );
        }

        $eventCategory->delete();
        return $eventCategory;
    }
    public function getEventCategory($currentSchool)
    {
        $eventCategories = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
            ->get();

        if ($eventCategories->isEmpty()) {
            throw new AppException(
                "There are no event categories available for this school branch yet.",
                404,
                "No Event Categories Found",
                "We couldn't find any defined event categories for your school branch. Please ensure that event types (like 'Sports Day' or 'Parent-Teacher Meeting') have been created.", // Detailed User Message
                null
            );
        }

        return $eventCategories;
    }

    public function activateEventCategory($currentSchool, $eventCategoryId, $authAdmin)
    {
        $eventCategory = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
            ->find($eventCategoryId);

        if (!$eventCategory) {
            throw new AppException(
                "Event category ID '{$eventCategoryId}' not found for this school branch.",
                404,
                "Event Category Not Found",
                "We couldn't locate the event category you tried to activate. Please check the ID and ensure it belongs to your school branch.",
                null
            );
        }

        if ($eventCategory->status == true) {
            throw new AppException(
                "Event category '{$eventCategory->name}' is already active.",
                409,
                "Category Already Active",
                "This event category is already active and doesn't need to be activated again. No changes were made.",
                null
            );
        }

        $eventCategory->status = true;
        $eventCategory->save();
        return $eventCategory;
    }

    public function deactivateEventCategory($currentSchool, $eventCategoryId, $authAdmin)
    {
        $eventCategory = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
            ->find($eventCategoryId);

        if (!$eventCategory) {
            throw new AppException(
                "Event category ID '{$eventCategoryId}' not found for this school branch.",
                404,
                "Event Category Not Found ⚠️",
                "We couldn't locate the event category you tried to deactivate. Please check the ID and ensure it belongs to your current school branch.",
                null
            );
        }

        if ($eventCategory->status == false) {
            throw new AppException(
                "Event category '{$eventCategory->name}' is already deactivated.",
                409,
                "Category Already Deactivated 💤",
                "This event category is already inactive and doesn't need to be deactivated again. No changes were applied.",
                null
            );
        }

        $eventCategory->status = false;
        $eventCategory->save();
        return $eventCategory;
    }

    public function getActiveEventCategory($currentSchool)
    {
        $eventCategories = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
            ->where("status", true)
            ->get();

        if ($eventCategories->isEmpty()) {
            throw new AppException(
                "There are no event categories available for this school branch yet.",
                404,
                "No Event Categories Found",
                "We couldn't find any defined event categories for your school branch. Please ensure that event types (like 'Sports Day' or 'Parent-Teacher Meeting') have been created.", // Detailed User Message
                null
            );
        }

        return $eventCategories;
    }

    public function getEventCategoryDetails($currentSchool, $eventCategoryId)
    {
        $eventCategory = SchoolEventCategory::where("school_branch_id", $currentSchool->id)
            ->find($eventCategoryId);

        if (!$eventCategory) {
            throw new AppException(
                "Event category ID '{$eventCategoryId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Event Category Not Found 🧐",
                "We couldn't find the details for the specific event category you requested. Please verify the Category ID is correct and belongs to your school branch.",
                null
            );
        }

        return $eventCategory->toArray() + ['overview' => $this->overview($eventCategory)];
    }

    public const EVENT_STATES = ['draft', 'scheduled', 'active', 'expired'];

    /**
     * How the category is used: its events per state, what is on now and
     * coming up, the next event and the latest ones.
     */
    private function overview(SchoolEventCategory $category): array
    {
        $now = Carbon::now();
        $events = SchoolEvent::where('school_branch_id', $category->school_branch_id)
            ->where('event_category_id', $category->id);

        $counts = (clone $events)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byState = collect(self::EVENT_STATES)->mapWithKeys(fn ($state) => [$state => (int) ($counts[$state] ?? 0)])->all();

        // Published events (live or scheduled) that have not ended yet.
        $published = (clone $events)->whereIn('status', ['scheduled', 'active']);
        $next = (clone $published)->where('start_date', '>', $now)->orderBy('start_date')->first();

        return [
            'event_count' => array_sum($byState),
            'by_state' => $byState,
            'happening_now' => (clone $published)->where('start_date', '<=', $now)->where('end_date', '>=', $now)->count(),
            'upcoming' => (clone $published)->where('start_date', '>', $now)->count(),
            'next_event' => $next ? $this->eventSummary($next) : null,
            'latest' => (clone $events)->orderByDesc('updated_at')->limit(5)->get()
                ->map(fn (SchoolEvent $event) => $this->eventSummary($event))
                ->all(),
            'last_used_at' => (clone $events)->max('created_at'),
        ];
    }

    private function eventSummary(SchoolEvent $event): array
    {
        return [
            'id' => $event->id,
            'title' => $event->title,
            'status' => $event->status,
            'location' => $event->location,
            'start_date' => $event->start_date?->toIso8601String(),
            'end_date' => $event->end_date?->toIso8601String(),
            'updated_at' => $event->updated_at?->toIso8601String(),
        ];
    }
}
