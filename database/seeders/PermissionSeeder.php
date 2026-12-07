<?php

namespace Database\Seeders;

use App\Services\RBAC\PermissionSyncService;
use Illuminate\Database\Seeder;

/**
 * Every supported permission, from App\Constant\Authorization\PermissionRegistry,
 * and the permissions of the system roles. Also moves grants of the old
 * permission names to their replacements. Safe to repeat.
 */
class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $report = app(PermissionSyncService::class)->sync();

        if ($this->command !== null) {
            $this->command->info(sprintf(
                'Permissions: %d created, %d updated, %d old names migrated, %d not in the registry.',
                count($report['created']),
                $report['updated'],
                count($report['legacy_migrated']),
                count($report['orphaned'])
            ));
        }
    }
}
