<?php

namespace App\Services\RBAC;

use App\Constant\Authorization\PermissionRegistry;
use App\Constant\Authorization\Permissions\PermissionModules;
use App\Constant\System\Guards;
use App\Models\Permission;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

/**
 * Presents permissions the way the frontend shows them: grouped by module
 * and resource, with labels and descriptions from the registry.
 */
class PermissionCatalogService
{
    /**
     * Every school administrator permission, as Spatie has them stored,
     * keyed by name. Read from Spatie's permission cache.
     *
     * @return Collection<string, Permission>
     */
    public function storedPermissions(string $guard = Guards::SCHOOL_ADMIN): Collection
    {
        return app(PermissionRegistrar::class)->getPermissions(['guard_name' => $guard])
            ->filter(fn ($permission) => PermissionRegistry::has($permission->name, $guard))
            ->keyBy('name');
    }

    /**
     * The whole catalogue: modules, each with its permission groups.
     */
    public function tree(string $guard = Guards::SCHOOL_ADMIN): array
    {
        $stored = $this->storedPermissions($guard);
        $groups = collect($this->groups($stored->values(), $guard));

        return collect(PermissionModules::LABELS)
            ->map(fn (string $label, string $module) => [
                'module' => $module,
                'label' => $label,
                'groups' => $groups->where('module', $module)->values()->all(),
            ])
            ->filter(fn (array $module) => $module['groups'] !== [])
            ->values()
            ->all();
    }

    /**
     * The given permissions, grouped by resource in registry order. Each
     * group keeps the "category" key the existing frontend reads.
     *
     * @param iterable<Permission> $permissions
     * @param array<string, string[]> $sources optional: permission name => where it comes from
     */
    public function groups(iterable $permissions, string $guard = Guards::SCHOOL_ADMIN, array $sources = []): array
    {
        $byName = collect($permissions)->keyBy('name');
        $result = [];

        foreach (PermissionRegistry::groups($guard) as $group) {
            $items = [];
            foreach ($group::definitions() as $definition) {
                $permission = $byName->get($definition->name);
                if ($permission === null) {
                    continue;
                }
                $item = [
                    'id' => $permission->uuid,
                    'name' => $definition->name,
                    'action' => $definition->action,
                    'label' => $definition->label,
                    'description' => $definition->description,
                ];
                if (isset($sources[$definition->name])) {
                    $item['sources'] = $sources[$definition->name];
                }
                $items[] = $item;
            }
            if ($items === []) {
                continue;
            }

            $result[] = [
                'category' => [
                    'id' => $group::resource(),
                    'name' => $group::label(),
                ],
                'resource' => $group::resource(),
                'label' => $group::label(),
                'description' => $group::description(),
                'module' => $group::module(),
                'module_label' => PermissionModules::label($group::module()),
                'permissions' => $items,
            ];
        }

        return $result;
    }

    /**
     * Looks up permissions given by id (uuid) or name. Anything that is not a
     * registry permission of the guard is reported, never created.
     *
     * @param string[] $identifiers
     * @return Collection<int, Permission>
     *
     * @throws \App\Exceptions\AppException
     */
    public function resolve(array $identifiers, string $guard = Guards::SCHOOL_ADMIN): Collection
    {
        $stored = $this->storedPermissions($guard);
        $byId = $stored->keyBy('uuid');
        $found = collect();
        $unknown = [];

        foreach (array_unique($identifiers) as $identifier) {
            $permission = $byId->get($identifier) ?? $stored->get($identifier);
            if ($permission === null) {
                $unknown[] = $identifier;
                continue;
            }
            $found->put($permission->uuid, $permission);
        }

        if ($unknown !== []) {
            throw new \App\Exceptions\AppException(
                'Some permissions do not exist: ' . implode(', ', $unknown),
                422,
                'Unknown Permissions',
                'Only the permissions SSS supports can be assigned. Reload the permission list and try again.'
            );
        }

        return $found->values();
    }
}
