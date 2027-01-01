<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;

/** Accepts events and forgets them (ANALYTICS_DRIVER=null). */
class NullEventBuffer implements EventBuffer
{
    public function append(array $events): array
    {
        return array_map(static fn () => AppendStatus::Stored, $events);
    }

    public function claim(Dataset $dataset, bool $force = false): ?Batch
    {
        return null;
    }

    public function extend(Batch $batch, ?array $known = null): bool
    {
        return false;
    }

    public function settle(Batch $batch, array $dead = [], int $stored = 0, int $duplicates = 0, int $insertMs = 0): bool
    {
        return false;
    }

    public function release(Batch $batch, float $delaySeconds, bool $refund, string $error): bool
    {
        return false;
    }

    public function stats(Dataset $dataset): array
    {
        return ['length' => 0, 'inflight' => 0, 'batches' => 0, 'dead' => 0];
    }

    public function oldestPendingAt(?Dataset $dataset = null): ?float
    {
        return null;
    }

    public function replayDeadLetters(Dataset $dataset, int $limit, array $ids = []): int
    {
        return 0;
    }

    public function deadLetters(Dataset $dataset, int $limit): array
    {
        return [];
    }

    public function purgeDeadLetters(Dataset $dataset): int
    {
        return 0;
    }

    public function forget(string $eventId): void {}
}
