<?php

namespace Tests\Feature\Notification\Push;

use App\Models\NotificationPreference;
use App\Models\PushDelivery;
use App\Models\SchoolBranchSetting;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\UserDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** Registering push tokens and choosing which pushes to receive. */
class PushDeviceAndPreferenceTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use \Tests\Concerns\ActivatesTeachers;
    use RefreshDatabase, SeedsNotificationUsers;

    private const TOKEN = 'fcm-token-aaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();

        $this->activateStudents();
    }

    private function registration(array $overrides = []): array
    {
        return $overrides + [
            'token' => self::TOKEN, 'provider' => 'fcm', 'platform' => 'android', 'device_id' => 'android-123',
            'device_name' => 'Pixel 9', 'device_model' => 'Pixel 9', 'os_version' => '16', 'app_version' => '1.0.0', 'app_build' => '7',
        ];
    }

    public function test_a_student_registers_a_device_with_the_payload_the_app_sends(): void
    {
        $response = $this->signIn('student', 'stu-1')->postJson('/api/v1/student/devices', $this->registration())->assertOk();

        $this->assertArrayNotHasKey('device_token', $response->json('data'));
        $device = UserDevices::sole();
        $this->assertSame(
            [Student::class, 'stu-1', self::TOKEN, 'fcm', 'android', 'android-123', 'Pixel 9', '1.0.0', '7', 'branch-1'],
            [$device->devicesable_type, $device->devicesable_id, $device->device_token, $device->provider, $device->platform, $device->device_id, $device->device_model, $device->app_version, $device->app_build, $device->school_branch_id]
        );
    }

    public function test_registering_again_updates_the_device_instead_of_adding_one(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/student/devices', $this->registration())->assertOk();
        $this->postJson('/api/v1/student/devices', $this->registration(['app_version' => '1.1.0']))->assertOk();

        $this->assertSame('1.1.0', UserDevices::sole()->app_version);
    }

    public function test_a_refreshed_token_replaces_the_old_one_for_the_same_install(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/student/devices', $this->registration())->assertOk();
        $this->postJson('/api/v1/student/devices', $this->registration(['token' => 'fcm-token-refreshed-bbbbbbbbbbbbbbb']))->assertOk();

        $this->assertSame(['fcm-token-refreshed-bbbbbbbbbbbbbbb'], UserDevices::pluck('device_token')->all());
    }

    public function test_a_token_moves_to_whoever_signs_in_on_the_phone_next(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/student/devices', $this->registration())->assertOk();
        $this->signIn('student', 'stu-2')->postJson('/api/v1/student/devices', $this->registration())->assertOk();

        $this->assertSame('stu-2', UserDevices::sole()->devicesable_id);
    }

    public function test_the_older_field_names_still_work(): void
    {
        $this->signIn('student', 'stu-1')
            ->postJson('/api/v1/student/devices', ['device_token' => self::TOKEN, 'platform' => 'andriod'])
            ->assertOk();

        $this->assertSame('android', UserDevices::sole()->platform);
    }

    public function test_registration_is_validated(): void
    {
        $this->signIn('student', 'stu-1')
            ->postJson('/api/v1/student/devices', ['platform' => 'windows'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token', 'platform']);
    }

    public function test_teachers_and_admins_register_devices_on_their_own_routes(): void
    {
        // Teacher is not an Authenticatable model, so it signs in with a
        // real Sanctum token, as the teacher app does.
        $this->activateTeachers(['tea-1']);
        $token = Teacher::find('tea-1')->createToken('test')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/teacher/devices', $this->registration(['token' => 'teacher-token-cccccccccccccccc']))->assertOk();
        $this->withToken($token)->getJson('/api/v1/teacher/notifications/unread-count')->assertOk()->assertJsonPath('data.unread', 0);
        $this->app['auth']->forgetGuards();
        $this->withoutToken();
        $this->signIn('schooladmin', 'adm-1')->postJson('/api/v1/school-admin/devices', $this->registration(['token' => 'admin-token-dddddddddddddddddd']))->assertOk();

        $this->assertSame(Teacher::class, UserDevices::where('device_token', 'teacher-token-cccccccccccccccc')->value('devicesable_type'));
        $this->assertSame('adm-1', UserDevices::where('device_token', 'admin-token-dddddddddddddddddd')->value('devicesable_id'));
    }

    public function test_the_device_routes_need_a_signed_in_user(): void
    {
        $this->postJson('/api/v1/student/devices', $this->registration())->assertUnauthorized();
        $this->postJson('/api/v1/school-admin/devices', $this->registration())->assertUnauthorized();
    }

    public function test_unregistering_removes_only_your_own_device_and_stops_pending_pushes(): void
    {
        $mine = $this->device(Student::find('stu-1'), self::TOKEN);
        $theirs = $this->device(Student::find('stu-2'), 'someone-elses-token-eeeeeeeeeeee', 'android', 'android-999');
        PushDelivery::create(['notification_id' => 'aaaaaaaa-0000-0000-0000-000000000009', 'user_device_id' => $mine->id, 'notifiable_type' => Student::class, 'notifiable_id' => 'stu-1', 'status' => 'pending']);

        $this->signIn('student', 'stu-1')->postJson('/api/v1/student/devices/unregister', ['token' => 'someone-elses-token-eeeeeeeeeeee'])
            ->assertOk()->assertJsonPath('data.removed', 0);
        $this->postJson('/api/v1/student/devices/unregister', ['device_id' => 'android-999'])->assertJsonPath('data.removed', 0);
        $this->postJson('/api/v1/student/devices/unregister', ['token' => self::TOKEN])->assertJsonPath('data.removed', 1);

        $this->assertSame([$theirs->id], UserDevices::pluck('id')->all());
        $this->assertSame('skipped', PushDelivery::value('status'));
    }

    public function test_listing_devices_never_returns_tokens(): void
    {
        $this->device(Student::find('stu-1'), self::TOKEN);
        $this->device(Student::find('stu-2'), 'someone-elses-token-eeeeeeeeeeee');

        $devices = $this->signIn('student', 'stu-1')->getJson('/api/v1/student/devices')->assertOk()->json('data');

        $this->assertCount(1, $devices);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($devices));
    }

    public function test_preferences_default_to_on_for_every_category(): void
    {
        $data = $this->signIn('student', 'stu-1')->getJson('/api/v1/student/notification-preferences')->assertOk()->json('data');

        $this->assertTrue($data['push_enabled']);
        $this->assertContains(['category' => 'exams', 'enabled' => true], $data['categories']);
    }

    public function test_turning_a_category_off_stops_only_those_pushes(): void
    {
        $student = Student::find('stu-1');
        $this->device($student, self::TOKEN);
        $this->signIn('student', 'stu-1')->putJson('/api/v1/student/notification-preferences', ['categories' => ['fees' => false]])
            ->assertOk()->assertJsonFragment(['category' => 'fees', 'enabled' => false]);

        $student->notify(new TypedNotification('fee_schedule_available'));
        $student->notify(new TypedNotification('exam_results_available'));

        $this->assertCount(1, $this->push->sent);
        $this->assertSame('exams', $this->push->sent[0]['message']->category);
        $this->assertSame(2, DB::table('notifications')->where('notifiable_id', 'stu-1')->count(), 'both stay in the in-app list');
        $this->assertSame(['sent', 'skipped'], PushDelivery::orderBy('status')->pluck('status')->all());
    }

    public function test_turning_push_off_stops_every_push(): void
    {
        $student = Student::find('stu-1');
        $this->device($student, self::TOKEN);
        $this->signIn('student', 'stu-1')->putJson('/api/v1/student/notification-preferences', ['push_enabled' => false, 'categories' => ['exams' => true]])->assertOk();

        $student->notify(new TypedNotification('exam_results_available'));

        $this->assertSame([], $this->push->sent);
    }

    public function test_the_branch_default_applies_until_the_user_chooses(): void
    {
        DB::table('setting_categories')->insert(['id' => 'cat-n', 'name' => 'Notification Settings', 'key' => 'setting.category.notification']);
        DB::table('setting_definations')->insert(['id' => 'def-push', 'key' => 'notification.push_enabled', 'name' => 'Push Notifications', 'data_type' => 'boolean', 'default_value' => 'true', 'setting_category_id' => 'cat-n']);
        SchoolBranchSetting::create(['school_branch_id' => 'branch-1', 'setting_defination_id' => 'def-push', 'value' => false]);
        $student = Student::find('stu-1');
        $this->device($student, self::TOKEN);

        $student->notify(new TypedNotification('exam_results_available'));
        $this->assertSame([], $this->push->sent);

        NotificationPreference::create(['notifiable_type' => Student::class, 'notifiable_id' => 'stu-1', 'channel' => 'push', 'category' => '*', 'enabled' => true]);
        $student->notify(new TypedNotification('exam_results_available'));
        $this->assertCount(1, $this->push->sent);
    }

    public function test_unknown_categories_are_rejected(): void
    {
        $this->signIn('student', 'stu-1')
            ->putJson('/api/v1/student/notification-preferences', ['categories' => ['gossip' => false]])
            ->assertUnprocessable();
    }
}
