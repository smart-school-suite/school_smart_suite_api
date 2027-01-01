<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Buffer\AppendStatus;
use App\AnalyticsEngine\Buffer\BatchOutcome;
use App\AnalyticsEngine\Buffer\BatchProcessor;
use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Facades\Analytics;
use App\AnalyticsEngine\Monitoring\HealthReport;
use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Reliability\Maintenance;
use App\AnalyticsEngine\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\FakeAnalyticsStore;
use Tests\Concerns\UsesAnalyticsRedis;
use Tests\TestCase;
use Throwable;

/**
 * What happens to events when something breaks: a real Redis that is killed,
 * emptied and filled up, and a store that fails on demand. The same with a real
 * ClickHouse, and what reports say meanwhile: FailureReportTest.
 */
class FailureTest extends TestCase
{
    use RefreshDatabase, UsesAnalyticsRedis;

    private FakeAnalyticsStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AnalyticsStore::class, $this->store = new FakeAnalyticsStore());
        $this->enableAnalyticsRedis([
            'analytics.retry.base_seconds' => 0.02, 'analytics.retry.max_seconds' => 0.02, 'analytics.retry.lease_seconds' => 1,
            'analytics.outbox.confirm_after' => 1, 'analytics.redis.circuit_seconds' => 1,
        ]);
    }

    private function event(?string $id = null, string $branch = 'branch-1'): AnalyticsEvent
    {
        return app(EventFactory::class)->make('student.registered', ['n' => 1], new ContextData('school-1', $branch), eventId: $id);
    }

    private function request(): AnalyticsEvent
    {
        return app(EventFactory::class)->make('http.request', ['method' => 'GET', 'route' => '/x', 'status' => 200, 'duration_ms' => 5], new ContextData('school-1', 'branch-1'), EventCategory::Http);
    }

    private function append(int $count): array
    {
        $events = array_map(fn () => $this->event(), range(1, $count));
        app(EventBuffer::class)->append($events);

        return array_map(static fn ($event) => $event->eventId, $events);
    }

    private function process(bool $ignoreCrash = false): ?BatchOutcome
    {
        try {
            return app(BatchProcessor::class)->process(Dataset::ApplicationEvents, force: true);
        } catch (RuntimeException $e) {
            if (! $ignoreCrash) {
                throw $e;
            }

            return null;
        }
    }

    /** Works until nothing is left, as the worker does. */
    private function drain(): void
    {
        for ($i = 0; $i < 50 && app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length'] > 0; $i++) {
            $this->process();
            usleep(25000);
        }
    }

    private function assertStoredOnce(array $ids): void
    {
        sort($ids);
        $stored = $this->store->stored;
        ksort($stored);
        $this->assertSame(array_fill_keys($ids, 1), $stored);
    }

    private function dead(): int
    {
        return app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['dead'];
    }

    /** The outbox looks for its events after a delay that grows. */
    private function passTime(): void
    {
        DB::table('analytics_outbox')->update(['available_at' => time() - 1]);
    }

    // 1
    public function test_redis_is_down_while_events_are_collected(): void
    {
        $this->killRedis();
        Analytics::track('student.registered', ['n' => 1]);
        Analytics::increment('import.rows', 5);
        Analytics::flush();
        $started = microtime(true);
        Analytics::track('student.registered', ['n' => 2]);
        Analytics::flush();
        $this->assertLessThan(0.3, microtime(true) - $started, 'After the first failure nobody waits for Redis.');

        $ids = DB::table('analytics_outbox')->pluck('event_id')->all();
        $this->assertCount(2, $ids, 'Business events wait in the database.');
        $this->assertSame([['dataset' => 'system_metrics', 'reason' => LossLedger::REDIS_UNAVAILABLE, 'events' => 1]], array_map(static fn ($loss) => array_diff_key($loss, ['hour' => 1]), app(LossLedger::class)->local()), 'Metrics are given up, on the record.');

        $this->startRedis();
        sleep(1);
        app(Maintenance::class)->tick(all: true);
        $this->drain();
        $this->assertStoredOnce($ids);
        $this->assertSame([], app(LossLedger::class)->local());
        $this->assertSame(1, array_sum(array_column(app(LossLedger::class)->pending(), 'events')));
        $this->passTime();
        app(Maintenance::class)->tick(all: true);
        $this->assertDatabaseCount('analytics_outbox', 0);
    }

    // 2, 6
    public function test_redis_restarts_with_events_and_an_open_batch(): void
    {
        $ids = $this->append(5);
        app(Maintenance::class)->tick(all: true);
        $claimed = app(EventBuffer::class)->claim(Dataset::ApplicationEvents, force: true);
        $ids = [...$ids, ...$this->append(3)];

        $this->killRedis();
        $this->startRedis();
        $this->assertSame(8, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length']);
        app(Maintenance::class)->tick(all: true);
        $this->assertContains(LossLedger::REDIS_RESTARTED, array_column(app(LossLedger::class)->pending(), 'reason'), 'The restart is on record.');

        sleep(1); // The worker that had claimed the batch is gone; its lease runs out.
        $again = app(EventBuffer::class)->claim(Dataset::ApplicationEvents, force: true);
        $this->assertSame([$claimed->id, $claimed->records], [$again->id, $again->records]);
        app(EventBuffer::class)->release($again, 0, true, 'test');
        $this->drain();
        $this->assertStoredOnce($ids);
    }

    // 3, Redis loses everything
    public function test_important_events_survive_a_redis_that_lost_everything(): void
    {
        $this->app->instance(AnalyticsStore::class, $this->store);
        Analytics::critical('tuition_fee.paid', ['amount' => 1]);
        Analytics::critical('tuition_fee.paid', ['amount' => 2]);
        $ids = DB::table('analytics_outbox')->pluck('event_id')->all();
        app(Maintenance::class)->tick(all: true);
        $this->assertSame(2, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length']);

        $this->killRedis();
        $this->wipeRedisDisk();
        $this->startRedis();
        $this->assertSame(0, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length']);

        $this->passTime();
        app(Maintenance::class)->tick(all: true);
        $this->drain();
        $this->assertStoredOnce($ids);
        $this->assertDatabaseCount('analytics_outbox', 2);
        $this->passTime();
        app(Maintenance::class)->tick(all: true);
        $this->assertDatabaseCount('analytics_outbox', 0);
    }

    public function test_an_event_gone_from_redis_although_its_id_is_remembered_comes_back(): void
    {
        Analytics::critical('tuition_fee.paid', ['amount' => 1]);
        $ids = DB::table('analytics_outbox')->pluck('event_id')->all();
        app(Maintenance::class)->tick(all: true);
        app('redis')->connection('analytics')->command('del', ['analytics:buffer:application_events']);
        $this->passTime();
        app(Maintenance::class)->tick(all: true);
        $this->drain();
        $this->assertStoredOnce($ids);
    }

    public function test_an_important_event_shares_the_fate_of_its_transaction(): void
    {
        try {
            DB::transaction(function () {
                Analytics::critical('tuition_fee.paid', ['amount' => 1]);
                $this->assertDatabaseCount('analytics_outbox', 1);
                throw new RuntimeException('the payment failed');
            });
        } catch (RuntimeException) {
        }
        $this->assertDatabaseCount('analytics_outbox', 0);

        DB::transaction(fn () => Analytics::critical('tuition_fee.paid', ['amount' => 1]));
        $this->assertDatabaseCount('analytics_outbox', 1);
    }

    public function test_a_missing_outbox_table_fails_no_business_change(): void
    {
        \Illuminate\Support\Facades\Schema::drop('analytics_outbox');
        $this->assertSame('saved', DB::transaction(function () {
            Analytics::critical('tuition_fee.paid', ['amount' => 1]);

            return 'saved';
        }));
        // The queued job (run at once in tests) took its place.
        $this->assertSame(1, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length']);
    }

    // 5
    public function test_a_full_redis_keeps_what_it_has_and_can_be_emptied(): void
    {
        $ids = $this->append(300);
        $redis = app('redis')->connection('analytics');
        $redis->command('config', ['set', 'maxmemory-policy', 'noeviction']);
        $redis->command('config', ['set', 'maxmemory', '1mb']);
        try {
            Analytics::track('student.registered', ['n' => 1]);
            Analytics::flush();
            $rescued = DB::table('analytics_outbox')->pluck('event_id')->all();
            $this->assertCount(1, $rescued, 'What does not fit waits in the database.');

            $this->process();
            $this->assertStoredOnce($ids);
            $this->assertSame(0, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length'], 'The worker can empty a full Redis.');
        } finally {
            $redis->command('config', ['set', 'maxmemory', '0']);
        }
        sleep(1);
        app(Maintenance::class)->tick(all: true);
        $this->drain();
        $this->assertStoredOnce([...$ids, ...$rescued]);
    }

    public function test_the_engine_slows_down_before_redis_is_full(): void
    {
        $this->append(3);
        $redis = app('redis')->connection('analytics');
        $used = $redis->command('info')['used_memory'];
        $check = function (float $share) use ($redis, $used) {
            $redis->command('config', ['set', 'maxmemory', (string) (int) ($used / $share)]);
            app()->make(Maintenance::class)->tick(all: true);
        };
        try {
            $check(0.85);
            $this->assertSame([AppendStatus::Shed], app(EventBuffer::class)->append([$this->request()]));
            $this->assertSame([AppendStatus::Stored], app(EventBuffer::class)->append([$this->event()]), 'Business events are still stored.');
            $this->assertNotNull(app(\App\AnalyticsEngine\Query\LiveRepository::class)->epoch());
            $check(0.94);
            app(EventBuffer::class)->append([$this->event()]);
            $this->assertNull(app(\App\AnalyticsEngine\Query\LiveRepository::class)->epoch(), 'Live counting gave way.');
            $check(0.5);
            $this->assertSame([AppendStatus::Stored], app(EventBuffer::class)->append([$this->request()]));
        } finally {
            $redis->command('config', ['set', 'maxmemory', '0']);
        }
    }

    // 7, 8, 10
    public function test_a_worker_that_dies_or_gets_no_answer_loses_and_repeats_nothing(): void
    {
        foreach (['crash_before_storing', 'crash_after_storing', 'timeout_after_storing'] as $mode) {
            $this->store->stored = [];
            $ids = $this->append(4);
            $this->store->mode = $mode;
            $this->process(ignoreCrash: true);
            $this->store->mode = null;
            $this->assertSame(4, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length'], 'Nothing leaves the buffer without an answer.');
            usleep(1100000);
            $this->drain();
            $this->assertStoredOnce($ids);
        }
    }

    // 8 together with a Redis that forgot the claim
    public function test_a_lost_claim_does_not_store_events_twice(): void
    {
        $ids = $this->append(4);
        $this->store->mode = 'crash_after_storing';
        $this->process(ignoreCrash: true);
        $this->store->mode = null;
        foreach (['leases', 'batches', 'state'] as $part) {
            app('redis')->connection('analytics')->command('del', ["analytics:{$part}:application_events"]);
        }
        $ids = [...$ids, ...$this->append(2)];
        $this->drain();
        $this->assertStoredOnce($ids);
        $this->assertSame(4, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['deduplicated_total']);
    }

    public function test_a_lost_cursor_does_not_hand_out_open_batches_again(): void
    {
        $this->append(3);
        $open = app(EventBuffer::class)->claim(Dataset::ApplicationEvents, force: true);
        $this->append(2);
        app('redis')->connection('analytics')->command('del', ['analytics:state:application_events']);
        $next = app(EventBuffer::class)->claim(Dataset::ApplicationEvents, force: true);
        $this->assertCount(2, $next->records);
        $this->assertSame([], array_intersect_key($open->records, $next->records));
    }

    // 9
    public function test_clickhouse_is_down_for_long(): void
    {
        $ids = $this->append(3);
        $this->store->mode = 'down';
        for ($i = 0; $i < 12; $i++) {
            $this->process();
            usleep(25000);
        }
        $ids = [...$ids, ...$this->append(3)];
        $this->store->mode = null;
        $this->drain();
        $this->assertStoredOnce($ids);
        $this->assertSame(0, $this->dead());
    }

    public function test_a_long_outage_ends_in_shedding_and_refusals_never_in_silence(): void
    {
        config(['analytics.buffer.max_length' => 10, 'analytics.buffer.shed_at' => 0.8]);
        app(EventBuffer::class)->append(array_map(fn () => $this->request(), range(1, 12)));
        for ($i = 0; $i < 12; $i++) {
            Analytics::track('student.registered', ['n' => $i]);
        }
        Analytics::flush();
        $this->assertSame(2, DB::table('analytics_outbox')->count(), 'Business events beyond the limit go to the database.');
        $this->assertSame([['http_requests', LossLedger::SHED, 4]], array_map(static fn ($loss) => [$loss['dataset'], $loss['reason'], $loss['events']], app(LossLedger::class)->pending()));
    }

    // 11
    public function test_the_same_event_arrives_many_times(): void
    {
        $id = (string) Str::uuid();
        $events = array_map(fn () => $this->event($id), range(1, 5));
        app(EventBuffer::class)->append($events);
        app(EventBuffer::class)->append($events);
        $this->drain();
        // Again, long after Redis forgot the id.
        app(EventBuffer::class)->forget($id);
        app(EventBuffer::class)->append($events);
        $this->drain();
        $this->assertStoredOnce([$id]);
    }

    public function test_a_refused_event_is_not_taken_for_a_duplicate_later(): void
    {
        config(['analytics.buffer.max_length' => 2]);
        $this->append(2);
        $event = $this->event((string) Str::uuid());
        $this->assertSame([AppendStatus::Refused], app(EventBuffer::class)->append([$event]));
        $this->drain();
        $this->assertSame([AppendStatus::Stored], app(EventBuffer::class)->append([$event]));
    }

    // 12
    public function test_a_slow_worker_cannot_disturb_the_one_that_took_over(): void
    {
        $this->append(2);
        $buffer = app(EventBuffer::class);
        $slow = $buffer->claim(Dataset::ApplicationEvents, force: true);
        usleep(1100000);
        $fast = $buffer->claim(Dataset::ApplicationEvents, force: true);
        $this->assertSame($slow->id, $fast->id);
        $this->assertFalse($buffer->extend($slow));
        $this->assertFalse($buffer->release($slow, 0, false, 'late'));
        $this->assertNull($buffer->claim(Dataset::ApplicationEvents, force: true), 'The batch still belongs to the second worker.');
        $this->assertTrue($buffer->settle($fast, stored: 2));
        $this->assertFalse($buffer->settle($slow, stored: 2));
        $this->assertSame(0, $buffer->stats(Dataset::ApplicationEvents)['inflight']);
    }

    // 14
    public function test_bad_events_are_set_aside_and_the_others_stored(): void
    {
        $ids = $this->append(40);
        $this->store->refuses = [$ids[7], $ids[31]];
        app('redis')->connection('analytics')->command('xAdd', ['analytics:buffer:application_events', '*', ['e' => '{"half an']]);
        $this->drain();

        $this->assertStoredOnce(array_values(array_diff($ids, $this->store->refuses)));
        $letters = app(EventBuffer::class)->deadLetters(Dataset::ApplicationEvents, 10);
        $this->assertCount(3, $letters);
        $byId = array_column($letters, null, 'event_id');
        $letter = $byId[$ids[7]];
        $this->assertSame('Cannot parse input', $letter['reason']);
        $this->assertSame(5, $letter['attempts']);
        $this->assertNotEmpty($letter['errors']);
        $this->assertSame('Cannot parse input', $letter['errors'][0]['error']);
        $this->assertGreaterThanOrEqual($letter['first_failed_at'], $letter['failed_at']);
        $this->assertSame($ids[7], json_decode($letter['event'], true)['event_id'], 'The original event is kept.');
    }

    // 15
    public function test_dead_letters_are_replayed_under_their_own_ids(): void
    {
        $ids = $this->append(4);
        $this->store->refuses = [$ids[0], $ids[1]];
        $this->drain();
        $this->assertSame(2, $this->dead());

        $this->store->refuses = [];
        $letters = app(EventBuffer::class)->deadLetters(Dataset::ApplicationEvents, 10);
        $this->artisan('analytics:dead-letters', ['dataset' => 'application_events', '--replay' => true, '--id' => [$letters[0]['id']]])->assertSuccessful();
        $this->assertSame(1, $this->dead());
        $this->artisan('analytics:dead-letters', ['dataset' => 'application_events', '--replay' => true])->assertSuccessful();
        $this->drain();
        $this->assertStoredOnce($ids);
        $this->assertSame(0, $this->dead());
    }

    public function test_dead_letters_that_make_room_are_entered_as_lost(): void
    {
        config(['analytics.buffer.dead_letter_max_length' => 2]);
        $this->store->refuses = $this->append(3);
        $this->drain();
        $this->assertSame(2, $this->dead());
        $this->assertSame([['dead_letters_full', 1]], array_map(static fn ($loss) => [$loss['reason'], $loss['events']], app(LossLedger::class)->pending()));
    }

    // 20
    public function test_a_large_backlog_is_worked_off(): void
    {
        config(['analytics.buffer.datasets.application_events.batch_size' => 1000]);
        $ids = [];
        for ($i = 0; $i < 60; $i++) {
            $ids = [...$ids, ...$this->append(100)];
        }
        $this->drain();
        $this->assertStoredOnce($ids);
        $this->assertSame(6, $this->store->inserts);
    }

    public function test_events_that_vanish_from_redis_are_noticed(): void
    {
        $this->append(3);
        $batch = app(EventBuffer::class)->claim(Dataset::ApplicationEvents, force: true);
        app('redis')->connection('analytics')->command('xDel', ['analytics:buffer:application_events', [array_key_first($batch->records)]]);
        usleep(1100000);
        $this->drain();
        $this->assertSame([LossLedger::MISSING_FROM_BUFFER], array_column(app(LossLedger::class)->local(), 'reason'));
    }

    public function test_only_one_caller_tests_whether_redis_is_back(): void
    {
        $breaker = app(CircuitBreaker::class);
        $breaker->trip();
        $this->assertTrue($breaker->open());
        sleep(1);
        $this->assertFalse($breaker->open(), 'One may try.');
        $this->assertTrue($breaker->open(), 'The others wait for the result.');
        $breaker->reset();
        $this->assertFalse($breaker->open());
    }

    public function test_health_tells_what_is_wrong(): void
    {
        $status = static fn () => array_column(app(HealthReport::class)->collect()['checks'], 'status', 'name');
        $this->append(1);
        $this->assertSame('critical', $status()['workers']);
        app(Maintenance::class)->tick(all: true);
        $this->assertSame(['ok', 'ok', 'ok'], [$status()['workers'], $status()['redis'], $status()['dead_letters']]);
        $this->assertSame('ok', $status()['redis_persistence']);

        $this->killRedis();
        $down = $status();
        $this->assertSame('critical', $down['redis']);
        $this->assertSame('ok', $down['outbox_age']);
        $this->artisan('analytics:health')->assertExitCode(2);
        $this->startRedis();
    }
}
