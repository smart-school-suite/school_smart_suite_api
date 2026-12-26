<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Storage\RowMapper;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves one batch from the buffer to ClickHouse.
 *
 *   stored                 the batch leaves the buffer
 *   ClickHouse unreachable the batch waits and is retried, however long it takes
 *   ClickHouse refuses it  retried max_attempts times, then kept as dead letters
 *   worker dies            the lease runs out and another worker repeats the batch
 *   record unreadable      that record alone becomes a dead letter
 */
class BatchProcessor
{
    public function __construct(
        private readonly EventBuffer $buffer,
        private readonly AnalyticsStore $store,
        private readonly RowMapper $mapper,
    ) {}

    public function process(Dataset $dataset, bool $force = false): BatchOutcome
    {
        $batch = $this->buffer->claim($dataset, $force);
        if ($batch === null) {
            return BatchOutcome::Idle;
        }

        $max = max(1, (int) config('analytics.retry.max_attempts'));
        if ($batch->attempt > $max) {
            // Only reached when attempts ended without an answer: the worker died each time.
            return $this->bury($batch, "Gave up after {$max} attempts.");
        }

        $rows = [];
        $unreadable = [];
        foreach ($batch->records as $id => $payload) {
            try {
                $rows[] = $this->mapper->row($dataset, $payload);
            } catch (Throwable) {
                $unreadable[] = $id;
            }
        }

        try {
            $this->store->insert($dataset, $rows, $batch->id);
        } catch (StoreUnavailable $e) {
            $this->buffer->release($batch, $this->delay($batch->attempt), true, $e->getMessage());
            $this->log('ClickHouse is unavailable; the batch waits in the buffer.', $batch, $e);

            return BatchOutcome::StoreUnavailable;
        } catch (StoreRejected $e) {
            if ($batch->attempt >= $max) {
                return $this->bury($batch, $e->getMessage());
            }
            $this->buffer->release($batch, $this->delay($batch->attempt), false, $e->getMessage());
            $this->log('ClickHouse refused a batch; it will be tried again.', $batch, $e);

            return BatchOutcome::Rejected;
        }

        // If this fails or never runs, the batch is repeated under the same
        // token and ClickHouse ignores the second insert.
        $this->buffer->settle($batch, $unreadable, 'The record is not a valid analytics event.');
        if ($unreadable !== []) {
            $this->log('Unreadable analytics records were moved to the dead letters.', $batch, records: count($unreadable));
        }

        return BatchOutcome::Stored;
    }

    /** Exponential backoff with full jitter on the upper half, so workers spread out. */
    public function delay(int $attempt): float
    {
        $ceiling = min((float) config('analytics.retry.max_seconds'), (float) config('analytics.retry.base_seconds') * 2 ** min(20, max(0, $attempt - 1)));

        return $ceiling / 2 + $ceiling / 2 * (random_int(0, 1000) / 1000);
    }

    private function bury(Batch $batch, string $reason): BatchOutcome
    {
        $this->buffer->settle($batch, array_map('strval', array_keys($batch->records)), $reason);
        Log::error('An analytics batch was moved to the dead letters.', [
            'dataset' => $batch->dataset->value, 'batch' => $batch->id, 'records' => count($batch->records), 'reason' => $reason,
        ]);

        return BatchOutcome::DeadLettered;
    }

    private function log(string $message, Batch $batch, ?Throwable $e = null, ?int $records = null): void
    {
        Log::warning($message, [
            'dataset' => $batch->dataset->value,
            'batch' => $batch->id,
            'attempt' => $batch->attempt,
            'records' => $records ?? count($batch->records),
            'error' => $e?->getMessage(),
        ]);
    }
}
