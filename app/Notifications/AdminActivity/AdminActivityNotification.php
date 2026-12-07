<?php

namespace App\Notifications\AdminActivity;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * In-app notification (database channel only: no push, no email) telling a
 * school admin about something an admin did in their branch.
 *
 * Stored payload, read by the app's notification bell:
 *   {
 *     type: "department_deleted",
 *     title: "Department deleted",
 *     body: "Fon Nathalie deleted the **Science** department. …",
 *     subject: { type: "department", id: "…", name: "Science" },
 *     actor: { id: "…", name: "Fon Nathalie", is_you: false },
 *   }
 */
class AdminActivityNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly AdminActivity $activity,
        public readonly ?string $actorId = null,
        public readonly ?string $actorName = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return $this->activity->type;
    }

    public function toArray(object $notifiable): array
    {
        $readerIsActor = $this->actorId !== null && (string) $notifiable->getKey() === (string) $this->actorId;

        return [
            'type' => $this->activity->type,
            'title' => $this->activity->title,
            'body' => $this->activity->messageFor($this->actorName, $readerIsActor),
            'subject' => $this->activity->subject,
            'actor' => [
                'id' => $this->actorId,
                'name' => $this->actorName,
                'is_you' => $readerIsActor,
            ],
        ];
    }
}
