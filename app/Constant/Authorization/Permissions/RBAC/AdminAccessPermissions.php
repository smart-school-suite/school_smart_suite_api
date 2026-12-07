<?php

namespace App\Constant\Authorization\Permissions\RBAC;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AdminAccessPermissions extends PermissionGroup
{
    protected const RESOURCE = 'admin_access';
    protected const LABEL = 'Administrator Access';
    protected const MODULE = PermissionModules::ADMINISTRATION;
    protected const DESCRIPTION = 'The roles and individual permissions each administrator holds.';
    protected const DETAILS = [
        self::VIEW => ['View', 'See the roles and permissions of administrators.'],
        self::MANAGE_ROLES => ['Assign roles', 'Give roles to administrators and take them away.'],
        self::MANAGE_PERMISSIONS => ['Grant permissions', 'Grant individual permissions to administrators and revoke them.'],
    ];

    public const VIEW = 'admin_access.view';
    public const MANAGE_ROLES = 'admin_access.manage_roles';
    public const MANAGE_PERMISSIONS = 'admin_access.manage_permissions';
}
