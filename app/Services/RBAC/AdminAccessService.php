<?php

namespace App\Services\RBAC;

use App\Constant\Authorization\PermissionRegistry;
use App\Constant\System\Guards;
use App\Models\Schooladmin;
use Illuminate\Support\Facades\DB;

/**
 * The roles and individual permissions of one administrator.
 *
 * What an administrator may do is the permissions of their roles plus the
 * permissions granted to them directly (Spatie's own behaviour). The two are
 * kept apart: revoking a direct permission leaves the same permission from a
 * role in place, and removing a role leaves direct permissions in place.
 *
 * Which school's data they reach is not affected: the administrator stays in
 * their branch, and only administrators of the actor's branch can be changed.
 */
class AdminAccessService
{
    public function __construct(
        private readonly PermissionCatalogService $catalog,
        private readonly RoleService $roles,
        private readonly AccessChangeGuard $guard,
        private readonly RbacAuditService $audit,
    ) {}

    public function getRoles(string $schoolAdminId, object $currentSchool): array
    {
        $admin = $this->guard->findTarget($schoolAdminId, $currentSchool->id);

        return $admin->roles->map(fn ($role) => $this->roles->summary($role))->values()->all();
    }

    public function getDirectPermissions(string $schoolAdminId, object $currentSchool): array
    {
        $admin = $this->guard->findTarget($schoolAdminId, $currentSchool->id);

        return $this->catalog->groups($admin->permissions);
    }

    /**
     * Everything the administrator may do, with where each permission comes
     * from: "direct", or the name of a role. A super admin may do everything.
     */
    public function getEffectivePermissions(string $schoolAdminId, object $currentSchool): array
    {
        $admin = $this->guard->findTarget($schoolAdminId, $currentSchool->id);
        $admin->loadMissing('roles.permissions', 'permissions');
        $isSuperAdmin = $this->guard->isSuperAdmin($admin);

        $sources = [];
        foreach ($admin->roles as $role) {
            foreach ($role->permissions as $permission) {
                $sources[$permission->name][] = $role->label();
            }
        }
        foreach ($admin->permissions as $permission) {
            $sources[$permission->name][] = 'direct';
        }

        $permissions = $isSuperAdmin
            ? $this->catalog->storedPermissions()->values()
            : $admin->getAllPermissions();

        if ($isSuperAdmin) {
            foreach ($permissions as $permission) {
                $sources[$permission->name] = array_merge($sources[$permission->name] ?? [], ['super admin']);
            }
        }

        return [
            'is_super_admin' => $isSuperAdmin,
            'roles' => $admin->roles->map(fn ($role) => $this->roles->summary($role))->values()->all(),
            'permission_names' => $permissions->pluck('name')
                ->filter(fn (string $name) => PermissionRegistry::has($name, Guards::SCHOOL_ADMIN))
                ->values()->all(),
            'permissions' => $this->catalog->groups($permissions, Guards::SCHOOL_ADMIN, $sources),
        ];
    }

    /**
     * Registry permissions the administrator does not have yet, by any route.
     */
    public function getAssignablePermissions(string $schoolAdminId, object $currentSchool): array
    {
        $admin = $this->guard->findTarget($schoolAdminId, $currentSchool->id);
        if ($this->guard->isSuperAdmin($admin)) {
            return [];
        }
        $held = $admin->getAllPermissions()->pluck('uuid')->flip();

        return $this->catalog->groups(
            $this->catalog->storedPermissions()->reject(fn ($p) => $held->has($p->uuid))->values()
        );
    }

    public function assignRoles(array $roleIds, string $schoolAdminId, object $currentSchool, Schooladmin $actor): array
    {
        $target = $this->guard->findTarget($schoolAdminId, $currentSchool->id);
        $this->guard->assertCanChangeAccessOf($actor, $target);
        $roles = $this->roles->findManyAvailable($roleIds, $currentSchool);
        $this->guard->assertCanAssignRoles($actor, $roles);

        DB::transaction(function () use ($target, $roles, $currentSchool, $actor) {
            $new = $roles->reject(fn ($role) => $target->hasRole($role))->values();
            if ($new->isEmpty()) {
                return;
            }
            $target->assignRole($new);

            $this->audit->record(RbacAuditService::ADMIN_ROLES_ASSIGNED, $actor, $currentSchool->id, $target, [
                'roles' => $new->map(fn ($role) => ['id' => $role->uuid, 'name' => $role->label()])->all(),
            ]);
        });

        return $this->getRoles($schoolAdminId, $currentSchool);
    }

    public function removeRoles(array $roleIds, string $schoolAdminId, object $currentSchool, Schooladmin $actor): array
    {
        $target = $this->guard->findTarget($schoolAdminId, $currentSchool->id);
        $this->guard->assertCanChangeAccessOf($actor, $target);
        $roles = $this->roles->findManyAvailable($roleIds, $currentSchool);
        $this->guard->assertCanAssignRoles($actor, $roles);
        $this->guard->assertKeepsASuperAdmin($target, $roles);

        DB::transaction(function () use ($target, $roles, $currentSchool, $actor) {
            $held = $roles->filter(fn ($role) => $target->hasRole($role))->values();
            if ($held->isEmpty()) {
                return;
            }
            // Only the roles go: permissions granted directly stay.
            foreach ($held as $role) {
                $target->removeRole($role);
            }

            $this->audit->record(RbacAuditService::ADMIN_ROLES_REMOVED, $actor, $currentSchool->id, $target, [
                'roles' => $held->map(fn ($role) => ['id' => $role->uuid, 'name' => $role->label()])->all(),
            ]);
        });

        return $this->getRoles($schoolAdminId, $currentSchool);
    }

    public function grantPermissions(array $identifiers, string $schoolAdminId, object $currentSchool, Schooladmin $actor): array
    {
        $target = $this->guard->findTarget($schoolAdminId, $currentSchool->id);
        $this->guard->assertCanChangeAccessOf($actor, $target);
        $permissions = $this->catalog->resolve($identifiers);
        $this->guard->assertCanGrant($actor, $permissions);

        DB::transaction(function () use ($target, $permissions, $currentSchool, $actor) {
            $direct = $target->permissions->pluck('uuid')->flip();
            $new = $permissions->reject(fn ($p) => $direct->has($p->uuid))->values();
            if ($new->isEmpty()) {
                return;
            }
            $target->givePermissionTo($new);

            $this->audit->record(RbacAuditService::ADMIN_PERMISSIONS_GRANTED, $actor, $currentSchool->id, $target, [
                'permissions' => $new->pluck('name')->all(),
            ]);
        });

        return $this->getDirectPermissions($schoolAdminId, $currentSchool);
    }

    public function revokePermissions(array $identifiers, string $schoolAdminId, object $currentSchool, Schooladmin $actor): array
    {
        $target = $this->guard->findTarget($schoolAdminId, $currentSchool->id);
        $this->guard->assertCanChangeAccessOf($actor, $target);
        $permissions = $this->catalog->resolve($identifiers);

        DB::transaction(function () use ($target, $permissions, $currentSchool, $actor) {
            $direct = $target->permissions->pluck('uuid')->flip();
            $held = $permissions->filter(fn ($p) => $direct->has($p->uuid))->values();
            if ($held->isEmpty()) {
                return;
            }
            // Only direct grants go: the same permission from a role stays.
            $target->revokePermissionTo($held);

            $this->audit->record(RbacAuditService::ADMIN_PERMISSIONS_REVOKED, $actor, $currentSchool->id, $target, [
                'permissions' => $held->pluck('name')->all(),
            ]);
        });

        return $this->getDirectPermissions($schoolAdminId, $currentSchool);
    }
}
