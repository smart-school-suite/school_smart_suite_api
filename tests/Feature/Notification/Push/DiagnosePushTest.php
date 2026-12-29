<?php

namespace Tests\Feature\Notification\Push;

use App\Models\PushDelivery;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Push\PushResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** php artisan push:diagnose: names the broken step, never a secret. */
class DiagnosePushTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
    }

    public function test_push_switched_off_and_no_credentials_are_reported(): void
    {
        config(['push.enabled' => false, 'push.credentials' => null]);

        $this->artisan('push:diagnose')
            ->expectsOutputToContain('FCM_ENABLED is not true')
            ->expectsOutputToContain('FIREBASE_CREDENTIALS is not set')
            ->expectsOutputToContain('No student device is registered')
            ->assertFailed();
    }

    public function test_credentials_from_another_project_are_reported_without_the_key(): void
    {
        $key = "-----BEGIN PRIVATE KEY-----\nsecret-material\n-----END PRIVATE KEY-----\n";
        config(['push.project_id' => 'smartschoolsuite-60e0b', 'push.credentials' => json_encode([
            'type' => 'service_account', 'project_id' => 'some-other-project', 'private_key' => $key, 'client_email' => 'push@some-other-project.iam.gserviceaccount.com',
        ])]);

        $this->artisan('push:diagnose')
            ->expectsOutputToContain('FCM_PROJECT_ID is smartschoolsuite-60e0b but the service account is from some-other-project')
            ->doesntExpectOutputToContain('secret-material')
            ->assertFailed();
    }

    public function test_jobs_waiting_on_the_push_queue_mean_no_worker(): void
    {
        config(['queue.default' => 'database', 'push.queue' => 'push']);
        DB::table('jobs')->insert(['queue' => 'push', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subHour()->timestamp, 'created_at' => now()->subHour()->timestamp]);

        $this->artisan('push:diagnose')->expectsOutputToContain('No worker is taking them');
    }

    public function test_a_students_devices_and_a_test_push_straight_to_fcm(): void
    {
        $student = Student::find('stu-1');
        $this->device($student, str_repeat('a', 30) . 'TOKEN1', 'android', 'install-1');
        $this->device($student, str_repeat('b', 30) . 'TOKEN2', 'android', 'install-2');
        $this->push->results[str_repeat('b', 30) . 'TOKEN2'] = PushResult::invalidToken('UNREGISTERED', 'The token is no longer registered.');

        $this->artisan('push:diagnose', ['--student' => 'stu-1@example.com', '--send' => true])
            ->expectsOutputToContain('token …TOKEN1')
            ->expectsOutputToContain('accepted by FCM')
            ->expectsOutputToContain('UNREGISTERED')
            ->doesntExpectOutputToContain(str_repeat('a', 30))
            ->assertSuccessful();

        $this->assertCount(2, $this->push->sent);
        $this->assertSame('test', $this->push->sent[0]['message']->data['type']);
        $this->assertSame(0, PushDelivery::count(), 'a diagnostic push is not recorded as a delivery');
    }

    public function test_a_student_without_a_device_is_told_what_to_do(): void
    {
        $this->artisan('push:diagnose', ['--student' => 'stu-2'])
            ->expectsOutputToContain('No device registered for this student')
            ->assertFailed();
    }

    public function test_a_teachers_devices_and_a_test_push(): void
    {
        $this->device(Teacher::inBranch('branch-1')->find('tea-1'), str_repeat('t', 30) . 'TEACH1', 'android', 'install-1');

        $this->artisan('push:diagnose', ['--teacher' => 'ada@example.test', '--send' => true])
            ->expectsOutputToContain('1 teacher device(s) registered')
            ->expectsOutputToContain('token …TEACH1')
            ->expectsOutputToContain('accepted by FCM')
            ->assertSuccessful();
    }
}
