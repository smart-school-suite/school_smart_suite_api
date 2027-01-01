<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The entrance of the read engine. Every report asked for by a person goes
 * through here, and access is checked here, on each call, whatever route or
 * channel it came from.
 */
class AnalyticsQueryService
{
    public function __construct(
        private readonly AnalyticsReader $reader,
        private readonly AnalyticsAuthorizer $authorizer,
        private readonly AnalyticsRedis $redis,
        private readonly CircuitBreaker $breaker,
        private readonly RecordingGuard $guard,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws InvalidQuery
     * @throws ReportUnavailable
     */
    public function run(?object $user, Report $report, AnalyticsScope $scope, TimeRange $range, int $limit = 20): array
    {
        if (! $this->authorizer->allows($user, $scope)) {
            throw new AuthorizationException('You may not view these analytics.');
        }
        if (! $report->availableAt($scope->level)) {
            throw new InvalidQuery("The report [{$report->value}] does not exist for a {$scope->level}.");
        }
        $limit = max(1, min($limit, (int) config('analytics.query.max_limit')));

        return ['scope' => ['level' => $scope->level, 'id' => $scope->id], 'report' => $report->value]
            + $this->cached($report, $scope, $range, $limit);
    }

    /** The answer depends on the scope, never on the user, so users share it. */
    private function cached(Report $report, AnalyticsScope $scope, TimeRange $range, int $limit): array
    {
        $isLive = $report === Report::Realtime || $range->to > Carbon::now()->getTimestamp() - 300;
        $ttl = (int) config($isLive ? 'analytics.query.cache_live_ttl' : 'analytics.query.cache_historical_ttl');
        $key = $this->redis->key('cache', 'report', sha1(implode('|', [$scope->key(), $report->value, $range->from, $range->to, $range->bucket->value, $limit])));

        $hit = $ttl > 0 ? $this->cache(fn () => $this->redis->connection()->command('get', [$key])) : null;
        $kept = is_string($hit) ? json_decode($hit, true) : null;
        if (is_array($kept) && isset($kept['data'])) {
            if ($kept['until'] > Carbon::now()->getTimestamp()) {
                return $kept['data'];
            }
            // Many dashboards ask at the same moment. One request computes the new
            // answer; the others get the one that just ran out ("generated_at" tells).
            if (! $this->cache(fn () => $this->redis->connection()->command('set', ["{$key}:lock", '1', ['nx', 'ex' => 15]]))) {
                return $kept['data'];
            }
        }

        $data = $this->reader->report($report, $scope, $range, $limit);
        if ($ttl > 0 && $data['meta']['unavailable'] === []) {
            // Incomplete numbers will soon be better: do not keep them for long.
            $seconds = $data['meta']['complete'] ? $ttl : min($ttl, 15);
            $this->cache(function () use ($key, $seconds, $data) {
                $this->redis->connection()->command('setex', [$key, $seconds + 15, json_encode(['until' => Carbon::now()->getTimestamp() + $seconds, 'data' => $data], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
                $this->redis->connection()->command('del', ["{$key}:lock"]);
            });
        }

        return $data;
    }

    private function cache(callable $callback): mixed
    {
        if (config('analytics.driver') !== 'redis' || $this->breaker->tripped()) {
            return null;
        }
        try {
            return $this->guard->silently($callback);
        } catch (Throwable) {
            return null;
        }
    }
}
