<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\Concerns\UsesAnalytics;
use Tests\TestCase;

class IngestApiTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers, UsesAnalytics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        $this->enableAnalytics(['analytics.ingest.sources.timetable-scheduler.secret' => 'test-secret'], instrument: false);
    }

    private function send(array $events, string $secret = 'test-secret', ?int $time = null, string $source = 'timetable-scheduler'): TestResponse
    {
        $body = json_encode(['events' => $events]);
        $time ??= time();

        return $this->call('POST', '/api/v1/analytics/ingest', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_ANALYTICS_SOURCE' => $source,
            'HTTP_X_ANALYTICS_TIMESTAMP' => (string) $time, 'HTTP_X_ANALYTICS_SIGNATURE' => hash_hmac('sha256', "{$time}.{$body}", $secret),
        ], content: $body);
    }

    private function event(array $changes = []): array
    {
        return $changes + [
            'event_id' => (string) Str::uuid(), 'event_name' => 'scheduler.completed', 'occurred_at' => now()->toIso8601String(), 'school_branch_id' => 'branch-1',
            'properties' => ['engine' => 'semester', 'duration_ms' => 4200, 'courses' => 30, 'score' => 0.97],
        ];
    }

    public function test_a_signed_batch_is_accepted_event_by_event(): void
    {
        $good = $this->event(['tenant_id' => 'school-9']);
        $this->send([
            $good, $good, $this->event(['event_name' => 'authentication.login']), $this->event(['school_branch_id' => 'nowhere']),
            $this->event(['properties' => ['duration_ms' => 'long']]), $this->event(['occurred_at' => '2026-01-01 10:00']), 'text',
        ])->assertStatus(202)
            ->assertJsonPath('data.accepted', 1)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.rejected', 5);

        [$stored] = $this->recorded(Dataset::SchedulerEvents);
        $this->assertSame(['school-1', 'timetable-scheduler', $good['event_id']], [$stored['tenant_id'], $stored['source'], $stored['event_id']], 'The tenant is looked up, not believed.');
        $this->assertCount(1, $this->recorded());
    }

    public function test_requests_without_a_valid_signature_are_refused(): void
    {
        $this->send([$this->event()], secret: 'wrong')->assertUnauthorized();
        $this->send([$this->event()], time: time() - 3600)->assertUnauthorized();
        $this->send([$this->event()], source: 'someone')->assertUnauthorized();
        config(['analytics.ingest.sources.timetable-scheduler.secret' => null]);
        $this->send([$this->event()], secret: '')->assertUnauthorized();
        $this->assertSame([], $this->recorded());
    }

    public function test_the_sender_is_told_to_retry_when_events_cannot_be_stored(): void
    {
        app(CircuitBreaker::class)->trip();
        $this->send([$this->event()])->assertStatus(503)->assertHeader('Retry-After');
    }

    public function test_limits(): void
    {
        $this->send([])->assertUnprocessable();
        config(['analytics.ingest.max_events' => 1]);
        $this->send([$this->event(), $this->event()])->assertUnprocessable();
        config(['analytics.ingest.max_bytes' => 10]);
        $this->send([$this->event()])->assertStatus(413);
    }
}
