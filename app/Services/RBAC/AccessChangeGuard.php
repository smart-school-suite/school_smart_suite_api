<?php

namespace App\Services\RBAC;

use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Constant\Authorization\SystemRoles;
use App\Constant\System\Guards;
use App\Exceptions\AppException;
use App\Models\Role;
use App\Models\Schooladmin;
use Illuminate\Support\Collection;

/**
 * The rules that keep administrators from giving themselves, or anyone else,
 * more access than they are allowed to hand out. Route permissions decide
 * whether someone may manage access at all; these rules decide what they may
 * change.
 */
class AccessChangeGuard
{
    public function isSuperAdmin(Schooladmin $admin): bool
    {
        return $admin->hasRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN, Guards::SCHOOL_ADMIN);
    }

    /**
     * The administrator whose access is being changed, from the actor's own
     * branch. Administrators of other branches are reported as not found.
     */
    public function findTarget(string $schoolAdminId, string $schoolBranchId): Schooladmin
    {
        $admin = Schooladmin::query()
            ->where('school_branch_id', $schoolBranchId)
            ->find($schoolAdminId);

        if ($admin === null) {
            throw new AppException('School Admin Not Found', 404, 'Not Found', 'No administrator with this id exists in your school branch.');
        }

        return $admin;
    }

    /**
     * Nobody changes their own access, and only a super admin changes a
     * super admin's.
     */
    public function assertCanChangeAccessOf(Schooladmin $actor, Schooladmin $target): void
    {
        if ($actor->is($target)) {
            throw new AppException(
                'You cannot change your own roles or permissions.',
                403,
                'Not Allowed',
                'Ask another administrator with access management rights to make this change.'
            );
        }

        if ($this->isSuperAdmin($target) && !$this->isSuperAdmin($actor)) {
            throw new AppException(
                "Only a super admin can change a super admin's access.",
                403,
                'Not Allowed',
                "A super admin's roles and permissions can only be changed by another super admin."
            );
        }
    }

    /**
     * An administrator can only hand out permissions they hold themselves.
     *
     * @param Collection<int, \App\Models\Permission> $permissions
     */
    public function assertCanGrant(Schooladmin $actor, Collection $permissions): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        $held = $actor->getAllPermissions()->pluck('name')->flip();
        $missing = $permissions->pluck('name')->reject(fn (string $name) => $held->has($name))->values();

        if ($missing->isNotEmpty()) {
            throw new AppException(
                'You can only give permissions you hold yourself. Missing: ' . $missing->implode(', '),
                403,
                'Not Allowed',
                'To give these permissions, you need to hold them yourself. Ask a super admin to make this change.'
            );
        }
    }

    /**
     * Super admin is only given or taken away by a super admin.
     *
     * @param Collection<int, Role> $roles
     */
    public function assertCanAssignRoles(Schooladmin $actor, Collection $roles): void
    {
        $superAdminRoles = $roles->filter(
            fn (Role $role) => SystemRoles::isSuperAdminRole($role->name, $role->guard_name)
        );

        if ($superAdminRoles->isNotEmpty() && !$this->isSuperAdmin($actor)) {
            throw new AppException(
                'Only a super admin can give or remove the super admin role.',
                403,
                'Not Allowed',
                'Ask a super admin of your school to make this change.'
            );
        }

        $this->assertCanGrant($actor, $roles->flatMap(fn (Role $role) => $role->permissions)->unique('uuid')->values());
    }

    /**
     * A branch always keeps at least one super admin.
     *
     * @param Collection<int, Role> $roles
     */
    public function assertKeepsASuperAdmin(Schooladmin $target, Collection $roles): void
    {
        $removesSuperAdmin = $roles->contains(
            fn (Role $role) => SystemRoles::isSuperAdminRole($role->name, $role->guard_name)
        );
        if (!$removesSuperAdmin || !$this->isSuperAdmin($target)) {
            return;
        }

        $otherSuperAdmins = Schooladmin::query()
            ->where('school_branch_id', $target->school_branch_id)
            ->whereKeyNot($target->getKey())
            ->role(SchoolAdminRoles::SCHOOL_SUPER_ADMIN, Guards::SCHOOL_ADMIN)
            ->exists();

        if (!$otherSuperAdmins) {
            throw new AppException(
                'A school branch must keep at least one super admin.',
                409,
                'Last Super Admin',
                'Make another administrator a super admin before removing this one.'
            );
        }
    }

    public function assertEditable(Role $role): void
    {
        if ($role->is_system) {
            throw new AppException(
                'This role is defined by SSS and cannot be changed.',
                403,
                'System Role',
                'Create a role of your own with the permissions you need instead.'
            );
        }
    }
}
