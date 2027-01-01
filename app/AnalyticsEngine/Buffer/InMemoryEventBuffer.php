<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The buffer contract inside one process, for tests and for trying out events
 * without Redis (ANALYTICS_DRIVER=memory). Keeps no live counters.
 */
class InMemoryEventBuffer implements EventBuffer
{
    /** @var array<string, array<string, array{payload: string, at: float}>> records not yet claimed, by dataset */
    private array $waiting = [];
    /** @var array<string, array<string, array{batch: Batch, attempt: int, claims: int, known: ?array, due: float}>> */
    private array $claimed = [];
    private array $dead = [];
    private array $seen = [];
    private int $sequence = 0;

    public function append(array $events): array
    {
        $max = (int) config('analytics.buffer.max_length');

        return array_map(function ($event) use ($max) {
            $dataset = $event->dataset();
            if ($event->redeliverable && isset($this->seen[$event->eventId])) {
                return AppendStatus::Duplicate;
            }
            $length = $this->length($dataset);
            if ($length >= $max || ($dataset->sheddable() && ! $event->critical && $length >= (int) ($max * config('analytics.buffer.shed_at')))) {
                return $dataset->sheddable() && ! $event->critical && ! $event->redeliverable ? AppendStatus::Shed : AppendStatus::Refused;
            }
            $this->waiting[$dataset->value][(++$this->sequence) . '-0'] = ['payload' => RedisEventBuffer::encode($event), 'at' => $this->now()];
            if ($event->redeliverable) {
                $this->seen[$event->eventId] = true;
            }

            return AppendStatus::Stored;
        }, $events);
    }

    public function claim(Dataset $dataset, bool $force = false): ?Batch
    {
        $now = $this->now();
        $lease = (int) config('analytics.retry.lease_seconds');
        foreach ($this->claimed[$dataset->value] ?? [] as $id => $claim) {
            if ($claim['due'] <= $now) {
                $attempt = $claim['attempt'] + 1;
                $claims = $claim['claims'] + 1;
                $this->claimed[$dataset->value][$id] = ['attempt' => $attempt, 'claims' => $claims, 'due' => $now + $lease] + $claim;

                return new Batch($id, $dataset, $attempt, $claim['batch']->records, $claims, known: $claim['known']);
            }
        }

        $waiting = $this->waiting[$dataset->value] ?? [];
        if ($waiting === [] || (! $force && count($waiting) < $dataset->batchSize() && $now - reset($waiting)['at'] < config('analytics.buffer.flush_interval'))) {
            return null;
        }
        $records = array_slice($waiting, 0, $dataset->batchSize(), true);
        $this->waiting[$dataset->value] = array_diff_key($waiting, $records);
        $batch = new Batch((string) Str::uuid7(), $dataset, 1, array_map(static fn ($record) => $record['payload'], $records));
        $this->claimed[$dataset->value][$batch->id] = ['batch' => $batch, 'attempt' => 1, 'claims' => 1, 'known' => null, 'due' => $now + $lease];

        return $batch;
    }

    public function extend(Batch $batch, ?array $known = null): bool
    {
        if (($this->claimed[$batch->dataset->value][$batch->id]['claims'] ?? null) !== $batch->claims) {
            return false;
        }
        $claim = &$this->claimed[$batch->dataset->value][$batch->id];
        $claim['due'] = $this->now() + (int) config('analytics.retry.lease_seconds');
        $claim['known'] = $known ?? $claim['known'];

        return true;
    }

    public function settle(Batch $batch, array $dead = [], int $stored = 0, int $duplicates = 0, int $insertMs = 0): bool
    {
        if (! isset($this->claimed[$batch->dataset->value][$batch->id])) {
            return false;
        }
        foreach ($dead as $id => $reason) {
            $this->dead[$batch->dataset->value][] = [
                'id' => (string) $id, 'event_id' => json_decode($batch->records[$id], true)['event_id'] ?? null, 'reason' => $reason, 'batch' => $batch->id,
                'attempts' => $batch->attempt, 'replays' => 0, 'first_failed_at' => (int) $this->now(), 'failed_at' => (int) $this->now(), 'errors' => [], 'event' => $batch->records[$id],
            ];
        }
        unset($this->claimed[$batch->dataset->value][$batch->id]);

        return true;
    }

    public function release(Batch $batch, float $delaySeconds, bool $refund, string $error): bool
    {
        if (($this->claimed[$batch->dataset->value][$batch->id]['claims'] ?? null) !== $batch->claims) {
            return false;
        }
        $claim = &$this->claimed[$batch->dataset->value][$batch->id];
        $claim['due'] = $this->now() + $delaySeconds;
        $claim['attempt'] -= (int) $refund;

        return true;
    }

    public function stats(Dataset $dataset): array
    {
        return [
            'length' => $this->length($dataset),
            'inflight' => $this->length($dataset) - count($this->waiting[$dataset->value] ?? []),
            'batches' => count($this->claimed[$dataset->value] ?? []),
            'dead' => count($this->dead[$dataset->value] ?? []),
        ];
    }

    public function oldestPendingAt(?Dataset $dataset = null): ?float
    {
        $waiting = $dataset ? [$this->waiting[$dataset->value] ?? []] : array_values($this->waiting ?: [[]]);
        $times = array_merge(...array_map(static fn ($records) => array_column($records, 'at'), $waiting));

        return $times === [] ? null : min($times);
    }

    public function replayDeadLetters(Dataset $dataset, int $limit, array $ids = []): int
    {
        $replayed = 0;
        foreach ($this->dead[$dataset->value] ?? [] as $key => $entry) {
            if ($replayed < $limit && ($ids === [] || in_array($entry['id'], $ids, true))) {
                $this->waiting[$dataset->value][(++$this->sequence) . '-0'] = ['payload' => $entry['event'], 'at' => $this->now()];
                unset($this->dead[$dataset->value][$key]);
                $replayed++;
            }
        }

        return $replayed;
    }

    public function deadLetters(Dataset $dataset, int $limit): array
    {
        return array_slice($this->dead[$dataset->value] ?? [], 0, $limit);
    }

    public function purgeDeadLetters(Dataset $dataset): int
    {
        $count = count($this->dead[$dataset->value] ?? []);
        $this->dead[$dataset->value] = [];

        return $count;
    }

    public function forget(string $eventId): void
    {
        unset($this->seen[$eventId]);
    }

    /** @return array<int, array<string, mixed>> events waiting to be claimed, decoded; for assertions in tests */
    public function events(?Dataset $dataset = null): array
    {
        $records = $dataset ? ($this->waiting[$dataset->value] ?? []) : array_merge(...array_values($this->waiting ?: [[]]));

        return array_values(array_map(static fn ($record) => json_decode($record['payload'], true), $records));
    }

    private function length(Dataset $dataset): int
    {
        return count($this->waiting[$dataset->value] ?? [])
            + array_sum(array_map(static fn ($claim) => count($claim['batch']->records), $this->claimed[$dataset->value] ?? []));
    }

    private function now(): float
    {
        return Carbon::now()->getPreciseTimestamp(3) / 1000;
    }
}
