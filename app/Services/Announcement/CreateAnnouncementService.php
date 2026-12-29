<?php

namespace App\Services\Announcement;

use App\Exceptions\AppException;
use App\Jobs\NotificationJobs\SendAdminAnnouncementScheduleReminderNotiJob;
use App\Jobs\NotificationJobs\SendAdminScheduledAnnouncementNotiJob;
use App\Models\Announcement;
use App\Models\AnnouncementTag;
use App\Models\AnnouncementAuthor;
use App\Services\Announcement\Concerns\HandlesAnnouncementAudience;
use App\Services\Audience\AudienceResolverService;
use App\Services\Audience\ResolvedAudienceService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;


class CreateAnnouncementService
{
    use HandlesAnnouncementAudience;

    public function __construct(private AudienceResolverService $audienceResolver) {}

    public function createAnnouncement(object $currentSchool, array $authenticatedUser, array $data)
    {
        $isDraft = ($data['status'] ?? null) === 'draft';
        $tags = $this->getTags($data);

        // A draft has no recipients yet: they are worked out when it is published.
        $audience = $isDraft ? null : $this->resolveRecipients($this->audienceResolver, $currentSchool, $data);

        return $this->createAnnouncementContent($currentSchool, $authenticatedUser, $data, $tags, $audience);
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

    public function createAnnouncementContent(object $currentSchool, array $authenticatedUser, array $data, Collection $tags, ?ResolvedAudienceService $audience = null)
    {
        return DB::transaction(function () use ($currentSchool, $authenticatedUser, $data, $tags, $audience) {
            $isDraft = ($data['status'] ?? null) === 'draft';
            $hasPublishedAt = !empty($data['published_at']);
            $intendedScheduled = ($data['status'] ?? null) === 'scheduled' || ($hasPublishedAt && Carbon::parse($data['published_at'])->isFuture());

            if ($intendedScheduled && !$hasPublishedAt) {
                throw new AppException(
                    "Published Time Required for Scheduled Announcement",
                    400,
                    "Published Time Required",
                    "You are trying to schedule an announcement, but no published time was provided. Please specify a future date and time.",
                    null
                );
            }

            $publishedAt = $isDraft ? null : ($hasPublishedAt ? Carbon::parse($data['published_at']) : Carbon::now());
            $isScheduled = !$isDraft && $hasPublishedAt && $publishedAt->isFuture();

            if (!$isDraft && $hasPublishedAt && $publishedAt->isPast()) {
                throw new AppException(
                    "Published Time Cannot Be in the Past",
                    400,
                    "Invalid Published Time",
                    "The provided published time is in the past. Please provide a future date or leave it blank for immediate publication.",
                    null
                );
            }

            if ($isScheduled && $publishedAt->diffInDays(Carbon::now()) > 30) {
                throw new AppException(
                    "Scheduled Time Too Far in the Future",
                    400,
                    "Scheduled Time Limit Exceeded",
                    "The scheduled publication time is more than 30 days in the future. Please choose a closer date to avoid long queue delays.",
                    null
                );
            }

            $status = $isDraft ? 'draft' : ($isScheduled ? 'scheduled' : 'active');

            if (($data['status'] ?? null) === 'scheduled' && $status !== 'scheduled') {
                throw new AppException(
                    "Invalid Scheduled Configuration",
                    400,
                    "Scheduled Announcement Misconfigured",
                    "You specified a scheduled status, but the provided published time is not in the future or is invalid. Please correct the published time.",
                    null
                );
            }

            $expiresAt = $isDraft ? null : $publishedAt->copy()->addDays(7);

            $announcement = Announcement::create([
                'title' => $data['title'] ?? null,
                'content' => $data['content'] ?? null,
                'status' => $status,
                'published_at' => $publishedAt,
                'expires_at' => $expiresAt,
                'category_id' => $data['category_id'] ?? null,
                'label_id' => $data['label_id'] ?? null,
                'notification_sent_at' => null,
                'audience' => $this->audienceJson($data),
                'tags' => json_encode($tags->toArray()),
                'school_branch_id' => $currentSchool->id,
            ]);

            if ($audience && !$audience->isEmpty()) {
                $this->storeRecipients($currentSchool, $announcement->id, $audience);
            }

            AnnouncementAuthor::create([
                'school_branch_id' => $currentSchool->id,
                'authorable_id' => $authenticatedUser['userId'],
                'authorable_type' => $authenticatedUser['userType'],
                'announcement_id' => $announcement->id,
            ]);

            if ($status === 'scheduled') {
                SendAdminScheduledAnnouncementNotiJob::dispatch($announcement->id, $authenticatedUser, $currentSchool->id);

                if ($publishedAt->greaterThan(now()->addMinutes(10))) {
                    SendAdminAnnouncementScheduleReminderNotiJob::dispatch($announcement->id, $authenticatedUser, $currentSchool->id)
                        ->delay($publishedAt->copy()->subMinutes(5));
                }
            }

            return $announcement;
        });
    }
}
