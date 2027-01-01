<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Reliability\LossLedger;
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
 *   ClickHouse refuses it  retried max_attempts times; then it is taken apart, the
 *                          good records are stored and the bad ones kept as dead letters
 *   worker dies            the lease runs out and another worker repeats the batch
 *   record unreadable      that record alone becomes a dead letter
 *   event stored already   left out, whatever brought it here a second time
 */
class BatchProcessor
{
    /** Claims beyond max_attempts that end with a dead worker before the whole batch is given up. */
    private const LAST_CLAIMS = 3;

    /** Inserts spent on finding bad records in one batch. */
    private const MAX_PARTS = 400;

    public function __construct(
        private readonly EventBuffer $buffer,
        private readonly AnalyticsStore $store,
        private readonly RowMapper $mapper,
        private readonly LossLedger $losses,
    ) {}

    public function process(Dataset $dataset, bool $force = false): BatchOutcome
    {
        $batch = $this->buffer->claim($dataset, $force);
        if ($batch === null) {
            return BatchOutcome::Idle;
        }
        if ($batch->missing > 0) {
            $this->reportMissing($batch);
        }

        $max = max(1, (int) config('analytics.retry.max_attempts'));
        $rows = $dead = $ids = [];
        $repeated = 0;
        foreach ($batch->records as $id => $payload) {
            try {
                $row = $this->mapper->row($dataset, $payload);
                if (isset($ids[$row['event_id']])) {
                    $repeated++;
                    continue;
                }
                $ids[$row['event_id']] = true;
                $rows[$id] = $row;
            } catch (Throwable $e) {
                $dead[$id] = 'Not a valid analytics event: ' . $e->getMessage();
            }
        }

        $started = hrtime(true);
        try {
            if ($batch->attempt > $max + self::LAST_CLAIMS) {
                // Every attempt ended without an answer, the cautious ones too: the worker died each time.
                $known = array_flip($this->store->existing($dataset, $rows));
                $new = array_filter($rows, static fn ($row) => ! isset($known[$row['event_id']]));

                return $this->finish($batch, count($rows) - count($new), $repeated + count($rows) - count($new), $dead + array_fill_keys(array_keys($new), 'The worker stopped at every attempt to store this batch.'), $started);
            }
            if ($batch->attempt > $max) {
                [$stored, $bad] = $this->takeApart($batch, $rows);

                return $this->finish($batch, $stored, $repeated, $dead + $bad, $started);
            }

            // Looked up once per batch and noted before the insert, so a repeat
            // sends the very same rows and ClickHouse recognises its token.
            $known = $batch->known;
            if ($known === null) {
                $known = $this->store->existing($dataset, $rows);
                if (! $this->buffer->extend($batch, $known)) {
                    return BatchOutcome::Idle; // Another worker has it.
                }
            }
            $known = array_flip($known);
            $new = array_filter($rows, static fn ($row) => ! isset($known[$row['event_id']]));
            $this->store->insert($dataset, array_values($new), $batch->id);

            // If this fails or never runs, the batch is repeated under the same
            // token and ClickHouse ignores the second insert.
            return $this->finish($batch, count($new), $repeated + count($rows) - count($new), $dead, $started);
        } catch (StoreUnavailable $e) {
            $this->buffer->release($batch, $this->delay($batch->claims), true, $e->getMessage());
            $this->log('ClickHouse is unavailable; the batch waits in the buffer.', $batch, $e->getMessage());

            return $e->concernsTable() ? BatchOutcome::TableUnavailable : BatchOutcome::StoreUnavailable;
        } catch (StoreRejected $e) {
            if ($batch->attempt >= $max && $this->buffer->extend($batch)) {
                return $this->isolate($batch, $rows, $repeated, $dead, $started);
            }
            $this->buffer->release($batch, $this->delay($batch->attempt), false, $e->getMessage());
            $this->log('ClickHouse refused a batch; it will be tried again.', $batch, $e->getMessage());

            return BatchOutcome::Rejected;
        }
    }

    /** Exponential backoff with full jitter on the upper half, so workers spread out. */
    public function delay(int $attempt): float
    {
        $ceiling = min((float) config('analytics.retry.max_seconds'), (float) config('analytics.retry.base_seconds') * 2 ** min(20, max(0, $attempt - 1)));

        return $ceiling / 2 + $ceiling / 2 * (random_int(0, 1000) / 1000);
    }

    private function isolate(Batch $batch, array $rows, int $repeated, array $dead, int $started): BatchOutcome
    {
        try {
            [$stored, $bad] = $this->takeApart($batch, $rows);
        } catch (StoreUnavailable|StoreRejected $e) {
            // Counted, so the next attempt continues taking it apart: what was
            // stored so far is found by its ids there.
            $this->buffer->release($batch, $this->delay($batch->claims), false, $e->getMessage());

            return BatchOutcome::StoreUnavailable;
        }

        return $this->finish($batch, $stored, $repeated, $dead + $bad, $started);
    }

    /**
     * Stores a refused batch in halves of halves until only the refused records are left.
     *
     * @return array{int, array<string, string>} records stored, refused record id => reason
     */
    private function takeApart(Batch $batch, array $rows): array
    {
        $known = array_flip($this->store->existing($batch->dataset, $rows));
        $rows = array_filter($rows, static fn ($row) => ! isset($known[$row['event_id']]));
        $stored = $inserts = 0;
        $bad = [];
        $parts = $rows === [] ? [] : [$rows];
        $extended = time();
        while ($parts !== []) {
            $part = array_shift($parts);
            if (time() - $extended > config('analytics.retry.lease_seconds') / 3) {
                if (! $this->buffer->extend($batch)) {
                    throw new StoreUnavailable('Another worker took over the batch.');
                }
                $extended = time();
            }
            try {
                $this->store->insert($batch->dataset, array_values($part), $batch->id . '-' . reset($part)['event_id'] . '-' . count($part));
                $stored += count($part);
            } catch (StoreRejected $e) {
                if (count($part) === 1 || ++$inserts >= self::MAX_PARTS) {
                    $bad += array_fill_keys(array_keys($part), $e->getMessage());
                } else {
                    array_push($parts, ...array_chunk($part, (int) ceil(count($part) / 2), true));
                }
            }
        }

        return [$stored, $bad];
    }

    /** @param array<string, string> $dead record id => reason */
    private function finish(Batch $batch, int $stored, int $duplicates, array $dead, int $started): BatchOutcome
    {
        $milliseconds = (int) ((hrtime(true) - $started) / 1e6);
        $this->buffer->settle($batch, $dead, $stored, $duplicates, $milliseconds);
        if ($dead !== []) {
            Log::error('Analytics records were moved to the dead letters.', [
                'dataset' => $batch->dataset->value, 'batch' => $batch->id, 'attempt' => $batch->attempt,
                'records' => count($dead), 'stored' => $stored, 'reason' => mb_substr((string) reset($dead), 0, 300),
            ]);
        }

        return $stored === 0 && $dead !== [] ? BatchOutcome::DeadLettered : BatchOutcome::Stored;
    }

    private function reportMissing(Batch $batch): void
    {
        $at = $batch->records === [] ? time() : (int) ((int) array_key_first($batch->records) / 1000);
        $this->losses->addCount($batch->dataset, Bucket::Hour->floor($at), $batch->missing, LossLedger::MISSING_FROM_BUFFER);
        Log::error('Analytics records vanished from Redis before they were stored.', ['dataset' => $batch->dataset->value, 'batch' => $batch->id, 'records' => $batch->missing]);
    }

    private function log(string $message, Batch $batch, string $error): void
    {
        Log::warning($message, [
            'dataset' => $batch->dataset->value, 'batch' => $batch->id, 'attempt' => $batch->attempt, 'claims' => $batch->claims,
            'records' => count($batch->records), 'error' => $error,
        ]);
    }
}
