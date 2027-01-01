<?php

namespace App\AnalyticsEngine\Monitoring;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Query\LossReport;
use App\AnalyticsEngine\Query\TimeRange;
use App\AnalyticsEngine\Reliability\Outbox;
use App\AnalyticsEngine\Storage\SchemaInstaller;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use Throwable;

/**
 * The state of the whole engine: checks against the thresholds in config
 * analytics.health, and the figures behind them. Holds no analytics and no
 * names of schools, users or events.
 */
class HealthReport
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const CRITICAL = 'critical';
    private const ORDER = [self::OK => 0, self::WARNING => 1, self::CRITICAL => 2];

    private array $checks = [];
    private array $metrics = [];

    public function __construct(
        private readonly EventBuffer $buffer,
        private readonly AnalyticsRedis $redis,
        private readonly Metrics $counters,
        private readonly Outbox $outbox,
        private readonly LossReport $losses,
        private readonly SchemaInstaller $schema,
        private readonly CircuitBreaker $breaker,
        private readonly RecordingGuard $guard,
    ) {}

    /** @return array{status: string, checks: array, metrics: array, generated_at: string} */
    public function collect(): array
    {
        return $this->guard->silently(function () {
            $this->checks = $this->metrics = [];
            $redis = $this->part('redis', $this->redis(...));
            $clickhouse = $this->part('clickhouse', $this->clickhouse(...));
            if ($redis) {
                $this->part('buffers', $this->buffers(...));
                $this->part('workers', $this->workers(...));
                $this->part('reports', $this->reports(...));
            }
            $this->part('outbox', $this->outbox(...));
            $this->part('losses', fn () => $this->lossesOf($redis, $clickhouse));

            $status = array_reduce($this->checks, static fn ($worst, $check) => self::ORDER[$check['status']] > self::ORDER[$worst] ? $check['status'] : $worst, self::OK);

            return ['status' => $status, 'checks' => $this->checks, 'metrics' => $this->metrics, 'generated_at' => TimeRange::iso(time())];
        });
    }

    private function redis(): void
    {
        if (config('analytics.driver') !== 'redis') {
            return;
        }
        $started = hrtime(true);
        $info = $this->redis->connection()->command('info') ?: [];
        $limit = (int) ($info['maxmemory'] ?? 0) ?: (int) config('analytics.redis.memory_limit_mb') * 1048576;
        $used = (int) ($info['used_memory'] ?? 0);
        $policy = (string) ($info['maxmemory_policy'] ?? 'unknown');
        $persistent = (int) ($info['aof_enabled'] ?? 0) === 1;
        $this->metrics['redis'] = [
            'latency_ms' => round((hrtime(true) - $started) / 1e6, 1), 'memory_used_bytes' => $used, 'memory_limit_bytes' => $limit,
            'eviction_policy' => $policy, 'append_only_file' => $persistent, 'evicted_keys' => (int) ($info['evicted_keys'] ?? 0),
            'role' => $info['role'] ?? null, 'replicas' => (int) ($info['connected_slaves'] ?? 0), 'uptime_seconds' => (int) ($info['uptime_in_seconds'] ?? 0),
        ];

        $this->check('redis', self::OK, 'Redis answers.');
        // Without a limit Redis never evicts; with one and another policy it would delete events.
        $this->check('redis_eviction', $policy === 'noeviction' || (int) ($info['maxmemory'] ?? 0) === 0 ? self::OK : self::CRITICAL, "Eviction policy: {$policy}. It must be noeviction, or Redis deletes waiting events.");
        $this->check('redis_persistence', $persistent ? self::OK : self::WARNING, $persistent ? 'The append-only file is on.' : 'The append-only file is off: a restart loses every waiting event.');
        if ($limit > 0) {
            $this->threshold('redis_memory', round($used / $limit * 100, 1), 'memory_percent', '% of the memory limit used');
        } else {
            $this->check('redis_memory', self::WARNING, 'No memory limit is known (maxmemory or ANALYTICS_REDIS_MEMORY_LIMIT_MB), so the engine cannot slow down in time.');
        }
        $this->check('redis_circuit', $this->breaker->tripped() ? self::WARNING : self::OK, $this->breaker->tripped() ? 'This server recently failed to reach Redis.' : 'No recent failure on this server.');
    }

    private function buffers(): void
    {
        $total = $fill = $dead = $dropped = 0;
        $oldest = null;
        foreach (Dataset::cases() as $dataset) {
            $stats = $this->buffer->stats($dataset);
            $age = ($stats['oldest_at'] ?? null) === null ? 0 : max(0, round(microtime(true) - $stats['oldest_at'], 1));
            $inserts = $stats['inserts_total'] ?? 0;
            $this->metrics['datasets'][$dataset->value] = [
                'waiting' => $stats['length'], 'in_flight' => $stats['inflight'], 'open_batches' => $stats['batches'], 'oldest_waiting_seconds' => $age,
                'received' => $stats['accepted_total'] ?? 0, 'refused' => $stats['refused_total'] ?? 0, 'shed' => $stats['shed_total'] ?? 0,
                'duplicates' => ($stats['duplicates_total'] ?? 0) + ($stats['deduplicated_total'] ?? 0), 'stored' => $stats['stored_total'] ?? 0, 'batches_stored' => $inserts,
                'average_insert_ms' => $inserts > 0 ? round($stats['insert_ms_total'] / $inserts, 1) : null, 'last_batch_lag_ms' => $stats['last_lag_ms'] ?? null,
                'retries_unavailable' => $stats['unavailable_total'] ?? 0, 'retries_rejected' => $stats['rejected_total'] ?? 0,
                'dead_letters' => $stats['dead'], 'dead_letters_replayed' => $stats['replayed_total'] ?? 0,
                'last_stored_at' => isset($stats['last_stored_at']) ? TimeRange::iso($stats['last_stored_at']) : null, 'last_error' => $stats['last_error'] ?? null,
            ];
            $total += $stats['length'];
            $fill = max($fill, $stats['length'] / max(1, (int) config('analytics.buffer.max_length')) * 100);
            $oldest = max($oldest ?? 0, $age);
            $dead += $stats['dead'];
            $dropped += $stats['dead_dropped_total'] ?? 0;
        }
        $this->metrics['buffer'] = ['waiting' => $total, 'fullest_percent' => round($fill, 1), 'oldest_waiting_seconds' => $oldest, 'dead_letters' => $dead, 'dead_letters_dropped' => $dropped];
        $this->threshold('buffer_fill', round($fill, 1), 'buffer_percent', '% of the fullest buffer used');
        $this->threshold('processing_delay', $oldest ?? 0, 'delay_seconds', 's since the oldest waiting event arrived');
        $this->threshold('dead_letters', $dead, 'dead_letters', ' dead letters (analytics:dead-letters)');
    }

    private function workers(): void
    {
        $alive = [];
        foreach ($this->redis->connection()->command('hGetAll', [$this->redis->key('workers')]) ?: [] as $json) {
            $worker = json_decode($json, true) ?: [];
            if (($worker['seen_at'] ?? 0) >= time() - 90) {
                $alive[] = $worker;
            }
        }
        $this->metrics['workers'] = $alive;
        $this->check('workers', $alive === [] ? self::CRITICAL : self::OK, count($alive) . ' worker(s) active (analytics:work).');
    }

    private function clickhouse(): void
    {
        $started = hrtime(true);
        $pending = $this->schema->pending();
        $this->metrics['clickhouse'] = ['latency_ms' => round((hrtime(true) - $started) / 1e6, 1), 'schema_pending' => $pending];
        $this->check('clickhouse', self::OK, 'ClickHouse answers.');
        $this->check('clickhouse_schema', $pending === [] ? self::OK : self::CRITICAL, $pending === [] ? 'The schema is up to date.' : 'Run analytics:clickhouse-install: ' . implode(', ', $pending));
    }

    private function outbox(): void
    {
        if (! $this->outbox->enabled()) {
            return;
        }
        $stats = $this->outbox->stats();
        $age = $stats['oldest_at'] === null ? 0 : max(0, time() - $stats['oldest_at']);
        $this->metrics['outbox'] = ['rows' => $stats['rows'], 'not_sent' => $stats['unpublished'], 'oldest_seconds' => $age];
        $this->threshold('outbox_age', $age, 'outbox_seconds', 's since the oldest important event was written without being confirmed in ClickHouse');
    }

    private function reports(): void
    {
        $all = $this->counters->all();
        $reads = (int) ($all['reads'] ?? 0);
        $this->metrics['reports'] = [
            'built' => $reads, 'incomplete' => (int) ($all['reads_incomplete'] ?? 0), 'average_ms' => $reads > 0 ? round($all['read_ms'] / $reads, 1) : null,
            'live_counter_rebuilds' => (int) ($all['live_resets'] ?? 0), 'redis_restarts' => (int) ($all['redis_restarts'] ?? 0),
        ];
        $this->metrics['outbox_totals'] = ['relayed' => (int) ($all['outbox_relayed'] ?? 0), 'confirmed' => (int) ($all['outbox_confirmed'] ?? 0), 'sent_again' => (int) ($all['outbox_recovered'] ?? 0)];
        $this->metrics['publishing'] = ['messages' => (int) ($all['published'] ?? 0), 'failures' => (int) ($all['publish_failures'] ?? 0)];
        $last = json_decode($all['reconciliation'] ?? '', true);
        $this->metrics['reconciliation'] = $last;
        if ($last !== null) {
            $this->check('reconciliation', $last['differences'] > 0 ? self::WARNING : self::OK, "{$last['differences']} hour(s) did not agree at the last check (analytics:reconcile).");
        }
    }

    private function lossesOf(bool $redis, bool $clickhouse): void
    {
        $recent = array_filter($this->losses->all(! $redis, ! $clickhouse), static fn ($loss) => $loss['hour'] >= time() - 86400);
        $byReason = [];
        foreach ($recent as $loss) {
            $byReason[$loss['reason']] = ($byReason[$loss['reason']] ?? 0) + $loss['events'];
        }
        $this->metrics['lost_events_24h'] = $byReason;
        // How many a restart cost cannot be known, and 0 would say too much.
        $unknown = count(array_filter($recent, static fn ($loss) => $loss['events'] === 0));
        $this->metrics['losses_of_unknown_size_24h'] = $unknown;
        $this->check('redis_restarts', $unknown > 0 ? self::WARNING : self::OK, $unknown > 0 ? 'Redis restarted or was replaced within 24 hours. Events of its last second may be missing.' : 'No restart of Redis in 24 hours.');
        $this->threshold('lost_events', array_sum($byReason), 'lost_events', ' events lost in 24 hours');
    }

    private function part(string $name, callable $collect): bool
    {
        try {
            $collect();

            return true;
        } catch (Throwable $e) {
            // The class only: messages of drivers can hold addresses and user names.
            $this->check($name, self::CRITICAL, 'Cannot be read: ' . class_basename($e));

            return false;
        }
    }

    private function threshold(string $name, int|float $value, string $limits, string $what): void
    {
        [$warning, $critical] = config("analytics.health.{$limits}");
        $this->check($name, $value >= $critical ? self::CRITICAL : ($value >= $warning ? self::WARNING : self::OK), $value . $what . ". Warning at {$warning}, critical at {$critical}.");
    }

    private function check(string $name, string $status, string $message): void
    {
        $this->checks[] = ['name' => $name, 'status' => $status, 'message' => $message];
    }
}
