<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Live\LiveProjector;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Illuminate\Support\Str;

/**
 * One Redis Stream per dataset. Appending also updates the live read model;
 * claiming, finishing and retrying are atomic scripts (Buffer/lua).
 */
class RedisEventBuffer implements EventBuffer
{
    public function __construct(
        private readonly AnalyticsRedis $redis,
        private readonly LiveProjector $projector,
        private readonly LiveKeys $liveKeys,
    ) {}

    public function append(array $events): array
    {
        if ($events === []) {
            return [];
        }

        $keys = [$this->key('health') => 1, $this->liveKeys->epoch() => 2];
        $index = static function (string $key) use (&$keys): int {
            return $keys[$key] ??= count($keys) + 1;
        };

        $max = (int) config('analytics.buffer.max_length');
        $payload = [];
        foreach ($events as $event) {
            /** @var AnalyticsEvent $event */
            $dataset = $event->dataset();
            $operations = [];
            foreach ($this->projector->operations($event) as $operation) {
                $operation[1] = $index($operation[1]);
                $operations[] = $operation;
            }
            $payload[] = [
                's' => $index($this->stream($dataset)),
                'n' => $max,
                'w' => (int) ($max * config('analytics.buffer.shed_at')),
                'x' => (int) $dataset->sheddable(),
                'c' => (int) $event->critical,
                'd' => $event->redeliverable ? $index($this->key('seen', $event->eventId)) : 0,
                't' => max(1, (int) config('analytics.dedupe_ttl')),
                'f' => $dataset->value,
                'p' => self::encode($event),
                'o' => $operations,
            ];
        }

        $statuses = $this->redis->script('append', array_keys($keys), [json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), time(), (int) config('analytics.live.enabled')]);

        return array_combine(array_keys($events), array_map(static fn ($status) => AppendStatus::from((int) $status), $statuses));
    }

    public function claim(Dataset $dataset, bool $force = false): ?Batch
    {
        $claimed = $this->redis->script('claim', [
            $this->stream($dataset), $this->key('leases', $dataset->value), $this->key('batches', $dataset->value), $this->key('state', $dataset->value),
        ], [
            (string) Str::uuid7(),
            $dataset->batchSize(),
            (int) (config('analytics.buffer.flush_interval') * 1000),
            (int) config('analytics.retry.lease_seconds') * 1000,
            (int) $force,
        ]);
        if (! $claimed) {
            return null;
        }

        $records = [];
        foreach ($claimed[2] as [$id, $fields]) {
            $records[$id] = $fields[1];
        }

        return new Batch($claimed[0], $dataset, (int) $claimed[1], $records);
    }

    public function settle(Batch $batch, array $deadIds = [], string $reason = ''): bool
    {
        $name = $batch->dataset->value;

        return (bool) $this->redis->script('settle', [
            $this->stream($batch->dataset), $this->key('leases', $name), $this->key('batches', $name), $this->key('state', $name),
            $this->dead($batch->dataset), $this->key('health'),
        ], [
            $batch->id, $name, mb_substr($reason, 0, 300), (int) config('analytics.buffer.dead_letter_max_length'), count($deadIds),
            ...$deadIds, ...array_diff(array_keys($batch->records), $deadIds),
        ]);
    }

    public function release(Batch $batch, float $delaySeconds, bool $refund, string $error): bool
    {
        $name = $batch->dataset->value;

        return (bool) $this->redis->script('release', [$this->key('leases', $name), $this->key('batches', $name)], [
            $batch->id, (int) ($delaySeconds * 1000), (int) $refund, mb_substr($error, 0, 300),
        ]);
    }

    public function stats(Dataset $dataset): array
    {
        $name = $dataset->value;
        $connection = $this->redis->connection();
        $health = $connection->command('hGetAll', [$this->key('health')]) ?: [];
        $batches = $connection->command('hVals', [$this->key('batches', $name)]) ?: [];
        $errors = array_filter(array_map(static fn ($batch) => json_decode($batch, true)['error'] ?? null, $batches));

        $stats = [
            'length' => (int) $connection->command('xLen', [$this->stream($dataset)]),
            'inflight' => (int) $connection->command('hGet', [$this->key('state', $name), 'inflight']),
            'batches' => count($batches),
            'dead' => (int) $connection->command('xLen', [$this->dead($dataset)]),
            'oldest_at' => $this->oldestIn($this->stream($dataset)),
            'last_error' => $errors === [] ? null : (string) end($errors),
        ];
        foreach (['accepted', 'stored', 'duplicates', 'shed', 'refused', 'dead'] as $counter) {
            $stats["{$counter}_total"] = (int) ($health["{$counter}:{$name}"] ?? 0);
        }
        $stats['last_stored_at'] = isset($health["last_stored_at:{$name}"]) ? (int) $health["last_stored_at:{$name}"] : null;

        return $stats;
    }

    public function oldestPendingAt(): ?float
    {
        $oldest = array_filter(array_map(fn (Dataset $dataset) => $this->oldestIn($this->stream($dataset)), Dataset::cases()));

        return $oldest === [] ? null : min($oldest);
    }

    public function replayDeadLetters(Dataset $dataset, int $limit): int
    {
        $connection = $this->redis->connection();
        $entries = $connection->command('xRange', [$this->dead($dataset), '-', '+', $limit]) ?: [];
        foreach ($entries as $id => $fields) {
            // Already counted live when first appended: only the record goes back.
            // Added before it is deleted, so a crash can repeat one but not lose it.
            $connection->command('xAdd', [$this->stream($dataset), '*', ['e' => $fields['e']]]);
            $connection->command('xDel', [$this->dead($dataset), [$id]]);
        }

        return count($entries);
    }

    public function deadLetters(Dataset $dataset, int $limit): array
    {
        $entries = $this->redis->connection()->command('xRange', [$this->dead($dataset), '-', '+', $limit]) ?: [];

        return array_map(static fn ($id, $fields) => [
            'id' => (string) $id, 'reason' => (string) $fields['reason'], 'batch' => (string) $fields['batch'], 'event' => (string) $fields['e'],
        ], array_keys($entries), $entries);
    }

    public function purgeDeadLetters(Dataset $dataset): int
    {
        $connection = $this->redis->connection();
        $length = (int) $connection->command('xLen', [$this->dead($dataset)]);
        $connection->command('del', [$this->dead($dataset)]);

        return $length;
    }

    public static function encode(AnalyticsEvent $event): string
    {
        return json_encode($event->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A stream entry id starts with the time it was added, in milliseconds. */
    private function oldestIn(string $stream): ?float
    {
        $first = $this->redis->connection()->command('xRange', [$stream, '-', '+', 1]) ?: [];

        return $first === [] ? null : (int) strstr((string) array_key_first($first), '-', true) / 1000;
    }

    private function stream(Dataset $dataset): string
    {
        return $this->key('buffer', $dataset->value);
    }

    private function dead(Dataset $dataset): string
    {
        return $this->key('dead', $dataset->value);
    }

    private function key(string ...$parts): string
    {
        return $this->redis->key(...$parts);
    }
}
