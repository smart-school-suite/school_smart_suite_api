<?php

namespace App\Services\Push;

use Illuminate\Support\Str;

/**
 * Builds the push from the notification's database data (the same array
 * the in-app list and the Ably broadcast use), so every channel says the
 * same thing.
 *
 * Only identifiers go into FCM data: "type", "category", "route", keys
 * ending in "_id" and the transaction reference (which opens a receipt). Amounts, names and free text stay out of the payload,
 * which the phone's OS and FCM can see; the app loads details over the
 * authenticated API.
 */
class PushMessageFactory
{
    private const MAX_TITLE = 120;
    private const MAX_BODY = 500;

    public function __construct(private readonly NotificationCategories $categories) {}

    /** Null when the notification has nothing to show. */
    public function make(string $notificationId, array $data, ?string $class = null): ?PushMessage
    {
        $title = $this->text($data['title'] ?? null);
        $body = $this->text($data['body'] ?? $data['message'] ?? null);
        if ($title === '' && $body === '') {
            return null;
        }

        $type = is_scalar($data['type'] ?? null) ? (string) $data['type'] : null;
        $category = $this->categories->for($type, $class);

        $payload = [
            'notification_id' => $notificationId,
            'type' => $type ?? Str::snake(class_basename((string) $class)),
            'category' => $category,
        ];
        foreach ($data as $key => $value) {
            if (! is_string($key) || ! (is_scalar($value)) || isset($payload[$key])) {
                continue;
            }
            if ($key === 'route' || $key === 'transaction_reference' || str_ends_with($key, '_id')) {
                $payload[$key] = mb_substr((string) $value, 0, 200);
            }
        }
        unset($payload['user_id']);

        return new PushMessage(
            $notificationId,
            Str::limit($title !== '' ? $title : 'Smart School Suite', self::MAX_TITLE),
            Str::limit($body, self::MAX_BODY),
            $payload,
            $category,
        );
    }

    /** Plain text: no HTML or markdown emphasis on a lock screen. */
    private function text(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $text = strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5));
        $text = str_replace(['**', '__'], '', $text);
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
