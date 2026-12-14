<?php

namespace App\Notifications\Channels;

use App\Services\Push\PushDispatcher;
use Illuminate\Notifications\Notification;

/**
 * The "fcm" notification channel. A notification that lists it is pushed
 * whatever its category; others are pushed by
 * QueuePushForDatabaseNotification when their category is pushable.
 *
 * The push is built from toDatabase()/toArray(), not toFcm(), so it shows
 * exactly what the in-app list shows and carries the same id.
 */
class FcmChannel
{
    public function __construct(private readonly PushDispatcher $dispatcher) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $data = method_exists($notification, 'toDatabase')
            ? $notification->toDatabase($notifiable)
            : (method_exists($notification, 'toArray') ? $notification->toArray($notifiable) : []);

        if (! is_array($data) || ! $notification->id) {
            return;
        }

        $this->dispatcher->dispatch($notifiable, (string) $notification->id, $data, $notification::class, explicit: true);
    }
}
