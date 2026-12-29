<?php

namespace App\Services\Announcement;

use App\Exceptions\AppException;
use App\Jobs\NotificationJobs\SendAdminAnnouncementScheduleReminderNotiJob;
use App\Jobs\NotificationJobs\SendAdminScheduledAnnouncementNotiJob;
use App\Models\Announcement;
use App\Models\AnnouncementTag;
use App\Services\Announcement\Concerns\HandlesAnnouncementAudience;
use App\Services\Audience\AudienceResolverService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saves changes to a draft announcement, or publishes it (now or scheduled).
 * The audience is the one the app sends, in the same shape as when an
 * announcement is created, and reaches the same recipients.
 */
class UpdateDraftAnnouncementService
{
    use HandlesAnnouncementAudience;

    public function __construct(private AudienceResolverService $audienceResolver) {}

    public function updateDraftAnnouncement(object $currentSchool, array $authenticatedUser, array $data): Announcement
    {
        return DB::transaction(function () use ($currentSchool, $authenticatedUser, $data) {
            $announcement = Announcement::where('id', $data['announcement_id'])
                ->where('school_branch_id', $currentSchool->id)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->first();

            if (!$announcement) {
                throw new AppException(
                    "Draft Announcement Not Found",
                    404,
                    "Draft Announcement Not Found",
                    "The specified draft announcement could not be found or is not in draft status. Please ensure the announcement exists and is a draft.",
                    null
                );
            }

            $inputStatus = $data['status'] ?? 'draft';
            $tags = array_key_exists('tag_ids', $data) ? $this->getTags($data) : null;

            $details = [
                'title' => array_key_exists('title', $data) ? $data['title'] : $announcement->title,
                'content' => array_key_exists('content', $data) ? $data['content'] : $announcement->content,
                'category_id' => array_key_exists('category_id', $data) ? $data['category_id'] : $announcement->category_id,
                'label_id' => array_key_exists('label_id', $data) ? $data['label_id'] : $announcement->label_id,
                'tags' => $tags !== null ? json_encode($tags->toArray()) : $announcement->tags,
                'audience' => $this->hasAudience($data) ? $this->audienceJson($data) : $announcement->audience,
            ];

            if ($inputStatus === 'draft') {
                $announcement->update($details);
                return $announcement;
            }

            // Publishing: the recipients come from the audience in the request.
            $audience = $this->resolveRecipients($this->audienceResolver, $currentSchool, $data);

            $hasPublishedAt = !empty($data['published_at']);
            $intendedScheduled = $inputStatus === 'scheduled' || ($hasPublishedAt && Carbon::parse($data['published_at'])->isFuture());

            if ($intendedScheduled && !$hasPublishedAt) {
                throw new AppException(
                    "Published Time Required for Scheduled Announcement",
                    400,
                    "Published Time Required",
                    "You are trying to schedule an announcement, but no published time was provided. Please specify a future date and time.",
                    null
                );
            }

            $publishedAt = $hasPublishedAt ? Carbon::parse($data['published_at']) : Carbon::now();
            $isScheduled = $hasPublishedAt && $publishedAt->isFuture();

            if ($hasPublishedAt && $publishedAt->isPast()) {
                throw new AppException(
                    "Published Time Cannot Be in the Past",
                    400,
                    "Invalid Published Time",
                    "The provided published time is in the past. Please provide a future date or leave it blank for immediate publication.",
                    null
                );
            }

            if ($isScheduled && $publishedAt->gt(now()->addDays(30))) {
                throw new AppException(
                    "Scheduled Time Too Far in the Future",
                    400,
                    "Scheduled Time Limit Exceeded",
                    "The scheduled publication time is more than 30 days in the future. Please choose a closer date to avoid long queue delays.",
                    null
                );
            }

            $targetStatus = $isScheduled ? 'scheduled' : 'active';

            if ($inputStatus === 'scheduled' && $targetStatus !== 'scheduled') {
                throw new AppException(
                    "Invalid Scheduled Configuration",
                    400,
                    "Scheduled Announcement Misconfigured",
                    "You specified a scheduled status, but the provided published time is not in the future or is invalid. Please correct the published time.",
                    null
                );
            }

            if (!empty($data['expires_at'])) {
                $expiresAt = Carbon::parse($data['expires_at']);
            } else {
                $expiresAt = $publishedAt->copy()->addDays(7);
            }

            if ($expiresAt->lte($publishedAt)) {
                throw new AppException(
                    "Expires Time Must Be After Published Time",
                    400,
                    "Invalid Expires Time",
                    "The expiration time must be after the published time. Please adjust the dates accordingly.",
                    null
                );
            }

            if ($expiresAt->diffInDays($publishedAt) > 365) {
                throw new AppException(
                    "Expires Time Too Far in the Future",
                    400,
                    "Expires Time Limit Exceeded",
                    "The expiration time is more than 1 year after publication. Please choose a shorter duration.",
                    null
                );
            }

            $announcement->update($details + [
                'status' => $targetStatus,
                'published_at' => $publishedAt,
                'expires_at' => $expiresAt,
                'notification_sent_at' => null,
            ]);

            $this->storeRecipients($currentSchool, $announcement->id, $audience);

            if ($targetStatus === 'scheduled') {
                SendAdminScheduledAnnouncementNotiJob::dispatch($announcement->id, $authenticatedUser, $currentSchool->id);
                if ($publishedAt->greaterThan(now()->addMinutes(10))) {
                    SendAdminAnnouncementScheduleReminderNotiJob::dispatch($announcement->id, $authenticatedUser, $currentSchool->id)
                        ->delay($publishedAt->copy()->subMinutes(5));
                }
            }

            return $announcement;
        });
    }

    private function hasAudience(array $data): bool
    {
        foreach (['school_wide', 'admin_audience', 'student_audience', 'teacher_audience'] as $key) {
            if (array_key_exists($key, $data)) {
                return true;
            }
        }
        return false;
    }

    protected function getTags(array $data): Collection
    {
        if (empty($data['tag_ids'])) {
            return collect();
        }

        $tagIds = collect($data['tag_ids'])->pluck('tag_id')->filter()->unique()->toArray();
        $tags = AnnouncementTag::whereIn("id", $tagIds)->get();

        if ($tags->count() < count($tagIds)) {
            throw new AppException(
                "Some Tags Not Found",
                404,
                "Some Tags Not Found",
                "One or more selected tags could not be found. Please check that the tags exist and have not been deleted.",
                null
            );
        }

        return $tags;
    }
}
