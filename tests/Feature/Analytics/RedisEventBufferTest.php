<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Buffer\AppendStatus;
use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\LiveRepository;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\UsesAnalyticsRedis;
use Tests\TestCase;

/** The Lua scripts against a real Redis. */
class RedisEventBufferTest extends TestCase
{
    use UsesAnalyticsRedis;

    private AnalyticsRedis $redis;
    private EventBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = $this->enableAnalyticsRedis([
            'analytics.buffer.flush_interval' => 0.3,
            'analytics.buffer.datasets.application_events.batch_size' => 3,
            'analytics.retry.lease_seconds' => 1,
        ]);
        $this->buffer = app(EventBuffer::class);
    }

    private function event(int $n = 0, ?string $id = null, bool $critical = false): AnalyticsEvent
    {
        return app(EventFactory::class)->make('student.registered', ['n' => $n], new ContextData(tenantId: 'school-1', schoolBranchId: 'branch-1'), eventId: $id, critical: $critical);
    }

    private function request(int $status = 200, float $ms = 20, string $user = 'u1', string $branch = 'branch-1', string $route = '/api/x/{id}'): AnalyticsEvent
    {
        return app(EventFactory::class)->make('http.request', ['method' => 'GET', 'route' => $route, 'status' => $status, 'duration_ms' => $ms],
            new ContextData(tenantId: 'school-1', schoolBranchId: $branch, userId: $user, userType: 'student', application: 'web'), EventCategory::Http);
    }

    public function test_batches_form_by_size_and_by_age_and_keep_order(): void
    {
        $this->buffer->append(array_map(fn ($n) => $this->event($n), range(1, 5)));

        $first = $this->buffer->claim(Dataset::ApplicationEvents);
        $this->assertSame([1, 2, 3], array_map(fn ($record) => json_decode($record, true)['properties']['n'], array_values($first->records)));
        $this->assertNull($this->buffer->claim(Dataset::ApplicationEvents), 'Two records are neither enough nor old enough.');

        usleep(350000);
        $second = $this->buffer->claim(Dataset::ApplicationEvents);
        $this->assertCount(2, $second->records);
        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($this->buffer->claim(Dataset::ApplicationEvents, force: true), 'A claimed record is handed out once.');

        $this->assertTrue($this->buffer->settle($first, stored: 3));
        $this->assertSame(2, $this->buffer->stats(Dataset::ApplicationEvents)['length'], 'Records leave the buffer only when settled.');
        $this->assertTrue($this->buffer->settle($second, stored: 2));
        $this->assertFalse($this->buffer->settle($second), 'Settling again does nothing.');
        $stats = $this->buffer->stats(Dataset::ApplicationEvents);
        $this->assertSame([0, 5, 5], [$stats['length'], $stats['accepted_total'], $stats['stored_total']]);
    }

    public function test_the_batch_of_a_dead_worker_is_handed_out_again_unchanged(): void
    {
        $this->buffer->append([$this->event(1), $this->event(2)]);
        $lost = $this->buffer->claim(Dataset::ApplicationEvents, force: true);
        $this->buffer->append([$this->event(3)]);
        usleep(1100000);

        $again = $this->buffer->claim(Dataset::ApplicationEvents);
        $this->assertSame([$lost->id, 2, $lost->records], [$again->id, $again->attempt, $again->records]);
    }

    public function test_a_released_batch_waits_for_its_delay(): void
    {
        $this->buffer->append([$this->event()]);
        $batch = $this->buffer->claim(Dataset::ApplicationEvents, force: true);
        $this->buffer->release($batch, 0.2, true, 'down');
        $this->assertSame('down', $this->buffer->stats(Dataset::ApplicationEvents)['last_error']);
        $this->assertNull($this->buffer->claim(Dataset::ApplicationEvents, force: true));
        usleep(250000);
        $this->assertSame(1, $this->buffer->claim(Dataset::ApplicationEvents)->attempt, 'An outage does not use up attempts.');
    }

    public function test_dead_letters_are_kept_and_replayed(): void
    {
        $this->buffer->append([$this->event(1), $this->event(2)]);
        $batch = $this->buffer->claim(Dataset::ApplicationEvents, force: true);
        $ids = array_map('strval', array_keys($batch->records));
        $this->buffer->settle($batch, [$ids[0] => 'unreadable']);

        $letters = $this->buffer->deadLetters(Dataset::ApplicationEvents, 10);
        $this->assertCount(1, $letters);
        $this->assertSame('unreadable', $letters[0]['reason']);
        $this->assertSame(1, $this->buffer->replayDeadLetters(Dataset::ApplicationEvents, 10));
        $this->assertSame([1, 0], [$this->buffer->stats(Dataset::ApplicationEvents)['length'], $this->buffer->stats(Dataset::ApplicationEvents)['dead']]);
    }

    public function test_an_event_with_its_own_id_is_stored_and_counted_once(): void
    {
        $id = (string) Str::uuid();
        $this->assertSame([AppendStatus::Stored, AppendStatus::Duplicate], $this->buffer->append([$this->event(1, $id), $this->event(1, $id)]));
        $this->assertSame([AppendStatus::Duplicate], $this->buffer->append([$this->event(1, $id)]));
        $this->assertSame(1, $this->buffer->stats(Dataset::ApplicationEvents)['length']);
        $this->assertSame(1, $this->minute(AnalyticsScope::platform())['events']);
    }

    public function test_a_full_buffer_sheds_requests_and_refuses_critical_events_but_never_grows(): void
    {
        config(['analytics.buffer.max_length' => 10]);
        $statuses = $this->buffer->append(array_map(fn () => $this->request(), range(1, 12)));
        $this->assertCount(8, array_keys($statuses, AppendStatus::Stored, true));
        $this->assertSame(AppendStatus::Shed, $statuses[11]);
        $this->assertSame(12, $this->minute(AnalyticsScope::platform())['http_total'], 'Shed requests still count live.');

        $this->buffer->append(array_map(fn ($n) => $this->event($n), range(1, 10)));
        $id = (string) Str::uuid();
        $this->assertSame([AppendStatus::Refused], $this->buffer->append([$this->event(1, $id, critical: true)]));
        $this->buffer->settle($this->buffer->claim(Dataset::ApplicationEvents));
        $this->assertSame([AppendStatus::Stored], $this->buffer->append([$this->event(1, $id, critical: true)]), 'A refused event is not remembered as seen.');
    }

    public function test_live_counters_are_kept_per_scope_with_an_expiry(): void
    {
        $this->buffer->append([$this->request(), $this->request(500, 700), $this->request(404, 20, 'u2', 'branch-2')]);

        $platform = $this->minute(AnalyticsScope::platform());
        $this->assertSame([3, 1, 1, 740000], [$platform['http_total'], $platform['http_4xx'], $platform['http_5xx'], $platform['http_us']]);
        $this->assertSame(3, $this->minute(AnalyticsScope::tenant('school-1'))['http_total']);
        $this->assertSame(2, $this->minute(AnalyticsScope::branch('branch-1'))['http_total']);
        $this->assertSame(1, $this->minute(AnalyticsScope::branch('branch-2'))['http_total']);
        $this->assertSame([], $this->minute(AnalyticsScope::tenant('school-2')));

        $live = app(LiveRepository::class);
        $hour = Bucket::Hour->floor(time());
        $this->assertSame(3, $live->breakdown($live->epoch(), 'endpoints', AnalyticsScope::platform(), [$hour])['GET /api/x/{id}']['total']);
        $this->assertSame(['branch-1', 'branch-2'], array_keys($live->breakdown($live->epoch(), 'branches', AnalyticsScope::tenant('school-1'), [$hour])));
        $this->assertSame(2, $live->activeUsers(AnalyticsScope::platform())[5]);
        $this->assertSame(1, $live->activeUsers(AnalyticsScope::branch('branch-1'), 'app:web')[5]);
        $this->assertSame(2, $live->uniqueUsers($live->epoch(), AnalyticsScope::platform(), [Bucket::Day->floor(time())]));

        $connection = $this->redis->connection();
        foreach ($connection->command('keys', ['*']) as $key) {
            $name = substr($key, strlen(config('database.redis.options.prefix')));
            if (preg_match('/^analytics:(live:(counters|breakdown|users)|active|seen)/', $name)) {
                if (str_starts_with($name, 'analytics:live:') && ! str_contains($name, '@')) {
                    $this->fail("{$name} belongs to no epoch");
                }
                $this->assertGreaterThan(0, $connection->command('ttl', [$name]), "{$name} never expires");
            }
        }
    }

    public function test_a_breakdown_stops_growing_at_its_limit(): void
    {
        config(['analytics.live.breakdown_max_members' => 2]);
        $this->buffer->append(array_map(fn ($n) => $this->request(route: "/r{$n}"), [1, 2, 3, 4, 1]));
        $live = app(LiveRepository::class);
        $rows = $live->breakdown($live->epoch(), 'endpoints', AnalyticsScope::platform(), [Bucket::Hour->floor(time())]);
        $this->assertCount(3, $rows);
        $this->assertArrayHasKey('__other__', $rows);
        $this->assertSame(5, array_sum(array_column($rows, 'total')), 'Nothing is dropped: the rest is counted together.');
    }

    public function test_switching_live_counting_off_ends_the_period_redis_answers_for(): void
    {
        $this->buffer->append([$this->event()]);
        $this->assertNotNull(app(LiveRepository::class)->epoch());
        config(['analytics.live.enabled' => false]);
        $this->buffer->append([$this->event()]);
        config(['analytics.live.enabled' => true]);
        $this->assertNull(app(LiveRepository::class)->epoch());
    }

    private function minute(AnalyticsScope $scope): array
    {
        $minute = Bucket::Minute->floor(Carbon::now()->getTimestamp());
        $live = app(LiveRepository::class);
        // The clock may pass a minute between writing and reading.
        return array_reduce($live->counters($live->epoch(), $scope, Bucket::Minute, [$minute - 60, $minute]), \App\AnalyticsEngine\Query\Measures::add(...), []);
    }
}
