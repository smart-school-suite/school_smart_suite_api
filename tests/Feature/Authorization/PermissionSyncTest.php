<?php

namespace Tests\Feature\Authorization;

use App\Constant\Authorization\PermissionRegistry;
use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Constant\Authorization\SystemRoles;
use App\Constant\System\Guards;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Schooladmin;
use App\Services\RBAC\PermissionSyncService;
use Database\Seeders\AssignPermissionToRoles;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The seeders run on every deploy: they must bring the database in line
 * with the registry, keep what administrators already have, and change
 * nothing the second time.
 */
class PermissionSyncTest extends TestCase
{
    use RefreshDatabase;

    protected bool $enforcePermissions = true;

    private function seedAll(): void
    {
        $this->seed([RoleSeeder::class, PermissionSeeder::class, AssignPermissionToRoles::class]);
    }

    /** A permission as the old seeders stored it. */
    private function legacyPermission(string $name): string
    {
        if (!DB::table('permission_categories')->where('id', 'legacy')->exists()) {
            DB::table('permission_categories')->insert(['id' => 'legacy', 'title' => 'Old category', 'description' => 'x']);
        }
        $id = (string) Str::uuid();
        DB::table('permissions')->insert(['uuid' => $id, 'name' => $name, 'guard_name' => Guards::SCHOOL_ADMIN, 'permission_category_id' => 'legacy']);

        return $id;
    }

    private function snapshot(): array
    {
        return [
            'permissions' => DB::table('permissions')->orderBy('uuid')->get()->map(fn ($r) => (array) $r)->all(),
            'roles' => DB::table('roles')->orderBy('uuid')->get()->map(fn ($r) => (array) $r)->all(),
            'role_has_permissions' => DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->map(fn ($r) => (array) $r)->all(),
            'categories' => DB::table('permission_categories')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_seeding_creates_the_registry_and_the_second_run_changes_nothing(): void
    {
        $this->seedAll();

        $this->assertSame(
            count(PermissionRegistry::names(Guards::SCHOOL_ADMIN)),
            Permission::query()->where('guard_name', Guards::SCHOOL_ADMIN)->count()
        );
        $schoolAdmin = Role::findByName(SchoolAdminRoles::SCHOOL_ADMIN, Guards::SCHOOL_ADMIN);
        $this->assertTrue($schoolAdmin->is_system);
        $this->assertEqualsCanonicalizing(SystemRoles::permissions()[SchoolAdminRoles::SCHOOL_ADMIN], $schoolAdmin->permissions->pluck('name')->all());
        $this->assertTrue(Role::findByName(SchoolAdminRoles::SCHOOL_SUPER_ADMIN, Guards::SCHOOL_ADMIN)->is_system);

        $before = $this->snapshot();
        $this->seedAll();
        $this->assertEquals($before, $this->snapshot());

        $report = app(PermissionSyncService::class)->sync();
        $this->assertSame([], $report['created']);
        $this->assertSame(0, $report['updated']);
        $this->assertSame([], $report['legacy_migrated']);
    }

    public function test_existing_roles_and_grants_move_to_the_new_permissions(): void
    {
        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'fon@example.com',
            'password' => 'x', 'username' => 'fon', 'school_branch_id' => 'branch-1',
        ]);

        // A database as the old seeders left it: old names, a role holding
        // some, an administrator holding the role and a direct grant.
        $legacy = [];
        foreach (['schoolAdmin.student.activate', 'schoolAdmin.student.batch.create', 'schoolAdmin.role.assign'] as $name) {
            $legacy[$name] = $this->legacyPermission($name);
        }
        $roleId = (string) Str::uuid();
        DB::table('roles')->insert(['uuid' => $roleId, 'name' => SchoolAdminRoles::SCHOOL_ADMIN, 'guard_name' => Guards::SCHOOL_ADMIN]);
        DB::table('role_has_permissions')->insert([
            ['role_id' => $roleId, 'permission_id' => $legacy['schoolAdmin.student.activate']],
        ]);
        $morph = (new Schooladmin())->getMorphClass();
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $morph, 'model_uuid' => 'admin-1']);
        DB::table('model_has_permissions')->insert([
            ['permission_id' => $legacy['schoolAdmin.student.batch.create'], 'model_type' => $morph, 'model_uuid' => 'admin-1'],
            ['permission_id' => $legacy['schoolAdmin.role.assign'], 'model_type' => $morph, 'model_uuid' => 'admin-1'],
        ]);

        $this->seedAll();

        $this->assertSame(0, DB::table('permissions')->whereIn('name', array_keys($legacy))->count());
        $admin = Schooladmin::query()->findOrFail('admin-1');
        $this->assertTrue($admin->hasRole(SchoolAdminRoles::SCHOOL_ADMIN), 'the role assignment is kept');
        $this->assertEqualsCanonicalizing(
            ['student_batch.create', 'admin_access.manage_roles'],
            $admin->getDirectPermissions()->pluck('name')->all(),
            'direct grants move to their replacements'
        );
        $this->assertTrue($admin->hasPermissionTo('student.update'));
        $this->assertSame(1, Role::query()->where('name', SchoolAdminRoles::SCHOOL_ADMIN)->count());
    }

    public function test_the_sync_command_reports_and_prunes_orphans_only_when_asked(): void
    {
        $this->seedAll();
        $this->legacyPermission('schoolAdmin.unknown.view');

        $this->artisan('permissions:sync')->assertSuccessful();
        $this->assertDatabaseHas('permissions', ['name' => 'schoolAdmin.unknown.view']);

        $this->artisan('permissions:sync', ['--prune' => true])->assertSuccessful();
        $this->assertDatabaseMissing('permissions', ['name' => 'schoolAdmin.unknown.view']);
    }
}
