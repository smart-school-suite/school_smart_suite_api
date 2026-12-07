<?php

namespace App\Services\RBAC;

use App\Constant\Authorization\LegacyPermissionMap;
use App\Constant\Authorization\PermissionRegistry;
use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\SystemRoles;
use App\Constant\System\Guards;
use App\Models\Permission;
use App\Models\PermissionCategory;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Brings the database in line with PermissionRegistry and SystemRoles.
 * Safe to run any number of times: a second run changes nothing.
 *
 * Runs on every deploy through PermissionSeeder, and on demand with
 * `php artisan permissions:sync`.
 */
class PermissionSyncService
{
    /**
     * @return array{created: string[], updated: int, legacy_migrated: string[], orphaned: string[], pruned: string[]}
     */
    public function sync(bool $prune = false): array
    {
        $report = DB::transaction(function () use ($prune) {
            $report = ['created' => [], 'updated' => 0, 'legacy_migrated' => [], 'orphaned' => [], 'pruned' => []];

            $this->syncPermissions($report);
            $this->migrateLegacyPermissions($report);
            $this->syncSystemRoles();
            $this->syncSystemRolePermissions();
            $this->findOrphans($report, $prune);

            return $report;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $report;
    }

    /**
     * Creates or updates the roles SSS defines, and marks them as system roles.
     */
    public function syncSystemRoles(): void
    {
        foreach (SystemRoles::definitions() as $definition) {
            $role = Role::query()->firstOrNew([
                'name' => $definition['role_name'],
                'guard_name' => $definition['guard'],
            ]);
            $role->fill([
                'display_name' => $definition['desc_name'],
                'description' => $definition['role_desc'],
                'is_system' => true,
                'school_branch_id' => null,
            ]);
            if ($role->isDirty() || !$role->exists) {
                $role->save();
            }
        }
    }

    private function syncPermissions(array &$report): void
    {
        $categoryIds = [];
        foreach (PermissionRegistry::GROUPS as $group) {
            $categoryIds[$group] = $this->syncCategory($group);
        }

        $existing = Permission::query()
            ->whereIn('guard_name', $this->registryGuards())
            ->get()
            ->keyBy(fn (Permission $p) => $p->guard_name . '|' . $p->name);

        foreach (PermissionRegistry::definitions() as $definition) {
            $values = [
                'desc_name' => $definition->label,
                'desc_text' => $definition->description,
                'permission_category_id' => $categoryIds[$definition->group],
            ];

            $permission = $existing->get($definition->guard . '|' . $definition->name);
            if ($permission === null) {
                Permission::query()->create($values + [
                    'name' => $definition->name,
                    'guard_name' => $definition->guard,
                ]);
                $report['created'][] = $definition->name;
                continue;
            }

            $permission->fill($values);
            if ($permission->isDirty()) {
                $permission->save();
                $report['updated']++;
            }
        }
    }

    /**
     * @param class-string<PermissionGroup> $group
     */
    private function syncCategory(string $group): string
    {
        $category = PermissionCategory::query()->firstOrNew(['key' => $group::guard() . ':' . $group::resource()]);
        $category->fill(['title' => $group::label(), 'description' => $group::description()]);
        if ($category->isDirty() || !$category->exists) {
            $category->save();
        }

        return $category->id;
    }

    /**
     * Gives every role and administrator holding an old permission its
     * registry replacements, then deletes the old permission.
     */
    private function migrateLegacyPermissions(array &$report): void
    {
        $guard = Guards::SCHOOL_ADMIN;
        $legacy = Permission::query()
            ->where('guard_name', $guard)
            ->whereIn('name', array_keys(LegacyPermissionMap::MAP))
            ->get();

        if ($legacy->isEmpty()) {
            return;
        }

        $newIds = Permission::query()
            ->where('guard_name', $guard)
            ->whereIn('name', array_unique(array_merge(...array_values(LegacyPermissionMap::MAP))))
            ->pluck('uuid', 'name');

        foreach ($legacy as $old) {
            $replacements = collect(LegacyPermissionMap::MAP[$old->name])
                ->map(fn (string $name) => $newIds[$name])
                ->all();

            foreach ($replacements as $newId) {
                $this->copyPivotRows('model_has_permissions', $old->uuid, $newId, ['model_type', 'model_uuid']);
                $this->copyPivotRows('role_has_permissions', $old->uuid, $newId, ['role_id']);
            }

            DB::table('model_has_permissions')->where('permission_id', $old->uuid)->delete();
            DB::table('role_has_permissions')->where('permission_id', $old->uuid)->delete();
            $old->delete();
            $report['legacy_migrated'][] = $old->name;
        }
    }

    /**
     * Copies each pivot row of one permission to another, skipping rows the
     * other permission already has.
     *
     * @param string[] $ownerColumns
     */
    private function copyPivotRows(string $table, string $fromId, string $toId, array $ownerColumns): void
    {
        $rows = DB::table($table)->where('permission_id', $fromId)->get($ownerColumns);
        foreach ($rows as $row) {
            $owner = (array) $row;
            $exists = DB::table($table)->where('permission_id', $toId)->where($owner)->exists();
            if (!$exists) {
                DB::table($table)->insert($owner + ['permission_id' => $toId]);
            }
        }
    }

    private function syncSystemRolePermissions(): void
    {
        foreach (SystemRoles::permissions() as $roleName => $names) {
            $role = Role::query()->where('name', $roleName)->where('is_system', true)->first();
            if ($role === null) {
                continue;
            }

            $wanted = Permission::query()
                ->where('guard_name', $role->guard_name)
                ->whereIn('name', $names)
                ->pluck('uuid')
                ->sort()
                ->values()
                ->all();
            $current = DB::table('role_has_permissions')
                ->where('role_id', $role->uuid)
                ->pluck('permission_id')
                ->sort()
                ->values()
                ->all();

            if ($wanted !== $current) {
                $role->syncPermissions($wanted);
            }
        }
    }

    /**
     * Permissions in the database, under a guard the registry manages, that
     * the registry no longer defines.
     */
    private function findOrphans(array &$report, bool $prune): void
    {
        $orphans = Permission::query()
            ->whereIn('guard_name', $this->registryGuards())
            ->get()
            ->reject(fn (Permission $p) => PermissionRegistry::has($p->name, $p->guard_name));

        $report['orphaned'] = $orphans->pluck('name')->values()->all();

        if ($prune) {
            foreach ($orphans as $orphan) {
                DB::table('model_has_permissions')->where('permission_id', $orphan->uuid)->delete();
                DB::table('role_has_permissions')->where('permission_id', $orphan->uuid)->delete();
                $orphan->delete();
                $report['pruned'][] = $orphan->name;
            }
        }
    }

    /**
     * @return string[]
     */
    private function registryGuards(): array
    {
        return array_values(array_unique(array_map(
            fn (string $group) => $group::guard(),
            PermissionRegistry::GROUPS
        )));
    }
}
