<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Live\LiveProjector;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Illuminate\Support\Carbon;

/** Reads what LiveProjector wrote. */
class LiveRepository
{
    public function __construct(private readonly AnalyticsRedis $redis, private readonly LiveKeys $keys) {}

    /** When live counting began, or null when there is nothing to read. */
    public function epoch(): ?int
    {
        if (config('analytics.driver') !== 'redis' || ! config('analytics.live.enabled')) {
            return null;
        }
        $epoch = $this->redis->connection()->command('get', [$this->keys->epoch()]);

        return $epoch ? (int) $epoch : null;
    }

    /** @param int[] $starts @return array<int, array<string, int>> bucket start => counters */
    public function counters(AnalyticsScope $scope, Bucket $bucket, array $starts): array
    {
        return array_map(
            static fn ($counters) => array_map('intval', $counters),
            array_combine($starts, $this->hashes(array_map(fn ($start) => $this->keys->counters($scope, $bucket, $start), $starts))),
        );
    }

    /** @param int[] $hours @return array<string, array<string, int>> member => measures */
    public function breakdown(string $dimension, AnalyticsScope $scope, array $hours): array
    {
        $members = [];
        foreach ($this->hashes(array_map(fn ($hour) => $this->keys->breakdown($dimension, $scope, $hour), $hours)) as $hash) {
            foreach ($hash as $field => $value) {
                // Fields without a separator are bookkeeping of the append script.
                $parts = explode(LiveProjector::SEPARATOR, (string) $field, 2);
                if (isset($parts[1])) {
                    $members[$parts[0]][$parts[1]] = ($members[$parts[0]][$parts[1]] ?? 0) + (int) $value;
                }
            }
        }

        return $members;
    }

    /** @return array<int, int> window in minutes => users seen within it */
    public function activeUsers(AnalyticsScope $scope, string $filter = 'all'): array
    {
        $now = Carbon::now()->getTimestamp();
        $active = [];
        foreach (config('analytics.active_users.windows') as $minutes) {
            $active[$minutes] = (int) $this->redis->connection()->command('zCount', [$this->keys->activeUsers($scope, $filter), '(' . ($now - $minutes * 60), '+inf']);
        }

        return $active;
    }

    /** @param int[] $days @return int distinct users over all the days together (approximate, about 1%) */
    public function uniqueUsers(AnalyticsScope $scope, array $days): int
    {
        return $days === [] ? 0 : (int) $this->redis->connection()->command('pfCount', [array_map(fn ($day) => $this->keys->uniqueUsers($scope, $day), $days)]);
    }

    /** @return array<array{metric: string, value: int|float, at: string}> latest value of every gauge */
    public function gauges(): array
    {
        $gauges = [];
        foreach ($this->redis->connection()->command('hGetAll', [$this->keys->gauges()]) ?: [] as $metric => $json) {
            $gauge = json_decode($json, true);
            $gauges[] = ['metric' => (string) $metric, 'value' => $gauge['value'] ?? null, 'at' => TimeRange::iso((int) ($gauge['at'] ?? 0))];
        }
        usort($gauges, static fn ($a, $b) => strcmp($a['metric'], $b['metric']));

        return $gauges;
    }

    /** @return string[] keys of the scopes with events since a time, most recent first */
    public function activeScopes(int $since, int $limit): array
    {
        return $this->redis->connection()->command('zRevRangeByScore', [$this->keys->scopes(), '+inf', (string) $since, ['limit' => [0, $limit]]]) ?: [];
    }

    /** @param string[] $keys @return array<int, array<string, string>> */
    private function hashes(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return array_map(static fn ($hash) => $hash ?: [], $this->redis->connection()->pipeline(static function ($pipe) use ($keys) {
            foreach ($keys as $key) {
                $pipe->hGetAll($key);
            }
        }));
    }
}
