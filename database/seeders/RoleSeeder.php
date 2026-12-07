<?php

namespace Database\Seeders;

use App\Services\RBAC\PermissionSyncService;
use Illuminate\Database\Seeder;

/**
 * The roles SSS defines (App\Constant\Authorization\SystemRoles). Safe to
 * repeat.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionSyncService::class)->syncSystemRoles();
    }
}
