<?php

namespace Tests\Feature\Notification\Push;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/** In-app + Ably, like most notifications in app/Notifications. */
class TypedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $type, public array $extra = []) {}

    public function via($notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray($notifiable): array
    {
        return ['title' => 'Results are out', 'body' => 'Your **CA** results are available.', 'type' => $this->type] + $this->extra;
    }

    public function toBroadcast($notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
