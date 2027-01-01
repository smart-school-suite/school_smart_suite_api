<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Live\LatencyHistogram;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Monitoring\Metrics;
use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\ClickHouseBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use App\Constant\System\Guards;
use App\Models\School;
use App\Models\Schoolbranches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RedisException;
use Throwable;

/**
 * Builds the reports. Reads recent time from the live counters in Redis and
 * older time from ClickHouse, as SourcePlan divides them, and adds to the latter
 * the events that still wait to be stored (PendingEvents).
 *
 * Whatever is missing is said in "meta", with a reason; a time nobody can answer
 * for is null, never 0.
 *
 * Does not check access: only AnalyticsQueryService and the publisher call it.
 */
class AnalyticsReader
{
    private const REDIS = 'redis';
    private const CLICKHOUSE = 'clickhouse';

    // Reasons a report is not complete (docs/analytics-api.md).
    public const REDIS_UNAVAILABLE = 'redis_unavailable';
    public const CLICKHOUSE_UNAVAILABLE = 'clickhouse_unavailable';
    public const PENDING_NOT_INCLUDED = 'pending_not_included';
    public const USERS_WITHOUT_PENDING = 'distinct_users_without_pending';
    public const ACTIVE_USERS_RECENT = 'active_users_counted_recently';
    public const REJECTED_EVENTS = 'rejected_events_waiting';
    public const EVENTS_LOST = 'events_lost';
    public const POSSIBLE_GAP = 'possible_gap';
    public const STORES_CHANGING = 'stores_changing';

    /** @var array<string, true> stores that failed while building this report */
    private array $down = [];
    /** @var array<string, array> which store covered which part */
    private array $sources = [];
    /** @var array<string, true> */
    private array $reasons = [];
    /** @var array<string, int> dataset => end of the part ClickHouse answers for (0: none) */
    private array $past = [];
    private ?LiveEpoch $epoch = null;
    private ?int $pending = 0;
    private bool $answered = false;

    public function __construct(
        private readonly LiveRepository $live,
        private readonly HistoryRepository $history,
        private readonly PendingEvents $waiting,
        private readonly LossReport $losses,
        private readonly EventBuffer $buffer,
        private readonly CircuitBreaker $breaker,
        private readonly ClickHouseBreaker $clickhouseBreaker,
        private readonly RecordingGuard $guard,
        private readonly Metrics $metrics,
    ) {}

    /** @throws ReportUnavailable */
    public function report(Report $report, AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        return $this->guard->silently(function () use ($report, $scope, $range, $limit) {
            $started = hrtime(true);
            try {
                $data = $this->build($report, $scope, $range, $limit, true);
            } catch (LiveCountersLost) {
                // That ended the damaged epoch, so this reads the same time from the other sources.
                $data = $this->build($report, $scope, $range, $limit, false);
            }
            if (! isset($this->down[self::REDIS])) {
                $this->metrics->add(['reads' => 1, 'read_ms' => (int) ((hrtime(true) - $started) / 1e6), 'reads_incomplete' => (int) ! $data['meta']['complete']]);
            }

            return $data;
        });
    }

    private function build(Report $report, AnalyticsScope $scope, TimeRange $range, int $limit, bool $useLive): array
    {
        $this->down = $this->sources = $this->reasons = $this->past = [];
        $this->pending = 0;
        $this->answered = false;
        if ($this->breaker->open()) {
            $this->down[self::REDIS] = true;
        }
        if ($this->clickhouseBreaker->open()) {
            $this->down[self::CLICKHOUSE] = true;
        }
        $this->epoch = $this->live(fn () => $this->live->epoch(), null);
        if (! isset($this->down[self::REDIS])) {
            $this->breaker->reset();
        }
        if (! $useLive) {
            $this->epoch = null;
        }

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
        if (! $this->answered || ($report === Report::Realtime && isset($this->down[self::REDIS]))) {
            throw new ReportUnavailable('Analytics data cannot be read at the moment.');
        }

        return $data + ['meta' => $this->meta($scope, $range)];
    }

    /** How far the report can be relied on. The same for every report. */
    private function meta(AnalyticsScope $scope, TimeRange $range): array
    {
        foreach ([self::REDIS => self::REDIS_UNAVAILABLE, self::CLICKHOUSE => self::CLICKHOUSE_UNAVAILABLE] as $store => $reason) {
            if (isset($this->down[$store])) {
                $this->reasons[$reason] = true;
            }
        }

        $lost = 0;
        foreach ($this->losses->all(isset($this->down[self::REDIS]), isset($this->down[self::CLICKHOUSE])) as $loss) {
            $past = $loss['dataset'] === LossLedger::ANY_DATASET ? ($this->past === [] ? null : max($this->past)) : ($this->past[$loss['dataset']] ?? null);
            if ($past === null || $loss['hour'] + 3600 <= $range->from || $loss['hour'] >= $range->to) {
                continue;
            }
            // Shed events were counted live: they are missing only from what ClickHouse answers.
            if ($loss['reason'] === LossLedger::SHED && $loss['hour'] >= $past) {
                continue;
            }
            $lost += $loss['events'];
            $this->reasons[$loss['events'] > 0 ? self::EVENTS_LOST : self::POSSIBLE_GAP] = true;
        }

        $storedAt = $oldest = null;
        if (! isset($this->down[self::REDIS])) {
            foreach (array_keys($this->past) as $name) {
                $stats = $this->live(fn () => $this->buffer->stats(Dataset::from($name)), []);
                $storedAt = max($storedAt ?? 0, $stats['last_stored_at'] ?? 0) ?: null;
                $oldest = ($stats['oldest_at'] ?? null) === null ? $oldest : min($oldest ?? INF, $stats['oldest_at']);
                if (($stats['dead'] ?? 0) > 0 && $this->past[$name] > $range->from) {
                    $this->reasons[self::REJECTED_EVENTS] = true;
                }
            }
        }

        return [
            'complete' => $this->reasons === [],
            'degraded' => $this->down !== [],
            'reasons' => array_keys($this->reasons),
            'unavailable' => array_keys($this->down),
            'sources' => $this->sources,
            // Events added from the buffer because ClickHouse does not have them yet. Null: unknown.
            'pending_events' => isset($this->down[self::REDIS]) ? null : $this->pending,
            // The whole platform's, so for the platform's administrators only.
            'lost_events' => $scope->level === AnalyticsScope::PLATFORM ? $lost : null,
            'last_ingested_at' => $storedAt === null ? null : TimeRange::iso($storedAt),
            // How long the oldest event has been waiting for ClickHouse.
            'processing_delay_seconds' => isset($this->down[self::REDIS]) ? null : ($oldest === null ? 0 : (int) max(0, Carbon::now()->getTimestamp() - $oldest)),
            'generated_at' => TimeRange::iso(Carbon::now()->getTimestamp()),
        ];
    }

    private function overview(AnalyticsScope $scope, TimeRange $range): array
    {
        $http = $this->series(['http'], $scope, $range);
        // The other measures are only shown as totals.
        $other = $this->series(['events', 'errors', 'jobs', 'notifications', 'scheduler'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => self::total($http, fn ($c) => $this->http($c)) + self::total($other, fn ($totals) => [
                'events' => $totals['events'] ?? 0,
                'errors' => $totals['errors'] ?? 0,
                'jobs' => $this->job($totals, 'job_'),
                'notifications' => $this->notification($totals, 'notification_'),
                'timetable_runs' => self::only($totals, 'scheduler_', Measures::SCHEDULER_EVENTS),
            ]) + ['active_users' => $this->active($scope)],
            'series' => $this->points($http, $range, fn ($counts) => $this->http($counts)),
        ];
    }

    /** The last minutes and today. What a dashboard loads first, and again whenever its Ably channel says so. */
    private function realtime(AnalyticsScope $scope): array
    {
        $now = Carbon::now()->getTimestamp();
        $minute = Bucket::Minute->floor($now);
        $groups = ['http', 'events', 'errors', 'jobs'];
        $recent = $this->series($groups, $scope, TimeRange::between($minute - 14 * 60, $minute + 60, Bucket::Minute));
        ksort($recent);
        $today = $this->series($groups, $scope, TimeRange::between(Bucket::Day->floor($now), $now + 1, Bucket::Hour));
        $endpoints = $this->breakdown('endpoints', $scope, TimeRange::between($now, $now + 1, Bucket::Hour));

        // Whole seconds that have passed; the current one is still counting.
        $perSecond = null;
        if (Bucket::Second->keptFor($scope->level)) {
            if ($this->epoch !== null && $this->epoch->startedAt < $now - 60) {
                $perSecond = $this->live(fn () => round(array_sum(array_column($this->live->counters($this->epoch, $scope, Bucket::Second, range($now - 60, $now - 1)), 'http_total')) / 60, 2), null);
            }
        } else {
            $perSecond = round((self::sum(array_slice($recent, -6, 5, true))['http_total'] ?? 0) / 300, 2);
        }

        return [
            // Grows with every snapshot: a client ignores an update with a lower one than it has.
            'seq' => Carbon::now()->getTimestampMs(),
            'requests_per_second' => $perSecond,
            'active_users' => $this->active($scope),
            'last_5_minutes' => self::total(array_slice($recent, -5, null, true), fn ($c) => $this->http($c) + ['events' => $c['events'] ?? 0, 'errors' => $c['errors'] ?? 0, 'jobs_failed' => $c['job_failed'] ?? 0]),
            'today' => self::total($today, fn ($c) => $this->http($c) + ['events' => $c['events'] ?? 0, 'errors' => $c['errors'] ?? 0]),
            'requests_per_minute' => $this->points($recent, TimeRange::between($minute - 14 * 60, $minute + 60, Bucket::Minute), static fn ($c) => ['requests' => $c['http_total'] ?? 0, 'errors' => $c['http_5xx'] ?? 0]),
            'top_endpoints_this_hour' => $this->rows($endpoints, 'endpoint', fn ($counts) => $this->http($counts, ''), 'total', 5),
        ];
    }

    private function requests(AnalyticsScope $scope, TimeRange $range): array
    {
        $series = $this->series(['http'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => self::total($series, fn ($c) => $this->http($c)),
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
        $plan = SourcePlan::make($days, Bucket::Day->liveTtl(), $this->epoch?->startedAt);
        $daily = $distinct = null;
        if (! $plan->usesHistory()) {
            $starts = $days->starts();
            [$daily, $distinct] = $this->live(fn () => [
                array_combine($starts, array_map(fn ($day) => $this->live->uniqueUsers($this->epoch, $scope, [$day]), $starts)),
                $this->live->uniqueUsers($this->epoch, $scope, $starts),
            ], [null, null]);
        }
        $source = self::REDIS;
        if ($daily === null) {
            $source = self::CLICKHOUSE;
            [$daily, $distinct] = $this->stored(fn () => [
                $this->history->uniqueUsers($scope, $days->from, $days->to, true),
                $this->history->uniqueUsers($scope, $days->from, $days->to, false)[0] ?? 0,
            ], [null, null]);
            if ($this->live(fn () => $this->waiting->find(Dataset::HttpRequests, $scope, $days->from, $days->to), null) !== []) {
                $this->reasons[self::USERS_WITHOUT_PENDING] = true;
            }
        }
        $this->answered = $this->answered || $daily !== null;
        $this->past[Dataset::HttpRequests->value] = $source === self::CLICKHOUSE ? $days->to : 0;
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
            'totals' => self::total($series, static fn ($c) => ['events' => $c['events'] ?? 0]),
            'series' => $this->points($series, $range, static fn ($c) => ['events' => $c['events'] ?? 0]),
            'by_event' => $this->rows($this->breakdown('features', $scope, $range), 'event', static fn ($c) => ['events' => $c['total'] ?? 0], 'total', $limit),
        ];
    }

    private function errors(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $series = $this->series(['errors'], $scope, $range);

        return [
            'range' => $range->toArray(),
            'totals' => self::total($series, static fn ($c) => ['errors' => $c['errors'] ?? 0]),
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
            'totals' => self::total($series, fn ($c) => $this->job($c, 'job_')),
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
            'totals' => self::total($series, static fn ($c) => $shape($c, 'notification_')),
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
            'totals' => self::total($series, static fn ($c) => $shape($c, 'scheduler_')),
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
            'totals' => self::total($series, $shape),
            'series' => $this->points($series, $range, $shape),
            'by_connection' => $this->rows($this->breakdown('database', $scope, $range), 'connection', $shape, 'db_queries', $limit),
            'slow_queries' => $this->stored(fn () => $this->history->slowQueries($range->from, $range->to, $limit), null),
        ];
    }

    private function system(AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        return [
            'range' => $range->in(Bucket::Hour)->toArray(),
            'gauges' => $this->live(function () {
                $gauges = $this->live->gauges();
                $this->answered = true;

                return $gauges;
            }, null),
            'metrics' => $this->rows($this->breakdown('metrics', $scope, $range), 'metric', static fn ($c) => [
                'count' => $c['total'] ?? 0, 'average_ms' => isset($c['us']) && $c['us'] > 0 ? Measures::averageMs($c['us'], $c['total'] ?? 0) : null,
            ], 'total', $limit),
            'buffers' => $this->live(function () {
                $buffers = [];
                foreach (Dataset::cases() as $dataset) {
                    $buffers[$dataset->value] = array_intersect_key($this->buffer->stats($dataset), array_flip(['length', 'dead', 'shed_total', 'last_stored_at']));
                }

                return $buffers;
            }, null),
        ];
    }

    /**
     * @param string[] $groups
     * @return array<int, array<string, int>|null> bucket start => counters of the groups, all sources together; null: unknown
     */
    private function series(array $groups, AnalyticsScope $scope, TimeRange $range): array
    {
        $plan = SourcePlan::forCounters($range, $scope, $this->epoch?->startedAt);
        $wanted = array_flip(array_merge(...array_map(Measures::of(...), $groups)));
        $series = [];
        if ($plan->usesLive()) {
            $live = $this->live(fn () => $this->live->counters($this->epoch, $scope, $range->bucket, $range->starts($plan->boundary)), null);
            if ($live === null) {
                $plan = SourcePlan::historicalOnly($range);
            } else {
                $series = array_map(static fn ($counts) => array_intersect_key($counts, $wanted), $live);
                $this->answered = true;
            }
        }
        if ($plan->usesHistory()) {
            foreach ($groups as $group) {
                [$stored, $events] = $this->past(Measures::dataset($group), $scope, $range->from, $plan->boundary,
                    fn () => $this->history->counters($group, $scope, $range->from, $plan->boundary, $range->bucket));
                if ($stored === null) {
                    // Nobody knows this part: no zeros.
                    $series = array_fill_keys($range->starts(null, $plan->boundary), null) + $series;
                    break;
                }
                foreach ([$stored, $this->waiting->counters($events, $range->bucket, $wanted)] as $part) {
                    foreach ($part as $start => $counts) {
                        $series[$start] = Measures::add($series[$start] ?? [], $counts);
                    }
                }
            }
        }
        $this->explain('series', $plan, array_map(Measures::dataset(...), $groups));

        return $series;
    }

    /** @return array<string, array<string, int>> */
    private function breakdown(string $dimension, AnalyticsScope $scope, TimeRange $range): array
    {
        $plan = SourcePlan::forBreakdown($range, $this->epoch?->startedAt);
        $dataset = Measures::datasetOfDimension($dimension);
        $members = [];
        if ($plan->usesLive()) {
            $live = $this->live(fn () => $this->live->breakdown($this->epoch, $dimension, $scope, $plan->range->starts($plan->boundary)), null);
            if ($live === null) {
                $plan = SourcePlan::historicalOnly($plan->range);
            } else {
                $members = $live;
                $this->answered = true;
            }
        }
        if ($plan->usesHistory()) {
            [$stored, $events] = $this->past($dataset, $scope, $plan->range->from, $plan->boundary,
                fn () => $this->history->breakdown($dimension, $scope, $plan->range->from, $plan->boundary));
            foreach ([$stored ?? [], $this->waiting->breakdown($events, $dimension, $scope)] as $part) {
                foreach ($part as $member => $measures) {
                    $members[$member] = Measures::add($members[$member] ?? [], $measures);
                }
            }
        }
        $this->explain('breakdown', $plan, [$dataset]);

        return $members;
    }

    /**
     * One picture of what ClickHouse has and what still waits. A batch may be
     * stored while we look: then look again.
     *
     * @param callable(): array $query
     * @return array{?array, AnalyticsEvent[]} what the query gave (null: ClickHouse is down), events to add
     */
    private function past(Dataset $dataset, AnalyticsScope $scope, int $from, int $before, callable $query): array
    {
        $events = isset($this->down[self::CLICKHOUSE]) ? [] : $this->live(fn () => $this->waiting->find($dataset, $scope, $from, $before), []);
        if ($events === null) {
            $this->reasons[self::PENDING_NOT_INCLUDED] = true;
            $this->pending = null;
            $events = [];
        }

        $found = null;
        for ($i = 0; $i < 3; $i++) {
            $stored = $this->stored($query, null);
            $now = $events === [] || $stored === null ? [] : $this->stored(fn () => $this->waiting->stored($dataset, $events), null);
            if ($stored === null || $now === null) {
                return [null, []];
            }
            if ($now === [] || $now === $found) {
                $found = $now;
                break;
            }
            [$found, $changing] = [$now, $i === 2];
            if ($changing) {
                $this->reasons[self::STORES_CHANGING] = true;
            }
        }
        $this->answered = true;
        $events = array_diff_key($events, array_flip($found ?? []));
        if ($this->pending !== null) {
            $this->pending = max($this->pending, count($events));
        }

        return [$stored, $events];
    }

    /** @param Dataset[] $datasets */
    private function explain(string $part, SourcePlan $plan, array $datasets): void
    {
        $this->sources[$part] = array_filter([
            self::CLICKHOUSE => $plan->usesHistory() ? ['from' => TimeRange::iso($plan->range->from), 'to' => TimeRange::iso($plan->boundary)] : null,
            self::REDIS => $plan->usesLive() ? ['from' => TimeRange::iso($plan->boundary), 'to' => TimeRange::iso($plan->range->to)] : null,
        ]);
        foreach ($datasets as $dataset) {
            $this->past[$dataset->value] = max($this->past[$dataset->value] ?? 0, $plan->usesHistory() ? $plan->boundary : 0);
        }
    }

    /** @return array<int, int>|null */
    private function active(AnalyticsScope $scope, string $filter = 'all'): ?array
    {
        $since = $this->live(fn () => $this->live->activeUsersSince(), null);
        if ($since === null) {
            $this->reasons[self::ACTIVE_USERS_RECENT] = true;

            return null;
        }
        if ($since > Carbon::now()->getTimestamp() - 60 * max(config('analytics.active_users.windows'))) {
            $this->reasons[self::ACTIVE_USERS_RECENT] = true;
        }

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
        return array_map(static fn ($start) => ['at' => TimeRange::iso($start)]
            + (array_key_exists($start, $series) && $series[$start] === null ? self::unknown($shape([])) : $shape($series[$start] ?? [])), $range->starts());
    }

    /**
     * The sum of what is known; null figures when nothing is.
     *
     * @param array<array<string, int>|null> $series @param callable(array): array $shape
     */
    private static function total(array $series, callable $shape): array
    {
        $known = array_filter($series, static fn ($counts) => $counts !== null);

        return $known === [] && $series !== [] ? self::unknown($shape([])) : $shape(self::sum($known));
    }

    private static function unknown(array $figures): array
    {
        return array_map(static fn ($figure) => is_array($figure) ? self::unknown($figure) : null, $figures);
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

    /** @param array<array<string, int>|null> $series */
    private static function sum(array $series): array
    {
        return array_reduce(array_filter($series), Measures::add(...), []);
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
            $result = $read();
            if ($store === self::CLICKHOUSE) {
                $this->clickhouseBreaker->reset();
            }

            return $result;
        } catch (LiveCountersLost $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->down[$store] = true;
            // Only a server that does not answer is left alone for a while.
            if ($e instanceof RedisException) {
                $this->breaker->trip();
            } elseif ($e instanceof StoreUnavailable && ! $e->concernsTable()) {
                $this->clickhouseBreaker->trip();
            }
            Log::warning('An analytics store could not be read.', ['store' => $store, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);

            return $default;
        }
    }
}
