<?php

namespace Database\Seeders;

use App\Constant\System\Guards;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Teachers and students get every permission of their guard. School
 * administrator roles are handled by PermissionSeeder (SystemRoles).
 * Safe to repeat.
 */
class AssignPermissionToRoles extends Seeder
{
    public function run(): void
    {
        foreach (['teacher' => Guards::TEACHER, 'student' => Guards::STUDENT] as $roleName => $guard) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', $guard)->first();
            if ($role === null) {
                continue;
            }
            $role->syncPermissions(Permission::query()->where('guard_name', $guard)->pluck('name')->all());
        }
    }
}
