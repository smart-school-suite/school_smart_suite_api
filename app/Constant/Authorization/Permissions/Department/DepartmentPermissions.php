<?php

namespace App\Constant\Authorization\Permissions\Department;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class DepartmentPermissions extends PermissionGroup
{
    protected const RESOURCE = 'department';
    protected const LABEL = 'Departments';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Academic departments.';

    public const VIEW = 'department.view';
    public const CREATE = 'department.create';
    public const UPDATE = 'department.update';
    public const DELETE = 'department.delete';
}
