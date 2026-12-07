<?php

use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Constant\System\Guards;
use App\Models\Schooladmin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Before permissions were enforced, an administrator with no role could do
 * everything, and signing a school up created its first administrator
 * without one. This keeps those accounts working once checks are on:
 *
 * - A branch with no super admin gets one: its earliest administrator.
 * - Any other administrator with no role and no direct permission gets the
 *   schoolAdmin role, the closest to what they could do before.
 *
 * Runs once. Afterwards an administrator with no role is a deliberate choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('school_admins') || !Schema::hasTable('model_has_roles')) {
            return;
        }
        if (!DB::table('school_admins')->exists()) {
            return;
        }

        $morph = (new Schooladmin())->getMorphClass();
        $superAdminRole = $this->roleId(SchoolAdminRoles::SCHOOL_SUPER_ADMIN);
        $schoolAdminRole = $this->roleId(SchoolAdminRoles::SCHOOL_ADMIN);

        $hasRole = DB::table('model_has_roles')->where('model_type', $morph)->pluck('model_uuid')->flip();
        $hasPermission = DB::table('model_has_permissions')->where('model_type', $morph)->pluck('model_uuid')->flip();
        $branchesWithSuperAdmin = DB::table('model_has_roles')
            ->join('school_admins', 'school_admins.id', '=', 'model_has_roles.model_uuid')
            ->where('model_has_roles.model_type', $morph)
            ->where('model_has_roles.role_id', $superAdminRole)
            ->pluck('school_admins.school_branch_id')
            ->flip();

        $admins = DB::table('school_admins')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'school_branch_id']);

        foreach ($admins as $admin) {
            if (!isset($branchesWithSuperAdmin[$admin->school_branch_id])) {
                $this->assign($superAdminRole, $admin->id, $morph);
                $branchesWithSuperAdmin[$admin->school_branch_id] = true;
                $hasRole[$admin->id] = true;
                continue;
            }
            if (!isset($hasRole[$admin->id]) && !isset($hasPermission[$admin->id])) {
                $this->assign($schoolAdminRole, $admin->id, $morph);
                $hasRole[$admin->id] = true;
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Role assignments made here are indistinguishable from later ones.
    }

    private function roleId(string $name): string
    {
        $id = DB::table('roles')->where('name', $name)->where('guard_name', Guards::SCHOOL_ADMIN)->value('uuid');
        if ($id !== null) {
            return $id;
        }

        // PermissionSeeder fills in the rest on the next seed.
        $id = (string) Str::uuid();
        DB::table('roles')->insert([
            'uuid' => $id,
            'name' => $name,
            'guard_name' => Guards::SCHOOL_ADMIN,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function assign(string $roleId, string $adminId, string $morph): void
    {
        $exists = DB::table('model_has_roles')
            ->where(['role_id' => $roleId, 'model_type' => $morph, 'model_uuid' => $adminId])
            ->exists();
        if (!$exists) {
            DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $morph, 'model_uuid' => $adminId]);
        }
    }
};
