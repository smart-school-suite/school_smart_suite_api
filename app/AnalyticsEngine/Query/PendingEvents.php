<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Buffer\RedisEventBuffer;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Live\LiveProjector;
use App\AnalyticsEngine\Storage\RowMapper;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Throwable;

/**
 * The events still on their way to ClickHouse that belong to the part of a
 * report ClickHouse answers. Added to its numbers they make the report whole:
 * 7,000 stored and 3,000 waiting are 10,000.
 *
 * An event leaves the buffer only after it was stored, so for a moment it is in
 * both. Event ids decide: what ClickHouse already has is not added.
 */
class PendingEvents
{
    public function __construct(
        private readonly AnalyticsRedis $redis,
        private readonly AnalyticsStore $store,
        private readonly RowMapper $mapper,
        private readonly LiveProjector $projector,
    ) {}

    /**
     * Events waiting that occurred in [$from, $before).
     *
     * @return array<string, AnalyticsEvent>|null by event id; null: too many to add up
     */
    public function find(Dataset $dataset, AnalyticsScope $scope, int $from, int $before): ?array
    {
        if (config('analytics.driver') !== 'redis') {
            return [];
        }
        $connection = $this->redis->connection();
        $stream = $this->redis->key('buffer', $dataset->value);
        // Normally an event arrives within moments, so only those that arrived
        // before the end matter. Late ones are listed by hour.
        $end = $this->hasLate($dataset, $before) ? '+' : (string) (($before + RedisEventBuffer::LATE_AFTER) * 1000);
        $limit = (int) config('analytics.query.max_pending');
        $start = '-';
        $read = 0;
        $events = [];
        do {
            $entries = $connection->command('xRange', [$stream, $start, $end, 2000]) ?: [];
            foreach ($entries as $entry) {
                $event = $this->read($entry['e'] ?? '');
                if ($event === null) {
                    continue; // It will become a dead letter.
                }
                $at = $event->occurredAt->getTimestamp();
                if ($at >= $from && $at < $before && self::within($event, $scope)) {
                    $events[$event->eventId] = $event;
                }
            }
            $read += count($entries);
            if ($entries !== []) {
                $start = '(' . array_key_last($entries);
            }
            if ($read > $limit) {
                return null;
            }
        } while (count($entries) === 2000);

        return $events;
    }

    /** @param array<string, AnalyticsEvent> $events @return string[] ids of those ClickHouse has */
    public function stored(Dataset $dataset, array $events): array
    {
        if ($events === []) {
            return [];
        }
        $found = $this->store->existing($dataset, array_map(fn (AnalyticsEvent $event) => $this->mapper->row($dataset, RedisEventBuffer::encode($event)), $events));
        sort($found);

        return $found;
    }

    /** @param AnalyticsEvent[] $events @param array<string, int> $wanted measures as keys @return array<int, array<string, int>> */
    public function counters(array $events, Bucket $bucket, array $wanted): array
    {
        $series = [];
        foreach ($events as $event) {
            $start = $bucket->floor($event->occurredAt->getTimestamp());
            $series[$start] = Measures::add($series[$start] ?? [], array_intersect_key($this->projector->counters($event), $wanted));
        }

        return $series;
    }

    /** @param AnalyticsEvent[] $events @return array<string, array<string, int>> */
    public function breakdown(array $events, string $dimension, AnalyticsScope $scope): array
    {
        $members = [];
        foreach ($events as $event) {
            foreach ($this->projector->breakdowns($event) as [$name, $member, $measures, $level]) {
                if ($name === $dimension && ($level === null || $level === $scope->level)) {
                    $member = $this->projector->member($member);
                    $members[$member] = Measures::add($members[$member] ?? [], $measures);
                }
            }
        }

        return $members;
    }

    private function hasLate(Dataset $dataset, int $before): bool
    {
        foreach ($this->redis->connection()->command('hGetAll', [$this->redis->key('late')]) ?: [] as $field => $count) {
            [$name, $hour] = explode('|', (string) $field, 2);
            if ($name === $dataset->value && (int) $hour < $before && (int) $count > 0) {
                return true;
            }
        }

        return false;
    }

    private function read(string $payload): ?AnalyticsEvent
    {
        try {
            return AnalyticsEvent::fromArray(json_decode($payload, true, flags: JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return null;
        }
    }

    private static function within(AnalyticsEvent $event, AnalyticsScope $scope): bool
    {
        return match ($scope->level) {
            AnalyticsScope::PLATFORM => true,
            AnalyticsScope::TENANT => $event->tenantId === $scope->id,
            AnalyticsScope::BRANCH => $event->schoolBranchId === $scope->id,
        };
    }
}
