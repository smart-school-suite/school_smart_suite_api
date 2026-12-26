<?php

namespace App\AnalyticsEngine\Contracts;

use App\AnalyticsEngine\Buffer\AppendStatus;
use App\AnalyticsEngine\Buffer\Batch;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;

/**
 * Holds events between the application and ClickHouse, and hands them out in
 * batches. A record leaves the buffer only through settle().
 *
 * Delivery is at least once: a batch whose worker dies is handed out again.
 * It is then the same batch, with the same id and records.
 */
interface EventBuffer
{
    /**
     * @param AnalyticsEvent[] $events
     * @return AppendStatus[] one per event, with the same keys
     */
    public function append(array $events): array;

    /** The next batch that is due, or null. $force ignores the size and age thresholds. */
    public function claim(Dataset $dataset, bool $force = false): ?Batch;

    /**
     * Removes a finished batch.
     *
     * @param string[] $deadIds records to keep as dead letters instead of dropping
     */
    public function settle(Batch $batch, array $deadIds = [], string $reason = ''): bool;

    /** Gives a batch back for a later attempt. $refund: this attempt does not count. */
    public function release(Batch $batch, float $delaySeconds, bool $refund, string $error): bool;

    /** @return array<string, int|float|string|null> length, inflight, dead, oldest_at, counters... */
    public function stats(Dataset $dataset): array;

    /** Unix time of the oldest record not yet in ClickHouse, across all datasets. */
    public function oldestPendingAt(): ?float;

    /** Puts dead letters back in the buffer; returns how many. */
    public function replayDeadLetters(Dataset $dataset, int $limit): int;

    /** @return array<array{id: string, reason: string, batch: string, event: string}> */
    public function deadLetters(Dataset $dataset, int $limit): array;

    /** Deletes all dead letters of the dataset; returns how many. */
    public function purgeDeadLetters(Dataset $dataset): int;
}
