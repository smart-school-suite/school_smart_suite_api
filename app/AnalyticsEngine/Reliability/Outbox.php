<?php

namespace App\AnalyticsEngine\Reliability;

use App\AnalyticsEngine\Buffer\AppendStatus;
use App\AnalyticsEngine\Buffer\EventIngestor;
use App\AnalyticsEngine\Buffer\RedisEventBuffer;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Storage\RowMapper;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Events that must not be lost, kept in the application's own database
 * (analytics_outbox) until ClickHouse is seen to have them.
 *
 *   written    inside the business transaction: both commit or neither does
 *   relayed    the worker appends the event to the buffer, under its own id
 *   confirmed  the worker finds the id in ClickHouse and deletes the row
 *
 * An event that does not show up in ClickHouse is appended again. While Redis
 * still has it, that does nothing (its id is remembered); if Redis lost it,
 * this brings it back. So Redis may lose everything without losing these.
 */
class Outbox
{
    private const TABLE = 'analytics_outbox';
    private const MAX_DELAY = 3600;

    /** @param string $sizeFile where this server remembers the number of rows for a moment */
    public function __construct(
        private readonly string $sizeFile,
        private readonly EventBuffer $buffer,
        private readonly AnalyticsStore $store,
        private readonly RowMapper $mapper,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('analytics.outbox.enabled') && config('analytics.driver') !== 'null';
    }

    /**
     * Writes events on the default connection, so in the transaction that runs there.
     *
     * @param AnalyticsEvent[] $events
     * @throws Throwable
     */
    public function write(array $events): void
    {
        $now = Carbon::now()->getTimestamp();
        foreach (array_chunk($events, 200) as $chunk) {
            $this->table()->insertOrIgnore(array_map(static fn (AnalyticsEvent $event) => [
                'event_id' => $event->eventId,
                'dataset' => $event->dataset()->value,
                'payload' => RedisEventBuffer::encode($event),
                'attempts' => 0,
                'available_at' => $now,
                'created_at' => $now,
            ], $chunk));
        }
    }

    /**
     * For ordinary events the buffer could not take. Bounded: an outage must not fill the database.
     *
     * @param AnalyticsEvent[] $events
     */
    public function rescue(array $events): bool
    {
        if (! $this->enabled() || ! config('analytics.outbox.rescue')) {
            return false;
        }
        try {
            if ($this->size() >= (int) config('analytics.outbox.rescue_max_rows')) {
                return false;
            }
            $this->write($events);

            return true;
        } catch (Throwable $e) {
            Log::warning('Analytics events could not be kept in the outbox.', ['events' => count($events), 'error' => class_basename($e)]);

            return false;
        }
    }

    /** One round of relaying and confirming. @return array{relayed: int, confirmed: int, recovered: int} */
    public function relay(EventIngestor $ingestor): array
    {
        $done = ['relayed' => 0, 'confirmed' => 0, 'recovered' => 0];
        $now = Carbon::now()->getTimestamp();
        $rows = $this->table()->where('available_at', '<=', $now)->orderBy('available_at')->limit((int) config('analytics.outbox.batch'))->get();

        $new = $rows->whereNull('published_at');
        if ($new->isNotEmpty()) {
            foreach ($this->append($new->all(), $ingestor) as $id => $status) {
                $done['relayed'] += (int) ($status !== AppendStatus::Refused);
            }
        }
        foreach ($rows->whereNotNull('published_at')->groupBy('dataset') as $dataset => $group) {
            $result = $this->confirm(Dataset::from($dataset), $group->keyBy('event_id')->all(), $ingestor);
            $done['confirmed'] += $result[0];
            $done['recovered'] += $result[1];
        }

        return $done;
    }

    /** @return array{rows: int, unpublished: int, oldest_at: ?int} */
    public function stats(): array
    {
        return [
            'rows' => $this->table()->count(),
            'unpublished' => $this->table()->whereNull('published_at')->count(),
            'oldest_at' => ($oldest = $this->table()->min('created_at')) === null ? null : (int) $oldest,
        ];
    }

    /** @param array<string, object> $rows by event id @return array{int, int} confirmed, recovered */
    private function confirm(Dataset $dataset, array $rows, EventIngestor $ingestor): array
    {
        $wanted = [];
        foreach ($rows as $id => $row) {
            try {
                $wanted[$id] = $this->mapper->row($dataset, $row->payload);
            } catch (Throwable) {
                // append() below reports it.
            }
        }
        try {
            $found = $this->store->existing($dataset, $wanted);
        } catch (StoreUnavailable|StoreRejected) {
            $this->postpone(array_keys($rows), (int) config('analytics.outbox.confirm_after'));

            return [0, 0];
        }
        if ($found !== []) {
            $this->table()->whereIn('event_id', $found)->delete();
        }
        $missing = array_diff_key($rows, array_flip($found));
        $recovered = 0;
        if ($missing !== []) {
            $stats = $this->buffer->stats($dataset);
            $statuses = $this->append($missing, $ingestor);
            $gone = array_filter($missing, static fn ($row) => ($statuses[$row->event_id] ?? null) === AppendStatus::Duplicate);
            $recovered = count(array_keys($statuses, AppendStatus::Stored, true));
            // Its id is remembered, yet the buffer is empty: the event itself is gone.
            if ($gone !== [] && $stats['length'] === 0 && $stats['dead'] === 0) {
                foreach ($gone as $row) {
                    $this->buffer->forget($row->event_id);
                }
                $recovered += count(array_keys($this->append($gone, $ingestor), AppendStatus::Stored, true));
            }
            if ($recovered > 0) {
                Log::warning('Analytics events missing from Redis and ClickHouse were sent again from the outbox.', ['dataset' => $dataset->value, 'events' => $recovered]);
            }
        }

        return [count($found), $recovered];
    }

    /** @param object[] $rows @return array<string, AppendStatus> by event id */
    private function append(array $rows, EventIngestor $ingestor): array
    {
        $events = $attempts = [];
        foreach ($rows as $row) {
            try {
                $events[$row->event_id] = AnalyticsEvent::fromArray(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), critical: true, redeliverable: true);
                $attempts[$row->event_id] = (int) $row->attempts;
            } catch (Throwable $e) {
                Log::error('An analytics outbox row is not a valid event and stays there.', ['event_id' => $row->event_id, 'error' => class_basename($e)]);
                $this->postpone([$row->event_id], 86400);
            }
        }
        $statuses = $events === [] ? [] : $ingestor->ingest($events);

        $now = Carbon::now()->getTimestamp();
        $groups = [];
        foreach ($statuses as $id => $status) {
            // The first look comes soon, the later ones ever less often.
            $delay = min(self::MAX_DELAY, (int) config('analytics.outbox.confirm_after') * 2 ** min(10, $attempts[$id]));
            $groups[$status === AppendStatus::Refused ? 'refused' : 'sent'][$delay][] = $id;
        }
        foreach ($groups as $kind => $delays) {
            foreach ($delays as $delay => $ids) {
                $this->table()->whereIn('event_id', $ids)->update(['attempts' => DB::raw('attempts + 1'), 'available_at' => $now + $delay] + ($kind === 'sent' ? ['published_at' => $now] : []));
            }
        }

        return $statuses;
    }

    private function postpone(array $ids, int $seconds): void
    {
        $this->table()->whereIn('event_id', $ids)->update(['available_at' => Carbon::now()->getTimestamp() + $seconds]);
    }

    private function size(): int
    {
        clearstatcache(true, $this->sizeFile);
        $at = @filemtime($this->sizeFile);
        if ($at !== false && time() - $at < 30) {
            return (int) file_get_contents($this->sizeFile);
        }
        $size = $this->table()->count();
        @file_put_contents($this->sizeFile, (string) $size, LOCK_EX);

        return $size;
    }

    private function table(): Builder
    {
        return DB::table(self::TABLE);
    }
}
