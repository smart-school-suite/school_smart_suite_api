<?php

namespace Tests\Feature\Notification;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reading and deleting a school admin's notifications. Deleting one used to
 * call notifications()->delete($id), which ignored the id and removed every
 * notification the admin had.
 */
class SchoolAdminNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            ['id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie', 'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fnathalie', 'school_branch_id' => 'branch-1'],
            ['id' => 'admin-2', 'first_name' => 'Ade', 'last_name' => 'Kum', 'name' => 'Ade Kum', 'email' => 'ade@example.com', 'password' => 'x', 'username' => 'akum', 'school_branch_id' => 'branch-1'],
        ]);

        $this->notification('n-1', 'admin-1');
        $this->notification('n-2', 'admin-1');
        $this->notification('n-3', 'admin-1', now());
        $this->notification('n-other', 'admin-2');

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function notification(string $id, string $adminId, $readAt = null): void
    {
        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\testNotification',
            'notifiable_id' => $adminId,
            'notifiable_type' => Schooladmin::class,
            'data' => json_encode(['title' => "Notice {$id}", 'body' => 'Body']),
            'read_at' => $readAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function remaining(string $adminId): array
    {
        return DB::table('notifications')->where('notifiable_id', $adminId)->orderBy('id')->pluck('id')->all();
    }

    public function test_deleting_one_notification_keeps_the_others(): void
    {
        $this->deleteJson('/api/v1/school-admin/notification/n-1')
            ->assertOk()
            ->assertJsonPath('data.id', 'n-1');

        $this->assertSame(['n-2', 'n-3'], $this->remaining('admin-1'));
        $this->assertSame(['n-other'], $this->remaining('admin-2'));
    }

    public function test_an_admin_cannot_delete_another_admins_notification(): void
    {
        $this->deleteJson('/api/v1/school-admin/notification/n-other')->assertNotFound();

        $this->assertSame(['n-other'], $this->remaining('admin-2'));
    }

    public function test_clearing_deletes_only_the_signed_in_admins_notifications(): void
    {
        $this->deleteJson('/api/v1/school-admin/notifications')
            ->assertOk()
            ->assertJsonPath('data.deleted', 3);

        $this->assertSame([], $this->remaining('admin-1'));
        $this->assertSame(['n-other'], $this->remaining('admin-2'));
    }

    public function test_marking_one_notification_as_read(): void
    {
        $this->postJson('/api/v1/school-admin/notification/n-2/read')->assertOk();

        $this->assertNotNull(DB::table('notifications')->where('id', 'n-2')->value('read_at'));
        $this->assertNull(DB::table('notifications')->where('id', 'n-1')->value('read_at'));
    }
}
