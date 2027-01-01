<?php

namespace App\AnalyticsEngine\Live;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Support\AnalyticsRedis;

/** Names of the read-model keys, shared by the writer and the reader. Counters, breakdowns and unique users get "@{epoch}" appended. */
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

    /**
     * The current counting period, named by when it began (ms). Counters carry it
     * in their name ("...@{epoch}"), so those of an ended period are never read.
     * Absent if Redis was emptied or never used.
     */
    public function epoch(): string
    {
        return $this->redis->key('live', 'epoch');
    }

    /** Sorted set per epoch: every counter created, by when it may be gone. A listed counter that is missing was lost. */
    public function manifest(): string
    {
        return $this->redis->key('live', 'manifest');
    }

    /** Ended epochs whose counters are still to be deleted. */
    public function retired(): string
    {
        return $this->redis->key('live', 'retired');
    }

    /** Since when active users are followed without a break. */
    public function since(): string
    {
        return $this->redis->key('live', 'since');
    }
}
