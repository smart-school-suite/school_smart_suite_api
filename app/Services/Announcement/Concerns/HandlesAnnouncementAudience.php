<?php

namespace App\Services\Announcement\Concerns;

use App\Exceptions\AppException;
use App\Models\Announcement\AnnouncementRecipient;
use App\Services\Audience\AudienceResolverService;
use App\Services\Audience\ResolvedAudienceService;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * The audience of an announcement, the same whether it is published when it is
 * created or later from a draft: who it is for (kept as JSON so a draft can be
 * edited again) and the recipients it is delivered to.
 */
trait HandlesAnnouncementAudience
{
    /** The people the request's audience reaches; fails when some are unknown or nobody is. */
    protected function resolveRecipients(AudienceResolverService $resolver, object $currentSchool, array $data): ResolvedAudienceService
    {
        $audience = $resolver->resolve($currentSchool, $data);

        if ($audience->hasMissing()) {
            throw new AppException(
                "Some Recipients Not Found",
                404,
                "Some Recipients Not Found",
                "One or more selected recipients were not found for this school branch: "
                    . collect($audience->missing())->map(fn($ids, $type) => count($ids) . " " . $type)->implode(', ')
                    . ".",
                null
            );
        }

        if ($audience->isEmpty()) {
            throw new AppException(
                "No Recipients Found",
                400,
                "No Recipients Found",
                "No valid recipients were found for the selected audience configuration. Please check your selections.",
                null
            );
        }

        return $audience;
    }

    /** The audience as chosen in the app, stored on the announcement. */
    protected function audienceJson(array $data): string
    {
        if (filter_var($data['school_wide'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return json_encode(['school_wide' => true]);
        }

        return json_encode([
            'admin_audience' => $data['admin_audience'] ?? [],
            'student_audience' => $data['student_audience'] ?? [],
            'teacher_audience' => $data['teacher_audience'] ?? [],
        ]);
    }

    /** Replaces the announcement's recipients with the resolved audience. */
    protected function storeRecipients(object $currentSchool, string $announcementId, ResolvedAudienceService $audience): void
    {
        AnnouncementRecipient::where('announcement_id', $announcementId)->delete();
        $now = Carbon::now();

        $audience->recipients()->chunk(1000)->each(function ($chunk) use ($currentSchool, $announcementId, $now) {
            AnnouncementRecipient::insert(
                $chunk->map(fn($recipient) => [
                    "id" => Str::uuid()->toString(),
                    "announcement_id" => $announcementId,
                    "school_branch_id" => $currentSchool->id,
                    "recipient_id" => $recipient['id'],
                    "recipient_type" => $recipient['type'],
                    "seen_at" => null,
                    "created_at" => $now,
                    "updated_at" => $now,
                ])->values()->all()
            );
        });
    }
}
