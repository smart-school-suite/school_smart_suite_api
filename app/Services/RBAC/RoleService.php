<?php

namespace App\Services\RBAC;

use App\Constant\System\Guards;
use App\Exceptions\AppException;
use App\Models\Role;
use App\Models\Schooladmin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reusable roles: named sets of registry permissions. A branch sees the
 * system roles and its own roles; it can only change its own. A change to a
 * role reaches every administrator who holds it.
 */
class RoleService
{
    public function __construct(
        private readonly PermissionCatalogService $catalog,
        private readonly AccessChangeGuard $guard,
        private readonly RbacAuditService $audit,
    ) {}

    public function getRoles(object $currentSchool): array
    {
        $roles = Role::query()
            ->availableToBranch($currentSchool->id, Guards::SCHOOL_ADMIN)
            ->withCount('permissions')
            ->orderByDesc('is_system')
            ->orderBy('display_name')
            ->get();

        $adminCounts = DB::table('model_has_roles')
            ->join('school_admins', 'school_admins.id', '=', 'model_has_roles.model_uuid')
            ->where('model_has_roles.model_type', (new Schooladmin())->getMorphClass())
            ->where('school_admins.school_branch_id', $currentSchool->id)
            ->whereIn('model_has_roles.role_id', $roles->pluck('uuid'))
            ->groupBy('model_has_roles.role_id')
            ->selectRaw('model_has_roles.role_id, count(*) as total')
            ->pluck('total', 'role_id');

        return $roles->map(fn (Role $role) => $this->summary($role) + [
            'permissions_count' => $role->permissions_count,
            'administrators_count' => (int) ($adminCounts[$role->uuid] ?? 0),
        ])->all();
    }

    public function getRole(string $roleId, object $currentSchool): array
    {
        $role = $this->findAvailable($roleId, $currentSchool);

        return $this->summary($role) + [
            'permissions' => $this->catalog->groups($role->permissions),
        ];
    }

    public function getRolePermissions(string $roleId, object $currentSchool): array
    {
        return $this->catalog->groups($this->findAvailable($roleId, $currentSchool)->permissions);
    }

    public function createRole(array $data, object $currentSchool, Schooladmin $actor): array
    {
        $this->assertNameFree($data['name'], $currentSchool->id);
        $permissions = $this->catalog->resolve($data['permissions'] ?? []);
        $this->guard->assertCanGrant($actor, $permissions);

        $role = DB::transaction(function () use ($data, $currentSchool, $actor, $permissions) {
            $role = Role::query()->create([
                'name' => Role::internalNameFor($currentSchool->id),
                'guard_name' => Guards::SCHOOL_ADMIN,
                'display_name' => $data['name'],
                'description' => $data['description'] ?? null,
                'school_branch_id' => $currentSchool->id,
                'is_system' => false,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);
            $role->syncPermissions($permissions);

            $this->audit->record(RbacAuditService::ROLE_CREATED, $actor, $currentSchool->id, $role, [
                'name' => $role->display_name,
                'description' => $role->description,
                'permissions' => $permissions->pluck('name')->values()->all(),
            ]);

            return $role;
        });

        return $this->getRole($role->uuid, $currentSchool);
    }

    public function updateRole(array $data, string $roleId, object $currentSchool, Schooladmin $actor): array
    {
        $role = $this->findOwned($roleId, $currentSchool);

        if (isset($data['name']) && $data['name'] !== $role->display_name) {
            $this->assertNameFree($data['name'], $currentSchool->id, $role->uuid);
        }

        $permissions = array_key_exists('permissions', $data)
            ? $this->catalog->resolve($data['permissions'] ?? [])
            : null;
        if ($permissions !== null) {
            $this->guard->assertCanGrant($actor, $this->added($role, $permissions));
        }

        DB::transaction(function () use ($role, $data, $permissions, $currentSchool, $actor) {
            $before = ['name' => $role->display_name, 'description' => $role->description];

            $role->fill(array_filter([
                'display_name' => $data['name'] ?? null,
                'description' => $data['description'] ?? null,
            ], fn ($value) => $value !== null));
            $role->updated_by = $actor->getKey();
            $role->save();

            $changes = ['before' => $before, 'after' => ['name' => $role->display_name, 'description' => $role->description]];
            if ($permissions !== null) {
                $changes['permissions'] = $this->applyPermissions($role, $permissions);
            }

            $this->audit->record(RbacAuditService::ROLE_UPDATED, $actor, $currentSchool->id, $role, $changes);
        });

        return $this->getRole($role->uuid, $currentSchool);
    }

    public function deleteRole(string $roleId, object $currentSchool, Schooladmin $actor): array
    {
        $role = $this->findOwned($roleId, $currentSchool);

        $holders = DB::table('model_has_roles')->where('role_id', $role->uuid)->count();
        if ($holders > 0) {
            throw new AppException(
                "This role is still assigned to {$holders} administrator(s).",
                409,
                'Role In Use',
                'Remove the role from every administrator who holds it, then delete it.'
            );
        }

        $summary = $this->summary($role);

        DB::transaction(function () use ($role, $currentSchool, $actor, $summary) {
            $permissions = $role->permissions->pluck('name')->values()->all();
            $role->delete();

            $this->audit->record(RbacAuditService::ROLE_DELETED, $actor, $currentSchool->id, $role, [
                'name' => $summary['name'],
                'description' => $summary['description'],
                'permissions' => $permissions,
            ]);
        });

        return $summary;
    }

    /**
     * Replaces the role's permissions with the given ones.
     */
    public function syncRolePermissions(string $roleId, array $identifiers, object $currentSchool, Schooladmin $actor): array
    {
        $role = $this->findOwned($roleId, $currentSchool);
        $permissions = $this->catalog->resolve($identifiers);
        $this->guard->assertCanGrant($actor, $this->added($role, $permissions));

        return $this->changePermissions($role, $permissions, $currentSchool, $actor);
    }

    public function addRolePermissions(string $roleId, array $identifiers, object $currentSchool, Schooladmin $actor): array
    {
        $role = $this->findOwned($roleId, $currentSchool);
        $permissions = $this->catalog->resolve($identifiers);
        $this->guard->assertCanGrant($actor, $permissions);

        return $this->changePermissions($role, $role->permissions->concat($permissions)->unique('uuid')->values(), $currentSchool, $actor);
    }

    public function removeRolePermissions(string $roleId, array $identifiers, object $currentSchool, Schooladmin $actor): array
    {
        $role = $this->findOwned($roleId, $currentSchool);
        $remove = $this->catalog->resolve($identifiers)->pluck('uuid')->flip();

        return $this->changePermissions(
            $role,
            $role->permissions->reject(fn ($p) => $remove->has($p->uuid))->values(),
            $currentSchool,
            $actor
        );
    }

    /**
     * A role the branch can see: a system role or one of its own.
     */
    public function findAvailable(string $roleId, object $currentSchool): Role
    {
        $role = Role::query()
            ->availableToBranch($currentSchool->id, Guards::SCHOOL_ADMIN)
            ->with('permissions')
            ->find($roleId);

        if ($role === null) {
            throw new AppException('Role Not Found', 404, 'Not Found', 'No role with this id is available to your school branch.');
        }

        return $role;
    }

    /**
     * @param string[] $roleIds
     * @return Collection<int, Role>
     */
    public function findManyAvailable(array $roleIds, object $currentSchool): Collection
    {
        $roles = Role::query()
            ->availableToBranch($currentSchool->id, Guards::SCHOOL_ADMIN)
            ->with('permissions')
            ->whereIn('uuid', array_unique($roleIds))
            ->get();

        if ($roles->count() !== count(array_unique($roleIds))) {
            throw new AppException('Role Not Found', 404, 'Not Found', 'One or more of these roles are not available to your school branch.');
        }

        return $roles;
    }

    public function summary(Role $role): array
    {
        return [
            'id' => $role->uuid,
            'name' => $role->label(),
            'description' => $role->description,
            'is_system' => (bool) $role->is_system,
            'editable' => !$role->is_system,
            'created_by' => $role->created_by,
            'updated_by' => $role->updated_by,
            'created_at' => $role->created_at,
            'updated_at' => $role->updated_at,
        ];
    }

    private function findOwned(string $roleId, object $currentSchool): Role
    {
        $role = $this->findAvailable($roleId, $currentSchool);
        $this->guard->assertEditable($role);

        return $role;
    }

    private function changePermissions(Role $role, Collection $permissions, object $currentSchool, Schooladmin $actor): array
    {
        DB::transaction(function () use ($role, $permissions, $currentSchool, $actor) {
            $changes = $this->applyPermissions($role, $permissions);
            $role->updated_by = $actor->getKey();
            $role->save();

            $this->audit->record(RbacAuditService::ROLE_PERMISSIONS_CHANGED, $actor, $currentSchool->id, $role, $changes);
        });

        return $this->getRole($role->uuid, $currentSchool);
    }

    /**
     * @return array{added: string[], removed: string[]}
     */
    private function applyPermissions(Role $role, Collection $permissions): array
    {
        $before = $role->permissions->pluck('name');
        $after = $permissions->pluck('name');

        // Spatie clears its permission cache, so every holder of the role
        // gets the new permissions on their next request.
        $role->syncPermissions($permissions);
        $role->load('permissions');

        return [
            'added' => $after->diff($before)->values()->all(),
            'removed' => $before->diff($after)->values()->all(),
        ];
    }

    private function added(Role $role, Collection $permissions): Collection
    {
        $current = $role->permissions->pluck('uuid')->flip();

        return $permissions->reject(fn ($p) => $current->has($p->uuid))->values();
    }

    private function assertNameFree(string $name, string $schoolBranchId, ?string $exceptRoleId = null): void
    {
        $taken = Role::query()
            ->availableToBranch($schoolBranchId, Guards::SCHOOL_ADMIN)
            ->when($exceptRoleId, fn ($q) => $q->where('uuid', '!=', $exceptRoleId))
            ->whereRaw('lower(coalesce(display_name, name)) = ?', [mb_strtolower(trim($name))])
            ->exists();

        if ($taken) {
            throw new AppException(
                "A role named \"{$name}\" already exists.",
                409,
                'Role Exists',
                'Choose another name, or add the permissions you need to the existing role.'
            );
        }
    }
}
