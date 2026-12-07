<?php

namespace App\Constant\Authorization\Permissions\RBAC;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class RolePermissions extends PermissionGroup
{
    protected const RESOURCE = 'role';
    protected const LABEL = 'Roles';
    protected const MODULE = PermissionModules::ADMINISTRATION;
    protected const DESCRIPTION = 'Reusable roles: named sets of permissions that can be given to administrators.';

    public const VIEW = 'role.view';
    public const CREATE = 'role.create';
    public const UPDATE = 'role.update';
    public const DELETE = 'role.delete';
}
