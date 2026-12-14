<?php

namespace App\Services\Push;

/**
 * What one push says. Built from the database notification so the push,
 * the in-app list and Ably all show the same thing.
 */
final class PushMessage
{
    /** @param array<string, string> $data FCM data: string values only. */
    public function __construct(
        public readonly string $notificationId,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data,
        public readonly string $category,
    ) {}

    public function toArray(): array
    {
        return [
            'notification_id' => $this->notificationId,
            'title' => $this->title,
            'body' => $this->body,
            'data' => $this->data,
            'category' => $this->category,
        ];
    }

    public static function fromArray(array $message): self
    {
        return new self(
            (string) $message['notification_id'],
            (string) $message['title'],
            (string) $message['body'],
            array_map('strval', $message['data'] ?? []),
            (string) ($message['category'] ?? 'general'),
        );
    }
}
