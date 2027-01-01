<?php

namespace Tests\Concerns;

use App\AnalyticsEngine\Storage\SchemaInstaller;
use Illuminate\Support\Facades\DB;

/**
 * A real ClickHouse next to the private Redis. Skips unless
 * ANALYTICS_TEST_CLICKHOUSE names one: "host:port/database" or
 * "user:password@host:port/database". The database name must end with "_test":
 * the tests add tables and rows to it, and rebuild hours of its aggregates.
 */
trait UsesAnalyticsClickHouse
{
    use UsesAnalyticsRedis;

    protected function useTestClickHouse(array $config = []): void
    {
        $target = parse_url('http://' . getenv('ANALYTICS_TEST_CLICKHOUSE'));
        $database = trim($target['path'] ?? '', '/');
        if (! getenv('ANALYTICS_TEST_CLICKHOUSE') || ! str_ends_with($database, '_test')) {
            $this->markTestSkipped('Set ANALYTICS_TEST_CLICKHOUSE to a database whose name ends with "_test".');
        }
        config(['database.connections.clickhouse' => array_merge(config('database.connections.clickhouse'), [
            'host' => $target['host'], 'port' => $target['port'] ?? 8123, 'database' => $database, 'username' => $target['user'] ?? 'default', 'password' => $target['pass'] ?? '',
        ])]);
        $this->enableAnalyticsRedis($config);
        app(SchemaInstaller::class)->install(fn () => null);
    }

    /** Points the application at a port nobody listens on, as if ClickHouse were down. */
    protected function disconnectClickHouse(): callable
    {
        $port = config('database.connections.clickhouse.port');
        $use = function (int $port) {
            config(['database.connections.clickhouse.port' => $port]);
            DB::purge('clickhouse');
        };
        $use(1);

        return fn () => $use((int) $port);
    }
}
