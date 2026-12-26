<?php

namespace App\AnalyticsEngine\Recorders;

use App\Services\Push\PushGateway;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;

/** Wraps the bound PushGateway and records the outcome of each push. Never the token or the text. */
class RecordingPushGateway implements PushGateway
{
    public function __construct(
        private readonly PushGateway $gateway,
        private readonly NotificationRecorder $recorder,
    ) {}

    public function send(string $token, string $platform, PushMessage $message): PushResult
    {
        $this->record('notification.dispatched', $platform, $message);
        $started = hrtime(true);
        $result = $this->gateway->send($token, $platform, $message);

        $this->record(match ($result->status) {
            PushResult::SENT => 'notification.provider_accepted',
            PushResult::INVALID_TOKEN => 'notification.invalid_token',
            default => 'notification.provider_failed',
        }, $platform, $message, [
            'latency_ms' => round((hrtime(true) - $started) / 1e6, 1),
            'error_code' => (string) $result->errorCode,
            'retryable' => $result->status === PushResult::RETRYABLE,
        ]);

        return $result;
    }

    private function record(string $name, string $platform, PushMessage $message, array $properties = []): void
    {
        $this->recorder->record($name, 'fcm', $message->category, $message->notificationId, ['provider' => 'fcm', 'platform' => $platform] + $properties);
    }
}
