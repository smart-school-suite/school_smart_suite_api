<?php

namespace App\AnalyticsEngine\Monitoring;

use App\AnalyticsEngine\Support\AnalyticsRedis;
use Throwable;

/** The engine's own counters, in the Redis hash the buffer scripts count in too. Totals since Redis was set up. */
class Metrics
{
    public function __construct(private readonly AnalyticsRedis $redis) {}

    /** @param array<string, int> $increments */
    public function add(array $increments): void
    {
        $this->quietly(function () use ($increments) {
            $key = $this->redis->key('health');
            $this->redis->connection()->pipeline(static function ($pipe) use ($key, $increments) {
                foreach (array_filter($increments) as $name => $by) {
                    $pipe->hIncrBy($key, $name, $by);
                }
            });
        });
    }

    public function set(string $name, int|string $value): void
    {
        $this->quietly(fn () => $this->redis->connection()->command('hSet', [$this->redis->key('health'), $name, $value]));
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->redis->connection()->command('hGetAll', [$this->redis->key('health')]) ?: [];
    }

    private function quietly(callable $write): void
    {
        if (config('analytics.driver') !== 'redis') {
            return;
        }
        try {
            $write();
        } catch (Throwable) {
            // A lost measurement must not fail what is being measured.
        }
    }
}
