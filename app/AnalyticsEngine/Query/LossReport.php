<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use ClickHouse\Laravel\Connection;
use Throwable;

/** The loss ledger as reports read it: everything entered so far, wherever it is by now. */
class LossReport
{
    private const CACHE_SECONDS = 30;

    public function __construct(
        private readonly LossLedger $ledger,
        private readonly AnalyticsRedis $redis,
        private readonly ClickHouseConnection $clickhouse,
    ) {}

    /** @return array<array{hour: int, dataset: string, reason: string, events: int}> */
    public function all(bool $redisDown = false, bool $clickhouseDown = false): array
    {
        $losses = $this->ledger->local();
        $useRedis = ! $redisDown && config('analytics.driver') === 'redis';
        if ($useRedis) {
            try {
                $losses = [...$losses, ...$this->ledger->pending()];
            } catch (Throwable) {
                $useRedis = false;
            }
        }

        return [...$losses, ...$this->exported($useRedis, $clickhouseDown)];
    }

    /** Few rows: one per hour, dataset and reason, and only for hours with trouble. */
    private function exported(bool $useRedis, bool $clickhouseDown): array
    {
        $key = $this->redis->key('cache', 'losses');
        try {
            if ($useRedis && is_string($cached = $this->redis->connection()->command('get', [$key]))) {
                return json_decode($cached, true) ?: [];
            }
            if ($clickhouseDown || config('analytics.driver') !== 'redis') {
                return [];
            }
            $rows = $this->clickhouse->call(static fn (Connection $connection) => $connection->select(
                'SELECT toUnixTimestamp(hour) AS hour_at, dataset, reason, sum(events) AS lost FROM analytics_losses GROUP BY hour_at, dataset, reason ORDER BY hour_at DESC LIMIT 5000 SETTINGS max_execution_time = 2'
            ));
            $rows = array_map(static fn ($row) => ['hour' => (int) $row['hour_at'], 'dataset' => $row['dataset'], 'reason' => $row['reason'], 'events' => (int) $row['lost']], $rows);
            if ($useRedis) {
                $this->redis->connection()->command('setex', [$key, self::CACHE_SECONDS, json_encode($rows)]);
            }

            return $rows;
        } catch (Throwable) {
            return []; // The report itself says that a store is down.
        }
    }
}
