<?php

namespace Tests\Feature\Authorization;

use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Models\Schooladmin;
use App\Services\RBAC\PermissionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Administrators created before permissions were enforced, often with no
 * role, keep working once checks are on.
 */
class RolelessAdminBackfillTest extends TestCase
{
    use RefreshDatabase;

    protected bool $enforcePermissions = true;

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/00_system/2026_12_07_090200_give_roleless_school_admins_their_access.php');
        $migration->up();
    }

    private function admin(string $id, string $branch, string $createdAt): void
    {
        DB::table('school_admins')->insert([
            'id' => $id, 'first_name' => $id, 'last_name' => 'A', 'name' => "{$id} A", 'email' => "{$id}@example.com",
            'password' => 'x', 'username' => $id, 'school_branch_id' => $branch, 'created_at' => $createdAt,
        ]);
    }

    public function test_each_branch_gets_a_super_admin_and_roleless_admins_get_the_admin_role(): void
    {
        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'One', 'abbreviation' => 'O'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Two', 'abbreviation' => 'T'],
        ]);
        app(PermissionSyncService::class)->sync();

        // Branch 1: signed up without a role, then a second admin.
        $this->admin('founder', 'branch-1', '2026-01-01 08:00:00');
        $this->admin('later', 'branch-1', '2026-02-01 08:00:00');
        // Branch 2: already has a super admin, plus one admin with only a direct permission.
        $this->admin('boss', 'branch-2', '2026-03-01 08:00:00');
        $this->admin('helper', 'branch-2', '2026-01-01 08:00:00');
        $this->admin('direct', 'branch-2', '2026-01-02 08:00:00');
        Schooladmin::find('boss')->assignRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN);
        Schooladmin::find('direct')->givePermissionTo('student.view');

        $this->runBackfill();
        $this->runBackfill(); // a second run changes nothing

        $roles = fn (string $id) => Schooladmin::find($id)->getRoleNames()->all();
        $this->assertSame([SchoolAdminRoles::SCHOOL_SUPER_ADMIN], $roles('founder'));
        $this->assertSame([SchoolAdminRoles::SCHOOL_ADMIN], $roles('later'));
        $this->assertSame([SchoolAdminRoles::SCHOOL_SUPER_ADMIN], $roles('boss'));
        $this->assertSame([SchoolAdminRoles::SCHOOL_ADMIN], $roles('helper'));
        $this->assertSame([], $roles('direct'), 'an admin given permissions on purpose is left alone');
        $this->assertSame(4, DB::table('model_has_roles')->count());
    }
}
