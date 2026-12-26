<?php

namespace Tests\Concerns;

use App\AnalyticsEngine\Support\AnalyticsRedis;
use Redis;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** A private redis-server for the test class: real scripts, never anyone's data. Skips without the program. */
trait UsesAnalyticsRedis
{
    use UsesAnalytics;

    private static ?Process $redisServer = null;
    private static int $redisPort = 0;

    protected function enableAnalyticsRedis(array $config = [], bool $instrument = false): AnalyticsRedis
    {
        $binary = (new ExecutableFinder())->find('redis-server');
        if ($binary === null || ! extension_loaded('redis')) {
            $this->markTestSkipped('redis-server and the redis extension are needed.');
        }
        if (self::$redisServer === null) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::$redisPort = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
            fclose($socket);
            self::$redisServer = new Process([$binary, '--port', (string) self::$redisPort, '--bind', '127.0.0.1', '--save', '', '--appendonly', 'no']);
            self::$redisServer->start();
            for ($i = 0; $i < 100 && ! self::answers(); $i++) {
                usleep(50000);
            }
        }

        config(['database.redis.client' => 'phpredis', 'database.redis.analytics' => ['host' => '127.0.0.1', 'port' => self::$redisPort, 'database' => 0, 'timeout' => 0.5, 'read_timeout' => 5]]);
        $this->app->forgetInstance('redis');
        \Illuminate\Support\Facades\Redis::clearResolvedInstances();
        $this->app->forgetInstance(AnalyticsRedis::class);
        $this->enableAnalytics(['analytics.driver' => 'redis', ...$config], $instrument);
        $redis = app(AnalyticsRedis::class);
        $redis->connection()->command('flushDB');

        return $redis;
    }

    public static function tearDownAfterClass(): void
    {
        self::$redisServer?->stop(1);
        self::$redisServer = null;
        parent::tearDownAfterClass();
    }

    private static function answers(): bool
    {
        try {
            return (new Redis())->connect('127.0.0.1', self::$redisPort, 0.2);
        } catch (Throwable) {
            return false;
        }
    }
}
