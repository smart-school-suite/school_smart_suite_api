<?php

namespace App\Constant\Authorization;

use App\Constant\Authorization\Permissions\RBAC\AdminAccessPermissions;
use App\Constant\Authorization\Permissions\RBAC\RolePermissions;
use App\Constant\Authorization\Permissions\School\SchoolPermissions;
use App\Constant\Authorization\Permissions\SchoolAdmin\SchoolAdminPermissions;
use App\Constant\Authorization\RoleDefination\AppAdminRoleDef;
use App\Constant\Authorization\RoleDefination\SchoolAdminRoleDef;
use App\Constant\Authorization\RoleDefination\StudentRoleDef;
use App\Constant\Authorization\RoleDefination\TeacherRoleDef;
use App\Constant\Authorization\Roles\AppAdminRoles;
use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Constant\System\Guards;

/**
 * The roles SSS itself defines. They are shared by every school, so no school
 * can edit or delete them; schools build their own roles instead.
 *
 * Super admin roles hold no permissions: Gate::before (AppServiceProvider)
 * lets them do everything, so they also cover permissions added later.
 */
final class SystemRoles
{
    /**
     * Roles that bypass permission checks, by guard.
     */
    public const SUPER_ADMINS = [
        Guards::SCHOOL_ADMIN => SchoolAdminRoles::SCHOOL_SUPER_ADMIN,
        Guards::APP_ADMIN => AppAdminRoles::APP_SUPER_ADMIN,
    ];

    /**
     * Permissions the standard "schoolAdmin" role does not include: managing
     * other administrators, their access, and the school itself. Only a
     * super admin, or someone a super admin grants these to, can do that.
     */
    public const SCHOOL_ADMIN_EXCLUDED = [
        RolePermissions::CREATE,
        RolePermissions::UPDATE,
        RolePermissions::DELETE,
        AdminAccessPermissions::MANAGE_ROLES,
        AdminAccessPermissions::MANAGE_PERMISSIONS,
        SchoolAdminPermissions::CREATE,
        SchoolAdminPermissions::UPDATE,
        SchoolAdminPermissions::DELETE,
        SchoolPermissions::MANAGE_BRANCHES,
        SchoolPermissions::DELETE,
    ];

    /**
     * @return array<int, array{role_name: string, desc_name: string, role_desc: string, guard: string}>
     */
    public static function definitions(): array
    {
        return array_merge(
            SchoolAdminRoleDef::all(),
            TeacherRoleDef::all(),
            StudentRoleDef::all(),
            AppAdminRoleDef::all(),
        );
    }

    /**
     * The permissions each system role is given, by role name. Roles not
     * listed here are left as they are.
     *
     * @return array<string, string[]>
     */
    public static function permissions(): array
    {
        return [
            SchoolAdminRoles::SCHOOL_ADMIN => array_values(array_diff(
                PermissionRegistry::names(Guards::SCHOOL_ADMIN),
                self::SCHOOL_ADMIN_EXCLUDED
            )),
            SchoolAdminRoles::SCHOOL_SUPER_ADMIN => [],
        ];
    }

    public static function isSuperAdminRole(string $roleName, string $guard): bool
    {
        return (self::SUPER_ADMINS[$guard] ?? null) === $roleName;
    }
}
