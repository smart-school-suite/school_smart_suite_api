<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Live\LiveProjector;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Reads what LiveProjector wrote.
 *
 * A counter that is not there can mean "nothing happened" or "it was lost". The
 * manifest of the epoch tells the two apart; on a loss the whole epoch is ended
 * and LiveCountersLost thrown, and the caller reads from ClickHouse and the
 * buffer instead.
 */
class LiveRepository
{
    public function __construct(private readonly AnalyticsRedis $redis, private readonly LiveKeys $keys) {}

    /** The current counting period, or null when there is nothing to read. */
    public function epoch(): ?LiveEpoch
    {
        if (config('analytics.driver') !== 'redis' || ! config('analytics.live.enabled')) {
            return null;
        }
        $epoch = $this->redis->connection()->command('get', [$this->keys->epoch()]);

        return is_string($epoch) && ctype_digit($epoch) ? new LiveEpoch($epoch, intdiv((int) $epoch, 1000)) : null;
    }

    /** @param int[] $starts @return array<int, array<string, int>> bucket start => counters */
    public function counters(LiveEpoch $epoch, AnalyticsScope $scope, Bucket $bucket, array $starts): array
    {
        if ($starts === []) {
            return [];
        }

        return array_map(
            static fn ($counters) => array_map('intval', $counters),
            array_combine($starts, $this->hashes($epoch, array_map(fn ($start) => $this->keys->counters($scope, $bucket, $start), $starts), $bucket !== Bucket::Second)),
        );
    }

    /** @param int[] $hours @return array<string, array<string, int>> member => measures */
    public function breakdown(LiveEpoch $epoch, string $dimension, AnalyticsScope $scope, array $hours): array
    {
        $members = [];
        foreach ($this->hashes($epoch, array_map(fn ($hour) => $this->keys->breakdown($dimension, $scope, $hour), $hours)) as $hash) {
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
    public function uniqueUsers(LiveEpoch $epoch, AnalyticsScope $scope, array $days): int
    {
        if ($days === []) {
            return 0;
        }
        $keys = array_map(fn ($day) => $this->keys->uniqueUsers($scope, $day) . '@' . $epoch->id, $days);
        $this->check($epoch, array_filter($keys, fn ($key) => ! $this->redis->connection()->command('exists', [$key])));

        return (int) $this->redis->connection()->command('pfCount', [$keys]);
    }

    /** Since when active users are followed; null: not at all. */
    public function activeUsersSince(): ?int
    {
        return ((int) $this->redis->connection()->command('get', [$this->keys->since()])) ?: null;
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
    private function hashes(LiveEpoch $epoch, array $keys, bool $listed = true): array
    {
        if ($keys === []) {
            return [];
        }
        $keys = array_map(static fn ($key) => "{$key}@{$epoch->id}", $keys);
        $hashes = $this->redis->connection()->pipeline(static function ($pipe) use ($keys) {
            foreach ($keys as $key) {
                $pipe->hGetAll($key);
            }
        });
        if (! is_array($hashes) || in_array(false, $hashes, true)) {
            $this->lost($epoch, 'A live counter is not readable.');
        }
        if ($listed) {
            $this->check($epoch, array_keys(array_filter(array_combine($keys, $hashes), static fn ($hash) => $hash === [])));
        }

        return $hashes;
    }

    /** @param string[] $missing keys that do not exist: none of them may be listed in the manifest */
    private function check(LiveEpoch $epoch, array $missing): void
    {
        $manifest = $this->keys->manifest() . '@' . $epoch->id;
        $connection = $this->redis->connection();
        $missing = array_values($missing);
        $client = $connection->client();
        $expiries = $connection->pipeline(static function ($pipe) use ($manifest, $missing, $client) {
            $pipe->exists($manifest);
            foreach ($missing as $key) {
                $pipe->zScore($manifest, $client->_prefix($key));
            }
        });
        if (! array_shift($expiries)) {
            $this->lost($epoch, 'The list of live counters is missing.');
        }
        foreach ($expiries as $expiry) {
            if ($expiry !== false && $expiry > Carbon::now()->getTimestamp()) {
                $this->lost($epoch, 'A live counter is missing.');
            }
        }
    }

    private function lost(LiveEpoch $epoch, string $message): never
    {
        $none = $this->redis->key('none');
        $ended = $this->redis->script('forget_epoch', [$this->keys->epoch(), $this->keys->retired(), $this->redis->key('health'), $none], [$epoch->id]);
        if ($ended) {
            Log::warning('Live analytics counters were lost; reports are rebuilt from ClickHouse and the buffer.', ['reason' => $message, 'epoch' => $epoch->id]);
        }
        throw new LiveCountersLost($message);
    }
}
