<?php

namespace App\AnalyticsEngine\Recorders;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Context\AnalyticsContext;
use App\AnalyticsEngine\Enums\EventCategory;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Follows notifications through their channels.
 *
 *   created            the in-app notification was stored
 *   queued             a channel's delivery was queued
 *   dispatched         handed to a channel, or a push sent to one device
 *   provider_accepted  the provider (mail server, Ably, FCM) took it
 *   provider_failed    the provider refused it or could not be reached
 *   invalid_token      FCM says the device token is dead
 *   delivered          confirmed on the device. No provider in use reports this,
 *                      so nothing records it: acceptance is not delivery.
 *
 * Push results come from RecordingPushGateway: the "fcm" channel only queues.
 */
class NotificationRecorder
{
    public function __construct(private readonly AnalyticsManager $analytics) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(NotificationSending::class, function (NotificationSending $event) {
            if (! $this->isPush($event->channel) && $event->channel !== 'database') {
                $this->fromEvent('notification.dispatched', $event);
            }
        });
        $events->listen(NotificationSent::class, function (NotificationSent $event) {
            if (! $this->isPush($event->channel)) {
                $this->fromEvent($event->channel === 'database' ? 'notification.created' : 'notification.provider_accepted', $event);
            }
        });
        $events->listen(NotificationFailed::class, fn (NotificationFailed $event) => $this->fromEvent('notification.provider_failed', $event));
    }

    public function record(string $name, string $channel, string $notification, ?string $id, array $properties = [], array $context = []): void
    {
        $this->analytics->record($name, [
            'channel' => class_exists($channel) ? class_basename($channel) : $channel,
            'notification' => $notification,
            'notification_id' => (string) $id,
        ] + $properties, $context, EventCategory::Notification);
    }

    private function fromEvent(string $name, NotificationSending|NotificationSent|NotificationFailed $event): void
    {
        // The recipient, not whoever triggered the notification.
        $context = is_object($event->notifiable) && ! $event->notifiable instanceof AnonymousNotifiable && method_exists($event->notifiable, 'getKey')
            ? AnalyticsContext::forUser($event->notifiable)
            : [];
        $this->record($name, $event->channel, $event->notification::class, $event->notification->id ?? null, context: $context);
    }

    private function isPush(string $channel): bool
    {
        return in_array($channel, ['fcm', FcmChannel::class], true);
    }
}
