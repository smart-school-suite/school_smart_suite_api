<?php

namespace Tests\Feature\Authorization;

use App\Constant\Authorization\Permissions\RBAC\AdminAccessPermissions;
use App\Constant\Authorization\Permissions\RBAC\RolePermissions;
use App\Constant\Authorization\Permissions\Student\StudentBatchPermissions;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;
use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Models\Role;
use App\Models\Schooladmin;
use App\Services\RBAC\PermissionSyncService;
use Illuminate\Foundation\Auth\User as GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Who may do what: reusable roles, permissions granted to one administrator,
 * the super admin, and the school branch each administrator is kept to.
 */
class AdminAccessScenariosTest extends TestCase
{
    use RefreshDatabase;

    protected bool $enforcePermissions = true;

    private const BATCHES = '/api/v1/student-batch';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert([
            ['id' => 'school-1', 'name' => 'First School', 'type' => 'private', 'country_id' => 'cm'],
            ['id' => 'school-2', 'name' => 'Second School', 'type' => 'private', 'country_id' => 'cm'],
        ]);
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-2', 'name' => 'Other', 'abbreviation' => 'OT'],
        ]);
        foreach ([
            'super' => 'branch-1', 'alice' => 'branch-1', 'bob' => 'branch-1',
            'super2' => 'branch-2', 'carol' => 'branch-2',
        ] as $id => $branch) {
            DB::table('school_admins')->insert([
                'id' => $id, 'first_name' => ucfirst($id), 'last_name' => 'Admin', 'name' => ucfirst($id) . ' Admin',
                'email' => "{$id}@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => $branch,
            ]);
        }
        DB::table('student_batches')->insert([
            ['id' => 'batch-1', 'name' => 'Batch One', 'description' => 'x', 'school_branch_id' => 'branch-1'],
            ['id' => 'batch-2', 'name' => 'Batch Two', 'description' => 'x', 'school_branch_id' => 'branch-2'],
        ]);

        app(PermissionSyncService::class)->sync();

        $this->admin('super')->assignRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN);
        $this->admin('super2')->assignRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN);
    }

    private function admin(string $id): Schooladmin
    {
        return Schooladmin::query()->findOrFail($id);
    }

    /** Signs in as the administrator, freshly loaded so their roles are current. */
    private function as(string $id): static
    {
        $admin = $this->admin($id);
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');

        return $this;
    }

    private function createRole(string $name, array $permissions, string $as = 'super'): string
    {
        return $this->as($as)
            ->postJson('/api/v1/role', ['name' => $name, 'permissions' => $permissions])
            ->assertSuccessful()
            ->json('data.id');
    }

    private function assignRole(string $roleId, string $adminId, string $as = 'super')
    {
        return $this->as($as)->postJson("/api/v1/role/school-admins/{$adminId}", ['roles' => [$roleId]]);
    }

    private function grant(array $permissions, string $adminId, string $as = 'super')
    {
        return $this->as($as)->postJson("/api/v1/permission/school-admin/{$adminId}", ['permissions' => $permissions]);
    }

    // 1. One reusable role, held by several administrators.
    public function test_administrators_with_the_same_role_get_the_same_access(): void
    {
        $role = $this->createRole('Registrar', [StudentBatchPermissions::VIEW]);
        $this->assignRole($role, 'alice')->assertSuccessful();
        $this->assignRole($role, 'bob')->assertSuccessful();

        $this->as('alice')->getJson(self::BATCHES)->assertOk();
        $this->as('bob')->getJson(self::BATCHES)->assertOk();

        $this->assertSame(1, Role::query()->where('display_name', 'Registrar')->count(), 'one role, not one per administrator');
    }

    // 2. A permission granted to one administrator reaches only them.
    public function test_a_direct_permission_reaches_only_that_administrator(): void
    {
        $role = $this->createRole('Clerk', []);
        $this->assignRole($role, 'alice');
        $this->assignRole($role, 'bob');

        $this->grant([StudentBatchPermissions::VIEW], 'alice')->assertSuccessful();

        $this->as('alice')->getJson(self::BATCHES)->assertOk();
        $this->as('bob')->getJson(self::BATCHES)->assertForbidden();
        $this->assertEmpty(Role::findById($role, 'schooladmin')->permissions, 'the shared role is unchanged');
    }

    // 3. Changing a role changes every administrator who holds it.
    public function test_a_role_change_reaches_every_holder(): void
    {
        $role = $this->createRole('Registrar', []);
        $this->assignRole($role, 'alice');
        $this->assignRole($role, 'bob');
        $this->as('alice')->getJson(self::BATCHES)->assertForbidden();

        $this->as('super')
            ->postJson("/api/v1/role/{$role}/permissions", ['permissions' => [StudentBatchPermissions::VIEW]])
            ->assertSuccessful();

        $this->as('alice')->getJson(self::BATCHES)->assertOk();
        $this->as('bob')->getJson(self::BATCHES)->assertOk();

        $this->as('super')
            ->putJson("/api/v1/role/{$role}/permissions", ['permissions' => []])
            ->assertSuccessful();

        $this->as('alice')->getJson(self::BATCHES)->assertForbidden();
        $this->as('bob')->getJson(self::BATCHES)->assertForbidden();
    }

    // 4. Revoking a direct permission keeps the same permission from a role.
    public function test_revoking_a_direct_permission_keeps_it_from_the_role(): void
    {
        $role = $this->createRole('Registrar', [StudentBatchPermissions::VIEW]);
        $this->assignRole($role, 'alice');
        $this->grant([StudentBatchPermissions::VIEW, StudentPermissions::VIEW], 'alice');

        $this->as('super')
            ->postJson('/api/v1/permission/school-admin/alice/revoke', ['permissions' => [StudentBatchPermissions::VIEW]])
            ->assertSuccessful();

        $alice = $this->admin('alice');
        $this->assertFalse($alice->hasDirectPermission(StudentBatchPermissions::VIEW));
        $this->assertTrue($alice->hasDirectPermission(StudentPermissions::VIEW));
        $this->as('alice')->getJson(self::BATCHES)->assertOk();

        $sources = collect($this->as('super')->getJson('/api/v1/permission/school-admin/alice/effective')->json('data.permissions'))
            ->flatMap(fn ($group) => $group['permissions'])
            ->keyBy('name');
        $this->assertSame(['Registrar'], $sources[StudentBatchPermissions::VIEW]['sources']);
        $this->assertSame(['direct'], $sources[StudentPermissions::VIEW]['sources']);
    }

    // 5. Removing a role keeps the administrator's direct permissions.
    public function test_removing_a_role_keeps_direct_permissions(): void
    {
        $role = $this->createRole('Registrar', [StudentPermissions::VIEW]);
        $this->assignRole($role, 'alice');
        $this->grant([StudentBatchPermissions::VIEW], 'alice');

        $this->as('super')
            ->deleteJson('/api/v1/role/school-admins/alice', ['roles' => [$role]])
            ->assertSuccessful();

        $alice = $this->admin('alice');
        $this->assertFalse($alice->hasRole('Registrar'));
        $this->assertFalse($alice->hasPermissionTo(StudentPermissions::VIEW));
        $this->as('alice')->getJson(self::BATCHES)->assertOk();
    }

    // 6. The super admin may do everything, without stored permissions.
    public function test_the_super_admin_may_do_everything(): void
    {
        $this->assertEmpty($this->admin('super')->getAllPermissions());

        $this->as('super')->getJson(self::BATCHES)->assertOk();
        $this->as('super')->getJson('/api/v1/role/audit-log')->assertOk();
        $this->as('super')->postJson('/api/v1/role', ['name' => 'Bursar'])->assertSuccessful();

        $me = $this->as('super')->getJson('/api/v1/permission/me')->assertOk();
        $this->assertTrue($me->json('data.is_super_admin'));
        $this->assertContains(StudentPermissions::DELETE, $me->json('data.permission_names'));
    }

    // 7. A school never sees or changes another school's roles or administrators.
    public function test_schools_do_not_reach_each_others_roles_or_administrators(): void
    {
        $role = $this->createRole('Registrar', [StudentBatchPermissions::VIEW]);

        $this->as('super2')->getJson("/api/v1/role/{$role}")->assertNotFound();
        $this->as('super2')->putJson("/api/v1/role/{$role}", ['name' => 'Taken'])->assertNotFound();
        $this->as('super2')->deleteJson("/api/v1/role/{$role}")->assertNotFound();
        $this->assignRole($role, 'carol', 'super2')->assertNotFound();
        $this->grant([StudentBatchPermissions::VIEW], 'alice', 'super2')->assertNotFound();
        $this->as('super2')->getJson('/api/v1/permission/school-admin/alice/effective')->assertNotFound();

        $names = collect($this->as('super2')->getJson('/api/v1/role')->assertOk()->json('data'))->pluck('name');
        $this->assertNotContains('Registrar', $names);

        // The same name is free in the other school.
        $this->createRole('Registrar', [], 'super2');
    }

    // 8. A permission works only on the administrator's own branch data.
    public function test_permissions_reach_only_the_administrators_branch(): void
    {
        $this->grant([StudentBatchPermissions::VIEW], 'alice')->assertSuccessful();
        $this->grant([StudentBatchPermissions::VIEW], 'carol', 'super2')->assertSuccessful();

        $this->assertSame(['batch-1'], collect($this->as('alice')->getJson(self::BATCHES)->json('data'))->pluck('id')->all());
        $this->assertSame(['batch-2'], collect($this->as('carol')->getJson(self::BATCHES)->json('data'))->pluck('id')->all());
        $this->assertSame(['batch-2'], collect($this->as('super2')->getJson(self::BATCHES)->json('data'))->pluck('id')->all());
    }

    // 9. Protected endpoints refuse administrators without the permission.
    public function test_protected_endpoints_need_their_permission(): void
    {
        $this->as('alice')->getJson(self::BATCHES)->assertForbidden();
        $this->as('alice')->postJson(self::BATCHES . '/bulk-delete', ['batchIds' => ['batch-1']])->assertForbidden();
        $this->as('alice')->getJson('/api/v1/role')->assertForbidden();
        $this->as('alice')->postJson('/api/v1/role', ['name' => 'Mine'])->assertForbidden();
        $this->as('alice')->postJson('/api/v1/role/school-admins/alice', ['roles' => ['x']])->assertForbidden();
        $this->as('alice')->postJson('/api/v1/permission/school-admin/bob', ['permissions' => [StudentPermissions::VIEW]])->assertForbidden();

        // Viewing is not deleting.
        $this->grant([StudentBatchPermissions::VIEW], 'alice');
        $this->as('alice')->getJson(self::BATCHES)->assertOk();
        $this->as('alice')->postJson(self::BATCHES . '/bulk-delete', ['batchIds' => ['batch-1']])->assertForbidden();
        $this->assertDatabaseHas('student_batches', ['id' => 'batch-1']);

        // Any one of a route's permissions is enough.
        $this->grant([AdminAccessPermissions::VIEW], 'bob');
        $this->as('bob')->getJson('/api/v1/role')->assertOk();
    }

    // 10. Spatie's cache is cleared on every change.
    public function test_changes_take_effect_on_the_next_request(): void
    {
        $this->as('alice')->getJson(self::BATCHES)->assertForbidden();
        app(\Spatie\Permission\PermissionRegistrar::class)->getPermissions(); // warm the cache

        $role = $this->createRole('Registrar', []);
        $this->assignRole($role, 'alice');
        $this->as('super')->postJson("/api/v1/role/{$role}/permissions", ['permissions' => [StudentBatchPermissions::VIEW]]);
        $this->as('alice')->getJson(self::BATCHES)->assertOk();

        $this->as('super')->postJson("/api/v1/role/{$role}/permissions/remove", ['permissions' => [StudentBatchPermissions::VIEW]]);
        $this->as('alice')->getJson(self::BATCHES)->assertForbidden();
    }

    // 11. Permissions belong to the school administrator guard only.
    public function test_only_school_administrators_use_school_administrator_permissions(): void
    {
        $this->grant(['schoolAdmin.student.view'], 'alice')->assertStatus(422);
        $this->grant(['not.a_permission'], 'alice')->assertStatus(422);
        $this->assertEmpty($this->admin('alice')->getAllPermissions());

        // Teachers and students sign in through Sanctum too; any user that is
        // not a school administrator is refused here.
        $other = (new class extends GenericUser { use HasApiTokens; })->forceFill(['id' => 'teacher-1', 'school_branch_id' => 'branch-1']);
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/role')->assertForbidden();
        $this->postJson('/api/v1/permission/school-admin/alice', ['permissions' => [StudentPermissions::VIEW]])->assertForbidden();
        $this->assertEmpty($this->admin('alice')->getAllPermissions());

        $this->assertSame(
            ['schooladmin'],
            DB::table('permissions')->whereIn('name', [StudentPermissions::VIEW, RolePermissions::CREATE])->distinct()->pluck('guard_name')->all()
        );
    }

    // 12. No administrator can give access they do not have.
    public function test_administrators_cannot_raise_their_own_or_others_access(): void
    {
        $this->grant([AdminAccessPermissions::MANAGE_PERMISSIONS, AdminAccessPermissions::MANAGE_ROLES, RolePermissions::CREATE, StudentPermissions::VIEW], 'alice');
        $super = Role::findByName(SchoolAdminRoles::SCHOOL_SUPER_ADMIN, 'schooladmin');

        // Not to themselves.
        $this->grant([StudentPermissions::DELETE], 'alice', 'alice')->assertForbidden();
        // Not a permission they lack.
        $this->grant([StudentPermissions::DELETE], 'bob', 'alice')->assertForbidden();
        $this->as('alice')->postJson('/api/v1/role', ['name' => 'Wide', 'permissions' => [StudentPermissions::DELETE]])->assertForbidden();
        // Not the super admin role, and not a super admin's access.
        $this->assignRole($super->uuid, 'bob', 'alice')->assertForbidden();
        $this->as('alice')->postJson('/api/v1/permission/school-admin/super/revoke', ['permissions' => [StudentPermissions::VIEW]])->assertForbidden();
        // What they hold, they may pass on.
        $this->grant([StudentPermissions::VIEW], 'bob', 'alice')->assertSuccessful();

        // System roles are not editable, and the last super admin stays.
        $this->as('super')->putJson("/api/v1/role/{$super->uuid}", ['name' => 'Mine'])->assertForbidden();
        $this->as('super')->deleteJson("/api/v1/role/{$super->uuid}")->assertForbidden();
        $this->assignRole($super->uuid, 'bob')->assertSuccessful();
        $this->as('bob')->deleteJson('/api/v1/role/school-admins/super', ['roles' => [$super->uuid]])->assertSuccessful();
        $this->as('super')->getJson(self::BATCHES)->assertForbidden();
        $this->assertTrue($this->admin('bob')->hasRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN));
    }

    // 13. Every change is recorded.
    public function test_access_changes_are_audited_per_branch(): void
    {
        $role = $this->createRole('Registrar', [StudentBatchPermissions::VIEW]);
        $this->assignRole($role, 'alice');
        $this->grant([StudentPermissions::VIEW], 'alice');
        $this->createRole('Other', [], 'super2');

        $actions = collect($this->as('super')->getJson('/api/v1/role/audit-log')->assertOk()->json('data'))->pluck('action');
        $this->assertEqualsCanonicalizing(['role.created', 'admin.roles_assigned', 'admin.permissions_granted'], $actions->all());
        $this->assertSame(1, DB::table('rbac_audit_logs')->where('school_branch_id', 'branch-2')->count());
    }

    public function test_a_role_still_held_cannot_be_deleted(): void
    {
        $role = $this->createRole('Registrar', []);
        $this->assignRole($role, 'alice');

        $this->as('super')->deleteJson("/api/v1/role/{$role}")->assertStatus(409);

        $this->as('super')->postJson('/api/v1/role/school-admins/alice/remove', ['roles' => [$role]])->assertSuccessful();
        $this->as('super')->deleteJson("/api/v1/role/{$role}")->assertSuccessful();
        $this->assertNull(Role::query()->find($role));
    }
}
