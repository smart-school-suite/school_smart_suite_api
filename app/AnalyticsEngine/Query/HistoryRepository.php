<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Live\LatencyHistogram;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Support\RecordingGuard;
use ClickHouse\Laravel\Connection;
use InvalidArgumentException;
use Throwable;

/**
 * The same measures from ClickHouse. Every statement is fixed here; callers
 * choose a group, a scope and times, and only those become bindings.
 */
class HistoryRepository
{
    private const MEMBERS = 1000;

    public function __construct(
        private readonly ClickHouseConnection $clickhouse,
        private readonly TenantDirectory $tenants,
        private readonly RecordingGuard $guard,
    ) {}

    /** @return array<int, array<string, int>> bucket start => counters */
    public function counters(string $group, AnalyticsScope $scope, int $from, int $to, Bucket $bucket): array
    {
        $hourly = $bucket->seconds() >= 3600;
        [$table, $select] = match ($group) {
            'http' => $hourly ? ['http_requests_hourly', self::httpHourly('http_', 'http_lat_')] : ['http_requests', self::httpRaw()],
            'events' => $hourly ? ['application_events_hourly', ['events' => 'sum(t.events)']] : ['application_events', ['events' => 'count()']],
            'errors' => ['application_errors', ['errors' => 'count()']],
            'jobs' => ['background_jobs', self::names('job', 'job_', Measures::JOB_EVENTS) + ['job_us' => self::micros('duration_ms'), 'job_wait_us' => self::micros('wait_ms')]],
            'notifications' => ['notification_events', self::names('notification', 'notification_', Measures::NOTIFICATION_EVENTS)],
            'scheduler' => ['scheduler_events', self::names('scheduler', 'scheduler_', Measures::SCHEDULER_EVENTS) + ['scheduler_us' => self::micros('duration_ms')]],
            'database' => ['database_metrics', self::database()],
        };
        [$where, $bindings, $time] = $this->where($table, $scope, $from, $to);
        $seconds = $bucket->seconds();
        $rows = $this->select($scope, "SELECT intDiv(toUnixTimestamp(t.{$time}), {$seconds}) * {$seconds} AS bucket_start, " . self::columns($select) . " FROM {$table} AS t{$this->once($table)} WHERE {$where} GROUP BY bucket_start ORDER BY bucket_start", $bindings);

        $series = [];
        foreach ($rows as $row) {
            $start = (int) $row['bucket_start'];
            unset($row['bucket_start']);
            $series[$start] = array_map('intval', $row);
        }

        return $series;
    }

    /** @return array<string, array<string, int>> member => measures, the largest first */
    public function breakdown(string $dimension, AnalyticsScope $scope, int $from, int $to): array
    {
        $http = ['total' => 'sum(t.requests)', '4xx' => 'sumIf(t.requests, t.status >= 400 AND t.status < 500)', '5xx' => 'sumIf(t.requests, t.status >= 500)', 'us' => 'sum(t.duration_us)'];
        [$table, $member, $select] = match ($dimension) {
            'endpoints' => ['http_requests_hourly', "concat(t.method, ' ', t.route)", $http],
            'statuses' => ['http_requests_hourly', 'toString(t.status)', ['total' => 'sum(t.requests)']],
            'applications' => ['http_requests_hourly', "if(t.application = '', 'unknown', t.application)", $http],
            'tenants' => ['http_requests_hourly', 't.tenant_id', $http],
            'branches' => ['http_requests_hourly', 't.school_branch_id', $http],
            'features' => ['application_events_hourly', 't.event_name', ['total' => 'sum(t.events)']],
            'errors' => ['application_errors', 't.exception', ['total' => 'count()']],
            'jobs' => ['background_jobs', 't.job', self::names('job', '', Measures::JOB_EVENTS) + ['us' => self::micros('duration_ms'), 'wait_us' => self::micros('wait_ms')]],
            'notifications' => ['notification_events', "if(t.channel = '', 'unknown', t.channel)", self::names('notification', '', Measures::NOTIFICATION_EVENTS)],
            'scheduler' => ['scheduler_events', "if(t.engine = '', 'unknown', t.engine)", self::names('scheduler', '', Measures::SCHEDULER_EVENTS) + ['us' => self::micros('duration_ms')]],
            'database' => ['database_metrics', "if(t.connection = '', 'unknown', t.connection)", self::database()],
            'metrics' => ['system_metrics', "if(empty(t.labels), t.event_name, concat(t.event_name, '{', arrayStringConcat(arraySort(arrayMap((k, v) -> concat(k, '=', v), mapKeys(t.labels), mapValues(t.labels))), ','), '}'))", [
                'total' => "sumIf(toUInt64(round(greatest(t.value, 0))), t.kind = 'counter') + countIf(t.kind = 'timing')", 'us' => "sumIf(toUInt64(round(greatest(t.value, 0) * 1000)), t.kind = 'timing')",
            ]],
            default => throw new InvalidArgumentException("Unknown dimension [{$dimension}]."),
        };
        [$where, $bindings] = $this->where($table, $scope, $from, $to);
        $where .= match ($dimension) {
            'tenants' => " AND t.tenant_id != ''",
            'branches' => " AND t.school_branch_id != ''",
            'metrics' => " AND t.kind != 'gauge'",
            default => '',
        };
        $rows = $this->select($scope, "SELECT {$member} AS member, " . self::columns($select) . " FROM {$table} AS t{$this->once($table)} WHERE {$where} GROUP BY member ORDER BY " . (isset($select['total']) ? '`total`' : 'count()') . ' DESC LIMIT ' . self::MEMBERS, $bindings);

        $members = [];
        foreach ($rows as $row) {
            $name = (string) $row['member'];
            unset($row['member']);
            $members[$name] = array_map('intval', $row);
        }

        return $members;
    }

    /** @param string[] $endpoints "GET /api/..." @return array<string, array<int, int>> endpoint => latency histogram */
    public function endpointLatency(AnalyticsScope $scope, array $endpoints, int $from, int $to): array
    {
        if ($endpoints === []) {
            return [];
        }
        [$where, $bindings] = $this->where('http_requests_hourly', $scope, $from, $to);
        $select = array_filter(self::httpHourly('', 'lat_'), static fn ($name) => str_starts_with($name, 'lat_'), ARRAY_FILTER_USE_KEY);
        $rows = $this->select(
            $scope,
            "SELECT concat(t.method, ' ', t.route) AS member, " . self::columns($select) . " FROM http_requests_hourly AS t WHERE {$where} AND member IN (" . implode(', ', array_fill(0, count($endpoints), '?')) . ') GROUP BY member',
            [...$bindings, ...$endpoints],
        );

        return array_map(static fn ($row) => Measures::histogram(array_map('intval', array_diff_key($row, ['member' => 1])), 'lat_'), array_column($rows, null, 'member'));
    }

    /** Distinct users, per day (null: over the whole period). @return array<int, int> */
    public function uniqueUsers(AnalyticsScope $scope, int $from, int $to, bool $daily): array
    {
        [$where, $bindings] = $this->where('http_requests_hourly', $scope, $from, $to);
        $bucket = $daily ? 'intDiv(toUnixTimestamp(t.hour), 86400) * 86400' : '0';

        return array_map('intval', array_column($this->select($scope, "SELECT {$bucket} AS bucket_start, uniqMerge(t.users) AS unique_users FROM http_requests_hourly AS t WHERE {$where} GROUP BY bucket_start ORDER BY bucket_start", $bindings), 'unique_users', 'bucket_start'));
    }

    /** Errors grouped by where they were raised. Counts affected users, never names them. */
    public function errorGroups(AnalyticsScope $scope, int $from, int $to, int $limit): array
    {
        [$where, $bindings] = $this->where('application_errors', $scope, $from, $to);

        return array_map(static fn ($row) => [
            'fingerprint' => $row['fingerprint'], 'exception' => $row['last_exception'], 'location' => $row['last_location'], 'origin' => $row['last_origin'],
            'count' => (int) $row['occurrences'], 'affected_users' => (int) $row['affected_users'],
            'first_seen' => TimeRange::iso((int) $row['first_seen']), 'last_seen' => TimeRange::iso((int) $row['last_seen']),
        ], $this->select($scope, 'SELECT t.fingerprint AS fingerprint, any(t.exception) AS last_exception, argMax(t.location, t.occurred_at) AS last_location, argMax(t.origin, t.occurred_at) AS last_origin,
            count() AS occurrences, uniqIf(t.user_id, t.user_id != \'\') AS affected_users, toUnixTimestamp(min(t.occurred_at)) AS first_seen, toUnixTimestamp(max(t.occurred_at)) AS last_seen
            FROM application_errors AS t FINAL WHERE ' . $where . ' GROUP BY fingerprint ORDER BY occurrences DESC LIMIT ' . $limit, $bindings));
    }

    public function slowQueries(int $from, int $to, int $limit): array
    {
        [$where, $bindings] = $this->where('database_metrics', AnalyticsScope::platform(), $from, $to);

        return array_map(static fn ($row) => [
            'fingerprint' => $row['fingerprint'], 'statement' => $row['last_statement'], 'connection' => $row['last_connection'], 'origin' => $row['last_origin'],
            'count' => (int) $row['occurrences'], 'average_ms' => round((float) $row['average_ms'], 1), 'max_ms' => round((float) $row['slowest_ms'], 1),
        ], $this->select(AnalyticsScope::platform(), "SELECT t.fingerprint AS fingerprint, any(t.statement) AS last_statement, any(t.connection) AS last_connection, argMax(t.origin, t.occurred_at) AS last_origin,
            count() AS occurrences, avg(t.duration_ms) AS average_ms, max(t.duration_ms) AS slowest_ms
            FROM database_metrics AS t FINAL WHERE {$where} AND t.event_name = 'database.slow_query' GROUP BY fingerprint ORDER BY sum(t.duration_ms) DESC LIMIT {$limit}", $bindings));
    }

    /** @return array{string, array, string} condition, bindings, time column */
    private function where(string $table, AnalyticsScope $scope, int $from, int $to): array
    {
        $time = str_ends_with($table, '_hourly') ? 'hour' : 'occurred_at';
        $where = "t.{$time} >= toDateTime(?, 'UTC') AND t.{$time} < toDateTime(?, 'UTC')";
        $bindings = [$from, $to];
        if ($scope->level === AnalyticsScope::TENANT) {
            $where .= ' AND t.tenant_id = ?';
            $bindings[] = $scope->id;
        } elseif ($scope->level === AnalyticsScope::BRANCH) {
            $where .= ' AND t.school_branch_id = ?';
            $bindings[] = $scope->id;
            // The tables are sorted by tenant first: naming it avoids a full scan.
            if (($tenant = $this->tenantOf($scope->id)) !== null) {
                $where .= " AND t.tenant_id IN (?, '')";
                $bindings[] = $tenant;
            }
        }

        return [$where, $bindings, $time];
    }

    /** An event stored twice, until ClickHouse merges the two, is read once. Aggregates hold no single events. */
    private function once(string $table): string
    {
        return str_ends_with($table, '_hourly') ? '' : ' FINAL';
    }

    private function select(AnalyticsScope $scope, string $sql, array $bindings): array
    {
        $settings = implode(', ', [
            'max_execution_time = ' . (int) config('analytics.clickhouse.query_max_seconds'),
            'max_memory_usage = ' . (int) config('analytics.clickhouse.query_max_memory_bytes'),
            'max_result_rows = ' . (int) config('analytics.clickhouse.query_max_rows'),
            "result_overflow_mode = 'throw'",
            // Duplicates have the same time, so the same partition.
            'do_not_merge_across_partitions_select_final = 1',
            ...$this->policy($scope),
        ]);

        return $this->guard->silently(fn () => $this->clickhouse->call(
            static fn (Connection $connection) => $connection->select("{$sql} SETTINGS {$settings}", $bindings),
            $this->hasReader() ? 'clickhouse_reader' : null,
        ));
    }

    /** Only makes the statement faster, so the report does without when the database is away. */
    private function tenantOf(string $branch): ?string
    {
        try {
            return $this->tenants->tenantOf($branch);
        } catch (Throwable) {
            return null;
        }
    }

    private function hasReader(): bool
    {
        return (string) config('database.connections.clickhouse_reader.username') !== '';
    }

    /**
     * Names the scope to the row policies of ClickHouse (docs/analytics-operations.md),
     * which then hide all other rows even from a statement without a filter.
     *
     * @return string[]
     */
    private function policy(AnalyticsScope $scope): array
    {
        // Ids are checked by AnalyticsScope: letters, digits and "_.:-".
        return $this->hasReader() ? ["SQL_scope = '{$scope->level}'", "SQL_scope_id = '{$scope->id}'"] : [];
    }

    /** @param array<string, string> $select */
    private static function columns(array $select): string
    {
        return implode(', ', array_map(static fn ($name, $expression) => "{$expression} AS `{$name}`", array_keys($select), $select));
    }

    /** @param string[] $events */
    private static function names(string $category, string $prefix, array $events): array
    {
        $select = [];
        foreach ($events as $event) {
            $select[$prefix . $event] = "countIf(t.event_name = '{$category}.{$event}')";
        }

        return $select;
    }

    private static function micros(string $column): string
    {
        return "sum(toUInt64(round(ifNull(t.{$column}, 0) * 1000)))";
    }

    private static function httpRaw(): array
    {
        $select = ['http_total' => 'count()', 'http_4xx' => 'countIf(t.status >= 400 AND t.status < 500)', 'http_5xx' => 'countIf(t.status >= 500)', 'http_us' => self::micros('duration_ms')];
        foreach (range(0, count(LatencyHistogram::BOUNDS)) as $i) {
            $select["http_lat_{$i}"] = "countIf(t.latency_bucket = {$i})";
        }

        return $select;
    }

    private static function httpHourly(string $prefix, string $latency): array
    {
        $select = ["{$prefix}total" => 'sum(t.requests)', "{$prefix}4xx" => 'sumIf(t.requests, t.status >= 400 AND t.status < 500)', "{$prefix}5xx" => 'sumIf(t.requests, t.status >= 500)', "{$prefix}us" => 'sum(t.duration_us)'];
        foreach (range(0, count(LatencyHistogram::BOUNDS)) as $i) {
            $select[$latency . $i] = "sum(t.latency[{$i}])";
        }

        return $select;
    }

    private static function database(): array
    {
        return [
            'db_queries' => 'sum(t.query_count)', 'db_us' => "sumIf(toUInt64(round(t.duration_ms * 1000)), t.event_name = 'database.summary')",
            'db_slow' => 'sum(t.slow_count)', 'db_errors' => "countIf(t.event_name = 'database.error')",
        ];
    }
}
