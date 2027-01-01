<?php

namespace App\Services\Notification;


class NotificationService
{
    public function getNotifications($user)
    {
        return [
            'unread' => $user->unreadNotifications,
            'read' => $user->readNotifications
        ];
    }

    public function markAsRead($user, $id)
    {
        $notification = $user->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return ['id' => $id, 'read_at' => $notification->read_at];
    }

    /**
     * Marks the given notifications read, in one UPDATE. Ids that are not
     * the user's, or already read, are left alone.
     *
     * @param  array<int, string>  $ids
     * @return array{updated: int, read_at: string}
     */
    public function markManyAsRead($user, array $ids): array
    {
        $now = now();
        $updated = $user->unreadNotifications()->whereIn('id', array_values(array_unique($ids)))->update(['read_at' => $now]);

        return ['updated' => $updated, 'read_at' => $now->toIso8601String()];
    }

    /** Newest first, paginated; $status is all, unread or read. */
    public function feed($user, string $status = 'all', int $perPage = 20)
    {
        $query = $user->notifications()->latest()->orderByDesc('id');
        if ($status === 'unread') {
            $query->whereNull('read_at');
        } elseif ($status === 'read') {
            $query->whereNotNull('read_at');
        }

        $page = $query->paginate($perPage);
        return [
            'notifications' => $page->items(),
            'unread_count' => $this->unreadCount($user),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function unreadCount($user): int
    {
        return $user->unreadNotifications()->count();
    }

    /** One UPDATE, however many notifications are unread. */
    public function markAllAsRead($user): int
    {
        return $user->unreadNotifications()->update(['read_at' => now()]);
    }

    /**
     * Deletes one of the user's notifications. (notifications()->delete($id)
     * ignored the id and removed every notification the user had.)
     */
    public function deleteNotification($user, $id)
    {
        $notification = $user->notifications()->whereKey($id)->firstOrFail();
        $notification->delete();
        return ['id' => $id];
    }

    /** Deletes all of the user's notifications and returns how many went. */
    public function deleteAllNotifications($user)
    {
        return ['deleted' => $user->notifications()->delete()];
    }
}
