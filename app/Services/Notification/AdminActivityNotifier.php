<?php

namespace App\Services\Notification;

use App\Jobs\NotificationJobs\SendAdminActivityNotificationJob;
use App\Notifications\AdminActivity\AdminActivity;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues an in-app notification about something an admin just did.
 *
 *   AdminActivityNotifier::notify(DepartmentActivity::deleted($department), $currentSchool, $authAdmin);
 *
 * It is sent once the surrounding database transaction commits, so a rolled
 * back action never produces a notification. A failure here is logged and
 * never breaks the action itself.
 */
class AdminActivityNotifier
{
    public static function notify(AdminActivity $activity, ?object $currentSchool, ?object $actor = null): void
    {
        try {
            $schoolBranchId = $currentSchool?->id ?? $actor?->school_branch_id ?? null;
            if (!$schoolBranchId) {
                return;
            }

            SendAdminActivityNotificationJob::dispatch(
                (string) $schoolBranchId,
                $activity,
                $actor?->id !== null ? (string) $actor->id : null,
                self::actorName($actor),
            )->afterCommit();
        } catch (Throwable $e) {
            Log::warning('Could not queue admin activity notification', [
                'type' => $activity->type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private static function actorName(?object $actor): ?string
    {
        if (!$actor) {
            return null;
        }
        $name = trim((string) ($actor->name ?? ''));
        if ($name === '') {
            $name = trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? ''));
        }

        return $name !== '' ? $name : null;
    }
}
