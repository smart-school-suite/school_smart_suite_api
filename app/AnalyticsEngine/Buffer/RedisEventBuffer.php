<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Live\LiveProjector;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One Redis Stream per dataset. Appending also updates the live read model;
 * claiming, finishing and retrying are atomic scripts (Buffer/lua).
 */
class RedisEventBuffer implements EventBuffer
{
    /** Seconds between occurring and arriving after which an event counts as late. */
    public const LATE_AFTER = 120;

    /** How long ids are remembered of events that are sent again only when Redis did not answer. */
    private const SHORT_MEMORY = 3600;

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

        $keys = array_flip([$this->key('health'), $this->liveKeys->epoch(), $this->liveKeys->manifest(), $this->key('pressure'), $this->key('losses'), $this->liveKeys->retired(), $this->liveKeys->since(), $this->key('late')]);
        $index = static function (string $key) use (&$keys): int {
            return ($keys[$key] ??= count($keys)) + 1;
        };
        $indexed = static fn (array $operations): array => array_map(static function (array $operation) use ($index) {
            $operation[1] = $index($operation[1]);

            return $operation;
        }, $operations);

        $max = (int) config('analytics.buffer.max_length');
        $payload = $together = [];
        foreach ($events as $event) {
            /** @var AnalyticsEvent $event */
            $dataset = $event->dataset();
            // An event that may be refused or repeated brings its own counters, so
            // they follow its fate. The rest, the bulk, is counted in one go.
            $single = $event->critical || $event->redeliverable || ! $dataset->sheddable();
            $occurred = $event->occurredAt->getTimestamp();
            $hour = Bucket::Hour->floor($occurred);
            $item = [
                's' => $index($this->stream($dataset)),
                'n' => $max,
                'w' => (int) ($max * config('analytics.buffer.shed_at')),
                'x' => (int) $dataset->sheddable(),
                'c' => (int) $event->critical,
                'd' => $single ? $index($this->key('seen', $event->eventId)) : 0,
                't' => $event->critical || $event->redeliverable ? max(1, (int) config('analytics.dedupe_ttl')) : self::SHORT_MEMORY,
                'f' => $dataset->value,
                'h' => $hour,
                'l' => $event->receivedAt->getTimestamp() - $occurred > self::LATE_AFTER || time() - $occurred > self::LATE_AFTER ? $hour : 0,
                'p' => self::encode($event),
            ];
            if ($single) {
                $item['o'] = $indexed($this->projector->operations([$event]));
            } else {
                $together[] = $event;
            }
            $payload[] = $item;
        }

        $input = json_encode(['e' => $payload, 'o' => $indexed($this->projector->operations($together))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $live = (int) config('analytics.live.enabled');
        $names = array_map('strval', array_keys($keys));
        try {
            $statuses = $this->redis->script('append', $names, [$input, $live]);
        } catch (RuntimeException $e) {
            // A damaged counter must not keep events out: leave its epoch and count anew.
            if (! str_contains($e->getMessage(), 'WRONGTYPE') && ! str_contains($e->getMessage(), 'not an integer')) {
                throw $e;
            }
            $this->forgetEpoch((string) $this->redis->connection()->command('get', [$this->liveKeys->epoch()]));
            $statuses = $this->redis->script('append', $names, [$input, $live]);
        }

        return array_combine(array_keys($events), array_map(static fn ($status) => AppendStatus::from((int) $status), $statuses));
    }

    /** Ends live counting period $epoch; the next event begins a new one. */
    public function forgetEpoch(string $epoch): bool
    {
        return (bool) $this->redis->script('forget_epoch', [$this->liveKeys->epoch(), $this->liveKeys->retired(), $this->key('health'), $this->none()], [$epoch]);
    }

    public function claim(Dataset $dataset, bool $force = false): ?Batch
    {
        $name = $dataset->value;
        $claimed = $this->redis->script('claim', [
            $this->stream($dataset), $this->key('leases', $name), $this->key('batches', $name), $this->key('state', $name), $this->none(), $this->key('paused', $name),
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

        [$id, $attempt, $entries, $claims, $expected, $known] = $claimed;
        $records = $late = [];
        foreach ($entries as [$entryId, $fields]) {
            $fields = array_column(array_chunk($fields, 2), 1, 0);
            $records[$entryId] = $fields['e'] ?? '';
            if (isset($fields['l'])) {
                $late[$fields['l']] = ($late[$fields['l']] ?? 0) + 1;
            }
        }

        return new Batch($id, $dataset, (int) $attempt, $records, (int) $claims, $late, max(0, (int) $expected - count($records)), $known === '' ? null : json_decode($known, true));
    }

    public function extend(Batch $batch, ?array $known = null): bool
    {
        $name = $batch->dataset->value;

        return (bool) $this->redis->script('extend', [$this->key('leases', $name), $this->key('batches', $name), $this->none()], [
            $batch->id, (int) config('analytics.retry.lease_seconds') * 1000, $batch->claims, $known === null ? '' : json_encode(array_values($known)),
        ]);
    }

    public function settle(Batch $batch, array $dead = [], int $stored = 0, int $duplicates = 0, int $insertMs = 0): bool
    {
        $name = $batch->dataset->value;
        $ids = array_map('strval', array_keys($batch->records));
        $arrived = $ids === [] ? 0 : (int) $ids[0];

        return (bool) $this->redis->script('settle', [
            $this->stream($batch->dataset), $this->key('leases', $name), $this->key('batches', $name), $this->key('state', $name),
            $this->dead($batch->dataset), $this->key('health'), $this->key('late'), $this->key('losses'), $this->none(),
        ], [
            $batch->id, $name, max(1, (int) config('analytics.buffer.dead_letter_max_length')),
            json_encode([
                'reasons' => (object) array_map(static fn ($reason) => mb_substr(mb_scrub($reason), 0, 300), $dead),
                'late' => (object) $batch->late,
                'stored' => $stored,
                'duplicates' => $duplicates,
                'insert_ms' => $insertMs,
                'lag_ms' => $arrived === 0 ? 0 : max(0, (int) (microtime(true) * 1000) - $arrived),
            ], JSON_THROW_ON_ERROR),
            ...$ids,
        ]);
    }

    public function release(Batch $batch, float $delaySeconds, bool $refund, string $error): bool
    {
        $name = $batch->dataset->value;

        return (bool) $this->redis->script('release', [$this->key('leases', $name), $this->key('batches', $name), $this->key('health'), $this->none()], [
            $batch->id, (int) ($delaySeconds * 1000), (int) $refund, mb_substr(mb_scrub($error), 0, 300), $batch->claims, $name,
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
        foreach (['accepted', 'stored', 'duplicates', 'deduplicated', 'shed', 'refused', 'dead', 'dead_dropped', 'replayed', 'inserts', 'insert_ms', 'unavailable', 'rejected'] as $counter) {
            $stats["{$counter}_total"] = (int) ($health["{$counter}:{$name}"] ?? 0);
        }
        foreach (['last_stored_at', 'last_lag_ms'] as $value) {
            $stats[$value] = isset($health["{$value}:{$name}"]) ? (int) $health["{$value}:{$name}"] : null;
        }

        return $stats;
    }

    public function oldestPendingAt(?Dataset $dataset = null): ?float
    {
        $oldest = array_filter(array_map(fn (Dataset $one) => $this->oldestIn($this->stream($one)), $dataset ? [$dataset] : Dataset::cases()));

        return $oldest === [] ? null : min($oldest);
    }

    public function replayDeadLetters(Dataset $dataset, int $limit, array $ids = []): int
    {
        $replayed = 0;
        $batches = $ids === [] ? array_fill(0, (int) ceil($limit / 500), []) : array_chunk(array_slice($ids, 0, $limit), 500);
        foreach ($batches as $some) {
            $count = (int) $this->redis->script('replay', [$this->dead($dataset), $this->stream($dataset), $this->key('late'), $this->key('health')], [
                $dataset->value, min(500, $limit - $replayed), time() - self::LATE_AFTER, ...$some,
            ]);
            $replayed += $count;
            if ($count === 0 && $ids === []) {
                break;
            }
        }

        return $replayed;
    }

    public function deadLetters(Dataset $dataset, int $limit): array
    {
        $entries = $this->redis->connection()->command('xRange', [$this->dead($dataset), '-', '+', $limit]) ?: [];

        return array_map(static fn ($id, $fields) => [
            'id' => (string) $id,
            'event_id' => is_array($event = json_decode($fields['e'] ?? '', true)) && is_string($event['event_id'] ?? null) ? $event['event_id'] : null,
            'reason' => (string) ($fields['reason'] ?? ''),
            'batch' => (string) ($fields['batch'] ?? ''),
            'attempts' => (int) ($fields['attempts'] ?? 0),
            'replays' => (int) ($fields['k'] ?? 0),
            'first_failed_at' => (int) ($fields['first_failed_at'] ?? 0),
            'failed_at' => (int) ($fields['failed_at'] ?? 0),
            'errors' => json_decode($fields['errors'] ?? '[]', true) ?: [],
            'event' => (string) ($fields['e'] ?? ''),
        ], array_keys($entries), $entries);
    }

    public function purgeDeadLetters(Dataset $dataset): int
    {
        $connection = $this->redis->connection();
        $length = (int) $connection->command('xLen', [$this->dead($dataset)]);
        $connection->command('del', [$this->dead($dataset)]);

        return $length;
    }

    public function forget(string $eventId): void
    {
        $this->redis->connection()->command('del', [$this->key('seen', $eventId)]);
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

    /** Never exists. Scripts delete it to begin with a write Redis allows when it is full. */
    private function none(): string
    {
        return $this->key('none');
    }

    private function key(string ...$parts): string
    {
        return $this->redis->key(...$parts);
    }
}
