<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Live\LatencyHistogram;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use App\Constant\System\Guards;
use App\Models\School;
use App\Models\Schoolbranches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds the reports. Reads recent data from Redis and older data from
 * ClickHouse as SourcePlan divides them, and adds the two.
 *
 * When one store is down the report holds what the other has, and its "meta"
 * says so; it never passes partial numbers off as complete.
 *
 * Does not check access: only AnalyticsQueryService and the publisher call it.
 */
class AnalyticsReader
{
    private const REDIS = 'redis';
    private const CLICKHOUSE = 'clickhouse';

    /** @var array<string, true> stores that failed while building this report */
    private array $down = [];
    /** @var array<string, array> which store covered which part */
    private array $sources = [];
    private ?int $epoch = null;
    private bool $complete = true;

    public function __construct(
        private readonly LiveRepository $live,
        private readonly HistoryRepository $history,
        private readonly EventBuffer $buffer,
        private readonly CircuitBreaker $breaker,
        private readonly RecordingGuard $guard,
    ) {}

    /** @throws ReportUnavailable */
    public function report(Report $report, AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        return $this->guard->silently(function () use ($report, $scope, $range, $limit) {
            $this->down = $this->sources = [];
            $this->complete = true;
            if ($this->breaker->open()) {
                $this->down[self::REDIS] = true;
            }
            $this->epoch = $this->live(fn () => $this->live->epoch(), null);

            $data = match ($report) {
                Report::Overview => $this->overview($scope, $range),
                Report::Realtime => $this->realtime($scope),
                Report::Requests => $this->requests($scope, $range),
                Report::Endpoints => $this->endpoints($scope, $range, $limit),
                Report::Users => $this->users($scope, $range),
                Report::Features => $this->features($scope, $range, $limit),
                Report::Errors => $this->errors($scope, $range, $limit),
                Report::Jobs => $this->jobs($scope, $range, $limit),
                Report::Notifications => $this->notifications($scope, $range, $limit),
                Report::Scheduler => $this->scheduler($scope, $range, $limit),
                Report::Branches => $this->comparison('branches', $scope, $range, $limit),
                Report::Tenants => $this->comparison('tenants', $scope, $range, $limit),
                Report::Database => $this->database($scope, $range, $limit),
                Report::System => $this->system($scope, $range, $limit),
            };

            if (count($this->down) === 2 || ($report === Report::Realtime && $this->down !== [])) {
                throw new ReportUnavailable('Analytics data cannot be read at the moment.');
            }

            return $data + ['meta' => [
                'complete' => $this->complete && $this->down === [],
                'unavailable' => array_keys($this->down),
                'sources' => $this->sources,
                'generated_at' => TimeRange::iso(Carbon::now()->getTimestamp()),
            ]];
        });
    }

    private function overview(AnalyticsScope $scope, TimeRange $range): array
    {
        $http = $this->series(['http'], $scope, $range);
        // The other measures are only shown as totals.
        $other = $this->series(['events', 'errors', 'jobs', 'notifications', 'scheduler'], $scope, $range);
        $totals = self::sum($other);

        return [
            'range' => $range->toArray(),
            'totals' => $this->http(self::sum($http)) + [
                'events' => $totals['events'] ?? 0,
                'errors' => $totals['errors'] ?? 0,
                'jobs' => $this->job($totals, 'job_'),
                'notifications' => $this->notification($totals, 'notification_'),
                'timetable_runs' => self::only($totals, 'scheduler_', Measures::SCHEDULER_EVENTS),
                'active_users' => $this->active($scope),
            ],
            'series' => $this->points($http, $range, fn ($counts) => $this->http($counts)),
        ];
    }

    /** Redis only. What the dashboard loads before it follows the Ably channel; both have this shape. */
    private function realtime(AnalyticsScope $scope): array
    {
        $now = Carbon::now()->getTimestamp();
        $minute = Bucket::Minute->floor($now);
        $minutes = range($minute - 14 * 60, $minute, 60);

        return $this->live(function () use ($scope, $now, $minutes) {
            $series = $this->live->counters($scope, Bucket::Minute, $minutes);
            // Whole seconds that have passed; the current one is still counting.
            $perSecond = Bucket::Second->keptFor($scope->level)
                ? round(array_sum(array_column($this->live->counters($scope, Bucket::Second, range($now - 60, $now - 1)), 'http_total')) / 60, 2)
                : round(array_sum(array_column(array_slice($series, -6, 5), 'http_total')) / 300, 2);
            $lastFive = self::sum(array_slice($series, -5));
            $today = self::sum($this->live->counters($scope, Bucket::Day, [Bucket::Day->floor($now)]));

            $endpoints = $this->rows($this->live->breakdown('endpoints', $scope, [Bucket::Hour->floor($now)]), 'endpoint', fn ($counts) => $this->http($counts, ''), 'total', 5);

            return [
                // Grows with every snapshot: a client ignores an update with a lower one than it has.
                'seq' => Carbon::now()->getTimestampMs(),
                'requests_per_second' => $perSecond,
                'active_users' => $this->live->activeUsers($scope),
                'last_5_minutes' => $this->http($lastFive) + ['events' => $lastFive['events'] ?? 0, 'errors' => $lastFive['errors'] ?? 0, 'jobs_failed' => $lastFive['job_failed'] ?? 0],
                'today' => $this->http($today) + ['events' => $today['events'] ?? 0, 'errors' => $today['errors'] ?? 0],
                'requests_per_minute' => array_map(static fn ($start, $counts) => ['at' => TimeRange::iso($start), 'requests' => $counts['http_total'] ?? 0, 'errors' => $counts['http_5xx'] ?? 0], array_keys($series), $series),
                'top_endpoints_this_hour' => $endpoints,
            ];
        }, []);
    }

    private function requests(AnalyticsScope $scope, TimeRange $range): array
    {
        $series = $this->series(['http'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => $this->http(self::sum($series)),
            'series' => $this->points($series, $range, fn ($counts) => $this->http($counts)),
            'by_status' => $this->rows($this->breakdown('statuses', $scope, $range), 'status', static fn ($c) => ['requests' => $c['total'] ?? 0], 'total', 50),
            'by_application' => $this->rows($this->breakdown('applications', $scope, $range), 'application', fn ($c) => $this->http($c, ''), 'total', 20),
        ];
    }

    private function endpoints(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $rows = $this->rows($this->breakdown('endpoints', $scope, $range), 'endpoint', fn ($c) => $this->http($c, ''), 'total', $limit);
        // Percentiles per endpoint are not counted live; ClickHouse has all but the last seconds.
        $hours = $range->in(Bucket::Hour);
        $latency = $this->stored(fn () => $this->history->endpointLatency($scope, array_column($rows, 'endpoint'), $hours->from, $hours->to), []);

        return [
            'range' => $hours->toArray(),
            'endpoints' => array_map(fn ($row) => $row + $this->percentiles($latency[$row['endpoint']] ?? []), $rows),
        ];
    }

    private function users(AnalyticsScope $scope, TimeRange $range): array
    {
        $days = $range->in(Bucket::Day);
        // Distinct counts of two stores cannot be added, so one store answers alone.
        $plan = SourcePlan::make($days, Bucket::Day->liveTtl(), $this->epoch);
        $daily = $distinct = null;
        if (! $plan->usesHistory()) {
            $starts = $days->starts();
            [$daily, $distinct] = $this->live(fn () => [
                array_combine($starts, array_map(fn ($day) => $this->live->uniqueUsers($scope, [$day]), $starts)),
                $this->live->uniqueUsers($scope, $starts),
            ], [null, null]);
        }
        $source = self::REDIS;
        if ($daily === null) {
            $source = self::CLICKHOUSE;
            [$daily, $distinct] = $this->stored(fn () => [
                $this->history->uniqueUsers($scope, $days->from, $days->to, true),
                $this->history->uniqueUsers($scope, $days->from, $days->to, false)[0] ?? 0,
            ], [null, null]);
        }
        $this->sources['users'] = [$source => $days->toArray()];

        $byType = $byApplication = [];
        foreach ([Guards::STUDENT, Guards::TEACHER, Guards::SCHOOL_ADMIN] as $type) {
            $byType[$type] = $this->active($scope, "type:{$type}");
        }
        foreach ([...config('analytics.http.applications'), 'unknown'] as $application) {
            $byApplication[$application] = $this->active($scope, "app:{$application}");
        }

        return [
            'range' => $days->toArray(),
            'active_now' => ['all' => $this->active($scope), 'by_type' => $byType, 'by_application' => $byApplication],
            'distinct_users' => $distinct,
            'daily' => $daily === null ? null : array_map(static fn ($day) => ['at' => TimeRange::iso($day), 'users' => $daily[$day] ?? 0], $days->starts()),
        ];
    }

    private function features(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['events'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => ['events' => self::sum($series)['events'] ?? 0],
            'series' => $this->points($series, $range, static fn ($c) => ['events' => $c['events'] ?? 0]),
            'by_event' => $this->rows($this->breakdown('features', $scope, $range), 'event', static fn ($c) => ['events' => $c['total'] ?? 0], 'total', $limit),
        ];
    }

    private function errors(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['errors'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => ['errors' => self::sum($series)['errors'] ?? 0],
            'series' => $this->points($series, $range, static fn ($c) => ['errors' => $c['errors'] ?? 0]),
            'by_exception' => $this->rows($this->breakdown('errors', $scope, $range), 'exception', static fn ($c) => ['errors' => $c['total'] ?? 0], 'total', $limit),
            // Places in the code: only in ClickHouse, some seconds behind.
            'groups' => $this->stored(fn () => $this->history->errorGroups($scope, $range->from, $range->to, $limit), null),
        ];
    }

    private function jobs(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['jobs'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => $this->job(self::sum($series), 'job_'),
            'series' => $this->points($series, $range, fn ($c) => $this->job($c, 'job_')),
            'by_job' => $this->rows($this->breakdown('jobs', $scope, $range), 'job', fn ($c) => $this->job($c, ''), 'started', $limit),
        ];
    }

    private function notifications(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['notifications'], $scope, $range);
        $shape = fn (array $c, string $prefix) => $this->notification($c, $prefix) + [
            'acceptance_rate' => Measures::percent($c[$prefix . 'provider_accepted'] ?? 0, ($c[$prefix . 'provider_accepted'] ?? 0) + ($c[$prefix . 'provider_failed'] ?? 0) + ($c[$prefix . 'invalid_token'] ?? 0)),
        ];

        return [
            'range' => $range->toArray(),
            'totals' => $shape(self::sum($series), 'notification_'),
            'series' => $this->points($series, $range, static fn ($c) => $shape($c, 'notification_')),
            'by_channel' => $this->rows($this->breakdown('notifications', $scope, $range), 'channel', static fn ($c) => $shape($c, ''), null, $limit),
        ];
    }

    private function scheduler(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['scheduler'], $scope, $range);
        $shape = static function (array $c, string $prefix) {
            $ended = array_sum(array_map(static fn ($name) => $c[$prefix . $name] ?? 0, ['completed', 'partial', 'infeasible', 'failed']));

            return self::only($c, $prefix, Measures::SCHEDULER_EVENTS) + [
                'success_rate' => Measures::percent($c[$prefix . 'completed'] ?? 0, $ended),
                'average_ms' => Measures::averageMs($c[$prefix . 'us'] ?? 0, $ended),
            ];
        };

        return [
            'range' => $range->toArray(),
            'totals' => $shape(self::sum($series), 'scheduler_'),
            'series' => $this->points($series, $range, static fn ($c) => $shape($c, 'scheduler_')),
            'by_engine' => $this->rows($this->breakdown('scheduler', $scope, $range), 'engine', static fn ($c) => $shape($c, ''), 'requested', $limit),
        ];
    }

    private function comparison(string $dimension, AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $rows = $this->rows($this->breakdown($dimension, $scope, $range), 'id', fn ($c) => $this->http($c, ''), 'total', $limit);
        $names = ($dimension === 'tenants' ? School::query() : Schoolbranches::query())->whereKey(array_column($rows, 'id'))->pluck('name', 'id');

        return [
            'range' => $range->in(Bucket::Hour)->toArray(),
            $dimension => array_map(static fn ($row) => ['id' => $row['id'], 'name' => $names[$row['id']] ?? null] + $row, $rows),
        ];
    }

    private function database(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['database'], $scope, $range);
        $shape = static fn (array $c) => [
            'queries' => $c['db_queries'] ?? 0, 'average_ms' => Measures::averageMs($c['db_us'] ?? 0, $c['db_queries'] ?? 0),
            'slow_queries' => $c['db_slow'] ?? 0, 'errors' => $c['db_errors'] ?? 0,
        ];

        return [
            'range' => $range->toArray(),
            'totals' => $shape(self::sum($series)),
            'series' => $this->points($series, $range, $shape),
            'by_connection' => $this->rows($this->breakdown('database', $scope, $range), 'connection', $shape, 'db_queries', $limit),
            'slow_queries' => $this->stored(fn () => $this->history->slowQueries($range->from, $range->to, $limit), null),
        ];
    }

    private function system(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        return [
            'range' => $range->in(Bucket::Hour)->toArray(),
            'gauges' => $this->live(fn () => $this->live->gauges(), null),
            'metrics' => $this->rows($this->breakdown('metrics', $scope, $range), 'metric', static fn ($c) => [
                'count' => $c['total'] ?? 0, 'average_ms' => isset($c['us']) && $c['us'] > 0 ? Measures::averageMs($c['us'], $c['total'] ?? 0) : null,
            ], 'total', $limit),
            'buffers' => $this->live(function () {
                $buffers = [];
                foreach (\App\AnalyticsEngine\Enums\Dataset::cases() as $dataset) {
                    $buffers[$dataset->value] = array_intersect_key($this->buffer->stats($dataset), array_flip(['length', 'dead', 'shed_total', 'last_stored_at']));
                }

                return $buffers;
            }, null),
        ];
    }

    /** @param string[] $groups @return array<int, array<string, int>> bucket start => counters of the groups, both stores combined */
    private function series(array $groups, AnalyticsScope $scope, TimeRange $range): array
    {
        $plan = SourcePlan::forCounters($range, $scope, $this->epoch);
        $series = [];
        if ($plan->usesLive()) {
            $wanted = array_flip(array_merge(...array_map(Measures::of(...), $groups)));
            $live = $this->live(fn () => $this->live->counters($scope, $range->bucket, $range->starts($plan->boundary)), null);
            if ($live === null) {
                $plan = SourcePlan::historicalOnly($range);
            } else {
                $series = array_map(static fn ($counts) => array_intersect_key($counts, $wanted), $live);
            }
        }
        if ($plan->usesHistory()) {
            foreach ($groups as $group) {
                $stored = $this->stored(fn () => $this->history->counters($group, $scope, $range->from, $plan->boundary, $range->bucket), []);
                foreach ($stored as $start => $counts) {
                    $series[$start] = Measures::add($series[$start] ?? [], $counts);
                }
            }
        }
        $this->explain('series', $plan);

        return $series;
    }

    /** @return array<string, array<string, int>> */
    private function breakdown(string $dimension, AnalyticsScope $scope, TimeRange $range): array
    {
        $plan = SourcePlan::forBreakdown($range, $this->epoch);
        $members = [];
        if ($plan->usesLive()) {
            $live = $this->live(fn () => $this->live->breakdown($dimension, $scope, $plan->range->starts($plan->boundary)), null);
            if ($live === null) {
                $plan = SourcePlan::historicalOnly($plan->range);
            } else {
                $members = $live;
            }
        }
        if ($plan->usesHistory()) {
            foreach ($this->stored(fn () => $this->history->breakdown($dimension, $scope, $plan->range->from, $plan->boundary), []) as $member => $measures) {
                $members[$member] = Measures::add($members[$member] ?? [], $measures);
            }
        }
        $this->explain('breakdown', $plan);

        return $members;
    }

    private function explain(string $part, SourcePlan $plan): void
    {
        $this->sources[$part] = array_filter([
            self::CLICKHOUSE => $plan->usesHistory() ? ['from' => TimeRange::iso($plan->range->from), 'to' => TimeRange::iso($plan->boundary)] : null,
            self::REDIS => $plan->usesLive() ? ['from' => TimeRange::iso($plan->boundary), 'to' => TimeRange::iso($plan->range->to)] : null,
        ]);
        if ($plan->usesHistory()) {
            // Events received before the boundary that still wait for ClickHouse are missing from the sum.
            $pending = $this->live(fn () => $this->buffer->oldestPendingAt(), null);
            $this->complete = $this->complete && ($pending === null || $pending >= min($plan->boundary, Carbon::now()->getTimestamp() - 60));
        }
    }

    /** @return array<int, int>|null */
    private function active(AnalyticsScope $scope, string $filter = 'all'): ?array
    {
        return $this->live(fn () => $this->live->activeUsers($scope, $filter), null);
    }

    private function http(array $c, string $prefix = 'http_'): array
    {
        $total = $c[$prefix . 'total'] ?? 0;
        $figures = [
            'requests' => $total,
            'client_errors' => $c[$prefix . '4xx'] ?? 0,
            'server_errors' => $c[$prefix . '5xx'] ?? 0,
            'error_rate' => Measures::percent($c[$prefix . '5xx'] ?? 0, $total),
            'average_ms' => Measures::averageMs($c[$prefix . 'us'] ?? 0, $total),
        ];

        return $prefix === '' ? $figures : $figures + $this->percentiles(Measures::histogram($c));
    }

    private function percentiles(array $histogram): array
    {
        return [
            'p50_ms' => LatencyHistogram::percentile($histogram, 0.5),
            'p95_ms' => LatencyHistogram::percentile($histogram, 0.95),
            'p99_ms' => LatencyHistogram::percentile($histogram, 0.99),
        ];
    }

    /** "delivered" is null, not 0, without reports: no provider in use sends any, so it is unknown. */
    private function notification(array $c, string $prefix): array
    {
        return ['delivered' => ($c[$prefix . 'delivered'] ?? 0) ?: null] + self::only($c, $prefix, Measures::NOTIFICATION_EVENTS);
    }

    private function job(array $c, string $prefix): array
    {
        $ended = array_sum(array_map(static fn ($name) => $c[$prefix . $name] ?? 0, ['completed', 'failed', 'retried', 'timed_out']));

        return self::only($c, $prefix, Measures::JOB_EVENTS) + [
            'failure_rate' => Measures::percent($c[$prefix . 'failed'] ?? 0, ($c[$prefix . 'completed'] ?? 0) + ($c[$prefix . 'failed'] ?? 0)),
            'average_ms' => Measures::averageMs($c[$prefix . 'us'] ?? 0, $ended),
            'average_wait_ms' => Measures::averageMs($c[$prefix . 'wait_us'] ?? 0, $c[$prefix . 'started'] ?? 0),
        ];
    }

    /** @param callable(array): array $shape */
    private function points(array $series, TimeRange $range, callable $shape): array
    {
        return array_map(static fn ($start) => ['at' => TimeRange::iso($start)] + $shape($series[$start] ?? []), $range->starts());
    }

    /**
     * The members with the most $orderBy (null: the most of everything), then "other".
     *
     * @param callable(array): array $shape
     */
    private function rows(array $members, string $label, callable $shape, ?string $orderBy, int $limit): array
    {
        $weight = static fn (array $counts) => $orderBy === null ? array_sum($counts) : ($counts[$orderBy] ?? 0);
        $other = $members[LiveKeys::OTHER] ?? null;
        unset($members[LiveKeys::OTHER]);
        uasort($members, static fn ($a, $b) => $weight($b) <=> $weight($a));
        $members = array_slice($members, 0, $limit, true);
        if ($other !== null) {
            $members['other'] = $other;
        }

        return array_map(static fn ($name, $counts) => [$label => (string) $name] + $shape($counts), array_keys($members), $members);
    }

    private static function only(array $counts, string $prefix, array $names): array
    {
        return array_combine($names, array_map(static fn ($name) => $counts[$prefix . $name] ?? 0, $names));
    }

    /** @param array<array<string, int>> $series */
    private static function sum(array $series): array
    {
        return array_reduce($series, Measures::add(...), []);
    }

    private function live(callable $read, mixed $default): mixed
    {
        return $this->attempt(self::REDIS, $read, $default);
    }

    private function stored(callable $read, mixed $default): mixed
    {
        return $this->attempt(self::CLICKHOUSE, $read, $default);
    }

    /** One failure is enough: the rest of the report does not wait for a store that is down. */
    private function attempt(string $store, callable $read, mixed $default): mixed
    {
        if (isset($this->down[$store])) {
            return $default;
        }
        try {
            return $read();
        } catch (Throwable $e) {
            $this->down[$store] = true;
            if ($store === self::REDIS) {
                $this->breaker->trip();
            }
            Log::warning('An analytics store could not be read.', ['store' => $store, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);

            return $default;
        }
    }
}
