<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Buffer\EventIngestor;
use App\AnalyticsEngine\Buffer\InMemoryEventBuffer;
use App\AnalyticsEngine\Context\AnalyticsContext;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Facades\Analytics;
use App\AnalyticsEngine\Recorders\SchedulerRunRecorder;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\Exceptions\AppException;
use App\Models\Student;
use App\Services\Push\PushGateway;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\Concerns\ActivatesStudents;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\Concerns\UsesAnalytics;
use Tests\TestCase;

/** What reaches the buffer when the application is used. */
class RecordingTest extends TestCase
{
    use ActivatesStudents, RefreshDatabase, SeedsNotificationUsers, UsesAnalytics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        $this->activateStudents();
        Route::middleware(['auth:sanctum', \App\Http\Middleware\IdentifyTenant::class])->get('api/test-analytics/{studentId}', function () {
            Analytics::track('course.viewed', ['course_id' => 'c-1']);

            return ['ok' => true];
        });
        Route::get('api/test-analytics-fail/{id}', fn () => throw new RuntimeException('secret detail'));
        Route::get('api/test-analytics-expected', fn () => throw new AppException('Not found', 404, 'x', 'y', null));
    }

    public function test_disabled_analytics_records_nothing(): void
    {
        $this->app->instance(EventBuffer::class, $buffer = new InMemoryEventBuffer());
        Analytics::track('course.viewed');
        Analytics::critical('course.viewed');
        $this->signIn('student', 'stu-1')->getJson('/api/test-analytics/1')->assertOk();
        Analytics::flush();
        $this->assertSame([], $buffer->events());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_request_is_recorded_with_its_template_and_tenant(): void
    {
        $this->enableAnalytics();
        $this->signIn('student', 'stu-1')
            ->getJson('/api/test-analytics/stu-1?token=secret-value', ['X-SSS-Application' => 'student-mobile', 'X-SSS-Version' => '2.3.1', 'X-Tenant' => 'school-9'])->assertOk();

        [$request] = $this->recorded(Dataset::HttpRequests);
        $this->assertSame('/api/test-analytics/{studentId}', $request['properties']['route']);
        $this->assertSame(200, $request['properties']['status']);
        $this->assertGreaterThan(0, $request['properties']['duration_ms']);
        $this->assertSame(['school-1', 'branch-1', 'stu-1', 'student', 'student-mobile', '2.3.1'], [$request['tenant_id'], $request['school_branch_id'], $request['user_id'], $request['user_type'], $request['application'], $request['application_version']]);
        $this->assertStringNotContainsString('secret-value', json_encode($this->recorded()));

        [$event] = $this->recorded(Dataset::ApplicationEvents);
        $this->assertSame(['course.viewed', 'academic', 'school-1', 'stu-1'], [$event['event_name'], $event['event_category'], $event['tenant_id'], $event['user_id']]);

        [$database] = $this->recorded(Dataset::DatabaseMetrics, 'database.summary');
        $this->assertGreaterThan(0, $database['properties']['query_count']);
        $this->assertSame('GET /api/test-analytics/{studentId}', $database['properties']['origin']);
    }

    public function test_an_unknown_url_is_not_a_dimension(): void
    {
        $this->enableAnalytics();
        $this->getJson('/api/nothing/here/123')->assertNotFound();
        $this->assertSame('(unmatched)', $this->recorded(Dataset::HttpRequests)[0]['properties']['route']);
    }

    public function test_unexpected_errors_are_recorded_and_expected_answers_are_not(): void
    {
        $this->enableAnalytics();
        $this->getJson('/api/test-analytics-fail/7')->assertStatus(500);
        $this->getJson('/api/test-analytics-expected')->assertStatus(404);

        $errors = $this->recorded(Dataset::ApplicationErrors);
        $this->assertCount(1, $errors);
        $this->assertSame([RuntimeException::class, 'GET /api/test-analytics-fail/{id}', ''], [$errors[0]['properties']['exception'], $errors[0]['properties']['origin'], $errors[0]['properties']['message']]);
        $this->assertStringStartsWith('tests/Feature/Analytics/RecordingTest.php:', $errors[0]['properties']['location']);
    }

    public function test_an_event_follows_the_fate_of_its_transaction(): void
    {
        $this->enableAnalytics();
        try {
            DB::transaction(function () {
                Analytics::track('course.created');
                Analytics::critical('tuition_fee.paid');
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([], $this->recorded(Dataset::ApplicationEvents));

        DB::transaction(function () {
            Analytics::track('course.created');
            $this->assertSame([], $this->recorded(Dataset::ApplicationEvents));
        });
        $this->assertCount(1, $this->recorded(Dataset::ApplicationEvents));
    }

    public function test_a_queued_job_is_followed_and_keeps_its_context(): void
    {
        config(['queue.default' => 'database']);
        $this->enableAnalytics();
        Route::middleware(['auth:sanctum', \App\Http\Middleware\IdentifyTenant::class])->get('api/test-analytics-job', fn () => dispatch(new RecordedJob()) && true);
        $this->signIn('student', 'stu-1')->getJson('/api/test-analytics-job')->assertOk();
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

        $jobs = $this->recorded(Dataset::BackgroundJobs);
        $this->assertSame(['job.dispatched', 'job.started', 'job.completed'], array_column($jobs, 'event_name'));
        $this->assertSame(['stu-1', 'school-1', 'laravel-worker'], [$jobs[2]['user_id'], $jobs[2]['tenant_id'], $jobs[2]['source']]);
        $this->assertGreaterThanOrEqual(0, $jobs[1]['properties']['wait_ms']);
        $this->assertGreaterThanOrEqual(5, $jobs[2]['properties']['duration_ms']);
        $this->assertSame('stu-1', $this->recorded(Dataset::ApplicationEvents, 'course.viewed')[0]['user_id']);
    }

    public function test_a_failing_job_is_retried_then_failed(): void
    {
        config(['queue.default' => 'database']);
        $this->enableAnalytics();
        dispatch(new RecordedJob(fails: true));
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--tries' => 2]);

        $this->assertSame(['job.dispatched', 'job.started', 'job.retried', 'job.started', 'job.failed'], array_column($this->recorded(Dataset::BackgroundJobs), 'event_name'));
        $this->assertSame(RuntimeException::class, $this->recorded(Dataset::BackgroundJobs, 'job.failed')[0]['properties']['exception']);
    }

    public function test_a_critical_event_travels_through_the_queue_when_there_is_no_outbox(): void
    {
        config(['queue.default' => 'database']);
        $this->enableAnalytics(['analytics.outbox.enabled' => false]);
        Analytics::critical('tuition_fee.paid', ['amount' => 5000], AnalyticsContext::forUser(Student::find('stu-1')));
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame([], $this->recorded(Dataset::ApplicationEvents));

        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
        [$event] = $this->recorded(Dataset::ApplicationEvents);
        $this->assertSame(['tuition_fee.paid', 'school-1'], [$event['event_name'], $event['tenant_id']]);
        $this->assertSame([], $this->recorded(Dataset::BackgroundJobs));
    }

    public function test_the_null_driver_can_be_chosen_in_the_environment(): void
    {
        // Laravel's env() turns the word "null" into null.
        $_ENV['ANALYTICS_DRIVER'] = $_SERVER['ANALYTICS_DRIVER'] = 'null';
        try {
            $driver = (require config_path('analytics.php'))['driver'];
        } finally {
            unset($_ENV['ANALYTICS_DRIVER'], $_SERVER['ANALYTICS_DRIVER']);
        }
        $this->assertSame('null', $driver);
    }

    public function test_metrics_are_recorded(): void
    {
        $this->enableAnalytics();
        Analytics::increment('import.rows', 250, ['type' => 'student']);
        Analytics::gauge('queue.backlog', 7, ['queue' => 'push'], 'jobs');
        Analytics::timing('pdf.render', 12.5);
        Analytics::trackMany([['course.created'], ['course.deleted', ['course_id' => 'c']]]);

        $metrics = $this->recorded(Dataset::SystemMetrics);
        $this->assertSame([['counter', 250], ['gauge', 7], ['timing', 12.5]], array_map(fn ($m) => [$m['properties']['kind'], $m['properties']['value']], $metrics));
        $this->assertCount(2, $this->recorded(Dataset::ApplicationEvents));
    }

    public function test_the_application_works_when_the_buffer_is_down_and_stops_asking_it(): void
    {
        $this->enableAnalytics();
        $buffer = $this->createMock(EventBuffer::class);
        $buffer->expects($this->once())->method('append')->willThrowException(new RuntimeException('connection refused'));
        $this->app->instance(EventBuffer::class, $buffer);
        $this->app->forgetInstance(EventIngestor::class);
        $this->app->forgetInstance(\App\AnalyticsEngine\Buffer\EventCollector::class);
        $this->app->forgetInstance(\App\AnalyticsEngine\AnalyticsManager::class);
        Analytics::clearResolvedInstances();
        Log::spy();

        Analytics::track('course.viewed');
        Analytics::flush();
        Analytics::track('course.viewed');
        Analytics::flush();
        $this->assertTrue(app(CircuitBreaker::class)->open());
        $this->signIn('student', 'stu-1')->getJson('/api/test-analytics/1')->assertOk();
        Analytics::track('Not a name', ['x' => 1]);
        $this->addToAssertionCount(1);
    }

    public function test_a_push_is_recorded_without_its_token_or_text(): void
    {
        $this->enableAnalytics();
        app(PushGateway::class)->send('device-token-xyz', 'android', new PushMessage(title: 'Hello Jane', body: 'Private text', category: 'fees', notificationId: 'n-1', data: []));

        $names = array_column($events = $this->recorded(Dataset::NotificationEvents), 'event_name');
        $this->assertSame(['notification.dispatched', 'notification.provider_accepted'], $names);
        foreach (['device-token-xyz', 'Hello Jane', 'Private text'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($events));
        }
    }

    public function test_a_timetable_run_is_recorded_by_size_and_outcome(): void
    {
        $this->enableAnalytics();
        $input = ['teacher_courses' => [['course_id' => 'a', 'name' => 'Private'], ['course_id' => 'a'], ['course_id' => 'b']], 'teachers' => [['teacher_name' => 'Jane Doe']], 'halls' => [[], []]];
        $recorder = app(SchedulerRunRecorder::class);
        $response = (object) ['status' => 'PARTIAL', 'timetable' => [['day' => 'monday', 'slots' => [['course_id' => 'a'], ['course_id' => null]]]], 'diagnostics' => ['hard' => collect(), 'soft' => collect([1, 2])]];
        $this->assertSame($response, $recorder->record('semester', 'branch-1', $input, fn () => $response));
        try {
            $recorder->record('exam', 'branch-1', [], fn () => throw new RuntimeException('no'));
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertSame('no', $e->getMessage());
        }

        $events = $this->recorded(Dataset::SchedulerEvents);
        $this->assertSame(['scheduler.requested', 'scheduler.partial', 'scheduler.requested', 'scheduler.failed'], array_column($events, 'event_name'));
        $run = $events[1]['properties'];
        $this->assertSame([2, 1, 2, 1, 0, 2], [$run['courses'], $run['teachers'], $run['rooms'], $run['slots'], $run['hard_violations'], $run['soft_violations']]);
        $this->assertSame('school-1', $events[1]['tenant_id']);
        $this->assertStringNotContainsString('Jane', json_encode($events));
    }
}

class RecordedJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(private bool $fails = false) {}

    public function handle(): void
    {
        usleep(6000);
        if ($this->fails) {
            throw new RuntimeException('job failed');
        }
        Analytics::track('course.viewed');
    }
}
