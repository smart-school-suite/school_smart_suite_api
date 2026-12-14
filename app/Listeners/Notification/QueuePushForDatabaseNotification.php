<?php

namespace App\Listeners\Notification;

use App\Notifications\Channels\FcmChannel;
use App\Services\Push\PushDispatcher;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every notification stored for the in-app list may also become a push:
 * once the database row exists, queue the push for it (if its category is
 * pushable, the user has a device and wants it). The push carries the row's
 * id, the same id Ably broadcasts, so the apps show it once.
 *
 * Runs synchronously and only queues a job. If even that fails the
 * notification is not lost: notifications:push-sweep finds rows that never
 * got a push and queues them again.
 */
class QueuePushForDatabaseNotification
{
    public function __construct(private readonly PushDispatcher $dispatcher) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->response instanceof DatabaseNotification) {
            return;
        }

        try {
            // Notifications that list "fcm" are pushed by FcmChannel.
            $channels = (array) $event->notification->via($event->notifiable);
            if (in_array('fcm', $channels, true) || in_array(FcmChannel::class, $channels, true)) {
                return;
            }

            $this->dispatcher->dispatch(
                $event->notifiable,
                (string) $event->response->id,
                (array) $event->response->data,
                $event->notification::class,
            );
        } catch (Throwable $e) {
            // The in-app notification is saved; a push problem must not
            // fail (and so repeat) the notification job.
            Log::warning('Could not queue a push notification.', [
                'notification_id' => $event->response->id,
                'error' => class_basename($e) . ': ' . $e->getMessage(),
            ]);
        }
    }
}
