<?php

namespace App\AnalyticsEngine\Support;

use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\Connection;
use RuntimeException;

/** The engine's Redis connection, its key names and its Lua scripts. */
class AnalyticsRedis
{
    /** @var array<string, array{string, string}> name => [sha1, source] */
    private array $scripts = [];

    public function __construct(private readonly Factory $redis) {}

    public function connection(): Connection
    {
        return $this->redis->connection(config('analytics.redis.connection'));
    }

    public function key(string ...$parts): string
    {
        return config('analytics.redis.namespace') . ':' . implode(':', $parts);
    }

    /** Runs Buffer/lua/{name}.lua. phpredis reports script errors by returning false, so they are raised here. */
    public function script(string $name, array $keys, array $arguments): mixed
    {
        [$sha, $source] = $this->scripts[$name] ??= (static function () use ($name) {
            $source = file_get_contents(__DIR__ . "/../Buffer/lua/{$name}.lua");

            return [sha1($source), $source];
        })();

        $connection = $this->connection();
        $client = $connection->client();
        $parameters = [...$keys, ...array_map('strval', $arguments)];

        $client->clearLastError();
        $result = $connection->command('evalSha', [$sha, $parameters, count($keys)]);
        if ($result === false && str_contains((string) $client->getLastError(), 'NOSCRIPT')) {
            $client->clearLastError();
            $result = $connection->command('eval', [$source, $parameters, count($keys)]);
        }
        if ($result === false && ($error = $client->getLastError()) !== null) {
            $client->clearLastError();
            throw new RuntimeException("Redis script [{$name}] failed: {$error}");
        }

        return $result;
    }
}
