<?php

namespace App\Console\Commands\Notification;

use App\Services\Push\PushDispatcher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * The outbox for push: the in-app notification row is written first, then
 * the push job is queued. If queuing failed (worker crash, database blip),
 * the row exists with no push_deliveries rows. This finds such rows from
 * the last two hours whose recipient has a device and queues their push.
 * SendPushNotification is idempotent, so a row picked up twice is pushed
 * once.
 */
class SweepPendingPushNotifications extends Command
{
    protected $signature = 'notifications:push-sweep';

    protected $description = 'Queue pushes for recent in-app notifications that never got one';

    public function handle(PushDispatcher $dispatcher): int
    {
        if (! config('push.enabled')) {
            $this->info('Push is disabled (FCM_ENABLED=false).');
            return self::SUCCESS;
        }

        $sweep = config('push.sweep');
        $rows = DB::table('notifications as n')
            ->select('n.id', 'n.type', 'n.notifiable_type', 'n.notifiable_id', 'n.data')
            ->whereBetween('n.created_at', [now()->subMinutes($sweep['newer_than_minutes']), now()->subMinutes($sweep['older_than_minutes'])])
            ->whereExists(fn ($q) => $q->from('user_devices as d')
                ->whereColumn('d.devicesable_type', 'n.notifiable_type')
                ->whereColumn('d.devicesable_id', 'n.notifiable_id'))
            ->whereNotExists(fn ($q) => $q->from('push_deliveries as p')->whereColumn('p.notification_id', 'n.id'))
            ->orderBy('n.created_at')
            ->limit($sweep['limit'])
            ->get();

        $queued = 0;
        $users = [];
        foreach ($rows as $row) {
            $key = $row->notifiable_type . ':' . $row->notifiable_id;
            if (! array_key_exists($key, $users)) {
                $class = Relation::getMorphedModel($row->notifiable_type) ?? $row->notifiable_type;
                $users[$key] = class_exists($class) ? $class::query()->find($row->notifiable_id) : null;
            }
            if ($users[$key] === null) {
                continue;
            }

            $data = json_decode((string) $row->data, true);
            if (is_array($data) && $dispatcher->dispatch($users[$key], $row->id, $data, $row->type)) {
                $queued++;
            }
        }

        $this->info("Queued {$queued} missed push notification(s).");
        return self::SUCCESS;
    }
}
