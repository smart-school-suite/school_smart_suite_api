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
     * Keeps a batch for longer. False when another worker has it by now: stop.
     *
     * @param string[]|null $known event ids found in ClickHouse before the first insert
     */
    public function extend(Batch $batch, ?array $known = null): bool;

    /**
     * Removes a finished batch.
     *
     * @param array<string, string> $dead record id => why it is kept as a dead letter
     */
    public function settle(Batch $batch, array $dead = [], int $stored = 0, int $duplicates = 0, int $insertMs = 0): bool;

    /** Gives a batch back for a later attempt. $refund: this attempt does not count. */
    public function release(Batch $batch, float $delaySeconds, bool $refund, string $error): bool;

    /** @return array<string, int|float|string|null> length, inflight, dead, oldest_at, counters... */
    public function stats(Dataset $dataset): array;

    /** Unix time the oldest record not yet in ClickHouse arrived; null dataset: across all. */
    public function oldestPendingAt(?Dataset $dataset = null): ?float;

    /**
     * Puts dead letters back in the buffer; returns how many.
     *
     * @param string[] $ids only these dead letters
     */
    public function replayDeadLetters(Dataset $dataset, int $limit, array $ids = []): int;

    /** @return array<array{id: string, event_id: ?string, reason: string, batch: string, attempts: int, first_failed_at: int, failed_at: int, errors: array, event: string}> */
    public function deadLetters(Dataset $dataset, int $limit): array;

    /** Deletes all dead letters of the dataset; returns how many. */
    public function purgeDeadLetters(Dataset $dataset): int;

    /** Forgets that an event id was seen, so the event can be appended again. */
    public function forget(string $eventId): void;
}
