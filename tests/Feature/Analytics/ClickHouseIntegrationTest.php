<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Buffer\BatchOutcome;
use App\AnalyticsEngine\Buffer\BatchProcessor;
use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\HistoryRepository;
use App\AnalyticsEngine\Query\LiveRepository;
use App\AnalyticsEngine\Query\Measures;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Storage\RowMapper;
use App\AnalyticsEngine\Storage\SchemaInstaller;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\UsesAnalyticsRedis;
use Tests\TestCase;

/**
 * The whole path against a real ClickHouse. Skipped unless
 * ANALYTICS_TEST_CLICKHOUSE names one: "host:port/database" or
 * "user:password@host:port/database". The database name must end with "_test";
 * the tests add tables and rows to it and delete nothing.
 */
class ClickHouseIntegrationTest extends TestCase
{
    use UsesAnalyticsRedis;

    private string $school;
    private string $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $target = parse_url('http://' . getenv('ANALYTICS_TEST_CLICKHOUSE'));
        $database = trim($target['path'] ?? '', '/');
        if (! getenv('ANALYTICS_TEST_CLICKHOUSE') || ! str_ends_with($database, '_test')) {
            $this->markTestSkipped('Set ANALYTICS_TEST_CLICKHOUSE to a database whose name ends with "_test".');
        }
        config(['database.connections.clickhouse' => array_merge(config('database.connections.clickhouse'), [
            'host' => $target['host'], 'port' => $target['port'] ?? 8123, 'database' => $database, 'username' => $target['user'] ?? 'default', 'password' => $target['pass'] ?? '',
        ])]);
        $this->enableAnalyticsRedis();
        app(SchemaInstaller::class)->install(fn () => null);

        // New ids each time, so earlier runs do not count.
        $this->school = 'school-' . Str::random(8);
        $this->branch = 'branch-' . Str::random(8);
        $this->mock(TenantDirectory::class)->shouldReceive('tenantOf')->andReturn($this->school);
    }

    private function events(): array
    {
        $events = [];
        $add = function (string $name, array $properties, EventCategory $category, string $user = 'u1') use (&$events) {
            $events[] = app(EventFactory::class)->make($name, $properties, new ContextData($this->school, $this->branch, $user, 'student', application: 'web'), $category);
        };
        foreach ([[200, 12], [200, 180], [404, 30], [500, 1200], [200, 12.5]] as $i => [$status, $ms]) {
            $add('http.request', ['method' => 'GET', 'route' => $i < 3 ? '/a/{id}' : '/b', 'status' => $status, 'duration_ms' => $ms], EventCategory::Http, 'u' . ($i % 2));
        }
        $add('student.registered', ['n' => 1], EventCategory::People);
        $add('student.registered', ["quote ' \\ \n ?" => "it's ? \\ \u{1F600}"], EventCategory::People, 'u2');
        $add('error.reported', ['exception' => 'RuntimeException', 'fingerprint' => 'f1', 'location' => 'app/X.php:3', 'origin' => 'GET /b'], EventCategory::Error);
        $add('job.started', ['job' => 'App\Jobs\X', 'wait_ms' => 1500], EventCategory::Job);
        $add('job.completed', ['job' => 'App\Jobs\X', 'duration_ms' => 800], EventCategory::Job);
        $add('notification.provider_accepted', ['channel' => 'fcm'], EventCategory::Notification);
        $add('scheduler.completed', ['engine' => 'semester', 'duration_ms' => 4000, 'score' => 0.5], EventCategory::Scheduler);
        $add('database.summary', ['connection' => 'mysql', 'driver' => 'mysql', 'query_count' => 9, 'slow_count' => 1, 'duration_ms' => 33], EventCategory::Database);
        $add('database.slow_query', ['connection' => 'mysql', 'driver' => 'mysql', 'duration_ms' => 900, 'fingerprint' => 'q1', 'statement' => 'select ?'], EventCategory::Database);
        $add('import.rows', ['kind' => 'counter', 'value' => 250, 'unit' => 'count', 'labels' => ['b' => '2', 'a' => '1']], EventCategory::System);
        $add('queue.backlog', ['kind' => 'gauge', 'value' => 3, 'unit' => 'jobs', 'labels' => []], EventCategory::System);

        return $events;
    }

    public function test_redis_and_clickhouse_give_the_same_numbers(): void
    {
        app(EventBuffer::class)->append($this->events());
        foreach (Dataset::cases() as $dataset) {
            $this->assertSame(BatchOutcome::Stored, app(BatchProcessor::class)->process($dataset, force: true), $dataset->value);
            $this->assertSame(0, app(EventBuffer::class)->stats($dataset)['length']);
        }

        $history = app(HistoryRepository::class);
        $live = app(LiveRepository::class);
        $hour = Bucket::Hour->floor(time());
        $starts = [$hour - 3600, $hour];
        foreach ([AnalyticsScope::tenant($this->school), AnalyticsScope::branch($this->branch)] as $scope) {
            foreach ([Bucket::Hour, Bucket::FiveMinute] as $bucket) {
                $expected = array_filter(array_reduce($live->counters($scope, $bucket, range($hour - 3600, $hour + 3599, $bucket->seconds())), Measures::add(...), []));
                $actual = [];
                foreach (['http', 'events', 'errors', 'jobs', 'notifications', 'scheduler', 'database'] as $group) {
                    $actual += array_reduce($history->counters($group, $scope, $hour - 3600, $hour + 3600, $bucket), Measures::add(...), []);
                }
                $this->assertEqualsCanonicalizing($expected, array_filter($actual));
                ksort($expected);
                $actual = array_filter($actual);
                ksort($actual);
                $this->assertSame($expected, $actual, "{$scope->level} by {$bucket->value}");
            }
            foreach (['endpoints', 'statuses', 'applications', 'features', 'errors', 'jobs', 'notifications', 'scheduler', 'metrics'] as $dimension) {
                $this->assertEquals($this->clean($live->breakdown($dimension, $scope, $starts)), $this->clean($history->breakdown($dimension, $scope, $hour - 3600, $hour + 3600)), $dimension);
            }
            $this->assertSame([2], array_values($history->uniqueUsers($scope, $hour - 3600, $hour + 3600, false)));
        }

        $this->assertSame(1, $history->errorGroups(AnalyticsScope::tenant($this->school), $hour - 3600, $hour + 3600, 10)[0]['affected_users']);
        $this->assertSame(3, array_sum($history->endpointLatency(AnalyticsScope::tenant($this->school), ['GET /a/{id}'], $hour - 3600, $hour + 3600)['GET /a/{id}']));
        $this->assertNotEmpty($history->breakdown('tenants', AnalyticsScope::platform(), $hour - 3600, $hour + 3600)[$this->school]);
        $this->assertNotEmpty($history->breakdown('database', AnalyticsScope::platform(), $hour - 3600, $hour + 3600));
        $this->assertNotEmpty($history->slowQueries($hour - 3600, $hour + 3600, 5));

        $stored = DB::connection('clickhouse')->select("SELECT properties FROM application_events WHERE tenant_id = ? AND user_id = 'u2'", [$this->school]);
        $this->assertStringContainsString("it's ? \\\\ \u{1F600}", $stored[0]['properties']);
    }

    public function test_a_batch_sent_twice_is_stored_once_in_every_table(): void
    {
        $rows = array_map(fn ($event) => app(RowMapper::class)->row(Dataset::HttpRequests, json_encode($event->toArray())), array_slice($this->events(), 0, 5));
        $token = (string) Str::uuid();
        app(AnalyticsStore::class)->insert(Dataset::HttpRequests, $rows, $token);
        app(AnalyticsStore::class)->insert(Dataset::HttpRequests, $rows, $token);

        $clickhouse = DB::connection('clickhouse');
        $this->assertEquals(5, $clickhouse->select('SELECT count() AS n FROM http_requests WHERE tenant_id = ?', [$this->school])[0]['n']);
        $this->assertEquals(5, $clickhouse->select('SELECT sum(requests) AS n FROM http_requests_hourly WHERE tenant_id = ?', [$this->school])[0]['n']);
    }

    public function test_failures_are_told_apart(): void
    {
        $clickhouse = app(ClickHouseConnection::class);
        try {
            $clickhouse->call(fn ($connection) => $connection->select('SELECT 1 FROM no_such_table'));
            $this->fail();
        } catch (StoreUnavailable $e) {
            $this->assertSame(60, $e->getCode(), 'A schema that is not installed yet is worth waiting for.');
        }
        try {
            app(AnalyticsStore::class)->insert(Dataset::HttpRequests, [['event_id' => 'not a uuid']], 'x');
            $this->fail();
        } catch (StoreRejected $e) {
            $this->assertGreaterThan(0, $e->getCode());
        }

        DB::purge('clickhouse');
        config(['database.connections.clickhouse.port' => 1]);
        $this->expectException(StoreUnavailable::class);
        $clickhouse->call(fn ($connection) => $connection->select('SELECT 1'));
    }

    public function test_installing_again_changes_nothing_and_new_retention_is_applied(): void
    {
        $lines = [];
        $report = function (string $line) use (&$lines) {
            $lines[] = $line;
        };
        $this->assertSame(0, app(SchemaInstaller::class)->install($report));
        $this->assertSame([], $lines);

        config(['analytics.retention_days.system_metrics' => 31]);
        app(SchemaInstaller::class)->install($report);
        $this->assertSame(['Retention of system_metrics is now 31 days'], $lines);
        config(['analytics.retention_days.system_metrics' => 30]);
        app(SchemaInstaller::class)->install($report);
        $this->assertCount(2, $lines);
    }

    private function clean(array $members): array
    {
        $members = array_filter(array_map('array_filter', $members));
        foreach ($members as &$measures) {
            ksort($measures);
        }
        ksort($members);

        return $members;
    }
}
