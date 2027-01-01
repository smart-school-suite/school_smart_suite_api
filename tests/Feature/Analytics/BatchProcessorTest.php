<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Buffer\BatchOutcome;
use App\AnalyticsEngine\Buffer\BatchProcessor;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Facades\Analytics;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use Illuminate\Support\Carbon;
use Tests\Concerns\UsesAnalytics;
use Tests\TestCase;

class BatchProcessorTest extends TestCase
{
    use UsesAnalytics;

    private object $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 12:00:00');
        $this->enableAnalytics(['analytics.buffer.datasets.application_events.batch_size' => 3, 'analytics.retry.max_attempts' => 2], instrument: false);
        $this->store = new class implements AnalyticsStore {
            public array $inserts = [];
            public ?\Throwable $fail = null;

            public function insert(Dataset $dataset, array $rows, string $token): void
            {
                $this->inserts[] = [$token, count($rows)];
                if ($this->fail) {
                    throw $this->fail;
                }
            }

            public function existing(Dataset $dataset, array $rows): array
            {
                return [];
            }
        };
        $this->app->instance(AnalyticsStore::class, $this->store);
    }

    private function track(int $events): void
    {
        for ($i = 0; $i < $events; $i++) {
            Analytics::track('student.registered', ['n' => $i]);
        }
        Analytics::flush();
    }

    private function process(bool $force = false): BatchOutcome
    {
        return app(BatchProcessor::class)->process(Dataset::ApplicationEvents, $force);
    }

    public function test_a_batch_waits_for_its_size_or_its_age(): void
    {
        $this->track(2);
        $this->assertSame(BatchOutcome::Idle, $this->process());

        $this->track(2);
        $this->assertSame(BatchOutcome::Stored, $this->process());
        $this->assertSame(3, $this->store->inserts[0][1]);

        $this->assertSame(BatchOutcome::Idle, $this->process());
        Carbon::setTestNow(Carbon::now()->addSeconds(6));
        $this->assertSame(BatchOutcome::Stored, $this->process());
        $this->assertSame(1, $this->store->inserts[1][1]);
        $this->assertSame(0, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['length']);
    }

    public function test_a_forced_flush_does_not_wait(): void
    {
        $this->track(1);
        $this->assertSame(BatchOutcome::Stored, $this->process(force: true));
    }

    public function test_while_clickhouse_is_away_the_same_batch_waits_without_limit(): void
    {
        $this->track(3);
        $this->store->fail = new StoreUnavailable('down');
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(BatchOutcome::StoreUnavailable, $this->process());
            $this->assertSame(BatchOutcome::Idle, $this->process(), 'It is not tried again before the delay.');
            Carbon::setTestNow(Carbon::now()->addSeconds(301));
        }
        $this->store->fail = null;
        $this->assertSame(BatchOutcome::Stored, $this->process());

        $this->assertCount(1, array_unique(array_column($this->store->inserts, 0)), 'Every attempt uses the same token.');
        $this->assertSame(0, app(EventBuffer::class)->stats(Dataset::ApplicationEvents)['dead']);
    }

    public function test_a_refused_batch_becomes_dead_letters_that_can_be_replayed(): void
    {
        $this->track(3);
        $this->store->fail = new StoreRejected('bad data');
        $this->assertSame(BatchOutcome::Rejected, $this->process());
        Carbon::setTestNow(Carbon::now()->addSeconds(301));
        $this->assertSame(BatchOutcome::DeadLettered, $this->process());

        $buffer = app(EventBuffer::class);
        $this->assertSame(3, $buffer->stats(Dataset::ApplicationEvents)['dead']);
        $this->assertSame('bad data', $buffer->deadLetters(Dataset::ApplicationEvents, 1)[0]['reason']);

        $this->store->fail = null;
        $this->assertSame(3, $buffer->replayDeadLetters(Dataset::ApplicationEvents, 10));
        $this->assertSame(BatchOutcome::Stored, $this->process());
    }

    public function test_the_delay_grows_and_is_bounded(): void
    {
        $processor = app(BatchProcessor::class);
        $this->assertLessThanOrEqual(2, $processor->delay(1));
        $this->assertGreaterThanOrEqual(8, $processor->delay(4));
        $this->assertLessThanOrEqual(300, $processor->delay(50));
    }
}
