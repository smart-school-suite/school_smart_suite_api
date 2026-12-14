<?php

namespace Tests\Feature\Notification\Push;

use App\Jobs\Push\SendPushNotification;
use App\Models\PushDelivery;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\UserDevices;
use App\Services\Push\PushDispatcher;
use App\Services\Push\PushResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/**
 * A notification is stored for the in-app list, broadcast on Ably and
 * pushed to the recipient's devices; each channel works on its own, and a
 * push goes to each device once.
 */
class PushDeliveryTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        $this->student = Student::find('stu-1');
    }

    private function storedNotification(string $notifiableId = 'stu-1'): object
    {
        return DB::table('notifications')->where('notifiable_id', $notifiableId)->latest()->first();
    }

    public function test_a_notification_is_stored_broadcast_and_pushed_to_every_device_with_the_same_id(): void
    {
        Event::fake([BroadcastNotificationCreated::class]);
        $this->device($this->student, 'token-phone', 'android');
        $this->device($this->student, 'token-ipad', 'ios');

        $this->student->notify(new TypedNotification('exam_results_available', ['exam_id' => 'exam-9', 'amount' => 25000]));

        $row = $this->storedNotification();
        $this->assertNotNull($row, 'stored for the in-app list');
        Event::assertDispatched(BroadcastNotificationCreated::class, fn ($e) => $e->notification->id === $row->id);

        $this->assertEqualsCanonicalizing(['token-phone', 'token-ipad'], $this->push->tokens());
        $message = $this->push->sent[0]['message'];
        $this->assertSame('Results are out', $message->title);
        $this->assertSame('Your CA results are available.', $message->body, 'markdown is stripped for the lock screen');
        $this->assertSame([
            'notification_id' => $row->id,
            'type' => 'exam_results_available',
            'category' => 'exams',
            'exam_id' => 'exam-9',
        ], $message->data, 'ids only: the amount stays out of the payload');
        $this->assertSame(2, PushDelivery::where('notification_id', $row->id)->where('status', 'sent')->count());
    }

    public function test_running_the_push_twice_sends_to_each_device_once(): void
    {
        $this->device($this->student, 'token-phone');
        $this->student->notify(new TypedNotification('exam_results_available'));
        $row = $this->storedNotification();

        app(PushDispatcher::class)->dispatch($this->student, $row->id, json_decode($row->data, true), $row->type);

        $this->assertSame(['token-phone'], $this->push->tokens());
        $this->assertSame(1, PushDelivery::where('notification_id', $row->id)->count());
    }

    public function test_a_notification_that_lists_fcm_is_pushed_once(): void
    {
        $this->device($this->student, 'token-phone');

        $this->student->notify(new ExplicitFcmNotification('fee'));

        $this->assertSame(['token-phone'], $this->push->tokens());
        $this->assertSame($this->storedNotification()->id, $this->push->sent[0]['message']->notificationId);
    }

    public function test_admin_activity_records_are_not_pushed_but_stay_in_app(): void
    {
        $admin = Schooladmin::find('adm-1');
        $this->device($admin, 'admin-token');

        $admin->notify(new TypedNotification('student_created'));

        $this->assertNotNull($this->storedNotification('adm-1'));
        $this->assertSame([], $this->push->sent);
    }

    public function test_nothing_is_queued_for_a_user_without_devices(): void
    {
        Bus::fake([SendPushNotification::class]);
        $this->student->notify(new TypedNotification('exam_results_available'));

        $this->assertNotNull($this->storedNotification());
        Bus::assertNotDispatched(SendPushNotification::class);
    }

    public function test_push_jobs_run_on_the_push_queue(): void
    {
        Bus::fake([SendPushNotification::class]);
        $this->device($this->student, 'token-phone');
        $this->student->notify(new TypedNotification('exam_results_available'));

        Bus::assertDispatched(SendPushNotification::class, fn ($job) => $job->queue === 'push'
            && $job->notifiableId === 'stu-1'
            && $job->message['notification_id'] === $this->storedNotification()->id);
    }

    public function test_with_fcm_disabled_in_app_and_ably_still_work(): void
    {
        config(['push.enabled' => false]);
        Event::fake([BroadcastNotificationCreated::class]);
        $this->device($this->student, 'token-phone');

        $this->student->notify(new TypedNotification('exam_results_available'));

        $this->assertNotNull($this->storedNotification());
        Event::assertDispatched(BroadcastNotificationCreated::class);
        $this->assertSame([], $this->push->sent);
        $this->assertSame(0, PushDelivery::count());
    }

    public function test_a_push_failure_does_not_affect_the_in_app_notification_or_ably(): void
    {
        Event::fake([BroadcastNotificationCreated::class]);
        $this->device($this->student, 'token-phone');
        $this->push->results['token-phone'] = fn () => throw new RuntimeException('FCM exploded');

        $this->student->notify(new TypedNotification('exam_results_available'));

        $this->assertNotNull($this->storedNotification());
        Event::assertDispatched(BroadcastNotificationCreated::class);
    }

    public function test_an_invalid_token_is_removed_and_the_other_devices_still_get_the_push(): void
    {
        $this->device($this->student, 'dead-token');
        $this->device($this->student, 'live-token');
        $this->push->results['dead-token'] = PushResult::invalidToken('UNREGISTERED', 'gone');

        $this->student->notify(new TypedNotification('exam_results_available'));

        $this->assertEqualsCanonicalizing(['dead-token', 'live-token'], $this->push->tokens());
        $this->assertFalse(UserDevices::where('device_token', 'dead-token')->exists());
        $this->assertTrue(UserDevices::where('device_token', 'live-token')->exists());
        $this->assertSame(['invalid_token', 'sent'], PushDelivery::orderBy('status')->pluck('status')->all());
    }

    public function test_a_temporary_failure_is_retried_for_the_outstanding_device_only(): void
    {
        $this->device($this->student, 'flaky-token');
        $this->device($this->student, 'good-token');
        $this->push->results['flaky-token'] = PushResult::retryable('UNAVAILABLE', 'down');
        $job = new SendPushNotification($this->student->getMorphClass(), 'stu-1', [
            'notification_id' => 'aaaaaaaa-0000-0000-0000-000000000001', 'title' => 'T', 'body' => 'B',
            'data' => ['notification_id' => 'aaaaaaaa-0000-0000-0000-000000000001', 'type' => 'exam'], 'category' => 'exams',
        ]);

        try {
            app()->call([$job, 'handle']);
            $this->fail('A temporary failure fails the job so the queue retries it.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('UNAVAILABLE', $e->getMessage());
        }
        $this->assertSame('pending', PushDelivery::where('error_code', 'UNAVAILABLE')->value('status'));

        // The retry: FCM is back.
        unset($this->push->results['flaky-token']);
        $this->push->sent = [];
        app()->call([$job, 'handle']);

        $this->assertSame(['flaky-token'], $this->push->tokens(), 'the device that already got it is skipped');
        $this->assertSame(2, PushDelivery::where('status', 'sent')->count());
    }

    public function test_after_the_last_retry_outstanding_deliveries_are_marked_failed(): void
    {
        $device = $this->device($this->student, 'flaky-token');
        $notificationId = 'aaaaaaaa-0000-0000-0000-000000000002';
        PushDelivery::create(['notification_id' => $notificationId, 'user_device_id' => $device->id, 'notifiable_type' => Student::class, 'notifiable_id' => 'stu-1', 'status' => 'pending']);

        (new SendPushNotification(Student::class, 'stu-1', ['notification_id' => $notificationId, 'title' => 'T', 'body' => 'B']))
            ->failed(new RuntimeException('UNAVAILABLE'));

        $this->assertSame(['failed', 'RETRIES_EXHAUSTED'], array_values(PushDelivery::first()->only('status', 'error_code')));
    }

    public function test_misconfigured_credentials_do_not_count_against_the_device(): void
    {
        $device = $this->device($this->student, 'token-phone');
        $this->push->results['token-phone'] = PushResult::failed('CONFIGURATION', 'FIREBASE_CREDENTIALS is not set.');

        $this->student->notify(new TypedNotification('exam_results_available'));

        $this->assertSame(0, $device->fresh()->failure_count);
        $this->assertSame('failed', PushDelivery::value('status'));
    }

    public function test_a_device_that_unregisters_while_a_push_is_pending_is_not_sent_to(): void
    {
        $device = $this->device($this->student, 'token-phone');
        $notificationId = 'aaaaaaaa-0000-0000-0000-000000000003';
        PushDelivery::create(['notification_id' => $notificationId, 'user_device_id' => $device->id, 'notifiable_type' => Student::class, 'notifiable_id' => 'stu-1', 'status' => 'skipped']);

        app()->call([new SendPushNotification(Student::class, 'stu-1', [
            'notification_id' => $notificationId, 'title' => 'T', 'body' => 'B', 'data' => [], 'category' => 'exams',
        ]), 'handle']);

        $this->assertSame([], $this->push->sent);
    }

    public function test_the_sweeper_queues_pushes_that_were_never_dispatched(): void
    {
        $this->device($this->student, 'token-phone');
        config(['push.enabled' => false]);
        $this->student->notify(new TypedNotification('exam_results_available'));
        $this->student->notify(new TypedNotification('student_created'));
        DB::table('notifications')->update(['created_at' => now()->subMinutes(10)]);
        config(['push.enabled' => true]);

        $this->artisan('notifications:push-sweep')->expectsOutputToContain('Queued 1 missed')->assertSuccessful();
        $this->assertSame(['token-phone'], $this->push->tokens());

        // Pushed rows are not picked up again.
        $this->artisan('notifications:push-sweep')->expectsOutputToContain('Queued 0 missed')->assertSuccessful();
        $this->assertCount(1, $this->push->sent);
    }
}
