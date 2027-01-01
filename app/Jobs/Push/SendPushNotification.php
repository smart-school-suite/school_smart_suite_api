<?php

namespace App\Jobs\Push;

use App\Models\Teacher;
use App\Support\Teacher\TeacherBranchContext;
use App\Models\PushDelivery;
use App\Models\UserDevices;
use App\Services\Push\NotificationPreferenceService;
use App\Services\Push\PushGateway;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Pushes one notification to every device of its recipient.
 *
 * Safe to run more than once for the same notification (a retry, the
 * sweeper, a notification that also lists the "fcm" channel): each
 * (notification, device) pair has one push_deliveries row, and a device
 * is sent to only by the job that claims its row. A device whose push went
 * out is never sent to again.
 *
 * A temporary FCM failure fails the job, which retries with backoff and
 * sends only to the devices still outstanding.
 */
class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** A claim older than this is from a worker that died mid-send. */
    private const STALE_CLAIM_SECONDS = 300;

    /** Failures caused by our side (credentials, permissions), not by the device. */
    private const NOT_THE_DEVICE = ['CONFIGURATION', 'AUTHENTICATION_ERROR', 'THIRD_PARTY_AUTH_ERROR', 'PERMISSION_DENIED', 'UNAUTHENTICATED'];

    /** Failures worth an error in the log: they stop every push, not one device's. */
    private const OUR_CONFIGURATION = [...self::NOT_THE_DEVICE, 'SENDER_ID_MISMATCH'];

    public int $timeout = 60;

    public function __construct(
        public readonly string $notifiableType,
        public readonly string $notifiableId,
        public readonly array $message,
    ) {
        $this->onQueue(config('push.queue'));
    }

    public function tries(): int
    {
        return max(1, (int) config('push.tries', 5));
    }

    public function backoff(): array
    {
        return config('push.backoff', [10, 30, 90, 300]);
    }

    public function handle(PushGateway $gateway, NotificationPreferenceService $preferences): void
    {
        if (! config('push.enabled')) {
            return;
        }

        $message = PushMessage::fromArray($this->message);
        $user = $this->recipient();
        if ($user === null) {
            return;
        }

        $devices = UserDevices::where('devicesable_type', $this->notifiableType)
            ->where('devicesable_id', $this->notifiableId)
            ->get();
        if ($devices->isEmpty()) {
            return;
        }

        $this->ensureRows($devices, $message, $user->school_branch_id ?? null);

        if (! $preferences->allowsPush($user, $message->category)) {
            PushDelivery::where('notification_id', $message->notificationId)
                ->whereIn('status', [PushDelivery::PENDING])
                ->update(['status' => PushDelivery::SKIPPED, 'error_code' => 'PREFERENCE', 'error_message' => 'Push is off for this category.']);
            return;
        }

        $retry = [];
        foreach ($devices as $device) {
            $delivery = $this->claim($message->notificationId, $device->id);
            if ($delivery === null) {
                continue;
            }

            $result = $gateway->send($device->device_token, (string) $device->platform, $message);
            $this->record($delivery, $device, $result);

            if ($result->status === PushResult::RETRYABLE) {
                $retry[] = $result->errorCode;
            }
            if ($result->status === PushResult::FAILED && in_array($result->errorCode, self::OUR_CONFIGURATION, true)) {
                Log::error('Push notifications are misconfigured (' . $result->errorCode . '): ' . $result->errorMessage . ' Run "php artisan push:diagnose".');
            }
        }

        if ($retry !== []) {
            throw new RuntimeException('FCM temporarily failed for ' . count($retry) . ' device(s): ' . implode(', ', array_unique($retry)));
        }
    }

    /** After the last try: what is still outstanding failed. */
    public function failed(?Throwable $exception): void
    {
        $notificationId = $this->message['notification_id'] ?? null;
        if (! $notificationId) {
            return;
        }

        PushDelivery::where('notification_id', $notificationId)
            ->whereNotIn('status', PushDelivery::FINAL)
            ->update([
                'status' => PushDelivery::FAILED,
                'error_code' => 'RETRIES_EXHAUSTED',
                'error_message' => 'Gave up after ' . $this->tries() . ' attempts.',
                'updated_at' => now(),
            ]);

        Log::warning('Push notification failed after retries.', [
            'notification_id' => $notificationId,
            'error' => $exception ? class_basename($exception) . ': ' . $exception->getMessage() : null,
        ]);
    }

    private function recipient()
    {
        $class = Relation::getMorphedModel($this->notifiableType) ?? $this->notifiableType;
        if (! class_exists($class)) {
            return null;
        }
        $user = $class::query()->find($this->notifiableId);
        if ($user instanceof Teacher) {
            // For the branch's push default, when the teacher has not chosen themselves.
            TeacherBranchContext::enter($user);
        }

        return $user;
    }

    private function ensureRows($devices, PushMessage $message, ?string $branchId): void
    {
        $now = now();
        DB::table('push_deliveries')->insertOrIgnore($devices->map(fn ($device) => [
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'notification_id' => $message->notificationId,
            'user_device_id' => $device->id,
            'notifiable_type' => $this->notifiableType,
            'notifiable_id' => $this->notifiableId,
            'school_branch_id' => $branchId,
            'category' => $message->category,
            'status' => PushDelivery::PENDING,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }

    /** This job's delivery row for the device, or null when it is done or another job is sending it. */
    private function claim(string $notificationId, string $deviceId): ?PushDelivery
    {
        $now = now();
        $claimed = PushDelivery::where('notification_id', $notificationId)
            ->where('user_device_id', $deviceId)
            ->where(function ($q) use ($now) {
                $q->where('status', PushDelivery::PENDING)
                    ->orWhere(fn ($q) => $q->where('status', PushDelivery::SENDING)
                        ->where('claimed_at', '<', $now->copy()->subSeconds(self::STALE_CLAIM_SECONDS)));
            })
            ->update([
                'status' => PushDelivery::SENDING,
                'claimed_at' => $now,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => $now,
            ]);

        return $claimed === 1
            ? PushDelivery::where('notification_id', $notificationId)->where('user_device_id', $deviceId)->first()
            : null;
    }

    private function record(PushDelivery $delivery, UserDevices $device, PushResult $result): void
    {
        $now = now();
        $update = match ($result->status) {
            PushResult::SENT => ['status' => PushDelivery::SENT, 'sent_at' => $now, 'provider_message_id' => $result->messageId, 'error_code' => null, 'error_message' => null],
            PushResult::INVALID_TOKEN => ['status' => PushDelivery::INVALID_TOKEN],
            PushResult::FAILED => ['status' => PushDelivery::FAILED],
            default => ['status' => PushDelivery::PENDING],
        };
        if ($result->status !== PushResult::SENT) {
            $update += ['error_code' => $result->errorCode, 'error_message' => mb_substr((string) $result->errorMessage, 0, 250)];
        }
        $delivery->update($update);

        match ($result->status) {
            PushResult::SENT => $device->forceFill(['last_used_at' => $now, 'failure_count' => 0])->save(),
            PushResult::INVALID_TOKEN => $device->delete(),
            PushResult::FAILED => in_array($result->errorCode, self::NOT_THE_DEVICE, true) ? null : $this->countFailure($device, $now),
            // Outages and quota say nothing about the device.
            default => null,
        };
    }

    private function countFailure(UserDevices $device, $now): void
    {
        $device->forceFill(['failure_count' => $device->failure_count + 1, 'last_failed_at' => $now])->save();
        if ($device->failure_count >= (int) config('push.max_device_failures', 10)) {
            $device->delete();
        }
    }
}
