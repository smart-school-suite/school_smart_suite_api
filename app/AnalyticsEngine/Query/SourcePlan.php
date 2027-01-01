<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Enums\Bucket;
use Illuminate\Support\Carbon;

/**
 * Splits a period between ClickHouse and Redis at one instant: everything
 * before the boundary comes from ClickHouse, everything after it from the live
 * counters in Redis. Every event is in both for a while, so reading each instant
 * from exactly one of them is what keeps it from being counted twice. Events of
 * the earlier part that still wait for ClickHouse: PendingEvents.
 */
final readonly class SourcePlan
{
    /** Buckets this close to expiring in Redis are read from ClickHouse. */
    private const MARGIN = 60;

    /** Allowance for the clocks of Redis and the application servers, in seconds. */
    private const SKEW = 5;

    private function __construct(public TimeRange $range, public int $boundary) {}

    /**
     * @param int $liveTtl seconds Redis keeps these buckets
     * @param int|null $epoch when live counting began, null if Redis has nothing
     */
    public static function make(TimeRange $range, int $liveTtl, ?int $epoch): self
    {
        if ($epoch === null || $liveTtl <= 0) {
            return new self($range, $range->to);
        }
        // A bucket is complete in Redis only if counting had begun when it opened.
        $oldest = $range->bucket->ceil(max(Carbon::now()->getTimestamp() - $liveTtl + self::MARGIN, $epoch + self::SKEW));

        return new self($range, max($range->from, min($range->to, $oldest)));
    }

    public static function historicalOnly(TimeRange $range): self
    {
        return new self($range, $range->to);
    }

    public static function forCounters(TimeRange $range, AnalyticsScope $scope, ?int $epoch): self
    {
        return self::make($range, $range->bucket->keptFor($scope->level) ? $range->bucket->liveTtl() : 0, $epoch);
    }

    /** Breakdowns are kept by the hour. */
    public static function forBreakdown(TimeRange $range, ?int $epoch): self
    {
        return self::make($range->in(Bucket::Hour), (int) config('analytics.live.breakdown_ttl'), $epoch);
    }

    public function usesHistory(): bool
    {
        return $this->boundary > $this->range->from;
    }

    public function usesLive(): bool
    {
        return $this->boundary < $this->range->to;
    }
}
