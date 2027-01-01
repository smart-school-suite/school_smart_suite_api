<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Live\LatencyHistogram;

/** The counters each part of a report needs. LiveProjector writes the same names. */
final class Measures
{
    public const JOB_EVENTS = ['dispatched', 'started', 'completed', 'failed', 'retried', 'timed_out'];
    public const NOTIFICATION_EVENTS = ['created', 'queued', 'dispatched', 'provider_accepted', 'provider_failed', 'invalid_token', 'delivered'];
    public const SCHEDULER_EVENTS = ['requested', 'started', 'completed', 'partial', 'infeasible', 'failed'];

    /** @return string[] */
    public static function of(string $group): array
    {
        return match ($group) {
            'http' => ['http_total', 'http_4xx', 'http_5xx', 'http_us', ...array_map(static fn ($i) => "http_lat_{$i}", range(0, count(LatencyHistogram::BOUNDS)))],
            'events' => ['events'],
            'errors' => ['errors'],
            'jobs' => [...array_map(static fn ($name) => "job_{$name}", self::JOB_EVENTS), 'job_us', 'job_wait_us'],
            'notifications' => array_map(static fn ($name) => "notification_{$name}", self::NOTIFICATION_EVENTS),
            'scheduler' => [...array_map(static fn ($name) => "scheduler_{$name}", self::SCHEDULER_EVENTS), 'scheduler_us'],
            'database' => ['db_queries', 'db_us', 'db_slow', 'db_errors'],
        };
    }

    /** Where the events of a group of counters are kept. */
    public static function dataset(string $group): Dataset
    {
        return match ($group) {
            'http' => Dataset::HttpRequests,
            'events' => Dataset::ApplicationEvents,
            'errors' => Dataset::ApplicationErrors,
            'jobs' => Dataset::BackgroundJobs,
            'notifications' => Dataset::NotificationEvents,
            'scheduler' => Dataset::SchedulerEvents,
            'database' => Dataset::DatabaseMetrics,
        };
    }

    public static function datasetOfDimension(string $dimension): Dataset
    {
        return match ($dimension) {
            'endpoints', 'statuses', 'applications', 'tenants', 'branches' => Dataset::HttpRequests,
            'features' => Dataset::ApplicationEvents,
            'metrics' => Dataset::SystemMetrics,
            default => self::dataset($dimension),
        };
    }

    /** @param int[] $counts @return array<int, int> latency bucket => requests */
    public static function histogram(array $counts, string $prefix = 'http_lat_'): array
    {
        $histogram = [];
        foreach (range(0, count(LatencyHistogram::BOUNDS)) as $bucket) {
            $histogram[$bucket] = $counts[$prefix . $bucket] ?? 0;
        }

        return $histogram;
    }

    /** Adds the numbers of $more to $sum, key by key. */
    public static function add(array $sum, array $more): array
    {
        foreach ($more as $key => $value) {
            $sum[$key] = ($sum[$key] ?? 0) + $value;
        }

        return $sum;
    }

    /** $part of $whole in percent; null when there is nothing to divide. */
    public static function percent(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 2) : null;
    }

    /** Average in milliseconds from a sum in microseconds. */
    public static function averageMs(int|float $microseconds, int|float $count): ?float
    {
        return $count > 0 ? round($microseconds / $count / 1000, 1) : null;
    }
}
