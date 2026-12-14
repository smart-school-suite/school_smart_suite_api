<?php

namespace App\Services\Push;

use App\Models\NotificationPreference;
use App\Models\SchoolBranchSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Who wants pushes for what. Only push can be switched off: the in-app list
 * and Ably always receive every notification.
 *
 * Order, first that applies:
 *   1. the user turned push off altogether        → off
 *   2. the user chose for this category          → that choice
 *   3. the user turned push on altogether         → on
 *   4. the branch setting notification.push_enabled (default on)
 */
class NotificationPreferenceService
{
    public const CHANNEL_PUSH = 'push';
    public const BRANCH_SETTING = 'notification.push_enabled';

    public function __construct(private readonly NotificationCategories $categories) {}

    public function allowsPush(Model $user, string $category): bool
    {
        $rows = $this->rows($user)->pluck('enabled', 'category');

        if ($rows->has(NotificationPreference::ALL) && ! $rows[NotificationPreference::ALL]) {
            return false;
        }
        if ($rows->has($category)) {
            return (bool) $rows[$category];
        }
        if ($rows->has(NotificationPreference::ALL)) {
            return true;
        }

        return $this->branchDefault($user->school_branch_id ?? null);
    }

    /** What the settings screen shows. */
    public function summary(Model $user): array
    {
        $rows = $this->rows($user)->pluck('enabled', 'category');
        $branchDefault = $this->branchDefault($user->school_branch_id ?? null);
        $pushEnabled = $rows->has(NotificationPreference::ALL)
            ? (bool) $rows[NotificationPreference::ALL]
            : $branchDefault;

        return [
            'push_enabled' => $pushEnabled,
            'branch_default' => $branchDefault,
            'categories' => array_map(fn ($category) => [
                'category' => $category,
                'enabled' => $rows->has($category) ? (bool) $rows[$category] : true,
            ], $this->categories->all()),
        ];
    }

    /** @param array{push_enabled?: bool, categories?: array<string, bool>} $changes */
    public function update(Model $user, array $changes): array
    {
        DB::transaction(function () use ($user, $changes) {
            if (array_key_exists('push_enabled', $changes)) {
                $this->set($user, NotificationPreference::ALL, (bool) $changes['push_enabled']);
            }
            foreach ($changes['categories'] ?? [] as $category => $enabled) {
                $this->set($user, (string) $category, (bool) $enabled);
            }
        });

        return $this->summary($user);
    }

    private function set(Model $user, string $category, bool $enabled): void
    {
        NotificationPreference::updateOrCreate(
            [
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => (string) $user->getKey(),
                'channel' => self::CHANNEL_PUSH,
                'category' => $category,
            ],
            ['enabled' => $enabled, 'school_branch_id' => $user->school_branch_id ?? null]
        );
    }

    private function rows(Model $user)
    {
        return NotificationPreference::where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', (string) $user->getKey())
            ->where('channel', self::CHANNEL_PUSH)
            ->get(['category', 'enabled']);
    }

    private function branchDefault(?string $branchId): bool
    {
        if (! $branchId) {
            return true;
        }

        $value = SchoolBranchSetting::where('school_branch_id', $branchId)
            ->whereHas('settingDefination', fn ($q) => $q->where('key', self::BRANCH_SETTING))
            ->value('value');

        return $value === null ? true : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
