<?php

namespace Tests\Feature\Notification\Push;

/** Also lists "fcm", like the fee notifications. */
class ExplicitFcmNotification extends TypedNotification
{
    public function via($notifiable): array
    {
        return ['database', 'broadcast', 'fcm'];
    }
}
