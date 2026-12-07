<?php

namespace App\Console\Commands\Authorization;

use App\Constant\Authorization\PermissionRegistry;
use App\Services\RBAC\PermissionSyncService;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync
        {--prune : Delete permissions the registry no longer defines}';

    protected $description = 'Bring the permissions and system roles in the database in line with the permission registry';

    public function handle(PermissionSyncService $sync): int
    {
        $problems = PermissionRegistry::problems();
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        $report = $sync->sync((bool) $this->option('prune'));

        $this->info(count($report['created']) . ' permissions created, ' . $report['updated'] . ' updated.');
        foreach ($report['created'] as $name) {
            $this->line("  + {$name}");
        }
        if ($report['legacy_migrated'] !== []) {
            $this->info(count($report['legacy_migrated']) . ' old permissions replaced by their registry equivalents.');
        }
        if ($report['pruned'] !== []) {
            $this->warn(count($report['pruned']) . ' permissions not in the registry deleted:');
            foreach ($report['pruned'] as $name) {
                $this->line("  - {$name}");
            }
        } elseif ($report['orphaned'] !== []) {
            $this->warn(count($report['orphaned']) . ' permissions are not in the registry. Run with --prune to delete them:');
            foreach ($report['orphaned'] as $name) {
                $this->line("  ? {$name}");
            }
        }

        return self::SUCCESS;
    }
}
