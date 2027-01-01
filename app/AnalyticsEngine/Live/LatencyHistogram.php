<?php

namespace App\AnalyticsEngine\Live;

/**
 * Fixed latency buckets, used both in Redis and in ClickHouse. Counts per
 * bucket can be added across time and across the two stores, which ready-made
 * percentiles cannot. A percentile is interpolated within its bucket, so its
 * error is at most the width of that bucket.
 *
 * Changing the bounds breaks the meaning of stored data: add a new column instead.
 */
final class LatencyHistogram
{
    /** Upper bounds in milliseconds; the last bucket has none. */
    public const BOUNDS = [5, 10, 25, 50, 75, 100, 150, 250, 350, 500, 750, 1000, 2000, 3000, 5000, 10000];

    public static function bucket(float $milliseconds): int
    {
        foreach (self::BOUNDS as $index => $bound) {
            if ($milliseconds <= $bound) {
                return $index;
            }
        }

        return count(self::BOUNDS);
    }

    /** @param array<int, int> $counts bucket => requests */
    public static function percentile(array $counts, float $quantile): ?float
    {
        $total = array_sum($counts);
        if ($total <= 0) {
            return null;
        }
        $rank = $quantile * $total;
        $seen = 0;
        ksort($counts);
        foreach ($counts as $bucket => $count) {
            if ($count > 0 && $seen + $count >= $rank) {
                $lower = $bucket === 0 ? 0 : self::BOUNDS[$bucket - 1];
                if (! isset(self::BOUNDS[$bucket])) {
                    return (float) $lower; // "more than the last bound" is all that is known
                }

                return round($lower + (self::BOUNDS[$bucket] - $lower) * (($rank - $seen) / $count), 1);
            }
            $seen += $count;
        }

        return null;
    }
}
