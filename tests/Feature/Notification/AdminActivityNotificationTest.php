<?php

namespace Tests\Feature\Notification;

use App\Constant\Authorization\Permissions\Department\DepartmentPermissions;
use App\Constant\Authorization\Permissions\Hall\HallPermissions;
use App\Models\Schooladmin;
use App\Notifications\AdminActivity\AdminActivity;
use App\Notifications\AdminActivity\Messages\DepartmentActivity;
use App\Notifications\AdminActivity\Messages\StudentActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * In-app notifications admins receive when an admin creates, changes or
 * deletes something in their branch.
 */
class AdminActivityNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Annex', 'abbreviation' => 'AN'],
        ]);
        DB::table('school_admins')->insert([
            $this->admin('actor', 'Fon Nathalie', 'branch-1'),
            $this->admin('super', 'Ade Kum', 'branch-1'),
            $this->admin('dept-viewer', 'Bih Clara', 'branch-1'),
            $this->admin('other-area', 'Tah Peter', 'branch-1'),
            $this->admin('elsewhere', 'Ngu Paul', 'branch-2'),
        ]);

        DB::table('roles')->insert(['uuid' => (string) Str::uuid(), 'name' => 'schoolSuperAdmin', 'guard_name' => 'schooladmin']);
        foreach ([DepartmentPermissions::VIEW, HallPermissions::VIEW] as $permission) {
            DB::table('permissions')->insert(['uuid' => (string) Str::uuid(), 'name' => $permission, 'guard_name' => 'schooladmin', 'permission_category_id' => 'c']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schooladmin::find('super')->assignRole('schoolSuperAdmin');
        Schooladmin::find('elsewhere')->assignRole('schoolSuperAdmin');
        Schooladmin::find('dept-viewer')->givePermissionTo(DepartmentPermissions::VIEW);
        Schooladmin::find('other-area')->givePermissionTo(HallPermissions::VIEW);

        $actor = Schooladmin::find('actor');
        Sanctum::actingAs($actor);
        $this->actingAs($actor, 'schooladmin');
    }

    private function admin(string $id, string $name, string $branch): array
    {
        [$first, $last] = explode(' ', $name);

        return ['id' => $id, 'first_name' => $first, 'last_name' => $last, 'name' => $name, 'email' => "{$id}@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => $branch];
    }

    /** notifiable id => stored data, for one notification type. */
    private function sent(string $type): array
    {
        return DB::table('notifications')->where('type', $type)->orderBy('notifiable_id')->get()
            ->mapWithKeys(fn($row) => [$row->notifiable_id => json_decode($row->data, true)])
            ->all();
    }

    private function department(string $id, string $name, string $status = 'active'): void
    {
        DB::table('departments')->insert(['id' => $id, 'department_name' => $name, 'description' => 'x', 'status' => $status, 'school_branch_id' => 'branch-1']);
    }

    public function test_creating_a_department_notifies_the_admins_who_look_after_departments(): void
    {
        $this->postJson('/api/v1/department', ['department_name' => 'Sciences', 'description' => 'Biology, chemistry'])->assertSuccessful();

        $sent = $this->sent('department_created');

        $this->assertSame(['actor', 'dept-viewer', 'super'], array_keys($sent), 'Not the admin without department access, nor another branch.');
        $this->assertSame('Department created', $sent['super']['title']);
        $this->assertSame('Fon Nathalie created the **Sciences** department. You can now add specialties to it.', $sent['super']['body']);
        $this->assertSame('You created the **Sciences** department. You can now add specialties to it.', $sent['actor']['body']);
        $this->assertSame('department_created', $sent['super']['type']);
        $this->assertSame(['type' => 'department', 'id' => $sent['super']['subject']['id'], 'name' => 'Sciences'], $sent['super']['subject']);
        $this->assertSame(['id' => 'actor', 'name' => 'Fon Nathalie', 'is_you' => false], $sent['super']['actor']);
        $this->assertTrue($sent['actor']['actor']['is_you']);
    }

    public function test_deleting_renaming_and_deactivating_say_what_happened(): void
    {
        $this->department('d-1', 'Arts');

        $this->putJson('/api/v1/department/d-1', ['department_name' => 'Fine Arts'])->assertSuccessful();
        $this->postJson('/api/v1/department/d-1/deactivate')->assertSuccessful();
        $this->deleteJson('/api/v1/department/d-1')->assertSuccessful();

        $this->assertSame('Fon Nathalie renamed the **Arts** department to **Fine Arts**.', $this->sent('department_updated')['super']['body']);
        $this->assertSame(
            "Fon Nathalie deactivated the **Fine Arts** department. It stays in your records but can't be used for new specialties until it is activated again.",
            $this->sent('department_deactivated')['super']['body']
        );
        $this->assertSame('Department deleted', $this->sent('department_deleted')['super']['title']);
        $this->assertSame('You deleted the **Fine Arts** department. It has been removed from your department list.', $this->sent('department_deleted')['actor']['body']);
    }

    public function test_a_bulk_action_sends_one_notification_listing_the_items(): void
    {
        foreach (['Arts', 'Sciences', 'Commerce', 'Law', 'Medicine'] as $i => $name) {
            $this->department("d-{$i}", $name);
        }

        $this->postJson('/api/v1/department/bulk-delete', [
            'departmentIds' => array_map(fn($i) => ['department_id' => "d-{$i}"], range(0, 4)),
        ])->assertSuccessful();

        $rows = DB::table('notifications')->where('type', 'department_deleted')->where('notifiable_id', 'super')->get();
        $this->assertCount(1, $rows);
        $data = json_decode($rows[0]->data, true);
        $this->assertSame('Departments deleted', $data['title']);
        $this->assertSame('Fon Nathalie deleted 5 departments: **Arts**, **Sciences**, **Commerce** and 2 others. They have been removed from your department list.', $data['body']);
        $this->assertSame(5, $data['subject']['count']);
    }

    public function test_a_failed_action_sends_nothing(): void
    {
        $this->department('d-1', 'Arts');

        $this->postJson('/api/v1/department', ['department_name' => 'Arts', 'description' => 'x'])->assertStatus(409);
        $this->assertFalse($this->deleteJson('/api/v1/department/missing')->isSuccessful());

        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_the_notification_bell_lists_it(): void
    {
        $this->department('d-1', 'Arts');
        $this->postJson('/api/v1/department/d-1/deactivate')->assertSuccessful();

        Sanctum::actingAs(Schooladmin::find('super'));
        $this->actingAs(Schooladmin::find('super'), 'schooladmin');

        $this->getJson('/api/v1/school-admin/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread.0.data.title', 'Department deactivated');
    }

    public function test_names_read_naturally(): void
    {
        $this->assertSame('**A**', AdminActivity::names(['A']));
        $this->assertSame('**A** and **B**', AdminActivity::names(['A', 'B']));
        $this->assertSame('**A**, **B** and **C**', AdminActivity::names(['A', 'B', ' ', 'C']));
        $this->assertSame('**A**, **B**, **C** and 1 other', AdminActivity::names(['A', 'B', 'C', 'D']));
        $this->assertSame('**Untitled**', AdminActivity::name('  '));
        $this->assertSame('**Bold**', AdminActivity::name('**Bold**'), 'A name cannot break the bold markers.');

        $one = DepartmentActivity::bulk('activated', ['Arts']);
        $this->assertSame('department_activated', $one->type);
        $this->assertSame('Department activated', $one->title, 'One item reads like the single action.');
        $this->assertNull(DepartmentActivity::bulk('deleted', []));

        $this->assertSame(
            ':actor updated the name and description of the **Arts** department.',
            DepartmentActivity::updated('d-1', 'Arts', ['department_name', 'description', 'school_branch_id'])->message
        );
        $this->assertSame(
            'An administrator marked the student **Ama Bih** as a dropout. Reason: Relocated abroad. They no longer appear in the active student list and can be reinstated at any time.',
            StudentActivity::markedAsDropout(['Ama Bih'], 'Relocated abroad')->messageFor(null, false)
        );
    }
}
