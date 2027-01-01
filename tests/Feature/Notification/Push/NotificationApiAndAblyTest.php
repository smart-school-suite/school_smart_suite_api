<?php

namespace Tests\Feature\Notification\Push;

use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Ably\AblyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** The in-app notification endpoints and the Ably token's reach. */
class NotificationApiAndAblyTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase, SeedsNotificationUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();

        foreach (range(1, 5) as $i) {
            $this->notification("n-$i", 'stu-1', $i <= 2 ? now() : null, now()->subMinutes(10 - $i));
        }
        $this->notification('n-other', 'stu-2');

        $this->activateStudents();
    }

    private function notification(string $id, string $studentId, $readAt = null, $createdAt = null): void
    {
        DB::table('notifications')->insert([
            'id' => $id, 'type' => 'App\\Notifications\\ExamResultsAvailable', 'notifiable_type' => Student::class,
            'notifiable_id' => $studentId, 'data' => json_encode(['title' => "Title $id", 'body' => 'Body', 'type' => 'exam_results_available']),
            'read_at' => $readAt, 'created_at' => $createdAt ?? now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_feed_is_paginated_newest_first_and_filters_unread(): void
    {
        $data = $this->signIn('student', 'stu-1')->getJson('/api/v1/student/notifications/feed?per_page=2')->assertOk()->json('data');

        $this->assertSame(['n-5', 'n-4'], array_column($data['notifications'], 'id'));
        $this->assertSame(['current_page' => 1, 'per_page' => 2, 'total' => 5, 'last_page' => 3], $data['pagination']);
        $this->assertSame(3, $data['unread_count']);

        $unread = $this->getJson('/api/v1/student/notifications/feed?status=unread')->json('data.notifications');
        $this->assertSame(['n-5', 'n-4', 'n-3'], array_column($unread, 'id'));
    }

    public function test_the_existing_list_keeps_its_unread_and_read_shape(): void
    {
        $data = $this->signIn('student', 'stu-1')->getJson('/api/v1/student/notifications')->assertOk()->json('data');

        $this->assertCount(3, $data['unread']);
        $this->assertCount(2, $data['read']);
    }

    public function test_marking_one_and_all_as_read(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/student/notification/n-5/read')->assertOk();
        $this->getJson('/api/v1/student/notifications/unread-count')->assertJsonPath('data.unread', 2);

        $this->postJson('/api/v1/student/notification/read')->assertOk()->assertJsonPath('data.updated', 2);
        $this->getJson('/api/v1/student/notifications/unread-count')->assertJsonPath('data.unread', 0);
        $this->assertNull(DB::table('notifications')->where('id', 'n-other')->value('read_at'), "another student's stays unread");
    }

    public function test_marking_the_notifications_seen_on_screen_as_read(): void
    {
        $this->signIn('student', 'stu-1')
            ->postJson('/api/v1/student/notifications/mark-read', ['ids' => ['n-5', 'n-4', 'n-4', 'n-1', 'n-other', 'missing']])
            ->assertOk()
            ->assertJsonPath('data.updated', 2);

        $this->assertNotNull(DB::table('notifications')->where('id', 'n-5')->value('read_at'));
        $this->assertNotNull(DB::table('notifications')->where('id', 'n-4')->value('read_at'));
        $this->assertNull(DB::table('notifications')->where('id', 'n-3')->value('read_at'), 'one not on screen stays unread');
        $this->assertNull(DB::table('notifications')->where('id', 'n-other')->value('read_at'), "another student's stays unread");
        $this->getJson('/api/v1/student/notifications/unread-count')->assertJsonPath('data.unread', 1);
    }

    public function test_marking_seen_notifications_needs_a_short_list_of_ids(): void
    {
        $this->signIn('student', 'stu-1');
        $this->postJson('/api/v1/student/notifications/mark-read', [])->assertUnprocessable();
        $this->postJson('/api/v1/student/notifications/mark-read', ['ids' => []])->assertUnprocessable();
        $this->postJson('/api/v1/student/notifications/mark-read', ['ids' => array_map(fn ($i) => "n-$i", range(1, 101))])->assertUnprocessable();
        $this->postJson('/api/v1/student/notifications/mark-read', ['ids' => [['nested']]])->assertUnprocessable();
        $this->getJson('/api/v1/student/notifications/unread-count')->assertJsonPath('data.unread', 3);
    }

    public function test_a_student_cannot_read_or_delete_someone_elses_notification(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/student/notification/n-other/read')->assertNotFound();
        $this->deleteJson('/api/v1/student/notification/n-other')->assertNotFound();
        $this->assertTrue(DB::table('notifications')->where('id', 'n-other')->exists());
    }

    public function test_the_admin_routes_need_a_signed_in_admin(): void
    {
        $this->getJson('/api/v1/school-admin/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/school-admin/notifications/test')->assertUnauthorized();
    }

    public function test_the_desktop_apps_misspelt_mark_all_route_still_works(): void
    {
        $this->signIn('schooladmin', 'adm-1')->postJson('/api/v1/school-admin/notificaiton/read')->assertOk();
    }

    public function test_the_test_notification_goes_to_yourself_on_every_channel(): void
    {
        $admin = Schooladmin::find('adm-1');
        $this->device($admin, 'admin-phone-token');

        $this->signIn('schooladmin', 'adm-1')->postJson('/api/v1/school-admin/notifications/test')->assertStatus(202);

        $row = DB::table('notifications')->where('notifiable_id', 'adm-1')->sole();
        $this->assertSame(['admin-phone-token'], $this->push->tokens());
        $this->assertSame($row->id, $this->push->sent[0]['message']->data['notification_id']);
    }

    public function test_an_ably_token_reaches_only_the_users_own_channels_and_cannot_publish(): void
    {
        DB::table('elections')->insert([
            ['id' => 'el-1', 'school_branch_id' => 'branch-1', 'title' => 'Here', 'election_type_id' => 't', 'academic_year_id' => 'x', 'updated_at' => now()],
            ['id' => 'el-2', 'school_branch_id' => 'branch-2', 'title' => 'Elsewhere', 'election_type_id' => 't', 'academic_year_id' => 'x', 'updated_at' => now()],
        ]);
        $ably = app(AblyService::class);

        $student = $ably->capability(Student::find('stu-1'));
        $this->assertSame([
            'private:App.Models.Student.stu-1',
            'private:schoolBranch.branch-1.student.stu-1.actions',
            'private:election.results.branch-1.el-1',
        ], array_keys($student));
        foreach ($student as $operations) {
            $this->assertNotContains('publish', $operations);
        }

        $admin = array_keys($ably->capability(Schooladmin::find('adm-1')));
        $this->assertContains('private:App.Models.Schooladmin.adm-1', $admin);
        $this->assertContains('private:schoolBranch.branch-1.schoolAdmin.adm-1.jobs', $admin);
        $this->assertNotContains('*', $admin);

        $this->assertSame(['private:App.Models.Teacher.tea-1', 'private:election.results.branch-1.el-1'], array_keys($ably->capability(Teacher::find('tea-1'))));
    }

    public function test_the_ably_token_request_is_signed_with_the_scoped_capability(): void
    {
        config(['broadcasting.connections.ably.key' => 'appid.keyid:' . Str::random(20)]);

        $response = $this->signIn('student', 'stu-1')->getJson('/api/v1/auth/ably-token')->assertOk()->json();

        $this->assertSame('stu-1', $response['clientId']);
        $this->assertSame(['private:App.Models.Student.stu-1', 'private:schoolBranch.branch-1.student.stu-1.actions'], array_keys(json_decode($response['capability'], true)));
        $this->assertArrayNotHasKey('keySecret', $response);
    }
}
