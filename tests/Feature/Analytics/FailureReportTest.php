<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Broadcasting\AnalyticsPublisher;
use App\AnalyticsEngine\Buffer\BatchOutcome;
use App\AnalyticsEngine\Buffer\BatchProcessor;
use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Query\AnalyticsReader;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\ReportUnavailable;
use App\AnalyticsEngine\Query\TimeRange;
use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Reliability\Maintenance;
use App\AnalyticsEngine\Reliability\Reconciler;
use App\AnalyticsEngine\Storage\RowMapper;
use DateTimeImmutable;
use Illuminate\Contracts\Broadcasting\Factory as Broadcasting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesAnalyticsClickHouse;
use Tests\TestCase;

/** What reports say while something is broken, with a real Redis and a real ClickHouse. */
class FailureReportTest extends TestCase
{
    use UsesAnalyticsClickHouse;

    private string $school;
    private string $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTestClickHouse(['analytics.retry.base_seconds' => 0.02, 'analytics.retry.max_seconds' => 0.02, 'analytics.retry.lease_seconds' => 1, 'analytics.redis.circuit_seconds' => 1]);
        // The ledger and the numbers of earlier runs stay out of this one.
        DB::connection('clickhouse')->statement('TRUNCATE TABLE analytics_losses');
        $this->school = 'school-' . Str::random(8);
        $this->branch = 'branch-' . Str::random(8);
        $this->mock(TenantDirectory::class)->shouldReceive('tenantOf')->andReturnUsing(fn ($branch) => $branch === $this->branch ? $this->school : 'school-of-' . $branch);
    }

    private function append(int $count, ?int $at = null, ?string $branch = null, string $user = 'u1'): array
    {
        $branch ??= $this->branch;
        $context = new ContextData($branch === $this->branch ? $this->school : "school-of-{$branch}", $branch, $user, 'student');
        $at = $at === null ? null : new DateTimeImmutable("@{$at}");
        $events = [];
        for ($i = 0; $i < $count; $i++) {
            $events[] = app(EventFactory::class)->make('http.request', ['method' => 'GET', 'route' => '/x', 'status' => 200, 'duration_ms' => 5], $context, EventCategory::Http, occurredAt: $at);
        }
        foreach (array_chunk($events, 100) as $chunk) {
            app(EventBuffer::class)->append($chunk);
        }

        return $events;
    }

    private function store(): void
    {
        while (app(BatchProcessor::class)->process(Dataset::HttpRequests, force: true) === BatchOutcome::Stored);
    }

    private function report(?AnalyticsScope $scope = null, string $period = '24h'): array
    {
        return app(AnalyticsReader::class)->report(Report::Requests, $scope ?? AnalyticsScope::branch($this->branch), TimeRange::parse($period), 10);
    }

    /** As if Redis had lost a counter it should have. */
    private function loseCounter(Bucket $bucket): void
    {
        $redis = app('redis')->connection('analytics');
        $epoch = $redis->command('get', ['analytics:live:epoch']);
        $start = $bucket->floor(time());
        $key = app(LiveKeys::class)->counters(AnalyticsScope::branch($this->branch), $bucket, $start);
        $deleted = $redis->command('del', [["{$key}@{$epoch}"]]);
        $this->assertSame(1, $deleted);
    }

    /** Live counting began before the period, so reports rest on the counters. */
    private function startEpochEarlier(): void
    {
        $redis = app('redis')->connection('analytics');
        $epoch = (string) ((time() - 2 * 86400) * 1000);
        $redis->command('set', ['analytics:live:epoch', $epoch]);
        $redis->command('zAdd', ["analytics:live:manifest@{$epoch}", '+inf', '#']);
        $redis->command('set', ['analytics:live:since', time() - 2 * 86400]);
    }

    // Section 7: 7,000 stored + 3,000 waiting = 10,000, with and without the live counters
    public function test_stored_and_waiting_events_add_up(): void
    {
        $this->startEpochEarlier();
        $this->append(7000);
        $this->store();
        $this->append(3000);

        $live = $this->report();
        $this->assertSame([10000, true, 0], [$live['totals']['requests'], $live['meta']['complete'], $live['meta']['pending_events']]);

        $this->loseCounter(Bucket::FiveMinute);
        $rebuilt = $this->report();
        $this->assertSame([10000, 3000], [$rebuilt['totals']['requests'], $rebuilt['meta']['pending_events']]);
        $this->assertSame([], $rebuilt['meta']['reasons']);
        $this->assertSame(10000, $rebuilt['by_status'][0]['requests']);
        $this->assertSame(5.0, $rebuilt['totals']['average_ms']);
        $this->assertSame(10000, array_sum(array_column($rebuilt['series'], 'requests')));

        // Events that come after the loss, and the rest being stored, change nothing else.
        $this->append(500);
        $this->assertSame(10500, $this->report()['totals']['requests']);
        $this->store();
        $after = $this->report();
        $this->assertSame([10500, 0], [$after['totals']['requests'], $after['meta']['pending_events']]);
    }

    public function test_a_batch_stored_but_not_settled_counts_once(): void
    {
        $this->append(200);
        $real = app(AnalyticsStore::class);
        $this->app->instance(AnalyticsStore::class, new class($real) implements AnalyticsStore {
            public function __construct(private AnalyticsStore $real) {}

            public function insert(Dataset $dataset, array $rows, string $token): void
            {
                $this->real->insert($dataset, $rows, $token);
                throw new RuntimeException('killed');
            }

            public function existing(Dataset $dataset, array $rows): array
            {
                return $this->real->existing($dataset, $rows);
            }
        });
        try {
            app(BatchProcessor::class)->process(Dataset::HttpRequests, force: true);
            $this->fail();
        } catch (RuntimeException) {
        }
        $this->app->instance(AnalyticsStore::class, $real);

        // Both stores hold all 200 now.
        $this->assertSame(200, app(EventBuffer::class)->stats(Dataset::HttpRequests)['length']);
        $this->assertSame(200, $this->report()['totals']['requests']);
        usleep(1100000);
        $this->store();
        $this->assertSame(200, $this->report()['totals']['requests']);
        $this->assertSame(200, (int) DB::connection('clickhouse')->select('SELECT sum(requests) AS n FROM http_requests_hourly WHERE tenant_id = ?', [$this->school])[0]['n']);
    }

    // 4
    public function test_an_empty_or_expired_cache_changes_no_number(): void
    {
        $this->startEpochEarlier();
        $this->append(10);
        $before = $this->report()['totals'];
        $redis = app('redis')->connection('analytics');
        foreach ($redis->command('keys', ['*analytics:cache:*']) as $key) {
            $redis->command('del', [substr($key, strlen(config('database.redis.options.prefix')))]);
        }
        $this->assertSame($before, $this->report()['totals']);
        $nothing = $this->report(AnalyticsScope::branch('branch-' . Str::random(8)));
        $this->assertSame([0, true], [$nothing['totals']['requests'], $nothing['meta']['complete']], 'A counter that never existed is a real zero.');
    }

    public function test_a_damaged_counter_is_replaced_and_keeps_no_event_out(): void
    {
        $this->append(5);
        $redis = app('redis')->connection('analytics');
        $epoch = $redis->command('get', ['analytics:live:epoch']);
        foreach ([Bucket::Hour, Bucket::FiveMinute] as $bucket) {
            $key = app(LiveKeys::class)->counters(AnalyticsScope::branch($this->branch), $bucket, $bucket->floor(time()));
            $redis->command('set', ["{$key}@{$epoch}", 'garbage']);
        }
        $this->append(5);
        $this->assertSame(10, app(EventBuffer::class)->stats(Dataset::HttpRequests)['length']);
        $this->assertSame(10, $this->report()['totals']['requests']);
    }

    // 13
    public function test_late_and_disordered_events_are_counted_in_their_own_hour(): void
    {
        $hour = Bucket::Hour->floor(time()) - 30 * 3600;
        foreach ([$hour + 50, $hour + 10, $hour - 3600, $hour + 3599] as $at) {
            $this->append(5, $at);
        }
        $this->append(5);

        foreach (['waiting' => 20, 'stored' => 0] as $state => $pending) {
            $report = app(AnalyticsReader::class)->report(Report::Requests, AnalyticsScope::branch($this->branch), TimeRange::parse(from: TimeRange::iso($hour - 3600), interval: 'hour'), 10);
            $byHour = array_column($report['series'], 'requests', 'at');
            $this->assertSame([5, 15, 25], [$byHour[TimeRange::iso($hour - 3600)], $byHour[TimeRange::iso($hour)], $report['totals']['requests']], $state);
            $this->store();
        }
        $this->assertSame([], app('redis')->connection('analytics')->command('hGetAll', ['analytics:late']));
    }

    public function test_without_clickhouse_the_past_is_unknown_and_not_zero(): void
    {
        $this->append(20, time() - 20 * 3600);
        $this->store();
        $this->append(3);
        $reconnect = $this->disconnectClickHouse();

        // Live counting began just now: nobody can answer for the day before.
        $this->expectExceptionObject(new ReportUnavailable('Analytics data cannot be read at the moment.'));
        try {
            $this->report();
        } finally {
            $reconnect();
        }
    }

    public function test_without_clickhouse_the_live_part_is_shown_and_the_gap_is_named(): void
    {
        $this->startEpochEarlier();
        $this->append(3);
        $reconnect = $this->disconnectClickHouse();
        $report = $this->report(period: '14d');
        $this->assertSame([3, false, true], [$report['totals']['requests'], $report['meta']['complete'], $report['meta']['degraded']]);
        $this->assertSame([AnalyticsReader::CLICKHOUSE_UNAVAILABLE], $report['meta']['reasons']);
        $this->assertNull($report['series'][0]['requests'], 'No invented zeros.');
        $this->assertSame(3, end($report['series'])['requests']);

        $reconnect();
        sleep(1);
        $report = $this->report(period: '14d');
        $this->assertSame([0, true], [$report['series'][0]['requests'], $report['meta']['complete']]);
    }

    public function test_without_redis_what_is_stored_is_shown_and_marked(): void
    {
        $this->append(8);
        $this->store();
        $this->killRedis();
        $report = $this->report();
        $this->assertSame([8, false], [$report['totals']['requests'], $report['meta']['complete']]);
        $this->assertSame([AnalyticsReader::REDIS_UNAVAILABLE], $report['meta']['reasons']);
        $this->assertNull($report['meta']['pending_events']);

        $this->startRedis();
        sleep(1);
        $this->append(2);
        $this->assertSame(10, $this->report()['totals']['requests']);
    }

    public function test_lost_events_are_named_in_the_reports_of_their_hour_only(): void
    {
        $this->startEpochEarlier();
        $this->append(2);
        app(LossLedger::class)->addCount(Dataset::HttpRequests, Bucket::Hour->floor(time()), 7, LossLedger::REDIS_UNAVAILABLE);
        for ($i = 0; $i < 2; $i++) { // first in the file of this server, then in ClickHouse
            $platform = $this->report(AnalyticsScope::platform());
            $this->assertSame([false, [AnalyticsReader::EVENTS_LOST], 7], [$platform['meta']['complete'], $platform['meta']['reasons'], $platform['meta']['lost_events']]);
            $this->assertNull($this->report()['meta']['lost_events'], 'The size of the platform is nobody else\'s business.');
            app(LossLedger::class)->collect();
            app(LossLedger::class)->export();
            app(LossLedger::class)->export();
            app('redis')->connection('analytics')->command('del', ['analytics:cache:losses']);
        }
        $this->assertSame([], app(LossLedger::class)->pending());
        $yesterday = app(AnalyticsReader::class)->report(Report::Requests, AnalyticsScope::platform(), TimeRange::parse(from: TimeRange::iso(time() - 40 * 3600), to: TimeRange::iso(time() - 20 * 3600), interval: 'hour'), 5);
        $this->assertTrue($yesterday['meta']['complete']);
    }

    // 18, 19, in the parts of a report that come from the buffer
    public function test_waiting_events_of_others_never_enter_a_report(): void
    {
        $this->append(4);
        $this->append(9, branch: 'branch-foreign');
        $this->assertSame(4, $this->report()['totals']['requests']);
        $this->assertSame(4, $this->report(AnalyticsScope::tenant($this->school))['totals']['requests']);
        $this->assertSame(['pending_events' => 4], array_intersect_key($this->report()['meta'], ['pending_events' => 1]));
    }

    // 18, 19, should a filter ever be forgotten: the policies of docs/analytics-operations.md
    public function test_row_policies_hide_other_schools_from_any_statement(): void
    {
        $this->append(4);
        $this->append(9, branch: 'branch-foreign');
        $this->store();
        $admin = DB::connection('clickhouse');
        $database = config('database.connections.clickhouse.database');
        $tables = ['http_requests', 'http_requests_hourly', 'application_events', 'application_events_hourly', 'application_errors', 'background_jobs', 'scheduler_events', 'notification_events', 'database_metrics', 'system_metrics'];
        $scope = "getSetting('SQL_scope') = 'platform' OR (getSetting('SQL_scope') = 'tenant' AND tenant_id = getSetting('SQL_scope_id')) OR (getSetting('SQL_scope') = 'branch' AND school_branch_id = getSetting('SQL_scope_id'))";
        try {
            $admin->statement("CREATE USER OR REPLACE sss_reader_test IDENTIFIED WITH plaintext_password BY 'reader-of-tests' SETTINGS readonly = 2");
            foreach ($tables as $table) {
                $admin->statement("GRANT SELECT ON {$database}.{$table} TO sss_reader_test");
                $admin->statement("CREATE ROW POLICY OR REPLACE sss_scope_test ON {$database}.{$table} USING {$scope} TO sss_reader_test");
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped('The ClickHouse user may not manage access: ' . mb_substr($e->getMessage(), 0, 100));
        }
        try {
            config(['database.connections.clickhouse_reader' => array_merge(config('database.connections.clickhouse'), ['username' => 'sss_reader_test', 'password' => 'reader-of-tests'])]);
            $this->assertSame(4, $this->report()['totals']['requests']);
            $this->assertSame(4, $this->report(AnalyticsScope::tenant($this->school))['totals']['requests']);
            $this->assertGreaterThanOrEqual(13, $this->report(AnalyticsScope::platform())['totals']['requests']);
            foreach ([Report::Database, Report::Errors, Report::Users, Report::Overview, Report::System] as $report) {
                $this->assertSame([], app(AnalyticsReader::class)->report($report, AnalyticsScope::platform(), TimeRange::parse('30d'), 5)['meta']['unavailable'], $report->value);
            }

            $reader = DB::connection('clickhouse_reader');
            $count = static fn (string $settings) => (int) $reader->select("SELECT count() AS n FROM http_requests {$settings}")[0]['n'];
            $this->assertSame(4, $count("SETTINGS SQL_scope = 'branch', SQL_scope_id = '{$this->branch}'"));
            $this->assertGreaterThanOrEqual(13, (int) $admin->select('SELECT count() AS n FROM http_requests')[0]['n'], 'The worker is not restricted.');
            try {
                $count('');
                $this->fail('A statement that names no scope must be refused.');
            } catch (\Illuminate\Database\QueryException|\ClickHouse\Exceptions\ParallelQueryException|\GuzzleHttp\Exception\RequestException $e) {
                $this->assertStringContainsString('SQL_scope', $e->getMessage());
            }
        } finally {
            foreach ($tables as $table) {
                $admin->statement("DROP ROW POLICY IF EXISTS sss_scope_test ON {$database}.{$table}");
            }
            $admin->statement('DROP USER IF EXISTS sss_reader_test');
        }
    }

    public function test_the_main_database_being_away_does_not_take_reports_with_it(): void
    {
        $this->append(3);
        $this->store();
        $this->mock(TenantDirectory::class)->shouldReceive('tenantOf')->andThrow(new RuntimeException('the main database is away'));
        $this->assertSame([3, true], [$this->report()['totals']['requests'], $this->report()['meta']['complete']]);
    }

    // 16
    public function test_ably_being_away_stops_neither_storing_nor_reading(): void
    {
        config(['analytics.publishing.enabled' => true, 'broadcasting.default' => 'broken']);
        app(Broadcasting::class)->extend('broken', fn () => new class extends \Illuminate\Broadcasting\Broadcasters\Broadcaster {
            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new RuntimeException('Ably is away');
            }
        });
        config(['broadcasting.connections.broken' => ['driver' => 'broken']]);
        $this->append(5);
        $this->assertSame(0, app(AnalyticsPublisher::class)->publish());
        $this->store();
        $this->assertSame(5, $this->report()['totals']['requests']);
    }

    // 17
    public function test_a_dashboard_that_missed_every_message_catches_up_by_asking(): void
    {
        $this->startEpochEarlier();
        $this->append(5);
        $read = fn () => app(AnalyticsReader::class)->report(Report::Realtime, AnalyticsScope::branch($this->branch), TimeRange::parse('1h'), 5);
        $first = $read();
        $this->append(6);
        $this->store();
        $second = $read();
        $this->assertSame([5, 11], [$first['last_5_minutes']['requests'], $second['last_5_minutes']['requests']]);
        $this->assertSame(11, $second['today']['requests']);
        $this->assertGreaterThan($first['seq'], $second['seq']);
    }

    public function test_aggregates_that_counted_twice_are_found_and_rebuilt(): void
    {
        $hour = Bucket::Hour->floor(time()) - 2 * 3600;
        $events = $this->append(6, $hour + 100);
        $this->store();
        // The same events once more, past every safeguard.
        $rows = array_map(fn ($event) => app(RowMapper::class)->row(Dataset::HttpRequests, json_encode($event->toArray())), $events);
        app(AnalyticsStore::class)->insert(Dataset::HttpRequests, $rows, (string) Str::uuid());

        $reconciler = app(Reconciler::class);
        $mine = static fn () => array_filter($reconciler->check(3), static fn ($d) => $d['check'] === 'hourly' && $d['hour'] === $hour);
        $this->assertNotEmpty($mine());
        $reconciler->repair('http_requests', $hour);
        $this->assertSame([], $mine());
        $this->assertSame(6, $this->report()['totals']['requests'], 'Raw rows stored twice are read once too.');
        $this->assertSame(6, (int) DB::connection('clickhouse')->select('SELECT sum(requests) AS n FROM http_requests_hourly WHERE tenant_id = ?', [$this->school])[0]['n']);
        // Other tests share the database, so only the command's view of a clean state is checked.
        $this->artisan('analytics:reconcile', ['--hours' => 3, '--repair' => true])->assertSuccessful();
        $this->assertSame([], $reconciler->check(3));
    }

    // 12 and 6 with processes of their own
    public function test_several_workers_at_once_one_of_them_killed(): void
    {
        $workers = [];
        $environment = [
            'ANALYTICS_ENABLED' => 'true', 'ANALYTICS_REDIS_HOST' => '127.0.0.1', 'ANALYTICS_REDIS_PORT' => (string) self::$redisPort, 'ANALYTICS_REDIS_DB' => '0',
            'CLICKHOUSE_HOST' => config('database.connections.clickhouse.host'), 'CLICKHOUSE_PORT' => (string) config('database.connections.clickhouse.port'),
            'CLICKHOUSE_DATABASE' => config('database.connections.clickhouse.database'), 'CLICKHOUSE_USERNAME' => config('database.connections.clickhouse.username'), 'CLICKHOUSE_PASSWORD' => (string) config('database.connections.clickhouse.password'),
            'ANALYTICS_BATCH_HTTP_REQUESTS' => '200', 'ANALYTICS_FLUSH_INTERVAL' => '0.2', 'ANALYTICS_LEASE_SECONDS' => '2', 'ANALYTICS_OUTBOX_ENABLED' => 'false', 'LOG_CHANNEL' => 'null', 'APP_KEY' => config('app.key'),
            'REDIS_PREFIX' => config('database.redis.options.prefix'),
        ];
        for ($i = 0; $i < 3; $i++) {
            $workers[$i] = new Process([PHP_BINARY, base_path('tests/analytics-artisan.php'), 'analytics:work', '--sleep=10', '--max-time=60'], base_path(), $environment);
            $workers[$i]->start();
        }
        try {
            $sent = 0;
            for ($round = 0; $round < 20; $round++) {
                $sent += count($this->append(200));
                if ($round === 12) {
                    $workers[0]->signal(SIGKILL);
                }
                usleep(50000);
            }
            for ($i = 0; $i < 100 && app(EventBuffer::class)->stats(Dataset::HttpRequests)['length'] > 0; $i++) {
                usleep(200000);
            }
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(5);
            }
        }
        $this->assertSame(0, app(EventBuffer::class)->stats(Dataset::HttpRequests)['length'], $workers[1]->getErrorOutput() . $workers[1]->getOutput());
        $counts = DB::connection('clickhouse')->select('SELECT count() AS n, uniqExact(event_id) AS u FROM http_requests WHERE tenant_id = ?', [$this->school])[0];
        $this->assertSame([$sent, $sent], [(int) $counts['n'], (int) $counts['u']]);
        $this->assertSame($sent, (int) DB::connection('clickhouse')->select('SELECT sum(requests) AS n FROM http_requests_hourly WHERE tenant_id = ?', [$this->school])[0]['n']);
        $this->assertSame($sent, $this->report()['totals']['requests']);
    }
}
