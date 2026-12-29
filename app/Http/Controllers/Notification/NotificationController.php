<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\UpdateNotificationPreferencesRequest;
use App\Notifications\TestNotification;
use App\Services\ApiResponseService;
use App\Services\Notification\NotificationService;
use App\Services\Push\NotificationPreferenceService;
use Illuminate\Http\Request;

/**
 * The signed-in user's notifications (students, teachers and school admins
 * share these routes; see routes/Notification/Shared.php). Every query is
 * scoped to that user's own notifications.
 */
class NotificationController extends Controller
{
    public function __construct(
        protected NotificationService $notificationService,
        protected NotificationPreferenceService $preferences,
    ) {}

    /** All notifications, split into unread and read (the shape the apps already read). */
    public function getNotifications(Request $request)
    {
        $getNotifications = $this->notificationService->getNotifications($this->authenticatedUser());
        return ApiResponseService::success("Notifications Fetched Successfully", $getNotifications, null, 200);
    }

    /** Newest first, paginated. ?status=unread|read, ?per_page=1..100. */
    public function feed(Request $request)
    {
        $validated = $request->validate([
            'status' => 'sometimes|in:all,unread,read',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $page = $this->notificationService->feed($this->authenticatedUser(), $validated['status'] ?? 'all', (int) ($validated['per_page'] ?? 20));
        return ApiResponseService::success("Notifications Fetched Successfully", $page, null, 200);
    }

    public function unreadCount()
    {
        $count = $this->notificationService->unreadCount($this->authenticatedUser());
        return ApiResponseService::success("Unread Count Fetched Successfully", ['unread' => $count], null, 200);
    }

    public function readAllNofications(Request $request)
    {
        $updated = $this->notificationService->markAllAsRead($this->authenticatedUser());
        return ApiResponseService::success("All Notifications Marked As Read Successfully", ['updated' => $updated], null, 200);
    }

    /** POST notifications/mark-read { ids: [...] }: the notifications the user has seen. */
    public function markManyAsRead(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'required|string|max:64',
        ]);
        $result = $this->notificationService->markManyAsRead($this->authenticatedUser(), $validated['ids']);
        return ApiResponseService::success("Notifications Marked As Read Successfully", $result, null, 200);
    }

    public function markNotificationAsRead(Request $request, $notificationId)
    {
        $notification = $this->notificationService->markAsRead($this->authenticatedUser(), $notificationId);
        return ApiResponseService::success("Notification Marked As Read Successfully", $notification, null, 200);
    }

    public function deleteNotification(Request $request, $notificationId)
    {
        $deleted = $this->notificationService->deleteNotification($this->authenticatedUser(), $notificationId);
        return ApiResponseService::success("Notification Deleted Successfully", $deleted, null, 200);
    }

    public function deleteAllNotifications(Request $request)
    {
        $deleted = $this->notificationService->deleteAllNotifications($this->authenticatedUser());
        return ApiResponseService::success("All Notifications Deleted Successfully", $deleted, null, 200);
    }

    public function preferences()
    {
        return ApiResponseService::success("Notification Preferences Fetched Successfully", $this->preferences->summary($this->authenticatedUser()), null, 200);
    }

    public function updatePreferences(UpdateNotificationPreferencesRequest $request)
    {
        $summary = $this->preferences->update($this->authenticatedUser(), $request->validated());
        return ApiResponseService::success("Notification Preferences Updated Successfully", $summary, null, 200);
    }

    /**
     * Sends a test notification to the signed-in user over every channel
     * (in-app, Ably, and push to their registered devices). Only to
     * yourself; rate limited.
     */
    public function testNotification()
    {
        $user = $this->authenticatedUser();
        $user->notify(new TestNotification(
            'Test notification',
            'Notifications are working on this device.',
            'test',
            null
        ));
        return ApiResponseService::success("Test Notification Queued", null, null, 202);
    }

    /** The signed-in user, or a 401 when nobody is signed in. */
    protected function authenticatedUser()
    {
        $user = $this->resolveUser();
        abort_if($user === null, 401, 'Unauthenticated.');
        return $user;
    }

    protected function resolveUser()
    {
        foreach (['student', 'teacher', 'schooladmin'] as $guard) {
            $user = request()->user($guard);
            if ($user !== null) {
                return $user;
            }
        }
        return null;
    }
}
