<?php

namespace App\Services\Push;

use App\Jobs\Push\SendPushNotification;
use App\Models\UserDevices;
use Illuminate\Database\Eloquent\Model;

/**
 * Decides whether a notification becomes a push and queues it. Cheap: no
 * network call happens here, so it is safe inside an HTTP request or a
 * notification job.
 */
class PushDispatcher
{
    public function __construct(private readonly PushMessageFactory $messages) {}

    /**
     * @param bool $explicit The notification lists the "fcm" channel itself,
     *                       so it is pushed whatever its category.
     */
    public function dispatch(object $notifiable, string $notificationId, array $data, ?string $class = null, bool $explicit = false): bool
    {
        if (! config('push.enabled') || ! $notifiable instanceof Model) {
            return false;
        }

        $message = $this->messages->make($notificationId, $data, $class);
        if ($message === null) {
            return false;
        }
        if (! $explicit && ! app(NotificationCategories::class)->isPushable($message->category)) {
            return false;
        }

        $type = $notifiable->getMorphClass();
        $id = (string) $notifiable->getKey();
        if (! UserDevices::where('devicesable_type', $type)->where('devicesable_id', $id)->exists()) {
            return false;
        }

        SendPushNotification::dispatch($type, $id, $message->toArray())->afterCommit();
        return true;
    }
}
