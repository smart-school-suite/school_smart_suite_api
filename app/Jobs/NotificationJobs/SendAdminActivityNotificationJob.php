<?php

namespace App\Jobs\NotificationJobs;

use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Models\Schooladmin;
use App\Notifications\AdminActivity\AdminActivity;
use App\Notifications\AdminActivity\AdminActivityNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Sends an admin activity notification to the admins of a school branch who
 * look after that area: super admins, admins holding the activity's
 * permission, and always the admin who did it.
 */
class SendAdminActivityNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;
    public $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $schoolBranchId,
        public readonly AdminActivity $activity,
        public readonly ?string $actorId = null,
        public readonly ?string $actorName = null,
    ) {}

    public function handle(): void
    {
        $recipients = $this->recipients();

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send(
            $recipients,
            new AdminActivityNotification($this->activity, $this->actorId, $this->actorName)
        );
    }

    public function recipients(): Collection
    {
        $permission = $this->activity->permission;

        return Schooladmin::query()
            ->where('school_branch_id', $this->schoolBranchId)
            ->with(['roles', 'permissions'])
            ->get()
            ->filter(function (Schooladmin $admin) use ($permission) {
                if ($this->actorId !== null && (string) $admin->getKey() === (string) $this->actorId) {
                    return true;
                }
                if (isset($admin->status) && $admin->status === 'inactive') {
                    return false;
                }
                if ($admin->hasRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN)) {
                    return true;
                }

                return $permission !== null && $admin->checkPermissionTo($permission);
            })
            ->values();
    }
}
