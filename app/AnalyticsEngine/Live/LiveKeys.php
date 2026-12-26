<?php

namespace App\AnalyticsEngine\Live;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Support\AnalyticsRedis;

/** Names of the read-model keys, shared by the writer and the reader. */
class LiveKeys
{
    public const OTHER = '__other__';

    public function __construct(private readonly AnalyticsRedis $redis) {}

    public function counters(AnalyticsScope $scope, Bucket $bucket, int $start): string
    {
        return $this->redis->key('live', 'counters', $scope->key(), $bucket->value, (string) $start);
    }

    public function breakdown(string $dimension, AnalyticsScope $scope, int $hour): string
    {
        return $this->redis->key('live', 'breakdown', $dimension, $scope->key(), (string) $hour);
    }

    public function uniqueUsers(AnalyticsScope $scope, int $day): string
    {
        return $this->redis->key('live', 'users', $scope->key(), (string) $day);
    }

    /** @param string $filter "all", "app:{application}" or "type:{user type}" */
    public function activeUsers(AnalyticsScope $scope, string $filter = 'all'): string
    {
        return $this->redis->key('active', $scope->key(), $filter);
    }

    public function gauges(): string
    {
        return $this->redis->key('live', 'gauges');
    }

    /** Sorted set of scopes by last event, for the publisher. */
    public function scopes(): string
    {
        return $this->redis->key('live', 'scopes');
    }

    /** When live counting began; absent if Redis was emptied or never used. */
    public function epoch(): string
    {
        return $this->redis->key('live', 'epoch');
    }
}
