<?php

namespace App\AnalyticsEngine\Reliability;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\LiveCountersLost;
use App\AnalyticsEngine\Query\LiveRepository;
use App\AnalyticsEngine\Query\PendingEvents;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use ClickHouse\Laravel\Connection;
use RuntimeException;

/**
 * Checks that the numbers agree: the hourly aggregates with the raw events they
 * are made of, and the live counters with what was stored.
 */
class Reconciler
{
    /** raw table => [aggregate, its counter]; the view that fills it is "{aggregate}_mv" */
    private const AGGREGATES = ['http_requests' => ['http_requests_hourly', 'requests'], 'application_events' => ['application_events_hourly', 'events']];
    private const LIVE = ['http_requests' => 'http_total', 'application_events' => 'events', 'application_errors' => 'errors'];

    public function __construct(
        private readonly ClickHouseConnection $clickhouse,
        private readonly AnalyticsRedis $redis,
        private readonly LiveRepository $live,
        private readonly PendingEvents $waiting,
        private readonly LossLedger $losses,
    ) {}

    /** @return array<array{check: string, dataset: string, hour: int, expected: int, found: int}> what does not agree */
    public function check(int $hours): array
    {
        $to = Bucket::Hour->floor(time());

        return [...$this->aggregates($to - $hours * 3600, $to), ...$this->liveCounters($to)];
    }

    private function aggregates(int $from, int $to): array
    {
        $differences = [];
        foreach (self::AGGREGATES as $raw => [$hourly, $counter]) {
            $rows = $this->clickhouse->call(static fn (Connection $connection) => $connection->select(
                "SELECT toUnixTimestamp(at) AS hour_at, sum(raw_events) AS expected, sum(hourly_events) AS found FROM (
                    SELECT toStartOfHour(occurred_at) AS at, uniqExact(event_id) AS raw_events, 0 AS hourly_events FROM {$raw} WHERE occurred_at >= toDateTime(?, 'UTC') AND occurred_at < toDateTime(?, 'UTC') GROUP BY at
                    UNION ALL SELECT hour AS at, 0 AS raw_events, sum({$counter}) AS hourly_events FROM {$hourly} WHERE hour >= toDateTime(?, 'UTC') AND hour < toDateTime(?, 'UTC') GROUP BY at
                ) GROUP BY hour_at HAVING expected != found ORDER BY hour_at SETTINGS max_execution_time = 120",
                [$from, $to, $from, $to],
            ));
            foreach ($rows as $row) {
                $differences[] = ['check' => 'hourly', 'dataset' => $raw, 'hour' => (int) $row['hour_at'], 'expected' => (int) $row['expected'], 'found' => (int) $row['found']];
            }
        }

        return $differences;
    }

    /** The hour before last: over, and normally stored. */
    private function liveCounters(int $now): array
    {
        $hour = $now - 7200;
        $epoch = $this->live->epoch();
        if ($epoch === null || $epoch->startedAt >= $hour - 5) {
            return [];
        }
        try {
            $live = $this->live->counters($epoch, AnalyticsScope::platform(), Bucket::Hour, [$hour])[$hour];
        } catch (LiveCountersLost) {
            return [];
        }

        $differences = [];
        foreach (self::LIVE as $name => $counter) {
            $dataset = Dataset::from($name);
            $waiting = $this->waiting->find($dataset, AnalyticsScope::platform(), $hour, $hour + 3600);
            if ($waiting === null) {
                continue;
            }
            $stored = (int) $this->clickhouse->call(static fn (Connection $connection) => $connection->select(
                "SELECT uniqExact(event_id) AS n FROM {$name} WHERE occurred_at >= toDateTime(?, 'UTC') AND occurred_at < toDateTime(?, 'UTC') SETTINGS max_execution_time = 60", [$hour, $hour + 3600],
            ))[0]['n'];
            $waiting = count(array_diff_key($waiting, array_flip($this->waiting->stored($dataset, $waiting))));
            $shed = array_sum(array_column(array_filter($this->losses->pending(), static fn ($loss) => $loss['hour'] === $hour && $loss['dataset'] === $name && $loss['reason'] === LossLedger::SHED), 'events'))
                + (int) $this->clickhouse->call(static fn (Connection $connection) => $connection->select(
                    "SELECT sum(events) AS n FROM analytics_losses WHERE hour = toDateTime(?, 'UTC') AND dataset = ? AND reason = ?", [$hour, $name, LossLedger::SHED],
                ))[0]['n'];
            $dead = (int) $this->redis->connection()->command('xLen', [$this->redis->key('dead', $name)]);
            $expected = $live[$counter] ?? 0;
            $found = $stored + $waiting + $shed;
            // Dead letters are known to be missing, but not of which hour.
            if ($found > $expected || $found + $dead < $expected) {
                $differences[] = ['check' => 'live', 'dataset' => $name, 'hour' => $hour, 'expected' => $expected, 'found' => $found];
            }
        }

        return $differences;
    }

    /**
     * Builds one hour of an aggregate again from the raw events. New batches of
     * the dataset wait meanwhile. Stopped half way, the hour is short until this
     * runs again; check() sees it.
     */
    public function repair(string $raw, int $hour): void
    {
        [$hourly] = self::AGGREGATES[$raw] ?? throw new RuntimeException("{$raw} has no aggregate.");
        $connection = $this->redis->connection();
        $pause = $this->redis->key('paused', $raw);
        $connection->command('setex', [$pause, 600, '1']);
        try {
            for ($i = 0; (int) $connection->command('hGet', [$this->redis->key('state', $raw), 'inflight']) > 0; $i++) {
                if ($i > 4 * (int) config('analytics.retry.lease_seconds')) {
                    throw new RuntimeException('Batches are still being stored. Try again when analytics:status shows none open.');
                }
                usleep(250000);
            }
            $this->clickhouse->call(static function (Connection $connection) use ($hourly, $hour) {
                $select = (string) ($connection->select('SELECT as_select FROM system.tables WHERE database = currentDatabase() AND name = ?', ["{$hourly}_mv"])[0]['as_select'] ?? '');
                $position = strrpos($select, 'GROUP BY');
                if ($position === false) {
                    throw new RuntimeException("The view {$hourly}_mv was not found.");
                }
                $select = substr($select, 0, $position) . "WHERE occurred_at >= toDateTime({$hour}, 'UTC') AND occurred_at < toDateTime({$hour}, 'UTC') + INTERVAL 1 HOUR " . substr($select, $position);
                $connection->statement("DELETE FROM {$hourly} WHERE hour = toDateTime({$hour}, 'UTC') SETTINGS lightweight_deletes_sync = 2");
                // final: an event stored twice counts once.
                $connection->statement("INSERT INTO {$hourly} {$select} SETTINGS final = 1, insert_deduplicate = 0");
            });
        } finally {
            $connection->command('del', [$pause]);
        }
    }
}
