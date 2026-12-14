<?php

namespace App\Listeners\Notification;

use App\Models\Student;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * Students are notified in the app only: the in-app list, live over Ably and
 * as a push. Never by email, whatever a notification's via() says, so an old
 * or new notification class cannot email a student by mistake.
 *
 * Returning false cancels only the mail channel; the database (and with it
 * push) and broadcast channels of the same notification still go out.
 *
 * Account emails (sign-in codes, password resets) are not notifications: they
 * are sent with Mail::to() and are not affected.
 */
class KeepStudentNotificationsInApp
{
    public function handle(NotificationSending $event): ?bool
    {
        if ($event->channel === 'mail' && $event->notifiable instanceof Student) {
            return false;
        }

        return null;
    }
}
